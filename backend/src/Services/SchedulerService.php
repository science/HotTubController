<?php

declare(strict_types=1);

namespace HotTub\Services;

use HotTub\Contracts\CrontabAdapterInterface;
use HotTub\Contracts\HealthchecksClientInterface;
use InvalidArgumentException;
use HotTub\Services\CronSchedulingService;

/**
 * Service for scheduling one-off equipment control jobs.
 */
class SchedulerService
{
    private const VALID_ACTIONS = [
        'heater-on' => '/api/equipment/heater/on',
        'heater-off' => '/api/equipment/heater/off',
        'pump-run' => '/api/equipment/pump/run',
        'heat-to-target' => '/api/equipment/heat-to-target',
    ];

    /** @var array<string, string> Human-readable labels for crontab comments */
    private const ACTION_LABELS = [
        'heater-on' => 'ON',
        'heater-off' => 'OFF',
        'pump-run' => 'PUMP',
        'heat-to-target' => 'TARGET',
    ];

    /** Default grace period for health checks (30 minutes) */
    private const HEALTHCHECK_GRACE_SECONDS = 1800;

    /**
     * How long past its fire time a run-once token still counts as pending. The host's
     * cron starts up to ~40 s late; anything well beyond that was never consumed.
     */
    private const RUN_ONCE_STALE_GRACE_SECONDS = 600;

    private string $apiBaseUrl;
    private string $stateDir;
    private TimeConverter $timeConverter;
    private ?HealthchecksClientInterface $healthchecksClient;
    private CronSchedulingService $cronSchedulingService;

    public function __construct(
        private string $jobsDir,
        private string $cronRunnerPath,
        string $apiBaseUrl,
        private CrontabAdapterInterface $crontabAdapter,
        ?TimeConverter $timeConverter = null,
        ?HealthchecksClientInterface $healthchecksClient = null,
        ?CronSchedulingService $cronSchedulingService = null,
        ?string $stateDir = null
    ) {
        // Normalize apiBaseUrl by stripping trailing slashes to prevent double-slash URLs
        // when concatenating with endpoints like '/api/equipment/heater/on'
        $this->apiBaseUrl = rtrim($apiBaseUrl, '/');
        $this->stateDir = $stateDir ?? dirname($jobsDir) . '/state';
        $this->timeConverter = $timeConverter ?? new TimeConverter();
        $this->healthchecksClient = $healthchecksClient;
        $this->cronSchedulingService = $cronSchedulingService ?? new CronSchedulingService($crontabAdapter);
    }

    /**
     * Schedule a job to execute an equipment action.
     *
     * @param string $action One of: heater-on, heater-off, pump-run, heat-to-target
     * @param string $scheduledTime ISO 8601 datetime string for one-off, or HH:MM time for recurring
     * @param bool $recurring If true, creates a daily recurring job
     * @param array<string, mixed> $params Optional parameters for the action (e.g., target_temp_f for heat-to-target)
     * @return array{jobId: string, action: string, scheduledTime: string, createdAt: string, recurring: bool}
     * @throws InvalidArgumentException If action is invalid or time is in the past (one-off only)
     */
    public function scheduleJob(
        string $action,
        string $scheduledTime,
        bool $recurring = false,
        array $params = [],
        ?string $endpointOverride = null,
        ?string $cronTime = null,
        ?string $timezone = null
    ): array {
        // Validate action
        if (!isset(self::VALID_ACTIONS[$action])) {
            throw new InvalidArgumentException(
                'Invalid action: ' . $action . '. Valid actions: ' . implode(', ', array_keys(self::VALID_ACTIONS))
            );
        }

        $now = new \DateTime();
        $createdAt = $now->format(\DateTime::ATOM);

        if ($recurring) {
            // For recurring jobs, scheduledTime is just HH:MM format
            return $this->scheduleRecurringJob($action, $scheduledTime, $createdAt, $params, $endpointOverride, $cronTime, $timezone);
        }

        // Parse and validate scheduled time for one-off jobs
        // The input may include a timezone offset from the client (e.g., "2030-12-11T06:30:00-08:00")
        $dateTime = new \DateTime($scheduledTime);

        if ($dateTime <= $now) {
            throw new InvalidArgumentException('Scheduled time must be in the future, not in the past');
        }

        // Use TimeConverter for consistent timezone handling
        // Convert to UTC for storage (industry standard for APIs)
        $utcDateTime = $this->timeConverter->toUtc($scheduledTime);

        // Generate unique job ID with job- prefix for one-off
        $jobId = 'job-' . bin2hex(random_bytes(4));

        // Create health check if monitoring is enabled
        // Use CronSchedulingService for UTC cron expression (healthchecks use UTC)
        $timestamp = $utcDateTime->getTimestamp();
        $cronExpressionUtc = $this->cronSchedulingService->getCronExpression($timestamp, useUtc: true);
        $checkName = $this->formatCheckName($jobId, $action, false);
        $healthcheckData = $this->createHealthCheck($checkName, $cronExpressionUtc);
        $healthcheckUuid = $healthcheckData['uuid'] ?? null;

        // Create job data (store time in UTC)
        $jobData = [
            'jobId' => $jobId,
            'action' => $action,
            'endpoint' => $endpointOverride ?? self::VALID_ACTIONS[$action],
            'apiBaseUrl' => rtrim($this->apiBaseUrl, '/'),
            'scheduledTime' => $utcDateTime->format(\DateTime::ATOM),
            'recurring' => false,
            'createdAt' => $createdAt,
        ];

        // Add action-specific parameters (e.g., target_temp_f for heat-to-target)
        if (!empty($params)) {
            $jobData['params'] = $params;
        }

        // Add health check UUID if monitoring is enabled
        if ($healthcheckUuid !== null) {
            $jobData['healthcheckUuid'] = $healthcheckUuid;
        }

        // Write job file
        $jobFile = $this->jobsDir . '/' . $jobId . '.json';
        file_put_contents($jobFile, json_encode($jobData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // Schedule cron job using centralized service (handles timezone correctly)
        $actionLabel = self::ACTION_LABELS[$action];
        $command = sprintf('%s %s', escapeshellarg($this->cronRunnerPath), escapeshellarg($jobId));
        $comment = sprintf('HOTTUB:%s:%s:ONCE', $jobId, $actionLabel);
        $this->cronSchedulingService->scheduleAt($timestamp, $command, $comment);

        return [
            'jobId' => $jobId,
            'action' => $action,
            'scheduledTime' => $utcDateTime->format(\DateTime::ATOM),
            'recurring' => false,
            'createdAt' => $createdAt,
        ];
    }

    /**
     * Schedule a daily recurring job.
     *
     * Supports two formats for $time:
     * - "HH:MM" (bare) - assumes server timezone (backward compatible)
     * - "HH:MM+/-HH:MM" (with offset) - converts to server timezone for cron, UTC for storage
     *
     * @param string $action One of: heater-on, heater-off, pump-run, heat-to-target
     * @param string $time Time in HH:MM or HH:MM+/-HH:MM format
     * @param string $createdAt ISO 8601 timestamp when job was created
     * @param array<string, mixed> $params Optional parameters for the action (e.g., target_temp_f for heat-to-target)
     * @return array{jobId: string, action: string, scheduledTime: string, createdAt: string, recurring: bool}
     */
    private function scheduleRecurringJob(
        string $action,
        string $time,
        string $createdAt,
        array $params = [],
        ?string $endpointOverride = null,
        ?string $cronTime = null,
        ?string $timezone = null
    ): array {
        // Generate unique job ID with rec- prefix for recurring
        $jobId = 'rec-' . bin2hex(random_bytes(4));

        // Determine storage format based on whether IANA timezone is provided
        if ($timezone !== null) {
            // DST-safe path: store bare local time + IANA timezone
            // The stored time IS the user's wall-clock time, no conversion needed
            $storedTime = preg_match('/^\d{2}:\d{2}$/', $time) ? $time : substr($time, 0, 5);
        } else {
            // Legacy path: frozen offset or bare time
            $hasTimezoneOffset = preg_match('/^\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $time);
            if ($hasTimezoneOffset) {
                $storedTime = $this->timeConverter->formatTimeUtc($time);
            } else {
                $storedTime = $time;
            }
        }

        // Health check schedule must match the ACTUAL cron fire time, not the display time.
        // For DTDT ready_by jobs, $cronTime is the wake-up time (earlier than display time).
        $healthcheckTime = $cronTime ?? $time;
        $healthcheckTimezone = TimeConverter::getSystemTimezone();

        if ($timezone !== null) {
            // DST-safe: use IANA timezone for healthcheck schedule
            $hcTime = preg_match('/^\d{2}:\d{2}$/', $healthcheckTime) ? $healthcheckTime : substr($healthcheckTime, 0, 5);
            $serverDateTime = $this->timeConverter->parseTimeInTimezone($hcTime, $timezone, toServerTz: true);
            $healthcheckCronExpression = $this->formatDailyCronExpression($serverDateTime);
        } else {
            // Legacy path
            $healthcheckHasOffset = preg_match('/^\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $healthcheckTime);
            if ($healthcheckHasOffset) {
                $serverDateTime = $this->timeConverter->parseTimeWithOffset($healthcheckTime, toServerTz: true);
                $healthcheckCronExpression = $this->formatDailyCronExpression($serverDateTime);
            } else {
                $healthcheckCronExpression = $this->formatDailyCronFromTime($healthcheckTime);
            }
        }

        // Create health check for recurring job monitoring
        $checkName = $this->formatCheckName($jobId, $action, true);
        $healthcheckData = $this->createHealthCheck($checkName, $healthcheckCronExpression, $healthcheckTimezone);
        $healthcheckUuid = $healthcheckData['uuid'] ?? null;
        $healthcheckPingUrl = $healthcheckData['ping_url'] ?? null;

        // Create job data
        $jobData = [
            'jobId' => $jobId,
            'action' => $action,
            'endpoint' => $endpointOverride ?? self::VALID_ACTIONS[$action],
            'apiBaseUrl' => rtrim($this->apiBaseUrl, '/'),
            'scheduledTime' => $storedTime,
            'recurring' => true,
            'createdAt' => $createdAt,
        ];

        // Store IANA timezone for DST-safe resolution on execution
        if ($timezone !== null) {
            $jobData['timezone'] = $timezone;
        }

        // Add action-specific parameters (e.g., target_temp_f for heat-to-target)
        if (!empty($params)) {
            $jobData['params'] = $params;
        }

        // Add health check data if monitoring is enabled
        if ($healthcheckUuid !== null) {
            $jobData['healthcheckUuid'] = $healthcheckUuid;
        }
        // Recurring jobs need ping_url for cron-runner.sh to ping on success
        if ($healthcheckPingUrl !== null) {
            $jobData['healthcheckPingUrl'] = $healthcheckPingUrl;
        }

        // Write job file
        $jobFile = $this->jobsDir . '/' . $jobId . '.json';
        file_put_contents($jobFile, json_encode($jobData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // Schedule recurring cron job using centralized service
        $actionLabel = self::ACTION_LABELS[$action];
        $command = sprintf('%s %s', escapeshellarg($this->cronRunnerPath), escapeshellarg($jobId));
        $comment = sprintf('HOTTUB:%s:%s:DAILY', $jobId, $actionLabel);

        if ($timezone !== null) {
            // DST-safe: use IANA timezone for cron scheduling
            $actualCronTime = $cronTime ?? $time;
            $cronTimeStr = preg_match('/^\d{2}:\d{2}$/', $actualCronTime) ? $actualCronTime : substr($actualCronTime, 0, 5);
            $this->cronSchedulingService->scheduleDailyInTimezone($cronTimeStr, $timezone, $command, $comment);
        } else {
            // Legacy path
            $actualCronTime = $cronTime ?? $time;
            $actualHasTimezoneOffset = preg_match('/^\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $actualCronTime);

            if ($actualHasTimezoneOffset) {
                $this->cronSchedulingService->scheduleDaily($actualCronTime, $command, $comment);
            } else {
                $cronExpression = $this->formatDailyCronFromTime($actualCronTime);
                $this->crontabAdapter->addEntry(sprintf('%s %s # %s', $cronExpression, $command, $comment));
            }
        }

        return [
            'jobId' => $jobId,
            'action' => $action,
            'scheduledTime' => $storedTime,
            'recurring' => true,
            'createdAt' => $createdAt,
        ];
    }

    /**
     * Format daily cron expression from DateTime (for healthcheck schedules).
     * Output: "minute hour * * *" (runs every day at that time)
     */
    private function formatDailyCronExpression(\DateTime $dateTime): string
    {
        return sprintf(
            '%d %d * * *',
            (int) $dateTime->format('i'), // minute
            (int) $dateTime->format('G')  // hour (24-hour)
        );
    }

    /**
     * List all pending scheduled jobs (both one-off and recurring).
     *
     * Also cleans up any orphaned crontab entries (crontab entries without
     * corresponding job files). This can happen if a job file is manually
     * deleted, or due to a crash during job execution.
     *
     * @return array<array{jobId: string, action: string, scheduledTime: string, createdAt: string, recurring: bool}>
     */
    public function listJobs(): array
    {
        // First, clean up any orphaned crontab entries
        $this->cleanupOrphanedCrontabEntries();

        $jobs = [];

        // Get both one-off (job-*) and recurring (rec-*) job files
        $patterns = [
            $this->jobsDir . '/job-*.json',
            $this->jobsDir . '/rec-*.json',
        ];

        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                $content = file_get_contents($file);
                if ($content === false) {
                    continue;
                }

                $jobData = json_decode($content, true);
                if (!is_array($jobData)) {
                    continue;
                }

                $job = [
                    'jobId' => $jobData['jobId'] ?? basename($file, '.json'),
                    'action' => $jobData['action'] ?? 'unknown',
                    'scheduledTime' => $jobData['scheduledTime'] ?? '',
                    'createdAt' => $jobData['createdAt'] ?? '',
                    'recurring' => $jobData['recurring'] ?? false,
                ];

                // Include IANA timezone for DST-safe display
                if (isset($jobData['timezone'])) {
                    $job['timezone'] = $jobData['timezone'];
                }

                // Include action-specific parameters (e.g., target_temp_f for heat-to-target)
                if (isset($jobData['params']) && is_array($jobData['params'])) {
                    $job['params'] = $jobData['params'];
                }

                // Add pause + skip info for recurring jobs
                if ($job['recurring']) {
                    $jobId = $job['jobId'];

                    $pauseData = $this->getPauseData($jobId);
                    $job['paused'] = $pauseData !== null;
                    if ($pauseData !== null && isset($pauseData['paused_at'])) {
                        $job['pausedAt'] = $pauseData['paused_at'];
                    }

                    // A run-once token only means something on a paused job:
                    // cron-runner.sh looks for it inside its pause check.
                    $runOnce = $pauseData !== null ? $this->getRunOnceData($jobId) : null;
                    $job['runOnce'] = $runOnce !== null;
                    if ($runOnce !== null) {
                        $job['runOnceAt'] = $runOnce['run_at'];
                    }

                    $isSkipped = $this->isSkipped($jobId);
                    $job['skipped'] = $isSkipped;

                    if ($isSkipped) {
                        $skipData = $this->getSkipData($jobId);
                        if ($skipData !== null) {
                            $skipDate = new \DateTime($skipData['skip_date']);
                            $resumeDate = clone $skipDate;
                            $resumeDate->modify('+1 day');

                            // Include scheduled time in the ISO dates for frontend display
                            $scheduledTime = $jobData['scheduledTime'] ?? '00:00';
                            // Parse hour/minute from scheduledTime
                            if (preg_match('/^(\d{2}):(\d{2})/', $scheduledTime, $matches)) {
                                $hour = (int) $matches[1];
                                $minute = (int) $matches[2];
                                $skipDate->setTime($hour, $minute, 0);
                                $resumeDate->setTime($hour, $minute, 0);
                            }

                            // If scheduledTime has UTC offset, keep it as UTC
                            if (str_contains($scheduledTime, '+') || str_contains($scheduledTime, 'Z')) {
                                $skipDate->setTimezone(new \DateTimeZone('UTC'));
                                $resumeDate->setTimezone(new \DateTimeZone('UTC'));
                            }

                            $job['skipDate'] = $skipDate->format(\DateTime::ATOM);
                            $job['resumeDate'] = $resumeDate->format(\DateTime::ATOM);
                        }
                    }
                }

                $jobs[] = $job;
            }
        }

        // Sort by scheduled time ascending
        usort($jobs, function ($a, $b) {
            return strcmp($a['scheduledTime'], $b['scheduledTime']);
        });

        return $jobs;
    }

    /**
     * Clean up orphaned crontab entries that don't have corresponding job files.
     *
     * An orphan can occur if:
     * 1. A job file was manually deleted
     * 2. cron-runner.sh crashed after removing cron but before deleting the job file (unlikely)
     * 3. Prior installation left stale entries
     */
    private function cleanupOrphanedCrontabEntries(): void
    {
        $entries = $this->crontabAdapter->listEntries();

        foreach ($entries as $entry) {
            // Extract job ID from HOTTUB: comment pattern (handles both job- and rec- prefixes)
            if (preg_match('/HOTTUB:((?:job|rec)-[a-f0-9]+)/', $entry, $matches)) {
                $jobId = $matches[1];
                $jobFile = $this->jobsDir . '/' . $jobId . '.json';

                // If no job file exists, this is an orphaned crontab entry
                if (!file_exists($jobFile)) {
                    $this->crontabAdapter->removeByPattern('HOTTUB:' . $jobId);
                }
            }
        }
    }

    /**
     * Skip the next occurrence of a recurring job.
     *
     * Creates a dated skip file that the cron-runner will consume.
     *
     * @param string $jobId The recurring job ID
     * @throws InvalidArgumentException If job not found, not recurring, or already skipped
     */
    public function skipNextOccurrence(string $jobId): void
    {
        $jobFile = $this->jobsDir . '/' . $jobId . '.json';

        if (!file_exists($jobFile)) {
            throw new InvalidArgumentException('Job not found: ' . $jobId);
        }

        $jobData = json_decode(file_get_contents($jobFile), true);

        if (!($jobData['recurring'] ?? false)) {
            throw new InvalidArgumentException('Can only skip recurring jobs');
        }

        if ($this->isSkipped($jobId)) {
            throw new InvalidArgumentException('Job is already skipped');
        }

        if ($this->isPaused($jobId)) {
            throw new InvalidArgumentException('Job is paused; resume it before skipping');
        }

        // Compute skip_date in system timezone
        $systemTz = TimeConverter::getSystemTimezone();
        $systemTzObj = new \DateTimeZone($systemTz);
        $now = new \DateTime('now', $systemTzObj);

        // Parse the job's scheduled time to determine if it has passed today
        $scheduledTime = $jobData['scheduledTime'] ?? '';
        $scheduledHour = 0;
        $scheduledMinute = 0;

        if (preg_match('/^(\d{2}):(\d{2})/', $scheduledTime, $matches)) {
            // Bare HH:MM or HH:MM:SS+... format - extract hour/minute
            $scheduledHour = (int) $matches[1];
            $scheduledMinute = (int) $matches[2];

            // If it has a UTC offset (e.g., "14:30:00+00:00"), convert to system timezone
            if (str_contains($scheduledTime, '+') || str_contains($scheduledTime, 'Z')) {
                $refDate = new \DateTime("2030-01-01T{$scheduledTime}", new \DateTimeZone('UTC'));
                $refDate->setTimezone($systemTzObj);
                $scheduledHour = (int) $refDate->format('G');
                $scheduledMinute = (int) $refDate->format('i');
            }
        }

        // Build today's fire time in system timezone
        $todayFire = clone $now;
        $todayFire->setTime($scheduledHour, $scheduledMinute, 0);

        // If the scheduled time hasn't passed yet today, skip today; otherwise skip tomorrow
        if ($todayFire > $now) {
            $skipDate = $now->format('Y-m-d');
        } else {
            $tomorrow = clone $now;
            $tomorrow->modify('+1 day');
            $skipDate = $tomorrow->format('Y-m-d');
        }

        $skipData = [
            'skip_date' => $skipDate,
            'created_at' => (new \DateTime())->format(\DateTime::ATOM),
        ];

        $skipFile = $this->stateDir . '/skip-' . $jobId . '.json';
        file_put_contents($skipFile, json_encode($skipData, JSON_PRETTY_PRINT));
    }

    /**
     * Remove skip for the next occurrence of a recurring job.
     *
     * @param string $jobId The recurring job ID
     * @throws InvalidArgumentException If job not found or not skipped
     */
    public function unskipNextOccurrence(string $jobId): void
    {
        $jobFile = $this->jobsDir . '/' . $jobId . '.json';

        if (!file_exists($jobFile)) {
            throw new InvalidArgumentException('Job not found: ' . $jobId);
        }

        if (!$this->isSkipped($jobId)) {
            throw new InvalidArgumentException('Job is not skipped');
        }

        $skipFile = $this->stateDir . '/skip-' . $jobId . '.json';
        unlink($skipFile);
    }

    /**
     * Check if a job has its next occurrence skipped.
     */
    public function isSkipped(string $jobId): bool
    {
        return file_exists($this->stateDir . '/skip-' . $jobId . '.json');
    }

    /**
     * Get skip data for a job, or null if not skipped.
     *
     * @return array{skip_date: string, created_at: string}|null
     */
    public function getSkipData(string $jobId): ?array
    {
        $skipFile = $this->stateDir . '/skip-' . $jobId . '.json';
        if (!file_exists($skipFile)) {
            return null;
        }
        $content = file_get_contents($skipFile);
        if ($content === false) {
            return null;
        }
        return json_decode($content, true);
    }

    /**
     * Pause a recurring job indefinitely, until resumed.
     *
     * Writes a pause file that cron-runner.sh checks on every fire. Unlike a skip
     * file it is never consumed: the crontab entry and the job file stay in place,
     * so the cron still fires daily (and keeps its health check pinged) but exits
     * before calling the API. Any pending one-day skip is dropped, because the
     * pause supersedes it and a leftover skip could swallow the first run after
     * resuming.
     *
     * @throws InvalidArgumentException If job not found, not recurring, or already paused
     */
    public function pauseJob(string $jobId): void
    {
        $jobData = $this->getJob($jobId);
        if ($jobData === null) {
            throw new InvalidArgumentException('Job not found: ' . $jobId);
        }

        if (!($jobData['recurring'] ?? false)) {
            throw new InvalidArgumentException('Can only pause recurring jobs');
        }

        if ($this->isPaused($jobId)) {
            throw new InvalidArgumentException('Job is already paused');
        }

        $pauseData = [
            'paused_at' => (new \DateTime())->format(\DateTime::ATOM),
        ];
        file_put_contents($this->pauseFilePath($jobId), json_encode($pauseData, JSON_PRETTY_PRINT));

        $skipFile = $this->stateDir . '/skip-' . $jobId . '.json';
        if (file_exists($skipFile)) {
            unlink($skipFile);
        }

        // Only possible if one was left behind by hand; a fresh pause starts clean.
        $this->deleteRunOnceToken($jobId);
    }

    /**
     * Resume a paused recurring job. Its next scheduled occurrence runs normally.
     *
     * @throws InvalidArgumentException If job not found or not paused
     */
    public function resumeJob(string $jobId): void
    {
        if ($this->getJob($jobId) === null) {
            throw new InvalidArgumentException('Job not found: ' . $jobId);
        }

        if (!$this->isPaused($jobId)) {
            throw new InvalidArgumentException('Job is not paused');
        }

        unlink($this->pauseFilePath($jobId));
        // A resumed job runs every day; a leftover run-once would only resurface,
        // misleadingly, if the job were paused again.
        $this->deleteRunOnceToken($jobId);
    }

    /**
     * Check whether a recurring job is paused.
     */
    public function isPaused(string $jobId): bool
    {
        return file_exists($this->pauseFilePath($jobId));
    }

    /**
     * Get pause data for a job, or null if not paused.
     *
     * @return array{paused_at: string}|null
     */
    public function getPauseData(string $jobId): ?array
    {
        $pauseFile = $this->pauseFilePath($jobId);
        if (!file_exists($pauseFile)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($pauseFile), true);
        // A present-but-unreadable file still pauses the job (cron-runner.sh only
        // checks existence), so report it as paused rather than active.
        return is_array($data) ? $data : [];
    }

    private function pauseFilePath(string $jobId): string
    {
        return $this->stateDir . '/pause-' . $jobId . '.json';
    }

    /**
     * Let a paused recurring job run at its next scheduled time, then stay paused.
     *
     * The inverse of a skip. Writes a dated token, state/run-once-{id}.json, that
     * cron-runner.sh checks inside its pause check: on the fire whose server-local date
     * equals run_date it consumes the token and runs normally. The pause file is never
     * touched, so the following day the job is paused again with nothing to undo.
     *
     * The token is dated by the cron's actual next fire, read from the crontab in the
     * system timezone — the clock cron-runner.sh compares against. The job's displayed
     * scheduledTime is the wrong source twice over: it is in the household's timezone,
     * not the server's, and for a ready-by job it is the ready-by time, while the cron
     * fires at the earlier wake-up.
     *
     * @param int|null $now Unix time to evaluate at (defaults to the real clock)
     * @return array{run_date: string, fire_at: string, run_at: string, created_at: string}
     *         run_at is the time the person sees: the ready-by time for a ready-by job,
     *         otherwise the fire time
     * @throws InvalidArgumentException If job not found, not recurring, not paused, or already set
     * @throws \RuntimeException If the job has no daily crontab entry to date the run by
     */
    public function runOnceWhilePaused(string $jobId, ?int $now = null): array
    {
        $jobData = $this->getJob($jobId);
        if ($jobData === null) {
            throw new InvalidArgumentException('Job not found: ' . $jobId);
        }

        if (!($jobData['recurring'] ?? false)) {
            throw new InvalidArgumentException('Can only run once for recurring jobs');
        }

        if (!$this->isPaused($jobId)) {
            throw new InvalidArgumentException('Job is not paused; run once only applies to a paused job');
        }

        if ($this->getRunOnceData($jobId, $now) !== null) {
            throw new InvalidArgumentException('Job is already set to run once');
        }

        $token = $this->buildRunOnceToken($jobId, $jobData, $now);
        file_put_contents($this->runOnceFilePath($jobId), json_encode($token, JSON_PRETTY_PRINT));

        return $token;
    }

    /**
     * Withdraw a pending run-once. The job stays paused.
     *
     * @throws InvalidArgumentException If job not found or no run-once is set
     */
    public function cancelRunOnce(string $jobId): void
    {
        if ($this->getJob($jobId) === null) {
            throw new InvalidArgumentException('Job not found: ' . $jobId);
        }

        if (!file_exists($this->runOnceFilePath($jobId))) {
            throw new InvalidArgumentException('Job is not set to run once');
        }

        $this->deleteRunOnceToken($jobId);
    }

    /**
     * The pending run-once token, or null when there is none or it is stale.
     *
     * Stale means its fire time passed more than RUN_ONCE_STALE_GRACE_SECONDS ago and
     * cron-runner.sh never consumed it (the server was down, say). Such a token can
     * no longer run anything — the runner will discard it on the next fire — so it is
     * not reported as pending. The grace covers the host's cron starting late.
     *
     * @return array{run_date: string, fire_at: string, run_at: string, created_at?: string}|null
     */
    public function getRunOnceData(string $jobId, ?int $now = null): ?array
    {
        $file = $this->runOnceFilePath($jobId);
        if (!file_exists($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || !isset($data['run_date'], $data['fire_at'], $data['run_at'])) {
            return null;
        }

        try {
            $fireAt = (new \DateTimeImmutable((string) $data['fire_at']))->getTimestamp();
        } catch (\Exception) {
            return null;
        }

        if ($fireAt + self::RUN_ONCE_STALE_GRACE_SECONDS < ($now ?? time())) {
            return null;
        }

        return $data;
    }

    /**
     * The next time a daily job's cron fires, strictly after $now, in the SYSTEM
     * timezone (where cron runs). Read from the crontab entry — for a ready-by job
     * this is the wake-up.
     *
     * @param int|null $now Unix time to evaluate at (defaults to the real clock)
     * @return \DateTimeImmutable|null Null if the job has no daily crontab entry
     */
    public function nextDailyFire(string $jobId, ?int $now = null): ?\DateTimeImmutable
    {
        $clock = $this->getDailyFireClock($jobId);
        if ($clock === null) {
            return null;
        }

        $nowInstant = new \DateTimeImmutable('@' . ($now ?? time()));
        $systemTz = new \DateTimeZone(TimeConverter::getSystemTimezone());
        $fire = $nowInstant->setTimezone($systemTz)->setTime($clock['hour'], $clock['minute']);
        if ($fire <= $nowInstant) {
            $fire = $fire->modify('+1 day');
        }

        return $fire;
    }

    /**
     * The ready-by instant that a given wake-up of a ready-by job serves: the first
     * ready-by wall clock after it, in the job's own timezone (ready for display).
     * Handles a wake-up the evening before a just-after-midnight ready-by.
     *
     * @param array $jobData A job's stored data
     * @return \DateTimeImmutable|null Null if the job is not a ready-by job
     */
    public function readyByServedBy(array $jobData, \DateTimeImmutable $wakeup): ?\DateTimeImmutable
    {
        $readyByTime = $jobData['params']['ready_by_time'] ?? null;
        if ($readyByTime === null) {
            return null;
        }

        $timezone = $jobData['timezone'] ?? $jobData['params']['timezone'] ?? null;
        if ($timezone !== null) {
            $displayTz = new \DateTimeZone($timezone);
        } elseif (preg_match('/^\d{2}:\d{2}([+-]\d{2}:\d{2})$/', $readyByTime, $m)) {
            $displayTz = new \DateTimeZone($m[1]); // legacy frozen offset
        } else {
            $displayTz = new \DateTimeZone(TimeConverter::getSystemTimezone());
        }

        [$readyHour, $readyMinute] = array_map('intval', explode(':', substr($readyByTime, 0, 5)));
        $localWakeup = $wakeup->setTimezone($displayTz);
        $readyBy = $localWakeup->setTime($readyHour, $readyMinute);
        if ($readyBy <= $localWakeup) {
            $readyBy = $readyBy->modify('+1 day');
        }

        return $readyBy;
    }

    /**
     * @return array{run_date: string, fire_at: string, run_at: string, created_at: string}
     * @throws \RuntimeException If the job has no daily crontab entry
     */
    private function buildRunOnceToken(string $jobId, array $jobData, ?int $now): array
    {
        $fire = $this->nextDailyFire($jobId, $now);
        if ($fire === null) {
            throw new \RuntimeException(
                "Can't find this event's daily cron entry, so its next run time is unknown"
            );
        }

        $runAt = $this->readyByServedBy($jobData, $fire) ?? $fire;

        return [
            // Server-local date: what cron-runner.sh compares with `date +%Y-%m-%d`.
            'run_date' => $fire->format('Y-m-d'),
            'fire_at' => $fire->format(\DateTime::ATOM),
            'run_at' => $runAt->format(\DateTime::ATOM),
            'created_at' => (new \DateTime())->format(\DateTime::ATOM),
        ];
    }

    /**
     * After a paused job's cron moves, re-date its pending run-once to the new next
     * fire, so "run at the next scheduled time" keeps meaning the new schedule. A token
     * left on the old date would be discarded by the runner and the run silently lost.
     */
    private function redateRunOnceToken(string $jobId, array $jobData): void
    {
        if (!file_exists($this->runOnceFilePath($jobId))) {
            return;
        }

        if (!$this->isPaused($jobId) || $this->getRunOnceData($jobId) === null) {
            $this->deleteRunOnceToken($jobId);
            return;
        }

        try {
            $token = $this->buildRunOnceToken($jobId, $jobData, null);
        } catch (\RuntimeException) {
            // No entry to date it by: drop it (stay paused) rather than fail a
            // reschedule whose crontab change has already been made.
            $this->deleteRunOnceToken($jobId);
            return;
        }
        file_put_contents($this->runOnceFilePath($jobId), json_encode($token, JSON_PRETTY_PRINT));
    }

    private function deleteRunOnceToken(string $jobId): void
    {
        $file = $this->runOnceFilePath($jobId);
        if (file_exists($file)) {
            unlink($file);
        }
    }

    private function runOnceFilePath(string $jobId): string
    {
        return $this->stateDir . '/run-once-' . $jobId . '.json';
    }

    /**
     * The wall-clock time a daily job's cron actually fires, read from its crontab
     * entry — in the SYSTEM timezone, where cron runs.
     *
     * For a ready-by job this is the wake-up, which exists nowhere else: the job file
     * stores the ready-by time as its scheduledTime.
     *
     * @return array{hour: int, minute: int}|null Null if the job has no daily entry
     */
    public function getDailyFireClock(string $jobId): ?array
    {
        // The id must be followed by the ":LABEL" separator, so rec-ab12 can't match rec-ab123.
        $pattern = '/^(\d{1,2})\s+(\d{1,2})\s+\*\s+\*\s+\*\s.*HOTTUB:' . preg_quote($jobId, '/') . ':/';
        foreach ($this->crontabAdapter->listEntries() as $entry) {
            if (preg_match($pattern, $entry, $m)) {
                return ['hour' => (int) $m[2], 'minute' => (int) $m[1]];
            }
        }
        return null;
    }

    /**
     * Read a single job's stored data, or null if it does not exist.
     */
    public function getJob(string $jobId): ?array
    {
        $jobFile = $this->jobsDir . '/' . $jobId . '.json';
        if (!file_exists($jobFile)) {
            return null;
        }
        $data = json_decode(file_get_contents($jobFile), true);
        return is_array($data) ? $data : null;
    }

    /**
     * Cancel the one-off "override" job created for a recurring parent — a one-off
     * whose params.override_of equals $parentJobId. Used to replace a prior
     * next-occurrence override idempotently. Returns the cancelled job id, or null.
     */
    public function cancelOverrideFor(string $parentJobId): ?string
    {
        foreach (glob($this->jobsDir . '/job-*.json') ?: [] as $file) {
            $data = json_decode(file_get_contents($file), true);
            if (is_array($data) && (($data['params']['override_of'] ?? null) === $parentJobId)) {
                $this->cancelJob($data['jobId']);
                return $data['jobId'];
            }
        }
        return null;
    }

    /**
     * Update the target temperature for a heat-to-target job.
     *
     * @param string $jobId The job ID to update
     * @param float $targetTempF New target temperature in Fahrenheit
     * @return array Updated job data
     * @throws InvalidArgumentException If job not found, not heat-to-target, or temp out of range
     */
    public function updateJobTargetTemp(string $jobId, float $targetTempF): array
    {
        $jobFile = $this->jobsDir . '/' . $jobId . '.json';

        if (!file_exists($jobFile)) {
            throw new InvalidArgumentException('Job not found: ' . $jobId);
        }

        $jobData = json_decode(file_get_contents($jobFile), true);

        if (($jobData['action'] ?? '') !== 'heat-to-target') {
            throw new InvalidArgumentException('Can only update target temperature for heat-to-target jobs');
        }

        if ($targetTempF < TargetTemperatureService::MIN_TARGET_TEMP_F
            || $targetTempF > TargetTemperatureService::MAX_TARGET_TEMP_F
        ) {
            throw new InvalidArgumentException(sprintf(
                'Target temperature must be between %.0f and %.0f°F',
                TargetTemperatureService::MIN_TARGET_TEMP_F,
                TargetTemperatureService::MAX_TARGET_TEMP_F
            ));
        }

        $jobData['params'] = array_merge($jobData['params'] ?? [], ['target_temp_f' => $targetTempF]);

        file_put_contents($jobFile, json_encode($jobData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $jobData;
    }

    /**
     * Switch a heat-to-target job between a fixed temperature and the ambient curve.
     *
     * array_merge preserves sibling params (target_temp_f, ready_by_time, override_of,
     * timezone), which is also why temp edits and reschedules carry `dynamic` through
     * untouched without any change of their own.
     *
     * @param string $jobId The job ID to update
     * @param bool $dynamic True to follow the ambient curve, false for the stored temp
     * @return array Updated job data
     * @throws InvalidArgumentException If the job is missing or not heat-to-target
     */
    public function updateJobDynamic(string $jobId, bool $dynamic): array
    {
        $jobFile = $this->jobsDir . '/' . $jobId . '.json';

        if (!file_exists($jobFile)) {
            throw new InvalidArgumentException('Job not found: ' . $jobId);
        }

        $jobData = json_decode(file_get_contents($jobFile), true);

        if (($jobData['action'] ?? '') !== 'heat-to-target') {
            throw new InvalidArgumentException('Can only set heat mode for heat-to-target jobs');
        }

        $jobData['params'] = array_merge($jobData['params'] ?? [], ['dynamic' => $dynamic]);

        file_put_contents($jobFile, json_encode($jobData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $jobData;
    }

    /**
     * Reschedule a one-off job to a new time (and optionally a new target temp),
     * preserving its job id and re-registering its cron entry at the new time.
     *
     * Atomic and in-place: the heat is never dropped by a failed recreate. Recurring
     * jobs are rejected — change their next run via override-next, or their everyday
     * default by recreating. Mirrors the one-off branch of scheduleJob().
     *
     * @param string $jobId The one-off job to move
     * @param string $newScheduledTime ISO 8601 datetime (may carry a client offset)
     * @param float|null $targetTempF Optional new target temp (heat-to-target only)
     * @return array The updated job data
     * @throws InvalidArgumentException If the job is missing, recurring, the time is past,
     *                                  or the temp is out of range
     */
    public function rescheduleOneOff(string $jobId, string $newScheduledTime, ?float $targetTempF = null): array
    {
        $jobFile = $this->jobsDir . '/' . $jobId . '.json';
        if (!file_exists($jobFile)) {
            throw new InvalidArgumentException('Job not found: ' . $jobId);
        }

        $jobData = json_decode(file_get_contents($jobFile), true);

        if (($jobData['recurring'] ?? false) === true) {
            throw new InvalidArgumentException(
                'Cannot reschedule a recurring job; change its next run or recreate it'
            );
        }

        if (new \DateTime($newScheduledTime) <= new \DateTime()) {
            throw new InvalidArgumentException('Scheduled time must be in the future, not in the past');
        }

        if ($targetTempF !== null) {
            if (($jobData['action'] ?? '') !== 'heat-to-target') {
                throw new InvalidArgumentException('Can only set target temperature for heat-to-target jobs');
            }
            if ($targetTempF < TargetTemperatureService::MIN_TARGET_TEMP_F
                || $targetTempF > TargetTemperatureService::MAX_TARGET_TEMP_F
            ) {
                throw new InvalidArgumentException(sprintf(
                    'Target temperature must be between %.0f and %.0f°F',
                    TargetTemperatureService::MIN_TARGET_TEMP_F,
                    TargetTemperatureService::MAX_TARGET_TEMP_F
                ));
            }
            $jobData['params'] = array_merge($jobData['params'] ?? [], ['target_temp_f' => $targetTempF]);
        }

        // Move the stored instant (UTC) and swap the cron entry — same job id throughout.
        $utcDateTime = $this->timeConverter->toUtc($newScheduledTime);
        $jobData['scheduledTime'] = $utcDateTime->format(\DateTime::ATOM);

        $this->crontabAdapter->removeByPattern('HOTTUB:' . $jobId);
        $actionLabel = self::ACTION_LABELS[$jobData['action']] ?? 'JOB';
        $command = sprintf('%s %s', escapeshellarg($this->cronRunnerPath), escapeshellarg($jobId));
        $comment = sprintf('HOTTUB:%s:%s:ONCE', $jobId, $actionLabel);
        $this->cronSchedulingService->scheduleAt($utcDateTime->getTimestamp(), $command, $comment);

        file_put_contents($jobFile, json_encode($jobData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $jobData;
    }

    /**
     * Reschedule a recurring job's daily time (and optionally its target temp) in
     * place, preserving its job id. The recurring sibling of rescheduleOneOff():
     * atomic on the job file, so the daily heat is never dropped by a failed
     * recreate (which would also orphan Home's override folding, keyed on this id).
     *
     * Rewrites the daily cron entry via CronSchedulingService (DST-safe when the job
     * stores an IANA timezone) and recreates the Healthchecks.io check to match the
     * new fire time (the API has no schedule-update call; monitoring failure never
     * blocks the reschedule, same as at creation).
     *
     * Ready-by (DTDT) jobs: $newTime is the new READY-BY wall clock; the caller must
     * pass $cronTime = the recomputed wake-up time (see DtdtService::rescheduleReadyBy).
     * Refuses a ready-by job without one — silently cronning at the ready-by time
     * would start the heat hours late.
     *
     * @param string $jobId The recurring job to move
     * @param string $newTime New daily time, bare "HH:MM" wall clock
     * @param float|null $targetTempF Optional new target temp (heat-to-target only)
     * @param string|null $cronTime Actual cron fire time when it differs (ready-by wake-up)
     * @return array The updated job data
     * @throws InvalidArgumentException If the job is missing, not recurring, the time is
     *                                  malformed, the temp is out of range, or a ready-by
     *                                  job is given no recomputed cron time
     */
    public function rescheduleRecurring(
        string $jobId,
        string $newTime,
        ?float $targetTempF = null,
        ?string $cronTime = null
    ): array {
        $jobFile = $this->jobsDir . '/' . $jobId . '.json';
        if (!file_exists($jobFile)) {
            throw new InvalidArgumentException('Job not found: ' . $jobId);
        }

        $jobData = json_decode(file_get_contents($jobFile), true);

        if (($jobData['recurring'] ?? false) !== true) {
            throw new InvalidArgumentException(
                'Can only reschedule recurring jobs here; move a one-off with rescheduleOneOff'
            );
        }

        if (!preg_match('/^\d{2}:\d{2}$/', $newTime)) {
            throw new InvalidArgumentException('Invalid time format: expected HH:MM, got ' . $newTime);
        }

        if (isset($jobData['params']['ready_by_time']) && $cronTime === null) {
            throw new InvalidArgumentException(
                'Ready-by jobs need a recomputed wake-up cron time; reschedule via DtdtService'
            );
        }

        if ($targetTempF !== null) {
            if (($jobData['action'] ?? '') !== 'heat-to-target') {
                throw new InvalidArgumentException('Can only set target temperature for heat-to-target jobs');
            }
            if ($targetTempF < TargetTemperatureService::MIN_TARGET_TEMP_F
                || $targetTempF > TargetTemperatureService::MAX_TARGET_TEMP_F
            ) {
                throw new InvalidArgumentException(sprintf(
                    'Target temperature must be between %.0f and %.0f°F',
                    TargetTemperatureService::MIN_TARGET_TEMP_F,
                    TargetTemperatureService::MAX_TARGET_TEMP_F
                ));
            }
            $jobData['params'] = array_merge($jobData['params'] ?? [], ['target_temp_f' => $targetTempF]);
        }

        // Both stored representations track the user-facing time.
        $jobData['scheduledTime'] = $newTime;
        if (isset($jobData['params']['ready_by_time'])) {
            $jobData['params']['ready_by_time'] = $newTime;
        }

        // Swap the daily cron entry — same branches as creation (scheduleRecurringJob).
        $timezone = $jobData['timezone'] ?? null;
        $actualCronTime = $cronTime ?? $newTime;
        $this->crontabAdapter->removeByPattern('HOTTUB:' . $jobId);
        $actionLabel = self::ACTION_LABELS[$jobData['action']] ?? 'JOB';
        $command = sprintf('%s %s', escapeshellarg($this->cronRunnerPath), escapeshellarg($jobId));
        $comment = sprintf('HOTTUB:%s:%s:DAILY', $jobId, $actionLabel);

        if ($timezone !== null) {
            $this->cronSchedulingService->scheduleDailyInTimezone($actualCronTime, $timezone, $command, $comment);
        } elseif (preg_match('/^\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $actualCronTime)) {
            $this->cronSchedulingService->scheduleDaily($actualCronTime, $command, $comment);
        } else {
            $cronExpression = $this->formatDailyCronFromTime($actualCronTime);
            $this->crontabAdapter->addEntry(sprintf('%s %s # %s', $cronExpression, $command, $comment));
        }

        // Re-point monitoring at the new fire time: the Healthchecks API has no
        // schedule update, so delete + recreate. Never blocks the reschedule.
        if (($jobData['healthcheckUuid'] ?? null) !== null
            && $this->healthchecksClient !== null
            && $this->healthchecksClient->isEnabled()
        ) {
            $this->healthchecksClient->delete($jobData['healthcheckUuid']);
            unset($jobData['healthcheckUuid'], $jobData['healthcheckPingUrl']);

            if ($timezone !== null) {
                $serverDateTime = $this->timeConverter->parseTimeInTimezone($actualCronTime, $timezone, toServerTz: true);
                $healthcheckCronExpression = $this->formatDailyCronExpression($serverDateTime);
            } else {
                $healthcheckCronExpression = $this->formatDailyCronFromTime($actualCronTime);
            }
            $checkName = $this->formatCheckName($jobId, $jobData['action'], true);
            $healthcheckData = $this->createHealthCheck(
                $checkName,
                $healthcheckCronExpression,
                TimeConverter::getSystemTimezone()
            );
            if (($healthcheckData['uuid'] ?? null) !== null) {
                $jobData['healthcheckUuid'] = $healthcheckData['uuid'];
            }
            if (($healthcheckData['ping_url'] ?? null) !== null) {
                $jobData['healthcheckPingUrl'] = $healthcheckData['ping_url'];
            }
        }

        file_put_contents($jobFile, json_encode($jobData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // The cron just moved; a pending run-once must follow it.
        $this->redateRunOnceToken($jobId, $jobData);

        return $jobData;
    }

    /**
     * Cancel a scheduled job.
     *
     * @param string $jobId The job ID to cancel
     * @throws InvalidArgumentException If job is not found
     */
    public function cancelJob(string $jobId): void
    {
        $jobFile = $this->jobsDir . '/' . $jobId . '.json';

        if (!file_exists($jobFile)) {
            throw new InvalidArgumentException('Job not found: ' . $jobId);
        }

        // Read job data to get health check UUID before deleting
        $jobData = json_decode(file_get_contents($jobFile), true);
        $healthcheckUuid = $jobData['healthcheckUuid'] ?? null;

        // Delete health check if it exists
        if ($healthcheckUuid !== null && $this->healthchecksClient !== null) {
            $this->healthchecksClient->delete($healthcheckUuid);
        }

        // Remove from crontab
        $this->crontabAdapter->removeByPattern('HOTTUB:' . $jobId);

        // Delete job file
        unlink($jobFile);

        // Clean up any skip file
        $skipFile = $this->stateDir . '/skip-' . $jobId . '.json';
        if (file_exists($skipFile)) {
            unlink($skipFile);
        }

        // Clean up any pause file
        if (file_exists($this->pauseFilePath($jobId))) {
            unlink($this->pauseFilePath($jobId));
        }

        $this->deleteRunOnceToken($jobId);
    }

    /**
     * Format daily cron expression from bare HH:MM time string (legacy format).
     * Input: "HH:MM" (e.g., "06:30" or "18:00")
     * Output: "minute hour * * *" (runs every day at that time)
     */
    private function formatDailyCronFromTime(string $time): string
    {
        $parts = explode(':', $time);
        $hour = (int) $parts[0];
        $minute = (int) ($parts[1] ?? 0);

        return sprintf('%d %d * * *', $minute, $hour);
    }

    /**
     * Format a descriptive check name for Healthchecks.io.
     *
     * The name includes job ID, action, and type (ONCE/DAILY) so checks
     * are easily identifiable in the Healthchecks.io admin panel.
     *
     * @param string $jobId The job ID (e.g., "job-abc123" or "rec-abc123")
     * @param string $action The action (e.g., "heater-on")
     * @param bool $recurring Whether this is a recurring job
     * @return string Descriptive name (e.g., "job-abc123 | heater-on | ONCE")
     */
    private function formatCheckName(string $jobId, string $action, bool $recurring): string
    {
        $type = $recurring ? 'DAILY' : 'ONCE';
        return "{$jobId} | {$action} | {$type}";
    }

    /**
     * Create a health check for job monitoring.
     *
     * Creates a Healthchecks.io check with a cron schedule that will alert
     * if the job doesn't execute according to its schedule.
     *
     * Both one-off and recurring jobs use the same method:
     * - One-off: cron expression like "30 14 15 12 *" (specific date/time)
     * - Recurring: cron expression like "30 14 * * *" (daily at that time)
     *
     * Architecture:
     * 1. Create check with schedule (cron expression) and timezone
     * 2. Ping immediately to arm the check (transitions new → up)
     * 3. Return both uuid and ping_url for storage in job file
     *
     * @param string $name Descriptive check name
     * @param string $cronExpression Cron expression for the schedule
     * @param string $timezone IANA timezone for the schedule (default 'UTC')
     * @return array{uuid: string, ping_url: string}|null Check data or null if disabled/failed
     */
    private function createHealthCheck(string $name, string $cronExpression, string $timezone = 'UTC'): ?array
    {
        // Skip if monitoring is not configured
        if ($this->healthchecksClient === null || !$this->healthchecksClient->isEnabled()) {
            return null;
        }

        // Create the health check with schedule
        $check = $this->healthchecksClient->createCheck(
            $name,
            $cronExpression,
            $timezone,
            self::HEALTHCHECK_GRACE_SECONDS
        );

        if ($check === null) {
            // API call failed - job continues without monitoring
            return null;
        }

        // Ping immediately to arm the check (transitions "new" → "up")
        // Without this ping, the check will never alert!
        $this->healthchecksClient->ping($check['ping_url']);

        return [
            'uuid' => $check['uuid'],
            'ping_url' => $check['ping_url'],
        ];
    }
}

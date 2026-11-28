<?php

declare(strict_types=1);

namespace HotTub\Services;

/**
 * DTDT (Dynamic Time to Desired Temperature) Service.
 *
 * Implements "ready by" scheduling: instead of starting the heater at a scheduled time,
 * wakes up earlier to read current temperature and calculates the optimal start time
 * to reach target temperature by the desired time.
 */
class DtdtService
{
    /** Worst-case cold temperature for max heat time calculation */
    private const COLD_START_TEMP_F = 58.0;

    /** Buffer for estimation errors */
    private const SAFETY_MARGIN_MINUTES = 15;

    public function __construct(
        private SchedulerService $schedulerService,
        private ?TargetTemperatureService $targetTemperatureService,
        private ?Esp32CalibratedTemperatureService $calibratedTempService,
        private string $heatingCharsFile
    ) {}

    /**
     * Create a recurring ready-by schedule.
     *
     * Calculates the worst-case wake-up time and schedules a cron job that fires
     * early to read current temperature and optimize the actual heat start time.
     *
     * @param string $readyByTime Time in HH:MM+/-HH:MM format (e.g., "06:30-08:00")
     * @param array $params Must include 'target_temp_f'
     * @return array Job data from scheduler
     * @throws \RuntimeException if heating characteristics are not available
     */
    public function createReadyBySchedule(string $readyByTime, array $params, ?string $timezone = null): array
    {
        $chars = $this->loadHeatingCharacteristics();

        $targetTempF = (float) ($params['target_temp_f'] ?? 103.0);
        $maxHeatMinutes = $this->calculateMaxHeatMinutes($targetTempF, $chars);

        // Calculate wake-up time by shifting readyByTime back by maxHeatMinutes
        $wakeUpTime = $this->shiftTimeBack($readyByTime, (int) ceil($maxHeatMinutes), $timezone);

        // For IANA timezone path, store bare time + timezone in params
        if ($timezone !== null) {
            $bareTime = preg_match('/^\d{2}:\d{2}$/', $readyByTime) ? $readyByTime : substr($readyByTime, 0, 5);
            $scheduleParams = array_merge($params, [
                'ready_by_time' => $bareTime,
                'timezone' => $timezone,
            ]);
        } else {
            $scheduleParams = array_merge($params, ['ready_by_time' => $readyByTime]);
        }

        // Schedule with the wake-up endpoint and earlier cron time
        return $this->schedulerService->scheduleJob(
            'heat-to-target',
            $readyByTime,                    // display time (ready-by)
            recurring: true,
            params: $scheduleParams,
            endpointOverride: '/api/maintenance/dtdt-wakeup',
            cronTime: $wakeUpTime,           // actual cron fire time
            timezone: $timezone
        );
    }

    /**
     * Create a ONE-OFF ready-by override for a specific date.
     *
     * Mirrors createReadyBySchedule() but fires once: computes the worst-case
     * wake-up instant on $date (ready-by minus max heat time) and schedules a
     * single dtdt-wakeup cron. Used to override just the next run of a recurring
     * ready-by event while preserving its ready-by semantics.
     *
     * @param string $date Y-m-d override date (interpreted in $timezone)
     * @param string $readyByTime HH:MM wall-clock in $timezone
     * @param array $params Must include 'target_temp_f'; may include 'override_of'
     * @throws \RuntimeException if heating characteristics are not available
     */
    public function createReadyByOverride(string $date, string $readyByTime, array $params, ?string $timezone = null): array
    {
        $chars = $this->loadHeatingCharacteristics();

        $targetTempF = (float) ($params['target_temp_f'] ?? 103.0);
        $maxHeatMinutes = $this->calculateMaxHeatMinutes($targetTempF, $chars);

        $tz = new \DateTimeZone($timezone ?? TimeConverter::getSystemTimezone());
        $readyBy = new \DateTime("{$date} {$readyByTime}:00", $tz);
        $wakeUp = (clone $readyBy)->modify('-' . (int) ceil($maxHeatMinutes) . ' minutes');

        $scheduleParams = array_merge($params, ['ready_by_time' => $readyByTime]);
        if ($timezone !== null) {
            $scheduleParams['timezone'] = $timezone;
        }

        return $this->schedulerService->scheduleJob(
            'heat-to-target',
            $wakeUp->format(\DateTime::ATOM),
            recurring: false,
            params: $scheduleParams,
            endpointOverride: '/api/maintenance/dtdt-wakeup'
        );
    }

    /**
     * Reschedule a recurring ready-by job in place: the edited time is the new
     * READY-BY wall clock; the wake-up cron is recomputed from worst-case heating
     * (mirroring createReadyBySchedule) and handed to the scheduler's in-place
     * recurring reschedule, so the job id — and Home's override folding keyed on
     * it — survives.
     *
     * @param string $jobId The recurring ready-by job to move
     * @param string $newReadyByTime New ready-by time, bare "HH:MM"
     * @param float|null $targetTempF Optional new target temp
     * @throws \RuntimeException if heating characteristics are not available
     */
    public function rescheduleReadyBy(string $jobId, string $newReadyByTime, ?float $targetTempF = null): array
    {
        $chars = $this->loadHeatingCharacteristics();

        $job = $this->schedulerService->getJob($jobId);
        $tempForEstimate = $targetTempF
            ?? (float) ($job['params']['target_temp_f'] ?? 103.0);
        $maxHeatMinutes = $this->calculateMaxHeatMinutes($tempForEstimate, $chars);

        $timezone = $job['timezone'] ?? $job['params']['timezone'] ?? TimeConverter::getSystemTimezone();
        $wakeUpTime = $this->shiftTimeBack($newReadyByTime, (int) ceil($maxHeatMinutes), $timezone);

        return $this->schedulerService->rescheduleRecurring($jobId, $newReadyByTime, $targetTempF, $wakeUpTime);
    }

    /**
     * Is today's run of a recurring ready-by job already under way?
     *
     * True from the moment its wake-up cron fires until its ready-by time. In that
     * window the wake-up has already acted: it started the heat, scheduled a separate
     * one-off to start it later, or decided none was needed. Nothing done to the
     * recurring job now (pausing, skipping, even deleting it) reaches that run.
     *
     * The wake-up clock comes from the crontab, the only place it is stored.
     *
     * @param int|null $now Unix time to evaluate at (defaults to the real clock)
     * @return array{wakeup: \DateTimeImmutable, ready_by: \DateTimeImmutable}|null
     *         Both in the job's own timezone, ready for display; null when not in flight
     */
    public function findInFlightReadyByRun(string $jobId, ?int $now = null): ?array
    {
        $job = $this->schedulerService->getJob($jobId);
        $readyByTime = $job['params']['ready_by_time'] ?? null;
        if ($job === null || !($job['recurring'] ?? false) || $readyByTime === null) {
            return null;
        }

        $clock = $this->schedulerService->getDailyFireClock($jobId);
        if ($clock === null) {
            return null;
        }

        $now ??= time();
        $nowInstant = new \DateTimeImmutable('@' . $now);

        // The most recent wake-up at or before now (cron runs in the system timezone).
        $systemTz = new \DateTimeZone(TimeConverter::getSystemTimezone());
        $wakeup = $nowInstant->setTimezone($systemTz)->setTime($clock['hour'], $clock['minute']);
        if ($wakeup > $nowInstant) {
            $wakeup = $wakeup->modify('-1 day');
        }

        // The ready-by that wake-up serves: the first ready-by wall clock after it.
        $timezone = $job['timezone'] ?? $job['params']['timezone'] ?? null;
        if ($timezone !== null) {
            $displayTz = new \DateTimeZone($timezone);
        } elseif (preg_match('/^\d{2}:\d{2}([+-]\d{2}:\d{2})$/', $readyByTime, $m)) {
            $displayTz = new \DateTimeZone($m[1]); // legacy frozen offset
        } else {
            $displayTz = $systemTz;
        }
        [$readyHour, $readyMinute] = array_map('intval', explode(':', substr($readyByTime, 0, 5)));
        $wakeup = $wakeup->setTimezone($displayTz);
        $readyBy = $wakeup->setTime($readyHour, $readyMinute);
        if ($readyBy <= $wakeup) {
            $readyBy = $readyBy->modify('+1 day');
        }

        if ($nowInstant >= $readyBy) {
            return null;
        }

        return ['wakeup' => $wakeup, 'ready_by' => $readyBy];
    }

    /**
     * Handle a wake-up call from the DTDT cron job.
     *
     * Reads current temperature, projects cooling, and either starts heating
     * immediately or schedules a precision one-off cron for optimal start time.
     *
     * @param array $params Must include 'ready_by_time' and 'target_temp_f'
     * @return array Status response
     */
    public function handleWakeUp(array $params): array
    {
        $readyByTime = $params['ready_by_time'] ?? null;
        $targetTempF = (float) ($params['target_temp_f'] ?? 103.0);
        $timezone = $params['timezone'] ?? null;
        // This job's own heat mode. Absent (a job predating per-job mode) stays null so
        // the heat still inherits the global default when it starts.
        $dynamic = array_key_exists('dynamic', $params) && $params['dynamic'] !== null
            ? (bool) $params['dynamic']
            : null;

        if ($readyByTime === null) {
            return ['error' => 'Missing ready_by_time parameter'];
        }

        // Convert ready_by_time to today's Unix timestamp (next occurrence)
        $readyByTimestamp = $this->resolveNextOccurrence($readyByTime, $timezone);
        $now = time();

        // Try to read current temperature
        $temps = $this->calibratedTempService?->getTemperatures();
        $waterTempF = $temps['water_temp_f'] ?? null;
        $ambientTempF = $temps['ambient_temp_f'] ?? null;

        // Load heating characteristics
        $chars = $this->loadHeatingCharacteristicsOrNull();

        // Fallback: no data → start immediately (conservative)
        if ($waterTempF === null || $chars === null) {
            return $this->startImmediately(
                $targetTempF,
                'No temperature data or heating characteristics',
                $dynamic
            );
        }

        // All the timing below must aim at the temperature this heat will ACTUALLY
        // target. For an ambient-matched job that's the curve's answer, which on a cold
        // morning can sit well above the stored temp — projecting against the stored one
        // left the tub short of its ready-by time. The stored $targetTempF stays the
        // fallback written into the precision job's params; only the math moves.
        $projectedTargetF = $this->resolveProjectedTarget($targetTempF, $dynamic);

        // Already at target → nothing to do
        if ($waterTempF >= $projectedTargetF) {
            return [
                'status' => 'already_at_target',
                'water_temp_f' => $waterTempF,
                'target_temp_f' => $projectedTargetF,
            ];
        }

        // Project cooling to ready_by time
        $minutesRemaining = ($readyByTimestamp - $now) / 60.0;
        $coolingK = $chars['cooling_coefficient_k'] ?? $chars['max_cooling_k'] ?? 0.0;

        if ($ambientTempF !== null && $coolingK > 0 && $minutesRemaining > 0) {
            $projectedTempF = $ambientTempF + ($waterTempF - $ambientTempF) * exp(-$coolingK * $minutesRemaining);
        } else {
            $projectedTempF = $waterTempF; // No cooling projection possible
        }

        // If projected temp stays above target → no heating needed
        if ($projectedTempF >= $projectedTargetF) {
            return [
                'status' => 'stays_warm',
                'water_temp_f' => $waterTempF,
                'projected_temp_f' => round($projectedTempF, 1),
                'target_temp_f' => $projectedTargetF,
            ];
        }

        // Calculate heat time needed
        $velocity = $chars['heating_velocity_f_per_min'];
        $lag = $chars['startup_lag_minutes'] ?? 0;
        $heatMinutes = ($projectedTargetF - $projectedTempF) / $velocity + $lag;
        $startTimestamp = $readyByTimestamp - (int) ceil($heatMinutes * 60);

        // If start time is now or in the past → start immediately
        if ($startTimestamp <= $now) {
            return $this->startImmediately(
                $targetTempF,
                'Calculated start time is now or past',
                $dynamic
            );
        }

        // Schedule a precision one-off cron at the calculated start time
        $startDateTime = new \DateTime('@' . $startTimestamp);
        $startDateTime->setTimezone(new \DateTimeZone('UTC'));

        // The one-off stores the STATIC temp plus the mode — the curve is re-read when
        // the heat actually starts, not frozen here at wake-up.
        $precisionParams = ['target_temp_f' => $targetTempF];
        if ($dynamic !== null) {
            $precisionParams['dynamic'] = $dynamic;
        }

        $result = $this->schedulerService->scheduleJob(
            'heat-to-target',
            $startDateTime->format(\DateTime::ATOM),
            recurring: false,
            params: $precisionParams
        );

        return [
            'status' => 'precision_scheduled',
            'water_temp_f' => $waterTempF,
            'projected_temp_f' => round($projectedTempF, 1),
            'target_temp_f' => $projectedTargetF,
            'heat_minutes' => round($heatMinutes, 1),
            'start_time' => $startDateTime->format(\DateTime::ATOM),
            'jobId' => $result['jobId'],
        ];
    }

    /**
     * The temperature this heat will actually aim at, for lead-time math only.
     *
     * Only an explicitly ambient-matched job re-resolves; a job with no stored mode
     * ($dynamic === null) keeps the pre-per-job-mode behaviour, and a sensor-unavailable
     * projection falls back to the stored temp rather than dropping the heat.
     */
    private function resolveProjectedTarget(float $staticTargetF, ?bool $dynamic): float
    {
        if ($dynamic !== true) {
            return $staticTargetF;
        }

        $preview = $this->targetTemperatureService?->previewDynamicTarget();
        if ($preview === null || $preview['fallback']) {
            return $staticTargetF;
        }

        return (float) $preview['computed_target_f'];
    }

    /**
     * Calculate maximum heating time from worst-case cold start.
     *
     * @param float $targetTempF Target temperature
     * @param array $chars Heating characteristics with velocity and lag
     * @return float Minutes needed for worst-case heating
     */
    public function calculateMaxHeatMinutes(float $targetTempF, array $chars): float
    {
        $velocity = $chars['heating_velocity_f_per_min'];
        $lag = $chars['startup_lag_minutes'] ?? 0;

        return ($targetTempF - self::COLD_START_TEMP_F) / $velocity + $lag + self::SAFETY_MARGIN_MINUTES;
    }

    /**
     * Load heating characteristics from file, throw if not available.
     */
    private function loadHeatingCharacteristics(): array
    {
        $chars = $this->loadHeatingCharacteristicsOrNull();

        if ($chars === null) {
            throw new \RuntimeException(
                'No heating characteristics available. Generate heating characteristics first.'
            );
        }

        return $chars;
    }

    /**
     * Load heating characteristics from file, return null if not available.
     */
    private function loadHeatingCharacteristicsOrNull(): ?array
    {
        if (!file_exists($this->heatingCharsFile)) {
            return null;
        }

        $content = file_get_contents($this->heatingCharsFile);
        if ($content === false) {
            return null;
        }

        $data = json_decode($content, true);
        if (!is_array($data) || !isset($data['heating_velocity_f_per_min'])) {
            return null;
        }

        return $data;
    }

    /**
     * Shift a time string back by a number of minutes.
     *
     * @param string $time Time in HH:MM+/-HH:MM format (e.g., "06:30-08:00")
     * @param int $minutes Minutes to shift back
     * @return string Shifted time in same format
     */
    private function shiftTimeBack(string $time, int $minutes, ?string $timezone = null): string
    {
        if ($timezone !== null) {
            // DST-safe path: use IANA timezone with today's date
            $bareTime = preg_match('/^\d{2}:\d{2}$/', $time) ? $time : substr($time, 0, 5);
            $dt = new \DateTime("today {$bareTime}:00", new \DateTimeZone($timezone));
            $dt->modify("-{$minutes} minutes");
            return $dt->format('H:i');
        }

        // Legacy path: parse HH:MM+/-HH:MM format
        if (!preg_match('/^(\d{2}):(\d{2})([+-]\d{2}:\d{2})$/', $time, $m)) {
            throw new \InvalidArgumentException("Invalid time format: {$time}");
        }

        $hour = (int) $m[1];
        $minute = (int) $m[2];
        $offset = $m[3];

        $dt = new \DateTime("2030-01-01T{$hour}:{$minute}:00{$offset}");
        $dt->modify("-{$minutes} minutes");

        return $dt->format('H:i') . $offset;
    }

    /**
     * Resolve a time to the next occurrence as a Unix timestamp.
     *
     * When timezone is provided, uses IANA timezone for DST-safe resolution.
     * Otherwise falls back to frozen offset parsing (legacy).
     */
    private function resolveNextOccurrence(string $time, ?string $timezone = null): int
    {
        if ($timezone !== null) {
            // DST-safe: use IANA timezone with today's date
            $bareTime = preg_match('/^\d{2}:\d{2}$/', $time) ? $time : substr($time, 0, 5);
            $tz = new \DateTimeZone($timezone);
            $candidate = new \DateTime("today {$bareTime}:00", $tz);

            if ($candidate->getTimestamp() <= time()) {
                $candidate->modify('+1 day');
            }

            return $candidate->getTimestamp();
        }

        // Legacy path: parse HH:MM+/-HH:MM format
        if (!preg_match('/^(\d{2}):(\d{2})([+-]\d{2}:\d{2})$/', $time, $m)) {
            throw new \InvalidArgumentException("Invalid time format: {$time}");
        }

        $hour = (int) $m[1];
        $minute = (int) $m[2];
        $offset = $m[3];

        $today = new \DateTime('now', new \DateTimeZone('UTC'));
        $candidate = new \DateTime($today->format('Y-m-d') . "T{$hour}:{$minute}:00{$offset}");

        if ($candidate->getTimestamp() <= time()) {
            $candidate->modify('+1 day');
        }

        return $candidate->getTimestamp();
    }

    /**
     * Start heating immediately by calling TargetTemperatureService.
     *
     * @param bool|null $dynamic The job's heat mode; null inherits the global default
     */
    private function startImmediately(float $targetTempF, string $reason, ?bool $dynamic = null): array
    {
        if ($this->targetTemperatureService !== null) {
            $this->targetTemperatureService->start($targetTempF, $dynamic);
        }

        return [
            'status' => 'started_immediately',
            'target_temp_f' => $targetTempF,
            'reason' => $reason,
        ];
    }
}

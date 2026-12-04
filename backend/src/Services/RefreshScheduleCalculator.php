<?php

declare(strict_types=1);

namespace HotTub\Services;

/**
 * Decides how long the UI should wait before its next dashboard refresh.
 *
 * The backend already paces the ESP32 (60 s reports while heating, 300 s otherwise,
 * anchored to second :53). This paces the UI the same way, so the browser refreshes
 * just after fresh sensor data lands instead of polling blind:
 *
 *  1. Budget — the longest the UI may lag: 60 s heating, 600 s idle.
 *  2. Align — of the device's projected arrivals (last arrival + k × interval), take the
 *     LATEST one that still fits within budget + grace, and refresh GRACE seconds after it.
 *     The interval used is the one the device was last TOLD, because it only learns a new
 *     one when it reports: just after the heater turns on it is still on 300 s.
 *  3. No projection possible (no reading, or no stored interval) → the budget.
 *  4. A scheduled job firing sooner pulls the refresh to EVENT_BUFFER after it fires.
 *  5. Clamp to [MIN_DELAY, budget + GRACE].
 *
 * Pure: no clock, no I/O — every input is passed in.
 */
final class RefreshScheduleCalculator
{
    public const HEATER_ON_BUDGET_SECONDS = 60;
    public const HEATER_OFF_BUDGET_SECONDS = 600;
    /** Allowance for the report's network latency past its projected arrival. */
    public const ARRIVAL_GRACE_SECONDS = 5;
    /** How long after a scheduled job fires its effect should be visible (matches the UI's refreshBufferMs). */
    public const EVENT_BUFFER_SECONDS = 60;
    public const MIN_DELAY_SECONDS = 5;

    /**
     * @param int      $now            Current Unix time.
     * @param bool     $heaterOn       Current heater state.
     * @param int|null $lastReportAt   Unix time the last ESP32 report arrived, if any.
     * @param int|null $reportInterval Interval (s) that report's response told the device to use.
     * @param int[]    $jobTimes       Unix times scheduled jobs fire.
     * @return array{afterSeconds: int, reason: 'esp32_aligned'|'budget'|'scheduled_event'}
     */
    public function calculate(
        int $now,
        bool $heaterOn,
        ?int $lastReportAt,
        ?int $reportInterval,
        array $jobTimes
    ): array {
        $budget = $heaterOn ? self::HEATER_ON_BUDGET_SECONDS : self::HEATER_OFF_BUDGET_SECONDS;
        $earliest = $now + self::MIN_DELAY_SECONDS;

        $next = $now + $budget;
        $reason = 'budget';

        if ($lastReportAt !== null && $reportInterval !== null && $reportInterval > 0) {
            // Latest k ≥ 1 with lastReportAt + k·interval + GRACE ≤ now + budget + GRACE.
            $k = intdiv($now + $budget - $lastReportAt, $reportInterval);
            if ($k >= 1) {
                // max(): a report due right now (heater just on, device still on 300 s)
                // is caught at the floor rather than missed until the budget tick.
                $next = max($lastReportAt + $k * $reportInterval + self::ARRIVAL_GRACE_SECONDS, $earliest);
                $reason = 'esp32_aligned';
            }
        }

        foreach ($jobTimes as $jobTime) {
            $followUp = $jobTime + self::EVENT_BUFFER_SECONDS;
            if ($followUp > $now && $followUp < $next) {
                $next = max($followUp, $earliest);
                $reason = 'scheduled_event';
            }
        }

        $after = max(self::MIN_DELAY_SECONDS, min($budget + self::ARRIVAL_GRACE_SECONDS, $next - $now));

        return ['afterSeconds' => $after, 'reason' => $reason];
    }

    /**
     * Turn the jobs GET /api/schedule lists into the Unix times they fire.
     *
     * One-off jobs carry an ISO instant. Recurring jobs carry only a wall clock — "HH:MM"
     * in their IANA `timezone` (DST-safe), or the legacy "HH:MM±HH:MM" / bare "HH:MM"
     * (server timezone) — so they yield today's and tomorrow's occurrence: today's may
     * have fired moments ago and still want its follow-up refresh. Paused jobs never fire,
     * except at the one run a run-once lets through (`runOnceAt`).
     * Anything unparseable is skipped; a missed refresh hint is never worth an error.
     *
     * @param array<int, array<string, mixed>> $jobs
     * @return int[]
     */
    public static function fireTimesFromJobs(array $jobs, int $now): array
    {
        $times = [];
        foreach ($jobs as $job) {
            $scheduled = (string) ($job['scheduledTime'] ?? '');
            try {
                if (empty($job['recurring'])) {
                    if ($scheduled !== '') {
                        $times[] = (new \DateTimeImmutable($scheduled))->getTimestamp();
                    }
                    continue;
                }
                if (!empty($job['paused'])) {
                    // Paused jobs never fire — except the one run they're set to let through.
                    if (!empty($job['runOnce']) && !empty($job['runOnceAt'])) {
                        $times[] = (new \DateTimeImmutable((string) $job['runOnceAt']))->getTimestamp();
                    }
                    continue;
                }
                if (!preg_match('/^(\d{2}):(\d{2})(?::\d{2})?([+-]\d{2}:\d{2}|Z)?$/', $scheduled, $m)) {
                    continue;
                }
                $tz = new \DateTimeZone(match (true) {
                    isset($job['timezone']) => (string) $job['timezone'],
                    isset($m[3]) && $m[3] !== '' => $m[3] === 'Z' ? 'UTC' : $m[3],
                    default => date_default_timezone_get(),
                });
                $today = (new \DateTimeImmutable('@' . $now))
                    ->setTimezone($tz)
                    ->setTime((int) $m[1], (int) $m[2]);
                $times[] = $today->getTimestamp();
                $times[] = $today->modify('+1 day')->getTimestamp();
            } catch (\Exception) {
                continue;
            }
        }
        return $times;
    }
}

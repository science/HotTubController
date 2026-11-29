<?php

declare(strict_types=1);

namespace HotTub\Controllers;

use HotTub\Services\RefreshScheduleCalculator;

/**
 * GET /api/dashboard — everything the UI shows, in one consistent snapshot, plus how
 * long the UI should wait before asking again.
 *
 * Each section is exactly the body of the endpoint it mirrors (health, temperature/all,
 * schedule, equipment/heat-to-target), so the frontend reuses its existing types. The
 * sections are built independently: one that throws or returns an error status becomes
 * `{error}` while the rest still arrive with a 200, so one broken subsystem (say, an
 * unreadable crontab) never blanks the whole screen.
 *
 * This controller only composes. The section sources are injected as callables
 * returning the existing controllers' `{status, body}` envelopes, wired in index.php.
 */
class DashboardController
{
    /** @var callable(): array */
    private $health;
    /** @var callable(): array */
    private $temperatures;
    /** @var callable(): array */
    private $schedule;
    /** @var callable(): array */
    private $heatTarget;
    /** @var callable(): bool */
    private $heatTargetEnabled;
    /** @var callable(): ?array */
    private $reportTiming;
    /** @var callable(): int */
    private $clock;

    /**
     * @param callable(): array  $health            GET /api/health envelope
     * @param callable(): array  $temperatures      GET /api/temperature/all envelope
     * @param callable(): array  $schedule          GET /api/schedule envelope
     * @param callable(): array  $heatTarget        GET /api/equipment/heat-to-target envelope
     * @param callable(): bool   $heatTargetEnabled Whether heat-to-target mode is on
     * @param callable(): ?array $reportTiming      Latest raw ESP32 record (received_at, interval_seconds)
     * @param callable(): int|null $clock           Current Unix time (tests pin it)
     */
    public function __construct(
        callable $health,
        callable $temperatures,
        callable $schedule,
        callable $heatTarget,
        callable $heatTargetEnabled,
        callable $reportTiming,
        private RefreshScheduleCalculator $calculator,
        ?callable $clock = null,
    ) {
        $this->health = $health;
        $this->temperatures = $temperatures;
        $this->schedule = $schedule;
        $this->heatTarget = $heatTarget;
        $this->heatTargetEnabled = $heatTargetEnabled;
        $this->reportTiming = $reportTiming;
        $this->clock = $clock ?? 'time';
    }

    public function get(): array
    {
        $now = ($this->clock)();

        $health = $this->section($this->health);
        $temperatures = $this->section($this->temperatures);
        $schedule = $this->section($this->schedule);
        $heatTarget = $this->section(
            fn() => ($this->heatTargetEnabled)() ? ($this->heatTarget)() : ['status' => 200, 'body' => null]
        );

        return [
            'status' => 200,
            'body' => [
                'generatedAt' => date(DATE_ATOM, $now),
                'refresh' => $this->refresh($now, $health, $schedule),
                'health' => $health,
                'temperatures' => $temperatures,
                'schedule' => $schedule,
                'heatTarget' => $heatTarget,
            ],
        ];
    }

    /**
     * Unwrap one section's `{status, body}` envelope, turning a throw or an error status
     * into `{error}` so it can't take the other sections down with it.
     */
    private function section(callable $source): ?array
    {
        try {
            $envelope = $source();
            if (($envelope['status'] ?? 500) >= 400) {
                return ['error' => $envelope['body']['error'] ?? 'Request failed'];
            }
            return $envelope['body'];
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * @return array{afterSeconds: int, reason: string}
     */
    private function refresh(int $now, ?array $health, ?array $schedule): array
    {
        // Unknown heater state (health failed) is treated as off: the idle budget still
        // guarantees a refresh within 10 minutes.
        $heaterOn = ($health['equipmentStatus']['heater']['on'] ?? false) === true;

        try {
            $timing = ($this->reportTiming)();
        } catch (\Throwable) {
            $timing = null;
        }
        $lastReportAt = isset($timing['received_at']) ? (int) $timing['received_at'] : null;
        $interval = isset($timing['interval_seconds']) ? (int) $timing['interval_seconds'] : null;

        $jobs = is_array($schedule['jobs'] ?? null) ? $schedule['jobs'] : [];

        return $this->calculator->calculate(
            $now,
            $heaterOn,
            $lastReportAt,
            $interval,
            RefreshScheduleCalculator::fireTimesFromJobs($jobs, $now)
        );
    }
}

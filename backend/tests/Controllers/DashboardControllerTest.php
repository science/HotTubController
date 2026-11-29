<?php

declare(strict_types=1);

namespace HotTub\Tests\Controllers;

use HotTub\Controllers\DashboardController;
use HotTub\Services\RefreshScheduleCalculator;
use PHPUnit\Framework\TestCase;

/**
 * GET /api/dashboard: one snapshot of everything the UI shows, plus how long to wait
 * before asking again. Each section is the body of the endpoint it mirrors; one failing
 * section must not take the others down.
 */
class DashboardControllerTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private array $health;
    private array $temperatures;
    private array $schedule;
    private array $heatTarget;
    private bool $heatTargetEnabled;
    private ?array $reportTiming;
    private ?\Throwable $scheduleThrows = null;

    protected function setUp(): void
    {
        $this->health = ['status' => 200, 'body' => [
            'status' => 'ok',
            'equipmentStatus' => [
                'heater' => ['on' => false, 'lastChangedAt' => null],
                'pump' => ['on' => false, 'lastChangedAt' => null],
            ],
            'heatTargetSettings' => ['enabled' => true, 'target_temp_f' => 103.0],
        ]];
        $this->temperatures = ['status' => 200, 'body' => ['esp32' => ['water_temp_f' => 101.2]]];
        $this->schedule = ['status' => 200, 'body' => ['jobs' => []]];
        $this->heatTarget = ['status' => 200, 'body' => ['active' => false, 'eta' => null]];
        $this->heatTargetEnabled = true;
        $this->reportTiming = null;
    }

    private function controller(): DashboardController
    {
        return new DashboardController(
            health: fn() => $this->health,
            temperatures: fn() => $this->temperatures,
            schedule: function () {
                if ($this->scheduleThrows !== null) {
                    throw $this->scheduleThrows;
                }
                return $this->schedule;
            },
            heatTarget: fn() => $this->heatTarget,
            heatTargetEnabled: fn() => $this->heatTargetEnabled,
            reportTiming: fn() => $this->reportTiming,
            calculator: new RefreshScheduleCalculator(),
            clock: fn() => self::NOW,
        );
    }

    public function testReturnsEverySectionAsTheBodyOfTheEndpointItMirrors(): void
    {
        $result = $this->controller()->get();

        $this->assertSame(200, $result['status']);
        $body = $result['body'];
        $this->assertSame($this->health['body'], $body['health']);
        $this->assertSame($this->temperatures['body'], $body['temperatures']);
        $this->assertSame($this->schedule['body'], $body['schedule']);
        $this->assertSame($this->heatTarget['body'], $body['heatTarget']);
        $this->assertSame(date(DATE_ATOM, self::NOW), $body['generatedAt']);
    }

    public function testHeatTargetIsNullWhenHeatToTargetIsOff(): void
    {
        $this->heatTargetEnabled = false;

        $this->assertNull($this->controller()->get()['body']['heatTarget']);
    }

    public function testAFailingSectionCarriesAnErrorWhileTheRestStillArrive(): void
    {
        $this->scheduleThrows = new \RuntimeException('crontab unreadable');

        $result = $this->controller()->get();

        $this->assertSame(200, $result['status']);
        $this->assertSame(['error' => 'crontab unreadable'], $result['body']['schedule']);
        $this->assertSame($this->temperatures['body'], $result['body']['temperatures']);
        $this->assertSame($this->health['body'], $result['body']['health']);
    }

    public function testASectionReturningAnErrorStatusIsReportedAsThatSectionsError(): void
    {
        $this->schedule = ['status' => 500, 'body' => ['error' => 'Failed to list jobs: boom']];

        $result = $this->controller()->get();

        $this->assertSame(['error' => 'Failed to list jobs: boom'], $result['body']['schedule']);
    }

    public function testRefreshUsesTheBudgetWhenThereIsNoReading(): void
    {
        $refresh = $this->controller()->get()['body']['refresh'];

        $this->assertSame(['afterSeconds' => 600, 'reason' => 'budget'], $refresh);
    }

    public function testRefreshFollowsTheHeaterAndTheDevicesReportTiming(): void
    {
        $this->health['body']['equipmentStatus']['heater']['on'] = true;
        $this->reportTiming = ['received_at' => self::NOW - 20, 'interval_seconds' => 60];

        $refresh = $this->controller()->get()['body']['refresh'];

        $this->assertSame(['afterSeconds' => 45, 'reason' => 'esp32_aligned'], $refresh);
    }

    public function testRefreshIsPulledInByAnUpcomingScheduledJob(): void
    {
        $this->schedule['body']['jobs'] = [[
            'jobId' => 'job-1',
            'recurring' => false,
            'scheduledTime' => date(DATE_ATOM, self::NOW + 120),
        ]];

        $refresh = $this->controller()->get()['body']['refresh'];

        $this->assertSame(['afterSeconds' => 180, 'reason' => 'scheduled_event'], $refresh);
    }

    public function testRefreshIsStillComputedWhenHealthAndScheduleFail(): void
    {
        $this->health = ['status' => 500, 'body' => ['error' => 'x']];
        $this->scheduleThrows = new \RuntimeException('y');

        $refresh = $this->controller()->get()['body']['refresh'];

        // Heater state unknown → treated as off → idle budget.
        $this->assertSame(['afterSeconds' => 600, 'reason' => 'budget'], $refresh);
    }
}

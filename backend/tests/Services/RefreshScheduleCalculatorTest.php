<?php

declare(strict_types=1);

namespace HotTub\Tests\Services;

use HotTub\Services\RefreshScheduleCalculator;
use PHPUnit\Framework\TestCase;

/**
 * The dashboard tells the UI how long to wait before its next refresh, the same way
 * the ESP32 is told its reporting interval. The aim: refresh just after fresh sensor
 * data lands, never lag more than the budget (1 min heating, 10 min idle), and never
 * sleep through a scheduled event.
 */
class RefreshScheduleCalculatorTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private RefreshScheduleCalculator $calc;

    protected function setUp(): void
    {
        $this->calc = new RefreshScheduleCalculator();
    }

    public function testHeaterOnWithOneMinuteReportsLandsJustAfterTheNextReport(): void
    {
        // Last report 20 s ago, every 60 s → next lands in 40 s; refresh 5 s after it.
        $r = $this->calc->calculate(self::NOW, true, self::NOW - 20, 60, []);

        $this->assertSame(45, $r['afterSeconds']);
        $this->assertSame('esp32_aligned', $r['reason']);
    }

    public function testHeaterOnReportThatJustArrivedStillAlignsToTheNextOne(): void
    {
        // Arrived 3 s ago → next lands in 57 s, refresh at 62 s (inside budget + grace),
        // rather than a budget tick at 60 s that would beat the data by a few seconds.
        $r = $this->calc->calculate(self::NOW, true, self::NOW - 3, 60, []);

        $this->assertSame(62, $r['afterSeconds']);
        $this->assertSame('esp32_aligned', $r['reason']);
    }

    public function testHeaterOffPicksTheLatestReportWithinTenMinutes(): void
    {
        // Every 300 s, last 100 s ago → arrivals in 200 s and 500 s; take the later one.
        $r = $this->calc->calculate(self::NOW, false, self::NOW - 100, 300, []);

        $this->assertSame(505, $r['afterSeconds']);
        $this->assertSame('esp32_aligned', $r['reason']);
    }

    public function testHeaterJustTurnedOnWhileDeviceIsStillOnFiveMinutesFallsBackToTheBudget(): void
    {
        // The device learns its 60 s interval only at its next report, 200 s away.
        // Nothing lands within the minute, so refresh at the 60 s budget anyway.
        $r = $this->calc->calculate(self::NOW, true, self::NOW - 100, 300, []);

        $this->assertSame(60, $r['afterSeconds']);
        $this->assertSame('budget', $r['reason']);
    }

    public function testNoReadingUsesTheFullBudget(): void
    {
        $this->assertSame(
            ['afterSeconds' => 600, 'reason' => 'budget'],
            $this->calc->calculate(self::NOW, false, null, null, [])
        );
        $this->assertSame(
            ['afterSeconds' => 60, 'reason' => 'budget'],
            $this->calc->calculate(self::NOW, true, null, null, [])
        );
    }

    public function testRecordWithoutAStoredIntervalUsesTheFullBudget(): void
    {
        // Readings written before interval_seconds was stored.
        $r = $this->calc->calculate(self::NOW, false, self::NOW - 100, null, []);

        $this->assertSame(['afterSeconds' => 600, 'reason' => 'budget'], $r);
    }

    public function testScheduledJobFiringSoonerPullsTheRefreshToAMinuteAfterIt(): void
    {
        // Idle, next aligned refresh in 505 s, but a heat fires in 120 s.
        $r = $this->calc->calculate(self::NOW, false, self::NOW - 100, 300, [self::NOW + 120]);

        $this->assertSame(180, $r['afterSeconds']);
        $this->assertSame('scheduled_event', $r['reason']);
    }

    public function testScheduledJobLaterThanTheChosenRefreshIsIgnored(): void
    {
        $r = $this->calc->calculate(self::NOW, false, self::NOW - 100, 300, [self::NOW + 3600]);

        $this->assertSame(505, $r['afterSeconds']);
        $this->assertSame('esp32_aligned', $r['reason']);
    }

    public function testEarliestUpcomingJobWins(): void
    {
        $r = $this->calc->calculate(
            self::NOW,
            false,
            null,
            null,
            [self::NOW + 400, self::NOW + 200, self::NOW + 3000]
        );

        $this->assertSame(260, $r['afterSeconds']);
        $this->assertSame('scheduled_event', $r['reason']);
    }

    public function testJobThatFiredLongAgoIsIgnored(): void
    {
        $r = $this->calc->calculate(self::NOW, false, null, null, [self::NOW - 3600]);

        $this->assertSame(['afterSeconds' => 600, 'reason' => 'budget'], $r);
    }

    public function testJobThatFiredMomentsAgoStillGetsItsFollowUpRefresh(): void
    {
        // Fired 30 s ago; its effect should be visible 60 s after firing → 30 s from now.
        $r = $this->calc->calculate(self::NOW, false, null, null, [self::NOW - 30]);

        $this->assertSame(30, $r['afterSeconds']);
        $this->assertSame('scheduled_event', $r['reason']);
    }

    public function testDeviceOverdueByHoursStillRefreshesWithinTheBudget(): void
    {
        // Offline sensor: projections keep marching along the old grid — harmless,
        // because the budget still caps the wait.
        $r = $this->calc->calculate(self::NOW, false, self::NOW - 10_000, 300, []);

        $this->assertGreaterThanOrEqual(5, $r['afterSeconds']);
        $this->assertLessThanOrEqual(605, $r['afterSeconds']);
        // Still on the device's grid: (10 000 + after − 5) is a multiple of 300.
        $this->assertSame(0, (10_000 + $r['afterSeconds'] - 5) % 300);
    }

    public function testNeverAsksForARefreshSoonerThanFiveSeconds(): void
    {
        // Job fired 58 s ago → follow-up due in 2 s; clamp to 5.
        $r = $this->calc->calculate(self::NOW, false, null, null, [self::NOW - 58]);

        $this->assertSame(5, $r['afterSeconds']);
    }

    // ========== fireTimesFromJobs: the listed jobs → Unix fire times ==========

    public function testOneOffJobFiresAtItsScheduledInstant(): void
    {
        $times = RefreshScheduleCalculator::fireTimesFromJobs(
            [['jobId' => 'job-1', 'recurring' => false, 'scheduledTime' => '2027-01-15T14:30:00+00:00']],
            self::NOW
        );

        $this->assertSame([strtotime('2027-01-15T14:30:00+00:00')], $times);
    }

    public function testRecurringJobYieldsTodaysAndTomorrowsOccurrenceInItsTimezone(): void
    {
        // Today's occurrence may already have passed (the calculator still wants it if it
        // fired within the last minute); tomorrow's covers the not-yet-fired case.
        $now = (new \DateTime('2027-01-15 12:00:00', new \DateTimeZone('America/Los_Angeles')))->getTimestamp();

        $times = RefreshScheduleCalculator::fireTimesFromJobs(
            [[
                'jobId' => 'rec-1',
                'recurring' => true,
                'scheduledTime' => '06:30',
                'timezone' => 'America/Los_Angeles',
            ]],
            $now
        );

        $tz = new \DateTimeZone('America/Los_Angeles');
        $this->assertSame([
            (new \DateTime('2027-01-15 06:30:00', $tz))->getTimestamp(),
            (new \DateTime('2027-01-16 06:30:00', $tz))->getTimestamp(),
        ], $times);
    }

    public function testRecurringJobInLegacyFrozenOffsetFormat(): void
    {
        $now = strtotime('2027-01-15T12:00:00+00:00');

        $times = RefreshScheduleCalculator::fireTimesFromJobs(
            [['jobId' => 'rec-2', 'recurring' => true, 'scheduledTime' => '14:30+00:00']],
            $now
        );

        $this->assertSame([
            strtotime('2027-01-15T14:30:00+00:00'),
            strtotime('2027-01-16T14:30:00+00:00'),
        ], $times);
    }

    public function testPausedRecurringJobNeverFires(): void
    {
        $times = RefreshScheduleCalculator::fireTimesFromJobs(
            [['jobId' => 'rec-3', 'recurring' => true, 'paused' => true,
              'scheduledTime' => '06:30', 'timezone' => 'America/Los_Angeles']],
            self::NOW
        );

        $this->assertSame([], $times);
    }

    public function testPausedJobSetToRunOnceFiresAtItsRunOnceTime(): void
    {
        // It is paused, but its one run is real: the refresh should follow it.
        $times = RefreshScheduleCalculator::fireTimesFromJobs(
            [['jobId' => 'rec-4', 'recurring' => true, 'paused' => true,
              'runOnce' => true, 'runOnceAt' => '2026-12-04T07:00:00-08:00',
              'scheduledTime' => '07:00', 'timezone' => 'America/Los_Angeles']],
            self::NOW
        );

        $this->assertSame([(new \DateTimeImmutable('2026-12-04T07:00:00-08:00'))->getTimestamp()], $times);
    }

    public function testUnparseableJobTimesAreIgnored(): void
    {
        $times = RefreshScheduleCalculator::fireTimesFromJobs(
            [
                ['jobId' => 'job-x', 'recurring' => false, 'scheduledTime' => ''],
                ['jobId' => 'rec-x', 'recurring' => true, 'scheduledTime' => 'garbage'],
                ['jobId' => 'rec-y', 'recurring' => true, 'scheduledTime' => '06:30', 'timezone' => 'Not/AZone'],
            ],
            self::NOW
        );

        $this->assertSame([], $times);
    }

    public function testImminentReportIsCaughtAtTheFiveSecondFloor(): void
    {
        // Heater just on, device still on 300 s, its report due 2 s ago (+5 s grace = 3 s
        // from now). Waiting the 60 s budget would waste it; refresh at the 5 s floor.
        // Bounded: this can happen at most once per device interval.
        $r = $this->calc->calculate(self::NOW, true, self::NOW - 302, 300, []);

        $this->assertSame(5, $r['afterSeconds']);
        $this->assertSame('esp32_aligned', $r['reason']);
    }
}

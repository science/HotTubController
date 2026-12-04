<?php

declare(strict_types=1);

namespace HotTub\Tests\Services;

use HotTub\Services\SchedulerService;
use HotTub\Services\TimeConverter;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * "Run once" on a paused recurring job: the inverse of a skip.
 *
 * A skip is a dated token that stops ONE run of an active job; a run-once is a dated
 * token that lets ONE run of a paused job through. cron-runner.sh compares the token's
 * run_date with `date +%Y-%m-%d` on the server, so the date must be the date the cron
 * ACTUALLY fires, in the SYSTEM timezone — read from the crontab, not derived from the
 * job's displayed scheduledTime. Production is the case these tests pin: the server runs
 * on Eastern time, the household's jobs on Pacific, and a ready-by job's cron fires at
 * its wake-up, hours before the ready-by time it displays.
 */
class SchedulerRunOnceTest extends TestCase
{
    private const LA = 'America/Los_Angeles';
    private const NY = 'America/New_York';

    private string $baseDir;
    private string $stateDir;
    private MockCrontabAdapter $crontab;
    private SchedulerService $scheduler;

    protected function setUp(): void
    {
        // Mirror production: cron runs in Eastern time.
        $this->setSystemTimezone(self::NY);

        $this->baseDir = sys_get_temp_dir() . '/run-once-test-' . uniqid();
        $jobsDir = $this->baseDir . '/scheduled-jobs';
        $this->stateDir = $this->baseDir . '/state';
        mkdir($jobsDir, 0755, true);
        mkdir($this->stateDir, 0755, true);

        $this->crontab = new MockCrontabAdapter();
        $this->scheduler = new SchedulerService(
            $jobsDir,
            '/var/www/backend/storage/bin/cron-runner.sh',
            'https://example.com/tub/backend/public',
            $this->crontab,
            null,
            null,
            null,
            $this->stateDir
        );
    }

    protected function tearDown(): void
    {
        TimeConverter::clearTimezoneCache();
        foreach (['scheduled-jobs', 'state'] as $sub) {
            foreach (glob($this->baseDir . '/' . $sub . '/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($this->baseDir . '/' . $sub);
        }
        @rmdir($this->baseDir);
    }

    private function setSystemTimezone(string $tz): void
    {
        $prop = new \ReflectionProperty(TimeConverter::class, 'systemTimezoneCache');
        $prop->setAccessible(true);
        $prop->setValue(null, $tz);
    }

    private static function at(string $local, string $tz = self::LA): int
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone($tz)))->getTimestamp();
    }

    /** A daily 06:30 Pacific heat — its cron fires at 9:30 Eastern. */
    private function pausedDailyHeat(): string
    {
        $job = $this->scheduler->scheduleJob(
            'heat-to-target',
            '06:30',
            recurring: true,
            params: ['target_temp_f' => 102.0],
            timezone: self::LA
        );
        $this->scheduler->pauseJob($job['jobId']);
        return $job['jobId'];
    }

    /** A ready-by-07:00 Pacific job whose wake-up cron fires at 05:06 Pacific (8:06 Eastern). */
    private function pausedReadyBy(string $readyBy = '07:00', string $wakeup = '05:06'): string
    {
        $job = $this->scheduler->scheduleJob(
            'heat-to-target',
            $readyBy,
            recurring: true,
            params: ['target_temp_f' => 102.0, 'ready_by_time' => $readyBy, 'timezone' => self::LA],
            endpointOverride: '/api/maintenance/dtdt-wakeup',
            cronTime: $wakeup,
            timezone: self::LA
        );
        $this->scheduler->pauseJob($job['jobId']);
        return $job['jobId'];
    }

    private function tokenFile(string $jobId): string
    {
        return $this->stateDir . '/run-once-' . $jobId . '.json';
    }

    private function token(string $jobId): array
    {
        return json_decode((string) file_get_contents($this->tokenFile($jobId)), true);
    }

    // ========== Token date: the server-local date the cron actually fires ==========

    public function testTokenIsDatedTodayWhenTodaysFireIsStillAhead(): void
    {
        $jobId = $this->pausedDailyHeat();

        $this->scheduler->runOnceWhilePaused($jobId, self::at('2026-12-03 05:00'));

        $token = $this->token($jobId);
        $this->assertSame('2026-12-03', $token['run_date']);
        $this->assertSame('2026-12-03 09:30', (new \DateTimeImmutable($token['fire_at']))
            ->setTimezone(new \DateTimeZone(self::NY))->format('Y-m-d H:i'));
    }

    public function testTokenIsDatedTomorrowWhenTodaysFireHasPassed(): void
    {
        $jobId = $this->pausedDailyHeat();

        $this->scheduler->runOnceWhilePaused($jobId, self::at('2026-12-03 06:31'));

        $this->assertSame('2026-12-04', $this->token($jobId)['run_date']);
    }

    public function testTokenFollowsTheServerClockNotTheJobsDisplayedClock(): void
    {
        // 06:30 Pacific is 09:30 Eastern. At 07:00 Eastern the displayed "06:30" read
        // as server time has passed, but the real fire is still 2.5 hours away.
        $jobId = $this->pausedDailyHeat();

        $this->scheduler->runOnceWhilePaused($jobId, self::at('2026-12-03 07:00', self::NY));

        $this->assertSame('2026-12-03', $this->token($jobId)['run_date']);
    }

    public function testTokenUsesTheServerDateWhenTheFireCrossesMidnightThere(): void
    {
        // 22:00 Pacific is 01:00 Eastern the NEXT day — cron-runner.sh compares
        // against that server-local date.
        $job = $this->scheduler->scheduleJob('heater-off', '22:00', recurring: true, timezone: self::LA);
        $this->scheduler->pauseJob($job['jobId']);

        $this->scheduler->runOnceWhilePaused($job['jobId'], self::at('2026-12-03 15:00'));

        $this->assertSame('2026-12-04', $this->token($job['jobId'])['run_date']);
    }

    public function testReadyByTokenIsDatedByTheWakeupNotTheReadyByTime(): void
    {
        $jobId = $this->pausedReadyBy('07:00', '05:06');

        // 05:03 Pacific: today's wake-up (05:06) is still ahead.
        $this->scheduler->runOnceWhilePaused($jobId, self::at('2026-12-03 05:03'));
        $this->assertSame('2026-12-03', $this->token($jobId)['run_date']);
    }

    public function testReadyByAfterTheWakeupRunsTomorrowEvenBeforeTheReadyByTime(): void
    {
        // 06:00 Pacific: the ready-by (07:00) is still ahead, but today's wake-up
        // already fired while paused and did nothing. The next run is tomorrow's.
        $jobId = $this->pausedReadyBy('07:00', '05:06');

        $this->scheduler->runOnceWhilePaused($jobId, self::at('2026-12-03 06:00'));

        $token = $this->token($jobId);
        $this->assertSame('2026-12-04', $token['run_date']);
        $this->assertSame('2026-12-04 07:00', (new \DateTimeImmutable($token['run_at']))
            ->setTimezone(new \DateTimeZone(self::LA))->format('Y-m-d H:i'));
    }

    public function testRunAtIsTheReadyByTimeForAReadyByJob(): void
    {
        $jobId = $this->pausedReadyBy('07:00', '05:06');

        $result = $this->scheduler->runOnceWhilePaused($jobId, self::at('2026-12-03 04:00'));

        $runAt = (new \DateTimeImmutable($result['run_at']))->setTimezone(new \DateTimeZone(self::LA));
        $this->assertSame('2026-12-03 07:00', $runAt->format('Y-m-d H:i'));
    }

    public function testRunAtForAReadyByWhoseWakeupIsTheEveningBefore(): void
    {
        // Ready by 00:30; wake-up 22:40 the evening before.
        $jobId = $this->pausedReadyBy('00:30', '22:40');

        $result = $this->scheduler->runOnceWhilePaused($jobId, self::at('2026-12-03 20:00'));

        $runAt = (new \DateTimeImmutable($result['run_at']))->setTimezone(new \DateTimeZone(self::LA));
        $this->assertSame('2026-12-04 00:30', $runAt->format('Y-m-d H:i'));
        // The wake-up is 22:40 Pacific = 01:40 Eastern on the 4th.
        $this->assertSame('2026-12-04', $result['run_date']);
    }

    public function testRunAtIsTheFireTimeForAStartAtJob(): void
    {
        $jobId = $this->pausedDailyHeat();

        $result = $this->scheduler->runOnceWhilePaused($jobId, self::at('2026-12-03 05:00'));

        $runAt = (new \DateTimeImmutable($result['run_at']))->setTimezone(new \DateTimeZone(self::LA));
        $this->assertSame('2026-12-03 06:30', $runAt->format('Y-m-d H:i'));
    }

    // ========== Preconditions ==========

    public function testRefusesAJobThatIsNotPaused(): void
    {
        $job = $this->scheduler->scheduleJob('heater-on', '06:30', recurring: true, timezone: self::LA);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not paused');
        $this->scheduler->runOnceWhilePaused($job['jobId']);
    }

    public function testRefusesAOneOffJob(): void
    {
        $job = $this->scheduler->scheduleJob('heater-on', '2030-12-11T06:30:00-08:00');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('recurring');
        $this->scheduler->runOnceWhilePaused($job['jobId']);
    }

    public function testRefusesAMissingJob(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not found');
        $this->scheduler->runOnceWhilePaused('rec-nope0000');
    }

    public function testRefusesWhenAlreadySetToRunOnce(): void
    {
        $jobId = $this->pausedDailyHeat();
        $this->scheduler->runOnceWhilePaused($jobId);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already');
        $this->scheduler->runOnceWhilePaused($jobId);
    }

    public function testReplacesAStaleTokenInsteadOfRefusing(): void
    {
        // A token whose fire time passed long ago was never consumed (e.g. the server
        // was down). It's dead — it must not block a fresh run-once.
        $jobId = $this->pausedDailyHeat();
        file_put_contents($this->tokenFile($jobId), json_encode([
            'run_date' => '2026-11-01',
            'fire_at' => '2026-11-01T09:30:00-04:00',
            'run_at' => '2026-11-01T06:30:00-07:00',
        ]));

        $this->scheduler->runOnceWhilePaused($jobId, self::at('2026-12-03 05:00'));

        $this->assertSame('2026-12-03', $this->token($jobId)['run_date']);
    }

    public function testFailsClosedWithoutACrontabEntry(): void
    {
        // No crontab line → no way to know the fire date. Refuse rather than write a
        // token that might never match.
        $jobId = $this->pausedDailyHeat();
        $this->crontab->removeByPattern('HOTTUB:' . $jobId);

        try {
            $this->scheduler->runOnceWhilePaused($jobId);
            $this->fail('Expected a RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(InvalidArgumentException::class, $e);
        }
        $this->assertFileDoesNotExist($this->tokenFile($jobId));
    }

    // ========== Lifecycle: every way out of "paused" removes the token ==========

    public function testCancelRunOnceRemovesTheToken(): void
    {
        $jobId = $this->pausedDailyHeat();
        $this->scheduler->runOnceWhilePaused($jobId);

        $this->scheduler->cancelRunOnce($jobId);

        $this->assertFileDoesNotExist($this->tokenFile($jobId));
        $this->assertTrue($this->scheduler->isPaused($jobId), 'Cancelling the run-once leaves the pause');
    }

    public function testCancelRunOnceRefusesWhenNoneIsSet(): void
    {
        $jobId = $this->pausedDailyHeat();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not set to run once');
        $this->scheduler->cancelRunOnce($jobId);
    }

    public function testResumeRemovesTheToken(): void
    {
        // Resumed jobs run every day anyway; a leftover token would only resurface,
        // misleadingly, if the job were paused again.
        $jobId = $this->pausedDailyHeat();
        $this->scheduler->runOnceWhilePaused($jobId);

        $this->scheduler->resumeJob($jobId);

        $this->assertFileDoesNotExist($this->tokenFile($jobId));
    }

    public function testPauseDropsALeftoverToken(): void
    {
        $job = $this->scheduler->scheduleJob('heater-on', '06:30', recurring: true, timezone: self::LA);
        file_put_contents($this->tokenFile($job['jobId']), json_encode(['run_date' => '2099-01-01']));

        $this->scheduler->pauseJob($job['jobId']);

        $this->assertFileDoesNotExist($this->tokenFile($job['jobId']));
    }

    public function testCancelJobRemovesTheToken(): void
    {
        $jobId = $this->pausedDailyHeat();
        $this->scheduler->runOnceWhilePaused($jobId);

        $this->scheduler->cancelJob($jobId);

        $this->assertFileDoesNotExist($this->tokenFile($jobId));
    }

    // ========== Rescheduling moves the fire, so the token is re-dated ==========

    public function testRescheduleRedatesAPendingToken(): void
    {
        // Set to run once tonight at 18:00; then moved to 06:00. Today's 06:00 has
        // passed, so the one run is now tomorrow's — a token left dated today would be
        // thrown away by tomorrow's cron and the run silently lost.
        $job = $this->scheduler->scheduleJob('heater-on', '18:00', recurring: true, timezone: self::LA);
        $this->scheduler->pauseJob($job['jobId']);
        $this->scheduler->runOnceWhilePaused($job['jobId'], time());
        $before = $this->token($job['jobId']);

        $this->scheduler->rescheduleRecurring($job['jobId'], '06:00');

        $after = $this->token($job['jobId']);
        $expected = $this->scheduler->nextDailyFire($job['jobId']);
        $this->assertNotNull($expected);
        $this->assertSame($expected->format('Y-m-d'), $after['run_date']);
        $this->assertNotSame($before['fire_at'], $after['fire_at']);
        $this->assertSame('06:00', (new \DateTimeImmutable($after['run_at']))
            ->setTimezone(new \DateTimeZone(self::LA))->format('H:i'));
    }

    public function testRescheduleLeavesAPausedJobWithoutATokenAlone(): void
    {
        $jobId = $this->pausedDailyHeat();

        $this->scheduler->rescheduleRecurring($jobId, '07:00');

        $this->assertFileDoesNotExist($this->tokenFile($jobId));
    }

    // ========== Listing ==========

    public function testListReportsAPendingRunOnce(): void
    {
        $jobId = $this->pausedDailyHeat();
        $result = $this->scheduler->runOnceWhilePaused($jobId);

        $job = $this->findListed($jobId);

        $this->assertTrue($job['paused']);
        $this->assertTrue($job['runOnce']);
        $this->assertSame($result['run_at'], $job['runOnceAt']);
    }

    public function testListReportsNoRunOnceForAStaleToken(): void
    {
        $jobId = $this->pausedDailyHeat();
        file_put_contents($this->tokenFile($jobId), json_encode([
            'run_date' => '2026-11-01',
            'fire_at' => '2026-11-01T09:30:00-04:00',
            'run_at' => '2026-11-01T06:30:00-07:00',
        ]));

        $job = $this->findListed($jobId);

        $this->assertFalse($job['runOnce']);
        $this->assertArrayNotHasKey('runOnceAt', $job);
    }

    public function testListIgnoresATokenOnAJobThatIsNotPaused(): void
    {
        // cron-runner.sh only looks for the token inside its pause check, so a token on
        // an active job does nothing — and must not be reported as if it did.
        $job = $this->scheduler->scheduleJob('heater-on', '06:30', recurring: true, timezone: self::LA);
        file_put_contents($this->tokenFile($job['jobId']), json_encode([
            'run_date' => '2099-01-01',
            'fire_at' => '2099-01-01T09:30:00-05:00',
            'run_at' => '2099-01-01T06:30:00-08:00',
        ]));

        $this->assertFalse($this->findListed($job['jobId'])['runOnce']);
    }

    private function findListed(string $jobId): array
    {
        foreach ($this->scheduler->listJobs() as $job) {
            if ($job['jobId'] === $jobId) {
                return $job;
            }
        }
        $this->fail("Job {$jobId} not listed");
    }
}

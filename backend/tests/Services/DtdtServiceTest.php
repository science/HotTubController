<?php

declare(strict_types=1);

namespace HotTub\Tests\Services;

use PHPUnit\Framework\TestCase;
use HotTub\Services\DtdtService;
use HotTub\Services\SchedulerService;
use HotTub\Services\TargetTemperatureService;
use HotTub\Services\Esp32CalibratedTemperatureService;
use HotTub\Services\TimeConverter;

class DtdtServiceTest extends TestCase
{
    private string $heatingCharsFile;
    private string $jobsDir;
    private MockCrontabAdapter $crontabAdapter;
    private SchedulerService $schedulerService;
    private string $cronRunnerPath;
    private string $apiBaseUrl;

    protected function setUp(): void
    {
        $this->heatingCharsFile = sys_get_temp_dir() . '/test_heating_chars_' . uniqid() . '.json';
        $this->jobsDir = sys_get_temp_dir() . '/dtdt-test-jobs-' . uniqid();
        mkdir($this->jobsDir, 0755, true);

        $this->crontabAdapter = new MockCrontabAdapter();

        $this->cronRunnerPath = '/var/www/backend/storage/bin/cron-runner.sh';
        $this->apiBaseUrl = 'https://example.com/tub/backend/public';

        $this->schedulerService = new SchedulerService(
            $this->jobsDir,
            $this->cronRunnerPath,
            $this->apiBaseUrl,
            $this->crontabAdapter
        );
    }

    protected function tearDown(): void
    {
        if (file_exists($this->heatingCharsFile)) {
            unlink($this->heatingCharsFile);
        }
        foreach (glob($this->jobsDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->jobsDir)) {
            rmdir($this->jobsDir);
        }
    }

    private function writeHeatingChars(array $data): void
    {
        file_put_contents($this->heatingCharsFile, json_encode($data, JSON_PRETTY_PRINT));
    }

    private function createService(
        ?TargetTemperatureService $targetTempService = null,
        ?Esp32CalibratedTemperatureService $calibratedTempService = null
    ): DtdtService {
        return new DtdtService(
            $this->schedulerService,
            $targetTempService,
            $calibratedTempService,
            $this->heatingCharsFile
        );
    }

    // ==================== createReadyBySchedule Tests ====================

    /**
     * @test
     */
    public function createReadyByScheduleCallsSchedulerWithCorrectParams(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.3,
            'startup_lag_minutes' => 10.0,
            'max_cooling_k' => 0.001,
        ]);

        $service = $this->createService();
        $result = $service->createReadyBySchedule('06:30-08:00', ['target_temp_f' => 103]);

        // Should create a job
        $this->assertArrayHasKey('jobId', $result);
        $this->assertEquals('heat-to-target', $result['action']);
        $this->assertTrue($result['recurring']);

        // The display time should be the user's requested ready-by time (in UTC)
        $this->assertEquals('14:30:00+00:00', $result['scheduledTime']);
    }

    /**
     * @test
     */
    public function wakeUpOffsetCalculation(): void
    {
        // velocity=0.3 F/min, lag=10min, cold start=58°F, target=103°F
        // max heat time = (103-58)/0.3 + 10 + 15(margin) = 150 + 10 + 15 = 175 min ≈ 2h55m
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.3,
            'startup_lag_minutes' => 10.0,
            'max_cooling_k' => 0.001,
        ]);

        $service = $this->createService();
        $result = $service->createReadyBySchedule('06:30-08:00', ['target_temp_f' => 103]);

        // Check the cron was scheduled earlier than 06:30
        $entries = $this->crontabAdapter->listEntries();
        $this->assertCount(1, $entries);

        // The wake-up cron should fire at 06:30 Pacific - 175 min = 03:35 Pacific
        // In system timezone this depends on the server, but we can verify it's earlier
        // than the display time by checking the job file
        $jobFile = $this->jobsDir . '/' . $result['jobId'] . '.json';
        $jobData = json_decode(file_get_contents($jobFile), true);

        // Endpoint should be the wake-up route
        $this->assertEquals('/api/maintenance/dtdt-wakeup', $jobData['endpoint']);

        // Params should include ready_by_time
        $this->assertEquals('06:30-08:00', $jobData['params']['ready_by_time']);
        $this->assertEquals(103, $jobData['params']['target_temp_f']);
    }

    /**
     * @test
     */
    public function createReadyByRequiresCharacteristics(): void
    {
        // No heating characteristics file exists
        $service = $this->createService();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('heating characteristics');

        $service->createReadyBySchedule('06:30-08:00', ['target_temp_f' => 103]);
    }

    /**
     * @test
     */
    public function createReadyByRequiresVelocityInCharacteristics(): void
    {
        // File exists but missing velocity
        $this->writeHeatingChars([
            'startup_lag_minutes' => 10.0,
        ]);

        $service = $this->createService();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('heating characteristics');

        $service->createReadyBySchedule('06:30-08:00', ['target_temp_f' => 103]);
    }

    /**
     * @test
     */
    public function endpointOverrideIsWakeUp(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.3,
            'startup_lag_minutes' => 10.0,
            'max_cooling_k' => 0.001,
        ]);

        $service = $this->createService();
        $result = $service->createReadyBySchedule('06:30-08:00', ['target_temp_f' => 103]);

        $jobFile = $this->jobsDir . '/' . $result['jobId'] . '.json';
        $jobData = json_decode(file_get_contents($jobFile), true);

        $this->assertEquals('/api/maintenance/dtdt-wakeup', $jobData['endpoint']);
    }

    /**
     * @test
     */
    public function wakeUpOffsetWithDifferentVelocity(): void
    {
        // Faster velocity means less wake-up offset
        // velocity=0.5 F/min, lag=5min, target=103, cold_start=58
        // max heat time = (103-58)/0.5 + 5 + 15 = 90 + 5 + 15 = 110 min
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.5,
            'startup_lag_minutes' => 5.0,
            'max_cooling_k' => 0.001,
        ]);

        $service = $this->createService();

        // Verify calculated offset through the public API
        $offset = $service->calculateMaxHeatMinutes(103.0, [
            'heating_velocity_f_per_min' => 0.5,
            'startup_lag_minutes' => 5.0,
        ]);

        $this->assertEquals(110.0, $offset);
    }

    // ==================== handleWakeUp Tests ====================

    /**
     * @test
     */
    public function wakeUpStartsImmediatelyWhenStartTimeInPast(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.3,
            'startup_lag_minutes' => 10.0,
            'max_cooling_k' => 0.001,
        ]);

        $targetTempService = $this->createMock(TargetTemperatureService::class);
        $targetTempService->expects($this->once())
            ->method('start')
            ->with(103.0);

        // Current temp is 70°F, ambient 50°F, ready in 5 minutes
        // Heat time = (103-70)/0.3 + 10 = 110+10 = 120 min → needs to start 115 min ago!
        $mockCalibrated = $this->createMockCalibratedService(70.0, 50.0);

        $service = $this->createService($targetTempService, $mockCalibrated);

        // Build a ready_by_time that's 5 minutes from now
        $fiveMinutesFromNow = new \DateTime('+5 minutes', new \DateTimeZone('UTC'));
        $readyByTime = $fiveMinutesFromNow->format('H:i') . '+00:00';

        $result = $service->handleWakeUp([
            'ready_by_time' => $readyByTime,
            'target_temp_f' => 103.0,
        ]);

        $this->assertEquals('started_immediately', $result['status']);
    }

    /**
     * @test
     */
    public function wakeUpSchedulesPrecisionCron(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.5,
            'startup_lag_minutes' => 5.0,
            'max_cooling_k' => 0.0005,
        ]);

        // Current temp is 98°F, ambient 50°F, ready in 3 hours
        // Heat time = (103-~97)/0.5 + 5 = ~12 + 5 = ~17 min → start ~17 min before ready_by
        $mockCalibrated = $this->createMockCalibratedService(98.0, 50.0);

        $service = $this->createService(null, $mockCalibrated);

        $threeHoursFromNow = new \DateTime('+3 hours', new \DateTimeZone('UTC'));
        $readyByTime = $threeHoursFromNow->format('H:i') . '+00:00';

        $result = $service->handleWakeUp([
            'ready_by_time' => $readyByTime,
            'target_temp_f' => 103.0,
        ]);

        $this->assertEquals('precision_scheduled', $result['status']);
        $this->assertArrayHasKey('jobId', $result);
        $this->assertArrayHasKey('heat_minutes', $result);
        $this->assertArrayHasKey('start_time', $result);

        // A precision one-off job should have been created
        $entries = $this->crontabAdapter->listEntries();
        $this->assertCount(1, $entries);
    }

    /**
     * @test
     */
    public function wakeUpDoesNothingWhenAtTarget(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.3,
            'startup_lag_minutes' => 10.0,
            'max_cooling_k' => 0.001,
        ]);

        // Current temp is 104°F, already above target
        $mockCalibrated = $this->createMockCalibratedService(104.0, 50.0);

        $service = $this->createService(null, $mockCalibrated);

        $twoHoursFromNow = new \DateTime('+2 hours', new \DateTimeZone('UTC'));
        $readyByTime = $twoHoursFromNow->format('H:i') . '+00:00';

        $result = $service->handleWakeUp([
            'ready_by_time' => $readyByTime,
            'target_temp_f' => 103.0,
        ]);

        $this->assertEquals('already_at_target', $result['status']);

        // No cron jobs should be scheduled
        $entries = $this->crontabAdapter->listEntries();
        $this->assertCount(0, $entries);
    }

    /**
     * @test
     */
    public function wakeUpFallsBackWithoutCharacteristics(): void
    {
        // No heating characteristics file
        $targetTempService = $this->createMock(TargetTemperatureService::class);
        $targetTempService->expects($this->once())
            ->method('start')
            ->with(103.0);

        $mockCalibrated = $this->createMockCalibratedService(85.0, 50.0);

        $service = $this->createService($targetTempService, $mockCalibrated);

        $twoHoursFromNow = new \DateTime('+2 hours', new \DateTimeZone('UTC'));
        $readyByTime = $twoHoursFromNow->format('H:i') . '+00:00';

        $result = $service->handleWakeUp([
            'ready_by_time' => $readyByTime,
            'target_temp_f' => 103.0,
        ]);

        $this->assertEquals('started_immediately', $result['status']);
    }

    /**
     * @test
     */
    public function coolingProjectionPrefersFittedK(): void
    {
        // Verify cooling projection uses cooling_coefficient_k (fitted) over max_cooling_k
        // T_projected = T_ambient + (T_current - T_ambient) * e^(-k * t)
        // T_ambient=50, T_current=100, cooling_coefficient_k=0.0005, t=120 min
        // T_projected = 50 + (100-50) * e^(-0.0005*120) = 50 + 50 * e^(-0.06) = 50 + 50*0.9418 = 97.09
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.3,
            'startup_lag_minutes' => 10.0,
            'cooling_coefficient_k' => 0.0005, // This SHOULD be used (fitted)
            'max_cooling_k' => 0.001,           // This should NOT be used
        ]);

        $mockCalibrated = $this->createMockCalibratedService(100.0, 50.0);

        $service = $this->createService(null, $mockCalibrated);

        // Set ready_by 120 minutes from now
        $twoHoursFromNow = new \DateTime('+120 minutes', new \DateTimeZone('UTC'));
        $readyByTime = $twoHoursFromNow->format('H:i') . '+00:00';

        // Target = 103. Projected = ~97.09 (using cooling_coefficient_k=0.0005).
        // Heat time = (103-97.09)/0.3 + 10 = 19.7 + 10 = 29.7 min
        // Start time = ready_by - 29.7 min → ~90 min from now → should be precision_scheduled
        $result = $service->handleWakeUp([
            'ready_by_time' => $readyByTime,
            'target_temp_f' => 103.0,
        ]);

        $this->assertEquals('precision_scheduled', $result['status']);
        // Projected temp should be around 97.1 (Newton's Law with cooling_coefficient_k)
        // NOT ~94.3 which would indicate max_cooling_k was used
        $this->assertEqualsWithDelta(97.1, $result['projected_temp_f'], 0.5);
    }

    /**
     * @test
     */
    public function coolingProjectionFallsBackToMaxK(): void
    {
        // When cooling_coefficient_k is absent, falls back to max_cooling_k
        // T_ambient=50, T_current=100, max_cooling_k=0.001, t=120 min
        // T_projected = 50 + (100-50) * e^(-0.001*120) = 50 + 50 * e^(-0.12) = 50 + 50*0.8869 = 94.35
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.3,
            'startup_lag_minutes' => 10.0,
            'max_cooling_k' => 0.001, // Fallback when cooling_coefficient_k is absent
        ]);

        $mockCalibrated = $this->createMockCalibratedService(100.0, 50.0);

        $service = $this->createService(null, $mockCalibrated);

        // Set ready_by 120 minutes from now
        $twoHoursFromNow = new \DateTime('+120 minutes', new \DateTimeZone('UTC'));
        $readyByTime = $twoHoursFromNow->format('H:i') . '+00:00';

        // Target = 103. Projected = ~94.35 (using max_cooling_k fallback).
        // Heat time = (103-94.35)/0.3 + 10 = 28.8 + 10 = 38.8 min
        // Start time = ready_by - 38.8 min → ~81 min from now → should be precision_scheduled
        $result = $service->handleWakeUp([
            'ready_by_time' => $readyByTime,
            'target_temp_f' => 103.0,
        ]);

        $this->assertEquals('precision_scheduled', $result['status']);
        // Projected temp should be around 94.3 (Newton's Law with max_cooling_k)
        $this->assertEqualsWithDelta(94.3, $result['projected_temp_f'], 0.5);
    }

    /**
     * @test
     */
    public function projectionFormulaVerification(): void
    {
        // Exact calculation:
        // T_ambient=60, T_current=95, cooling_coefficient_k=0.002, t=60 min
        // T_projected = 60 + (95-60) * e^(-0.002*60) = 60 + 35 * e^(-0.12) = 60 + 35*0.88692 = 91.04
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.5,
            'startup_lag_minutes' => 5.0,
            'cooling_coefficient_k' => 0.002,
        ]);

        $mockCalibrated = $this->createMockCalibratedService(95.0, 60.0);
        $service = $this->createService(null, $mockCalibrated);

        $oneHourFromNow = new \DateTime('+60 minutes', new \DateTimeZone('UTC'));
        $readyByTime = $oneHourFromNow->format('H:i') . '+00:00';

        // Target 103. Projected ~91.04.
        // Heat time = (103-91.04)/0.5 + 5 = 23.92 + 5 = 28.92 min
        // Start time = ready_by - 28.92 min → ~31 min from now → precision_scheduled
        $result = $service->handleWakeUp([
            'ready_by_time' => $readyByTime,
            'target_temp_f' => 103.0,
        ]);

        $this->assertEquals('precision_scheduled', $result['status']);
        // Check projected temp is close to 91.04
        $this->assertEqualsWithDelta(91.0, $result['projected_temp_f'], 0.5);
        // Heat minutes should be close to 28.9
        $this->assertEqualsWithDelta(28.9, $result['heat_minutes'], 1.0);
    }

    /**
     * @test
     */
    public function wakeUpStaysWarmWhenProjectedAboveTarget(): void
    {
        // If cooling projection shows temp stays above target, no heating needed
        // Current temp is BELOW target (102.9°F) so it doesn't hit already_at_target
        // But with very slow cooling, projected temp > target
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.3,
            'startup_lag_minutes' => 10.0,
            'max_cooling_k' => 0.01, // Higher k with high ambient → warming toward ambient
        ]);

        // ambient=200, current=102, k=0.01, t=60
        // projected = 200 + (102-200)*e^(-0.6) = 200 + (-98)*0.5488 = 200 - 53.78 = 146.22 > 103
        $mockCalibrated = $this->createMockCalibratedService(102.0, 200.0);
        $service = $this->createService(null, $mockCalibrated);

        $oneHourFromNow = new \DateTime('+60 minutes', new \DateTimeZone('UTC'));
        $readyByTime = $oneHourFromNow->format('H:i') . '+00:00';

        $result = $service->handleWakeUp([
            'ready_by_time' => $readyByTime,
            'target_temp_f' => 103.0,
        ]);

        $this->assertEquals('stays_warm', $result['status']);
    }

    // ==================== DST IANA Timezone Tests ====================

    /**
     * IANA timezone resolves to the same UTC time regardless of DST state.
     *
     * This is the fix for the frozen offset bug: resolveNextOccurrence with
     * an IANA timezone always gives the correct UTC time for "6:30 AM Pacific"
     * whether called during PST or PDT.
     *
     * @test
     */
    public function resolveNextOccurrenceWithTimezoneIsDstSafe(): void
    {
        $service = $this->createService();

        $method = new \ReflectionMethod(DtdtService::class, 'resolveNextOccurrence');
        $method->setAccessible(true);

        // Using IANA timezone: both calls resolve to the same UTC time
        $timestamp = $method->invoke($service, '06:30', 'America/Los_Angeles');

        // Manually compute expected: "today 06:30 in America/Los_Angeles"
        $expected = new \DateTime('today 06:30:00', new \DateTimeZone('America/Los_Angeles'));
        if ($expected->getTimestamp() <= time()) {
            $expected->modify('+1 day');
        }

        $this->assertEquals(
            $expected->getTimestamp(),
            $timestamp,
            'resolveNextOccurrence with IANA timezone should match DateTime with same timezone'
        );
    }

    /**
     * handleWakeUp with IANA timezone produces consistent results regardless
     * of which DST state was active at schedule creation time.
     *
     * @test
     */
    public function handleWakeUpWithTimezoneIsDstSafe(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.5,
            'startup_lag_minutes' => 5.0,
            'max_cooling_k' => 0.0005,
        ]);

        // Water is 98°F, needs to reach 103°F — will schedule precision cron
        $mockCalibrated = $this->createMockCalibratedService(98.0, 50.0);
        $service = $this->createService(null, $mockCalibrated);

        // Compute a ready-by time 3 hours from now in LA timezone
        $la = new \DateTimeZone('America/Los_Angeles');
        $threeHoursFromNow = new \DateTime('+3 hours', $la);
        $readyByTime = $threeHoursFromNow->format('H:i');

        $result = $service->handleWakeUp([
            'ready_by_time' => $readyByTime,
            'timezone' => 'America/Los_Angeles',
            'target_temp_f' => 103.0,
        ]);

        $this->assertEquals('precision_scheduled', $result['status']);
        $this->assertArrayHasKey('start_time', $result);

        // The start_time should be before the ready-by time
        $startTimestamp = (new \DateTime($result['start_time']))->getTimestamp();
        $readyByTimestamp = $threeHoursFromNow->getTimestamp();
        $this->assertLessThan($readyByTimestamp, $startTimestamp,
            'Precision start time should be before ready-by time');
    }

    /**
     * createReadyBySchedule with timezone stores bare time + timezone in params.
     *
     * @test
     */
    public function createReadyByScheduleWithTimezoneStoresBareTimeAndTimezone(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.3,
            'startup_lag_minutes' => 10.0,
            'max_cooling_k' => 0.001,
        ]);

        $service = $this->createService();
        $result = $service->createReadyBySchedule('06:30', ['target_temp_f' => 103], 'America/Los_Angeles');

        $this->assertArrayHasKey('jobId', $result);
        $this->assertTrue($result['recurring']);

        // Job file should have timezone and bare ready_by_time
        $jobFile = $this->jobsDir . '/' . $result['jobId'] . '.json';
        $jobData = json_decode(file_get_contents($jobFile), true);

        $this->assertEquals('America/Los_Angeles', $jobData['timezone']);
        $this->assertEquals('06:30', $jobData['params']['ready_by_time']);
        $this->assertEquals('America/Los_Angeles', $jobData['params']['timezone']);
    }

    // ==================== Per-job heat mode propagation ====================
    //
    // handleWakeUp() and startImmediately() both build their params/args from
    // scratch, so the job's heat mode has to be carried across explicitly or a
    // ready-by ambient-matched job quietly heats to a fixed temperature.

    /**
     * @test
     */
    public function wakeUpCarriesDynamicOntoThePrecisionOneOff(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.5,
            'startup_lag_minutes' => 5.0,
            'max_cooling_k' => 0.0005,
        ]);

        $service = $this->createService(null, $this->createMockCalibratedService(98.0, 50.0));
        $readyByTime = (new \DateTime('+3 hours', new \DateTimeZone('UTC')))->format('H:i') . '+00:00';

        $result = $service->handleWakeUp([
            'ready_by_time' => $readyByTime,
            'target_temp_f' => 103.0,
            'dynamic' => true,
        ]);

        $this->assertEquals('precision_scheduled', $result['status']);
        $jobData = json_decode(file_get_contents($this->jobsDir . '/' . $result['jobId'] . '.json'), true);
        $this->assertTrue($jobData['params']['dynamic']);
        // The stored temp stays the STATIC fallback — the curve is re-read at heat start,
        // not frozen here at wake-up.
        $this->assertEquals(103.0, $jobData['params']['target_temp_f']);
    }

    /**
     * @test
     */
    public function wakeUpCarriesFixedModeOntoThePrecisionOneOff(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.5,
            'startup_lag_minutes' => 5.0,
            'max_cooling_k' => 0.0005,
        ]);

        $service = $this->createService(null, $this->createMockCalibratedService(98.0, 50.0));
        $readyByTime = (new \DateTime('+3 hours', new \DateTimeZone('UTC')))->format('H:i') . '+00:00';

        $result = $service->handleWakeUp([
            'ready_by_time' => $readyByTime,
            'target_temp_f' => 103.0,
            'dynamic' => false,
        ]);

        $jobData = json_decode(file_get_contents($this->jobsDir . '/' . $result['jobId'] . '.json'), true);
        $this->assertFalse($jobData['params']['dynamic']);
    }

    /**
     * A job predating per-job mode carries no flag; the one-off must not invent one,
     * so it keeps inheriting the global default at heat time.
     */
    public function testWakeUpOmitsDynamicForLegacyJobs(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.5,
            'startup_lag_minutes' => 5.0,
            'max_cooling_k' => 0.0005,
        ]);

        $service = $this->createService(null, $this->createMockCalibratedService(98.0, 50.0));
        $readyByTime = (new \DateTime('+3 hours', new \DateTimeZone('UTC')))->format('H:i') . '+00:00';

        $result = $service->handleWakeUp([
            'ready_by_time' => $readyByTime,
            'target_temp_f' => 103.0,
        ]);

        $jobData = json_decode(file_get_contents($this->jobsDir . '/' . $result['jobId'] . '.json'), true);
        $this->assertArrayNotHasKey('dynamic', $jobData['params']);
    }

    /**
     * @test
     */
    public function startImmediatelyPassesTheJobsHeatModeThrough(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.5,
            'startup_lag_minutes' => 5.0,
        ]);

        $targetService = $this->createMock(TargetTemperatureService::class);
        $targetService->expects($this->once())
            ->method('start')
            ->with(103.0, true)
            ->willReturn([]);

        // No calibrated temp service → no water reading → conservative immediate start.
        $service = $this->createService($targetService, null);

        $result = $service->handleWakeUp([
            'ready_by_time' => (new \DateTime('+3 hours', new \DateTimeZone('UTC')))->format('H:i') . '+00:00',
            'target_temp_f' => 103.0,
            'dynamic' => true,
        ]);

        $this->assertEquals('started_immediately', $result['status']);
    }

    /**
     * Lead-time correctness: the cooling projection and precision start were computed
     * from the STATIC temp while the heat later aimed at the ambient-derived one. When
     * the curve calls for a materially hotter target, that made the tub late to its
     * ready-by time.
     *
     * @test
     */
    public function wakeUpComputesLeadTimeAgainstTheProjectedTarget(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.5,
            'startup_lag_minutes' => 5.0,
            'max_cooling_k' => 0.0005,
        ]);

        // Cold outside: the curve wants 106°F, six degrees above the stored 100°F.
        $targetService = $this->createMock(TargetTemperatureService::class);
        $targetService->method('previewDynamicTarget')->willReturn([
            'ambient_temp_f' => 38.0,
            'computed_target_f' => 106.0,
            'segment' => 'clamp_low',
            'clamped' => true,
            'fallback' => false,
        ]);

        $readyByTime = (new \DateTime('+3 hours', new \DateTimeZone('UTC')))->format('H:i') . '+00:00';

        $dynamicResult = $this->createService($targetService, $this->createMockCalibratedService(98.0, 38.0))
            ->handleWakeUp([
                'ready_by_time' => $readyByTime,
                'target_temp_f' => 100.0,
                'dynamic' => true,
            ]);

        $fixedResult = $this->createService($targetService, $this->createMockCalibratedService(98.0, 38.0))
            ->handleWakeUp([
                'ready_by_time' => $readyByTime,
                'target_temp_f' => 100.0,
                'dynamic' => false,
            ]);

        $this->assertEquals('precision_scheduled', $dynamicResult['status']);
        $this->assertEquals('precision_scheduled', $fixedResult['status']);
        // 6°F further to climb at 0.5°F/min ≈ 12 extra minutes of lead time.
        $this->assertGreaterThan($fixedResult['heat_minutes'] + 10, $dynamicResult['heat_minutes']);
        $this->assertEquals(106.0, $dynamicResult['target_temp_f']);
    }

    /**
     * A dynamic job whose ambient sensor is down must fall back to the stored temp for
     * the lead-time math rather than skipping the heat or crashing.
     *
     * @test
     */
    public function wakeUpFallsBackToStaticTargetWhenTheProjectionIsUnavailable(): void
    {
        $this->writeHeatingChars([
            'heating_velocity_f_per_min' => 0.5,
            'startup_lag_minutes' => 5.0,
            'max_cooling_k' => 0.0005,
        ]);

        $targetService = $this->createMock(TargetTemperatureService::class);
        $targetService->method('previewDynamicTarget')->willReturn([
            'ambient_temp_f' => null,
            'computed_target_f' => 103.0,
            'clamped' => false,
            'fallback' => true,
            'fallback_reason' => 'ambient_sensor_unavailable',
        ]);

        $service = $this->createService($targetService, $this->createMockCalibratedService(98.0, 50.0));

        $result = $service->handleWakeUp([
            'ready_by_time' => (new \DateTime('+3 hours', new \DateTimeZone('UTC')))->format('H:i') . '+00:00',
            'target_temp_f' => 103.0,
            'dynamic' => true,
        ]);

        $this->assertEquals('precision_scheduled', $result['status']);
        $this->assertEquals(103.0, $result['target_temp_f']);
    }

    // ==================== Helper Methods ====================

    private function createMockCalibratedService(float $waterTempF, float $ambientTempF): Esp32CalibratedTemperatureService
    {
        $mock = $this->createMock(Esp32CalibratedTemperatureService::class);
        $mock->method('getTemperatures')
            ->willReturn([
                'water_temp_f' => $waterTempF,
                'ambient_temp_f' => $ambientTempF,
                'water_temp_c' => ($waterTempF - 32) * 5 / 9,
                'ambient_temp_c' => ($ambientTempF - 32) * 5 / 9,
            ]);
        return $mock;
    }

    // ==================== findInFlightReadyByRun Tests ====================
    //
    // "In flight" = today's wake-up cron has fired but the ready-by time hasn't come.
    // In that window the wake-up has already started the heat or scheduled a separate
    // one-off for it, so pausing the recurring job can't stop today's run.

    private const LA = 'America/Los_Angeles';

    /**
     * Plant a ready-by job file plus its crontab entry. The crontab line carries the
     * wake-up wall clock in the SYSTEM timezone, exactly as the scheduler writes it.
     */
    private function plantReadyByJob(string $jobId, string $readyBy, string $wakeupLocal): void
    {
        file_put_contents($this->jobsDir . '/' . $jobId . '.json', json_encode([
            'jobId' => $jobId,
            'action' => 'heat-to-target',
            'endpoint' => '/api/maintenance/dtdt-wakeup',
            'apiBaseUrl' => $this->apiBaseUrl,
            'scheduledTime' => $readyBy,
            'recurring' => true,
            'createdAt' => '2026-11-01T00:00:00+00:00',
            'timezone' => self::LA,
            'params' => ['target_temp_f' => 102.25, 'ready_by_time' => $readyBy, 'timezone' => self::LA],
        ]));

        $wake = (new \DateTimeImmutable($wakeupLocal, new \DateTimeZone(self::LA)))
            ->setTimezone(new \DateTimeZone(TimeConverter::getSystemTimezone()));
        $this->crontabAdapter->addEntry(sprintf(
            "%d %d * * * '%s' '%s' # HOTTUB:%s:TARGET:DAILY",
            (int) $wake->format('i'),
            (int) $wake->format('G'),
            $this->cronRunnerPath,
            $jobId,
            $jobId
        ));
    }

    private static function at(string $localLa): int
    {
        return (new \DateTimeImmutable($localLa, new \DateTimeZone(self::LA)))->getTimestamp();
    }

    /** @test */
    public function inFlightBetweenWakeupAndReadyBy(): void
    {
        $this->plantReadyByJob('rec-aaaa0001', '06:55', '2026-11-27 05:06');

        $run = $this->createService()->findInFlightReadyByRun('rec-aaaa0001', self::at('2026-11-27 05:40'));

        $this->assertNotNull($run);
        $this->assertSame('2026-11-27 05:06', $run['wakeup']->format('Y-m-d H:i'));
        $this->assertSame('2026-11-27 06:55', $run['ready_by']->format('Y-m-d H:i'));
        // Reported in the job's own timezone, ready for display.
        $this->assertSame(self::LA, $run['ready_by']->getTimezone()->getName());
    }

    /** @test */
    public function inFlightFromTheWakeupMinuteItself(): void
    {
        $this->plantReadyByJob('rec-aaaa0002', '06:55', '2026-11-27 05:06');

        $this->assertNotNull(
            $this->createService()->findInFlightReadyByRun('rec-aaaa0002', self::at('2026-11-27 05:06'))
        );
    }

    /** @test */
    public function notInFlightBeforeTheWakeup(): void
    {
        $this->plantReadyByJob('rec-aaaa0003', '06:55', '2026-11-27 05:06');

        $this->assertNull(
            $this->createService()->findInFlightReadyByRun('rec-aaaa0003', self::at('2026-11-27 05:05'))
        );
    }

    /** @test */
    public function notInFlightOnceReadyByArrives(): void
    {
        $this->plantReadyByJob('rec-aaaa0004', '06:55', '2026-11-27 05:06');
        $service = $this->createService();

        $this->assertNull($service->findInFlightReadyByRun('rec-aaaa0004', self::at('2026-11-27 06:55')));
        $this->assertNull($service->findInFlightReadyByRun('rec-aaaa0004', self::at('2026-11-27 14:00')));
    }

    /** @test */
    public function inFlightAcrossMidnight(): void
    {
        // Ready by 00:30; worst-case wake-up the evening before at 22:40.
        $this->plantReadyByJob('rec-aaaa0005', '00:30', '2026-11-27 22:40');
        $service = $this->createService();

        $late = $service->findInFlightReadyByRun('rec-aaaa0005', self::at('2026-11-27 23:30'));
        $this->assertNotNull($late);
        $this->assertSame('2026-11-28 00:30', $late['ready_by']->format('Y-m-d H:i'));

        $afterMidnight = $service->findInFlightReadyByRun('rec-aaaa0005', self::at('2026-11-28 00:10'));
        $this->assertNotNull($afterMidnight);
        $this->assertSame('2026-11-27 22:40', $afterMidnight['wakeup']->format('Y-m-d H:i'));

        $this->assertNull($service->findInFlightReadyByRun('rec-aaaa0005', self::at('2026-11-28 00:31')));
    }

    /** @test */
    public function neverInFlightForAStartAtJob(): void
    {
        // A plain daily heat has no ready-by time: its cron IS the heat, nothing pends.
        $job = $this->schedulerService->scheduleJob('heat-to-target', '06:30', recurring: true, params: ['target_temp_f' => 102]);

        $this->assertNull($this->createService()->findInFlightReadyByRun($job['jobId']));
    }

    /** @test */
    public function notInFlightWithoutACrontabEntry(): void
    {
        $this->plantReadyByJob('rec-aaaa0006', '06:55', '2026-11-27 05:06');
        $this->crontabAdapter->removeByPattern('HOTTUB:rec-aaaa0006');

        $this->assertNull(
            $this->createService()->findInFlightReadyByRun('rec-aaaa0006', self::at('2026-11-27 05:40'))
        );
    }

    /** @test */
    public function notInFlightForAMissingJob(): void
    {
        $this->assertNull($this->createService()->findInFlightReadyByRun('rec-nope0000'));
    }
}

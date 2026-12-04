<?php

declare(strict_types=1);

namespace HotTub\Tests\Bin;

use PHPUnit\Framework\TestCase;

/**
 * Tests for the cron-runner.sh shell script.
 */
class CronRunnerTest extends TestCase
{
    private string $testDir;
    private string $scriptPath;

    protected function setUp(): void
    {
        $this->testDir = sys_get_temp_dir() . '/cron-runner-test-' . uniqid();
        mkdir($this->testDir, 0755, true);
        mkdir($this->testDir . '/storage/bin', 0755, true);
        mkdir($this->testDir . '/storage/scheduled-jobs', 0755, true);
        mkdir($this->testDir . '/storage/logs', 0755, true);
        mkdir($this->testDir . '/storage/state', 0755, true);

        // Copy the actual script
        $this->scriptPath = $this->testDir . '/storage/bin/cron-runner.sh';
        copy(
            __DIR__ . '/../../storage/bin/cron-runner.sh',
            $this->scriptPath
        );
        chmod($this->scriptPath, 0755);
    }

    protected function tearDown(): void
    {
        $this->recursiveDelete($this->testDir);
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->recursiveDelete($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function createEnvFile(array $vars): void
    {
        $content = '';
        foreach ($vars as $key => $value) {
            $content .= "$key=$value\n";
        }
        file_put_contents($this->testDir . '/.env', $content);
    }

    private function createJobFile(string $jobId, array $data): void
    {
        file_put_contents(
            $this->testDir . '/storage/scheduled-jobs/' . $jobId . '.json',
            json_encode($data, JSON_PRETTY_PRINT)
        );
    }

    private function getLogContents(): string
    {
        $logFile = $this->testDir . '/storage/logs/cron.log';
        return file_exists($logFile) ? file_get_contents($logFile) : '';
    }

    public function testMissingCronJwtLogsError(): void
    {
        // Create .env WITHOUT CRON_JWT
        $this->createEnvFile([
            'APP_ENV' => 'testing',
            'IFTTT_MODE' => 'stub',
        ]);

        // Create a job file
        $this->createJobFile('job-test123', [
            'jobId' => 'job-test123',
            'endpoint' => '/api/equipment/heater/on',
            'apiBaseUrl' => 'http://localhost:8080',
        ]);

        // Run the script
        $output = [];
        $exitCode = 0;
        exec(
            sprintf('bash %s %s 2>&1', escapeshellarg($this->scriptPath), 'job-test123'),
            $output,
            $exitCode
        );

        // Should have failed
        $this->assertNotEquals(0, $exitCode, 'Script should exit with non-zero when CRON_JWT missing');

        // Should have logged the error
        $log = $this->getLogContents();
        $this->assertStringContainsString('ERROR', $log, 'Log should contain ERROR');
        $this->assertStringContainsString('CRON_JWT', $log, 'Log should mention CRON_JWT');
    }

    public function testMissingEnvFileLogsError(): void
    {
        // Don't create .env file at all

        // Create a job file
        $this->createJobFile('job-test456', [
            'jobId' => 'job-test456',
            'endpoint' => '/api/equipment/heater/on',
            'apiBaseUrl' => 'http://localhost:8080',
        ]);

        // Run the script
        $output = [];
        $exitCode = 0;
        exec(
            sprintf('bash %s %s 2>&1', escapeshellarg($this->scriptPath), 'job-test456'),
            $output,
            $exitCode
        );

        // Should have failed
        $this->assertNotEquals(0, $exitCode, 'Script should exit with non-zero when .env missing');

        // Should have logged the error
        $log = $this->getLogContents();
        $this->assertStringContainsString('ERROR', $log, 'Log should contain ERROR');
        $this->assertStringContainsString('.env', $log, 'Log should mention .env');
    }

    // ========== Skip File Tests ==========

    public function testRecurringJobSkippedWhenSkipFileDateMatchesToday(): void
    {
        $this->createEnvFile([
            'APP_ENV' => 'testing',
            'CRON_JWT' => 'test-jwt-token',
        ]);

        $this->createJobFile('rec-skip123', [
            'jobId' => 'rec-skip123',
            'endpoint' => '/api/equipment/heater/on',
            'apiBaseUrl' => 'http://localhost:8080',
            'recurring' => true,
        ]);

        // Create skip file with today's date in SYSTEM timezone (not PHP's timezone)
        // cron-runner.sh uses `date +%Y-%m-%d` which is system timezone
        $systemTz = \HotTub\Services\TimeConverter::getSystemTimezone();
        $now = new \DateTime('now', new \DateTimeZone($systemTz));
        $today = $now->format('Y-m-d');
        file_put_contents(
            $this->testDir . '/storage/state/skip-rec-skip123.json',
            json_encode(['skip_date' => $today, 'created_at' => date('c')])
        );

        $output = [];
        $exitCode = 0;
        exec(
            sprintf('bash %s %s 2>&1', escapeshellarg($this->scriptPath), 'rec-skip123'),
            $output,
            $exitCode
        );

        // Should exit 0 (skip is not an error)
        $this->assertEquals(0, $exitCode, 'Script should exit 0 when skip date matches today');

        // Log should mention SKIPPED
        $log = $this->getLogContents();
        $this->assertStringContainsString('SKIPPED', $log, 'Log should mention SKIPPED');

        // Skip file should be consumed (deleted)
        $this->assertFileDoesNotExist(
            $this->testDir . '/storage/state/skip-rec-skip123.json',
            'Skip file should be deleted after consumption'
        );
    }

    public function testStaleSkipFileDeletedButJobExecutesNormally(): void
    {
        $this->createEnvFile([
            'APP_ENV' => 'testing',
            'CRON_JWT' => 'test-jwt-token',
        ]);

        $this->createJobFile('rec-stale456', [
            'jobId' => 'rec-stale456',
            'endpoint' => '/api/equipment/heater/on',
            'apiBaseUrl' => 'http://localhost:8080',
            'recurring' => true,
        ]);

        // Create skip file with yesterday's date in SYSTEM timezone (stale)
        $systemTz = \HotTub\Services\TimeConverter::getSystemTimezone();
        $yesterdayDt = new \DateTime('now', new \DateTimeZone($systemTz));
        $yesterdayDt->modify('-1 day');
        $yesterday = $yesterdayDt->format('Y-m-d');
        file_put_contents(
            $this->testDir . '/storage/state/skip-rec-stale456.json',
            json_encode(['skip_date' => $yesterday, 'created_at' => date('c')])
        );

        $output = [];
        $exitCode = 0;
        exec(
            sprintf('bash %s %s 2>&1', escapeshellarg($this->scriptPath), 'rec-stale456'),
            $output,
            $exitCode
        );

        // Log should mention SKIP EXPIRED (stale skip file)
        $log = $this->getLogContents();
        $this->assertStringContainsString('SKIP EXPIRED', $log, 'Log should mention SKIP EXPIRED for stale skip file');

        // Skip file should still be consumed (deleted)
        $this->assertFileDoesNotExist(
            $this->testDir . '/storage/state/skip-rec-stale456.json',
            'Stale skip file should be deleted'
        );

        // Job should continue to execute (try calling API, which will fail - but the point is it tried)
        $this->assertStringContainsString('Calling API', $log, 'Job should continue executing after stale skip');
    }

    public function testRecurringJobWithoutSkipFileExecutesNormally(): void
    {
        $this->createEnvFile([
            'APP_ENV' => 'testing',
            'CRON_JWT' => 'test-jwt-token',
        ]);

        $this->createJobFile('rec-normal789', [
            'jobId' => 'rec-normal789',
            'endpoint' => '/api/equipment/heater/on',
            'apiBaseUrl' => 'http://localhost:8080',
            'recurring' => true,
        ]);

        // No skip file exists

        $output = [];
        $exitCode = 0;
        exec(
            sprintf('bash %s %s 2>&1', escapeshellarg($this->scriptPath), 'rec-normal789'),
            $output,
            $exitCode
        );

        // Log should NOT mention SKIPPED or SKIP EXPIRED
        $log = $this->getLogContents();
        $this->assertStringNotContainsString('SKIPPED', $log, 'Log should not mention SKIPPED for normal execution');
        $this->assertStringNotContainsString('SKIP EXPIRED', $log, 'Log should not mention SKIP EXPIRED');

        // Should attempt to call the API
        $this->assertStringContainsString('Calling API', $log, 'Should attempt API call');
    }

    // ========== Pause File Tests ==========

    public function testPausedRecurringJobDoesNotCallApiAndKeepsPauseFile(): void
    {
        $this->createEnvFile([
            'APP_ENV' => 'testing',
            'CRON_JWT' => 'test-jwt-token',
        ]);

        $this->createJobFile('rec-paused123', [
            'jobId' => 'rec-paused123',
            'endpoint' => '/api/equipment/heater/on',
            'apiBaseUrl' => 'http://localhost:8080',
            'recurring' => true,
        ]);

        $pauseFile = $this->testDir . '/storage/state/pause-rec-paused123.json';
        file_put_contents($pauseFile, json_encode(['paused_at' => date('c')]));

        $output = [];
        $exitCode = 0;
        exec(
            sprintf('bash %s %s 2>&1', escapeshellarg($this->scriptPath), 'rec-paused123'),
            $output,
            $exitCode
        );

        $this->assertEquals(0, $exitCode, 'A pause is intentional, not an error');

        $log = $this->getLogContents();
        $this->assertStringContainsString('PAUSED', $log);
        $this->assertStringNotContainsString('Calling API', $log, 'A paused job must not call the API');

        // Unlike a skip, a pause is never consumed — it holds until Resume.
        $this->assertFileExists($pauseFile, 'Pause file must survive the run');
        $this->assertFileExists($this->testDir . '/storage/scheduled-jobs/rec-paused123.json');
    }

    // ========== Run-once Tests ==========
    //
    // A run-once token lets ONE fire of a paused job through: the inverse of a skip.
    // It is dated by the server-local date of the fire it is meant for, and compared
    // with `date +%Y-%m-%d` — the same clock the shell uses, so derive it the same way.

    private function serverDate(string $modify = 'today'): string
    {
        return trim((string) shell_exec(sprintf('date -d %s +%%Y-%%m-%%d', escapeshellarg($modify))));
    }

    /**
     * @return array{0: string, 1: string} [pause file, run-once file]
     */
    private function pausedJobWithRunOnce(string $jobId, ?string $runDate): array
    {
        $this->createEnvFile(['APP_ENV' => 'testing', 'CRON_JWT' => 'test-jwt-token']);
        $this->createJobFile($jobId, [
            'jobId' => $jobId,
            'endpoint' => '/api/maintenance/dtdt-wakeup',
            'apiBaseUrl' => 'http://localhost:8080',
            'recurring' => true,
        ]);

        $pauseFile = $this->testDir . '/storage/state/pause-' . $jobId . '.json';
        file_put_contents($pauseFile, json_encode(['paused_at' => date('c')]));

        $runOnceFile = $this->testDir . '/storage/state/run-once-' . $jobId . '.json';
        if ($runDate !== null) {
            file_put_contents($runOnceFile, json_encode([
                'run_date' => $runDate,
                'fire_at' => date('c'),
                'run_at' => date('c'),
                'created_at' => date('c'),
            ], JSON_PRETTY_PRINT));
        }

        return [$pauseFile, $runOnceFile];
    }

    private function runJob(string $jobId): void
    {
        exec(sprintf('bash %s %s 2>&1', escapeshellarg($this->scriptPath), escapeshellarg($jobId)));
    }

    public function testPausedJobRunsOnceOnTheTokensDateAndStaysPaused(): void
    {
        [$pauseFile, $runOnceFile] = $this->pausedJobWithRunOnce('rec-runonce01', $this->serverDate());

        $this->runJob('rec-runonce01');

        $log = $this->getLogContents();
        $this->assertStringContainsString('RUN ONCE', $log);
        $this->assertStringContainsString('Calling API', $log, 'The one run must reach the API');
        $this->assertFileDoesNotExist($runOnceFile, 'The token is used up by the run');
        $this->assertFileExists($pauseFile, 'The job stays paused after its one run');
    }

    public function testStaleRunOnceIsDiscardedAndTheJobStaysPaused(): void
    {
        // A token for a day that has passed (the fire it was for never happened):
        // fail toward the paused default, as a stale skip fails toward running.
        [$pauseFile, $runOnceFile] = $this->pausedJobWithRunOnce('rec-runonce02', $this->serverDate('yesterday'));

        $this->runJob('rec-runonce02');

        $log = $this->getLogContents();
        $this->assertStringContainsString('RUN ONCE EXPIRED', $log);
        $this->assertStringContainsString('PAUSED', $log);
        $this->assertStringNotContainsString('Calling API', $log);
        $this->assertFileDoesNotExist($runOnceFile, 'A stale token is consumed so it cannot linger');
        $this->assertFileExists($pauseFile);
    }

    public function testFutureRunOnceIsLeftForItsDay(): void
    {
        // Set just after today's nominal fire minute, the token is dated tomorrow — but
        // the host's cron starts up to ~40 s late, so today's fire can still be running.
        // It must neither run nor eat tomorrow's token.
        [$pauseFile, $runOnceFile] = $this->pausedJobWithRunOnce('rec-runonce03', $this->serverDate('tomorrow'));

        $this->runJob('rec-runonce03');

        $log = $this->getLogContents();
        $this->assertStringContainsString('PAUSED', $log);
        $this->assertStringNotContainsString('Calling API', $log);
        $this->assertFileExists($runOnceFile, "Tomorrow's token must survive today's fire");
        $this->assertFileExists($pauseFile);
    }

    public function testUnreadableRunOnceIsDiscardedAndTheJobStaysPaused(): void
    {
        [$pauseFile, $runOnceFile] = $this->pausedJobWithRunOnce('rec-runonce04', null);
        file_put_contents($runOnceFile, 'not json');

        $this->runJob('rec-runonce04');

        $log = $this->getLogContents();
        $this->assertStringNotContainsString('Calling API', $log);
        $this->assertFileDoesNotExist($runOnceFile);
        $this->assertFileExists($pauseFile);
    }

    public function testMalformedRunDateIsDiscardedNotKeptAsFuture(): void
    {
        // "zzz" sorts after any date; without a format check it would never be consumed.
        [$pauseFile, $runOnceFile] = $this->pausedJobWithRunOnce('rec-runonce06', 'zzz');

        $this->runJob('rec-runonce06');

        $this->assertStringNotContainsString('Calling API', $this->getLogContents());
        $this->assertFileDoesNotExist($runOnceFile);
        $this->assertFileExists($pauseFile);
    }

    public function testRunOnceTokenWithoutAPauseIsIgnored(): void
    {
        // An active job runs every day regardless; the token is only read inside the
        // pause check.
        $this->createEnvFile(['APP_ENV' => 'testing', 'CRON_JWT' => 'test-jwt-token']);
        $this->createJobFile('rec-runonce05', [
            'jobId' => 'rec-runonce05',
            'endpoint' => '/api/equipment/heater/on',
            'apiBaseUrl' => 'http://localhost:8080',
            'recurring' => true,
        ]);
        file_put_contents(
            $this->testDir . '/storage/state/run-once-rec-runonce05.json',
            json_encode(['run_date' => $this->serverDate()])
        );

        $this->runJob('rec-runonce05');

        $log = $this->getLogContents();
        $this->assertStringNotContainsString('RUN ONCE', $log);
        $this->assertStringContainsString('Calling API', $log);
    }

    public function testOneOffJobIgnoresPauseFile(): void
    {
        $this->createEnvFile([
            'APP_ENV' => 'testing',
            'CRON_JWT' => 'test-jwt-token',
        ]);

        $this->createJobFile('job-oneoff222', [
            'jobId' => 'job-oneoff222',
            'endpoint' => '/api/equipment/heater/on',
            'apiBaseUrl' => 'http://localhost:8080',
            'recurring' => false,
        ]);

        file_put_contents(
            $this->testDir . '/storage/state/pause-job-oneoff222.json',
            json_encode(['paused_at' => date('c')])
        );

        $output = [];
        $exitCode = 0;
        exec(
            sprintf('bash %s %s 2>&1', escapeshellarg($this->scriptPath), 'job-oneoff222'),
            $output,
            $exitCode
        );

        $log = $this->getLogContents();
        $this->assertStringNotContainsString('PAUSED', $log, 'One-off jobs should not check pause files');
        $this->assertStringContainsString('Calling API', $log);
    }

    public function testOneOffJobIgnoresSkipFile(): void
    {
        $this->createEnvFile([
            'APP_ENV' => 'testing',
            'CRON_JWT' => 'test-jwt-token',
        ]);

        $this->createJobFile('job-oneoff111', [
            'jobId' => 'job-oneoff111',
            'endpoint' => '/api/equipment/heater/on',
            'apiBaseUrl' => 'http://localhost:8080',
            'recurring' => false,
        ]);

        // Create a skip file (shouldn't be checked for one-off jobs)
        $today = date('Y-m-d');
        file_put_contents(
            $this->testDir . '/storage/state/skip-job-oneoff111.json',
            json_encode(['skip_date' => $today, 'created_at' => date('c')])
        );

        $output = [];
        $exitCode = 0;
        exec(
            sprintf('bash %s %s 2>&1', escapeshellarg($this->scriptPath), 'job-oneoff111'),
            $output,
            $exitCode
        );

        // Log should NOT mention SKIPPED (one-off jobs ignore skip files)
        $log = $this->getLogContents();
        $this->assertStringNotContainsString('SKIPPED', $log, 'One-off jobs should not check skip files');

        // Should attempt API call (normal execution)
        $this->assertStringContainsString('Calling API', $log, 'One-off job should execute normally');

        // Skip file should still exist (not consumed by one-off job logic)
        $this->assertFileExists(
            $this->testDir . '/storage/state/skip-job-oneoff111.json',
            'Skip file should not be consumed by one-off job'
        );
    }

    // ========== Original Tests ==========

    public function testMissingJobFileLogsError(): void
    {
        // Create .env with CRON_JWT
        $this->createEnvFile([
            'APP_ENV' => 'testing',
            'CRON_JWT' => 'test-jwt-token',
        ]);

        // Don't create job file

        // Run the script
        $output = [];
        $exitCode = 0;
        exec(
            sprintf('bash %s %s 2>&1', escapeshellarg($this->scriptPath), 'job-missing'),
            $output,
            $exitCode
        );

        // Should have failed
        $this->assertNotEquals(0, $exitCode, 'Script should exit with non-zero when job file missing');

        // Should have logged the error
        $log = $this->getLogContents();
        $this->assertStringContainsString('ERROR', $log, 'Log should contain ERROR');
        $this->assertStringContainsString('Job file not found', $log, 'Log should mention job file');
    }
}

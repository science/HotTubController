<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use HotTub\Controllers\EquipmentController;
use HotTub\Controllers\BlindsController;
use HotTub\Controllers\AuthController;
use HotTub\Controllers\ScheduleController;
use HotTub\Controllers\UserController;
use HotTub\Controllers\TemperatureController;
use HotTub\Controllers\MaintenanceController;
use HotTub\Controllers\Esp32SensorConfigController;
use HotTub\Controllers\TargetTemperatureController;
use HotTub\Controllers\HeatTargetSettingsController;
use HotTub\Controllers\HeatingCharacteristicsController;
use HotTub\Controllers\DashboardController;
use HotTub\Services\HeatingCharacteristicsService;
use HotTub\Services\Esp32TemperatureService;
use HotTub\Services\Esp32SensorConfigService;
use HotTub\Services\Esp32CalibratedTemperatureService;
use HotTub\Services\TargetTemperatureService;
use HotTub\Services\HeatTargetSettingsService;
use HotTub\Services\LogRotationService;
use HotTub\Services\ScheduledJobsCleanupService;
use HotTub\Services\EnvLoader;
use HotTub\Services\CookieHelper;
use HotTub\Services\EquipmentStatusService;
use HotTub\Services\HeaterControlService;
use HotTub\Services\IotApiClientFactory;
use HotTub\Services\AuthService;
use HotTub\Services\UserRepositoryFactory;
use HotTub\Services\SchedulerService;
use HotTub\Services\DtdtService;
use HotTub\Services\CrontabAdapter;
use HotTub\Services\CrontabBackupService;
use HotTub\Services\HealthchecksClientFactory;
use HotTub\Services\RequestLogger;
use HotTub\Services\RefreshScheduleCalculator;
use HotTub\Middleware\AuthMiddleware;
use HotTub\Middleware\CorsMiddleware;
use HotTub\Routing\Router;

// Start timing for request logging
$requestStartTime = microtime(true);

// Load environment configuration from .env file
// This enables simple FTP/cPanel deployment: just copy the correct .env file
$loader = new EnvLoader();
$envPath = $loader->getDefaultPath();

if (file_exists($envPath)) {
    // File-based config (preferred for production deployments)
    $config = $loader->load($envPath);
} else {
    // Fallback to system environment (for container/PaaS deployments)
    $config = [
        'APP_ENV' => $_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'development',
        'IFTTT_MODE' => $_ENV['IFTTT_MODE'] ?? getenv('IFTTT_MODE') ?: 'auto',
        'IFTTT_WEBHOOK_KEY' => $_ENV['IFTTT_WEBHOOK_KEY'] ?? getenv('IFTTT_WEBHOOK_KEY') ?: null,
        'IOT_API_URL' => $_ENV['IOT_API_URL'] ?? getenv('IOT_API_URL') ?: null,
        'IOT_API_JWT' => $_ENV['IOT_API_JWT'] ?? getenv('IOT_API_JWT') ?: null,
    ];
}

// CORS middleware
$allowedOrigins = ['http://localhost:5173', 'https://misuse.org'];
$cors = new CorsMiddleware($allowedOrigins);

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

// Handle CORS headers and preflight
$corsResult = $cors->handle($origin, $method);
if ($corsResult !== null) {
    http_response_code($corsResult['status']);
    exit;
}

// Paths
$logFile = __DIR__ . '/../logs/events.log';
$apiLogFile = __DIR__ . '/../storage/logs/api.log';
$usersFile = __DIR__ . '/../storage/users/users.json';

// Create request logger for API audit trail
$requestLogger = new RequestLogger($apiLogFile);

// Create user repository with bootstrap logic
$userRepoFactory = new UserRepositoryFactory($usersFile, $config);
$userRepository = $userRepoFactory->create();

// Create services
$authService = new AuthService($userRepository, $config);
$authMiddleware = new AuthMiddleware($authService);
$authController = new AuthController($authService);
$cookieHelper = new CookieHelper(CookieHelper::deriveAppBasePath());
$userController = new UserController($userRepository);

// Create the device-command client via factory (uses EXTERNAL_API_MODE from
// config). 2026-07 cutover: IotApiClient (misuse.org/iot -> HA) replaced
// IftttClient behind the same IftttClientInterface — consumers unchanged.
// Rollback = swap IotApiClientFactory back to IftttClientFactory here.
$factory = new IotApiClientFactory($config, $logFile);
$iftttClient = $factory->create();

// Create equipment status service for tracking heater/pump state
// Note: Created initially without event logging, then used by temperature service.
// Event logging depends on temperature service for current water temp at time of heater events.
$equipmentStatusFile = __DIR__ . '/../storage/state/equipment-status.json';
$equipmentEventLogFile = __DIR__ . '/../storage/logs/equipment-events.log';
$equipmentStatusService = new EquipmentStatusService($equipmentStatusFile);

// Note: EquipmentController is created AFTER TargetTemperatureService (see below)
// because heaterOff() needs to cancel heat-to-target when user manually turns off heater

// Create blinds controller (optional feature, isolated by config)
$blindsController = new BlindsController($logFile, $iftttClient, $config);

// Create ESP32 temperature service (used for reading stored data, not for receiving)
// Note: Temperature data is received via api/esp32/temperature/index.php (thin handler)
$esp32TemperatureFile = __DIR__ . '/../storage/state/esp32-temperature.json';
$esp32ConfigFile = __DIR__ . '/../storage/state/esp32-sensor-config.json';
$temperatureLogDir = __DIR__ . '/../storage/logs';
$esp32TemperatureService = new Esp32TemperatureService($esp32TemperatureFile, $equipmentStatusService);
$esp32SensorConfigService = new Esp32SensorConfigService($esp32ConfigFile);

// Enable equipment event logging now that temperature service exists.
// Sensor config lets entries record the water-role sensor's raw reading + offset.
$equipmentStatusService->enableEventLogging($equipmentEventLogFile, $esp32TemperatureService, $esp32SensorConfigService);
$esp32CalibratedService = new Esp32CalibratedTemperatureService($esp32TemperatureService, $esp32SensorConfigService);
$esp32SensorConfigController = new Esp32SensorConfigController($esp32SensorConfigService, $esp32TemperatureService);

// Create heat-target settings service and controller
$heatTargetSettingsFile = __DIR__ . '/../storage/state/heat-target-settings.json';
$heatTargetSettingsService = new HeatTargetSettingsService($heatTargetSettingsFile);
$heatTargetSettingsController = new HeatTargetSettingsController($heatTargetSettingsService);

// Create temperature controller (ESP32 only)
$temperatureController = new TemperatureController($esp32CalibratedService);

// Create scheduler service and controller
$jobsDir = __DIR__ . '/../storage/scheduled-jobs';
$cronRunnerPath = __DIR__ . '/../storage/bin/cron-runner.sh';
$crontabBackupDir = __DIR__ . '/../storage/crontab-backups';

// Construct API base URL from request
$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$scriptDir = dirname($_SERVER['SCRIPT_NAME']);
$apiBaseUrl = $protocol . '://' . $host . $scriptDir;

// Create crontab adapter with backup service
$crontabBackupService = new CrontabBackupService($crontabBackupDir);
$crontabAdapter = new CrontabAdapter($crontabBackupService);

// Path for stall event file (used by health endpoint and target temperature service)
$stallEventFile = __DIR__ . '/../storage/state/last-stall-event.json';

// Unified hardware control: single point for all IFTTT triggers
// Includes crontab access for watchdog cron cleanup on heater-on events
$scheduledJobsDir = __DIR__ . '/../storage/scheduled-jobs';
$heaterControlService = new HeaterControlService($iftttClient, $equipmentStatusService, $crontabAdapter, $scheduledJobsDir);

// Create target temperature service and controller
// (for automated heating to target temperature)
$targetTempStateFile = __DIR__ . '/../storage/state/target-temperature.json';
$heatingCharacteristicsResultsFile = __DIR__ . '/../storage/state/heating-characteristics.json';
$targetTemperatureService = new TargetTemperatureService(
    $targetTempStateFile,
    $heaterControlService,
    $equipmentStatusService,
    $esp32TemperatureService,
    $crontabAdapter,
    $cronRunnerPath,
    $apiBaseUrl,
    $esp32SensorConfigService,
    null, // CronSchedulingService (auto-created from crontabAdapter)
    $heatTargetSettingsService,
    $stallEventFile,
    $equipmentEventLogFile,
    $heatingCharacteristicsResultsFile
);
$targetTemperatureController = new TargetTemperatureController($targetTemperatureService);

// Create equipment controller with IFTTT client, status service, and target temp service
// Note: TargetTemperatureService is passed so heaterOff() can cancel heat-to-target
// (manual user action should override automation)
$equipmentController = new EquipmentController($logFile, $heaterControlService, $equipmentStatusService, $targetTemperatureService);

// Create Healthchecks.io client for job monitoring (feature flag: disabled if no API key)
$healthchecksFactory = new HealthchecksClientFactory($config);
$healthchecksClient = $healthchecksFactory->create();

$schedulerService = new SchedulerService(
    $jobsDir,
    $cronRunnerPath,
    $apiBaseUrl,
    $crontabAdapter,
    null, // TimeConverter (use default)
    $healthchecksClient
);

// Create DTDT (Dynamic Time to Desired Temperature) service
$dtdtService = new DtdtService(
    $schedulerService,
    $targetTemperatureService,
    $esp32CalibratedService,
    $heatingCharacteristicsResultsFile
);

$scheduleController = new ScheduleController($schedulerService, $dtdtService, $heatTargetSettingsService);

// Create maintenance controller for log rotation and job cleanup
// Loads ping URL from state file (created by deploy script)
$logsDir = __DIR__ . '/../storage/logs';
$logRotationService = new LogRotationService();
$logRotationHealthcheckStateFile = __DIR__ . '/../storage/state/log-rotation-healthcheck.json';
$logRotationPingUrl = null;
if (file_exists($logRotationHealthcheckStateFile)) {
    $logRotationState = json_decode(file_get_contents($logRotationHealthcheckStateFile), true);
    $logRotationPingUrl = $logRotationState['ping_url'] ?? null;
}
$jobsCleanupService = new ScheduledJobsCleanupService($jobsDir, $crontabAdapter, 3600);
$maintenanceController = new MaintenanceController(
    $logRotationService,
    $logsDir,
    $healthchecksClient,
    $logRotationPingUrl,
    $jobsCleanupService,
    $crontabBackupService
);

// Parse request URI
// Note: /api/cron/health endpoint bypasses this framework via cron-health.php
// to avoid ModSecurity blocking POST requests on shared hosting
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Strip base path for subdirectory deployments (e.g., /tub/backend/public)
$scriptName = dirname($_SERVER['SCRIPT_NAME']);
if ($scriptName !== '/' && str_starts_with($uri, $scriptName)) {
    $uri = substr($uri, strlen($scriptName)) ?: '/';
}

// Get headers and cookies for auth
$headers = [];
if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
    $headers['Authorization'] = $_SERVER['HTTP_AUTHORIZATION'];
}
$cookies = $_COOKIE;

// Auth middleware for protected routes
$requireAuth = fn() => $authMiddleware->requireAuth($headers, $cookies);
$requireAdmin = fn() => $authMiddleware->requireAdmin($headers, $cookies);
$requireWrite = fn() => $authMiddleware->requireWrite($headers, $cookies);

// Configure routes
$router = new Router();

// /api/health and /api/dashboard share one builder so the two can't drift apart.
$healthResponse = fn() => buildHealthResponse(
    $equipmentController,
    $blindsController,
    $heatTargetSettingsService,
    $stallEventFile,
    $targetTemperatureService,
    $authMiddleware,
    $headers,
    $cookies
);

// One snapshot of everything the dashboard shows, plus when to ask again (see
// DashboardController / RefreshScheduleCalculator).
$dashboardController = new DashboardController(
    health: $healthResponse,
    temperatures: fn() => $temperatureController->getAll(),
    schedule: fn() => $scheduleController->list(),
    heatTarget: fn() => $targetTemperatureController->status(),
    heatTargetEnabled: fn() => $heatTargetSettingsService->isEnabled(),
    reportTiming: fn() => $esp32TemperatureService->getLatest(),
    calculator: new RefreshScheduleCalculator(),
);

// Public routes
$router->get('/api/health', $healthResponse);
$router->get('/api/dashboard', fn() => $dashboardController->get(), $requireAuth);

// Auth routes
$router->post('/api/auth/login', fn() => handleLogin($authController, $config, $cookieHelper));
$router->post('/api/auth/logout', fn() => handleLogout($authController, $cookieHelper));
$router->get('/api/auth/me', fn() => handleMe($authController, $headers, $cookies));

// Protected equipment routes (mutating → requireWrite; readonly tokens are denied)
$router->post('/api/equipment/heater/on', fn() => $equipmentController->heaterOn(), $requireWrite);
$router->post('/api/equipment/heater/off', fn() => $equipmentController->heaterOff($_GET['source'] ?? null), $requireWrite);
$router->post('/api/equipment/pump/run', fn() => $equipmentController->pumpRun(), $requireWrite);

// Target temperature routes (heat to specific temperature)
$router->post('/api/equipment/heat-to-target', fn() => handleHeatToTarget($targetTemperatureController), $requireWrite);
$router->get('/api/equipment/heat-to-target', fn() => $targetTemperatureController->status(), $requireAuth);
$router->delete('/api/equipment/heat-to-target', fn() => $targetTemperatureController->cancel(), $requireWrite);

// Protected blinds routes (optional feature - returns 404 if not enabled)
$router->post('/api/blinds/open', fn() => $blindsController->open(), $requireWrite);
$router->post('/api/blinds/close', fn() => $blindsController->close(), $requireWrite);

// Protected temperature routes (with auth middleware)
$router->get('/api/temperature', fn() => $temperatureController->get(), $requireAuth);
$router->get('/api/temperature/all', fn() => $temperatureController->getAll(), $requireAuth);

// Note: ESP32 temperature data is received directly by api/esp32/temperature/index.php
// This is a real file, not a rewrite - the thin handler lives at the URL it serves

// ESP32 sensor configuration endpoints (require auth)
$router->get('/api/esp32/sensors', fn() => $esp32SensorConfigController->list(), $requireAuth);
$router->put('/api/esp32/sensors/{address}', fn($params) => handleEsp32SensorUpdate($esp32SensorConfigController, $params['address']), $requireWrite);

// Heat-target settings endpoints
$router->get('/api/settings/heat-target', fn() => $heatTargetSettingsController->get(), $requireAuth);
$router->put('/api/settings/heat-target', fn() => handleHeatTargetSettingsUpdate($heatTargetSettingsController), $requireAdmin);
// Write-level: set ONLY the saved default target temp (Home dial). All other
// heat-target config stays admin-only on the route above.
$router->put('/api/settings/heat-target/temp', fn() => handleHeatTargetTempUpdate($heatTargetSettingsController), $requireWrite);

// Protected schedule routes (reads → requireAuth; mutations → requireWrite)
$router->post('/api/schedule', fn() => handleScheduleCreate($scheduleController), $requireWrite);
$router->get('/api/schedule', fn() => $scheduleController->list(), $requireAuth);
$router->delete('/api/schedule/{id}', fn($params) => $scheduleController->cancel($params['id']), $requireWrite);
$router->put('/api/schedule/{id}/target-temp', fn($params) => handleScheduleUpdateTargetTemp($scheduleController, $params['id']), $requireWrite);
// Switch one job between a fixed temperature and the ambient-matched curve.
$router->put('/api/schedule/{id}/heat-mode', fn($params) => handleScheduleUpdateHeatMode($scheduleController, $params['id']), $requireWrite);
// Move a one-off to a new time/temp in place (atomic; preserves the job id).
$router->put('/api/schedule/{id}/reschedule', fn($params) => handleScheduleReschedule($scheduleController, $params['id']), $requireWrite);
$router->post('/api/schedule/{id}/skip', fn($params) => $scheduleController->skip($params['id']), $requireWrite);
$router->delete('/api/schedule/{id}/skip', fn($params) => $scheduleController->unskip($params['id']), $requireWrite);
// Pause a recurring job indefinitely (POST) / resume it (DELETE).
$router->post('/api/schedule/{id}/pause', fn($params) => $scheduleController->pause($params['id']), $requireWrite);
$router->delete('/api/schedule/{id}/pause', fn($params) => $scheduleController->resume($params['id']), $requireWrite);
// While paused: run at the next scheduled time only, then stay paused (POST) / withdraw that (DELETE).
$router->post('/api/schedule/{id}/run-once', fn($params) => $scheduleController->runOnce($params['id']), $requireWrite);
$router->delete('/api/schedule/{id}/run-once', fn($params) => $scheduleController->cancelRunOnce($params['id']), $requireWrite);
// "Adjust just the next run": skip the recurring + a mode-aware one-off override (POST);
// undo back to the daily default (DELETE).
$router->post('/api/schedule/{id}/override-next', fn($params) => handleScheduleOverrideNext($scheduleController, $params['id']), $requireWrite);
$router->delete('/api/schedule/{id}/override-next', fn($params) => $scheduleController->clearOverride($params['id']), $requireWrite);

// Admin-only user management routes
$router->get('/api/users', fn() => $userController->list(), $requireAdmin);
$router->post('/api/users', fn() => handleUserCreate($userController), $requireAdmin);
$router->delete('/api/users/{username}', fn($params) => $userController->delete($params['username']), $requireAdmin);
$router->put('/api/users/{username}/password', fn($params) => handleUserPasswordUpdate($userController, $params['username']), $requireAdmin);

// Heating characteristics analysis (admin only)
$heatingCharacteristicsService = new HeatingCharacteristicsService();
$heatingCharacteristicsController = new HeatingCharacteristicsController(
    $heatingCharacteristicsService,
    $heatingCharacteristicsResultsFile,
    $logsDir,
    $equipmentEventLogFile
);

// Admin-only heating characteristics analysis
$router->get('/api/admin/heating-characteristics', fn() => $heatingCharacteristicsController->get(), $requireAdmin);
$router->post('/api/admin/heating-characteristics/generate', fn() => $heatingCharacteristicsController->generate($_GET), $requireAdmin);

// Admin-only system diagnostics
$router->get('/api/admin/crontab', fn() => [
    'status' => 200,
    'body' => [
        'entries' => $crontabAdapter->listEntries(),
        'count' => count($crontabAdapter->listEntries()),
        'timestamp' => date('c'),
    ],
], $requireAdmin);

// Protected maintenance routes (called by cron with CRON_JWT)
// Note: /api/cron/health bypasses framework via .htaccess -> cron-health.php
$router->post('/api/maintenance/logs/rotate', fn() => $maintenanceController->rotateLogs(), $requireWrite);
$router->post('/api/maintenance/jobs/cleanup', fn() => $maintenanceController->cleanupOrphanedJobs(), $requireWrite);
$router->post('/api/maintenance/all', fn() => $maintenanceController->runAll(), $requireWrite);
$router->post('/api/maintenance/heat-target-check', fn() => $targetTemperatureController->check(), $requireWrite);
$router->post('/api/maintenance/dtdt-wakeup', fn() => handleDtdtWakeUp($dtdtService), $requireWrite);

// Global read-only enforcement (belt-and-suspenders to the per-route requireWrite
// guard): a 'readonly' token may only issue safe (non-mutating) HTTP methods. This
// also covers any future mutating route that forgets to use $requireWrite.
$guardUser = $authMiddleware->authenticate($headers, $cookies);
$readonlyBlocked = $guardUser !== null
    && ($guardUser['role'] ?? '') === 'readonly'
    && !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);

// Dispatch request
$response = $readonlyBlocked
    ? ['status' => 403, 'body' => ['error' => 'Read-only access: write operations are not permitted']]
    : $router->dispatch($method, $uri);

http_response_code($response['status']);
echo json_encode($response['body']);

// Log the request
$responseTimeMs = (microtime(true) - $requestStartTime) * 1000;
$clientIp = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$errorMsg = ($response['status'] >= 400 && isset($response['body']['error']))
    ? $response['body']['error']
    : null;

// Try to get authenticated username from auth middleware (if available)
// Note: authenticate() returns user array on success, null on failure (no exceptions)
$loggedUsername = null;
$user = $authMiddleware->authenticate($headers, $cookies);
if ($user !== null && isset($user['sub'])) {
    $loggedUsername = $user['sub'];
}

$requestLogger->log(
    method: $method,
    uri: $uri,
    statusCode: $response['status'],
    ip: $clientIp,
    responseTimeMs: $responseTimeMs,
    username: $loggedUsername,
    error: $errorMsg
);

/**
 * GET /api/health body: equipment status, feature flags, heat-target settings and the
 * last stall event. Public, but the dynamic-target preview is attached only for an
 * authenticated caller.
 */
function buildHealthResponse(
    EquipmentController $equipmentController,
    BlindsController $blindsController,
    HeatTargetSettingsService $heatTargetSettingsService,
    string $stallEventFile,
    TargetTemperatureService $targetTemperatureService,
    AuthMiddleware $authMiddleware,
    array $headers,
    array $cookies
): array {
    $response = $equipmentController->health();
    $response['body']['blindsEnabled'] = $blindsController->isEnabled();
    $response['body']['heatTargetSettings'] = [
        'enabled' => $heatTargetSettingsService->isEnabled(),
        'target_temp_f' => $heatTargetSettingsService->getTargetTempF(),
        'timezone' => $heatTargetSettingsService->getTimezone(),
        'schedule_mode' => $heatTargetSettingsService->getScheduleMode(),
        'stall_grace_period_minutes' => $heatTargetSettingsService->getStallGracePeriodMinutes(),
        'stall_timeout_minutes' => $heatTargetSettingsService->getStallTimeoutMinutes(),
        'dynamic_mode' => $heatTargetSettingsService->isDynamicMode(),
        'calibration_points' => $heatTargetSettingsService->getCalibrationPoints(),
    ];
    // The card's live "what would the curve pick right now" projection. /api/health is
    // public, and this carries an outdoor-air reading plus a sensor-offline signal —
    // telemetry the rest of the API keeps behind auth — so it's attached only for a
    // recognised caller. A soft check: authenticate() returns null instead of an error
    // envelope, so anonymous callers still get a normal health response.
    if ($authMiddleware->authenticate($headers, $cookies) !== null) {
        $response['body']['heatTargetSettings']['dynamic_preview'] =
            $targetTemperatureService->previewDynamicTarget();
    }
    // Include last stall event if it exists
    if (file_exists($stallEventFile)) {
        $stallData = json_decode(file_get_contents($stallEventFile), true);
        if (is_array($stallData)) {
            $response['body']['lastStallEvent'] = $stallData;
        }
    }
    return $response;
}

// Auth route handlers
function handleLogin(AuthController $controller, array $config, CookieHelper $cookieHelper): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $username = $input['username'] ?? '';
    $password = $input['password'] ?? '';

    $response = $controller->login($username, $password);

    // Set httpOnly cookie if login successful
    if ($response['status'] === 200 && isset($response['body']['token'])) {
        $expirySeconds = (int)($config['JWT_EXPIRY_HOURS'] ?? 24) * 3600;
        setcookie(
            $cookieHelper->getCookieName(),
            $response['body']['token'],
            $cookieHelper->getAuthCookieOptions($response['body']['token'], $expirySeconds)
        );
    }

    return $response;
}

function handleLogout(AuthController $controller, CookieHelper $cookieHelper): array
{
    // Clear the auth cookie
    setcookie(
        $cookieHelper->getCookieName(),
        '',
        $cookieHelper->getClearCookieOptions()
    );

    return $controller->logout();
}

function handleMe(AuthController $controller, array $headers, array $cookies): array
{
    // Try Authorization header first, then cookie
    $token = null;
    if (isset($headers['Authorization']) && str_starts_with($headers['Authorization'], 'Bearer ')) {
        $token = substr($headers['Authorization'], 7);
    } elseif (isset($cookies['auth_token'])) {
        $token = $cookies['auth_token'];
    }

    if ($token === null) {
        return [
            'status' => 401,
            'body' => ['error' => 'Authentication required'],
        ];
    }

    return $controller->me($token);
}

function handleScheduleCreate(ScheduleController $controller): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    return $controller->create($input);
}

function handleUserCreate(UserController $controller): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    return $controller->create($input);
}

function handleUserPasswordUpdate(UserController $controller, string $username): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    return $controller->updatePassword($username, $input);
}

function handleEsp32SensorUpdate(Esp32SensorConfigController $controller, string $address): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    return $controller->update($address, $input);
}

function handleHeatToTarget(TargetTemperatureController $controller): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    return $controller->start($input);
}

function handleHeatTargetSettingsUpdate(HeatTargetSettingsController $controller): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    return $controller->update($input);
}

function handleHeatTargetTempUpdate(HeatTargetSettingsController $controller): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    return $controller->updateTemp($input);
}

function handleScheduleUpdateTargetTemp(ScheduleController $controller, string $jobId): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    return $controller->updateTargetTemp($jobId, $input);
}

function handleScheduleUpdateHeatMode(ScheduleController $controller, string $jobId): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    return $controller->updateHeatMode($jobId, $input);
}

function handleScheduleReschedule(ScheduleController $controller, string $jobId): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    return $controller->reschedule($jobId, $input);
}

function handleScheduleOverrideNext(ScheduleController $controller, string $jobId): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    return $controller->overrideNext($jobId, $input);
}

function handleDtdtWakeUp(DtdtService $dtdtService): array
{
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $result = $dtdtService->handleWakeUp($input);
    $status = isset($result['error']) ? 400 : 200;
    return ['status' => $status, 'body' => $result];
}

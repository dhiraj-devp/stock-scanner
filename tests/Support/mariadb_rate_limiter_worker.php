<?php

declare(strict_types=1);

/**
 * Standalone child CLI worker for real OS multi-process MariaDB GrowwRateLimiter testing.
 * Usage:
 *   php mariadb_rate_limiter_worker.php <action> <workerId> <barrierTs> <iterations> <maxPerSec> <maxPerMin> [arg]
 *
 * Actions:
 *   burst_acquire     : Wait until barrierTs, then call tryAcquireSlot() <iterations> times concurrently.
 *   register_cooldown : Call registerCooldown((float) $arg) immediately.
 *   check_cooldown    : Wait until barrierTs, then check tryAcquireSlot() and getCooldownRemainingSeconds().
 */

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$action = $argv[1] ?? 'burst_acquire';
$workerId = (int) ($argv[2] ?? 0);
$barrierTs = (float) ($argv[3] ?? 0.0);
$iterations = (int) ($argv[4] ?? 1);
$maxPerSec = (int) ($argv[5] ?? 10);
$maxPerMin = (int) ($argv[6] ?? 300);
$extraArg = $argv[7] ?? null;

$pid = getmypid();

if ($barrierTs > 0.0) {
    $waitMicros = (int) round(($barrierTs - microtime(true)) * 1_000_000);
    if ($waitMicros > 0) {
        usleep($waitMicros);
    }
}

$limiter = new App\Services\MarketData\GrowwRateLimiter($maxPerSec, $maxPerMin, 'database');
$results = [];
$errors = [];

try {
    if ($action === 'register_cooldown') {
        $seconds = (float) ($extraArg ?? 2.5);
        $until = $limiter->registerCooldown($seconds);
        $results[] = [
            'registered_until' => $until,
            'remaining_seconds' => $limiter->getCooldownRemainingSeconds(),
        ];
    } elseif ($action === 'check_cooldown') {
        for ($i = 0; $i < $iterations; $i++) {
            $slot = $limiter->tryAcquireSlot();
            $rem = $limiter->getCooldownRemainingSeconds();
            $results[] = [
                'allowed' => $slot['allowed'],
                'cooldown_active' => $slot['cooldown_active'],
                'wait_micros' => $slot['wait_micros'],
                'remaining_seconds' => $rem,
                'at' => microtime(true),
            ];
        }
    } else {
        for ($i = 0; $i < $iterations; $i++) {
            $slot = $limiter->tryAcquireSlot();
            $results[] = [
                'allowed' => $slot['allowed'],
                'cooldown_active' => $slot['cooldown_active'],
                'wait_micros' => $slot['wait_micros'],
                'at' => microtime(true),
            ];
        }
    }
} catch (Throwable $e) {
    $errors[] = [
        'class' => get_class($e),
        'message' => $e->getMessage(),
    ];
}

echo json_encode([
    'worker_id' => $workerId,
    'pid' => $pid,
    'connection' => config('database.default'),
    'database' => Illuminate\Support\Facades\DB::connection()->getDatabaseName(),
    'cache_driver' => config('cache.default'),
    'results' => $results,
    'errors' => $errors,
]);

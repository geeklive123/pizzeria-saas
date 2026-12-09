<?php

use App\Services\ActiveBankCheckLimiter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Process\Process;

if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'mysql'
    || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '33320'
    || getenv('DB_DATABASE') !== 'masa_hybrid_race_20261209' || getenv('CACHE_STORE') !== 'database'
    || getenv('DB_URL')) {
    throw new RuntimeException('Isolated test environment required.');
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$server = DB::selectOne('SELECT DATABASE() AS db, @@port AS port, @@datadir AS datadir');
if ($server->db !== 'masa_hybrid_race_20261209' || (int) $server->port !== 33320
    || ! str_contains($server->datadir, 'masa-online-mariadb-8ff422cd7c934bf39c1729263f348fda')) {
    throw new RuntimeException('Unexpected server or data directory.');
}
$runId = getenv('RACE_RUN_ID');
if (! is_string($runId) || ! preg_match('/^[a-f0-9]{32}$/D', $runId)) {
    throw new RuntimeException('Unique run ID required.');
}
$dir = dirname(__DIR__, 2).'/storage/app/private/atomic-limiter-race-'.$runId;
if (! is_dir($dir)) {
    mkdir($dir, 0700, true);
}
$mode = $argv[1] ?? '';
if ($mode === 'worker') {
    [$round, $index] = [(int) $argv[2], (int) $argv[3]];
    config(['cache.prefix' => 'atomic-test-'.$runId.'-'.$round.'-']);
    file_put_contents("$dir/ready-$round-$index", 'ready');
    $deadline = microtime(true) + 30;
    while (! is_file("$dir/go-$round") && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (! is_file("$dir/go-$round")) {
        throw new RuntimeException('Barrier timeout.');
    }
    $admitted = $rejected = 0;
    for ($i = 0; $i < 20; $i++) {
        app(ActiveBankCheckLimiter::class)->admit() === null ? $admitted++ : $rejected++;
    }
    echo json_encode(compact('admitted', 'rejected'), JSON_THROW_ON_ERROR);
    exit;
}
if ($mode !== '--run-isolated') {
    throw new RuntimeException('Explicit isolated mode required.');
}
$rounds = [];
for ($round = 1; $round <= 5; $round++) {
    if (is_file("$dir/go-$round")) {
        throw new RuntimeException('Race markers already exist.');
    }
    $workers = [];
    for ($i = 0; $i < 8; $i++) {
        if (is_file("$dir/ready-$round-$i")) {
            throw new RuntimeException('Race markers already exist.');
        }
        $worker = new Process([PHP_BINARY, __FILE__, 'worker', (string) $round, (string) $i]);
        $worker->setTimeout(90);
        $worker->start();
        $workers[] = $worker;
    }
    $deadline = microtime(true) + 30;
    do {
        $ready = count(glob("$dir/ready-$round-*"));
        if ($ready === 8) {
            break;
        } usleep(10000);
    } while (microtime(true) < $deadline);
    if ($ready !== 8) {
        throw new RuntimeException('Workers not ready.');
    }
    file_put_contents("$dir/go-$round", 'go');
    $a = $r = 0;
    foreach ($workers as $worker) {
        $worker->wait();
        if (! $worker->isSuccessful()) {
            throw new RuntimeException('Worker error: '.$worker->getErrorOutput());
        }
        $result = json_decode($worker->getOutput(), true);
        if (! is_array($result) || ! isset($result['admitted'], $result['rejected'])) {
            throw new RuntimeException('Invalid worker output: '.$worker->getOutput().' '.$worker->getErrorOutput());
        }
        $a += $result['admitted'];
        $r += $result['rejected'];
    }
    $rounds[] = ['round' => $round, 'attempts' => $a + $r, 'admitted' => $a, 'rejected' => $r];
    if ($a !== 120 || $r !== 40) {
        throw new RuntimeException('Atomicity failure: '.json_encode(end($rounds)));
    }
    echo json_encode(end($rounds), JSON_THROW_ON_ERROR).PHP_EOL;
}
// Use a new cache namespace and wait for the real one-minute expiration.
config(['cache.prefix' => 'atomic-expiration-test-'.$runId.'-']);
Cache::purge();
$limiter = app(ActiveBankCheckLimiter::class);
for ($i = 0; $i < 120; $i++) {
    if ($limiter->admit() !== null) {
        throw new RuntimeException('Early rejection.');
    }
}
if ($limiter->admit() === null) {
    throw new RuntimeException('Limit failed.');
}
echo "waiting_for_expiration\n";
sleep(61);
if ($limiter->admit() !== null || RateLimiter::attempts('storefront-active-bank-check-global') !== 1) {
    throw new RuntimeException('Window did not renew.');
}
echo "window_renewed\n";

<?php

use App\Actions\CancelUnpaidOnlineOrderAction;
use App\Actions\CloseCashSessionAction;
use App\Actions\DispatchOrderToKitchenWithPrintingAction;
use App\Actions\DynamicQrAction;
use App\Models\CashSession;
use App\Models\DynamicQrIntent;
use App\Models\OnlineOrderCancellationAudit;
use App\Models\OnlineOrderRequest;
use App\Models\Order;
use App\Models\PrintAgent;
use App\Models\User;
use App\Services\PrintAgentQueueService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

[$script, $database, $nonce, $directory, $workerId, $operation, $payload] = $argv;
$testDatabase = $database;
require __DIR__.'/qr_bootstrap.php';
useQrTestDatabase($database, $nonce);
config([
    'baneco.observations_enabled' => true,
    'storefront.demo_mode' => false,
    'storefront.delivery_payment_preparation_enabled' => true,
    'storefront.online_dynamic_qr_enabled' => true,
    'storefront.online_real_bank_enabled' => true,
]);
$args = json_decode(base64_decode($payload, true), true, 512, JSON_THROW_ON_ERROR);
if (! preg_match('/^[a-z0-9_-]+$/D', $workerId) || ! is_dir($directory) || ! preg_match('/^online-race-'.preg_quote($nonce, '/').'-[a-z0-9_]+$/D', basename($directory))) {
    throw new RuntimeException('Barrera de concurrencia inválida.');
}

if (isset($args['lock_ttl'])) {
    config(['baneco.intent_lock_seconds' => (int) $args['lock_ttl']]);
}

Http::fake(function ($request) use ($directory, $args) {
    $url = $request->url();
    if (str_contains($url, '/encrypt')) {
        return Http::response('"fake"');
    }
    if (str_contains($url, '/authenticate')) {
        return Http::response(['responseCode' => 0, 'token' => 'fake']);
    }
    if (str_contains($url, '/cancelQR')) {
        $countFile = $directory.'/bank_cancel_calls';
        $fp = fopen($countFile, 'c+');
        if ($fp && flock($fp, LOCK_EX)) {
            $current = (int) trim((string) stream_get_contents($fp));
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) ($current + 1));
            fflush($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
        }
        file_put_contents($directory.'/bank_cancelled', '1', LOCK_EX);
        usleep((int) (($args['slow_cancel_ms'] ?? 120) * 1000));

        return Http::response(['responseCode' => 0, 'message' => '']);
    }
    if (str_contains($url, '/statusQR/')) {
        $qr = rawurldecode(basename(parse_url($url, PHP_URL_PATH)));
        $intent = DynamicQrIntent::query()->where('bank_qr_id', $qr)->firstOrFail();
        usleep((int) (($args['slow_status_ms'] ?? 120) * 1000));

        $mode = $args['bank_mode'] ?? 'unpaid';
        $wasCancelled = is_file($directory.'/bank_cancelled');
        if ($mode === 'paid') {
            return Http::response([
                'responseCode' => 0,
                'statusQrCode' => 1,
                'payment' => [
                    'qrId' => $qr,
                    'amount' => $intent->amount,
                    'currency' => 'BOB',
                    'transactionId' => 'tx-mysql-'.$intent->id,
                ],
            ]);
        }
        if ($mode === 'late_after_cancel') {
            return Http::response([
                'responseCode' => 0,
                'statusQrCode' => 1,
                'payment' => [
                    'qrId' => $qr,
                    'amount' => $intent->amount,
                    'currency' => 'BOB',
                    'transactionId' => 'tx-late-'.$intent->id,
                ],
            ]);
        }

        return Http::response([
            'responseCode' => 0,
            'statusQrCode' => $wasCancelled ? 9 : 0,
            'payment' => [],
        ]);
    }

    throw new RuntimeException('Solicitud HTTP inesperada en worker MySQL: '.$url);
});

file_put_contents($directory.'/ready-'.$workerId, 'ready');
$deadline = microtime(true) + 60;
while (! is_file($directory.'/start') && microtime(true) < $deadline) {
    usleep(5000);
}
if (! is_file($directory.'/start')) {
    throw new RuntimeException('Timeout esperando señal de inicio de barrera.');
}

if (! empty($args['start_delay_ms'])) {
    usleep((int) $args['start_delay_ms'] * 1000);
}

if (! empty($args['inject_post_bank_db_failure'])) {
    OnlineOrderCancellationAudit::creating(function (): void {
        throw new PDOException('Simulated local DB failure right after bank statusQR=9 confirmation');
    });
}

$start = microtime(true);
try {
    if ($operation === 'pos_dispatch') {
        $order = Order::query()->findOrFail($args['order']);
        $actor = User::query()->findOrFail($args['user']);
        $res = app(DispatchOrderToKitchenWithPrintingAction::class)->execute($order, $actor);
        $value = ['dispatched' => $res->dispatch?->id];
    } elseif ($operation === 'cancel_unpaid') {
        $req = OnlineOrderRequest::query()->findOrFail($args['online_request']);
        $actor = User::query()->findOrFail($args['user']);
        $input = [
            'reason' => $args['reason'] ?? 'Cancelación concurrente verificada en MySQL',
            'confirmed' => '1',
        ];
        if (isset($args['physical_preparation'])) {
            $input['physical_preparation'] = $args['physical_preparation'];
            $input['physical_preparation_confirmed'] = '1';
        }
        $value = app(CancelUnpaidOnlineOrderAction::class)->execute($req, $actor, $input);
    } elseif ($operation === 'bank_check') {
        $intent = DynamicQrIntent::query()->findOrFail($args['intent']);
        $res = app(DynamicQrAction::class)->check($intent);
        $value = ['intent_status' => $res->status->value, 'issue_code' => $res->issue_code];
    } elseif ($operation === 'close_cash') {
        $session = CashSession::query()->findOrFail($args['session']);
        $actor = User::query()->findOrFail($args['user']);
        $closed = app(CloseCashSessionAction::class)->execute($session, '100.00', $actor);
        $value = ['cash_status' => $closed->status->value];
    } elseif ($operation === 'print_claim') {
        $agent = PrintAgent::query()->findOrFail($args['agent']);
        $claimed = app(PrintAgentQueueService::class)->claim($agent);
        $value = [
            'claimed' => $claimed !== null,
            'job_ulid' => $claimed['job']->ulid ?? null,
            'claim_token' => $claimed['claim_token'] ?? null,
        ];
    } elseif ($operation === 'print_printed') {
        $agent = PrintAgent::query()->findOrFail($args['agent']);
        $attempt = app(PrintAgentQueueService::class)->printed($agent, (string) $args['job_ulid'], (string) $args['claim_token']);
        $value = ['status' => $attempt->status->value, 'printed_at' => $attempt->printed_at?->toIso8601String()];
    } elseif ($operation === 'print_failed') {
        $agent = PrintAgent::query()->findOrFail($args['agent']);
        $attempt = app(PrintAgentQueueService::class)->failed($agent, (string) $args['job_ulid'], (string) $args['claim_token'], 'Printer out of paper');
        $value = ['status' => $attempt->status->value, 'available_at' => $attempt->available_at?->toIso8601String()];
    } else {
        throw new RuntimeException('Operación desconocida: '.$operation);
    }
} catch (DomainException $e) {
    $value = ['domain_rejected' => true, 'message' => $e->getMessage()];
} catch (ValidationException $e) {
    $value = ['validation_rejected' => true, 'errors' => $e->errors()];
} catch (PDOException $e) {
    $value = ['db_failed' => true, 'message' => $e->getMessage()];
}

$end = microtime(true);
echo json_encode([
    'worker' => $workerId,
    'operation' => $operation,
    'duration_ms' => (int) (($end - $start) * 1000),
    'result' => $value,
], JSON_THROW_ON_ERROR), PHP_EOL;

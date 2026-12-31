<?php

use App\Actions\ApplyInventoryMovementAction;
use App\Actions\CancelUnpaidOnlineOrderAction;
use App\Actions\CloseCashSessionAction;
use App\Actions\CreateOnlineOrderRequestAction;
use App\Actions\DynamicQrAction;
use App\Actions\OpenCashSessionAction;
use App\Enums\CashSessionStatus;
use App\Enums\DynamicQrStatus;
use App\Enums\InventoryMovementType;
use App\Enums\InventoryReservationStatus;
use App\Enums\KitchenDispatchStatus;
use App\Enums\MembershipRole;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\PrintAttemptStatus;
use App\Enums\PrinterPurpose;
use App\Enums\ProductType;
use App\Models\BankQrSetting;
use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Company;
use App\Models\DynamicQrIntent;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\KitchenDispatch;
use App\Models\Membership;
use App\Models\OnlineOrderCancellationAudit;
use App\Models\OnlineOrderRequest;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PrintAgent;
use App\Models\PrintAttempt;
use App\Models\PrinterSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Unit;
use App\Models\User;
use App\Services\CreatePendingOnlineOrder;
use App\Services\OnlineOrderActionContext;
use App\Services\PrepareOnlineQrOperation;
use App\Services\PrintAgentQueueService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

if (($argv[1] ?? null) !== '--create-isolated-database') {
    throw new RuntimeException('Se requiere --create-isolated-database.');
}

$nonce = bin2hex(random_bytes(6));
$database = 'pizzeria_qr_test_'.$nonce;
$testDatabase = $database;
require __DIR__.'/qr_bootstrap.php';

$cfg = config('database.connections.mysql');
$admin = new PDO(
    'mysql:host='.$cfg['host'].';port='.(int) $cfg['port'].';charset=utf8mb4',
    $cfg['username'],
    $cfg['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$check = $admin->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
$check->execute([$database]);
if ((int) $check->fetchColumn() !== 0) {
    throw new RuntimeException('La base aislada ya existe.');
}

$admin->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

try {
    useQrTestDatabase($database);
    DB::statement('CREATE TABLE qr_concurrency_guard (nonce VARCHAR(12) NOT NULL PRIMARY KEY) ENGINE=InnoDB');
    DB::table('qr_concurrency_guard')->insert(['nonce' => $nonce]);

    if (Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]) !== 0) {
        throw new RuntimeException('Fallaron migraciones MySQL: '.Artisan::output());
    }

    $badEngines = DB::select('SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND ENGINE <> ?', ['InnoDB']);
    if ($badEngines) {
        throw new RuntimeException('Se detectaron tablas fuera de InnoDB.');
    }

    config([
        'baneco.observations_enabled' => true,
        'storefront.demo_mode' => false,
        'storefront.delivery_payment_preparation_enabled' => true,
        'storefront.online_dynamic_qr_enabled' => true,
        'storefront.online_real_bank_enabled' => true,
    ]);

    $createScenario = function (string $tag): array {
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $category = Category::factory()->for($company)->create(['is_active' => true]);
        $product = Product::factory()->for($category)->create([
            'company_id' => $company->id,
            'type' => ProductType::Beverage,
            'name' => 'Producto MySQL '.$tag,
            'is_active' => true,
        ]);
        $variant = ProductVariant::factory()->for($product)->create([
            'company_id' => $company->id,
            'name' => 'Unidad',
            'price' => '45.00',
            'is_active' => true,
            'requires_preparation' => true,
        ]);

        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->owner()->create();

        $cashier = User::factory()->create();
        Membership::factory()->for($company)->for($cashier)->create(['role' => MembershipRole::Cashier]);

        $register = CashRegister::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'name' => 'Caja '.$tag,
            'is_active' => true,
        ]);
        $session = app(OpenCashSessionAction::class)->execute($register, '100.00', $cashier);

        $unit = Unit::factory()->for($company)->create();
        $stock = InventoryItem::query()->create([
            'company_id' => $company->id,
            'unit_id' => $unit->id,
            'product_variant_id' => $variant->id,
            'name' => 'Stock '.$tag,
            'is_active' => true,
        ]);
        app(ApplyInventoryMovementAction::class)->execute(
            $company,
            $branch,
            $stock,
            InventoryMovementType::AdjustmentIn,
            '10.000',
            '10.000000',
            $owner,
            reason: 'Stock inicial MySQL '.$tag,
        );

        foreach ([PrinterPurpose::Kitchen, PrinterPurpose::CustomerTicket] as $purpose) {
            PrinterSetting::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'purpose' => $purpose,
                'windows_printer_name' => 'Printer '.$purpose->value,
                'is_active' => true,
                'auto_print' => true,
                'copies' => 1,
                'paper_width_mm' => 80,
            ]);
        }

        BankQrSetting::query()->create([
            'company_id' => $company->id,
            'active_scope' => $company->id.':company',
            'credentials' => ['username' => 'fake', 'password' => 'fake', 'aes_key' => 'fake', 'account_credit' => 'fake'],
        ]);

        config([
            'storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []],
        ]);

        $guardDigest = hash('sha256', 'guard-'.$tag);
        $guardId = DB::table('online_checkout_guards')->insertGetId([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'session_digest' => $guardDigest,
            'public_id' => (string) Str::uuid(),
            'capability_hash' => hash('sha256', 'secret-'.$tag),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $onlineRequest = app(CreateOnlineOrderRequestAction::class)->execute($company, $branch, [
            'idempotency_key' => (string) Str::uuid(),
            'customer_name' => 'Cliente Concurrente '.$tag,
            'customer_phone' => '70011111',
            'fulfillment' => 'pickup',
            'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 2]],
        ], true, $guardId);

        app(CreatePendingOnlineOrder::class)->execute($company, $branch, $onlineRequest);
        $onlineRequest->refresh();
        $order = Order::query()->findOrFail($onlineRequest->pos_order_id);

        $intent = app(PrepareOnlineQrOperation::class)->withPendingOperation(
            $company,
            $branch,
            $onlineRequest,
            function (OnlineOrderRequest $locked, CashSession $cash, User $actor, object $operation) use ($order): DynamicQrIntent {
                $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $ctx = OnlineOrderActionContext::fromLinkedOperation($locked, $cash, $actor, $operation, $lockedOrder);

                return app(DynamicQrAction::class)->prepareOnline($lockedOrder, $cash, $actor, $operation, $ctx);
            },
        );
        $intent->forceFill([
            'status' => DynamicQrStatus::Pending,
            'generation_phase' => 'issued',
            'bank_qr_id' => 'qr-mysql-'.$tag.'-'.$intent->id,
            'qr_image' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=',
        ])->save();

        return compact('company', 'branch', 'owner', 'cashier', 'session', 'onlineRequest', 'order', 'intent', 'stock');
    };

    $runRace = function (string $case, array $operations, ?string $reuseDirectory = null) use ($database, $nonce): array {
        $directory = $reuseDirectory ?? (sys_get_temp_dir().DIRECTORY_SEPARATOR.'online-race-'.$nonce.'-'.$case);
        if (! is_dir($directory) && ! mkdir($directory, 0700)) {
            throw new RuntimeException('No se pudo crear directorio de barrera: '.$case);
        }
        foreach (glob($directory.'/ready-*') ?: [] as $readyFile) {
            @unlink($readyFile);
        }
        @unlink($directory.'/start');

        $workers = [];
        foreach ($operations as $id => [$op, $args]) {
            $worker = new Process([
                PHP_BINARY,
                __DIR__.'/online_unpaid_worker.php',
                $database,
                $nonce,
                $directory,
                $id,
                $op,
                base64_encode(json_encode($args, JSON_THROW_ON_ERROR)),
            ], dirname(__DIR__, 2), [
                'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                'DB_HOST' => (string) config('database.connections.mysql.host'),
                'DB_PORT' => (string) config('database.connections.mysql.port'),
                'DB_USERNAME' => (string) config('database.connections.mysql.username'),
                'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
            ]);
            $worker->setTimeout(90);
            $worker->start();
            $workers[$id] = $worker;
        }
        $deadline = microtime(true) + 45;
        while (microtime(true) < $deadline) {
            $allReady = true;
            foreach (array_keys($operations) as $id) {
                if (! is_file($directory.'/ready-'.$id)) {
                    $allReady = false;
                    break;
                }
            }
            if ($allReady) {
                break;
            }
            usleep(10000);
        }
        foreach (array_keys($operations) as $id) {
            if (! is_file($directory.'/ready-'.$id)) {
                throw new RuntimeException('Workers no sincronizaron en '.$case);
            }
        }
        file_put_contents($directory.'/start', 'go');
        $results = [];
        foreach ($workers as $id => $worker) {
            $worker->wait();
            if (! $worker->isSuccessful()) {
                throw new RuntimeException("Falló worker {$id} en {$case}: ".$worker->getErrorOutput().' '.$worker->getOutput());
            }
            $results[$id] = json_decode(trim($worker->getOutput()), true, 512, JSON_THROW_ON_ERROR);
        }

        $cancelCalls = is_file($directory.'/bank_cancel_calls')
            ? (int) trim((string) file_get_contents($directory.'/bank_cancel_calls'))
            : 0;

        return ['workers' => $results, 'directory' => $directory, 'bank_cancel_calls' => $cancelCalls];
    };

    // RACE 1: Concurrent POS Dispatch attempt vs Administrative Cancellation (Unpaid)
    $s1 = $createScenario('dispatch_vs_cancel');
    $r1 = $runRace('dispatch_vs_cancel', [
        'a' => ['pos_dispatch', ['order' => $s1['order']->id, 'user' => $s1['cashier']->id, 'bank_mode' => 'unpaid']],
        'b' => ['cancel_unpaid', ['online_request' => $s1['onlineRequest']->id, 'user' => $s1['cashier']->id, 'bank_mode' => 'unpaid']],
    ]);
    if (! ($r1['workers']['a']['result']['domain_rejected'] ?? false)
        || ($r1['workers']['b']['result']['outcome'] ?? null) !== 'cancelled'
        || KitchenDispatch::query()->where('order_id', $s1['order']->id)->count() !== 0
        || InventoryMovement::query()->where('company_id', $s1['company']->id)->where('type', InventoryMovementType::OrderConsumption->value)->count() !== 0
        || PrintAttempt::query()->where('order_id', $s1['order']->id)->count() !== 0
        || InventoryReservation::query()->where('order_id', $s1['order']->id)->value('status') !== InventoryReservationStatus::Released) {
        throw new RuntimeException('RACE 1 FALLÓ: estado inconsistente en dispatch_vs_cancel.');
    }

    // RACE 2: Concurrent Bank Payment Confirmation (statusQR=1) vs Administrative Cancellation
    $s2 = $createScenario('bank_paid_vs_cancel');
    $r2 = $runRace('bank_paid_vs_cancel', [
        'a' => ['bank_check', ['intent' => $s2['intent']->id, 'bank_mode' => 'paid']],
        'b' => ['cancel_unpaid', ['online_request' => $s2['onlineRequest']->id, 'user' => $s2['cashier']->id, 'bank_mode' => 'paid']],
    ]);
    if ($s2['order']->fresh()->status !== OrderStatus::Paid
        || $s2['intent']->fresh()->status !== DynamicQrStatus::Paid
        || $s2['onlineRequest']->fresh()->status !== 'paid'
        || Payment::query()->where('order_id', $s2['order']->id)->count() !== 1
        || KitchenDispatch::query()->where('order_id', $s2['order']->id)->count() !== 1
        || InventoryMovement::query()->where('company_id', $s2['company']->id)->where('type', InventoryMovementType::OrderConsumption->value)->count() !== 1
        || OnlineOrderCancellationAudit::query()->where('online_order_request_id', $s2['onlineRequest']->id)->count() !== 0) {
        throw new RuntimeException('RACE 2 FALLÓ: el pago confirmado concurrente no prevaleció o generó duplicados.');
    }

    // RACE 3 (Required #1): Bank cancellation succeeds (statusQR=9) followed by local DB failure, then clean recovery on retry
    $s3 = $createScenario('bank_cancel_local_db_fail');
    $r3Fail = $runRace('bank_cancel_local_db_fail', [
        'a' => ['cancel_unpaid', [
            'online_request' => $s3['onlineRequest']->id,
            'user' => $s3['cashier']->id,
            'bank_mode' => 'unpaid',
            'inject_post_bank_db_failure' => true,
            'watch_intent_id' => $s3['intent']->id,
        ]],
    ]);
    if (! ($r3Fail['workers']['a']['result']['db_failed'] ?? false)
        || $r3Fail['bank_cancel_calls'] !== 1
        || $s3['intent']->fresh()->status !== DynamicQrStatus::Cancelled
        || $s3['intent']->fresh()->bank_status !== '9'
        || $s3['order']->fresh()->status !== OrderStatus::Open
        || InventoryReservation::query()->where('order_id', $s3['order']->id)->value('status') !== InventoryReservationStatus::Reserved
        || OnlineOrderCancellationAudit::query()->where('online_order_request_id', $s3['onlineRequest']->id)->count() !== 0) {
        throw new RuntimeException('RACE 3A FALLÓ: no reprodujo el estado interrumpido post-anulación bancaria.');
    }
    // Cash closing MUST remain blocked while local cancellation is incomplete!
    $cashBlockedDuringIncomplete = false;
    try {
        app(CloseCashSessionAction::class)->execute($s3['session']->fresh(), '100.00', $s3['cashier']);
    } catch (DomainException) {
        $cashBlockedDuringIncomplete = true;
    }
    if (! $cashBlockedDuringIncomplete) {
        throw new RuntimeException('RACE 3A FALLÓ: permitió cerrar caja con una cancelación online localmente incompleta.');
    }
    // Retry on the same bank barrier (bank already cancelled) recovers cleanly without a 2nd cancelQR call!
    $r3Recover = $runRace('bank_cancel_local_db_fail', [
        'retry' => ['cancel_unpaid', [
            'online_request' => $s3['onlineRequest']->id,
            'user' => $s3['cashier']->id,
            'bank_mode' => 'unpaid',
        ]],
    ], $r3Fail['directory']);
    if (($r3Recover['workers']['retry']['result']['outcome'] ?? null) !== 'cancelled'
        || $r3Recover['bank_cancel_calls'] !== 1
        || $s3['order']->fresh()->status !== OrderStatus::Cancelled
        || $s3['onlineRequest']->fresh()->status !== 'cancelled'
        || InventoryReservation::query()->where('order_id', $s3['order']->id)->value('status') !== InventoryReservationStatus::Released
        || OnlineOrderCancellationAudit::query()->where('online_order_request_id', $s3['onlineRequest']->id)->count() !== 1) {
        throw new RuntimeException('RACE 3B FALLÓ: la recuperación tras fallo de BD no completó la cancelación idempotente.');
    }

    // RACE 4 (Required #2): Late payment arriving concurrently AFTER confirmed statusQR=9 cancellation and closed CashSession
    app(CloseCashSessionAction::class)->execute($s3['session']->fresh(), '100.00', $s3['cashier']);
    DB::table('dynamic_qr_intents')->where('id', $s3['intent']->id)->update(['last_checked_at' => now()->subMinutes(15)]);
    $r4 = $runRace('late_payment_after_cancel_and_close', [
        'a' => ['bank_check', ['intent' => $s3['intent']->id, 'bank_mode' => 'late_after_cancel']],
        'b' => ['bank_check', ['intent' => $s3['intent']->id, 'bank_mode' => 'late_after_cancel']],
    ], $r3Fail['directory']);
    $s3IntentLate = $s3['intent']->fresh();
    if ($s3IntentLate->status !== DynamicQrStatus::ReconciliationRequired
        || $s3IntentLate->issue_code !== 'late_payment'
        || $s3IntentLate->bank_status !== '1'
        || Payment::query()->where('order_id', $s3['order']->id)->count() !== 0
        || $s3['session']->fresh()->status !== CashSessionStatus::Closed
        || DB::table('bank_qr_observations')->where('dynamic_qr_intent_id', $s3IntentLate->id)->count() < 1
        || OnlineOrderCancellationAudit::query()->where('online_order_request_id', $s3['onlineRequest']->id)->count() !== 1) {
        throw new RuntimeException('RACE 4 FALLÓ: el pago tardío posterior a statusQR=9 y cierre de caja no quedó protegido en conciliación.');
    }

    // RACE 5 (Required #3): Lock expiration during a slow bank response while a second worker takes over
    $s5 = $createScenario('lock_expiry_slow_bank');
    $r5 = $runRace('lock_expiry_slow_bank', [
        'slow' => ['cancel_unpaid', [
            'online_request' => $s5['onlineRequest']->id,
            'user' => $s5['cashier']->id,
            'bank_mode' => 'unpaid',
            'lock_ttl' => 1,
            'slow_status_ms' => 1650,
        ]],
        'takeover' => ['cancel_unpaid', [
            'online_request' => $s5['onlineRequest']->id,
            'user' => $s5['cashier']->id,
            'bank_mode' => 'unpaid',
            'lock_ttl' => 30,
            'start_delay_ms' => 1200,
        ]],
    ]);
    if (! ($r5['workers']['slow']['result']['validation_rejected'] ?? false)
        || ($r5['workers']['takeover']['result']['outcome'] ?? null) !== 'cancelled'
        || $r5['bank_cancel_calls'] !== 1
        || $s5['order']->fresh()->status !== OrderStatus::Cancelled
        || OnlineOrderCancellationAudit::query()->where('online_order_request_id', $s5['onlineRequest']->id)->count() !== 1) {
        throw new RuntimeException('RACE 5 FALLÓ: el worker con lock expirado no abortó de forma segura o corrompió al segundo worker.');
    }

    // RACE 6 (Required #4): Concurrent order cancellation vs PrintAgent claim + in-flight physical print states
    $s6 = $createScenario('cancel_vs_print_claim');
    $s6Agent = PrintAgent::query()->create([
        'company_id' => $s6['company']->id,
        'branch_id' => $s6['branch']->id,
        'name' => 'Agente MariaDB',
        'token_hash' => hash('sha256', Str::random(64)),
        'is_active' => true,
    ]);
    $s6Dispatch = KitchenDispatch::query()->create([
        'company_id' => $s6['company']->id,
        'branch_id' => $s6['branch']->id,
        'order_id' => $s6['order']->id,
        'sequence_number' => 1,
        'status' => KitchenDispatchStatus::Released,
        'dispatched_at' => now(),
        'dispatched_by' => $s6['owner']->id,
        'released_at' => now(),
        'gross_subtotal' => '90.00',
        'total' => '90.00',
    ]);
    $s6OrderItem = $s6['order']->items()->sole();
    $s6OrderItem->forceFill(['status' => OrderItemStatus::Sent, 'sent_at' => now()])->save();
    $s6PrintPending = PrintAttempt::query()->create([
        'company_id' => $s6['company']->id,
        'branch_id' => $s6['branch']->id,
        'order_id' => $s6['order']->id,
        'kitchen_dispatch_id' => $s6Dispatch->id,
        'purpose' => PrinterPurpose::Kitchen,
        'windows_printer_name' => 'Printer kitchen',
        'copies' => 1,
        'status' => PrintAttemptStatus::Pending,
        'attempted_at' => now(),
        'available_at' => now(),
        'idempotency_key' => 'race6:pending:'.$s6Dispatch->ulid,
        'document_payload' => base64_encode('race-6-kitchen-ticket'),
    ]);
    // Also simulate a second print attempt already claimed (in-flight to physical printer) BEFORE cancellation!
    $inFlightToken = Str::random(64);
    $s6PrintInFlight = PrintAttempt::query()->create([
        'company_id' => $s6['company']->id,
        'branch_id' => $s6['branch']->id,
        'order_id' => $s6['order']->id,
        'kitchen_dispatch_id' => $s6Dispatch->id,
        'purpose' => PrinterPurpose::Kitchen,
        'windows_printer_name' => 'Printer kitchen',
        'copies' => 1,
        'status' => PrintAttemptStatus::Claimed,
        'claimed_by_agent_id' => $s6Agent->id,
        'claimed_at' => now(),
        'claim_expires_at' => now()->addMinutes(2),
        'claim_token_hash' => hash('sha256', $inFlightToken),
        'attempts' => 1,
        'attempted_at' => now(),
        'idempotency_key' => 'race6:inflight:'.$s6Dispatch->ulid,
        'document_payload' => base64_encode('race-6-inflight-ticket'),
    ]);
    $r6 = $runRace('cancel_vs_print_claim', [
        'claim' => ['print_claim', ['agent' => $s6Agent->id, 'bank_mode' => 'unpaid']],
        'cancel' => ['cancel_unpaid', [
            'online_request' => $s6['onlineRequest']->id,
            'user' => $s6['owner']->id,
            'bank_mode' => 'unpaid',
            'physical_preparation' => 'not_prepared',
        ]],
        'confirm_inflight' => ['print_printed', [
            'agent' => $s6Agent->id,
            'job_ulid' => $s6PrintInFlight->ulid,
            'claim_token' => $inFlightToken,
            'start_delay_ms' => 180,
        ]],
    ]);
    // Pending job attached to an unpaid online QR order MUST NEVER be claimed by the agent and MUST end Failed with available_at = null!
    $s6PrintPending->refresh();
    $s6PrintInFlight->refresh();
    if (($r6['workers']['claim']['result']['claimed'] ?? true) !== false
        || ($r6['workers']['cancel']['result']['outcome'] ?? null) !== 'cancelled'
        || $s6PrintPending->status !== PrintAttemptStatus::Failed
        || $s6PrintPending->available_at !== null
        || $s6PrintInFlight->status !== PrintAttemptStatus::Printed
        || $s6PrintInFlight->printed_at === null
        || app(PrintAgentQueueService::class)->claim($s6Agent) !== null) {
        throw new RuntimeException('RACE 6 FALLÓ: concurrencia entre claim de impresión, trabajo en vuelo y cancelación inconsistente.');
    }

    // RACE 7 (Required #5): Concurrent Double/Triple Cancellation + Subsequent Idempotent and Conflicting Retries + Cash Close
    $s7 = $createScenario('double_cancel_and_retries');
    $sameReason = 'Cancelación concurrente triple verificada en MariaDB';
    $r7 = $runRace('double_cancel_and_retries', [
        'a' => ['cancel_unpaid', ['online_request' => $s7['onlineRequest']->id, 'user' => $s7['cashier']->id, 'bank_mode' => 'unpaid', 'reason' => $sameReason]],
        'b' => ['cancel_unpaid', ['online_request' => $s7['onlineRequest']->id, 'user' => $s7['cashier']->id, 'bank_mode' => 'unpaid', 'reason' => $sameReason]],
        'c' => ['cancel_unpaid', ['online_request' => $s7['onlineRequest']->id, 'user' => $s7['cashier']->id, 'bank_mode' => 'unpaid', 'reason' => $sameReason]],
        'cash' => ['close_cash', ['session' => $s7['session']->id, 'user' => $s7['cashier']->id, 'bank_mode' => 'unpaid']],
    ]);
    if (OnlineOrderCancellationAudit::query()->where('online_order_request_id', $s7['onlineRequest']->id)->count() !== 1
        || $s7['order']->fresh()->status !== OrderStatus::Cancelled
        || $s7['intent']->fresh()->active_order_id !== null) {
        throw new RuntimeException('RACE 7A FALLÓ: doble/triple cancelación concurrente duplicó auditoría o dejó estado sucio.');
    }
    // Subsequent retry with same reason is idempotent:
    $retrySame = app(CancelUnpaidOnlineOrderAction::class)->execute($s7['onlineRequest']->fresh(), $s7['cashier'], [
        'reason' => $sameReason,
        'confirmed' => '1',
    ]);
    if (($retrySame['outcome'] ?? null) !== 'already_cancelled') {
        throw new RuntimeException('RACE 7B FALLÓ: el reintento posterior con el mismo motivo no fue idempotente.');
    }
    // Subsequent retry with different reason is rejected cleanly:
    $differentRejected = false;
    try {
        app(CancelUnpaidOnlineOrderAction::class)->execute($s7['onlineRequest']->fresh(), $s7['cashier'], [
            'reason' => 'Otro motivo distinto posterior a la cancelación registrada',
            'confirmed' => '1',
        ]);
    } catch (ValidationException) {
        $differentRejected = true;
    }
    if (! $differentRejected || OnlineOrderCancellationAudit::query()->where('online_order_request_id', $s7['onlineRequest']->id)->count() !== 1) {
        throw new RuntimeException('RACE 7C FALLÓ: el reintento con motivo distinto no fue rechazado.');
    }
    $s7Session = $s7['session']->fresh();
    if ($s7Session->status !== CashSessionStatus::Closed) {
        if (! ($r7['workers']['cash']['result']['domain_rejected'] ?? false)) {
            throw new RuntimeException('RACE 7D FALLÓ: cierre de caja en estado inesperado.');
        }
        $closedAfter = app(CloseCashSessionAction::class)->execute($s7Session, '100.00', $s7['cashier']);
        if ($closedAfter->status !== CashSessionStatus::Closed) {
            throw new RuntimeException('RACE 7D FALLÓ: no permitió cerrar caja tras completar la cancelación concurrente.');
        }
    }

    // VERIFY 8: MariaDB InnoDB Triggers & Idempotent Partial-Migration Recovery
    $auditRow = OnlineOrderCancellationAudit::query()->where('online_order_request_id', $s7['onlineRequest']->id)->sole();
    foreach ([
        'UPDATE online_order_cancellation_audits SET actor_role = "owner" WHERE id = '.(int) $auditRow->id,
        'DELETE FROM online_order_cancellation_audits WHERE id = '.(int) $auditRow->id,
    ] as $mutatingSql) {
        $blockedByTrigger = false;
        try {
            DB::unprepared($mutatingSql);
        } catch (QueryException) {
            $blockedByTrigger = true;
        }
        if (! $blockedByTrigger) {
            throw new RuntimeException('VERIFY 8 FALLÓ: trigger de inmutabilidad en MariaDB no rechazó: '.$mutatingSql);
        }
    }
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_31_040000_create_online_order_cancellation_audits.php';
    $migration->up();

    echo json_encode([
        'mysql_concurrency' => 'passed',
        'database' => $database,
        'scenarios_passed' => 8,
        'summary' => [
            '1_dispatch_vs_cancel' => 'passed',
            '2_bank_paid_vs_cancel' => 'passed',
            '3_bank_cancel_then_local_db_fail_and_recovery' => 'passed (bank_cancel_calls=1)',
            '4_late_payment_after_cancel_and_cash_close' => 'passed (late_payment reconciliation)',
            '5_lock_expiration_during_slow_bank_response' => 'passed (expired worker aborted, takeover succeeded)',
            '6_cancel_vs_print_claim_and_inflight' => 'passed (pending blocked, inflight recorded Printed)',
            '7_double_cancel_and_subsequent_retries' => 'passed (1 audit, idempotent retry)',
            '8_mariadb_triggers_and_migration_idempotency' => 'passed',
        ],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
} finally {
    DB::disconnect('mysql');
    $admin->exec('DROP DATABASE IF EXISTS `'.$database.'`');
}

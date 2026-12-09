<?php

use App\Actions\ApplyInventoryMovementAction;
use App\Actions\CreateOnlineOrderRequestAction;
use App\Actions\DynamicQrAction;
use App\Enums\InventoryMovementType;
use App\Enums\PrinterPurpose;
use App\Enums\ProductType;
use App\Http\Controllers\Storefront\PaymentPreparationController;
use App\Jobs\ReconcileDynamicQr;
use App\Models\BankQrSetting;
use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\Membership;
use App\Models\PrinterSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Unit;
use App\Models\User;
use App\Services\EmitOnlineDynamicQr;
use App\Services\OnlineCheckoutGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

if (getenv('APP_ENV') !== 'testing' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '33320' || getenv('DB_DATABASE') !== 'masa_hybrid_race_20261209' || getenv('CACHE_STORE') !== 'database') {
    throw new RuntimeException('Unsafe environment');
}
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$server = DB::selectOne('SELECT DATABASE() db, @@port port, @@datadir dir');
if ($server->db !== 'masa_hybrid_race_20261209' || (int) $server->port !== 33320 || ! str_contains($server->dir, 'masa-online-mariadb-8ff422cd7c934bf39c1729263f348fda')) {
    throw new RuntimeException('Unsafe server');
}
Http::preventStrayRequests();
config(['storefront.online_dynamic_qr_enabled' => true, 'storefront.online_real_bank_enabled' => true, 'storefront.delivery_payment_preparation_enabled' => true, 'storefront.demo_mode' => false, 'baneco.enabled' => true, 'baneco.observations_enabled' => true, 'baneco.experimental_transaction_identity_guard' => true]);
$work = getcwd().'/storage/app/private/hybrid-race';
if (! is_dir($work)) {
    mkdir($work, 0700, true);
}
$mode = $argv[1] ?? 'parent';
if ($mode !== 'parent') {
    $args = json_decode(base64_decode($argv[2]), true, flags: JSON_THROW_ON_ERROR);
    if ($mode === 'counter') {
        file_put_contents($work.'/ready-'.$args['i'], '1');
        while (! is_file($work.'/go')) {
            usleep(1000);
        }
        $values = [];
        for ($i = 0; $i < 20; $i++) {
            $values[] = RateLimiter::increment('storefront-active-bank-check-global', 60);
        }
        echo json_encode($values, JSON_THROW_ON_ERROR);
        exit;
    }
    $company = Company::findOrFail($args['company']);
    $branch = Branch::findOrFail($args['branch']);
    Http::fake(function ($request) use ($work) {
        if (str_contains($request->url(), 'authentication/encrypt')) {
            return Http::response('"encrypted"');
        }
        if (str_contains($request->url(), 'authentication/authenticate')) {
            return Http::response(['responseCode' => 0, 'token' => 'fake']);
        }
        if (str_contains($request->url(), 'statusQR')) {
            file_put_contents($work.'/bank.log', json_encode(['event' => 'start', 'time' => microtime(true), 'pid' => getmypid()])."\n", FILE_APPEND | LOCK_EX);
            $probe = Cache::lock('storefront-active-bank-check-global:admission-lock', 30);
            $available = $probe->get();
            if ($available) {
                $probe->release();
            }
            file_put_contents($work.'/bank.log', json_encode(['event' => 'global_lock_free', 'value' => $available, 'pid' => getmypid()])."\n", FILE_APPEND | LOCK_EX);
            usleep(1500000);
            if (getenv('HYBRID_ERROR') === '1') {
                throw new RuntimeException('synthetic bank failure');
            }
            file_put_contents($work.'/bank.log', json_encode(['event' => 'end', 'time' => microtime(true), 'pid' => getmypid()])."\n", FILE_APPEND | LOCK_EX);

            return Http::response(['responseCode' => 0, 'statusQrCode' => 1, 'payment' => ['qrId' => (getenv('HYBRID_QR_ID') ?: 'bank-fake-1'), 'amount' => '24.00', 'currency' => 'BOB', 'transactionId' => 'sim-race-payment']]);
        }
        throw new RuntimeException('Unexpected bank request');
    });
    file_put_contents($work.'/ready-'.$args['i'], '1');
    while (! is_file($work.'/go')) {
        usleep(1000);
    }
    if ($mode === 'job') {
        usleep(300000);
    }
    if ($mode === 'active') {
        $req = Request::create('/tienda/checkout/preparacion/qr/verificar', 'POST', ['idempotency_key' => $args['key']]);
        $session = app('session')->driver();
        $session->start();
        $session->put('online_checkout_guard.'.$company->id.'.'.$branch->id, $args['guard']);
        $req->setLaravelSession($session);
        $req->attributes->set('storefrontCompany', $company);
        $req->attributes->set('storefrontBranch', $branch);
        $res = app(PaymentPreparationController::class)->verifyQr($req, app(DynamicQrAction::class));
        echo json_encode(['http' => $res->getStatusCode(), 'body' => $res->getData(true)['status'] ?? null], JSON_THROW_ON_ERROR);
    } else {
        (new ReconcileDynamicQr($args['intent']))->handle(app(DynamicQrAction::class));
        echo json_encode(['job' => 'done']);
    }
    exit;
}
Http::fake(function ($request) {
    if (str_contains($request->url(), 'authentication/encrypt')) {
        return Http::response('"encrypted"');
    }
    if (str_contains($request->url(), 'authentication/authenticate')) {
        return Http::response(['responseCode' => 0, 'token' => 'fake']);
    }
    if (str_contains($request->url(), 'generateQR')) {
        return Http::response(['responseCode' => 0, 'qrId' => (getenv('HYBRID_QR_ID') ?: 'bank-fake-1'), 'qrImage' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=']);
    }
    throw new RuntimeException('Unexpected fixture bank request');
});
$company = Company::factory()->create();
$branch = Branch::factory()->for($company)->create();
$category = Category::factory()->for($company)->create();
$product = Product::factory()->for($category)->create(['type' => ProductType::Beverage, 'is_active' => true]);
$variant = ProductVariant::factory()->for($product)->create(['price' => '12.00', 'is_active' => true, 'requires_preparation' => false]);
$user = User::factory()->create();
Membership::factory()->for($company)->for($user)->owner()->create();
$register = CashRegister::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Isolated', 'is_active' => true]);
CashSession::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'cash_register_id' => $register->id, 'active_cash_register_id' => $register->id, 'opened_by' => $user->id, 'opening_amount' => '0.00', 'status' => 'open', 'opened_at' => now()]);
$unit = Unit::factory()->for($company)->create();
$inventory = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id, 'product_variant_id' => $variant->id, 'name' => 'Synthetic', 'is_active' => true]);
app(ApplyInventoryMovementAction::class)->execute($company, $branch, $inventory, InventoryMovementType::AdjustmentIn, '10.000', '1.000000', $user, reason: 'isolated test');
config(['storefront.visibility' => ['category_names' => [], 'category_ulids' => [$category->ulid], 'product_names' => [], 'product_ulids' => []]]);
BankQrSetting::query()->create(['company_id' => $company->id, 'active_scope' => $company->id.':company', 'credentials' => ['username' => 'fake', 'password' => 'fake', 'aes_key' => 'fake', 'account_credit' => 'fake']]);
foreach ([PrinterPurpose::Kitchen, PrinterPurpose::CustomerTicket] as $purpose) {
    PrinterSetting::query()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'purpose' => $purpose, 'windows_printer_name' => 'synthetic', 'is_active' => true, 'auto_print' => true, 'copies' => 1, 'paper_width_mm' => 80]);
}
$req = Request::create('/', 'POST');
$session = app('session')->driver();
$session->start();
$req->setLaravelSession($session);
$guard = app(OnlineCheckoutGuard::class)->forRequest($req, $company, $branch);
$key = (string) Str::uuid();
$payload = ['idempotency_key' => $key, 'customer_name' => 'Synthetic', 'customer_phone' => '70000000', 'fulfillment' => 'pickup', 'items' => [['variant_ulid' => $variant->ulid, 'quantity' => 2]]];
$prep = app(CreateOnlineOrderRequestAction::class)->execute($company, $branch, $payload, true, $guard);
$intent = app(EmitOnlineDynamicQr::class)->execute($company, $branch, $prep);
$args = ['company' => $company->id, 'branch' => $branch->id, 'guard' => $guard, 'key' => $key, 'intent' => $intent->id];
function race($modes, $args, $work)
{
    foreach (glob($work.'/ready-*') as $f) {
        unlink($f);
    } if (is_file($work.'/go')) {
        unlink($work.'/go');
    }
    $procs = [];
    foreach ($modes as $i => $mode) {
        $p = new Process([PHP_BINARY, __FILE__, $mode, base64_encode(json_encode($args + ['i' => $i], JSON_THROW_ON_ERROR))]);
        $p->setTimeout(90);
        $p->start();
        $procs[] = $p;
    }
    $deadline = microtime(true) + 30;
    do {
        $ready = count(glob($work.'/ready-*'));
        if ($ready === count($procs)) {
            break;
        } usleep(10000);
    } while (microtime(true) < $deadline);
    if ($ready !== count($procs)) {
        foreach ($procs as $p) {
            if (! $p->isRunning()) {
                fwrite(STDERR, $p->getErrorOutput().$p->getOutput());
            }
        } throw new RuntimeException('Workers not ready');
    }
    file_put_contents($work.'/go', '1');
    $out = [];
    foreach ($procs as $p) {
        $p->wait();
        if (! $p->isSuccessful()) {
            throw new RuntimeException('Worker failed '.$p->getErrorOutput().' '.$p->getOutput());
        } $out[] = json_decode($p->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    return $out;
}
if (is_file($work.'/bank.log')) {
    unlink($work.'/bank.log');
}
RateLimiter::clear('storefront-active-bank-check-global');
$out = race(['active', 'active', 'active', 'job'], $args, $work);
$lines = is_file($work.'/bank.log') ? file($work.'/bank.log', FILE_IGNORE_NEW_LINES) : [];
$counts = ['bank_events' => array_map(fn ($x) => json_decode($x, true), $lines), 'payments' => DB::table('payments')->where('company_id', $company->id)->count(), 'consumptions' => DB::table('inventory_movements')->where('company_id', $company->id)->where('type', 'order_consumption')->count(), 'prints' => DB::table('print_attempts')->where('company_id', $company->id)->selectRaw('purpose, count(*) n')->groupBy('purpose')->pluck('n', 'purpose')->all(), 'issue_code' => $intent->fresh()->issue_code, 'lock_free' => false, 'workers' => $out];
$lock = Cache::lock('baneco:intent:'.$intent->id, 120);
$counts['lock_free'] = $lock->get();
if ($counts['lock_free']) {
    $lock->release();
}
$starts = array_values(array_filter($counts['bank_events'], fn ($event) => $event['event'] === 'start'));
$ends = array_values(array_filter($counts['bank_events'], fn ($event) => $event['event'] === 'end'));
$probes = array_values(array_filter($counts['bank_events'], fn ($event) => $event['event'] === 'global_lock_free'));
if (count($starts) !== 1 || count($ends) !== 1 || count($probes) !== 1 || $probes[0]['value'] !== true
    || $counts['payments'] !== 1 || $counts['consumptions'] !== 1
    || (int) ($counts['prints']['customer_ticket'] ?? 0) !== 1 || (int) ($counts['prints']['kitchen'] ?? 0) !== 1
    || $counts['lock_free'] !== true || $counts['issue_code'] !== null) {
    throw new RuntimeException('Checkout/reconciler race failed: '.json_encode($counts, JSON_THROW_ON_ERROR));
}
echo json_encode($counts, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

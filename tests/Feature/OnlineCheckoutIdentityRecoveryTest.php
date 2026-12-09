<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OnlineCheckoutIdentityRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.demo_mode' => false, 'storefront.delivery_payment_preparation_enabled' => true]);
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
    }

    public function test_new_customer_without_capability_is_allowed_to_begin_checkout(): void
    {
        $this->defaultCookies = [];
        $this->postJson(route('storefront.checkout.identity.recover'))->assertOk()->assertExactJson(['found' => false]);
    }
    public function test_new_checkout_page_then_recovery_reuses_the_pending_identity(): void
    {
        $this->get(route('storefront.checkout'))->assertOk();
        $this->postJson(route('storefront.checkout.identity.recover'))->assertOk()->assertExactJson(['found' => false]);
        $this->assertDatabaseCount('online_checkout_guards', 1);
    }

    private function identity(?string $revokedAt = null): array
    {
        $companyId = config('storefront.default.company_id');
        $branchId = config('storefront.default.branch_id');
        $secret = str_repeat('a', 64);
        $publicId = (string) Str::uuid();
        $id = DB::table('online_checkout_guards')->insertGetId([
            'company_id' => $companyId, 'branch_id' => $branchId,
            'session_digest' => hash('sha256', (string) Str::uuid()),
            'public_id' => $publicId, 'capability_hash' => hash('sha256', $secret),
            'capability_revoked_at' => $revokedAt, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$id, $publicId.'.'.$secret];
    }

    public function test_existing_capability_is_recovered_without_browser_storage(): void
    {
        [$id, $capability] = $this->identity();
        $this->withCookie('online_checkout_capability', $capability)
            ->postJson(route('storefront.checkout.identity.recover'))->assertOk()->assertExactJson(['found' => false]);
        $this->assertDatabaseCount('online_checkout_guards', 1);
        $this->assertDatabaseHas('online_checkout_identity_events', ['checkout_guard_id' => $id, 'event' => 'recovered']);
    }

    public function test_authorized_session_is_reused_when_capability_cookie_is_absent(): void
    {
        [$id] = $this->identity();
        $key = 'online_checkout_guard.'.config('storefront.default.company_id').'.'.config('storefront.default.branch_id');
        $this->withSession([$key => $id])->postJson(route('storefront.checkout.identity.recover'))
            ->assertOk()->assertExactJson(['found' => false]);
        $this->assertDatabaseCount('online_checkout_guards', 1);
    }

    public function test_invalid_cookie_is_not_treated_as_a_new_customer(): void
    {
        [$id, $capability] = $this->identity();
        [$publicId] = explode('.', $capability);
        $this->withCookie('online_checkout_capability', $publicId.'.'.str_repeat('b', 64))
            ->postJson(route('storefront.checkout.identity.recover'))->assertNotFound();
        $this->assertDatabaseCount('online_checkout_guards', 1);
        $this->assertDatabaseMissing('online_checkout_identity_events', ['checkout_guard_id' => $id, 'event' => 'recovered']);
    }

    public function test_invalid_cookie_is_rejected_even_with_an_authorized_session(): void
    {
        [$id, $capability] = $this->identity();
        [$publicId] = explode('.', $capability);
        $key = 'online_checkout_guard.'.config('storefront.default.company_id').'.'.config('storefront.default.branch_id');
        $this->withSession([$key => $id])->withCookie('online_checkout_capability', $publicId.'.'.str_repeat('b', 64))
            ->postJson(route('storefront.checkout.identity.recover'))->assertNotFound();
        $this->assertDatabaseCount('online_checkout_guards', 1);
    }

    public function test_revoked_identity_cookie_is_rejected(): void
    {
        [, $capability] = $this->identity(now()->toDateTimeString());
        $this->withCookie('online_checkout_capability', $capability)
            ->postJson(route('storefront.checkout.identity.recover'))->assertNotFound();
        $this->assertDatabaseCount('online_checkout_guards', 1);
    }

    public function test_revoked_authorized_session_is_rejected_without_cookie(): void
    {
        [$id] = $this->identity(now()->toDateTimeString());
        $key = 'online_checkout_guard.'.config('storefront.default.company_id').'.'.config('storefront.default.branch_id');
        $this->withSession([$key => $id])->postJson(route('storefront.checkout.identity.recover'))->assertNotFound();
        $this->assertDatabaseCount('online_checkout_guards', 1);
    }

}

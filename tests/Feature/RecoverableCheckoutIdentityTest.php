<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Services\OnlineCheckoutGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class RecoverableCheckoutIdentityTest extends TestCase
{
    public function test_checkout_is_recovered_after_laravel_session_is_replaced(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $first = Request::create('/tienda/checkout', 'GET');
        $first->setLaravelSession(app('session')->driver());
        $first->session()->setId(str_repeat('a', 40));
        $guard = app(OnlineCheckoutGuard::class)->forRequest($first, $company, $branch);
        $cookie = Cookie::queued('online_checkout_capability');
        $this->assertNotNull($cookie, 'La identidad debe entregar una capacidad persistente para recuperaci?n.');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $secret = $cookie->getValue();
        $this->assertStringNotContainsString($secret, json_encode(DB::table('online_checkout_guards')->find($guard)));
        [, $secretPart] = explode('.', $secret);
        $this->assertStringNotContainsString($secretPart, json_encode(DB::table('online_checkout_guards')->find($guard)));
        $this->assertStringNotContainsString($secretPart, json_encode($first->session()->all()));
        $second = Request::create('/tienda/checkout', 'GET', [], ['online_checkout_capability' => $secret]);
        $second->setLaravelSession(app('session')->driver());
        $second->session()->setId(str_repeat('b', 40));
        $this->assertSame($guard, app(OnlineCheckoutGuard::class)->forRequest($second, $company, $branch));
        $third = Request::create('/tienda/checkout', 'GET');
        $third->setLaravelSession(app('session')->driver());
        $this->assertSame($guard, app(OnlineCheckoutGuard::class)->forRequest($third, $company, $branch));
        $this->assertSame(1, DB::table('online_checkout_guards')->count());
    }

    public function test_invalid_cross_tenant_and_revoked_capabilities_fail_without_new_guards(): void
    {
        DB::purge('sqlite');
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->for($otherCompany)->create();
        $sibling = Branch::factory()->for($company)->create();
        $request = Request::create('/tienda/checkout', 'GET');
        $request->setLaravelSession(app('session')->driver());
        $request->session()->setId(str_repeat('c', 40));
        $service = app(OnlineCheckoutGuard::class);
        $id = $service->forRequest($request, $company, $branch);
        $credential = Cookie::queued('online_checkout_capability')->getValue();
        [$publicId] = explode('.', $credential);
        $wrong = $publicId.'.'.str_repeat('0', 64);
        foreach ([[$company, $branch, $wrong], [$company, $branch, $publicId], [$otherCompany, $otherBranch, $credential], [$company, $sibling, $credential]] as [$scopeCompany, $scopeBranch, $candidate]) {
            try {
                $service->recover($request, $scopeCompany, $scopeBranch, $candidate);
                $this->fail('Una capacidad inválida o fuera de ámbito debe rechazarse.');
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            }
        }
        $recovered = Request::create('/tienda/checkout', 'GET', [], ['online_checkout_capability' => $credential]);
        $recovered->setLaravelSession(app('session')->driver());
        $this->assertSame($id, $service->forRequest($recovered, $company, $branch));
        $this->assertSame($id, $service->forRequest($recovered, $company, $branch));
        $service->revoke($recovered, $company, $branch);
        try {
            $service->forRequest($recovered, $company, $branch);
            $this->fail('Una capacidad revocada debe rechazarse.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $withoutCookie = Request::create('/tienda/checkout', 'POST');
        $withoutCookie->setLaravelSession(app('session')->driver());
        try {
            $service->forRequest($withoutCookie, $company, $branch);
            $this->fail('La sesión revocada no debe generar otra identidad al perder la cookie.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $this->assertSame(1, DB::table('online_checkout_guards')->count());
        $this->assertSame(1, DB::table('online_checkout_identity_events')->where('event', 'revoked')->count());
        $this->assertStringNotContainsString($credential, json_encode(DB::table('online_checkout_identity_events')->get()));
    }

    public function test_lost_initial_response_reissues_same_capability_without_another_guard(): void
    {
        DB::purge('sqlite');
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $request = Request::create('/tienda/checkout', 'GET');
        $request->setLaravelSession(app('session')->driver());
        $request->session()->setId(str_repeat('d', 40));
        $service = app(OnlineCheckoutGuard::class);
        $guard = $service->forRequest($request, $company, $branch);
        $credential = Cookie::queued('online_checkout_capability')->getValue();
        Cookie::unqueue('online_checkout_capability');
        $this->assertSame($guard, $service->forRequest($request, $company, $branch));
        $this->assertSame($credential, Cookie::queued('online_checkout_capability')->getValue());
        $this->assertStringNotContainsString($credential, json_encode($request->session()->all()));
        $this->assertSame(1, DB::table('online_checkout_guards')->count());
    }

    public function test_http_attempts_are_limited_and_capability_is_not_disclosed(): void
    {
        DB::purge('sqlite');
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.demo_mode' => false, 'storefront.delivery_payment_preparation_enabled' => true]);
        Cache::flush();
        $messages = [];
        app('events')->listen(\Illuminate\Log\Events\MessageLogged::class, function ($event) use (&$messages): void {
            $messages[] = [$event->message, $event->context];
        });
        $invalid = 'invalid-secret-'.str_repeat('x', 64);
        $this->withCookie('online_checkout_capability', $invalid);
        for ($i = 0; $i < 30; $i++) {
            $response = $this->get(route('storefront.checkout'))->assertNotFound();
            $this->assertStringNotContainsString($invalid, $response->getContent());
        }
        $this->get(route('storefront.checkout'))->assertStatus(429);
        for ($i = 0; $i < 10; $i++) {
            $response = $this->postJson(route('storefront.checkout.identity.recover'))->assertNotFound();
            $this->assertStringNotContainsString($invalid, $response->getContent());
        }
        $this->postJson(route('storefront.checkout.identity.recover'))->assertStatus(429);
        $this->assertStringNotContainsString($invalid, json_encode($messages));
        $this->assertSame(0, DB::table('online_checkout_guards')->count());
    }

    public function test_revocation_endpoint_requires_csrf_in_production_mode(): void
    {
        DB::purge('sqlite');
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id]]);
        $oldEnvironment = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->postJson(route('storefront.checkout.identity.revoke'))->assertStatus(419);
        } finally {
            $this->app['env'] = $oldEnvironment;
        }
    }

    public function test_http_retry_after_lost_response_reissues_the_same_credential(): void
    {
        DB::purge('sqlite');
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        config(['storefront.default' => ['company_id' => $company->id, 'branch_id' => $branch->id],
            'storefront.demo_mode' => false, 'storefront.delivery_payment_preparation_enabled' => true]);
        $this->withoutVite();
        $this->withCookie(config('session.cookie'), str_repeat('e', 40));
        $first = $this->get(route('storefront.checkout'))->assertOk();
        $credential = $first->getCookie('online_checkout_capability')->getValue();
        $second = $this->get(route('storefront.checkout'))->assertOk();
        $this->assertSame($credential, $second->getCookie('online_checkout_capability')->getValue());
        $this->assertSame(1, DB::table('online_checkout_guards')->count());
        $this->assertStringNotContainsString($credential, $second->getContent());
    }

    public function test_browser_keeps_independent_capabilities_for_two_branches(): void
    {
        DB::purge('sqlite');
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $company = Company::factory()->create();
        $firstBranch = Branch::factory()->for($company)->create();
        $secondBranch = Branch::factory()->for($company)->create();
        $first = Request::create('/tienda/checkout', 'GET');
        $first->setLaravelSession(app('session')->driver());
        $first->session()->setId(str_repeat('f', 40));
        $service = app(OnlineCheckoutGuard::class);
        $firstId = $service->forRequest($first, $company, $firstBranch);
        $firstCredential = Cookie::queued('online_checkout_capability')->getValue();
        Cookie::unqueue('online_checkout_capability');
        $second = Request::create('/tienda/checkout', 'GET', [], ['online_checkout_capability' => $firstCredential]);
        $second->setLaravelSession(app('session')->driver());
        $secondId = $service->forRequest($second, $company, $secondBranch);
        $secondCookie = 'online_checkout_capability_'.$company->id.'_'.$secondBranch->id;
        $secondCredential = Cookie::queued($secondCookie)->getValue();
        $this->assertNotSame($firstId, $secondId);
        $this->assertNull(Cookie::queued('online_checkout_capability'));
        $this->assertSame($firstId, $service->recover($first, $company, $firstBranch, $firstCredential));
        $this->assertSame($secondId, $service->recover($second, $company, $secondBranch, $secondCredential));
    }

    public function test_revocation_denies_a_different_previously_authorized_session_without_cookies(): void
    {
        DB::purge('sqlite');
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $firstSession = new \Illuminate\Session\Store('first', new \Illuminate\Session\ArraySessionHandler(120));
        $secondSession = new \Illuminate\Session\Store('second', new \Illuminate\Session\ArraySessionHandler(120));
        $firstSession->setId(str_repeat('1', 40));
        $secondSession->setId(str_repeat('2', 40));
        $first = Request::create('/tienda/checkout', 'GET');
        $first->setLaravelSession($firstSession);
        $service = app(OnlineCheckoutGuard::class);
        $id = $service->forRequest($first, $company, $branch);
        $credential = Cookie::queued('online_checkout_capability')->getValue();
        $second = Request::create('/tienda/checkout', 'GET', [], ['online_checkout_capability' => $credential]);
        $second->setLaravelSession($secondSession);
        $this->assertSame($id, $service->forRequest($second, $company, $branch));
        $revoker = Request::create('/tienda/checkout', 'POST', [], ['online_checkout_capability' => $credential]);
        $revoker->setLaravelSession($firstSession);
        $service->revoke($revoker, $company, $branch);
        $oldSession = Request::create('/tienda/checkout', 'POST');
        $oldSession->setLaravelSession($secondSession);
        try {
            $service->forRequest($oldSession, $company, $branch);
            $this->fail('Otra sesión previamente autorizada no debe recuperar el guard revocado.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $this->assertSame(1, DB::table('online_checkout_guards')->count());
    }
}

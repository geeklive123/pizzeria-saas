<?php

namespace Tests\Feature;

use App\Services\ActiveBankCheckLimiter;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class ActiveBankCheckLimiterTest extends TestCase
{
    public function test_lock_contention_fails_closed_and_recovers(): void
    {
        Cache::flush();
        $lock = Cache::lock('storefront-active-bank-check-global:admission-lock', 30);
        $this->assertTrue($lock->get());
        try {
            app(ActiveBankCheckLimiter::class)->admit();
            $this->fail('Contention must not grant admission.');
        } catch (LockTimeoutException) {
            $this->assertSame(0, RateLimiter::attempts('storefront-active-bank-check-global'));
        } finally {
            $lock->release();
        }
        $this->assertNull(app(ActiveBankCheckLimiter::class)->admit());
        $this->assertSame(1, RateLimiter::attempts('storefront-active-bank-check-global'));
    }

    public function test_exception_releases_global_lock(): void
    {
        Cache::flush();
        RateLimiter::shouldReceive('tooManyAttempts')->once()->andThrow(new \RuntimeException('synthetic failure'));
        try {
            app(ActiveBankCheckLimiter::class)->admit();
            $this->fail('The synthetic failure must propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('synthetic failure', $exception->getMessage());
        }
        $probe = Cache::lock('storefront-active-bank-check-global:admission-lock', 30);
        $this->assertTrue($probe->get());
        $probe->release();
    }
}

<?php

namespace App\Services;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

class ActiveBankCheckLimiter
{
    private const KEY = 'storefront-active-bank-check-global';

    /** Returns null when admitted, or the number of seconds until retry. */
    public function admit(): ?int
    {
        // The caller holds the intent lock; neither lock is held during HTTP.
        $deadline = hrtime(true) + 15_000_000_000;
        for ($attempt = 1; ; $attempt++) {
            $remaining = (int) ceil(($deadline - hrtime(true)) / 1_000_000_000);
            if ($remaining <= 0) {
                throw new LockTimeoutException;
            }
            $entered = false;
            try {
                return Cache::lock(self::KEY.':admission-lock', 30)->betweenBlockedAttemptsSleepFor(10)->block($remaining, function () use (&$entered): ?int {
                    $entered = true;
                    $store = Cache::getStore();
                    if ($store instanceof DatabaseStore) {
                        $configuredLimiter = config('cache.limiter');
                        if ($configuredLimiter !== null && $configuredLimiter !== config('cache.default')) {
                            throw new LockTimeoutException;
                        }
                        // A row lock remains held even if a stalled process outlives the cache-lock lease.
                        $mutexKey = self::KEY.':admission-row';
                        Cache::add($mutexKey, 1, 315360000);
                        $connection = $store->getConnection();
                        $table = config('cache.stores.'.config('cache.default').'.table');

                        return $connection->transaction(function () use ($store, $connection, $table, $mutexKey): ?int {
                            $row = $connection->table($table)->where('key', $store->getPrefix().$mutexKey)->lockForUpdate()->first();
                            if (! $row) {
                                throw new LockTimeoutException;
                            }

                            return $this->consume();
                        });
                    }

                    return $this->consume();
                });
            } catch (QueryException $exception) {
                // Never retry once admission began: a release failure could follow a committed increment.
                if ($entered || $attempt >= 5 || hrtime(true) >= $deadline || ! (new ConcurrencyErrorDetector)->causedByConcurrencyError($exception)) {
                    throw $exception;
                }
                usleep(random_int(10000, 50000));
            }
        }
    }

    private function consume(): ?int
    {
        if (RateLimiter::tooManyAttempts(self::KEY, 120)) {
            return max(1, RateLimiter::availableIn(self::KEY));
        }
        RateLimiter::hit(self::KEY, 60);

        return null;
    }
}

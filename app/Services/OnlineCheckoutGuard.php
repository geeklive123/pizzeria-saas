<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OnlineCheckoutGuard
{
    private const COOKIE = 'online_checkout_capability';

    public function forRequest(Request $request, Company $company, Branch $branch): int
    {
        $scopedCookie = self::COOKIE.'_'.$company->id.'_'.$branch->id;
        $capability = $request->cookie($scopedCookie);
        if ($capability === null && $request->cookie(self::COOKIE) !== null) {
            $fallback = $request->cookie(self::COOKIE);
            $parts = is_string($fallback) ? explode('.', $fallback) : [];
            $owner = count($parts) === 2 && Str::isUuid($parts[0])
                ? DB::table('online_checkout_guards')->where('public_id', $parts[0])->first(['company_id', 'branch_id', 'capability_hash', 'capability_revoked_at']) : null;
            $validForeignCapability = $owner && $owner->capability_revoked_at === null
                && isset($parts[1]) && hash_equals($owner->capability_hash ?? str_repeat('0', 64), hash('sha256', $parts[1]))
                && ((int) $owner->company_id !== (int) $company->id || (int) $owner->branch_id !== (int) $branch->id);
            if (! $validForeignCapability) {
                $capability = $fallback;
            }
        }
        if ($capability !== null) {
            return $this->recover($request, $company, $branch, $capability);
        }

        $sessionKey = 'online_checkout_guard.'.$company->id.'.'.$branch->id;
        $authorizedId = $request->session()->get($sessionKey);
        if ($authorizedId !== null) {
            $authorized = DB::table('online_checkout_guards')->where('id', $authorizedId)
                ->where('company_id', $company->id)->where('branch_id', $branch->id)->first();
            abort_unless($authorized && $authorized->capability_revoked_at === null, 404);

            return (int) $authorized->id;
        }

        $digest = hash_hmac('sha256', $request->session()->getId(), (string) config('app.key'));
        $secret = bin2hex(random_bytes(32));
        $publicId = (string) Str::uuid();
        [$created, $guard] = DB::transaction(function () use ($company, $branch, $digest, $publicId, $secret): array {
            $created = DB::table('online_checkout_guards')->insertOrIgnore([
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'session_digest' => $digest, 'public_id' => $publicId,
                'capability_hash' => hash('sha256', $secret),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $guard = DB::table('online_checkout_guards')->where('company_id', $company->id)
                ->where('branch_id', $branch->id)->where('session_digest', $digest)->lockForUpdate()->first();
            abort_unless($guard && $guard->capability_revoked_at === null, 404);
            if ($created) {
                DB::table('online_checkout_identity_events')->insert([
                    'checkout_guard_id' => $guard->id, 'company_id' => $company->id,
                    'branch_id' => $branch->id, 'event' => 'created', 'created_at' => now(),
                ]);
            }

            return [$created, $guard];
        }, 3);

        $pendingKey = 'online_checkout_pending.'.$company->id.'.'.$branch->id;
        if ($created) {
            $request->session()->put($pendingKey, Crypt::encryptString($publicId.'.'.$secret));
        }
        $pending = $request->session()->get($pendingKey);
        if (! $created && $guard->capability_hash !== null && ! is_string($pending)
            && (int) $request->session()->get($sessionKey) !== (int) $guard->id) {
            abort(409, 'No se puede verificar la identidad de este checkout.');
        }
        if (is_string($pending)) {
            try {
                $pendingCapability = Crypt::decryptString($pending);
            } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                abort(404);
            }
            $parts = explode('.', $pendingCapability);
            abort_unless(count($parts) === 2 && $parts[0] === $guard->public_id
                && is_string($guard->capability_hash)
                && hash_equals($guard->capability_hash, hash('sha256', $parts[1])), 404);
            Cookie::queue(cookie($scopedCookie, $pendingCapability, 60 * 24 * 30, '/', null, true, true, false, 'lax'));
            if ($request->cookie(self::COOKIE) === null) {
                Cookie::queue(cookie(self::COOKIE, $pendingCapability, 60 * 24 * 30, '/', null, true, true, false, 'lax'));
            }
        }

        return (int) $guard->id;
    }

    public function recover(Request $request, Company $company, Branch $branch, mixed $capability): int
    {
        $parts = is_string($capability) ? explode('.', $capability) : [];
        $publicId = count($parts) === 2 && Str::isUuid($parts[0]) ? $parts[0] : null;
        $secret = count($parts) === 2 && preg_match('/\A[a-f0-9]{64}\z/D', $parts[1]) ? $parts[1] : '';
        $sessionKey = 'online_checkout_guard.'.$company->id.'.'.$branch->id;
        $guard = DB::transaction(function () use ($company, $branch, $publicId, $secret, $request, $sessionKey): object {
            $guard = $publicId ? DB::table('online_checkout_guards')->where('public_id', $publicId)
                ->where('company_id', $company->id)->where('branch_id', $branch->id)->lockForUpdate()->first() : null;
            $matches = hash_equals($guard->capability_hash ?? str_repeat('0', 64), hash('sha256', $secret));
            abort_unless($guard && $guard->capability_revoked_at === null && $matches, 404);
            if ((int) $request->session()->get($sessionKey) !== (int) $guard->id) {
                DB::table('online_checkout_identity_events')->insert([
                    'checkout_guard_id' => $guard->id, 'company_id' => $company->id,
                    'branch_id' => $branch->id, 'event' => 'recovered', 'created_at' => now(),
                ]);
            }

            return $guard;
        }, 3);
        $request->session()->put($sessionKey, (int) $guard->id);
        $request->session()->forget('online_checkout_pending.'.$company->id.'.'.$branch->id);

        return (int) $guard->id;
    }

    public function revoke(Request $request, Company $company, Branch $branch): void
    {
        $scopedCookie = self::COOKIE.'_'.$company->id.'_'.$branch->id;
        $capability = $request->cookie($scopedCookie) ?? $request->cookie(self::COOKIE);
        $guardId = $this->recover($request, $company, $branch, $capability);
        DB::transaction(function () use ($guardId, $company, $branch): void {
            $guard = DB::table('online_checkout_guards')->where('id', $guardId)
                ->where('company_id', $company->id)->where('branch_id', $branch->id)->lockForUpdate()->first();
            abort_unless($guard && $guard->capability_revoked_at === null, 404);
            DB::table('online_checkout_guards')->where('id', $guardId)->update(['capability_revoked_at' => now(), 'updated_at' => now()]);
            DB::table('online_checkout_identity_events')->insert([
                'checkout_guard_id' => $guardId, 'company_id' => $company->id,
                'branch_id' => $branch->id, 'event' => 'revoked', 'created_at' => now(),
            ]);
        });
        // Keep the revoked guard in this session so a retry without the erased
        // cookie cannot silently create a fresh checkout for the same session.
        $request->session()->forget('online_checkout_pending.'.$company->id.'.'.$branch->id);
        Cookie::queue(Cookie::forget($scopedCookie));
        if ($request->cookie(self::COOKIE) === $capability) {
            Cookie::queue(Cookie::forget(self::COOKIE));
        }
    }
}

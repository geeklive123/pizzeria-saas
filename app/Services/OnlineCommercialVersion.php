<?php

namespace App\Services;

use App\Models\OnlineOrderRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A preparation is one version; changes create another request, never mutate this evidence. */
class OnlineCommercialVersion
{
    public function capture(OnlineOrderRequest $request): void
    {
        $snapshot = $this->snapshot($request->fresh());
        $json = $this->encode($snapshot);
        DB::table('online_commercial_versions')->insert([
            'online_order_request_id' => $request->id,
            'company_id' => $request->company_id,
            'branch_id' => $request->branch_id,
            'snapshot' => $json,
            'snapshot_hash' => hash('sha256', $json),
            'created_at' => now(),
        ]);
    }

    public function assertUnchanged(OnlineOrderRequest $request): void
    {
        $version = DB::table('online_commercial_versions')
            ->where('online_order_request_id', $request->id)
            ->where('company_id', $request->company_id)->where('branch_id', $request->branch_id)
            ->lockForUpdate()->first();
        if (! $version) {
            throw ValidationException::withMessages(['preparation' => 'Esta preparacion requiere revision comercial.']);
        }
        try {
            $savedJson = $this->encode(json_decode($version->snapshot, true, flags: JSON_THROW_ON_ERROR));
            $currentJson = $this->encode($this->snapshot($request));
        } catch (\JsonException|\TypeError) {
            throw ValidationException::withMessages(['preparation' => 'La version comercial requiere revision.']);
        }
        if (! hash_equals($version->snapshot_hash, hash('sha256', $savedJson)) || ! hash_equals($version->snapshot_hash, hash('sha256', $currentJson))) {
            throw ValidationException::withMessages(['preparation' => 'La version comercial cambio y requiere revision.']);
        }
    }

    private function encode(array $snapshot): string
    {
        $sort = function (array $value) use (&$sort): array {
            if (! array_is_list($value)) {
                ksort($value);
            }
            foreach ($value as $key => $child) {
                if (is_array($child)) {
                    $value[$key] = $sort($child);
                }
            }

            return $value;
        };

        return json_encode($sort($snapshot), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function snapshot(OnlineOrderRequest $request): array
    {
        $request->refresh();
        $fields = ['id', 'company_id', 'branch_id', 'checkout_guard_id', 'fulfillment', 'subtotal', 'total',
            'delivery_address', 'delivery_reference', 'delivery_latitude', 'delivery_longitude', 'delivery_distance_m',
            'delivery_origin_latitude', 'delivery_origin_longitude', 'delivery_radius_m', 'delivery_coverage',
            'delivery_quote_status', 'delivery_route_distance_m', 'delivery_amount', 'delivery_quote_provider',
            'delivery_tariff_version', 'delivery_quote_expires_at'];
        $record = [];
        foreach ($fields as $field) {
            $value = $request->getRawOriginal($field);
            $record[$field] = $value === null ? null : (string) $value;
        }
        // Online preparation currently accepts no separate cart discount.
        $record['currency'] = 'BOB';
        $record['discount_total'] = '0.00';
        $record['items'] = $request->items()->orderBy('id')->lockForUpdate()->get()->map(function ($item): array {
            $line = [];
            foreach (['id', 'product_variant_id', 'product_name', 'variant_name', 'quantity', 'was_promotion', 'unit_price', 'subtotal'] as $field) {
                $value = $item->getRawOriginal($field);
                $line[$field] = $value === null ? null : (string) $value;
            }
            // Preserve the original hash format for preparations created before this column existed.
            if ($item->configuration !== null) {
                $line['configuration'] = $item->configuration;
            }

            return $line;
        })->all();

        return $record;
    }
}

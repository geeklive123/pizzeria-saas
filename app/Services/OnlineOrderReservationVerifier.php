<?php

namespace App\Services;

use App\Enums\InventoryReservationStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\CashSession;
use App\Models\InventoryReservation;
use App\Models\InventoryStock;
use App\Models\OnlineOrderRequest;
use App\Models\Order;
use App\Models\ProductVariant;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Verifies only reservations belonging to the authenticated internal operation. */
class OnlineOrderReservationVerifier
{
    public function __construct(
        private readonly OrderReservationRequirementsService $requirements,
        private readonly InventoryAvailabilityService $availability,
    ) {}

    public function verify(OnlineOrderRequest $request, CashSession $session): void
    {
        if (DB::transactionLevel() < 1) {
            throw new DomainException('La validación de reservas requiere una transacción.');
        }
        $operation = DB::table('online_qr_operations')->where('online_order_request_id', $request->id)
            ->where('company_id', $request->company_id)->where('branch_id', $request->branch_id)
            ->where('cash_session_id', $session->id)->where('original_cashier_id', $session->opened_by)
            ->lockForUpdate()->first();
        if (! $operation || (int) $operation->pos_order_id !== (int) $request->pos_order_id
            || ! DB::table('online_system_identities')->where('company_id', $request->company_id)
                ->where('branch_id', $request->branch_id)->where('user_id', $operation->system_user_id)->exists()) {
            $this->invalid();
        }
        $order = Order::query()->where('company_id', $request->company_id)->where('branch_id', $request->branch_id)
            ->whereKey($request->pos_order_id)->lockForUpdate()->first();
        if (! $order || ! in_array($request->fulfillment, ['pickup', 'delivery'], true) || $order->type !== OrderType::Takeaway
            || ! in_array($order->status, [OrderStatus::Open, OrderStatus::ReadyForPayment], true) || (int) $order->created_by !== (int) $operation->system_user_id
            || ! BigDecimal::of($order->total)->isEqualTo($request->total) || $order->payments()->exists()) {
            $this->invalid();
        }
        $items = $order->items()->with(['productVariant', 'sections.productVariant', 'modifiers'])->orderBy('id')->lockForUpdate()->get();
        $lines = $request->items()->orderBy('id')->get()->keyBy('id');
        if ($items->count() !== $lines->count()) {
            $this->invalid();
        }
        $expected = [];
        foreach ($items as $item) {
            $linkedId = data_get($item->configuration_snapshot, 'online_request.item_id');
            $line = $linkedId ? $lines->get($linkedId) : $lines->firstWhere('product_variant_id', $item->product_variant_id);
            if (! $line || ! in_array($item->status, [OrderItemStatus::Draft, OrderItemStatus::PendingPayment], true)
                || ($linkedId && (int) data_get($item->configuration_snapshot, 'online_request.request_id') !== (int) $request->id)
                || ($line->configuration === null && (int) $item->product_variant_id !== (int) $line->product_variant_id)
                || (int) $item->created_by !== (int) $operation->system_user_id
                || ! BigDecimal::of($item->quantity)->isEqualTo($line->quantity)
                || ! BigDecimal::of($item->unit_price)->isEqualTo($line->unit_price)
                || ! BigDecimal::of($item->line_total)->isEqualTo($line->subtotal)) {
                $this->invalid();
            }
            if ($line->configuration !== null) {
                $this->verifyConfiguration($request, $line, $item);
            }
            $lines->forget($line->id);
            try {
                foreach ($this->requirements->forOrderItem($item, $item->quantity) as $requirement) {
                    $key = $item->id.':'.$requirement['inventory_item']->id;
                    $expected[$key] = ($expected[$key] ?? BigDecimal::zero())->plus($requirement['quantity']);
                }
            } catch (DomainException) {
                $this->invalid();
            }
        }
        if ($lines->isNotEmpty()) {
            $this->invalid();
        }
        $inventoryIds = collect(array_keys($expected))->map(fn (string $key) => (int) explode(':', $key)[1])->unique()->sort()->values();
        $stocks = InventoryStock::query()->where('company_id', $request->company_id)->where('branch_id', $request->branch_id)
            ->whereIn('inventory_item_id', $inventoryIds)->orderBy('inventory_item_id')->lockForUpdate()->get()->keyBy('inventory_item_id');
        $reservations = InventoryReservation::query()->where('company_id', $request->company_id)->where('branch_id', $request->branch_id)
            ->whereIn('inventory_item_id', $inventoryIds)->where('status', InventoryReservationStatus::Reserved->value)
            ->orderBy('id')->lockForUpdate()->get();
        $own = InventoryReservation::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
        if ($own->count() !== count($expected)) {
            $this->invalid();
        }
        foreach ($own as $reservation) {
            $key = $reservation->order_item_id.':'.$reservation->inventory_item_id;
            if ((int) $reservation->company_id !== (int) $request->company_id || (int) $reservation->branch_id !== (int) $request->branch_id
                || $reservation->status !== InventoryReservationStatus::Reserved || ! isset($expected[$key])
                || ! $expected[$key]->isEqualTo($reservation->quantity)) {
                $this->invalid();
            }
            unset($expected[$key]);
        }
        if ($expected !== []) {
            $this->invalid();
        }
        try {
            foreach ($inventoryIds as $id) {
                $reserved = $this->availability->reservedQuantity($reservations->where('inventory_item_id', $id));
                $this->availability->forStock($stocks->get($id), reservedQuantity: $reserved);
            }
        } catch (DomainException) {
            $this->invalid();
        }
    }

    private function verifyConfiguration(OnlineOrderRequest $request, $line, $item): void
    {
        try {
            $service = app(OnlinePizzaConfiguration::class);
            $variant = ProductVariant::query()->where('company_id', $request->company_id)->findOrFail($line->product_variant_id);
            $eligibility = app(PizzaExtraEligibility::class);
            $legacy = false;
            try {
                $current = $service->calculate($request->company, $variant, $line->configuration['selection'] ?? []);
            } catch (\DomainException) {
                $current = null;
            }
            if ($current === null || ! $service->matches($line->configuration, $current)) {
                $issued = DB::table('online_qr_operations as operation')
                    ->join('dynamic_qr_intents as intent', 'intent.id', '=', 'operation.dynamic_qr_intent_id')
                    ->where('operation.online_order_request_id', $request->id)
                    ->where('operation.company_id', $request->company_id)->where('operation.branch_id', $request->branch_id)
                    ->whereColumn('intent.company_id', 'operation.company_id')->whereColumn('intent.branch_id', 'operation.branch_id')
                    ->whereIn('intent.generation_phase', ['send_armed', 'generated', 'generation_unknown'])->exists();
                if (! $issued) $this->invalid();
                $legacy = true;
                $current = $eligibility->withLegacy(fn () => $service->calculate($request->company, $variant, $line->configuration['selection'] ?? []));
                if (! $service->matches($line->configuration, $current)) $this->invalid();
            }
            $snapshot = $item->configuration_snapshot ?? [];
            if ($current['commercial']['type'] === 'pizza') {
                $actual = $snapshot;
                unset($actual['online_request']);
                if (! $service->matches($actual, $current['commercial']['snapshot'])) {
                    $this->invalid();
                }
                $selected = $current['selection']['pizzas'][0];
                $result = app(PizzaCompositionService::class)->compose($request->company, $selected['sections'], $selected['modifiers'] ?? [], OrderType::Takeaway, $selected['toppings'] ?? [], $legacy);
                if ((int) $item->product_variant_id !== (int) $result['primary_variant']->id
                    || $item->sections->count() !== count($result['sections']) || $item->modifiers->count() !== count($result['modifiers'])) {
                    $this->invalid();
                }
                foreach ($result['sections'] as $expectedSection) {
                    $section = $item->sections->firstWhere('position', $expectedSection['position']);
                    if (! $section || (int) $section->product_variant_id !== (int) $expectedSection['variant']->id
                        || (int) $section->fraction_numerator !== (int) $expectedSection['fraction_numerator']
                        || (int) $section->fraction_denominator !== (int) $expectedSection['fraction_denominator']
                        || $section->product_name_snapshot !== $expectedSection['product_name_snapshot']
                        || $section->variant_name_snapshot !== $expectedSection['variant_name_snapshot']
                        || ! BigDecimal::of($section->unit_price_snapshot)->isEqualTo($expectedSection['unit_price_snapshot'])) {
                        $this->invalid();
                    }
                }
                foreach (array_values($result['modifiers']) as $index => $expectedModifier) {
                    $modifier = $item->modifiers->sortBy('id')->values()->get($index);
                    $position = $modifier?->order_item_section_id ? $item->sections->firstWhere('id', $modifier->order_item_section_id)?->position : null;
                    if (! $modifier || (int) $modifier->modifier_option_id !== (int) $expectedModifier['option']->id
                        || $position !== $expectedModifier['section_position'] || $modifier->type !== $expectedModifier['type']
                        || $modifier->name_snapshot !== $expectedModifier['name_snapshot']
                        || ! BigDecimal::of($modifier->price_delta_snapshot)->isEqualTo($expectedModifier['price_delta_snapshot'])
                        || (int) $modifier->inventory_item_id !== (int) $expectedModifier['inventory_item']?->id
                        || ! BigDecimal::of($modifier->quantity_snapshot ?? '0')->isEqualTo($expectedModifier['quantity_snapshot'] ?? '0')) {
                        $this->invalid();
                    }
                }
            } else {
                if ((int) $item->product_variant_id !== (int) $variant->id || (int) $item->promotion_id !== (int) $variant->promotion?->id
                    || ! $service->matches($snapshot['pizzas'] ?? [], $current['commercial']['pizzas'])
                    || ! BigDecimal::of($snapshot['pricing']['base'] ?? '-1')->isEqualTo($current['commercial']['base_price'])
                    || ! BigDecimal::of($snapshot['pricing']['extras'] ?? '-1')->isEqualTo($current['commercial']['extras_total'])
                    || ! BigDecimal::of($snapshot['pricing']['total'] ?? '-1')->isEqualTo($line->unit_price)) {
                    $this->invalid();
                }
                $groups = array_map(fn ($group) => [
                    'ulid' => $group['ulid'] ?? null, 'category_id' => $group['category_id'] ?? null,
                    'size_key' => $group['size_key'] ?? null, 'quantity' => $group['quantity'] ?? null,
                    'allow_repeated_flavors' => $group['allow_repeated_flavors'] ?? null,
                    'allow_fusions' => $group['allow_fusions'] ?? null, 'allow_extras' => $group['allow_extras'] ?? null,
                    'allow_removals' => $group['allow_removals'] ?? null,
                ], $snapshot['selection_groups'] ?? []);
                if (! $service->matches($groups, $current['commercial']['groups'])) {
                    $this->invalid();
                }
                $expected = [];
                foreach (array_merge($current['commercial']['components'], $current['commercial']['requirements']) as $part) {
                    $id = (int) $part['inventory_item_id'];
                    $expected[$id] = ($expected[$id] ?? BigDecimal::zero())->plus($part['quantity']);
                }
                $actual = [];
                foreach ($snapshot['requirements'] ?? [] as $part) {
                    $id = (int) $part['inventory_item_id'];
                    if (isset($actual[$id])) {
                        $this->invalid();
                    }
                    $actual[$id] = BigDecimal::of($part['quantity']);
                }
                if (count($actual) !== count($expected)) {
                    $this->invalid();
                }
                foreach ($expected as $id => $quantity) {
                    if (! isset($actual[$id]) || ! $quantity->isEqualTo($actual[$id])) {
                        $this->invalid();
                    }
                }
            }
        } catch (\Throwable $exception) {
            $this->invalid();
        }
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['items' => 'No se pudo verificar la reserva de este pedido.']);
    }
}

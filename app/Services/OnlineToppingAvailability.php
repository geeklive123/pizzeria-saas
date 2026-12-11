<?php

namespace App\Services;

use App\Enums\ModifierOptionType;
use App\Enums\ProductModifierPurpose;
use App\Models\Branch;
use App\Models\Company;
use App\Models\InventoryStock;
use App\Models\ModifierOption;
use App\Models\ProductVariant;
use Brick\Math\BigDecimal;
use DomainException;

/** Online-only checks. POS composition and issued QR verification remain independent. */
class OnlineToppingAvailability
{
    public function configured(ModifierOption $option, string $size): bool
    {
        $option->loadMissing(['modifier', 'inventoryItem', 'sizeRules']);
        $rule = $option->sizeRules->firstWhere('size_key', $size);
        $price = $rule?->price_delta;
        if ($price === null && $option->sizeRules->whereNotNull('price_delta')->isEmpty()) {
            $price = $option->price_delta;
        }
        $quantity = $rule?->quantity ?? $option->quantity;
        return $option->is_active && $option->is_pizza_extra === true
            && $option->type === ModifierOptionType::Add
            && $option->modifier?->is_active
            && $option->modifier?->purpose === ProductModifierPurpose::ToppingCatalog
            && $option->inventoryItem?->is_active
            && (int) $option->inventoryItem->company_id === (int) $option->company_id
            && $price !== null && BigDecimal::of($price)->isPositive()
            && $quantity !== null && BigDecimal::of($quantity)->isPositive();
    }

    public function available(ModifierOption $option, string $size, Branch $branch): bool
    {
        if (! $this->configured($option, $size) || (int) $option->company_id !== (int) $branch->company_id) return false;
        $quantity = $option->sizeRules->firstWhere('size_key', $size)?->quantity ?? $option->quantity;
        try {
            $stock = InventoryStock::query()->where('company_id', $branch->company_id)->where('branch_id', $branch->id)
                ->where('inventory_item_id', $option->inventory_item_id)->first();
            return ! BigDecimal::of(app(InventoryAvailabilityService::class)->forStock($stock)->availableQuantity)->isLessThan($quantity);
        } catch (DomainException) {
            return false;
        }
    }

    public function assertSelection(Company $company, array $configuration): void
    {
        foreach ($configuration['selection']['pizzas'] ?? [] as $pizza) {
            if (empty($pizza['toppings'])) continue;
            $variant = ProductVariant::query()->forCompany($company)->where('ulid', $pizza['sections'][0]['variant'] ?? null)->first();
            if (! $variant) throw new DomainException('La pizza seleccionada no esta disponible.');
            $size = app(VariantSizeKeyService::class)->fromVariant($variant);
            $options = ModifierOption::query()->forCompany($company)->whereIn('ulid', $pizza['toppings'])
                ->with(['modifier', 'inventoryItem', 'sizeRules'])->get()->keyBy('ulid');
            foreach ($pizza['toppings'] as $id) {
                $option = $options->get($id);
                if (! $option || ! $size || ! $this->configured($option, $size)) {
                    throw new DomainException('El topping seleccionado no esta disponible para este tamano en la tienda online.');
                }
            }
        }
    }

    /** Check all requirements together, including recipe, packaging, promotions and other products. */
    public function assertOrderStock(Company $company, Branch $branch, array $lines): void
    {
        $required = [];
        foreach ($lines as $line) {
            $quantity = BigDecimal::of($line['quantity']);
            $configuration = $line['configuration'] ?? null;
            if ($configuration) {
                $this->assertSelection($company, $configuration);
                $commercial = $configuration['commercial'];
                $parts = $commercial['type'] === 'promotion'
                    ? array_merge($commercial['requirements'], $commercial['components'])
                    : ($commercial['snapshot']['requirements'] ?? []);
            } else {
                $variant = $line['variant'];
                if ($variant->promotion) {
                    $variant->promotion->loadMissing('components');
                    $parts = $variant->promotion->components->map(fn ($part) => [
                        'inventory_item_id' => $part->inventory_item_id, 'quantity' => $part->quantity,
                    ])->all();
                } else {
                    $variant->loadMissing(['recipe.items', 'inventoryItem']);
                    if ((! $variant->recipe?->is_active || $variant->recipe->items->isEmpty()) && ! $variant->inventoryItem) continue;
                    $parts = app(OrderReservationRequirementsService::class)->forVariant($variant, 1)
                        ->map(fn ($part) => ['inventory_item_id' => $part['inventory_item']->id, 'quantity' => $part['quantity']])->all();
                }
            }
            foreach ($parts as $part) {
                $id = (int) $part['inventory_item_id'];
                $required[$id] = ($required[$id] ?? BigDecimal::zero())->plus(BigDecimal::of($part['quantity'])->multipliedBy($quantity));
            }
        }
        ksort($required);
        foreach ($required as $id => $quantity) {
            $stock = InventoryStock::query()->where('company_id', $company->id)->where('branch_id', $branch->id)
                ->where('inventory_item_id', $id)->first();
            try {
                $available = app(InventoryAvailabilityService::class)->forStock($stock)->availableQuantity;
                if (BigDecimal::of($available)->isLessThan($quantity)) throw new DomainException('stock');
            } catch (DomainException) {
                throw new DomainException('No hay stock suficiente para este pedido.');
            }
        }
    }
}

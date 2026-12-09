<?php

namespace App\Services;

use App\Actions\BuildStorefrontWhatsAppOrderAction;
use App\Enums\ModifierOptionType;
use App\Enums\OrderType;
use App\Enums\ProductType;
use App\Models\Company;
use App\Models\ModifierOption;
use App\Models\ProductVariant;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Calculates a server-owned commercial snapshot using the POS composition rules. */
class OnlinePizzaConfiguration
{
    public function __construct(
        private readonly BuildStorefrontWhatsAppOrderAction $catalog,
        private readonly PizzaCompositionService $pizzas,
        private readonly PromotionPizzaSelectionService $promotions,
    ) {}

    /** Only configurations exercised through POS and simulated payment are enabled. */
    public function supported(Company $company, array $configuration): bool
    {
        $chosen = $configuration['selection']['pizzas'] ?? [];
        $commercial = $configuration['commercial'] ?? [];
        if (! is_array($chosen) || count($chosen) !== (($commercial['type'] ?? '') === 'promotion' ? 2 : 1)) {
            return false;
        }
        if (($commercial['type'] ?? '') === 'pizza' && ($commercial['snapshot']['inventory_status'] ?? null) !== 'configured') {
            return false;
        }
        if (($commercial['type'] ?? '') === 'promotion'
            && (count($commercial['groups'] ?? []) !== 1 || ($commercial['groups'][0]['size_key'] ?? null) !== 'mediana'
                || (int) ($commercial['groups'][0]['quantity'] ?? 0) !== 2)) {
            return false;
        }
        $modifierIds = [];
        foreach ($chosen as $pizza) {
            if (count($pizza['sections'] ?? []) < 1 || count($pizza['sections'] ?? []) > 4
                || count($pizza['modifiers'] ?? []) > 3 || count($pizza['toppings'] ?? []) > 1) {
                return false;
            }
            foreach ($pizza['modifiers'] ?? [] as $modifier) {
                if (! empty($modifier['section_position'])) {
                    return false;
                }
                $modifierIds[] = $modifier['option'];
            }
        }

        return count(array_unique($modifierIds)) === ModifierOption::query()->forCompany($company)
            ->whereIn('ulid', array_unique($modifierIds))->where('is_active', true)
            ->whereIn('type', [ModifierOptionType::Add->value, ModifierOptionType::Remove->value])->count();
    }

    public function matches(array $saved, array $current): bool
    {
        $normalize = function (array $data) use (&$normalize): array {
            if (! array_is_list($data)) {
                ksort($data);
            }
            foreach ($data as $key => $value) {
                if (is_array($value)) {
                    $data[$key] = $normalize($value);
                }
            }

            return $data;
        };

        return hash_equals(hash('sha256', json_encode($normalize($saved), JSON_THROW_ON_ERROR)),
            hash('sha256', json_encode($normalize($current), JSON_THROW_ON_ERROR)));
    }

    public function calculate(Company $company, ProductVariant $variant, array $selection): array
    {
        $chosen = $selection['pizzas'] ?? null;
        if (! is_array($chosen) || ! array_is_list($chosen) || count($chosen) < 1 || count($chosen) > 12) {
            throw new DomainException('La configuración de pizzas no es válida.');
        }
        $ids = collect($chosen)->flatMap(fn ($pizza) => collect($pizza['sections'] ?? [])->pluck('variant'));
        $ids->push($variant->ulid);
        if (DB::transactionLevel() > 0) {
            $variantIds = ProductVariant::query()->forCompany($company)->whereIn('ulid', $ids->unique())
                ->orderBy('id')->lockForUpdate()->pluck('id');
            $options = collect($chosen)->flatMap(fn ($pizza) => collect($pizza['modifiers'] ?? [])->pluck('option')
                ->concat($pizza['toppings'] ?? []))->unique();
            ModifierOption::query()->forCompany($company)->whereIn('ulid', $options)->orderBy('id')->lockForUpdate()->get();
            $recipeIds = DB::table('recipes')->where('company_id', $company->id)->whereIn('product_variant_id', $variantIds)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            DB::table('recipe_items')->where('company_id', $company->id)->whereIn('recipe_id', $recipeIds)
                ->orderBy('id')->lockForUpdate()->get();
            $promotionIds = DB::table('promotions')->where('company_id', $company->id)->whereIn('product_variant_id', $variantIds)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            DB::table('promotion_selection_groups')->where('company_id', $company->id)->whereIn('promotion_id', $promotionIds)
                ->orderBy('id')->lockForUpdate()->get();
            DB::table('promotion_components')->where('company_id', $company->id)->whereIn('promotion_id', $promotionIds)
                ->orderBy('id')->lockForUpdate()->get();
        }
        $this->catalog->visibleVariants($company, $ids->unique()->map(fn ($id) => ['variant_ulid' => $id, 'quantity' => 1])->values());
        $variant->loadMissing(['product', 'promotion.components.inventoryItem.unit', 'promotion.selectionGroups.category']);
        if ($variant->promotion) {
            if (! $variant->promotion->isCurrentlyActive()) {
                throw new DomainException('La promoción ya no está disponible.');
            }
            $composed = $this->promotions->compose($variant->promotion, $chosen, OrderType::Takeaway);
            $price = (string) BigDecimal::of($variant->price)->plus($composed['extras_total'])->toScale(2);
            $groups = $variant->promotion->selectionGroups->map(fn ($group) => [
                'ulid' => $group->ulid, 'category_id' => $group->category_id, 'size_key' => $group->size_key,
                'quantity' => $group->quantity, 'allow_repeated_flavors' => $group->allow_repeated_flavors,
                'allow_fusions' => $group->allow_fusions, 'allow_extras' => $group->allow_extras,
                'allow_removals' => $group->allow_removals,
            ])->all();
            $components = $variant->promotion->components->map(fn ($component) => [
                'inventory_item_id' => $component->inventory_item_id, 'quantity' => (string) $component->quantity,
            ])->sortBy('inventory_item_id')->values()->all();
            $commercial = ['type' => 'promotion', 'base_price' => (string) $variant->price,
                'groups' => $groups, 'components' => $components, 'pizzas' => $composed['pizzas'],
                'requirements' => $composed['requirements'], 'extras_total' => $composed['extras_total']];
        } else {
            if ($variant->product->type !== ProductType::Pizza || count($chosen) !== 1
                || ! empty($chosen[0]['group']) || ($chosen[0]['sections'][0]['variant'] ?? null) !== $variant->ulid) {
                throw new DomainException('La configuración no corresponde a la pizza seleccionada.');
            }
            $pizza = $chosen[0];
            $composed = $this->pizzas->compose($company, $pizza['sections'] ?? [], $pizza['modifiers'] ?? [], OrderType::Takeaway, $pizza['toppings'] ?? []);
            $price = $composed['unit_price'];
            $commercial = ['type' => 'pizza', 'snapshot' => $composed['snapshot']];
        }

        return ['selection' => $selection, 'unit_price' => $price, 'commercial' => $commercial];
    }
}

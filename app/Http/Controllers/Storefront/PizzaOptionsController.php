<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\ProductModifierPurpose;
use App\Enums\ProductType;
use App\Http\Controllers\Controller;
use App\Models\ModifierOption;
use App\Services\StorefrontCatalogService;
use App\Services\StorefrontPromotionCatalogService;
use App\Services\VariantSizeKeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PizzaOptionsController extends Controller
{
    public function __invoke(Request $request, StorefrontCatalogService $catalog, StorefrontPromotionCatalogService $promotions, VariantSizeKeyService $sizes): JsonResponse
    {
        abort_unless(config('storefront.online_configured_pizza_enabled'), 404);
        $company = $request->attributes->get('storefrontCompany');
        $branch = $request->attributes->get('storefrontBranch');
        $categories = $catalog->catalog($company, $branch)['categories'];
        $variants = $categories->flatMap(fn ($category) => $category->products
            ->filter(fn ($product) => $product->type === ProductType::Pizza)
            ->flatMap(fn ($product) => $product->variants->map(fn ($variant) => [
                'ulid' => $variant->ulid, 'product' => $product->name, 'name' => $variant->name,
                'size' => $sizes->fromVariant($variant), 'category' => $category->ulid,
            ])))->values();
        $availability = app(\App\Services\OnlineToppingAvailability::class);
        $sizeKeys = $variants->pluck('size')->filter()->unique()->values();
        $options = ModifierOption::query()->forCompany($company)->where('is_active', true)
            ->whereHas('modifier', fn ($query) => $query->where('is_active', true)
                ->whereIn('purpose', [ProductModifierPurpose::OrderModifier->value, ProductModifierPurpose::ToppingCatalog->value]))
            ->with(['modifier', 'sizeRules', 'inventoryItem'])->orderBy('sort_order')->orderBy('name')->get()
            ->filter(fn ($option) => $option->is_pizza_extra !== false)
            ->map(function ($option) use ($availability, $branch, $sizeKeys) {
                $sizes = $option->modifier->purpose === ProductModifierPurpose::ToppingCatalog
                    ? $sizeKeys->filter(fn ($size) => $availability->available($option, $size, $branch))->values()->all() : [];
                return ['ulid' => $option->ulid, 'name' => $option->name,
                    'purpose' => $option->modifier->purpose->value, 'type' => $option->type->value, 'available_sizes' => $sizes,
                    'online_prices' => collect($sizes)->mapWithKeys(fn ($size) => [$size => (string) ($option->sizeRules->firstWhere('size_key', $size)?->price_delta ?? $option->price_delta)])->all()];
            })->filter(fn ($option) => $option['purpose'] !== ProductModifierPurpose::ToppingCatalog->value || $option['available_sizes'] !== [])->values();
        $offers = $promotions->activeFor($company, $branch)->load('selectionGroups.category')
            ->map(fn ($promotion) => ['variant' => $promotion->productVariant->ulid,
                'groups' => $promotion->selectionGroups->map(fn ($group) => ['ulid' => $group->ulid,
                    'category' => $group->category->ulid, 'size' => $group->size_key, 'quantity' => $group->quantity,
                    'allow_fusions' => $group->allow_fusions, 'allow_extras' => $group->allow_extras,
                    'allow_removals' => $group->allow_removals])->values()])->values();

        return response()->json(['variants' => $variants, 'options' => $options, 'promotions' => $offers])->header('Cache-Control', 'no-store');
    }
}

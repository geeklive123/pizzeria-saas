<?php

namespace App\Http\Controllers\Storefront;

use App\Actions\BuildStorefrontWhatsAppOrderAction;
use App\Enums\OrderType;
use App\Http\Controllers\Controller;
use App\Services\OnlinePizzaConfiguration;
use App\Services\PizzaCompositionService;
use App\Services\PromotionPizzaSelectionService;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PizzaPreviewController extends Controller
{
    public function __invoke(Request $request, BuildStorefrontWhatsAppOrderAction $catalog, PizzaCompositionService $pizzas, PromotionPizzaSelectionService $promotions): JsonResponse
    {
        $data = $request->validate([
            'promotion_variant' => ['nullable', 'string', 'ulid'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'cart' => ['sometimes', 'array', 'max:50'],
            'cart.*' => ['required', 'array:variant_ulid,quantity,configuration'],
            'cart.*.variant_ulid' => ['required', 'string', 'ulid'],
            'cart.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'cart.*.configuration' => ['sometimes', 'array:pizzas'],
            'cart.*.configuration.pizzas' => ['required_with:cart.*.configuration', 'array', 'min:1', 'max:12'],
            'cart.*.configuration.pizzas.*' => ['required', 'array:group,sections,modifiers,toppings'],
            'cart.*.configuration.pizzas.*.group' => ['nullable', 'string', 'ulid'],
            'cart.*.configuration.pizzas.*.sections' => ['required', 'array', 'min:1', 'max:4'],
            'cart.*.configuration.pizzas.*.sections.*' => ['required', 'array:variant'],
            'cart.*.configuration.pizzas.*.sections.*.variant' => ['required', 'string', 'ulid'],
            'cart.*.configuration.pizzas.*.modifiers' => ['sometimes', 'array', 'max:30'],
            'cart.*.configuration.pizzas.*.modifiers.*' => ['required', 'array:option,section_position'],
            'cart.*.configuration.pizzas.*.modifiers.*.option' => ['required', 'string', 'ulid'],
            'cart.*.configuration.pizzas.*.modifiers.*.section_position' => ['nullable', 'integer', 'min:1', 'max:4'],
            'cart.*.configuration.pizzas.*.toppings' => ['sometimes', 'array', 'max:30'],
            'cart.*.configuration.pizzas.*.toppings.*' => ['required', 'string', 'ulid'],
            'pizzas' => ['required', 'array', 'min:1', 'max:12'],
            'pizzas.*' => ['required', 'array:group,sections,modifiers,toppings'],
            'pizzas.*.group' => ['nullable', 'string', 'ulid'],
            'pizzas.*.sections' => ['required', 'array', 'min:1', 'max:4'],
            'pizzas.*.sections.*' => ['required', 'array:variant'],
            'pizzas.*.sections.*.variant' => ['required', 'string', 'ulid'],
            'pizzas.*.modifiers' => ['sometimes', 'array', 'max:30'],
            'pizzas.*.modifiers.*' => ['required', 'array:option,section_position'],
            'pizzas.*.modifiers.*.option' => ['required', 'string', 'ulid'],
            'pizzas.*.modifiers.*.section_position' => ['nullable', 'integer', 'min:1', 'max:4'],
            'pizzas.*.toppings' => ['sometimes', 'array', 'max:30'],
            'pizzas.*.toppings.*' => ['required', 'string', 'ulid'],
        ]);
        $company = $request->attributes->get('storefrontCompany');
        $ids = collect($data['pizzas'])->flatMap(fn ($pizza) => collect($pizza['sections'])->pluck('variant'));
        if (! empty($data['promotion_variant'])) {
            $ids->push($data['promotion_variant']);
        }
        $requested = $ids->unique()->map(fn ($id) => ['variant_ulid' => $id, 'quantity' => 1])->values();
        $visible = $catalog->visibleVariants($company, $requested);
        try {
            if (! empty($data['promotion_variant'])) {
                $variant = $visible->get($data['promotion_variant']);
                if (! $variant->promotion || ! $variant->promotion->isCurrentlyActive()) {
                    throw new DomainException('La promoción no está disponible.');
                }
                $result = $promotions->compose($variant->promotion, $data['pizzas'], OrderType::Takeaway);
                $price = (string) BigDecimal::of($variant->price)->plus($result['extras_total'])->toScale(2);
            } else {
                if (count($data['pizzas']) !== 1 || ! empty($data['pizzas'][0]['group'])) {
                    throw new DomainException('Configura una pizza por vez.');
                }
                $pizza = $data['pizzas'][0];
                $result = $pizzas->compose($company, $pizza['sections'], $pizza['modifiers'] ?? [], OrderType::Takeaway, $pizza['toppings'] ?? []);
                $price = $result['unit_price'];
            }
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['pizzas' => $exception->getMessage()]);
        }

        $selection = ['pizzas' => $data['pizzas']];
        $item = ! empty($data['promotion_variant']) ? $visible->get($data['promotion_variant']) : $visible->get($data['pizzas'][0]['sections'][0]['variant']);
        try {
            $snapshot = app(OnlinePizzaConfiguration::class)->calculate($company, $item, $selection);
            $lines = [['variant' => $item, 'quantity' => $data['quantity'] ?? 1, 'configuration' => $snapshot]];
            $cart = collect($data['cart'] ?? []);
            if ($cart->isNotEmpty()) {
                $ids = $cart->pluck('variant_ulid')->unique()->map(fn ($id) => ['variant_ulid' => $id, 'quantity' => 1])->values();
                $variants = $catalog->visibleVariants($company, $ids);
                foreach ($cart as $line) {
                    $variant = $variants->get($line['variant_ulid']);
                    if ($variant->promotion && $variant->promotion->selectionGroups()->exists() && ! isset($line['configuration'])) {
                        throw new DomainException('Una promocion del carrito necesita configuracion.');
                    }
                    $configuration = isset($line['configuration'])
                        ? app(OnlinePizzaConfiguration::class)->calculate($company, $variant, $line['configuration']) : null;
                    $lines[] = ['variant' => $variant, 'quantity' => $line['quantity'], 'configuration' => $configuration];
                }
            }
            app(\App\Services\OnlineToppingAvailability::class)->assertOrderStock($company, $request->attributes->get('storefrontBranch'), $lines);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['pizzas' => $exception->getMessage()]);
        }
        $supported = config('storefront.online_configured_pizza_enabled') && app(OnlinePizzaConfiguration::class)->supported($company, $snapshot);

        return response()->json(['unit_price' => $price, 'checkout_supported' => (bool) $supported])->header('Cache-Control', 'no-store');
    }
}

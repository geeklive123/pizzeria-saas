<?php

namespace App\Services;

use App\Models\ModifierOption;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Support\Str;

class PizzaExtraEligibility
{
    private static bool $verifyingLegacy = false;

    public function withLegacy(callable $callback): mixed
    {
        $previous = self::$verifyingLegacy;
        self::$verifyingLegacy = true;
        try {
            return $callback();
        } finally {
            self::$verifyingLegacy = $previous;
        }
    }

    public function verifyingLegacy(): bool
    {
        return self::$verifyingLegacy;
    }
    public function isPackaging(ModifierOption $option): bool
    {
        return $option->is_pizza_extra === false;
    }

    public function sizeRule(ModifierOption $option, string $sizeKey): mixed
    {
        $rule = $option->sizeRules->firstWhere('size_key', $sizeKey);
        // This one legacy rule was saved under the wrong size key. Preserve
        // its value and leave the stored row untouched, including old QR evidence.
        if ((! $rule || $rule->price_delta === null) && $sizeKey === 'personal' && (int) $option->id === 10
            && Str::lower(Str::ascii(trim($option->name))) === 'calabresa'
            && collect([$option->company?->name, $option->company?->legal_name])->contains(function ($name): bool {
                $normalized = preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii((string) $name)));

                return in_array(trim($normalized), ['masa mana', 'masa y mana', 'pizzeria masa mana', 'masa mana pizzeria', 'pizzeria masa y mana', 'masa y mana pizzeria'], true);
            })) {
            $legacyRule = $option->sizeRules->firstWhere('size_key', 'unica');
            if ($legacyRule?->price_delta !== null) return $legacyRule;
        }

        return $rule;
    }

    public function priceMap(ModifierOption $option): array
    {
        $prices = $option->sizeRules->whereNotNull('price_delta')->mapWithKeys(fn ($rule) => [$rule->size_key => (string) $rule->price_delta])->all();
        $personal = $this->sizeRule($option, 'personal');
        if ($personal?->price_delta !== null) $prices['personal'] = (string) $personal->price_delta;

        return $prices;
    }

    public function assertEligibleExtra(ModifierOption $option): void
    {
        if ($this->isPackaging($option)) {
            throw new DomainException('Este artículo no está disponible como extra de pizza.');
        }
    }

    public function assertChargeable(ModifierOption $option, mixed $price): void
    {
        $this->assertEligibleExtra($option);
        if ($price === null || ! BigDecimal::of($price)->isPositive()) {
            throw new DomainException('El extra '.$option->name.' no tiene una tarifa positiva configurada para este tamaño.');
        }
    }
}

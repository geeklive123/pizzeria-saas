<?php

namespace App\Enums;

enum PizzaCompositionContext: string
{
    case Commercial = 'commercial';
    case InternalConsumption = 'internal_consumption';

    public function requiresCommercialPrice(): bool
    {
        return $this === self::Commercial;
    }
}

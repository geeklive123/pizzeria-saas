<?php

namespace Tests\Feature;

use App\Enums\ModifierOptionType;
use App\Enums\ProductModifierPurpose;
use App\Models\Company;
use App\Models\ModifierOption;
use App\Models\ProductModifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PizzaExtraClassificationMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_confirmed_option_is_classified_and_other_companies_are_untouched(): void
    {
        $migration = require database_path('migrations/2026_12_10_120000_classify_pizza_extra_options.php');
        $migration->down();
        $company = Company::factory()->create(['name' => 'Masa & Maña']);
        $other = Company::factory()->create();
        $modifier = ProductModifier::query()->create(['company_id' => $company->id, 'purpose' => ProductModifierPurpose::ToppingCatalog, 'name' => 'Extras', 'is_active' => true]);
        $otherModifier = ProductModifier::query()->create(['company_id' => $other->id, 'purpose' => ProductModifierPurpose::ToppingCatalog, 'name' => 'Extras', 'is_active' => true]);
        ModifierOption::query()->forceCreate(['id' => 3, 'company_id' => $company->id, 'product_modifier_id' => $modifier->id, 'name' => 'Botella Plastico 1 L', 'type' => ModifierOptionType::Add, 'price_delta' => '2.00', 'is_active' => true]);
        ModifierOption::query()->forceCreate(['id' => 4, 'company_id' => $other->id, 'product_modifier_id' => $otherModifier->id, 'name' => 'Botella Plastico 1 L', 'type' => ModifierOptionType::Add, 'price_delta' => '3.00', 'is_active' => true]);

        $migration->up();
        $this->assertDatabaseHas('modifier_options', ['id' => 3, 'company_id' => $company->id, 'is_pizza_extra' => false, 'is_active' => true, 'price_delta' => '2.00']);
        $this->assertDatabaseHas('modifier_options', ['id' => 4, 'company_id' => $other->id, 'is_pizza_extra' => true, 'is_active' => true, 'price_delta' => '3.00']);
    }
}

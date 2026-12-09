<?php

namespace Tests\Visual;

use App\Actions\RegisterOpeningStockAction;
use App\Enums\UnitType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\InventoryItem;
use App\Models\Membership;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Renderizado estático para revisión visual aislada. */
class InventoryListFixtureTest extends TestCase
{
    use RefreshDatabase;

    public function test_render_list_for_visual_review(): void
    {
        if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Se requiere SQLite en memoria.');
        }
        $company = Company::factory()->create(['name' => 'Restaurante de prueba']);
        $branch = Branch::factory()->for($company)->create(['name' => 'Sucursal de prueba']);
        $owner = User::factory()->create(['name' => 'Usuario de prueba']);
        Membership::factory()->for($company)->for($owner)->owner()->create();
        $unit = Unit::factory()->for($company)->create(['name' => 'Gramos', 'symbol' => 'g', 'type' => UnitType::Weight]);
        foreach (['Aceite de prueba', 'Agua de prueba', 'Albahaca de prueba', 'Harina de prueba', 'Producto de nombre largo de prueba para verificar ajuste', 'Sal de prueba', 'Tomate de prueba', 'Zanahoria de prueba', 'Ajo de prueba', 'Azúcar de prueba', 'Cebolla de prueba'] as $index => $name) {
            $ingredient = Ingredient::factory()->for($company)->for($unit)->create(['name' => $name]);
            $item = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id, 'ingredient_id' => $ingredient->id, 'name' => $name, 'is_active' => true]);
            if ($index % 3 !== 0) {
                app(RegisterOpeningStockAction::class)->execute($company, $branch, $item, '1234.5', $unit, '0.12', $owner);
            }
        }
        $response = $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id])->get(route('inventory.index'))->assertOk();
        $directory = base_path('tmp/sprint-ui-2');
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        $html = preg_replace('~https?://[^"\s]+/build/~', '/public/build/', $response->getContent());
        $html = str_replace('http://localhost:8000', 'http://127.0.0.1:18765', $html);
        $this->assertNotFalse(file_put_contents($directory.'/index.html', $html));
    }
}

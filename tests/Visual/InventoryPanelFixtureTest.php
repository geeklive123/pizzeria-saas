<?php

namespace Tests\Visual;

use App\Actions\RegisterOpeningStockAction;
use App\Actions\RegisterWasteAction;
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

/** Renderizado aislado, ejecutado explícitamente para revisión visual. */
class InventoryPanelFixtureTest extends TestCase
{
    use RefreshDatabase;

    public function test_render_inventory_states_for_visual_review(): void
    {
        if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Se requiere SQLite en memoria.');
        }
        $company = Company::factory()->create(['name' => 'Restaurante de prueba']);
        $branch = Branch::factory()->for($company)->create(['name' => 'Sucursal de prueba']);
        $owner = User::factory()->create(['name' => 'Usuario de prueba']);
        Membership::factory()->for($company)->for($owner)->owner()->create();
        $unit = Unit::factory()->for($company)->create(['symbol' => 'g', 'type' => UnitType::Weight]);
        $this->actingAs($owner)->withSession(['active_company_id' => $company->id, 'active_branch_id' => $branch->id]);
        $directory = base_path('tmp/sprint-ui-1-3');
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        foreach (['sin-apertura', 'con-stock', 'agotado'] as $state) {
            $name = $state === 'con-stock' ? 'COCA-COLA ZERO 500 ML · Única' : 'Ingrediente de prueba '.$state;
            $ingredient = Ingredient::factory()->for($company)->for($unit)->create(['name' => $name]);
            $item = InventoryItem::factory()->for($company)->for($unit)->create(['ingredient_id' => $ingredient->id, 'name' => $ingredient->name]);
            if ($state !== 'sin-apertura') {
                app(RegisterOpeningStockAction::class)->execute($company, $branch, $item, '10', $unit, '1', $owner);
            }
            if ($state === 'agotado') {
                app(RegisterWasteAction::class)->execute($company, $branch, $item, '10', $unit, 'Prueba', $owner);
            }
            $response = $this->get(route('inventory.show', $item->ulid))->assertOk();
            $html = preg_replace('~https?://[^"\s]+/build/~', '/public/build/', $response->getContent());
            $html = str_replace('http://localhost:8000', 'http://127.0.0.1:18765', $html);
            $this->assertNotFalse(file_put_contents($directory.'/'.$state.'.html', $html));
            if ($state === 'con-stock') {
                $success = $this->from(route('inventory.show', $item->ulid))->followingRedirects()->post(route('inventory.operate', $item->ulid), [
                    'operation' => 'adjustment', 'direction' => 'adjustment_in', 'quantity' => '2', 'unit_id' => $unit->id, 'reason' => 'Prueba visual',
                ])->assertOk()->assertSee('id="inventory-success-dialog"', false);
                $successHtml = preg_replace('~https?://[^"\s]+/build/~', '/public/build/', $success->getContent());
                $successHtml = str_replace('http://localhost:8000', 'http://127.0.0.1:18765', $successHtml);
                $this->assertNotFalse(file_put_contents($directory.'/exito.html', $successHtml));
            }
        }
    }
}

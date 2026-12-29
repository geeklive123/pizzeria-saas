<?php

namespace Tests\Feature;

use App\Actions\AddConfiguredPizzaAction;
use App\Actions\ApplyInventoryMovementAction;
use App\Actions\CancelOrderItemAction;
use App\Actions\DispatchOrderToKitchenAction;
use App\Actions\OpenTableOrderAction;
use App\Actions\SaveToppingAction;
use App\Actions\StartKitchenItemAction;
use App\Actions\UpdateConfiguredPizzaAction;
use App\Actions\UpdateOrderItemQuantityAction;
use App\Actions\UpdateRecipeAction;
use App\Enums\InventoryMovementType;
use App\Enums\InventoryReservationStatus;
use App\Enums\MembershipRole;
use App\Enums\OrderItemStatus;
use App\Enums\OrderType;
use App\Enums\ProductType;
use App\Enums\TableChargeMode;
use App\Enums\UnitType;
use App\Exceptions\InsufficientStockException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Membership;
use App\Models\ModifierOption;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RestaurantTable;
use App\Models\Unit;
use App\Models\User;
use App\Services\OrderPosCatalogService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ToppingSalesFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_pizza_without_toppings_keeps_historical_price_and_flow(): void
    {
        $f = $this->fixture();
        $item = $this->add($f, [$f['a']]);

        $this->assertSame('75.00', $item->unit_price);
        $this->assertSame('75.00', $item->line_total);
        $this->assertTrue($item->modifiers->isEmpty());
        $this->assertArrayNotHasKey('toppings', $item->configuration_snapshot);
    }

    public function test_extra_already_in_recipe_is_charged_and_adds_inventory(): void
    {
        $f = $this->fixture();
        $recipeItem = $f['a']->recipe->items->first(fn ($item) => $item->ingredient->name !== 'Masa');
        $inventory = $recipeItem->ingredient->inventoryItem;
        $topping = $this->topping($f, 'Porción adicional', '4.00', $inventory, '7.000', [
            ['size_key' => 'familiar', 'price_delta' => '6.00', 'quantity' => '12.000'],
        ]);

        $item = $this->add($f, [$f['a']], [$topping]);
        $this->assertSame('81.00', $item->unit_price);
        $this->assertReservation($item, $inventory, '22.000');
        $this->assertSame('6.00', $item->modifiers->sole()->price_delta_snapshot);
    }

    public function test_unpriced_extra_and_beverage_bottle_are_rejected(): void
    {
        $f = $this->fixture();
        [$inventory] = $this->toppingInventory($f, 'Ingrediente adicional', '100.000');
        $unpriced = $this->topping($f, 'Sin tarifa', '0.00', $inventory, '1.000');
        $bottle = $this->topping($f, 'Botella Plástico 1 L', '2.00', $inventory, '1.000');
        $bottle->update(['is_pizza_extra' => false]);

        foreach ([$unpriced, $bottle] as $option) {
            try {
                $this->add($f, [$f['a']], [$option]);
                $this->fail('Un extra sin tarifa o un envase no debe agregarse a una pizza.');
            } catch (DomainException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }
        $this->assertSame(0, $f['order']->items()->count());
    }

    public function test_extra_uses_price_and_inventory_for_each_pizza_size(): void
    {
        $f = $this->fixture();
        [$inventory] = $this->toppingInventory($f, 'Extra por tamaño', '100.000');
        $topping = $this->topping($f, 'Extra por tamaño', '1.00', $inventory, '1.000', [
            ['size_key' => 'personal', 'price_delta' => '2.00', 'quantity' => '3.000'],
            ['size_key' => 'mediana', 'price_delta' => '4.00', 'quantity' => '5.000'],
            ['size_key' => 'familiar', 'price_delta' => '6.00', 'quantity' => '7.000'],
        ]);
        foreach (['personal' => ['77.00', '3.000'], 'mediana' => ['79.00', '5.000'], 'familiar' => ['81.00', '7.000']] as $size => [$price, $quantity]) {
            $f['a']->update(['size_key' => $size, 'name' => ucfirst($size)]);
            $item = $this->add($f, [$f['a']->fresh()], [$topping]);
            $this->assertSame($price, $item->unit_price);
            $this->assertReservation($item, $inventory, $quantity);
        }
    }

    public function test_calabresa_personal_uses_the_existing_unica_rule_without_inventory(): void
    {
        $f = $this->fixture();
        $f['company']->update(['name' => 'Masa & Maña']);
        $f['a']->update(['name' => 'Personal', 'size_key' => 'personal', 'price' => '38.00']);
        $modifier = \App\Models\ProductModifier::query()->create(['company_id' => $f['company']->id,
            'purpose' => \App\Enums\ProductModifierPurpose::ToppingCatalog, 'name' => 'Toppings', 'is_active' => true]);
        $topping = ModifierOption::query()->forceCreate(['id' => 10, 'company_id' => $f['company']->id,
            'product_modifier_id' => $modifier->id, 'name' => 'Calabresa', 'type' => \App\Enums\ModifierOptionType::Add,
            'price_delta' => '0.00', 'is_active' => true]);
        $topping->sizeRules()->create(['company_id' => $f['company']->id, 'size_key' => 'unica', 'price_delta' => '8.00']);
        $topping->sizeRules()->create(['company_id' => $f['company']->id, 'size_key' => 'personal', 'quantity' => '2.000']);
        $item = $this->add($f, [$f['a']->fresh()], [$topping]);
        $this->assertSame('46.00', $item->unit_price);
        $this->assertSame('8.00', $item->modifiers->sole()->price_delta_snapshot);
        $this->assertNull($item->modifiers->sole()->inventory_item_id);
        $this->assertSame('8.00', app(\App\Services\PizzaExtraEligibility::class)->priceMap($topping->load('sizeRules'))['personal']);
        $this->assertDatabaseHas('modifier_option_size_rules', ['modifier_option_id' => 10, 'size_key' => 'unica', 'price_delta' => '8.00']);
    }

    public function test_missing_size_price_is_not_replaced_by_a_general_price_when_size_tariffs_exist(): void
    {
        $f = $this->fixture();
        $f['a']->update(['name' => 'Personal', 'size_key' => 'personal']);
        $topping = $this->topping($f, 'Extra con tarifa por tamaño', '4.00', sizeRules: [
            ['size_key' => 'familiar', 'price_delta' => '9.00'],
        ]);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('tarifa positiva');
        $this->add($f, [$f['a']->fresh()], [$topping]);
    }

    public function test_calabresa_legacy_size_alias_does_not_apply_to_another_company(): void
    {
        $f = $this->fixture();
        $f['company']->update(['name' => 'Otra empresa']);
        $f['a']->update(['name' => 'Personal', 'size_key' => 'personal']);
        $modifier = \App\Models\ProductModifier::query()->create(['company_id' => $f['company']->id,
            'purpose' => \App\Enums\ProductModifierPurpose::ToppingCatalog, 'name' => 'Toppings', 'is_active' => true]);
        $topping = ModifierOption::query()->forceCreate(['id' => 10, 'company_id' => $f['company']->id,
            'product_modifier_id' => $modifier->id, 'name' => 'Calabresa', 'type' => \App\Enums\ModifierOptionType::Add,
            'price_delta' => '0.00', 'is_active' => true]);
        $topping->sizeRules()->create(['company_id' => $f['company']->id, 'size_key' => 'unica', 'price_delta' => '8.00']);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('tarifa positiva');
        $this->add($f, [$f['a']->fresh()], [$topping]);
    }

    public function test_removing_recipe_ingredient_and_adding_extra_is_charged_and_reserved_once(): void
    {
        $f = $this->fixture();
        $recipeItem = $f['a']->recipe->items->first(fn ($item) => $item->ingredient->name !== 'Masa');
        $inventory = $recipeItem->ingredient->inventoryItem;
        $topping = $this->topping($f, 'Porción adicional', '4.00', $inventory, '7.000');
        $modifier = \App\Models\ProductModifier::query()->create([
            'company_id' => $f['company']->id, 'purpose' => \App\Enums\ProductModifierPurpose::OrderModifier,
            'name' => 'Remover ingrediente', 'is_active' => true,
        ]);
        $remove = ModifierOption::query()->create([
            'company_id' => $f['company']->id, 'product_modifier_id' => $modifier->id,
            'name' => 'Sin ingrediente', 'type' => \App\Enums\ModifierOptionType::Remove,
            'price_delta' => '0.00', 'inventory_item_id' => $inventory->id,
            'ingredient_id' => $inventory->ingredient_id, 'unit_id' => $inventory->unit_id, 'is_active' => true,
        ]);
        $modifiers = [['option' => $remove->ulid]];
        $item = app(AddConfiguredPizzaAction::class)->execute($f['order'], $this->sections([$f['a']]), '1', $f['owner'], OrderType::DineIn, $modifiers, toppings: [$topping]);
        $this->assertSame('79.00', $item->unit_price);
        $this->assertReservation($item, $inventory, '7.000');
        $item = app(UpdateConfiguredPizzaAction::class)->execute($item, $this->sections([$f['a']]), '1', $f['owner'], OrderType::DineIn, $modifiers, toppings: [$topping]);
        $this->assertSame('79.00', $item->unit_price);
        $this->assertReservation($item, $inventory, '7.000');
    }

    public function test_quantity_only_action_rejects_a_catalog_topping_without_changing_the_line(): void
    {
        $f = $this->fixture();
        [$inventoryItem] = $this->toppingInventory($f, 'Tocino', '100.000');
        $topping = $this->topping($f, 'Tocino', '5.00', $inventoryItem, '20.000');
        $item = $this->add($f, [$f['a']], [$topping]);

        try {
            app(UpdateOrderItemQuantityAction::class)->execute($item, '3', $f['owner'], OrderType::DineIn);
            $this->fail('La ruta de cantidad no debe tratar el topping como modificador ordinario.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('modificador elegido no está disponible', $exception->getMessage());
        }
        $this->assertSame('1.000', $item->fresh()->quantity);
        $this->assertReservation($item, $inventoryItem, '20.000');
        $this->assertSame($topping->id, $item->fresh()->modifiers->sole()->modifier_option_id);
    }

    public function test_configured_edit_changes_only_selected_pizza_and_preserves_topping_and_reservations(): void
    {
        $f = $this->fixture();
        [$inventoryItem] = $this->toppingInventory($f, 'Tocino', '100.000');
        $topping = $this->topping($f, 'Tocino', '5.00', $inventoryItem, '20.000');
        $item = $this->add($f, [$f['a'], $f['b']], [$topping]);
        $other = $this->add($f, [$f['c']]);
        $session = $this->actingAs($f['owner'])->withSession(['active_company_id' => $f['company']->id, 'active_branch_id' => $f['branch']->id]);
        $session->get(route('orders.show', $f['order']->ulid))->assertOk()->assertSee('Modificar pizza')->assertSee('data-edit-pizza', false);
        $payload = ['sections' => [['variant' => $f['a']->ulid], ['variant' => $f['b']->ulid]], 'toppings' => [$topping->ulid], 'fulfillment_type' => OrderType::DineIn->value, 'notes' => 'Sin cortar'];

        $session->put(route('orders.items.update', [$f['order']->ulid, $item->ulid]), $payload + ['quantity' => '3'])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', 'Ítem actualizado.');
        $this->assertSame('3.000', $item->fresh()->quantity);
        $this->assertSame('255.00', $item->fresh()->line_total);
        $this->assertSame($topping->id, $item->fresh()->modifiers->sole()->modifier_option_id);
        $this->assertReservation($item, $inventoryItem, '60.000');
        $this->assertSame('1.000', $other->fresh()->quantity);
        $this->assertSame('82.00', $other->fresh()->line_total);

        $session->put(route('orders.items.update', [$f['order']->ulid, $item->ulid]), $payload + ['quantity' => '2'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2.000', $item->fresh()->quantity);
        $this->assertReservation($item, $inventoryItem, '40.000');
        $session->putJson(route('orders.items.update', [$f['order']->ulid, $item->ulid]), $payload + ['quantity' => '0'])->assertUnprocessable();
        $this->assertSame('2.000', $item->fresh()->quantity);
        $session->putJson(route('orders.items.update', [$f['order']->ulid, $item->ulid]), $payload + ['quantity' => '-1'])->assertUnprocessable();
        $this->assertReservation($item, $inventoryItem, '40.000');
        $session->put(route('orders.items.update', [$f['order']->ulid, $item->ulid]), $payload + ['quantity' => '6'])->assertRedirect()->assertSessionHasErrors('item');
        $this->assertSame('2.000', $item->fresh()->quantity);
        $this->assertReservation($item, $inventoryItem, '40.000');
    }

    public function test_configured_edit_supports_one_to_four_flavors_and_preserves_topping(): void
    {
        $f = $this->fixture();
        [$inventory] = $this->toppingInventory($f, 'Extra', '100.000');
        $topping = $this->topping($f, 'Extra', '5.00', $inventory, '1.000');
        $item = $this->add($f, [$f['a']], [$topping]);
        $session = $this->actingAs($f['owner'])->withSession(['active_company_id' => $f['company']->id, 'active_branch_id' => $f['branch']->id]);
        $keys = [];
        foreach (['a' => '80.00', 'b' => '85.00', 'c' => '87.00', 'd' => '90.00'] as $key => $expectedPrice) {
            $keys[] = $key;
            $session->put(route('orders.items.update', [$f['order']->ulid, $item->ulid]), [
                'sections' => array_map(fn ($flavor) => ['variant' => $f[$flavor]->ulid], $keys),
                'toppings' => [$topping->ulid], 'quantity' => '1', 'fulfillment_type' => OrderType::DineIn->value,
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($expectedPrice, $item->fresh()->unit_price);
            $this->assertCount(count($keys), $item->fresh()->sections);
            $this->assertSame($topping->id, $item->fresh()->modifiers->sole()->modifier_option_id);
        }
    }

    public function test_toppings_use_server_prices_and_allow_price_only_options(): void
    {
        $f = $this->fixture();
        $priceOnly = $this->topping($f, 'Aceitunas', '3.25');
        [$baconItem] = $this->toppingInventory($f, 'Tocino', '100.000');
        $bacon = $this->topping($f, 'Tocino', '5.00', $baconItem, '20.000');

        $one = $this->add($f, [$f['a']], [$priceOnly]);
        $this->assertSame('78.25', $one->unit_price);
        $this->assertNull($one->modifiers->first()->inventory_item_id);
        $this->assertDatabaseMissing('inventory_reservations', [
            'order_item_id' => $one->id,
            'inventory_item_id' => $baconItem->id,
        ]);

        $many = $this->add($f, [$f['b']], [$priceOnly, $bacon]);
        $this->assertSame('88.25', $many->unit_price);
        $this->assertCount(2, $many->modifiers);
        $this->assertReservation($many, $baconItem, '20.000');
    }

    public function test_size_rule_overrides_general_price_and_quantity_and_snapshot_is_historical(): void
    {
        $f = $this->fixture();
        [$item] = $this->toppingInventory($f, 'Champiñones', '100.000');
        $topping = $this->topping($f, 'Champiñones', '4.00', $item, '10.000', [
            ['size_key' => 'familiar', 'price_delta' => '6.50', 'quantity' => '30.000'],
        ]);

        $orderItem = $this->add($f, [$f['a']], [$topping]);
        $snapshot = $orderItem->configuration_snapshot['modifiers'][0];
        $this->assertSame('81.50', $orderItem->unit_price);
        $this->assertReservation($orderItem, $item, '30.000');
        $this->assertSame('Champiñones', $snapshot['name']);
        $this->assertSame('6.50', $snapshot['price_delta']);
        $this->assertSame('30.000', $snapshot['quantity']);
        $this->assertSame('familiar', $snapshot['size_key']);
        $this->assertSame('size_rule', $snapshot['price_source']);

        $topping->update(['name' => 'Champiñones premium', 'price_delta' => '20.00', 'quantity' => '50.000']);
        $topping->sizeRules()->first()->update(['price_delta' => '25.00', 'quantity' => '60.000']);
        $orderItem->refresh();
        $this->assertSame('81.50', $orderItem->unit_price);
        $this->assertSame('Champiñones', $orderItem->modifiers->first()->name_snapshot);
        $this->assertSame('6.50', $orderItem->modifiers->first()->price_delta_snapshot);
        $this->assertSame('30.000', $orderItem->modifiers->first()->quantity_snapshot);
        $this->assertSame($snapshot, $orderItem->configuration_snapshot['modifiers'][0]);
    }

    public function test_client_price_manipulation_is_ignored_and_server_recalculates(): void
    {
        $f = $this->fixture();
        [$inventory] = $this->toppingInventory($f, 'Extra queso', '100.000');
        $topping = $this->topping($f, 'Extra queso', '6.00', $inventory, '1.000');

        $session = $this->actingAs($f['owner'])->withSession([
            'active_company_id' => $f['company']->id,
            'active_branch_id' => $f['branch']->id,
        ]);
        $session->get(route('orders.show', $f['order']->ulid))
            ->assertOk()->assertSee('Toppings / extras')->assertSee('Extra queso')
            ->assertSee('data-pizza-topping', false)->assertSee('data-pizza-base-price', false);

        $session->post(route('orders.items.store', $f['order']->ulid), [
            'sections' => [['variant' => $f['a']->ulid]],
            'quantity' => '1.000',
            'fulfillment_type' => OrderType::DineIn->value,
            'toppings' => [$topping->ulid],
            'price_delta' => '0.01',
            'topping_prices' => [$topping->ulid => '0.01'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('81.00', $f['order']->items()->firstOrFail()->unit_price);
        $session->get(route('orders.show', $f['order']->ulid))
            ->assertOk()->assertSee('Modificar pizza')->assertSee('Extra queso');
    }

    public function test_pos_can_add_multiple_identical_configured_pizzas_in_one_line(): void
    {
        $f = $this->fixture();
        [$inventoryItem] = $this->toppingInventory($f, 'Tocino', '100.000');
        $topping = $this->topping($f, 'Tocino', '5.00', $inventoryItem, '20.000');
        $session = $this->actingAs($f['owner'])->withSession([
            'active_company_id' => $f['company']->id,
            'active_branch_id' => $f['branch']->id,
        ]);

        $session->get(route('orders.show', $f['order']->ulid))->assertOk()
            ->assertSee('data-pizza-composer', false)->assertSee('id="pizza-quantity"', false)
            ->assertSee('data-pizza-topping-search', false)
            ->assertSee('data-pizza-selected-toppings', false)->assertSee('data-pizza-flavors', false)
            ->assertSee('data-split="2"', false)->assertSee('data-split="3"', false)
            ->assertSee('data-split="4"', false)->assertSee('data-pizza-summary-quantity', false);
        $session->post(route('orders.items.store', $f['order']->ulid), [
            'sections' => [['variant' => $f['a']->ulid], ['variant' => $f['b']->ulid]],
            'quantity' => '3',
            'fulfillment_type' => OrderType::DineIn->value,
            'toppings' => [$topping->ulid],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, $f['order']->items()->count());
        $item = $f['order']->items()->firstOrFail();
        $this->assertSame('3.000', $item->quantity);
        $this->assertSame('85.00', $item->unit_price);
        $this->assertSame('255.00', $item->line_total);
        $this->assertReservation($item, $inventoryItem, '60.000');
    }

    public function test_one_two_and_five_configured_pizzas_keep_one_line_and_scale_reservations(): void
    {
        foreach ([1, 2, 5] as $quantity) {
            $f = $this->fixture();
            [$inventoryItem] = $this->toppingInventory($f, 'Tocino', '100.000');
            $topping = $this->topping($f, 'Tocino', '5.00', $inventoryItem, '20.000');
            $this->actingAs($f['owner'])->withSession([
                'active_company_id' => $f['company']->id,
                'active_branch_id' => $f['branch']->id,
            ])->post(route('orders.items.store', $f['order']->ulid), [
                'sections' => [['variant' => $f['a']->ulid], ['variant' => $f['b']->ulid]],
                'quantity' => (string) $quantity,
                'fulfillment_type' => OrderType::DineIn->value,
                'toppings' => [$topping->ulid],
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame(1, $f['order']->items()->count());
            $item = $f['order']->items()->firstOrFail();
            $this->assertSame(number_format(85 * $quantity, 2, '.', ''), $item->line_total);
            $this->assertReservation($item, $inventoryItem, number_format(20 * $quantity, 3, '.', ''));
        }
    }

    public function test_draft_edit_can_select_and_remove_topping_without_leaving_reserved_stock(): void
    {
        $f = $this->fixture();
        [$inventoryItem] = $this->toppingInventory($f, 'Jamón', '100.000');
        $topping = $this->topping($f, 'Jamón', '5.00', $inventoryItem, '15.000');
        $item = $this->add($f, [$f['a']]);

        $selected = app(UpdateConfiguredPizzaAction::class)->execute(
            $item,
            $this->sections([$f['a']]),
            '1.000',
            $f['owner'],
            OrderType::DineIn,
            toppings: [$topping],
        );
        $this->assertSame('80.00', $selected->unit_price);
        $this->assertReservation($selected, $inventoryItem, '15.000');

        $removed = app(UpdateConfiguredPizzaAction::class)->execute(
            $selected,
            $this->sections([$f['a']]),
            '1.000',
            $f['owner'],
            OrderType::DineIn,
            toppings: [],
        );
        $this->assertSame('75.00', $removed->unit_price);
        $this->assertTrue($removed->modifiers->isEmpty());
        $this->assertDatabaseMissing('inventory_reservations', [
            'order_item_id' => $item->id,
            'inventory_item_id' => $inventoryItem->id,
            'status' => InventoryReservationStatus::Reserved->value,
        ]);
    }

    public function test_topping_applies_once_to_two_and_four_flavor_pizzas(): void
    {
        $f = $this->fixture();
        [$inventoryItem] = $this->toppingInventory($f, 'Tocino', '100.000');
        $topping = $this->topping($f, 'Tocino', '5.00', $inventoryItem, '20.000');

        $two = $this->add($f, [$f['a'], $f['b']], [$topping]);
        $four = $this->add($f, [$f['a'], $f['b'], $f['c'], $f['d']], [$topping]);

        $this->assertSame('85.00', $two->unit_price);
        $this->assertSame('90.00', $four->unit_price);
        $this->assertReservation($two, $inventoryItem, '20.000');
        $this->assertReservation($four, $inventoryItem, '20.000');
        $this->assertNull($two->modifiers->first()->order_item_section_id);
        $this->assertNull($four->modifiers->first()->order_item_section_id);
    }

    public function test_insufficient_or_expired_topping_stock_rejects_atomically(): void
    {
        $f = $this->fixture();
        [$scarceItem] = $this->toppingInventory($f, 'Escaso', '5.000');
        $scarce = $this->topping($f, 'Escaso', '2.00', $scarceItem, '10.000');

        try {
            $this->add($f, [$f['a']], [$scarce]);
            $this->fail('El topping sin stock suficiente debía rechazarse.');
        } catch (InsufficientStockException $exception) {
            $this->assertStringContainsString('Escaso', $exception->getMessage());
        }
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);

        [$expiredItem] = $this->toppingInventory($f, 'Vencido', '20.000', now()->subDay());
        $expired = $this->topping($f, 'Vencido', '2.00', $expiredItem, '10.000');
        try {
            $this->add($f, [$f['a']], [$expired]);
            $this->fail('El lote vencido no debía estar disponible.');
        } catch (InsufficientStockException $exception) {
            $this->assertStringContainsString('Vencido', $exception->getMessage());
        }
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
    }

    public function test_reservation_consumption_fefo_and_repeated_start_do_not_double_consume(): void
    {
        $f = $this->fixture();
        [$inventoryItem] = $this->toppingInventory($f, 'Pepperoni', '6.000', now()->addDays(2));
        $this->stock($f, $inventoryItem, '10.000', now()->addDays(10));
        $topping = $this->topping($f, 'Pepperoni', '5.00', $inventoryItem, '8.000');
        $item = $this->add($f, [$f['a']], [$topping]);
        $this->assertReservation($item, $inventoryItem, '8.000');

        app(DispatchOrderToKitchenAction::class)->execute($f['order'], $f['owner']);
        app(StartKitchenItemAction::class)->execute($item->refresh(), $f['owner']);
        app(StartKitchenItemAction::class)->execute($item->refresh(), $f['owner']);

        $movement = InventoryMovement::query()->where('inventory_item_id', $inventoryItem->id)
            ->where('type', InventoryMovementType::OrderConsumption)->firstOrFail();
        $batches = InventoryBatch::query()->where('inventory_item_id', $inventoryItem->id)
            ->orderBy('expires_at')->get();
        $this->assertSame('0.000', $batches[0]->quantity_remaining);
        $this->assertSame('8.000', $batches[1]->quantity_remaining);
        $this->assertSame($batches[0]->id, $movement->metadata['batch_allocations'][0]['batch_id']);
        $this->assertSame(1, InventoryMovement::query()->where('inventory_item_id', $inventoryItem->id)
            ->where('type', InventoryMovementType::OrderConsumption)->count());
        $this->assertSame(InventoryReservationStatus::Consumed, $item->reservations()
            ->where('inventory_item_id', $inventoryItem->id)->firstOrFail()->status);
    }

    public function test_cancellation_releases_reserved_topping_and_preserves_already_consumed_topping(): void
    {
        $f = $this->fixture(TableChargeMode::PerBatch);
        [$inventoryItem] = $this->toppingInventory($f, 'Queso extra', '100.000');
        $topping = $this->topping($f, 'Queso extra', '5.00', $inventoryItem, '12.000');
        $sent = $this->add($f, [$f['a']], [$topping]);
        app(DispatchOrderToKitchenAction::class)->execute($f['order'], $f['owner']);
        app(CancelOrderItemAction::class)->execute($sent->refresh(), $f['owner'], 'Cliente cambió de opinión');
        $this->assertSame(InventoryReservationStatus::Released, $sent->reservations()
            ->where('inventory_item_id', $inventoryItem->id)->firstOrFail()->status);
        $this->assertDatabaseMissing('inventory_movements', [
            'inventory_item_id' => $inventoryItem->id,
            'type' => InventoryMovementType::OrderConsumption->value,
        ]);

        $secondOrder = $this->kitchenTableOrder($f['company'], $f['branch'], $f['owner'], TableChargeMode::AtEnd);
        $f['order'] = $secondOrder;
        $preparing = $this->add($f, [$f['a']], [$topping]);
        app(DispatchOrderToKitchenAction::class)->execute($secondOrder, $f['owner']);
        app(StartKitchenItemAction::class)->execute($preparing->refresh(), $f['owner']);
        app(CancelOrderItemAction::class)->execute($preparing->refresh(), $f['owner'], 'Error confirmado');
        $this->assertSame(OrderItemStatus::Cancelled, $preparing->refresh()->status);
        $this->assertSame(InventoryReservationStatus::Consumed, $preparing->reservations()
            ->where('inventory_item_id', $inventoryItem->id)->firstOrFail()->status);
        $this->assertSame(1, InventoryMovement::query()->where('inventory_item_id', $inventoryItem->id)
            ->where('type', InventoryMovementType::OrderConsumption)->count());
    }

    public function test_inactive_and_foreign_toppings_are_hidden_and_rejected(): void
    {
        $f = $this->fixture();
        $active = $this->topping($f, 'Activo', '2.00');
        $inactive = $this->topping($f, 'Inactivo', '3.00');
        $inactive->update(['is_active' => false]);

        $catalog = app(OrderPosCatalogService::class)->forOrderScreen($f['company'], $f['branch']);
        $this->assertSame([$active->id], $catalog['toppingOptions']->pluck('id')->all());
        $this->expectException(DomainException::class);
        $this->add($f, [$f['a']], [$inactive]);
    }

    public function test_topping_from_another_company_is_rejected(): void
    {
        $f = $this->fixture();
        $otherCompany = Company::factory()->create();
        $foreign = app(SaveToppingAction::class)->execute($otherCompany, [
            'name' => 'Ajeno', 'description' => null, 'price_delta' => '9.00',
            'inventory_item_ulid' => null, 'default_quantity' => null,
            'sort_order' => 0, 'is_active' => true, 'size_rules' => [],
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no está disponible');
        $this->add($f, [$f['a']], [$foreign]);
    }

    public function test_pos_catalog_handles_null_zero_and_positive_topping_quantities_and_opens_pos_and_internal_consumptions(): void
    {
        $f = $this->fixture();
        [$inventoryItem] = $this->toppingInventory($f, 'Queso catálogo', '110.000');

        $modifier = \App\Models\ProductModifier::query()->create([
            'company_id' => $f['company']->id,
            'purpose' => \App\Enums\ProductModifierPurpose::ToppingCatalog,
            'name' => 'Toppings cantidades',
            'is_active' => true,
        ]);

        $nullQty = ModifierOption::query()->create([
            'company_id' => $f['company']->id,
            'product_modifier_id' => $modifier->id,
            'name' => 'Topping cantidad null',
            'type' => \App\Enums\ModifierOptionType::Add,
            'price_delta' => '5.00',
            'inventory_item_id' => $inventoryItem->id,
            'unit_id' => $inventoryItem->unit_id,
            'quantity' => null,
            'is_active' => true,
        ]);
        $zeroQty = ModifierOption::query()->create([
            'company_id' => $f['company']->id,
            'product_modifier_id' => $modifier->id,
            'name' => 'Topping cantidad cero',
            'type' => \App\Enums\ModifierOptionType::Add,
            'price_delta' => '5.00',
            'inventory_item_id' => $inventoryItem->id,
            'unit_id' => $inventoryItem->unit_id,
            'quantity' => '0.000',
            'is_active' => true,
        ]);
        $positiveQty = ModifierOption::query()->create([
            'company_id' => $f['company']->id,
            'product_modifier_id' => $modifier->id,
            'name' => 'Topping cantidad positiva',
            'type' => \App\Enums\ModifierOptionType::Add,
            'price_delta' => '5.00',
            'inventory_item_id' => $inventoryItem->id,
            'unit_id' => $inventoryItem->unit_id,
            'quantity' => '25.000',
            'is_active' => true,
        ]);

        $catalog = app(OrderPosCatalogService::class)->forOrderScreen($f['company'], $f['branch']);
        $byId = $catalog['toppingOptions']->keyBy('id');

        $this->assertSame('0.000', $byId[$nullQty->id]->getAttribute('standalone_availability'));
        $this->assertSame('0.000', $byId[$zeroQty->id]->getAttribute('standalone_availability'));
        $this->assertSame('4.000', $byId[$positiveQty->id]->getAttribute('standalone_availability'));

        $session = [
            'active_company_id' => $f['company']->id,
            'active_branch_id' => $f['branch']->id,
        ];
        $this->actingAs($f['owner'])->withSession($session)
            ->get(route('orders.show', $f['order']->ulid))
            ->assertOk();
        $this->actingAs($f['owner'])->withSession($session)
            ->get(route('internal-consumptions.create'))
            ->assertOk();
    }

    private function kitchenTableOrder(Company $company, Branch $branch, User $owner, TableChargeMode $chargeMode = TableChargeMode::AtEnd)
    {
        $table = RestaurantTable::factory()->for($branch)->create(['company_id' => $company->id]);

        return app(OpenTableOrderAction::class)->execute($company, $branch, $table, $owner, null, $chargeMode);
    }

    /** @return array<string, mixed> */
    private function fixture(TableChargeMode $chargeMode = TableChargeMode::AtEnd): array
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->create(['role' => MembershipRole::Owner]);
        $grams = Unit::factory()->for($company)->create(['name' => 'Gramo', 'symbol' => 'g', 'type' => UnitType::Weight]);
        [$base, $baseItem] = $this->ingredient($company, $grams, 'Masa');
        $this->stock(compact('company', 'branch', 'owner'), $baseItem, '5000.000');

        $variants = [];
        foreach ([['a', 'Sabor A', '75.00'], ['b', 'Sabor B', '80.00'], ['c', 'Sabor C', '82.00'], ['d', 'Sabor D', '85.00']] as [$key, $name, $price]) {
            [$flavor, $flavorItem] = $this->ingredient($company, $grams, 'Ingrediente '.$name);
            $this->stock(compact('company', 'branch', 'owner'), $flavorItem, '1000.000');
            $variants[$key] = $this->flavor($company, $name, $price, $base, $flavor);
        }
        $order = $this->kitchenTableOrder($company, $branch, $owner, $chargeMode);

        return compact('company', 'branch', 'owner', 'grams', 'order') + $variants;
    }

    private function flavor(Company $company, string $name, string $price, Ingredient $base, Ingredient $flavor): ProductVariant
    {
        $product = Product::factory()->for($company)->create(['name' => $name, 'type' => ProductType::Pizza]);
        $variant = ProductVariant::factory()->for($company)->for($product)->create([
            'name' => 'Familiar', 'size_key' => 'familiar', 'price' => $price,
        ]);
        app(UpdateRecipeAction::class)->execute($company, $variant, [
            ['ingredient_id' => $base->id, 'component_type' => 'base', 'quantity' => '100.000'],
            ['ingredient_id' => $flavor->id, 'component_type' => 'topping', 'quantity' => '10.000'],
        ], 'Receta '.$name);

        return $variant;
    }

    private function ingredient(Company $company, Unit $unit, string $name): array
    {
        $ingredient = Ingredient::factory()->for($company)->for($unit)->create(['name' => $name]);
        $item = InventoryItem::query()->create([
            'company_id' => $company->id, 'unit_id' => $unit->id, 'ingredient_id' => $ingredient->id,
            'product_variant_id' => null, 'name' => $name, 'is_active' => true,
        ]);

        return [$ingredient, $item];
    }

    private function toppingInventory(array $f, string $name, string $quantity, $expiresAt = null): array
    {
        [$ingredient, $item] = $this->ingredient($f['company'], $f['grams'], $name);
        $this->stock($f, $item, $quantity, $expiresAt);

        return [$item, $ingredient];
    }

    private function stock(array $f, InventoryItem $item, string $quantity, $expiresAt = null): void
    {
        app(ApplyInventoryMovementAction::class)->execute(
            $f['company'], $f['branch'], $item, InventoryMovementType::AdjustmentIn,
            $quantity, '1.000000', $f['owner'], reason: 'Stock prueba',
            batch: ['expires_at' => $expiresAt],
        );
    }

    private function topping(array $f, string $name, string $price, ?InventoryItem $item = null, ?string $quantity = null, array $sizeRules = []): ModifierOption
    {
        return app(SaveToppingAction::class)->execute($f['company'], [
            'name' => $name, 'description' => null, 'price_delta' => $price,
            'inventory_item_ulid' => $item?->ulid, 'default_quantity' => $quantity,
            'sort_order' => 0, 'is_active' => true, 'size_rules' => $sizeRules,
        ]);
    }

    private function add(array $f, array $variants, array $toppings = [])
    {
        return app(AddConfiguredPizzaAction::class)->execute(
            $f['order'], $this->sections($variants), '1.000', $f['owner'], OrderType::DineIn,
            toppings: $toppings,
        );
    }

    private function sections(array $variants): array
    {
        return array_map(fn (ProductVariant $variant): array => ['product_variant' => $variant], $variants);
    }

    private function assertReservation($item, InventoryItem $inventoryItem, string $quantity): void
    {
        $this->assertSame($quantity, InventoryReservation::query()
            ->where('order_item_id', $item->id)->where('inventory_item_id', $inventoryItem->id)
            ->where('status', InventoryReservationStatus::Reserved->value)->value('quantity'));
    }
}

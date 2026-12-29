<?php

namespace Tests\Feature;

use App\Actions\AddConfiguredPizzaAction;
use App\Actions\AddOrderItemAction;
use App\Actions\ApplyInventoryMovementAction;
use App\Actions\CancelInternalConsumptionAction;
use App\Actions\CreateInternalConsumptionAction;
use App\Actions\CreateTakeawayOrderAction;
use App\Actions\UpdateRecipeAction;
use App\Enums\InternalConsumptionReason;
use App\Enums\InventoryMovementType;
use App\Enums\MembershipRole;
use App\Enums\ModifierOptionType;
use App\Enums\OrderType;
use App\Enums\Permission;
use App\Enums\PrintAttemptStatus;
use App\Enums\PrinterPurpose;
use App\Enums\ProductModifierPurpose;
use App\Enums\ProductType;
use App\Enums\UnitType;
use App\Exceptions\InsufficientStockException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\InternalConsumption;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Membership;
use App\Models\MembershipPermissionOverride;
use App\Models\ModifierOption;
use App\Models\ModifierOptionSizeRule;
use App\Models\PackagingRule;
use App\Models\PrintAgent;
use App\Models\PrinterSetting;
use App\Models\Product;
use App\Models\ProductModifier;
use App\Models\ProductVariant;
use App\Models\Unit;
use App\Models\User;
use App\Printing\Renderers\InternalConsumptionCommandRenderer;
use App\Services\InternalConsumptionReportService;
use App\Services\OnlinePizzaConfiguration;
use App\Services\PizzaCompositionService;
use App\Services\PrintAgentQueueService;
use App\Services\ThermalPrintingService;
use App\Support\UiFormatter;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class InternalConsumptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmation_and_inventory_movements_share_the_same_instant_near_local_midnight(): void
    {
        $instant = CarbonImmutable::parse('2026-10-11 00:05:00', 'America/La_Paz')->utc();
        $this->travelTo($instant);
        $f = $this->fixture();

        $consumption = $this->create($f, [$this->pizza([$f['a']])])->fresh(['components.movement']);

        $this->assertTrue(
            $consumption->confirmed_at->equalTo($instant),
            "confirmed_at esperado {$instant->toIso8601String()}, recibido {$consumption->confirmed_at->toIso8601String()}",
        );
        $this->assertTrue(
            $consumption->created_at->equalTo($instant),
            "created_at esperado {$instant->toIso8601String()}, recibido {$consumption->created_at->toIso8601String()}",
        );
        $this->assertSame('11/10/2026 00:05', UiFormatter::date($consumption->confirmed_at, true));
        $consumption->forceFill(['notes' => 'Actualización posterior'])->save();
        $this->assertTrue($consumption->fresh()->confirmed_at->equalTo($instant));
        foreach ($consumption->components as $component) {
            $this->assertTrue($component->movement->occurred_at->equalTo($instant));
            $this->assertTrue($component->movement->created_at->equalTo($instant));
            $this->assertTrue($component->movement->occurred_at->equalTo($consumption->confirmed_at));
        }
    }

    public function test_all_zero_inventory_costs_are_reported_as_unknown_instead_of_partial_zero(): void
    {
        $f = $this->fixture(unitCost: '0.000000');

        $consumption = $this->create($f, [$this->pizza([$f['a']])]);

        $this->assertSame('unknown', $consumption->cost_status);
        $this->assertSame('0.000000', $consumption->total_cost);
        $this->assertTrue($consumption->components->every(fn ($component): bool => $component->cost_status === 'unknown'));
        $consumption->forceFill(['cost_status' => 'partial'])->save();
        $this->assertSame('unknown', $consumption->fresh('components')->effectiveCostStatus());
        $this->actingAs($f['owner'])->withSession(['active_company_id' => $f['company']->id, 'active_branch_id' => $f['branch']->id])
            ->get(route('internal-consumptions.show', $consumption->ulid))
            ->assertOk()
            ->assertSee('Costo histórico:')
            ->assertSee('Desconocido')
            ->assertDontSee('Bs 0,00');
    }

    public function test_complete_and_fused_pizzas_consume_real_recipe_extras_removals_packaging_and_quantity(): void
    {
        $f = $this->fixture();
        $extra = $this->modifier($f, 'Extra queso', ModifierOptionType::Add, $f['cheeseItem'], '50.000');
        $remove = $this->modifier($f, 'Sin A', ModifierOptionType::Remove, $f['aItem']);
        PackagingRule::query()->create(['company_id' => $f['company']->id, 'size_key' => 'familiar', 'fulfillment_type' => OrderType::Takeaway, 'inventory_item_id' => $f['boxItem']->id, 'quantity' => '1.000']);

        $consumption = $this->create($f, [
            $this->pizza([$f['a']], '2', OrderType::Takeaway, [['option' => $extra->ulid]], []),
            $this->pizza([$f['a'], $f['b']], '1', OrderType::DineIn, [['option' => $remove->ulid]], []),
        ]);

        $this->assertCount(2, $consumption->items);
        $this->assertDatabaseHas('inventory_movements', ['type' => 'internal_consumption', 'inventory_item_id' => $f['baseItem']->id, 'quantity' => 900]);
        $this->assertDatabaseHas('inventory_movements', ['type' => 'internal_consumption', 'inventory_item_id' => $f['boxItem']->id, 'quantity' => 2]);
        $this->assertSame('familiar', $consumption->items->first()->configuration_snapshot['size_key']);
        $this->assertSame('known', $consumption->cost_status);
        $this->assertSame('5304.000000', $consumption->total_cost);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('print_attempts', 0);
        $session = ['active_company_id' => $f['company']->id, 'active_branch_id' => $f['branch']->id];
        $this->actingAs($f['owner'])->withSession($session)->get(route('internal-consumptions.index'))->assertOk()->assertSee($consumption->code);
        $this->actingAs($f['owner'])->withSession($session)->get(route('internal-consumptions.show', $consumption->ulid))->assertOk()->assertSee('Ingredientes y movimientos');
    }

    public function test_historical_snapshot_and_cost_survive_catalog_and_recipe_changes(): void
    {
        $f = $this->fixture();
        $consumption = $this->create($f, [$this->pizza([$f['a']])]);
        $cost = $consumption->total_cost;
        $snapshot = $consumption->items->first()->configuration_snapshot;

        $f['a']->product->update(['name' => 'Nombre nuevo']);
        app(UpdateRecipeAction::class)->execute($f['company'], $f['a'], [
            ['ingredient_id' => $f['base']->id, 'component_type' => 'base', 'quantity' => '100.000'],
            ['ingredient_id' => $f['cheese']->id, 'component_type' => 'base', 'quantity' => '10.000'],
        ], 'Receta cambiada');

        $this->assertSame($cost, $consumption->fresh()->total_cost);
        $this->assertSame($snapshot, $consumption->items->first()->fresh()->configuration_snapshot);
        $this->assertSame('Sabor A', $snapshot['sections'][0]['product']);
    }

    public function test_topping_catalog_uses_size_quantity_and_is_snapshotted(): void
    {
        $f = $this->fixture();
        $modifier = ProductModifier::query()->create([
            'company_id' => $f['company']->id,
            'purpose' => ProductModifierPurpose::ToppingCatalog,
            'name' => 'Toppings',
            'is_active' => true,
        ]);
        $topping = ModifierOption::query()->create([
            'company_id' => $f['company']->id,
            'product_modifier_id' => $modifier->id,
            'name' => 'Queso especial',
            'type' => ModifierOptionType::Add,
            'price_delta' => '5.00',
            'inventory_item_id' => $f['cheeseItem']->id,
            'unit_id' => $f['cheeseItem']->unit_id,
            'is_active' => true,
        ]);
        ModifierOptionSizeRule::query()->create([
            'company_id' => $f['company']->id,
            'modifier_option_id' => $topping->id,
            'size_key' => 'familiar',
            'quantity' => '75.000',
            'price_delta' => '8.00',
        ]);

        $consumption = $this->create($f, [$this->pizza([$f['a']], toppings: [$topping->ulid])]);
        $item = $consumption->items->first();

        $this->assertDatabaseHas('internal_consumption_components', [
            'internal_consumption_item_id' => $item->id,
            'inventory_item_id' => $f['cheeseItem']->id,
            'quantity' => 375,
        ]);
        $this->assertSame('Queso especial', $item->configuration_snapshot['modifiers'][0]['name']);
        $this->assertSame('75.000', $item->configuration_snapshot['modifiers'][0]['quantity']);
    }

    public function test_separate_monthly_report_groups_only_confirmed_internal_costs(): void
    {
        $f = $this->fixture();
        $marketing = $this->create($f, [$this->pizza([$f['a']])]);
        app(CreateInternalConsumptionAction::class)->execute(
            $f['company'], $f['branch'], $f['owner'], InternalConsumptionReason::Tasting,
            null, (string) Str::ulid(), [$this->pizza([$f['b']], '2')],
        );
        app(CancelInternalConsumptionAction::class)->execute($marketing, $f['owner'], 'No se utilizó', true);

        $report = collect(app(InternalConsumptionReportService::class)->monthly($f['company'], $f['branch']));

        $this->assertSame('0.000', $report->firstWhere('reason', InternalConsumptionReason::Marketing)['pizzas']);
        $this->assertSame('2.000', $report->firstWhere('reason', InternalConsumptionReason::Tasting)['pizzas']);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_insufficient_stock_rolls_back_everything(): void
    {
        $f = $this->fixture('100.000');
        try {
            $this->create($f, [$this->pizza([$f['a']])]);
            $this->fail('El consumo debió rechazarse.');
        } catch (InsufficientStockException) {
            $this->assertDatabaseCount('internal_consumptions', 0);
            $this->assertDatabaseMissing('inventory_movements', ['type' => 'internal_consumption']);
        }
    }

    public function test_same_idempotency_key_never_consumes_twice(): void
    {
        $f = $this->fixture();
        $key = (string) Str::ulid();
        $first = $this->create($f, [$this->pizza([$f['a']])], $key);
        $second = $this->create($f, [$this->pizza([$f['a']])], $key);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, InternalConsumption::query()->count());
        $this->assertSame(3, InventoryMovement::query()->where('type', InventoryMovementType::InternalConsumption)->count());
    }

    public function test_commercial_reservations_reduce_availability_for_internal_consumption(): void
    {
        $f = $this->fixture('800.000');
        $order = app(CreateTakeawayOrderAction::class)->execute($f['company'], $f['branch'], $f['owner']);
        app(AddConfiguredPizzaAction::class)->execute(
            $order,
            [['variant' => $f['a']->ulid]],
            '1.000',
            $f['owner'],
            OrderType::DineIn,
        );
        $physicalBefore = $f['baseItem']->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity');

        try {
            $this->create($f, [$this->pizza([$f['a']])]);
            $this->fail('El consumo interno no debe utilizar stock reservado para un pedido.');
        } catch (InsufficientStockException) {
            $this->assertSame($physicalBefore, $f['baseItem']->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
            $this->assertDatabaseMissing('inventory_movements', ['type' => InventoryMovementType::InternalConsumption->value]);
            $this->assertDatabaseCount('internal_consumptions', 0);
        }
    }

    public function test_cancellation_creates_reversals_and_duplicate_is_rejected(): void
    {
        $f = $this->fixture();
        $consumption = $this->create($f, [$this->pizza([$f['a']])]);
        $before = $f['baseItem']->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity');
        $cancelledAt = CarbonImmutable::parse('2026-10-11 00:10:00', 'America/La_Paz')->utc();
        $this->travelTo($cancelledAt);

        app(CancelInternalConsumptionAction::class)->execute($consumption, $f['owner'], 'Grabación cancelada', true);

        $this->assertSame('cancelled', $consumption->fresh()->status->value);
        $cancellation = $consumption->fresh('cancellation')->cancellation;
        $this->assertTrue($cancellation->cancelled_at->equalTo($cancelledAt));
        $cancellation->forceFill(['reason' => 'Corrección de texto'])->save();
        $this->assertTrue($cancellation->fresh()->cancelled_at->equalTo($cancelledAt));
        $this->assertSame('5000.000', $f['baseItem']->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
        $this->assertNotSame($before, '5000.000');
        $this->assertSame(3, InventoryMovement::query()->where('type', InventoryMovementType::Reversal)->count());
        $this->expectException(DomainException::class);
        app(CancelInternalConsumptionAction::class)->execute($consumption->fresh(), $f['owner'], 'Segundo intento', true);
    }

    public function test_cancellation_requires_backend_declaration_and_accepts_a_valid_confirmation(): void
    {
        $f = $this->fixture();
        $consumption = $this->create($f, [$this->pizza([$f['a']])]);
        $session = ['active_company_id' => $f['company']->id, 'active_branch_id' => $f['branch']->id];

        $this->actingAs($f['owner'])->withSession($session)
            ->from(route('internal-consumptions.show', $consumption->ulid))
            ->post(route('internal-consumptions.cancel', $consumption->ulid), [
                'reason' => 'No se preparará',
            ])
            ->assertRedirect(route('internal-consumptions.show', $consumption->ulid))
            ->assertSessionHasErrors('confirm_not_prepared');

        $this->assertSame('confirmed', $consumption->fresh()->status->value);
        $this->assertDatabaseCount('internal_consumption_cancellations', 0);
        $this->assertDatabaseMissing('inventory_movements', ['type' => InventoryMovementType::Reversal->value]);

        $this->actingAs($f['owner'])->withSession($session)
            ->post(route('internal-consumptions.cancel', $consumption->ulid), [
                'reason' => 'No se preparará',
                'confirm_not_prepared' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $consumption->fresh()->status->value);
        $this->assertSame('5000.000', $f['baseItem']->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
    }

    public function test_cancellation_action_rejects_a_false_declaration_without_side_effects(): void
    {
        $f = $this->fixture();
        $consumption = $this->create($f, [$this->pizza([$f['a']])]);

        try {
            app(CancelInternalConsumptionAction::class)->execute($consumption, $f['owner'], 'No fue preparada', false);
            $this->fail('La Action debió exigir la declaración de no preparación.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Debes confirmar', $exception->getMessage());
        }

        $this->assertSame('confirmed', $consumption->fresh()->status->value);
        $this->assertDatabaseCount('internal_consumption_cancellations', 0);
        $this->assertDatabaseMissing('inventory_movements', ['type' => InventoryMovementType::Reversal->value]);
    }

    public function test_cancellation_invalidates_pending_retryable_and_claimed_internal_prints_but_preserves_printed_history(): void
    {
        $f = $this->fixture();
        $setting = PrinterSetting::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'purpose' => PrinterPurpose::Kitchen,
            'windows_printer_name' => 'Cocina',
            'is_active' => true,
            'auto_print' => false,
            'copies' => 1,
            'paper_width_mm' => 80,
        ]);
        $consumption = $this->create($f, [$this->pizza([$f['a']])]);
        $printing = app(ThermalPrintingService::class);
        $pending = $printing->internalConsumption($consumption, $f['owner'], 'pending');
        $retryable = $printing->internalConsumption($consumption, $f['owner'], 'retryable');
        $retryable->update([
            'status' => PrintAttemptStatus::Failed,
            'available_at' => now(),
            'error_message' => 'Sin papel',
        ]);
        $claimed = $printing->internalConsumption($consumption, $f['owner'], 'claimed');
        $claimed->update([
            'status' => PrintAttemptStatus::Claimed,
            'claimed_at' => now(),
            'claim_expires_at' => now()->addMinutes(2),
            'claim_token_hash' => hash('sha256', 'claim'),
        ]);
        $printed = $printing->internalConsumption($consumption, $f['owner'], 'printed');
        $printed->update([
            'status' => PrintAttemptStatus::Printed,
            'available_at' => null,
            'printed_at' => now(),
        ]);
        $agent = PrintAgent::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'name' => 'Agente cocina',
            'token_hash' => hash('sha256', 'test-agent-token'),
            'is_active' => true,
        ]);

        app(CancelInternalConsumptionAction::class)->execute($consumption, $f['owner'], 'No fue preparada', true);

        $this->assertSame(PrintAttemptStatus::Failed, $pending->fresh()->status);
        $this->assertNull($pending->fresh()->available_at);
        $this->assertStringContainsString('Invalidada', (string) $pending->fresh()->error_message);
        $this->assertSame(PrintAttemptStatus::Failed, $retryable->fresh()->status);
        $this->assertNull($retryable->fresh()->available_at);
        $this->assertSame(PrintAttemptStatus::Failed, $claimed->fresh()->status);
        $this->assertNull($claimed->fresh()->available_at);
        $this->assertNotNull($claimed->fresh()->claim_token_hash);
        $this->assertSame(PrintAttemptStatus::Printed, $printed->fresh()->status);
        $this->assertNotNull($printed->fresh()->printed_at);
        $this->assertDatabaseCount('print_attempts', 4);
        $this->assertNull(app(PrintAgentQueueService::class)->claim($agent));
        $this->assertSame($setting->id, $pending->fresh()->printer_setting_id);
    }

    public function test_cancelled_claimed_command_cannot_be_reclaimed_after_its_claim_expires(): void
    {
        $f = $this->fixture();
        PrinterSetting::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'purpose' => PrinterPurpose::Kitchen,
            'windows_printer_name' => 'Cocina',
            'is_active' => true,
            'auto_print' => false,
            'copies' => 1,
            'paper_width_mm' => 80,
        ]);
        $agent = PrintAgent::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'name' => 'Agente cocina',
            'token_hash' => hash('sha256', 'test-agent-token'),
            'is_active' => true,
        ]);
        $consumption = $this->create($f, [$this->pizza([$f['a']])]);
        app(ThermalPrintingService::class)->internalConsumption($consumption, $f['owner'], 'claimed-before-cancel');
        $queue = app(PrintAgentQueueService::class);
        $claim = $queue->claim($agent);

        $this->assertNotNull($claim);
        $this->assertSame(PrintAttemptStatus::Claimed, $claim['job']->status);

        app(CancelInternalConsumptionAction::class)->execute($consumption, $f['owner'], 'No fue preparada', true);
        $invalidated = $claim['job']->fresh();

        $this->assertSame(PrintAttemptStatus::Failed, $invalidated->status);
        $this->assertNull($invalidated->available_at);
        $this->assertNotNull($invalidated->claim_expires_at);
        $this->assertNotNull($invalidated->claim_token_hash);

        $this->travel(3)->minutes();

        $this->assertNull($queue->claim($agent));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('ya no pertenece a este claim');
        $queue->printed($agent, $invalidated->ulid, $claim['claim_token']);
    }

    public function test_printing_is_manual_idempotent_and_marks_reprints(): void
    {
        $f = $this->fixture();
        PrinterSetting::query()->create(['company_id' => $f['company']->id, 'branch_id' => $f['branch']->id, 'purpose' => PrinterPurpose::Kitchen, 'windows_printer_name' => 'Cocina', 'is_active' => true, 'auto_print' => true, 'copies' => 1, 'paper_width_mm' => 80]);
        $consumption = $this->create($f, [$this->pizza([$f['a']], notes: 'Sin cortar')]);
        $this->assertDatabaseCount('print_attempts', 0);

        $service = app(ThermalPrintingService::class);
        $first = $service->internalConsumption($consumption, $f['owner'], 'internal:original');
        $same = $service->internalConsumption($consumption, $f['owner'], 'internal:original');
        $reprint = $service->internalConsumption($consumption, $f['owner'], 'internal:reprint:1');
        $text = app(InternalConsumptionCommandRenderer::class)->render($consumption, false)->plainText;
        $stockBeforeFailure = $f['baseItem']->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity');
        $movementCountBeforeFailure = InventoryMovement::query()->count();
        $agent = PrintAgent::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'name' => 'Agente cocina',
            'token_hash' => hash('sha256', 'test-agent-token'),
            'is_active' => true,
        ]);
        $claim = app(PrintAgentQueueService::class)->claim($agent);
        $failed = app(PrintAgentQueueService::class)->failed(
            $agent,
            $claim['job']->ulid,
            $claim['claim_token'],
            'Impresora sin papel',
        );

        $this->assertSame($first->id, $same->id);
        $this->assertFalse($first->is_reprint);
        $this->assertTrue($reprint->is_reprint);
        $this->assertSame($consumption->id, $claim['job']->internal_consumption_id);
        $this->assertSame('failed', $failed->status->value);
        $this->assertSame($stockBeforeFailure, $f['baseItem']->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
        $this->assertSame($movementCountBeforeFailure, InventoryMovement::query()->count());
        $this->assertDatabaseCount('print_attempts', 2);
        $this->assertStringContainsString('CONSUMO INTERNO', $text);
        $this->assertStringContainsString('Publicidad / Marketing', $text);
        $this->assertStringNotContainsString('Bs ', $text);
    }

    public function test_print_idempotency_is_scoped_to_consumption_and_company(): void
    {
        $first = $this->fixture();
        $second = $this->fixture();
        foreach ([$first, $second] as $fixture) {
            PrinterSetting::query()->create([
                'company_id' => $fixture['company']->id,
                'branch_id' => $fixture['branch']->id,
                'purpose' => PrinterPurpose::Kitchen,
                'windows_printer_name' => 'Cocina',
                'is_active' => true,
                'auto_print' => false,
                'copies' => 1,
                'paper_width_mm' => 80,
            ]);
        }
        $firstConsumption = $this->create($first, [$this->pizza([$first['a']])]);
        $secondConsumption = $this->create($second, [$this->pizza([$second['a']])]);

        $firstAttempt = app(ThermalPrintingService::class)->internalConsumption($firstConsumption, $first['owner'], 'same-client-key');
        $secondAttempt = app(ThermalPrintingService::class)->internalConsumption($secondConsumption, $second['owner'], 'same-client-key');

        $this->assertNotSame($firstAttempt->id, $secondAttempt->id);
        $this->assertNotSame($firstAttempt->idempotency_key, $secondAttempt->idempotency_key);
        $this->assertSame($firstConsumption->id, $firstAttempt->internal_consumption_id);
        $this->assertSame($secondConsumption->id, $secondAttempt->internal_consumption_id);
    }

    public function test_cancelled_consumption_cannot_be_printed(): void
    {
        $f = $this->fixture();
        PrinterSetting::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'purpose' => PrinterPurpose::Kitchen,
            'windows_printer_name' => 'Cocina',
            'is_active' => true,
            'auto_print' => false,
            'copies' => 1,
            'paper_width_mm' => 80,
        ]);
        $consumption = $this->create($f, [$this->pizza([$f['a']])]);
        app(CancelInternalConsumptionAction::class)->execute($consumption, $f['owner'], 'Ya no se preparará', true);

        $this->assertFalse($f['owner']->can('print', $consumption->fresh()));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('anulado no puede enviarse a cocina');
        app(ThermalPrintingService::class)->internalConsumption($consumption->fresh(), $f['owner'], 'cancelled');
    }

    public function test_http_permissions_and_multi_company_ids_are_enforced(): void
    {
        $f = $this->fixture();
        $other = $this->fixture();
        $waiter = User::factory()->create();
        Membership::factory()->for($f['company'])->for($waiter)->create(['role' => MembershipRole::Waiter]);
        $session = ['active_company_id' => $f['company']->id, 'active_branch_id' => $f['branch']->id];

        $this->actingAs($waiter)->withSession($session)->get(route('internal-consumptions.create'))->assertOk()->assertSee('Nuevo consumo interno');
        $this->actingAs($waiter)->withSession($session)->post(route('internal-consumptions.preview'), [
            'reason' => 'marketing', 'idempotency_key' => (string) Str::ulid(),
            'items' => [$this->pizza([$other['a']])],
        ])->assertSessionHasErrors('items.0.sections.0.variant');

        $this->actingAs($waiter)->withSession($session)->post(route('internal-consumptions.preview'), [
            'reason' => 'marketing', 'idempotency_key' => (string) Str::ulid(),
            'items' => [$this->pizza([$f['a']]), $this->pizza([$f['a']])],
        ])->assertOk()->assertSee('Confirmar consumo interno');
    }

    public function test_routes_enforce_role_permissions_and_cross_company_scope(): void
    {
        $f = $this->fixture();
        $other = $this->fixture();
        $otherConsumption = $this->create($other, [$this->pizza([$other['a']])]);
        $session = ['active_company_id' => $f['company']->id, 'active_branch_id' => $f['branch']->id];

        $this->actingAs($f['owner'])->withSession($session)
            ->get(route('internal-consumptions.show', $otherConsumption->ulid))->assertNotFound();
        $this->actingAs($f['owner'])->withSession($session)
            ->post(route('internal-consumptions.print', $otherConsumption->ulid), ['idempotency_key' => 'cross-company'])->assertNotFound();
        $this->actingAs($f['owner'])->withSession($session)
            ->post(route('internal-consumptions.cancel', $otherConsumption->ulid), [
                'reason' => 'Intento cruzado',
                'confirm_not_prepared' => '1',
            ])->assertNotFound();
        $this->actingAs($f['owner'])->withSession($session)
            ->from(route('internal-consumptions.index'))
            ->get(route('internal-consumptions.index', ['month' => 'not-a-month']))
            ->assertRedirect(route('internal-consumptions.index'))->assertSessionHasErrors('month');

        $kitchen = User::factory()->create();
        Membership::factory()->for($f['company'])->for($kitchen)->create(['role' => MembershipRole::Kitchen]);
        $this->actingAs($kitchen)->withSession($session)
            ->get(route('internal-consumptions.create'))->assertForbidden();

        $waiter = User::factory()->create();
        Membership::factory()->for($f['company'])->for($waiter)->create(['role' => MembershipRole::Waiter]);
        $this->actingAs($waiter)->withSession($session)
            ->get(route('internal-consumptions.index'))->assertOk()->assertDontSee('Resumen mensual');
    }

    public function test_cashier_admin_kitchen_and_denied_user_follow_effective_permissions(): void
    {
        $f = $this->fixture();
        PrinterSetting::query()->create([
            'company_id' => $f['company']->id,
            'branch_id' => $f['branch']->id,
            'purpose' => PrinterPurpose::Kitchen,
            'windows_printer_name' => 'Cocina',
            'is_active' => true,
            'auto_print' => false,
            'copies' => 1,
            'paper_width_mm' => 80,
        ]);
        $consumption = $this->create($f, [$this->pizza([$f['a']])]);
        $session = ['active_company_id' => $f['company']->id, 'active_branch_id' => $f['branch']->id];

        $cashier = User::factory()->create();
        Membership::factory()->for($f['company'])->for($cashier)->create(['role' => MembershipRole::Cashier]);
        $cashierConsumption = app(CreateInternalConsumptionAction::class)->execute(
            $f['company'],
            $f['branch'],
            $cashier,
            InternalConsumptionReason::Staff,
            null,
            (string) Str::ulid(),
            [$this->pizza([$f['a']])],
        );
        $this->assertSame($cashier->id, $cashierConsumption->created_by);
        $this->actingAs($cashier)->withSession($session)
            ->get(route('internal-consumptions.create'))->assertOk();
        $this->actingAs($cashier)->withSession($session)
            ->post(route('internal-consumptions.print', $cashierConsumption->ulid), ['idempotency_key' => 'cashier-print'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($cashier)->withSession($session)
            ->post(route('internal-consumptions.cancel', $consumption->ulid), [
                'reason' => 'Intento de cajera',
                'confirm_not_prepared' => '1',
            ])->assertForbidden();

        $admin = User::factory()->create();
        Membership::factory()->for($f['company'])->for($admin)->create(['role' => MembershipRole::Admin]);
        $adminConsumption = app(CreateInternalConsumptionAction::class)->execute(
            $f['company'],
            $f['branch'],
            $admin,
            InternalConsumptionReason::Tasting,
            null,
            (string) Str::ulid(),
            [$this->pizza([$f['a']])],
        );
        $this->assertSame($admin->id, $adminConsumption->created_by);
        $this->actingAs($admin)->withSession($session)
            ->get(route('internal-consumptions.index'))->assertOk()->assertSee('Resumen mensual');
        $this->actingAs($admin)->withSession($session)
            ->get(route('internal-consumptions.create'))->assertOk();
        $this->actingAs($admin)->withSession($session)
            ->post(route('internal-consumptions.print', $adminConsumption->ulid), ['idempotency_key' => 'admin-print'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $kitchen = User::factory()->create();
        Membership::factory()->for($f['company'])->for($kitchen)->create(['role' => MembershipRole::Kitchen]);
        $this->actingAs($kitchen)->withSession($session)
            ->get(route('internal-consumptions.show', $consumption->ulid))->assertOk();
        $this->actingAs($kitchen)->withSession($session)
            ->post(route('internal-consumptions.print', $consumption->ulid), ['idempotency_key' => 'kitchen-print'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($kitchen)->withSession($session)
            ->get(route('internal-consumptions.create'))->assertForbidden();

        $this->actingAs($admin)->withSession($session)
            ->post(route('internal-consumptions.cancel', $adminConsumption->ulid), [
                'reason' => 'No fue preparada',
                'confirm_not_prepared' => '1',
            ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $adminConsumption->fresh()->status->value);

        $denied = User::factory()->create();
        $deniedMembership = Membership::factory()->for($f['company'])->for($denied)->create(['role' => MembershipRole::Waiter]);
        foreach ([
            Permission::ViewInternalConsumptions,
            Permission::CreateInternalConsumptions,
            Permission::PrintInternalConsumptions,
            Permission::CancelInternalConsumptions,
            Permission::ViewInternalConsumptionReports,
        ] as $permission) {
            MembershipPermissionOverride::query()->create([
                'company_id' => $f['company']->id,
                'membership_id' => $deniedMembership->id,
                'permission' => $permission,
                'allowed' => false,
            ]);
        }

        $this->actingAs($denied)->withSession($session)
            ->get(route('internal-consumptions.index'))->assertForbidden();
        $this->actingAs($denied)->withSession($session)
            ->get(route('internal-consumptions.create'))->assertForbidden();
        $this->actingAs($denied)->withSession($session)
            ->get(route('internal-consumptions.show', $consumption->ulid))->assertForbidden();
        $this->actingAs($denied)->withSession($session)
            ->post(route('internal-consumptions.print', $consumption->ulid), ['idempotency_key' => 'denied-print'])
            ->assertForbidden();
        $this->actingAs($denied)->withSession($session)
            ->post(route('internal-consumptions.cancel', $consumption->ulid), [
                'reason' => 'Intento denegado',
                'confirm_not_prepared' => '1',
            ])->assertForbidden();

        $otherBranch = Branch::factory()->for($f['company'])->create();
        $this->actingAs($f['owner'])->withSession([
            'active_company_id' => $f['company']->id,
            'active_branch_id' => $otherBranch->id,
        ])->get(route('internal-consumptions.show', $consumption->ulid))->assertNotFound();
    }

    public function test_invalid_variant_and_recipe_pending_are_rejected(): void
    {
        $f = $this->fixture();
        $inactive = ProductVariant::factory()->for($f['company'])->for(Product::factory()->for($f['company'])->create(['type' => ProductType::Pizza]))->create(['is_active' => false]);
        $this->expectException(DomainException::class);
        $this->create($f, [$this->pizza([$inactive])]);
    }

    public function test_mixed_consumption_of_pizza_beer_chop_and_soda_uses_real_inventory_costs_and_supports_preview_print_and_cancel(): void
    {
        $f = $this->fixture();
        $session = ['active_company_id' => $f['company']->id, 'active_branch_id' => $f['branch']->id];

        $drinksCat = \App\Models\Category::factory()->for($f['company'])->create(['name' => 'Gaseosas']);
        $alcoholCat = \App\Models\Category::factory()->for($f['company'])->create(['name' => 'Bebidas alcohólicas']);

        // Direct inventory soda (sale price Bs 15.00 vs real inventory cost Bs 4.50)
        $sodaProduct = Product::factory()->for($f['company'])->for($drinksCat)->create([
            'name' => 'Coca-Cola Original',
            'type' => ProductType::Beverage,
            'is_active' => true,
        ]);
        $sodaVariant = ProductVariant::factory()->for($f['company'])->for($sodaProduct)->create([
            'name' => 'Botella 500 ml',
            'price' => '15.00',
            'requires_preparation' => false,
            'is_active' => true,
        ]);
        $sodaInv = InventoryItem::query()->create([
            'company_id' => $f['company']->id,
            'unit_id' => $f['units']->id,
            'product_variant_id' => $sodaVariant->id,
            'name' => 'Coca-Cola 500 ml',
            'is_active' => true,
        ]);
        app(ApplyInventoryMovementAction::class)->execute(
            $f['company'], $f['branch'], $sodaInv, InventoryMovementType::AdjustmentIn,
            '24.000', '4.500000', $f['owner'], reason: 'Ingreso gaseosas'
        );

        // Direct inventory beer / chop (sale price Bs 28.00 vs real inventory cost Bs 9.25)
        $beerProduct = Product::factory()->for($f['company'])->for($alcoholCat)->create([
            'name' => 'Cerveza Artesanal Chop',
            'type' => ProductType::Beverage,
            'is_active' => true,
        ]);
        $beerVariant = ProductVariant::factory()->for($f['company'])->for($beerProduct)->create([
            'name' => 'Chop 500 ml',
            'price' => '28.00',
            'requires_preparation' => false,
            'is_active' => true,
        ]);
        $beerInv = InventoryItem::query()->create([
            'company_id' => $f['company']->id,
            'unit_id' => $f['units']->id,
            'product_variant_id' => $beerVariant->id,
            'name' => 'Barril / Chop Cerveza 500 ml',
            'is_active' => true,
        ]);
        app(ApplyInventoryMovementAction::class)->execute(
            $f['company'], $f['branch'], $beerInv, InventoryMovementType::AdjustmentIn,
            '18.000', '9.250000', $f['owner'], reason: 'Ingreso cerveza'
        );

        // 1. Create screen exposes $internalProducts contract without pizzas
        $createRes = $this->actingAs($f['owner'])->withSession($session)
            ->get(route('internal-consumptions.create'))
            ->assertOk()
            ->assertSee('+ Agregar pizza')
            ->assertSee('+ Agregar producto')
            ->assertSee('Coca-Cola Original')
            ->assertSee('Cerveza Artesanal Chop')
            ->assertSee('Gaseosas')
            ->assertSee('Bebidas alcohólicas');

        $internalProducts = $createRes->viewData('internalProducts');
        $this->assertCount(2, $internalProducts);
        $this->assertFalse(collect($internalProducts)->contains('name', 'Sabor A'));

        // 2. Preview mixed consumption (1 pizza + 2 chops + 1 gaseosa)
        $mixedItems = [
            [
                'type' => 'pizza',
                'quantity' => 1,
                'fulfillment_type' => OrderType::DineIn->value,
                'sections' => [['variant' => $f['a']->ulid]],
                'modifiers' => [],
                'toppings' => [],
                'notes' => 'Bien dorada',
            ],
            [
                'type' => 'product',
                'variant' => $beerVariant->ulid,
                'quantity' => 2,
                'fulfillment_type' => OrderType::DineIn->value,
                'notes' => 'Vaso frío',
            ],
            [
                'type' => 'product',
                'variant' => $sodaVariant->ulid,
                'quantity' => 1,
                'fulfillment_type' => OrderType::Takeaway->value,
                'notes' => null,
            ],
        ];

        $previewRes = $this->actingAs($f['owner'])->withSession($session)
            ->post(route('internal-consumptions.preview'), [
                'reason' => InternalConsumptionReason::Staff->value,
                'notes' => 'Cena operativa de cierre',
                'idempotency_key' => 'mixed-consumption-001',
                'items' => $mixedItems,
            ])
            ->assertOk()
            ->assertSee('Detalle del consumo')
            ->assertSee('1 × Pizza Grande')
            ->assertSee('2 × Cerveza Artesanal Chop · Chop 500 ml')
            ->assertSee('1 × Coca-Cola Original · Botella 500 ml')
            ->assertSee('2 u')
            ->assertSee('1 u')
            ->assertSee('Bs 18,50') // 2 * 9.25 real beer cost (NOT sale price 2 * 28.00 = 56.00)
            ->assertSee('Bs 4,50')  // 1 * 4.50 real soda cost (NOT sale price 15.00)
            ->assertDontSee('Bs 28,00')
            ->assertDontSee('Bs 56,00')
            ->assertDontSee('Bs 15,00');

        $payload = $previewRes->viewData('payload');

        // 3. Confirm & store mixed consumption
        $storeRes = $this->actingAs($f['owner'])->withSession($session)
            ->post(route('internal-consumptions.store'), ['payload' => $payload])
            ->assertRedirect();

        $consumption = InternalConsumption::query()->where('idempotency_key', 'mixed-consumption-001')->firstOrFail();
        $storeRes->assertRedirect(route('internal-consumptions.show', $consumption->ulid));

        // Expected real cost: Pizza Sabor A = (450 + 300 + 120) * 2.00 = 1740.00 + Beer 18.50 + Soda 4.50 = 1763.00
        $this->assertSame('1763.000000', $consumption->total_cost);
        $this->assertSame('23.000', (string) $sodaInv->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
        $this->assertSame('16.000', (string) $beerInv->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);

        // 4. Show screen & Index history screen display mixed lines and keep historical records intact
        $this->actingAs($f['owner'])->withSession($session)
            ->get(route('internal-consumptions.show', $consumption->ulid))
            ->assertOk()
            ->assertSee('Pizzas y productos registrados')
            ->assertSee('2 × Cerveza Artesanal Chop · Chop 500 ml')
            ->assertSee('1 × Coca-Cola Original · Botella 500 ml')
            ->assertSee('Bs 1.763,00');

        $this->actingAs($f['owner'])->withSession($session)
            ->get(route('internal-consumptions.index'))
            ->assertOk()
            ->assertSee('1 pizza · 3 productos')
            ->assertSee('Bs 1.763,00');

        // 5. Thermal command renderer prints pizza and normal products without sale prices
        $rendered = app(InternalConsumptionCommandRenderer::class)->render($consumption, false)->plainText;
        $this->assertStringContainsString('1 x PIZZA GRANDE', $rendered);
        $this->assertStringContainsString('2 x CERVEZA ARTESANAL CHOP · CHOP 500 ML', $rendered);
        $this->assertStringContainsString('1 x COCA-COLA ORIGINAL · BOTELLA 500 ML', $rendered);
        $this->assertStringNotContainsString('Bs ', $rendered);

        // 6. Cancellation reverses both pizza ingredients AND normal product stock
        $this->actingAs($f['owner'])->withSession($session)
            ->post(route('internal-consumptions.cancel', $consumption->ulid), [
                'reason' => 'Consumo cancelado antes de servir',
                'confirm_not_prepared' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $consumption->fresh()->status->value);
        $this->assertSame('24.000', (string) $sodaInv->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
        $this->assertSame('18.000', (string) $beerInv->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
        $this->assertSame('5000.000', (string) $f['baseItem']->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
    }

    public function test_unpriced_extras_with_valid_inventory_are_allowed_only_in_internal_consumption_and_rejected_in_commercial_flows(): void
    {
        $f = $this->fixture();
        $session = ['active_company_id' => $f['company']->id, 'active_branch_id' => $f['branch']->id];

        $zeroOrderExtra = $this->modifier($f, 'Extra queso sin tarifa', ModifierOptionType::Add, $f['cheeseItem'], '40.000');
        $toppingGroup = ProductModifier::query()->create([
            'company_id' => $f['company']->id,
            'purpose' => ProductModifierPurpose::ToppingCatalog,
            'name' => 'Toppings internos',
            'is_active' => true,
        ]);
        $zeroCatalogTopping = ModifierOption::query()->create([
            'company_id' => $f['company']->id,
            'product_modifier_id' => $toppingGroup->id,
            'name' => 'Mozzarella sin tarifa',
            'type' => ModifierOptionType::Add,
            'price_delta' => '0.00',
            'inventory_item_id' => $f['cheeseItem']->id,
            'unit_id' => $f['cheeseItem']->unit_id,
            'is_active' => true,
        ]);
        ModifierOptionSizeRule::query()->create([
            'company_id' => $f['company']->id,
            'modifier_option_id' => $zeroCatalogTopping->id,
            'size_key' => 'familiar',
            'quantity' => '65.000',
            'price_delta' => null,
        ]);

        // 1. Internal consumption succeeds, deducts real stock (300 + 40 + 65 = 405g cheese), and calculates real cost
        $consumption = $this->create($f, [
            $this->pizza([$f['a']], '1', OrderType::DineIn, [['option' => $zeroOrderExtra->ulid]], [$zeroCatalogTopping->ulid]),
        ]);

        $this->assertSame('known', $consumption->cost_status);
        $this->assertSame('1950.000000', $consumption->total_cost);
        $this->assertSame('4595.000', (string) $f['cheeseItem']->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));

        // 2. Commercial PizzaCompositionService default context MUST reject both zero-price options
        try {
            app(PizzaCompositionService::class)->compose(
                $f['company'],
                [['variant' => $f['a']->ulid]],
                [['option' => $zeroOrderExtra->ulid]],
                OrderType::DineIn,
            );
            $this->fail('El contexto comercial predeterminado debió rechazar un modificador sin tarifa positiva.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('tarifa positiva', $e->getMessage());
        }

        try {
            app(PizzaCompositionService::class)->compose(
                $f['company'],
                [['variant' => $f['a']->ulid]],
                [],
                OrderType::DineIn,
                [$zeroCatalogTopping->ulid],
            );
            $this->fail('El contexto comercial predeterminado debió rechazar un topping sin tarifa positiva.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('tarifa positiva', $e->getMessage());
        }

        // 3. POS Action & HTTP POS endpoint with tampered browser params cannot switch to non-commercial context
        $order = app(CreateTakeawayOrderAction::class)->execute($f['company'], $f['branch'], $f['owner']);
        try {
            app(AddConfiguredPizzaAction::class)->execute(
                $order,
                [['variant' => $f['a']->ulid]],
                '1.000',
                $f['owner'],
                OrderType::DineIn,
                [['option' => $zeroOrderExtra->ulid]],
            );
            $this->fail('POS no debe aceptar extras sin tarifa comercial positiva.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('tarifa positiva', $e->getMessage());
        }

        $this->actingAs($f['owner'])->withSession($session)
            ->post(route('orders.items.store', $order->ulid), [
                'sections' => [['variant' => $f['a']->ulid]],
                'modifiers' => [['option' => $zeroOrderExtra->ulid]],
                'toppings' => [$zeroCatalogTopping->ulid],
                'quantity' => '1.000',
                'fulfillment_type' => OrderType::DineIn->value,
                'context' => 'internal_consumption',
                'legacy' => true,
            ])
            ->assertSessionHasErrors();
        $this->assertSame(0, $order->items()->count());

        // 4. Online storefront configuration ALSO rejects zero-price extras
        $onlineCategory = \App\Models\Category::factory()->for($f['company'])->create(['name' => 'Pizzas con maña', 'is_active' => true]);
        $f['a']->product->update(['category_id' => $onlineCategory->id, 'is_active' => true]);
        try {
            app(OnlinePizzaConfiguration::class)->calculate($f['company'], $f['a']->fresh(), [
                'pizzas' => [[
                    'sections' => [['variant' => $f['a']->ulid]],
                    'modifiers' => [['option' => $zeroOrderExtra->ulid]],
                    'toppings' => [],
                ]],
            ]);
            $this->fail('La tienda online debió rechazar un extra sin tarifa comercial positiva.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('tarifa positiva', $e->getMessage());
        }
    }

    public function test_extras_without_valid_inventory_or_classified_as_packaging_are_rejected_in_internal_consumption(): void
    {
        $f = $this->fixture();
        $session = ['active_company_id' => $f['company']->id, 'active_branch_id' => $f['branch']->id];

        [, $inactiveItem] = $this->ingredient($f['company'], $f['grams'], 'Queso inactivo');
        $inactiveItem->update(['is_active' => false]);

        $toppingGroup = ProductModifier::query()->create([
            'company_id' => $f['company']->id,
            'purpose' => ProductModifierPurpose::ToppingCatalog,
            'name' => 'Toppings validación',
            'is_active' => true,
        ]);

        $toppingNoInventory = ModifierOption::query()->create([
            'company_id' => $f['company']->id,
            'product_modifier_id' => $toppingGroup->id,
            'name' => 'Topping solo precio',
            'type' => ModifierOptionType::Add,
            'price_delta' => '6.00',
            'inventory_item_id' => null,
            'is_active' => true,
        ]);
        $toppingNullQty = ModifierOption::query()->create([
            'company_id' => $f['company']->id,
            'product_modifier_id' => $toppingGroup->id,
            'name' => 'Topping sin cantidad',
            'type' => ModifierOptionType::Add,
            'price_delta' => '6.00',
            'inventory_item_id' => $f['cheeseItem']->id,
            'unit_id' => $f['cheeseItem']->unit_id,
            'quantity' => null,
            'is_active' => true,
        ]);
        $packagingTopping = ModifierOption::query()->create([
            'company_id' => $f['company']->id,
            'product_modifier_id' => $toppingGroup->id,
            'name' => 'Botella Plástico 1 L',
            'type' => ModifierOptionType::Add,
            'price_delta' => '2.00',
            'inventory_item_id' => $f['boxItem']->id,
            'unit_id' => $f['boxItem']->unit_id,
            'quantity' => '1.000',
            'is_active' => true,
            'is_pizza_extra' => false,
        ]);
        $packagingModifier = $this->modifier($f, 'Envase no elegible', ModifierOptionType::Add, $f['boxItem'], '1.000');
        $packagingModifier->update(['is_pizza_extra' => false]);

        // UI hides packaging options from pizza extra checkboxes
        $this->actingAs($f['owner'])->withSession($session)
            ->get(route('internal-consumptions.create'))
            ->assertOk()
            ->assertDontSee('Botella Plástico 1 L')
            ->assertDontSee('Envase no elegible');

        $toppingZeroQty = ModifierOption::query()->create([
            'company_id' => $f['company']->id,
            'product_modifier_id' => $toppingGroup->id,
            'name' => 'Topping cantidad cero',
            'type' => ModifierOptionType::Add,
            'price_delta' => '0.00',
            'inventory_item_id' => $f['cheeseItem']->id,
            'unit_id' => $f['cheeseItem']->unit_id,
            'quantity' => '0.000',
            'is_active' => true,
        ]);
        $toppingInactiveInv = ModifierOption::query()->create([
            'company_id' => $f['company']->id,
            'product_modifier_id' => $toppingGroup->id,
            'name' => 'Topping inventario inactivo',
            'type' => ModifierOptionType::Add,
            'price_delta' => '0.00',
            'inventory_item_id' => $inactiveItem->id,
            'unit_id' => $inactiveItem->unit_id,
            'quantity' => '30.000',
            'is_active' => true,
        ]);

        $modifierNullQty = $this->modifier($f, 'Modificador sin cantidad', ModifierOptionType::Add, $f['cheeseItem'], '10.000');
        DB::table('modifier_options')->where('id', $modifierNullQty->id)->update(['quantity' => null]);
        $modifierZeroQty = $this->modifier($f, 'Modificador cantidad cero', ModifierOptionType::Add, $f['cheeseItem'], '0.000');
        $modifierInactiveInv = $this->modifier($f, 'Modificador inv inactivo', ModifierOptionType::Add, $inactiveItem, '25.000');

        // Screen still opens cleanly with null and 0.000 topping quantities in DB
        $this->actingAs($f['owner'])->withSession($session)
            ->get(route('internal-consumptions.create'))
            ->assertOk()
            ->assertDontSee('Botella Plástico 1 L')
            ->assertDontSee('Envase no elegible');

        foreach ([$toppingNoInventory, $toppingNullQty, $toppingZeroQty, $toppingInactiveInv, $packagingTopping] as $invalidTopping) {
            try {
                $this->create($f, [$this->pizza([$f['a']], toppings: [$invalidTopping->ulid])]);
                $this->fail("El topping inválido '{$invalidTopping->name}' debió ser rechazado.");
            } catch (DomainException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        foreach ([$modifierNullQty, $modifierZeroQty, $modifierInactiveInv, $packagingModifier] as $invalidModifier) {
            try {
                $this->create($f, [$this->pizza([$f['a']], modifiers: [['option' => $invalidModifier->ulid]])]);
                $this->fail("El modificador inválido '{$invalidModifier->name}' debió ser rechazado.");
            } catch (DomainException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        $this->assertDatabaseCount('internal_consumptions', 0);
        $this->assertDatabaseMissing('inventory_movements', ['type' => InventoryMovementType::InternalConsumption->value]);
    }

    public function test_pizza_quantity_counts_only_pizza_lines_supports_historical_snapshots_and_avoids_n_plus_one_queries(): void
    {
        $f = $this->fixture();
        [, $sodaVariant] = $this->normalBeverage($f, 'Gaseosa Test', '500 ml', '12.00', '30.000', '4.000000');
        [, $beerVariant] = $this->normalBeverage($f, 'Cerveza Test', 'Chop', '25.00', '30.000', '8.000000');

        // 1. Mixed consumption: 2 pizzas + 3 beers + 1 soda -> pizzaQuantity = 2.000
        $mixed = $this->create($f, [
            ['type' => 'pizza', 'quantity' => '2', 'fulfillment_type' => OrderType::DineIn->value, 'sections' => [['variant' => $f['a']->ulid]], 'modifiers' => [], 'toppings' => []],
            ['type' => 'product', 'variant' => $beerVariant->ulid, 'quantity' => '3', 'fulfillment_type' => OrderType::DineIn->value],
            ['type' => 'product', 'variant' => $sodaVariant->ulid, 'quantity' => '1', 'fulfillment_type' => OrderType::Takeaway->value],
        ]);

        // 2. Product-only consumption: 4 sodas -> pizzaQuantity = 0.000
        $productOnly = $this->create($f, [
            ['type' => 'product', 'variant' => $sodaVariant->ulid, 'quantity' => '4', 'fulfillment_type' => OrderType::DineIn->value],
        ]);

        // 3. Historical snapshot without 'type' key: 3 pizzas -> pizzaQuantity = 3.000
        $historical = $this->create($f, [
            $this->pizza([$f['b']], '3'),
        ]);
        $historicalItem = $historical->items()->firstOrFail();
        $legacySnapshot = $historicalItem->configuration_snapshot;
        unset($legacySnapshot['type']);
        $this->assertArrayNotHasKey('type', $legacySnapshot);
        $historicalItem->forceFill(['configuration_snapshot' => $legacySnapshot])->save();

        // Lazy (unloaded relation) checks
        $this->assertSame('2.000', $mixed->fresh()->pizzaQuantity());
        $this->assertSame('0.000', $productOnly->fresh()->pizzaQuantity());
        $this->assertSame('3.000', $historical->fresh()->pizzaQuantity());

        // Eager-loaded checks: ZERO extra SQL queries (no N+1)
        $loaded = InternalConsumption::query()
            ->whereIn('id', [$mixed->id, $productOnly->id, $historical->id])
            ->with('items')
            ->orderBy('id')
            ->get();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $quantities = $loaded->mapWithKeys(fn (InternalConsumption $c) => [$c->id => $c->pizzaQuantity()])->all();
        $executedQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, $executedQueries);
        $this->assertSame('2.000', $quantities[$mixed->id]);
        $this->assertSame('0.000', $quantities[$productOnly->id]);
        $this->assertSame('3.000', $quantities[$historical->id]);
    }

    public function test_normal_products_enforce_stock_commercial_reservations_company_isolation_active_status_idempotency_and_unknown_costs(): void
    {
        $f = $this->fixture();
        $other = $this->fixture();
        $session = ['active_company_id' => $f['company']->id, 'active_branch_id' => $f['branch']->id];

        [$sodaProduct, $sodaVariant, $sodaInv] = $this->normalBeverage($f, 'Sprite', '500 ml', '12.00', '4.000', '3.500000');
        [, $otherCompanyVariant] = $this->normalBeverage($other, 'Bebida Ajena', '1 L', '18.00', '10.000', '6.000000');

        // 1. Insufficient stock on normal product rolls back entire mixed consumption
        try {
            $this->create($f, [
                $this->pizza([$f['a']], '1'),
                ['type' => 'product', 'variant' => $sodaVariant->ulid, 'quantity' => '5', 'fulfillment_type' => OrderType::DineIn->value],
            ]);
            $this->fail('Debió fallar por stock insuficiente del producto normal.');
        } catch (InsufficientStockException) {
            $this->assertDatabaseCount('internal_consumptions', 0);
            $this->assertSame('4.000', (string) $sodaInv->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
            $this->assertSame('5000.000', (string) $f['baseItem']->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
        }

        // 2. Commercial reservation reduces available stock for normal products
        $order = app(CreateTakeawayOrderAction::class)->execute($f['company'], $f['branch'], $f['owner']);
        app(AddOrderItemAction::class)->execute($order, $sodaVariant, '3', $f['owner'], OrderType::Takeaway);
        try {
            $this->create($f, [
                ['type' => 'product', 'variant' => $sodaVariant->ulid, 'quantity' => '2', 'fulfillment_type' => OrderType::DineIn->value],
            ]);
            $this->fail('No debe consumir unidades reservadas por un pedido comercial.');
        } catch (InsufficientStockException) {
            $this->assertDatabaseCount('internal_consumptions', 0);
            $this->assertSame('4.000', (string) $sodaInv->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
        }

        // 3. Cross-company isolation (HTTP FormRequest + Service)
        $this->actingAs($f['owner'])->withSession($session)
            ->post(route('internal-consumptions.preview'), [
                'reason' => InternalConsumptionReason::Staff->value,
                'idempotency_key' => (string) Str::ulid(),
                'items' => [[
                    'type' => 'product',
                    'variant' => $otherCompanyVariant->ulid,
                    'quantity' => 1,
                    'fulfillment_type' => OrderType::DineIn->value,
                ]],
            ])
            ->assertSessionHasErrors('items.0.variant');

        try {
            $this->create($f, [[
                'type' => 'product',
                'variant' => $otherCompanyVariant->ulid,
                'quantity' => '1',
                'fulfillment_type' => OrderType::DineIn->value,
            ]]);
            $this->fail('No debe permitir variantes de otra empresa.');
        } catch (DomainException) {
            $this->assertDatabaseCount('internal_consumptions', 0);
        }

        // 4. Inactive variant, inactive product, pizza passed as product, and product without inventory
        $sodaVariant->update(['is_active' => false]);
        try {
            $this->create($f, [['type' => 'product', 'variant' => $sodaVariant->ulid, 'quantity' => '1', 'fulfillment_type' => OrderType::DineIn->value]]);
            $this->fail('Variante inactiva debió rechazarse.');
        } catch (DomainException) {
        }
        $sodaVariant->update(['is_active' => true]);

        $sodaProduct->update(['is_active' => false]);
        try {
            $this->create($f, [['type' => 'product', 'variant' => $sodaVariant->ulid, 'quantity' => '1', 'fulfillment_type' => OrderType::DineIn->value]]);
            $this->fail('Producto inactivo debió rechazarse.');
        } catch (DomainException) {
        }
        $sodaProduct->update(['is_active' => true]);

        try {
            $this->create($f, [['type' => 'product', 'variant' => $f['a']->ulid, 'quantity' => '1', 'fulfillment_type' => OrderType::DineIn->value]]);
            $this->fail('Una pizza enviada como type=product debió rechazarse.');
        } catch (DomainException) {
        }

        $untrackedProduct = Product::factory()->for($f['company'])->create(['name' => 'Merch sin stock', 'type' => ProductType::Beverage, 'is_active' => true]);
        $untrackedVariant = ProductVariant::factory()->for($f['company'])->for($untrackedProduct)->create(['name' => 'Única', 'is_active' => true]);
        try {
            $this->create($f, [['type' => 'product', 'variant' => $untrackedVariant->ulid, 'quantity' => '1', 'fulfillment_type' => OrderType::DineIn->value]]);
            $this->fail('Producto sin inventario configurado debió rechazarse.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('receta activa', $e->getMessage());
        }

        // 5. Idempotency on normal product (1 remaining unreserved soda consumed once, never twice)
        $idemKey = 'idem-normal-product-001';
        $first = $this->create($f, [[
            'type' => 'product',
            'variant' => $sodaVariant->ulid,
            'quantity' => '1',
            'fulfillment_type' => OrderType::DineIn->value,
        ]], $idemKey);
        $second = $this->create($f, [[
            'type' => 'product',
            'variant' => $sodaVariant->ulid,
            'quantity' => '1',
            'fulfillment_type' => OrderType::DineIn->value,
        ]], $idemKey);

        $this->assertSame($first->id, $second->id);
        $this->assertSame('3.000', (string) $sodaInv->inventoryStocks()->where('branch_id', $f['branch']->id)->value('quantity'));
        $this->assertSame('3.500000', $first->total_cost);
        $this->assertSame('known', $first->cost_status);

        // 6. Unknown cost on normal product (0.000000 average cost) & partial cost in mixed consumption
        [, $zeroCostVariant] = $this->normalBeverage($f, 'Agua Cortesía', '500 ml', '8.00', '10.000', '0.000000');
        $unknownConsumption = $this->create($f, [[
            'type' => 'product',
            'variant' => $zeroCostVariant->ulid,
            'quantity' => '2',
            'fulfillment_type' => OrderType::DineIn->value,
        ]]);
        $this->assertSame('unknown', $unknownConsumption->cost_status);
        $this->assertSame('unknown', $unknownConsumption->effectiveCostStatus());
        $this->assertSame('0.000000', $unknownConsumption->total_cost);
        $this->assertSame('0.000', $unknownConsumption->pizzaQuantity());

        $this->actingAs($f['owner'])->withSession($session)
            ->get(route('internal-consumptions.show', $unknownConsumption->ulid))
            ->assertOk()
            ->assertSee('Desconocido');

        $partialMixed = $this->create($f, [
            $this->pizza([$f['a']], '1'),
            ['type' => 'product', 'variant' => $zeroCostVariant->ulid, 'quantity' => '1', 'fulfillment_type' => OrderType::DineIn->value],
        ]);
        $this->assertSame('partial', $partialMixed->cost_status);
        $this->assertSame('partial', $partialMixed->effectiveCostStatus());
        $this->assertSame('1740.000000', $partialMixed->total_cost);
        $this->assertSame('1.000', $partialMixed->pizzaQuantity());
    }

    private function create(array $f, array $items, ?string $key = null): InternalConsumption
    {
        return app(CreateInternalConsumptionAction::class)->execute($f['company'], $f['branch'], $f['owner'], InternalConsumptionReason::Marketing, 'Campaña octubre', $key ?? (string) Str::ulid(), $items);
    }

    private function pizza(array $variants, string $quantity = '1', OrderType $fulfillment = OrderType::DineIn, array $modifiers = [], array $toppings = [], ?string $notes = null): array
    {
        return ['quantity' => $quantity, 'fulfillment_type' => $fulfillment->value, 'sections' => array_map(fn (ProductVariant $variant): array => ['variant' => $variant->ulid], $variants), 'modifiers' => $modifiers, 'toppings' => $toppings, 'notes' => $notes];
    }

    private function fixture(string $stock = '5000.000', string $unitCost = '2.000000'): array
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->for($company)->create();
        $owner = User::factory()->create();
        Membership::factory()->for($company)->for($owner)->create(['role' => MembershipRole::Owner]);
        $grams = Unit::factory()->for($company)->create(['name' => 'Gramo', 'symbol' => 'g', 'type' => UnitType::Weight]);
        $units = Unit::factory()->for($company)->create(['name' => 'Unidad', 'symbol' => 'u', 'type' => UnitType::Unit]);
        [$base, $baseItem] = $this->ingredient($company, $grams, 'Masa');
        [$cheese, $cheeseItem] = $this->ingredient($company, $grams, 'Queso');
        [$aIngredient, $aItem] = $this->ingredient($company, $grams, 'Topping A');
        [$bIngredient, $bItem] = $this->ingredient($company, $grams, 'Topping B');
        [, $boxItem] = $this->ingredient($company, $units, 'Caja familiar');
        foreach ([$baseItem, $cheeseItem, $aItem, $bItem, $boxItem] as $item) {
            app(ApplyInventoryMovementAction::class)->execute($company, $branch, $item, InventoryMovementType::AdjustmentIn, $stock, $unitCost, $owner, reason: 'Stock test');
        }
        $a = $this->flavor($company, 'Sabor A', $base, $cheese, $aIngredient);
        $b = $this->flavor($company, 'Sabor B', $base, $cheese, $bIngredient);

        return compact('company', 'branch', 'owner', 'grams', 'units', 'base', 'cheese', 'a', 'b', 'baseItem', 'cheeseItem', 'aItem', 'bItem', 'boxItem');
    }

    private function ingredient(Company $company, Unit $unit, string $name): array
    {
        $ingredient = Ingredient::factory()->for($company)->for($unit)->create(['name' => $name]);
        $item = InventoryItem::query()->create(['company_id' => $company->id, 'unit_id' => $unit->id, 'ingredient_id' => $ingredient->id, 'name' => $name, 'is_active' => true]);

        return [$ingredient, $item];
    }

    private function flavor(Company $company, string $name, Ingredient $base, Ingredient $cheese, Ingredient $topping): ProductVariant
    {
        $product = Product::factory()->for($company)->create(['name' => $name, 'type' => ProductType::Pizza]);
        $variant = ProductVariant::factory()->for($company)->for($product)->create(['name' => 'Familiar', 'size_key' => 'familiar', 'price' => '80.00']);
        app(UpdateRecipeAction::class)->execute($company, $variant, [
            ['ingredient_id' => $base->id, 'component_type' => 'base', 'quantity' => '450.000'],
            ['ingredient_id' => $cheese->id, 'component_type' => 'base', 'quantity' => '300.000'],
            ['ingredient_id' => $topping->id, 'component_type' => 'topping', 'quantity' => '120.000'],
        ], 'Receta '.$name);

        return $variant;
    }

    private function modifier(array $f, string $name, ModifierOptionType $type, InventoryItem $item, ?string $quantity = null): ModifierOption
    {
        $modifier = ProductModifier::query()->create(['company_id' => $f['company']->id, 'name' => $name, 'is_active' => true]);

        return ModifierOption::query()->create(['company_id' => $f['company']->id, 'product_modifier_id' => $modifier->id, 'name' => $name, 'type' => $type, 'price_delta' => '0.00', 'inventory_item_id' => $item->id, 'ingredient_id' => $item->ingredient_id, 'quantity' => $quantity, 'unit_id' => $item->unit_id, 'is_active' => true]);
    }

    /** @return array{0:Product,1:ProductVariant,2:InventoryItem} */
    private function normalBeverage(array $f, string $productName, string $variantName, string $salePrice, string $stock, string $unitCost): array
    {
        $product = Product::factory()->for($f['company'])->create([
            'name' => $productName,
            'type' => ProductType::Beverage,
            'is_active' => true,
        ]);
        $variant = ProductVariant::factory()->for($f['company'])->for($product)->create([
            'name' => $variantName,
            'price' => $salePrice,
            'requires_preparation' => false,
            'is_active' => true,
        ]);
        $inv = InventoryItem::query()->create([
            'company_id' => $f['company']->id,
            'unit_id' => $f['units']->id,
            'product_variant_id' => $variant->id,
            'name' => $productName.' '.$variantName,
            'is_active' => true,
        ]);
        app(ApplyInventoryMovementAction::class)->execute(
            $f['company'], $f['branch'], $inv, InventoryMovementType::AdjustmentIn,
            $stock, $unitCost, $f['owner'], reason: 'Stock inicial bebida'
        );

        return [$product, $variant, $inv];
    }
}

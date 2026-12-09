<?php

namespace App\Http\Controllers;

use App\Actions\RegisterExpiredBatchWasteAction;
use App\Actions\RegisterInventoryAdjustmentAction;
use App\Actions\RegisterOpeningStockAction;
use App\Actions\RegisterWasteAction;
use App\Actions\UpdateMinimumStockAction;
use App\Enums\InventoryMovementType;
use App\Enums\InventoryReservationStatus;
use App\Exceptions\InsufficientStockException;
use App\Http\Requests\ExpiredBatchWasteRequest;
use App\Http\Requests\InventoryOperationRequest;
use App\Http\Requests\MinimumStockRequest;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryReservation;
use App\Models\Unit;
use App\Services\InventoryOverviewService;
use App\Support\UiFormatter;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Throwable;

class InventoryController extends Controller
{
    public function index(InventoryOverviewService $overview, Request $request): View
    {
        Gate::authorize('viewAny', InventoryItem::class);
        $companyId = $this->company()->getKey();
        $branchId = $this->branch()->getKey();
        $todayStart = CarbonImmutable::now(config('inventory.timezone', 'America/La_Paz'))->startOfDay();
        $today = $todayStart->toDateString();
        // InventoryBatchExpirationService compares a date cast in the app timezone to the inventory timezone's start of day.
        $expiryOperator = CarbonImmutable::parse($today, config('app.timezone', 'UTC'))->startOfDay()->lt($todayStart) ? '<=' : '<';
        $expired = InventoryBatch::query()->where('company_id', $companyId)->where('branch_id', $branchId)
            ->where('quantity_remaining', '>', 0)->whereNotNull('expires_at')->whereDate('expires_at', $expiryOperator, $today)
            ->selectRaw('inventory_item_id, SUM(quantity_remaining) as expired_quantity')->groupBy('inventory_item_id');
        $reserved = InventoryReservation::query()->where('company_id', $companyId)->where('branch_id', $branchId)
            ->where('status', InventoryReservationStatus::Reserved->value)
            ->selectRaw('inventory_item_id, SUM(quantity) as reserved_quantity')->groupBy('inventory_item_id');
        $base = InventoryItem::query()->forCompany($companyId)
            ->leftJoin('inventory_stocks as list_stock', function ($join) use ($companyId, $branchId): void {
                $join->on('list_stock.inventory_item_id', '=', 'inventory_items.id')
                    ->where('list_stock.company_id', $companyId)->where('list_stock.branch_id', $branchId);
            })
            ->leftJoinSub($expired, 'list_expired', 'list_expired.inventory_item_id', '=', 'inventory_items.id')
            ->leftJoinSub($reserved, 'list_reserved', 'list_reserved.inventory_item_id', '=', 'inventory_items.id')
            ->join('units as list_unit', 'list_unit.id', '=', 'inventory_items.unit_id');
        // The status service currently excludes expired stock, but does not pass reservations to status().
        $statusQuantity = '(COALESCE(list_stock.quantity, 0) - COALESCE(list_expired.expired_quantity, 0))';
        $availableQuantity = '('.$statusQuantity.' - COALESCE(list_reserved.reserved_quantity, 0))';
        $summary = (clone $base)->selectRaw('COUNT(*) as total, SUM(CASE WHEN inventory_items.ingredient_id IS NOT NULL THEN 1 ELSE 0 END) as ingredients, SUM(CASE WHEN inventory_items.product_variant_id IS NOT NULL THEN 1 ELSE 0 END) as direct_sales, SUM(CASE WHEN '.$statusQuantity.' <= 0 THEN 1 ELSE 0 END) as out_count, COALESCE(SUM(COALESCE(list_stock.quantity, 0) * COALESCE(list_stock.average_cost, 0)), 0) as total_value')->first();
        $search = mb_substr(trim($request->string('search')->toString()), 0, 100);
        $filter = $request->string('filter')->toString();
        $filter = in_array($filter, ['ingredients', 'direct', 'out'], true) ? $filter : 'all';
        $sort = $request->string('sort')->toString();
        $sort = in_array($sort, ['name_asc', 'name_desc', 'quantity_desc', 'quantity_asc'], true) ? $sort : 'name_asc';
        $perPage = (int) $request->input('per_page', 10);
        $perPage = in_array($perPage, [10, 20, 50], true) ? $perPage : 10;
        $query = (clone $base)->select('inventory_items.*')
            ->when($search !== '', fn ($query) => $query->where('inventory_items.name', 'like', '%'.$search.'%'))
            ->when($filter === 'ingredients', fn ($query) => $query->whereNotNull('inventory_items.ingredient_id'))
            ->when($filter === 'direct', fn ($query) => $query->whereNotNull('inventory_items.product_variant_id'))
            ->when($filter === 'out', fn ($query) => $query->whereRaw($statusQuantity.' <= 0'));
        if (str_starts_with($sort, 'quantity_')) {
            $query->orderBy('list_unit.name')->orderBy('inventory_items.unit_id')
                ->orderByRaw($availableQuantity.($sort === 'quantity_desc' ? ' DESC' : ' ASC'));
        } else {
            $query->orderBy('inventory_items.name', $sort === 'name_desc' ? 'desc' : 'asc');
        }
        $items = $query->orderBy('inventory_items.id')->with([
            'unit', 'ingredient', 'productVariant.product',
            'inventoryStocks' => fn ($query) => $query->where('branch_id', $branchId),
            'inventoryMovements' => fn ($query) => $query->where('branch_id', $branchId)->latest('occurred_at')->limit(1),
            'inventoryBatches' => fn ($query) => $query->where('branch_id', $branchId)->where('quantity_remaining', '>', 0)
                ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')->orderBy('expires_at')->orderBy('received_at')->orderBy('id'),
            'inventoryReservations' => fn ($query) => $query->where('branch_id', $branchId)->where('status', InventoryReservationStatus::Reserved->value),
        ])->paginate($perPage)->appends(['search' => $search, 'filter' => $filter, 'sort' => $sort, 'per_page' => $perPage]);
        $items->getCollection()->each(fn (InventoryItem $item) => $overview->decorate($item));
        $totalValue = (string) $summary->total_value;

        return view('inventory.index', compact('items', 'summary', 'totalValue', 'search', 'filter', 'sort', 'perPage'));
    }

    public function show(string $item, InventoryOverviewService $overview, Request $request): View
    {
        $item = $this->item($item)->load([
            'unit',
            'ingredient',
            'productVariant.product',
            'inventoryStocks' => fn ($query) => $query->where('branch_id', $this->branch()->getKey()),
            'inventoryBatches' => fn ($query) => $query->where('branch_id', $this->branch()->getKey())
                ->orderByDesc('received_at'),
            'inventoryReservations' => fn ($query) => $query->where('branch_id', $this->branch()->getKey())
                ->where('status', InventoryReservationStatus::Reserved->value),
            'inventoryMovements' => fn ($query) => $query->where('branch_id', $this->branch()->getKey())
                ->latest('occurred_at')->limit(1),
        ]);
        $overview->decorate($item);
        Gate::authorize('view', $item);
        $units = Unit::query()->forCompany($this->company())->where('is_active', true)->orderBy('name')->get();
        $stock = $item->inventoryStocks()->where('branch_id', $this->branch()->getKey())->first();
        $hasOpeningMovement = $item->inventoryMovements()
            ->where('branch_id', $this->branch()->getKey())
            ->where('type', InventoryMovementType::Opening)
            ->exists();
        $search = trim($request->string('movement_search')->toString());
        $movementType = $request->string('movement_type')->toString();
        $types = InventoryMovementType::cases();
        $matchingTypes = collect($types)->filter(function (InventoryMovementType $type) use ($search): bool {
            $label = $type === InventoryMovementType::InternalConsumption ? 'Consumo interno' : UiFormatter::movement($type);

            return $search !== '' && mb_stripos($label, $search) !== false;
        })->map(fn (InventoryMovementType $type) => $type->value)->all();
        $date = null;
        try {
            if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $search)) {
                $date = CarbonImmutable::createFromFormat('!d/m/Y', $search, 'America/La_Paz');
            }
        } catch (Throwable) {
            // A non-date search remains a text search.
        }
        $movements = $item->inventoryMovements()->where('branch_id', $this->branch()->getKey())
            ->when($movementType !== '' && InventoryMovementType::tryFrom($movementType), fn ($query) => $query->where('type', $movementType))
            ->when($search !== '', function ($query) use ($search, $matchingTypes, $date): void {
                $query->where(function ($query) use ($search, $matchingTypes, $date): void {
                    $query->where('reason', 'like', '%'.$search.'%')
                        ->orWhereHas('createdBy', fn ($user) => $user->where('name', 'like', '%'.$search.'%'))
                        ->orWhereIn('type', $matchingTypes);
                    if ($date) {
                        $query->orWhereBetween('occurred_at', [$date->startOfDay()->utc(), $date->endOfDay()->utc()]);
                    }
                });
            })
            ->with('createdBy')->latest('occurred_at')->paginate(15)->withQueryString();

        return view('inventory.show', compact('item', 'units', 'stock', 'hasOpeningMovement', 'movements'));
    }

    public function updateMinimum(
        MinimumStockRequest $request,
        string $item,
        UpdateMinimumStockAction $action,
    ): RedirectResponse {
        $item = $this->item($item);
        Gate::authorize('update', $item);

        try {
            $action->execute(
                $this->company(),
                $this->branch(),
                $item,
                $request->validated('minimum_quantity'),
                $request->user(),
            );
        } catch (DomainException $exception) {
            return back()->withErrors(['minimum_quantity' => $exception->getMessage()]);
        }

        return back()->with('success', 'Stock mínimo actualizado.');
    }

    public function operate(
        InventoryOperationRequest $request,
        string $item,
        RegisterOpeningStockAction $opening,
        RegisterInventoryAdjustmentAction $adjustment,
        RegisterWasteAction $waste,
    ): RedirectResponse|JsonResponse {
        $item = $this->item($item)->load('unit');
        Gate::authorize('update', $item);
        $unit = Unit::query()->forCompany($this->company())->findOrFail($request->integer('unit_id'));

        try {
            $movement = match ($request->validated('operation')) {
                'opening' => $opening->execute(
                    $this->company(),
                    $this->branch(),
                    $item,
                    $request->validated('quantity'),
                    $unit,
                    $request->validated('unit_cost'),
                    $request->user(),
                    $request->validated('received_at')
                        ? CarbonImmutable::parse($request->validated('received_at'), 'America/La_Paz')->utc()
                        : null,
                    expiresAt: $request->validated('expires_at')
                        ? CarbonImmutable::parse($request->validated('expires_at'))->startOfDay()
                        : null,
                ),
                'adjustment' => $adjustment->execute($this->company(), $this->branch(), $item, InventoryMovementType::from($request->validated('direction')), $request->validated('quantity'), $unit, $request->validated('reason'), $request->user()),
                'waste' => $waste->execute($this->company(), $this->branch(), $item, $request->validated('quantity'), $unit, $request->validated('reason'), $request->user()),
            };
        } catch (DomainException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception instanceof InsufficientStockException
                    ? 'No hay suficiente stock disponible para completar la operación.'
                    : $exception->getMessage()], 422);
            }

            return back()->withErrors(['operation' => $exception->getMessage()])->withInput();
        }

        $result = [
            'item' => $item->ulid,
            'type' => UiFormatter::movement($movement->type),
            'quantity' => UiFormatter::quantity($movement->quantity, $item->unit->symbol),
        ];

        if ($request->expectsJson()) {
            $request->session()->flash('success', 'Movimiento registrado correctamente.');
            $request->session()->flash('inventory_operation_result', $result);

            return response()->json(['redirect' => route('inventory.show', $item->ulid)]);
        }

        return back()->with('success', 'Movimiento registrado correctamente.')->with('inventory_operation_result', $result);
    }

    public function discardExpired(
        ExpiredBatchWasteRequest $request,
        string $item,
        string $batch,
        RegisterExpiredBatchWasteAction $action,
    ): RedirectResponse {
        $item = $this->item($item);
        Gate::authorize('update', $item);
        $batch = InventoryBatch::query()
            ->where('company_id', $this->company()->getKey())
            ->where('branch_id', $this->branch()->getKey())
            ->where('inventory_item_id', $item->getKey())
            ->where('ulid', $batch)
            ->firstOrFail();

        try {
            $action->execute(
                $this->company(),
                $this->branch(),
                $batch,
                $request->validated('quantity'),
                $request->validated('reason'),
                $request->user(),
            );
        } catch (DomainException $exception) {
            return back()->withErrors(['expired_batch' => $exception->getMessage()]);
        }

        return back()->with('success', 'Stock vencido retirado y merma registrada.');
    }

    private function item(string $ulid): InventoryItem
    {
        return InventoryItem::query()->forCompany($this->company())->where('ulid', $ulid)->firstOrFail();
    }
}

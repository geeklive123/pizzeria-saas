<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BancoEconomicoSettingsController;
use App\Http\Controllers\BankQrDiagnosticController;
use App\Http\Controllers\BankQrHistoryController;
use App\Http\Controllers\CashController;
use App\Http\Controllers\CashRegisterController;
use App\Http\Controllers\CashSessionTransferController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ContextController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DynamicQrController;
use App\Http\Controllers\DynamicQrNotificationController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\IngredientController;
use App\Http\Controllers\InternalConsumptionController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\InventoryMovementController;
use App\Http\Controllers\KitchenController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\MenuAvailabilityController;
use App\Http\Controllers\OnlineOrderRequestController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderReprintController;
use App\Http\Controllers\PreparationController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RestaurantTableController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\Storefront\CheckoutController as StorefrontCheckoutController;
use App\Http\Controllers\Storefront\DeliveryController;
use App\Http\Controllers\Storefront\HomeController as StorefrontHomeController;
use App\Http\Controllers\Storefront\LocationController as StorefrontLocationController;
use App\Http\Controllers\Storefront\MenuController as StorefrontMenuController;
use App\Http\Controllers\Storefront\PaymentPreparationController;
use App\Http\Controllers\Storefront\PizzaOptionsController;
use App\Http\Controllers\Storefront\PizzaPreviewController;
use App\Http\Controllers\Storefront\PromotionController as StorefrontPromotionController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\ToppingController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserAccessLogController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => auth()->check() ? redirect()->route('dashboard') : view('auth.login'));

Route::prefix('tienda')->name('storefront.')->middleware('storefront.context')->group(function (): void {
    Route::get('/', StorefrontHomeController::class)->name('home');
    Route::get('/menu', StorefrontMenuController::class)->name('menu');
    Route::get('/promociones', StorefrontPromotionController::class)->name('promotions');
    Route::post('/pizza/cotizar', PizzaPreviewController::class)->middleware('throttle:30,1')->name('pizza.preview');
    Route::get('/pizza/opciones', PizzaOptionsController::class)->middleware('throttle:30,1')->name('pizza.options');
    Route::get('/ubicacion', StorefrontLocationController::class)->name('location');
    Route::get('/checkout', [StorefrontCheckoutController::class, 'show'])->middleware('throttle:30,1,checkout-page:')->name('checkout');
    Route::post('/checkout/identidad/revocar', [PaymentPreparationController::class, 'revokeIdentity'])->middleware('throttle:10,1,checkout-identity-revoke:')->name('checkout.identity.revoke');
    Route::post('/checkout/identidad/recuperar', [PaymentPreparationController::class, 'recoverIdentity'])->middleware('throttle:10,1,checkout-identity-recover:')->name('checkout.identity.recover');
    Route::post('/checkout/delivery/buscar', [DeliveryController::class, 'search'])->middleware('throttle:20,1,delivery-search:')->name('delivery.search');
    Route::post('/checkout/delivery/direccion', [DeliveryController::class, 'reverse'])->middleware('throttle:30,1,delivery-reverse:')->name('delivery.reverse');
    Route::post('/checkout/delivery/cobertura', [DeliveryController::class, 'coverage'])->middleware('throttle:30,1,delivery-coverage:')->name('delivery.coverage');
    Route::get('/checkout/preparacion/disponibilidad', [PaymentPreparationController::class, 'availability'])->middleware('throttle:60,1')->name('preparation.availability');
    Route::post('/checkout/preparacion', [PaymentPreparationController::class, 'store'])->middleware('throttle:10,1')->name('preparation.store');
    Route::post('/checkout/preparacion/resolver', [PaymentPreparationController::class, 'resolve'])->middleware('throttle:10,1')->name('preparation.resolve');
    Route::post('/checkout/preparacion/orden', [PaymentPreparationController::class, 'order'])->middleware('throttle:10,1')->name('preparation.order');
    Route::post('/checkout/preparacion/qr', [PaymentPreparationController::class, 'qr'])->middleware('throttle:10,1')->name('preparation.qr');
    Route::post('/checkout/preparacion/qr/estado', [PaymentPreparationController::class, 'qrStatus'])->middleware('throttle:30,1')->name('preparation.qr.status');
    Route::post('/checkout/preparacion/cancelar', [PaymentPreparationController::class, 'cancel'])->middleware('throttle:10,1')->name('preparation.cancel');
    Route::post('/checkout/solicitudes', [StorefrontCheckoutController::class, 'store'])->middleware('throttle:10,1')->name('checkout.store');
    Route::post('/checkout/solicitudes/recuperar', [StorefrontCheckoutController::class, 'recover'])->middleware('throttle:10,1')->name('checkout.recover');
    Route::post('/checkout/solicitudes/resolver', [StorefrontCheckoutController::class, 'resolve'])->middleware('throttle:10,1')->name('checkout.resolve');
    Route::post('/checkout/whatsapp', fn () => response()->json(['message' => 'Este checkout fue reemplazado. Actualiza la página para registrar tu pedido.'], 410))
        ->middleware('throttle:30,1')->name('checkout.whatsapp');
});

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');
    Route::get('/context/companies', [ContextController::class, 'companies'])->name('context.companies');
    Route::post('/context/companies', [ContextController::class, 'selectCompany'])->name('context.company.select');

    Route::middleware('company.context')->group(function (): void {
        Route::get('/context/branches', [ContextController::class, 'branches'])->name('context.branch');
        Route::post('/context/branches', [ContextController::class, 'selectBranch'])->name('context.branch.select');

        Route::middleware(['branch.context', 'user.access'])->group(function (): void {
            Route::get('/dashboard', DashboardController::class)->name('dashboard');
            Route::get('/dynamic-qr/notifications', [DynamicQrNotificationController::class, 'index'])->name('dynamic-qr.notifications.index');
            Route::post('/dynamic-qr/notifications/{intent}/acknowledge', [DynamicQrNotificationController::class, 'acknowledge'])->whereUlid('intent')->name('dynamic-qr.notifications.acknowledge');
            Route::get('/administracion/banco-economico', [BancoEconomicoSettingsController::class, 'index'])->name('bank-settings.index');
            Route::post('/administracion/banco-economico', [BancoEconomicoSettingsController::class, 'store'])->name('bank-settings.store');
            Route::post('/administracion/banco-economico/autenticacion', [BancoEconomicoSettingsController::class, 'authenticate'])->middleware('throttle:5,1')->name('bank-settings.authenticate');
            Route::get('/administracion/banco-economico/historial', [BankQrHistoryController::class, 'index'])->name('bank-qr-history.index');
            Route::post('/administracion/banco-economico/historial/consultar', [BankQrHistoryController::class, 'consult'])->middleware('throttle:5,1')->name('bank-qr-history.consult');
            Route::post('/administracion/banco-economico/historial/{ulid}/estado', [BankQrHistoryController::class, 'status'])->middleware('throttle:10,1')->name('bank-qr-history.status');
            Route::post('/administracion/banco-economico/historial/{ulid}/abono', [BankQrHistoryController::class, 'recordDeposit'])->middleware('throttle:10,1')->name('bank-qr-history.deposit');
            Route::get('/administracion/banco-economico/probar-qr', [BankQrDiagnosticController::class, 'index'])->name('bank-qr-diagnostics.index');
            Route::post('/administracion/banco-economico/probar-qr', [BankQrDiagnosticController::class, 'store'])->middleware('throttle:10,1')->name('bank-qr-diagnostics.store');
            Route::get('/administracion/banco-economico/probar-qr/{ulid}/imagen', [BankQrDiagnosticController::class, 'image'])->name('bank-qr-diagnostics.image');
            Route::post('/administracion/banco-economico/probar-qr/{ulid}/consultar', [BankQrDiagnosticController::class, 'check'])->middleware('throttle:20,1')->name('bank-qr-diagnostics.check');
            Route::post('/administracion/banco-economico/probar-qr/{ulid}/cancelar', [BankQrDiagnosticController::class, 'check'])->middleware('throttle:10,1')->name('bank-qr-diagnostics.cancel');
            Route::post('/administracion/banco-economico/probar-qr/{ulid}/conciliar', [BankQrDiagnosticController::class, 'reconcile'])->middleware('throttle:10,1')->name('bank-qr-diagnostics.reconcile');

            Route::get('/sales/create', [SaleController::class, 'create'])->name('sales.create');
            Route::get('/tables', [RestaurantTableController::class, 'index'])->name('tables.index');
            Route::get('/tables/create', [RestaurantTableController::class, 'create'])->name('tables.create');
            Route::post('/tables', [RestaurantTableController::class, 'store'])->name('tables.store');
            Route::get('/tables/{table}/edit', [RestaurantTableController::class, 'edit'])->name('tables.edit');
            Route::put('/tables/{table}', [RestaurantTableController::class, 'update'])->name('tables.update');
            Route::post('/tables/{table}/open', [RestaurantTableController::class, 'open'])->name('tables.open');
            Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
            Route::get('/online-orders', [OnlineOrderRequestController::class, 'index'])->name('online-orders.index');
            Route::get('/online-orders/{id}', [OnlineOrderRequestController::class, 'show'])->whereNumber('id')->name('online-orders.show');
            Route::post('/online-orders/{id}/transition', [OnlineOrderRequestController::class, 'transition'])->whereNumber('id')->name('online-orders.transition');
            Route::post('/online-orders/{id}/legacy-review', [OnlineOrderRequestController::class, 'resolveLegacy'])->whereNumber('id')->name('online-orders.legacy-review');
            Route::post('/online-orders/{id}/legacy-classification', [OnlineOrderRequestController::class, 'classifyLegacy'])->whereNumber('id')->name('online-orders.legacy-classification');
            Route::post('/online-orders/{id}/legacy-unissued-resolution', [OnlineOrderRequestController::class, 'resolveLegacyUnissued'])->whereNumber('id')->name('online-orders.legacy-unissued-resolution');
            Route::post('/online-orders/{id}/qr-disposition', [OnlineOrderRequestController::class, 'resolveQrDisposition'])->whereNumber('id')->name('online-orders.qr-disposition');
            Route::post('/online-orders/{id}/qr-delivery', [OnlineOrderRequestController::class, 'confirmQrDelivery'])->whereNumber('id')->name('online-orders.qr-delivery');
            Route::post('/online-orders/{id}/closed-payment-resolution', [OnlineOrderRequestController::class, 'resolveClosedPayment'])->whereNumber('id')->name('online-orders.closed-payment-resolution');
            Route::get('/menu-availability', [MenuAvailabilityController::class, 'index'])->name('menu-availability.index');
            Route::get('/orders/takeaway/create', [OrderController::class, 'createTakeaway'])->name('orders.takeaway.create');
            Route::post('/orders/takeaway', [OrderController::class, 'storeTakeaway'])->name('orders.takeaway.store');
            Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
            Route::post('/orders/{order}/delivered', [OrderController::class, 'deliverTakeaway'])->name('orders.delivered');
            Route::get('/orders/{order}/cash-session-transfer', [CashSessionTransferController::class, 'create'])->name('orders.cash-session-transfer.create');
            Route::post('/orders/{order}/cash-session-transfer', [CashSessionTransferController::class, 'store'])->name('orders.cash-session-transfer.store');
            Route::put('/orders/{order}/customer', [OrderController::class, 'updateCustomer'])->name('orders.customer.update');
            Route::put('/orders/{order}/delivery-charge', [OrderController::class, 'updateDeliveryCharge'])->name('orders.delivery-charge.update');
            Route::post('/orders/{order}/items', [OrderController::class, 'addItem'])->name('orders.items.store');
            Route::post('/orders/{order}/promotions', [OrderController::class, 'addPromotion'])->name('orders.promotions.store');
            Route::post('/orders/{order}/dispatch', [OrderController::class, 'dispatch'])->name('orders.dispatch');
            Route::post('/orders/{order}/finalize-table', [OrderController::class, 'finalizeTable'])->name('orders.finalize-table');
            Route::post('/orders/{order}/kitchen-dispatches/{dispatch}/print', [OrderController::class, 'printKitchen'])->name('orders.kitchen.print');
            Route::post('/orders/{order}/kitchen-dispatches/{dispatch}/discount', [OrderController::class, 'updateDispatchDiscount'])->name('orders.dispatches.discount');
            Route::post('/orders/{order}/account/print', [OrderController::class, 'printAccount'])->name('orders.account.print');
            Route::put('/orders/{order}/items/{item}', [OrderController::class, 'updateItem'])->name('orders.items.update');
            Route::post('/orders/{order}/items/{item}/served', [OrderController::class, 'serveItem'])->name('orders.items.served');
            Route::post('/orders/{order}/items/{item}/cancel', [OrderController::class, 'cancelItem'])->name('orders.items.cancel');
            Route::post('/orders/{order}/kitchen-dispatches/{dispatch}/items/{item}/cancel', [OrderController::class, 'cancelDispatchItem'])->name('orders.dispatches.items.cancel');
            Route::post('/orders/{order}/kitchen-dispatches/{dispatch}/cancel', [OrderController::class, 'cancelDispatch'])->name('orders.dispatches.cancel');
            Route::post('/orders/{order}/kitchen-dispatches/{dispatch}/cancel-settled', [OrderController::class, 'cancelSettledDispatch'])->name('orders.dispatches.cancel-settled');
            Route::post('/orders/{order}/kitchen-dispatches/{dispatch}/items/{item}/restore', [OrderController::class, 'restoreDispatchItem'])->name('orders.dispatches.items.restore');
            Route::post('/orders/{order}/kitchen-dispatches/{dispatch}/restore', [OrderController::class, 'restoreDispatch'])->name('orders.dispatches.restore');
            Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
            Route::post('/orders/{order}/cancel-paid', [OrderController::class, 'cancelPaid'])->name('orders.cancel-paid');
            Route::post('/orders/{order}/restore-paid', [OrderController::class, 'restorePaid'])->name('orders.restore-paid');
            Route::get('/orders/{order}/checkout', [CheckoutController::class, 'show'])->name('orders.checkout');
            Route::get('/orders/{order}/financial-attempt', [CheckoutController::class, 'financialAttempt'])->name('orders.financial-attempt.show');
            Route::post('/orders/{order}/financial-attempt/{attempt}/reconcile', [CheckoutController::class, 'reconcileFinancialAttempt'])->name('orders.financial-attempt.reconcile');
            Route::get('/orders/{order}/dynamic-qr', [DynamicQrController::class, 'show'])->name('orders.dynamic-qr.show');
            Route::post('/orders/{order}/dynamic-qr', [DynamicQrController::class, 'store'])->middleware('throttle:10,1')->name('orders.dynamic-qr.store');
            Route::get('/orders/{order}/dynamic-qr/{intent}/image', [DynamicQrController::class, 'image'])->name('orders.dynamic-qr.image');
            Route::post('/orders/{order}/dynamic-qr/{intent}/check', [DynamicQrController::class, 'check'])->middleware('throttle:20,1')->name('orders.dynamic-qr.check');
            Route::post('/orders/{order}/dynamic-qr/{intent}/cancel', [DynamicQrController::class, 'cancel'])->middleware('throttle:10,1')->name('orders.dynamic-qr.cancel');
            Route::post('/orders/{order}/request-payment', [CheckoutController::class, 'requestPayment'])->name('orders.request-payment');
            Route::post('/orders/{order}/payments', [CheckoutController::class, 'store'])->name('orders.payments.store');
            Route::post('/orders/{order}/ticket/print', [CheckoutController::class, 'printTicket'])->name('orders.ticket.print');
            Route::post('/orders/{order}/reprint/kitchen', [OrderReprintController::class, 'kitchen'])->name('orders.reprint.kitchen');
            Route::post('/orders/{order}/reprint/ticket', [OrderReprintController::class, 'ticket'])->name('orders.reprint.ticket');
            Route::post('/payments/{payment}/reverse', [CheckoutController::class, 'reverse'])->name('payments.reverse');

            Route::get('/cash', [CashController::class, 'index'])->name('cash.index');
            Route::get('/cash/open', [CashController::class, 'openForm'])->name('cash.open.form');
            Route::post('/cash/open', [CashController::class, 'open'])->name('cash.open');
            Route::get('/cash/current', [CashController::class, 'index'])->name('cash.current');
            Route::post('/cash/expense', [CashController::class, 'expense'])->name('cash.expenses.store');
            Route::post('/cash/current/movements', [CashController::class, 'movement'])->name('cash.movements.store');
            Route::post('/cash/sessions/{session}/withdrawals', [CashController::class, 'withdrawal'])->name('cash.withdrawals.store');
            Route::post('/cash/current/close', [CashController::class, 'close'])->name('cash.close');
            Route::resource('cash-registers', CashRegisterController::class)->except(['show', 'destroy']);
            Route::post('/cash-registers/{cash_register}/toggle', [CashRegisterController::class, 'toggle'])->name('cash-registers.toggle');

            Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses.index');
            Route::get('/expenses/create', [ExpenseController::class, 'create'])->name('expenses.create');
            Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
            Route::post('/expenses/{expense}/reverse', [ExpenseController::class, 'reverse'])->name('expenses.reverse');
            Route::resource('expense-categories', ExpenseCategoryController::class)->except(['show', 'destroy']);
            Route::post('/expense-categories/{expense_category}/toggle', [ExpenseCategoryController::class, 'toggle'])->name('expense-categories.toggle');
            Route::resource('suppliers', SupplierController::class)->except(['show', 'destroy']);
            Route::post('/suppliers/{supplier}/toggle', [SupplierController::class, 'toggle'])->name('suppliers.toggle');

            Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
            Route::get('/reports/sales', [ReportController::class, 'sales'])->name('reports.sales');
            Route::get('/reports/products', [ReportController::class, 'products'])->name('reports.products');
            Route::get('/reports/cash', [ReportController::class, 'cash'])->name('reports.cash');
            Route::get('/reports/cash/{session}', [ReportController::class, 'cashDetail'])->name('reports.cash.show');
            Route::get('/reports/expenses', [ReportController::class, 'expenses'])->name('reports.expenses');
            Route::get('/reports/purchases', [ReportController::class, 'purchases'])->name('reports.purchases');
            Route::get('/reports/inventory', [ReportController::class, 'inventory'])->name('reports.inventory');
            Route::get('/reports/waste', [ReportController::class, 'waste'])->name('reports.waste');
            Route::get('/reports/profitability', [ReportController::class, 'profitability'])->name('reports.profitability');
            Route::get('/reports/export/{report}', [ReportController::class, 'export'])->name('reports.export');

            Route::get('/kitchen', [KitchenController::class, 'index'])->name('kitchen.index');
            Route::post('/kitchen/items/{item}/start', [KitchenController::class, 'start'])->name('kitchen.items.start');
            Route::post('/kitchen/items/{item}/ready', [KitchenController::class, 'ready'])->name('kitchen.items.ready');

            Route::get('/internal-consumptions', [InternalConsumptionController::class, 'index'])->name('internal-consumptions.index');
            Route::get('/internal-consumptions/create', [InternalConsumptionController::class, 'create'])->name('internal-consumptions.create');
            Route::post('/internal-consumptions/preview', [InternalConsumptionController::class, 'preview'])->name('internal-consumptions.preview');
            Route::post('/internal-consumptions', [InternalConsumptionController::class, 'store'])->name('internal-consumptions.store');
            Route::get('/internal-consumptions/{consumption}', [InternalConsumptionController::class, 'show'])->name('internal-consumptions.show');
            Route::post('/internal-consumptions/{consumption}/print', [InternalConsumptionController::class, 'print'])->name('internal-consumptions.print');
            Route::post('/internal-consumptions/{consumption}/cancel', [InternalConsumptionController::class, 'cancel'])->name('internal-consumptions.cancel');

            Route::resource('products', ProductController::class)->except(['show', 'destroy']);
            Route::resource('promotions', PromotionController::class)->except(['show', 'destroy']);
            Route::post('/promotions/{promotion}/toggle', [PromotionController::class, 'toggle'])->name('promotions.toggle');
            Route::resource('toppings', ToppingController::class)->except(['show', 'destroy']);
            Route::post('/toppings/{topping}/toggle', [ToppingController::class, 'toggle'])->name('toppings.toggle');
            Route::resource('categories', CategoryController::class)->except(['show', 'destroy']);
            Route::post('/categories/{category}/toggle', [CategoryController::class, 'toggle'])->name('categories.toggle');
            Route::resource('units', UnitController::class)->except(['show', 'destroy']);
            Route::post('/units/initialize', [UnitController::class, 'initialize'])->name('units.initialize');
            Route::post('/units/{unit}/toggle', [UnitController::class, 'toggle'])->name('units.toggle');
            Route::resource('ingredients', IngredientController::class)->except(['show', 'destroy']);
            Route::get('/recipes', [RecipeController::class, 'index'])->name('recipes.index');
            Route::get('/recipes/create', [RecipeController::class, 'create'])->name('recipes.create');
            Route::get('/recipes/{variant}/edit', [RecipeController::class, 'edit'])->name('recipes.edit');
            Route::put('/recipes/{variant}', [RecipeController::class, 'update'])->name('recipes.update');

            Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
            Route::get('/inventory/movements', [InventoryMovementController::class, 'index'])->name('inventory.movements');
            Route::get('/inventory/{item}', [InventoryController::class, 'show'])->name('inventory.show');
            Route::post('/inventory/{item}/operations', [InventoryController::class, 'operate'])->name('inventory.operate');
            Route::put('/inventory/{item}/minimum', [InventoryController::class, 'updateMinimum'])->name('inventory.minimum.update');
            Route::post('/inventory/{item}/batches/{batch}/discard-expired', [InventoryController::class, 'discardExpired'])->name('inventory.batches.discard-expired');

            Route::resource('preparations', PreparationController::class)->except(['destroy']);
            Route::post('/preparations/{preparation}/produce', [PreparationController::class, 'produce'])->name('preparations.produce');
            Route::post('/preparations/{preparation}/productions/{production}/reverse', [PreparationController::class, 'reverse'])->name('preparations.productions.reverse');

            Route::resource('purchases', PurchaseController::class)->except(['destroy']);
            Route::post('/purchases/{purchase}/post', [PurchaseController::class, 'post'])->name('purchases.post');
            Route::post('/purchases/{purchase}/reverse', [PurchaseController::class, 'reverse'])->name('purchases.reverse');

            Route::get('/users', [MembershipController::class, 'index'])->name('memberships.index');
            Route::get('/user-access-logs', UserAccessLogController::class)->name('user-access-logs.index');
            Route::get('/users/create', [MembershipController::class, 'create'])->name('memberships.create');
            Route::post('/users', [MembershipController::class, 'store'])->name('memberships.store');
            Route::get('/users/{membership}/edit', [MembershipController::class, 'edit'])->name('memberships.edit');
            Route::put('/users/{membership}', [MembershipController::class, 'update'])->name('memberships.update');
            Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
            Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
            Route::put('/settings/charge-mode', [SettingsController::class, 'updateChargeMode'])->name('settings.charge-mode');
            Route::post('/settings/printers/{purpose}/test', [SettingsController::class, 'printTest'])->name('settings.printers.test');
        });
    });
});

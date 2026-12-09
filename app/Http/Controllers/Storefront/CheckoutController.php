<?php

namespace App\Http\Controllers\Storefront;

use App\Actions\CreateOnlineOrderRequestAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\OnlineOrderRequest;
use App\Models\OnlineOrderRequest as OnlineRequest;
use App\Services\DeliveryCoverageService;
use App\Services\DeliveryQuoteService;
use App\Services\OnlineCheckoutGuard;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CheckoutController extends Controller
{
    public function confirmation(Request $request): View
    {
        return view('storefront.confirmation', [
            'company' => $request->attributes->get('storefrontCompany'),
            'branch' => $request->attributes->get('storefrontBranch'),
            'demoMode' => (bool) config('storefront.demo_mode', true),
        ]);
    }

    public function store(OnlineOrderRequest $request, CreateOnlineOrderRequestAction $action): JsonResponse
    {
        abort_if(config('storefront.demo_mode', true), 403, 'La tienda está en modo demostración.');
        try {
            if (config('storefront.delivery_payment_preparation_enabled') && $request->validated('fulfillment') === 'delivery') {
                $quote = app(DeliveryQuoteService::class)->validate($request->attributes->get('storefrontBranch'), $request->validated('latitude'), $request->validated('longitude'), $request->validated('quote_token'));
                if ($quote['coverage'] === 'free') {
                    throw ValidationException::withMessages(['fulfillment' => 'Actualiza la página para preparar tu pedido de delivery.']);
                }
            }
            $company = $request->attributes->get('storefrontCompany');
            $branch = $request->attributes->get('storefrontBranch');
            $guardId = app(OnlineCheckoutGuard::class)->forRequest($request, $company, $branch);
            $order = $action->execute($company, $branch, $request->validated(), false, $guardId);
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages(['location_confirmed' => $exception->getMessage()]);
        } catch (QueryException) {
            return response()->json(['message' => 'No se pudo verificar el pedido. Inténtalo de nuevo.'], 503)->header('Cache-Control', 'no-store');
        }

        return response()->json($this->summary($order))->header('Cache-Control', 'no-store');
    }

    public function recover(Request $request): JsonResponse
    {
        $data = $request->validate(['idempotency_key' => ['required', 'uuid:4']]);
        try {
            $guardId = app(OnlineCheckoutGuard::class)->forRequest($request, $request->attributes->get('storefrontCompany'), $request->attributes->get('storefrontBranch'));
            $order = OnlineRequest::query()->forCompany($request->attributes->get('storefrontCompany'))
                ->where('branch_id', $request->attributes->get('storefrontBranch')->id)
                ->where('checkout_guard_id', $guardId)
                ->where('idempotency_key', $data['idempotency_key'])->where('is_fence', false)
                ->whereIn('status', ['pending_confirmation', 'confirmed', 'cancelled'])->firstOrFail();
        } catch (QueryException) {
            return response()->json(['message' => 'No se pudo verificar el pedido. Inténtalo de nuevo.'], 503)->header('Cache-Control', 'no-store');
        }

        return response()->json($this->summary($order))->header('Cache-Control', 'no-store');
    }

    public function resolve(Request $request, CreateOnlineOrderRequestAction $action): JsonResponse
    {
        $data = $request->validate(['idempotency_key' => ['required', 'uuid:4']]);
        try {
            $result = $action->resolve($request->attributes->get('storefrontCompany'), $request->attributes->get('storefrontBranch'), $data['idempotency_key']);
            $guardId = app(OnlineCheckoutGuard::class)->forRequest($request, $request->attributes->get('storefrontCompany'), $request->attributes->get('storefrontBranch'));
        } catch (QueryException) {
            return response()->json(['message' => 'No se pudo verificar el pedido. Inténtalo de nuevo.'], 503)->header('Cache-Control', 'no-store');
        }

        abort_if(! $result->is_fence && (($result->checkout_guard_id === null || (int) $result->checkout_guard_id !== $guardId)
            || ! in_array($result->status, ['pending_confirmation', 'confirmed', 'cancelled'], true)), 404);

        return response()->json($result->is_fence ? ['created' => false] : ['created' => true] + $this->summary($result))->header('Cache-Control', 'no-store');
    }

    private function summary(OnlineRequest $order): array
    {
        return ['code' => $order->publicCode(), 'subtotal' => $order->subtotal, 'fulfillment' => $order->fulfillment,
            'delivery_coverage' => $order->delivery_coverage, 'delivery_distance_m' => $order->delivery_distance_m,
            'delivery_amount' => $order->delivery_amount ?? '0.00', 'total' => $order->total];
    }

    public function show(Request $request): View
    {
        $company = $request->attributes->get('storefrontCompany');
        $branch = $request->attributes->get('storefrontBranch');
        $scopedCookie = 'online_checkout_capability_'.$company->id.'_'.$branch->id;
        $identityRecoveryAvailable = ! config('storefront.demo_mode', true)
            && (config('storefront.delivery_payment_preparation_enabled')
                || $request->cookie($scopedCookie) !== null || $request->cookie('online_checkout_capability') !== null);
        if ($identityRecoveryAvailable) {
            app(OnlineCheckoutGuard::class)->forRequest($request, $company, $branch);
        }
        try {
            $delivery = app(DeliveryCoverageService::class)->origin($request->attributes->get('storefrontBranch'));
        } catch (\DomainException) {
            $delivery = null;
        }

        return view('storefront.checkout', [
            'company' => $request->attributes->get('storefrontCompany'),
            'branch' => $request->attributes->get('storefrontBranch'),
            'demoMode' => (bool) config('storefront.demo_mode', true),
            'identityRecoveryAvailable' => $identityRecoveryAvailable,
            'delivery' => $delivery,
        ]);
    }
}

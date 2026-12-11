<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\OnlineOrderRequestItem;
use App\Services\OnlineCheckoutGuard;
use App\Services\OnlineCheckoutSettlement;
use App\Support\ConfirmedOrderWhatsappMessage;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConfirmedOrderWhatsappController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_if($request->query->count() !== 0, 422);
        abort_if(array_diff(array_keys($request->all()), ['idempotency_key']) !== [], 422);
        $data = $request->validate(['idempotency_key' => ['required', 'uuid:4']]);

        $company = $request->attributes->get('storefrontCompany');
        $branch = $request->attributes->get('storefrontBranch');

        try {
            $guardId = app(OnlineCheckoutGuard::class)->forRequest($request, $company, $branch);
            $orderRow = app(OnlineCheckoutSettlement::class)
                ->authorizedQrQuery($company->id, $branch->id, $guardId, $data['idempotency_key'])
                ->select(
                    'intent.status',
                    'intent.amount as intent_amount',
                    'intent.active_order_id',
                    'intent.confirmed_at',
                    'request.id as request_id',
                    'request.status as request_status',
                    'request.total as request_total',
                    'request.delivery_amount',
                    'request.fulfillment',
                    'request.notes',
                    'pos.status as pos_status',
                    'pos.operational_number',
                    'payment.amount as payment_amount'
                )
                ->selectRaw('CASE WHEN payment.id IS NULL THEN 0 ELSE 1 END AS paid_verified')
                ->first();
        } catch (QueryException) {
            return response()->json(['message' => 'No se pudo verificar el pedido.'], 503)
                ->header('Cache-Control', 'no-store');
        }

        $isServerVerifiedPaid = $orderRow !== null
            && $orderRow->status === 'paid'
            && (bool) $orderRow->paid_verified
            && $orderRow->request_status === 'paid'
            && $orderRow->pos_status === 'paid'
            && $orderRow->active_order_id === null
            && $orderRow->confirmed_at !== null
            && BigDecimal::of($orderRow->intent_amount)->isEqualTo($orderRow->request_total)
            && BigDecimal::of($orderRow->payment_amount)->isEqualTo($orderRow->request_total);

        abort_unless($isServerVerifiedPaid, 404);

        try {
            $items = OnlineOrderRequestItem::query()
                ->where('online_order_request_id', $orderRow->request_id)
                ->orderBy('id')
                ->get(['product_name', 'variant_name', 'quantity', 'subtotal', 'configuration']);
        } catch (QueryException) {
            return response()->json(['message' => 'No se pudo verificar el pedido.'], 503)
                ->header('Cache-Control', 'no-store');
        }

        $whatsappUrl = ConfirmedOrderWhatsappMessage::buildUrl($company, $branch, $orderRow, $items);

        return response()->json([
            'available' => $whatsappUrl !== null,
            'whatsapp_url' => $whatsappUrl,
        ])->header('Cache-Control', 'no-store');
    }
}

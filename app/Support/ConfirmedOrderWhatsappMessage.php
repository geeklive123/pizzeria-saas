<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Company;
use App\Models\InventoryItem;
use Brick\Math\BigDecimal;

class ConfirmedOrderWhatsappMessage
{
    /**
     * Build a prefilled https://wa.me/<number>?text=... URL exclusively from persisted, server-verified order rows.
     *
     * @param  iterable<int, object>  $items
     */
    public static function buildUrl(Company $company, Branch $branch, object $orderRow, iterable $items): ?string
    {
        $footerData = StorefrontFooterData::forStorefront($company, $branch);
        $baseWhatsappUrl = $footerData['whatsapp_url'] ?? null;
        if (! is_string($baseWhatsappUrl) || $baseWhatsappUrl === '') {
            return null;
        }

        $itemsList = is_array($items) ? $items : iterator_to_array($items);

        $orderCode = isset($orderRow->operational_number) && $orderRow->operational_number !== null
            ? '#'.str_pad((string) $orderRow->operational_number, 6, '0', STR_PAD_LEFT)
            : 'WEB-'.str_pad((string) $orderRow->request_id, 6, '0', STR_PAD_LEFT);

        $totalFormatted = (string) BigDecimal::of((string) $orderRow->request_total)->toScale(2);
        $isDelivery = ($orderRow->fulfillment ?? '') === 'delivery';
        $fulfillmentLine = $isDelivery ? '🛵 Entrega: Delivery' : '🏪 Entrega: Recojo en local';

        $componentIds = collect($itemsList)
            ->flatMap(function (object $item): array {
                $config = is_array($item->configuration ?? null) ? $item->configuration : [];
                $components = $config['commercial']['components'] ?? [];

                return is_array($components) ? array_column($components, 'inventory_item_id') : [];
            })
            ->filter()
            ->unique()
            ->values();

        $componentNames = $componentIds->isNotEmpty()
            ? InventoryItem::query()
                ->where('company_id', $company->getKey())
                ->whereIn('id', $componentIds)
                ->pluck('name', 'id')
                ->all()
            : [];

        $lines = [
            "🍕 ¡Hola, {$company->name}!",
            '',
            'Acabo de realizar un pedido desde su tienda online.',
            '',
            "🧾 Pedido: {$orderCode}",
            '✅ Estado: Pago confirmado',
            '💳 Método: QR',
            "💰 Total pagado: Bs {$totalFormatted}",
            $fulfillmentLine,
            '',
            'Mi pedido:',
        ];

        foreach ($itemsList as $item) {
            $lines[] = self::formatItemLine($item, $componentNames);
        }

        if ($isDelivery) {
            $deliveryFormatted = (string) BigDecimal::of((string) ($orderRow->delivery_amount ?? '0'))->toScale(2);
            $lines[] = "• Envío: Bs {$deliveryFormatted}";
        }

        $notes = self::cleanSingleLine((string) ($orderRow->notes ?? ''));
        if ($notes !== '') {
            $lines[] = '';
            $lines[] = "📝 Observaciones: {$notes}";
        }

        $lines[] = '';
        $lines[] = $isDelivery
            ? 'Quisiera coordinar la entrega de mi pedido. ¡Gracias!'
            : 'Quisiera coordinar el recojo de mi pedido en el local. ¡Gracias!';

        $message = implode("\n", $lines);

        return $baseWhatsappUrl.'?text='.rawurlencode($message);
    }

    /**
     * @param  array<int|string, string>  $componentNames
     */
    private static function formatItemLine(object $item, array $componentNames): string
    {
        $qty = UiFormatter::inputQuantity((string) ($item->quantity ?? '1'));
        $productName = trim((string) ($item->product_name ?? 'Producto'));
        $variantName = trim((string) ($item->variant_name ?? ''));
        $subtotal = (string) BigDecimal::of((string) ($item->subtotal ?? '0'))->toScale(2);

        $config = is_array($item->configuration ?? null) ? $item->configuration : [];
        $commercial = is_array($config['commercial'] ?? null) ? $config['commercial'] : [];
        $commercialType = $commercial['type'] ?? null;

        $showVariant = $variantName !== ''
            && mb_strtolower($variantName) !== 'promoción'
            && mb_strtolower($variantName) !== mb_strtolower($productName);

        $title = $showVariant ? "{$productName} ({$variantName})" : $productName;
        $details = [];

        if ($commercialType === 'pizza') {
            $snapshot = is_array($commercial['snapshot'] ?? null) ? $commercial['snapshot'] : [];
            $sections = is_array($snapshot['sections'] ?? null) ? $snapshot['sections'] : [];
            if (count($sections) > 1) {
                $flavors = collect($sections)
                    ->map(fn ($sec) => trim(($sec['fraction'] ?? '').' '.($sec['product'] ?? '')))
                    ->filter()
                    ->implode(' / ');
                if ($flavors !== '') {
                    $details[] = "Sabores: {$flavors}";
                }
            }

            $modifiers = collect($snapshot['modifiers'] ?? []);
            $extras = $modifiers->where('type', 'add')
                ->pluck('name')
                ->map(fn ($n) => trim((string) $n))
                ->filter()
                ->implode(', ');
            if ($extras !== '') {
                $details[] = "Extras: {$extras}";
            }

            $removed = $modifiers->where('type', 'remove')
                ->pluck('name')
                ->map(fn ($n) => trim((string) $n))
                ->filter()
                ->implode(', ');
            if ($removed !== '') {
                $details[] = $removed;
            }
        } elseif ($commercialType === 'promotion') {
            foreach (($commercial['pizzas'] ?? []) as $promoPizza) {
                if (! is_array($promoPizza)) {
                    continue;
                }
                $pSections = is_array($promoPizza['sections'] ?? null) ? $promoPizza['sections'] : [];
                $pFlavor = count($pSections) > 1
                    ? collect($pSections)->map(fn ($s) => trim(($s['fraction'] ?? '').' '.($s['product'] ?? '')))->filter()->implode(' / ')
                    : trim((string) ($pSections[0]['product'] ?? 'Pizza'));
                $pSize = UiFormatter::variantName($pSections[0]['variant'] ?? ($promoPizza['size_key'] ?? ''), $promoPizza['size_key'] ?? null);
                $pMods = collect($promoPizza['modifiers'] ?? []);
                $pAdd = $pMods->where('type', 'add')->pluck('name')->map(fn ($n) => trim((string) $n))->filter()->implode(', ');
                $pRem = $pMods->where('type', 'remove')->pluck('name')->map(fn ($n) => trim((string) $n))->filter()->implode(', ');

                $pizzaDesc = $pFlavor.($pSize ? " ({$pSize})" : '');
                if ($pAdd !== '') {
                    $pizzaDesc .= " + {$pAdd}";
                }
                if ($pRem !== '') {
                    $pizzaDesc .= " [{$pRem}]";
                }
                $details[] = $pizzaDesc;
            }

            foreach (($commercial['components'] ?? []) as $comp) {
                if (! is_array($comp)) {
                    continue;
                }
                $compId = $comp['inventory_item_id'] ?? null;
                if ($compId && isset($componentNames[$compId])) {
                    $compQty = UiFormatter::inputQuantity((string) ($comp['quantity'] ?? '1'));
                    $details[] = "{$compQty} × {$componentNames[$compId]}";
                }
            }
        }

        $detailSuffix = $details !== [] ? ' — '.implode('; ', $details) : '';

        return "• {$qty} × {$title}{$detailSuffix}: Bs {$subtotal}";
    }

    private static function cleanSingleLine(string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($value));

        return is_string($collapsed) ? $collapsed : '';
    }
}

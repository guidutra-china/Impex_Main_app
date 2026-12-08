<?php

namespace App\Filament\Portal\Resources\ProformaInvoiceResource\Widgets;

use App\Domain\Logistics\Enums\ShipmentStatus;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Filament\Portal\Resources\ShipmentResource;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Model;

class PortalShipmentFulfillmentWidget extends Widget
{
    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.shipment-fulfillment';

    protected int|string|array $columnSpan = 'full';

    public ?Model $record = null;

    protected function getViewData(): array
    {
        if (! $this->record instanceof ProformaInvoice) {
            return $this->emptyState();
        }

        $pi = $this->record;
        $pi->loadMissing(['items.product', 'items.shipmentItems.shipment']);

        $items = $pi->items;

        if ($items->isEmpty()) {
            return $this->emptyState();
        }

        $totalQty = 0;
        $totalShipped = 0;
        $pendingCount = 0;

        $countsAsShipped = [ShipmentStatus::IN_TRANSIT, ShipmentStatus::ARRIVED];

        $mappedItems = $items->map(function ($item) use (&$totalQty, &$totalShipped, &$pendingCount, $countsAsShipped) {
            $activeShipmentItems = $item->shipmentItems
                ->filter(fn ($si) => $si->shipment && in_array($si->shipment->status, $countsAsShipped, true));

            $shipped = $activeShipmentItems->sum('quantity');
            $remaining = max(0, $item->quantity - $shipped);

            $totalQty += $item->quantity;
            $totalShipped += $shipped;

            if ($remaining > 0) {
                $pendingCount++;
            }

            $status = match (true) {
                $remaining <= 0 => 'fully_shipped',
                $shipped > 0 => 'partial',
                default => 'pending',
            };

            $refs = $activeShipmentItems
                ->pluck('shipment.reference')
                ->unique()
                ->values()
                ->all();

            return [
                'product_name' => $item->product_name,
                'quantity' => $item->quantity,
                'unit' => $item->unit ?? 'pcs',
                'shipped' => $shipped,
                'remaining' => $remaining,
                'status' => $status,
                'shipment_refs' => $refs,
                'shipment_links' => $activeShipmentItems
                    ->pluck('shipment')
                    ->unique('id')
                    ->mapWithKeys(fn (Shipment $shipment) => [$shipment->reference => $this->shipmentUrl($shipment)])
                    ->filter()
                    ->all(),
            ];
        })->all();

        $totalRemaining = max(0, $totalQty - $totalShipped);
        $progress = $totalQty > 0 ? round(($totalShipped / $totalQty) * 100, 1) : 0;
        $isFullyShipped = $totalRemaining <= 0;

        $fullyShippedCount = collect($mappedItems)->where('status', 'fully_shipped')->count();
        $partialCount = collect($mappedItems)->where('status', 'partial')->count();

        $cards = [
            [
                'label' => __('widgets.fulfillment.total_items'),
                'value' => count($mappedItems),
                'description' => $totalQty.' '.__('widgets.fulfillment.units_total'),
                'icon' => 'heroicon-o-cube',
                'color' => 'primary',
            ],
            [
                'label' => __('widgets.fulfillment.fully_shipped'),
                'value' => $fullyShippedCount.' / '.count($mappedItems),
                'description' => number_format($totalShipped).' '.__('widgets.fulfillment.units_shipped'),
                'icon' => 'heroicon-o-check-circle',
                'color' => $isFullyShipped ? 'success' : ($fullyShippedCount > 0 ? 'info' : 'gray'),
            ],
            [
                'label' => __('widgets.fulfillment.remaining'),
                'value' => number_format($totalRemaining).' '.__('widgets.fulfillment.units'),
                'description' => $pendingCount.' '.__('widgets.fulfillment.items_pending'),
                'icon' => 'heroicon-o-clock',
                'color' => $totalRemaining > 0 ? 'warning' : 'success',
            ],
        ];

        if ($partialCount > 0) {
            $cards[] = [
                'label' => __('widgets.fulfillment.partial_shipments'),
                'value' => $partialCount,
                'description' => __('widgets.fulfillment.items_partially_shipped'),
                'icon' => 'heroicon-o-arrow-path',
                'color' => 'warning',
            ];
        }

        return [
            'cards' => $cards,
            'progress' => $progress,
            'items' => $mappedItems,
            'totals' => [
                'quantity' => $totalQty,
                'shipped' => $totalShipped,
                'remaining' => $totalRemaining,
            ],
            'isFullyShipped' => $isFullyShipped,
            'showFinalizationStatus' => false,
            'pendingItemsCount' => $pendingCount,
        ];
    }

    /**
     * Link para a remessa no Portal, só quando o usuário consegue abri-la:
     * permissão de ver remessas e remessa da própria empresa (a página é
     * restrita ao tenant, então qualquer outra daria 404). Sem isso a
     * referência segue aparecendo como texto.
     */
    private function shipmentUrl(Shipment $shipment): ?string
    {
        $tenant = Filament::getTenant();

        if (! $tenant
            || (int) $shipment->company_id !== (int) $tenant->getKey()
            || ! ShipmentResource::canAccess()) {
            return null;
        }

        return ShipmentResource::getUrl('view', ['record' => $shipment], panel: 'portal', tenant: $tenant);
    }

    private function emptyState(): array
    {
        return [
            'cards' => [],
            'progress' => null,
            'items' => [],
            'totals' => ['quantity' => 0, 'shipped' => 0, 'remaining' => 0],
            'isFullyShipped' => false,
            'showFinalizationStatus' => false,
            'pendingItemsCount' => 0,
        ];
    }
}

<?php

namespace App\Domain\Financial\Observers;

use App\Domain\Financial\Actions\SyncDueDatesAction;
use App\Domain\Financial\Models\DebitNote;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\Planning\Models\ShipmentPlan;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Model;

/** Mudou a data que serve de base para vencimentos: recalcula as parcelas. */
class DueDateBaseObserver
{
    private const BASE_COLUMNS = [
        Shipment::class => ['etd', 'eta', 'actual_departure', 'actual_arrival', 'transport_mode', 'issue_date'],
        ProformaInvoice::class => ['issue_date'],
        PurchaseOrder::class => ['issue_date', 'expected_delivery_date', 'proforma_invoice_id'],
        DebitNote::class => ['due_date', 'issued_at'],
        ShipmentPlan::class => ['shipment_id', 'planned_shipment_date', 'planned_eta'],
    ];

    private static bool $muted = false;

    /** Muda datas sem mexer nos vencimentos; quem chama recalcula depois. */
    public static function withoutSync(callable $callback): mixed
    {
        $previous = self::$muted;
        self::$muted = true;

        try {
            return $callback();
        } finally {
            self::$muted = $previous;
        }
    }

    public function updated(Model $model): void
    {
        if (! self::$muted && $model->wasChanged(self::BASE_COLUMNS[$model::class] ?? [])) {
            app(SyncDueDatesAction::class)->forModel($model);
        }
    }
}

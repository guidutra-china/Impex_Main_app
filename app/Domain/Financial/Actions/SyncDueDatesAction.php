<?php

namespace App\Domain\Financial\Actions;

use App\Domain\Financial\Enums\PaymentScheduleStatus;
use App\Domain\Financial\Models\AdditionalCost;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Financial\Support\DueDateResolver;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\Planning\Models\ShipmentPlan;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Recalcula o vencimento das parcelas em aberto pela regra única
 * (DueDateResolver). Parcela paga, dispensada, crédito ou com data travada à
 * mão nunca é tocada; valor, status e alocações também não.
 */
class SyncDueDatesAction
{
    public function __construct(private readonly DueDateResolver $resolver) {}

    /**
     * @param  array<int, int>  $except  parcelas a deixar como estão
     * @return array<int, array{before: ?string, before_estimated: bool, after: ?string, after_estimated: bool}> por id
     */
    public function all(array $except = []): array
    {
        return $this->sync(fn (Builder $query) => $query->whereNotIn('id', $except));
    }

    /** Parcelas afetadas pela mudança de data de um documento. */
    public function forModel(Model $model): array
    {
        return $this->sync(function (Builder $query) use ($model) {
            if ($model instanceof Shipment) {
                return $query->where(fn (Builder $q) => $q
                    ->where(fn (Builder $own) => $own
                        ->where('payable_type', $model->getMorphClass())
                        ->where('payable_id', $model->getKey()))
                    ->orWhere('shipment_id', $model->getKey())
                    ->orWhereHas('shipmentPlan', fn (Builder $plan) => $plan->where('shipment_id', $model->getKey())));
            }

            if ($model instanceof ShipmentPlan) {
                return $query->where('shipment_plan_id', $model->getKey());
            }

            $query->where(function (Builder $q) use ($model) {
                $q->where(fn (Builder $own) => $own
                    ->where('payable_type', $model->getMorphClass())
                    ->where('payable_id', $model->getKey()));

                // A entrega prevista da PO também estima as parcelas da PI.
                if ($model instanceof PurchaseOrder && $model->proforma_invoice_id) {
                    $q->orWhere(fn (Builder $pi) => $pi
                        ->where('payable_type', (new ProformaInvoice)->getMorphClass())
                        ->where('payable_id', $model->proforma_invoice_id));
                }
            });

            return $query;
        });
    }

    /** Custos de uma PI/PO vencem com a última etapa: refaz quando ela muda. */
    public function costsOf(string $payableType, int $payableId): array
    {
        return $this->sync(fn (Builder $query) => $query
            ->where('payable_type', $payableType)
            ->where('payable_id', $payableId)
            ->where('source_type', AdditionalCost::class));
    }

    private function sync(callable $scope): array
    {
        return DB::transaction(function () use ($scope) {
            $before = $this->snapshot($scope($this->open()));

            // Etapas primeiro: os custos do documento dependem delas.
            foreach ([true, false] as $stages) {
                $query = $scope($this->open());
                $stages ? $query->whereNull('source_type') : $query->whereNotNull('source_type');

                foreach ($query->orderBy('id')->get() as $item) {
                    $due = $this->resolver->resolve($item);

                    if ($due !== null) {
                        $item->applyDueDate($due);
                    }
                }
            }

            $after = $this->snapshot(PaymentScheduleItem::query()->whereKey(array_keys($before)));

            $changes = [];
            foreach ($before as $id => $old) {
                $new = $after[$id] ?? $old;

                if ($old !== $new) {
                    $changes[$id] = [
                        'before' => $old['date'],
                        'before_estimated' => $old['estimated'],
                        'after' => $new['date'],
                        'after_estimated' => $new['estimated'],
                    ];
                }
            }

            return $changes;
        });
    }

    private function open(): Builder
    {
        return PaymentScheduleItem::query()
            ->where('is_credit', false)
            ->whereNull('due_date_locked_at')
            ->whereNotIn('status', [
                PaymentScheduleStatus::PAID->value,
                PaymentScheduleStatus::WAIVED->value,
            ]);
    }

    /** @return array<int, array{date: ?string, estimated: bool}> */
    private function snapshot(Builder $query): array
    {
        return $query
            ->get(['id', 'due_date', 'due_date_is_estimated'])
            ->mapWithKeys(fn (PaymentScheduleItem $item) => [$item->id => [
                'date' => $item->due_date?->toDateString(),
                'estimated' => (bool) $item->due_date_is_estimated,
            ]])
            ->all();
    }
}

<?php

namespace App\Domain\Financial\Actions;

use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Financial\Support\DueDateResolver;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Define o vencimento à mão (e trava) ou devolve a parcela ao cálculo
 * automático. A parcela da PI e o espelho dela no embarque são o mesmo
 * dinheiro, então andam juntas.
 */
class SetManualDueDateAction
{
    public function __construct(private readonly DueDateResolver $resolver) {}

    public function lock(PaymentScheduleItem $item, mixed $date, ?int $userId = null): void
    {
        $this->each($item, fn (PaymentScheduleItem $row) => $row->update([
            'due_date' => CarbonImmutable::parse($date)->toDateString(),
            'due_date_is_estimated' => false,
            'due_date_locked_at' => now(),
            'due_date_locked_by' => $userId,
        ]));
    }

    public function unlock(PaymentScheduleItem $item): void
    {
        $this->each($item, function (PaymentScheduleItem $row) {
            $row->update(['due_date_locked_at' => null, 'due_date_locked_by' => null]);

            if (($due = $this->resolver->resolve($row)) !== null) {
                $row->applyDueDate($due);
            }
        });
    }

    private function each(PaymentScheduleItem $item, callable $callback): void
    {
        DB::transaction(fn () => $this->counterparts($item)
            ->prepend($item)
            ->each($callback));
    }

    /** @return Collection<int, PaymentScheduleItem> */
    private function counterparts(PaymentScheduleItem $item): Collection
    {
        if ($item->source_type !== null || $item->payment_term_stage_id === null || $item->shipment_id === null) {
            return collect();
        }

        $query = PaymentScheduleItem::query()
            ->whereKeyNot($item->getKey())
            ->whereNull('source_type')
            ->where('payment_term_stage_id', $item->payment_term_stage_id);

        if ($item->payable_type === ProformaInvoice::class) {
            return $query
                ->where('payable_type', Shipment::class)
                ->where('payable_id', $item->shipment_id)
                ->where('label', 'LIKE', '%/ '.$item->payable?->reference.']%')
                ->get();
        }

        if ($item->payable_type === Shipment::class
            && preg_match('#/\s*(PI-[\w-]+)\]#', (string) $item->label, $match)) {
            return $query
                ->where('payable_type', ProformaInvoice::class)
                ->where('shipment_id', $item->payable_id)
                ->whereHasMorph('payable', [ProformaInvoice::class], fn ($q) => $q->where('reference', $match[1]))
                ->get();
        }

        return collect();
    }
}

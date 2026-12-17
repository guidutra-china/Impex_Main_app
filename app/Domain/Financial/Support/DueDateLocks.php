<?php

namespace App\Domain\Financial\Support;

use App\Domain\Financial\Models\PaymentScheduleItem;

/**
 * Regenerar um cronograma apaga e recria as parcelas sem pagamento. Este
 * wrapper devolve às recriadas a data que tinha sido definida à mão.
 */
final class DueDateLocks
{
    private static bool $active = false;

    public static function preserve(callable $callback): mixed
    {
        // Regenerações chamam umas às outras: só a de fora precisa guardar.
        if (self::$active) {
            return $callback();
        }

        $locked = PaymentScheduleItem::query()->whereNotNull('due_date_locked_at')->get();

        if ($locked->isEmpty()) {
            return $callback();
        }

        self::$active = true;

        try {
            $result = $callback();
        } finally {
            self::$active = false;
        }

        $surviving = PaymentScheduleItem::query()->whereKey($locked->modelKeys())->pluck('id')->flip();

        $locked
            ->reject(fn (PaymentScheduleItem $item) => $surviving->has($item->id))
            ->each(fn (PaymentScheduleItem $item) => self::restore($item));

        return $result;
    }

    private static function restore(PaymentScheduleItem $old): void
    {
        $recreated = PaymentScheduleItem::query()
            ->where('payable_type', $old->payable_type)
            ->where('payable_id', $old->payable_id)
            ->where('payment_term_stage_id', $old->payment_term_stage_id)
            ->where('source_type', $old->source_type)
            ->where('source_id', $old->source_id)
            ->whereNull('due_date_locked_at')
            ->get();

        $same = $recreated->filter(fn (PaymentScheduleItem $item) => $item->shipment_id === $old->shipment_id
            && ($old->shipment_id === null || $item->label === $old->label));

        // O saldo [remaining] inteiro virou parcela de embarque: a data
        // combinada continua valendo para ela.
        $targets = $same->isEmpty() && $old->shipment_id === null
            ? $recreated->where('id', '>', $old->id)
            : $same;

        $targets->each(fn (PaymentScheduleItem $item) => $item->update([
            'due_date' => $old->due_date,
            'due_date_is_estimated' => false,
            'due_date_locked_at' => $old->due_date_locked_at,
            'due_date_locked_by' => $old->due_date_locked_by,
        ]));
    }
}

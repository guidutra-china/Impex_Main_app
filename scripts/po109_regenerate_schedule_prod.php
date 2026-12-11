<?php

// PO-2026-00109 — cronograma gerado em 2026-12-11 09:53 (ao definir a condição de pagamento) com o
// custo da época (79.399,00); os ajustes posteriores de custo/ASA levaram a PO a 77.340,80 sem
// regenerar o cronograma da PO. Regenera (GeneratePaymentScheduleAction::regenerate).
// Aborta se houver alocação/pagamento nas parcelas.
// Uso: DRY=1 php artisan tinker scripts/po109_regenerate_schedule_prod.php   (simula, desfaz no fim)
//      DRY=0 php artisan tinker scripts/po109_regenerate_schedule_prod.php   (grava)

use App\Domain\Financial\Actions\GeneratePaymentScheduleAction;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use Illuminate\Support\Facades\DB;

$dry = getenv('DRY') !== '0';

$po = PurchaseOrder::where('reference', 'PO-2026-00109')->firstOrFail();
$rows = fn () => PaymentScheduleItem::where('payable_type', $po->getMorphClass())->where('payable_id', $po->id)->orderBy('sort_order')->get();
$show = function ($title) use ($rows) {
    echo "{$title}\n";
    $sum = 0;
    foreach ($rows() as $s) {
        $sum += $s->is_credit ? 0 : $s->amount;
        printf("  %-40s %12s %s%s\n", $s->label, number_format($s->amount / 1e4, 2), $s->status->value ?? $s->status, $s->is_credit ? ' (crédito)' : '');
    }
    echo '  soma parcelas: '.number_format($sum / 1e4, 2)."\n";
};

echo "PO {$po->reference} custo=".number_format($po->total / 1e4, 2)."\n";
echo $dry ? "*** DRY RUN — tudo será desfeito no fim ***\n" : "*** GRAVANDO ***\n";
$show('Antes:');

foreach ($rows() as $s) {
    if ($s->allocations()->exists() || method_exists($s, 'creditAllocations') && $s->creditAllocations()->exists()) {
        throw new RuntimeException("Parcela '{$s->label}' tem alocação — abortado, conferir à mão.");
    }
}

try {
    DB::transaction(function () use ($po, $show, $rows, $dry) {
        app(GeneratePaymentScheduleAction::class)->regenerate($po->fresh());
        $show('Depois:');
        $sum = $rows()->where('is_credit', false)->sum('amount');
        if ((int) $sum !== (int) $po->fresh('items')->total) {
            throw new RuntimeException('Soma das parcelas ≠ custo da PO — abortado.');
        }
        if ($dry) {
            throw new RuntimeException('__DRY__');
        }
    });
    echo "\nOK — gravado.\n";
} catch (RuntimeException $e) {
    if ($e->getMessage() !== '__DRY__') {
        throw $e;
    }
    echo "\nDRY RUN OK — transação desfeita.\n";
}

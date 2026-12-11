<?php

// PO-2026-00108 (STO) — condição de pagamento "30% Deposit - 70% before ship" (payment_terms.id 2,
// a mesma da PO-107/109) e geração do cronograma (botão "Regenerar" da UI:
// GeneratePaymentScheduleAction::regenerate — execute() não gera nada quando já existe item, e o
// crédito do desconto 2% conta como item). O crédito é preservado (regenerate só mexe em source_type nulo).
// Uso: DRY=1 php artisan tinker scripts/po108_payment_term_prod.php   (simula, desfaz no fim)
//      DRY=0 php artisan tinker scripts/po108_payment_term_prod.php   (grava)

use App\Domain\Financial\Actions\GeneratePaymentScheduleAction;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use App\Domain\Settings\Models\PaymentTerm;
use Illuminate\Support\Facades\DB;

$dry = getenv('DRY') !== '0';

$term = PaymentTerm::with('stages')->findOrFail(2);
$stages = $term->stages->sortBy('sort_order')->map(fn ($s) => $s->percentage.'/'.($s->calculation_base->value ?? $s->calculation_base))->implode(' + ');
if ($stages !== '30/order_date + 70/before_shipment') {
    throw new RuntimeException("Condição #2 '{$term->name}' tem estágios {$stages} — abortado.");
}

$po = PurchaseOrder::where('reference', 'PO-2026-00108')->firstOrFail();
$rows = fn () => PaymentScheduleItem::where('payable_type', $po->getMorphClass())->where('payable_id', $po->id)->orderBy('is_credit')->orderBy('sort_order')->get();
$show = function ($title) use ($rows) {
    echo "{$title}\n";
    foreach ($rows() as $s) {
        printf("  %-55s %10s %s%s\n", $s->label, number_format($s->amount / 1e4, 2), $s->status->value ?? $s->status, $s->is_credit ? ' (crédito)' : '');
    }
};

echo "PO {$po->reference} custo=".number_format($po->total / 1e4, 2).' condição atual='.($po->payment_term_id ?? '—')." → #{$term->id} {$term->name}\n";
echo $dry ? "*** DRY RUN — tudo será desfeito no fim ***\n" : "*** GRAVANDO ***\n";
$show('Antes:');

if ((int) $po->payment_term_id === $term->id && $rows()->where('is_credit', false)->isNotEmpty()) {
    echo "Já aplicado — nada a fazer.\n";

    return;
}
if ($po->payment_term_id !== null && (int) $po->payment_term_id !== $term->id) {
    throw new RuntimeException("PO já tem outra condição ({$po->payment_term_id}) — abortado.");
}

try {
    DB::transaction(function () use ($po, $term, $show, $rows, $dry) {
        $po->payment_term_id = $term->id;
        $po->save();
        app(GeneratePaymentScheduleAction::class)->regenerate($po->fresh());
        $show('Depois:');

        $sum = (int) $rows()->where('is_credit', false)->sum('amount');
        $credit = (int) $rows()->where('is_credit', true)->sum('amount');
        if ($sum !== (int) $po->fresh('items')->total || $credit !== 1406600) {
            throw new RuntimeException('Parcelas '.($sum / 1e4).' / crédito '.($credit / 1e4).' inesperados — abortado.');
        }
        printf("Parcelas %s − crédito %s = %s a pagar\n", number_format($sum / 1e4, 2), number_format($credit / 1e4, 2), number_format(($sum - $credit) / 1e4, 2));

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

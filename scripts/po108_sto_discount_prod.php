<?php

// PO-2026-00108 (Xingtai Boshuo / STO, PI-2026-00116) — desconto de 2% do fornecedor conforme
// invoice QS20251127J01 (7.033,00 → 6.892,34). Mesmo caminho do botão "Lançar desconto" da PO
// (CreatePoDiscountAction): custo DISCOUNT na PI, billable SUPPLIER, crédito ancorado na PO.
// Confere antes que custos/quantidades da PO batem com a invoice (total 7.033,00).
// Uso: DRY=1 php artisan tinker scripts/po108_sto_discount_prod.php   (simula, desfaz no fim)
//      DRY=0 php artisan tinker scripts/po108_sto_discount_prod.php   (grava)

use App\Domain\Financial\Actions\CreatePoDiscountAction;
use App\Domain\Financial\Enums\AdditionalCostType;
use App\Domain\Financial\Models\AdditionalCost;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use Illuminate\Support\Facades\DB;

$dry = getenv('DRY') !== '0';

const PO108_EXPECTED_TOTAL = 70330000; // USD 7.033,00
const PO108_DISCOUNT = 1406600;        // 2% = USD 140,66
$description = 'Desconto 2% — invoice STO QS20251127J01';

$po = PurchaseOrder::where('reference', 'PO-2026-00108')->firstOrFail();
$pi = $po->proformaInvoice;
echo "PO {$po->reference} status=".($po->status->value ?? $po->status).' custo='.number_format($po->total / 1e4, 2)." | PI {$pi->reference}\n";
echo $dry ? "*** DRY RUN — tudo será desfeito no fim ***\n" : "*** GRAVANDO ***\n";

if ((int) $po->total !== PO108_EXPECTED_TOTAL) {
    throw new RuntimeException('Total da PO '.number_format($po->total / 1e4, 2).' ≠ 7.033,00 da invoice — abortado.');
}
if ((int) round($po->total * 0.02) !== PO108_DISCOUNT) {
    throw new RuntimeException('2% não dá 140,66 — abortado.');
}

$existing = AdditionalCost::query()
    ->where('costable_type', $pi->getMorphClass())->where('costable_id', $pi->id)
    ->where('cost_type', AdditionalCostType::DISCOUNT->value)
    ->where('supplier_company_id', $po->supplier_company_id)
    ->get();

try {
    DB::transaction(function () use ($po, $pi, $existing, $description, $dry) {
        if ($existing->isNotEmpty()) {
            foreach ($existing as $c) {
                printf("Já existe desconto #%d: %s %s (%s)\n", $c->id, $c->currency_code, number_format($c->amount / 1e4, 2), $c->description);
            }
            if ($existing->count() === 1 && abs((int) $existing->first()->amount) === PO108_DISCOUNT) {
                echo "Já aplicado — nada a fazer.\n";

                return;
            }
            throw new RuntimeException('Desconto do fornecedor já existe com outro valor — abortado, conferir à mão.');
        }

        $cost = app(CreatePoDiscountAction::class)->execute($po, PO108_DISCOUNT, $description, 2.0);
        printf("Desconto lançado: custo #%d %s %s (billable %s, fornecedor #%d)\n", $cost->id, $cost->currency_code,
            number_format($cost->amount / 1e4, 2), $cost->billable_to->value ?? $cost->billable_to, $cost->supplier_company_id);

        $credits = PaymentScheduleItem::where('source_type', $cost->getMorphClass())->where('source_id', $cost->id)->get();
        if ($credits->isEmpty()) {
            throw new RuntimeException('Nenhuma parcela de crédito gerada — abortado.');
        }
        foreach ($credits as $s) {
            printf("Crédito: %s #%d | %-40s %s %s credit=%d %s\n", class_basename($s->payable_type), $s->payable_id, $s->label,
                $s->currency_code, number_format($s->amount / 1e4, 2), $s->is_credit, $s->status->value ?? $s->status);
            if ($s->payable_type !== $po->getMorphClass() || (int) $s->payable_id !== $po->id) {
                throw new RuntimeException('Crédito não ancorou na PO-108 — abortado.');
            }
        }
        printf("PO-108: %s − %s = %s a pagar\n", number_format($po->total / 1e4, 2),
            number_format(PO108_DISCOUNT / 1e4, 2), number_format(($po->total - PO108_DISCOUNT) / 1e4, 2));
        echo 'PI total (venda) inalterado: '.number_format($pi->fresh('items')->total / 1e4, 2)."\n";

        if ($dry) {
            throw new RuntimeException('__DRY__');
        }
    });
    echo "\nOK — concluído.\n";
} catch (RuntimeException $e) {
    if ($e->getMessage() !== '__DRY__') {
        throw $e;
    }
    echo "\nDRY RUN OK — transação desfeita.\n";
}

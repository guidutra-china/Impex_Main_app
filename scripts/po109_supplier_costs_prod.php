<?php

// PO-2026-00109 (Shenlong, PI-2026-00116) — custos unitários conforme a PI do fornecedor
// 26102401Y (2026-10-24). Quantidades NÃO mudam (seguem a PI-116). Atualiza o custo na
// linha da PO e na linha de origem da PI (unit_cost; a regeração da PO copia dela).
// Preço de venda da PI não é alterado.
// Uso: DRY=1 php artisan tinker scripts/po109_supplier_costs_prod.php   (simula)
//      DRY=0 php artisan tinker scripts/po109_supplier_costs_prod.php   (grava)

use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use Illuminate\Support\Facades\DB;

$dry = getenv('DRY') !== '0';

// descrição exata => [custo atual, custo novo] (escala 10000)
$costs = [
    'Agricultural Chain CA2060 8x8 48 Links (7AUE)' => [58000, 59500],
    'Agricultural Chain CA2060 8x8 64 Links' => [80900, 79500],
    'Roller Chain ASA 40-2 Duplex' => [99200, 98200],
    'Agricultural Chain CA555 6x6 48 Links' => [97900, 96000],
    'CA550K1F9X92L（AH231006）' => [1560000, 1520000],
];

$po = PurchaseOrder::where('reference', 'PO-2026-00109')->firstOrFail();
$st = $po->status->value ?? $po->status;
echo "PO {$po->reference} status={$st} linhas={$po->items->count()} custo=".number_format($po->total / 1e4, 2)."\n";
echo $dry ? "*** DRY RUN — nada será gravado ***\n" : "*** GRAVANDO ***\n";

$plan = [];
foreach ($costs as $desc => [$from, $to]) {
    $hits = $po->items->filter(fn ($i) => $i->description === $desc);
    if ($hits->count() !== 1) {
        throw new RuntimeException("'{$desc}': esperava 1 linha na PO, achei {$hits->count()} — abortado, nada gravado.");
    }
    $poi = $hits->first();
    $pii = $poi->proformaInvoiceItem ?? throw new RuntimeException("'{$desc}': linha da PO sem vínculo com a PI — abortado.");

    if ((int) $poi->unit_cost === $to && (int) $pii->unit_cost === $to) {
        printf("%-48s já em %.4f\n", $desc, $to / 1e4);

        continue;
    }
    foreach (['PO' => $poi, 'PI' => $pii] as $lbl => $row) {
        if (! in_array((int) $row->unit_cost, [$from, $to], true)) {
            throw new RuntimeException("'{$desc}': custo {$lbl} = ".($row->unit_cost / 1e4).', esperava '.($from / 1e4).' — abortado.');
        }
    }
    $plan[] = [$poi, $pii, $to];
    printf("%-48s qtd %5d %-3s | custo %.4f → %.4f | total %10s → %10s\n", $desc, $poi->quantity, $poi->unit,
        $from / 1e4, $to / 1e4, number_format($poi->quantity * $from / 1e4, 2), number_format($poi->quantity * $to / 1e4, 2));
}

if (! $dry && $plan) {
    DB::transaction(function () use ($plan) {
        foreach ($plan as [$poi, $pii, $to]) {
            $poi->unit_cost = $to;
            $poi->save();
            $pii->unit_cost = $to;
            $pii->save();
        }
    });
}

$po = $po->fresh('items');
echo ($dry ? 'Custo da PO (inalterado): ' : 'OK — custo da PO agora: ').number_format($po->total / 1e4, 2)."\n";

<?php

// PI-2026-00116 — alinha PI e POs à planilha "PI-2026-00116-v1 (1).xlsx" (2026-12-11):
//  • remove 5 linhas de esteiras (posições 40, 41, 42, 43 e 46 da PI);
//  • CA550K1F9X92L (AH231006) da posição 47: 10 → 5 pcs, na PI e na PO.
// Apagar a linha da PI apaga a linha da PO pelo hook deleting do ProformaInvoiceItem
// (PO em rascunho, sem embarque). Cronograma da PI regenerado no fim.
// Tudo roda numa transação; DRY=1 (padrão) desfaz no fim, DRY=0 grava.
// Uso: DRY=1 php artisan tinker scripts/pi116_align_to_sheet_prod.php
//      DRY=0 php artisan tinker scripts/pi116_align_to_sheet_prod.php

use App\Domain\Financial\Actions\GeneratePaymentScheduleAction;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Models\PurchaseOrderItem;
use Illuminate\Support\Facades\DB;

$dry = getenv('DRY') !== '0';

const PI116_EXPECTED_LINES = 42;
const PI116_EXPECTED_TOTAL = 1072315600; // USD 107.231,56 em escala 10000

// [sort_order, descrição exata, quantidade atual]
$deletes = [
    [41, 'CA550K1F9X92L（AH231006）', 10],
    [42, 'CA550K19 6X6 C/91ELOS 03EM 02RED（Φ8.5）', 5],
    [43, 'CA557K54 2X4X5X6 C/87ELOS 01EME 03RED furo 10mm', 10],
    [45, 'CA557K1F10X91L（AXE27247）', 10],
    [48, 'CA550K19 6X6 C/91ELOS 03EM 02RED（Φ8.5）', 10],
];
$update = [49, 'CA550K1F9X92L（AH231006）', 10, 5];

$pi = ProformaInvoice::where('reference', 'PI-2026-00116')->firstOrFail();
echo "PI {$pi->reference} id={$pi->id} status=".($pi->status->value ?? $pi->status)
    .' linhas='.$pi->items->count().' total='.number_format($pi->total / 1e4, 2)."\n";
echo $dry ? "*** DRY RUN — tudo será desfeito no fim ***\n" : "*** GRAVANDO ***\n";

$find = function (int $sort, string $desc) use ($pi) {
    $hits = $pi->items()->where('sort_order', $sort)->where('description', $desc)->get();
    if ($hits->count() > 1) {
        throw new RuntimeException("sort {$sort} '{$desc}': {$hits->count()} linhas — abortado.");
    }

    return $hits->first();
};

try {
    DB::transaction(function () use ($pi, $deletes, $update, $find, $dry) {
        foreach ($deletes as [$sort, $desc, $qty]) {
            $item = $find($sort, $desc);
            if (! $item) {
                printf("remover  #%d %-50s já removida\n", $sort, $desc);

                continue;
            }
            if ((int) $item->quantity !== $qty) {
                throw new RuntimeException("sort {$sort} '{$desc}': esperava {$qty}, achei {$item->quantity} — abortado.");
            }
            if ($item->shipmentItems()->exists()) {
                throw new RuntimeException("sort {$sort} '{$desc}': tem embarque — abortado.");
            }
            $poItems = PurchaseOrderItem::where('proforma_invoice_item_id', $item->id)->with('purchaseOrder')->get();
            foreach ($poItems as $poi) {
                $st = $poi->purchaseOrder->status->value ?? $poi->purchaseOrder->status;
                if (! in_array($st, ['draft', 'sent'], true)) {
                    throw new RuntimeException("PO {$poi->purchaseOrder->reference} status {$st} — hook não apagaria a linha; abortado.");
                }
            }
            $item->delete();
            if (PurchaseOrderItem::whereIn('id', $poItems->pluck('id'))->exists()) {
                throw new RuntimeException("linha de PO de '{$desc}' não foi apagada — abortado.");
            }
            printf("remover  #%d %-50s %5d pcs | PO: %s\n", $sort, $desc, $qty,
                $poItems->map(fn ($p) => $p->purchaseOrder->reference)->implode(', ') ?: '—');
        }

        [$sort, $desc, $from, $to] = $update;
        $item = $find($sort, $desc) ?? throw new RuntimeException("sort {$sort} '{$desc}' não encontrada — abortado.");
        $poItems = PurchaseOrderItem::where('proforma_invoice_item_id', $item->id)->with('purchaseOrder')->get();
        if ($poItems->count() !== 1) {
            throw new RuntimeException("'{$desc}': esperava 1 linha de PO, achei {$poItems->count()} — abortado.");
        }
        $poi = $poItems->first();
        if ((int) $item->quantity === $to && (int) $poi->quantity === $to) {
            printf("alterar  #%d %-50s já em %d pcs\n", $sort, $desc, $to);
        } else {
            if ((int) $item->quantity !== $from && (int) $item->quantity !== $to) {
                throw new RuntimeException("'{$desc}': PI com {$item->quantity}, esperava {$from} — abortado.");
            }
            $item->quantity = $to;
            $item->save();
            $poi->quantity = $to;
            $poi->save();
            printf("alterar  #%d %-50s %d → %d pcs (PI e %s)\n", $sort, $desc, $from, $to, $poi->purchaseOrder->reference);
        }

        // Verificação final — PI
        $pi->refresh()->load('items');
        if ($pi->items->count() !== PI116_EXPECTED_LINES || (int) $pi->total !== PI116_EXPECTED_TOTAL) {
            throw new RuntimeException('PI ficou com '.$pi->items->count().' linhas / '.number_format($pi->total / 1e4, 2).' — abortado.');
        }

        // Verificação final — cada linha da PI tem exatamente 1 linha de PO com mesma qtd/produto/unidade
        foreach ($pi->items as $i) {
            $p = PurchaseOrderItem::where('proforma_invoice_item_id', $i->id)->get();
            if ($p->count() !== 1 || (int) $p[0]->quantity !== (int) $i->quantity
                || $p[0]->product_id !== $i->product_id || $p[0]->unit !== $i->unit) {
                throw new RuntimeException("PO não bate com a linha #{$i->sort_order} '{$i->description}' — abortado.");
            }
        }

        app(GeneratePaymentScheduleAction::class)->regenerate($pi->fresh());

        echo "\nPI: {$pi->items->count()} linhas, total ".number_format($pi->total / 1e4, 2)."\n";
        foreach ($pi->purchaseOrders()->with('items')->get() as $po) {
            printf("%s: %d linhas, custo %s\n", $po->reference, $po->items->count(), number_format($po->total / 1e4, 2));
        }
        PaymentScheduleItem::where('payable_type', ProformaInvoice::class)->where('payable_id', $pi->id)
            ->orderBy('sort_order')->get()
            ->each(fn ($s) => printf("Cronograma: %-28s %12s %s\n", $s->label, number_format($s->amount / 1e4, 2), $s->status->value ?? $s->status));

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

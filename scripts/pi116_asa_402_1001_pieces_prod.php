<?php

// PI-2026-00116 / PO-2026-00109 — ASA 40-2 e ASA 100-1 estavam em "m" com preço (venda e custo)
// por peça de 5 m. Converte para peças: unidade pcs, quantidade ÷ 5, preços mantidos.
// Atualiza a linha da PI e a linha da PO vinculada; regenera o cronograma da PI.
// Uso: DRY=1 php artisan tinker scripts/pi116_asa_402_1001_pieces_prod.php   (simula, desfaz no fim)
//      DRY=0 php artisan tinker scripts/pi116_asa_402_1001_pieces_prod.php   (grava)

use App\Domain\Financial\Actions\GeneratePaymentScheduleAction;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Models\PurchaseOrderItem;
use Illuminate\Support\Facades\DB;

$dry = getenv('DRY') !== '0';

// descrição exata => metros atuais
$chains = [
    'Roller Chain ASA 40-2 Duplex' => 100,
    'Roller Chain ASA 100-1 Simplex' => 50,
];

$pi = ProformaInvoice::where('reference', 'PI-2026-00116')->firstOrFail();
echo "PI {$pi->reference} total antes=".number_format($pi->total / 1e4, 2)."\n";
echo $dry ? "*** DRY RUN — tudo será desfeito no fim ***\n" : "*** GRAVANDO ***\n";

try {
    DB::transaction(function () use ($pi, $chains, $dry) {
        $changed = false;
        foreach ($chains as $desc => $meters) {
            $hits = $pi->items->filter(fn ($i) => $i->description === $desc);
            if ($hits->count() !== 1) {
                throw new RuntimeException("'{$desc}': esperava 1 linha na PI, achei {$hits->count()} — abortado.");
            }
            $pii = $hits->first();
            $pois = PurchaseOrderItem::where('proforma_invoice_item_id', $pii->id)->with('purchaseOrder')->get();
            if ($pois->count() !== 1) {
                throw new RuntimeException("'{$desc}': esperava 1 linha de PO, achei {$pois->count()} — abortado.");
            }
            $poi = $pois->first();
            $pieces = intdiv($meters, 5);

            if ($pii->unit === 'pcs' && (int) $pii->quantity === $pieces && $poi->unit === 'pcs' && (int) $poi->quantity === $pieces) {
                printf("%-32s já aplicado (%d pcs)\n", $desc, $pieces);

                continue;
            }
            foreach (['PI' => $pii, 'PO' => $poi] as $lbl => $row) {
                if ($row->unit !== 'm' || (int) $row->quantity !== $meters) {
                    throw new RuntimeException("'{$desc}' {$lbl}: esperava {$meters} m, achei {$row->quantity} {$row->unit} — abortado.");
                }
            }
            if ($poi->shipmentItems()->exists() || $pii->shipmentItems()->exists()) {
                throw new RuntimeException("'{$desc}': tem embarque — abortado.");
            }

            printf("%-32s %3d m → %2d pcs | venda %.4f: %8s → %8s | custo %.4f: %8s → %8s (%s)\n",
                $desc, $meters, $pieces,
                $pii->unit_price / 1e4, number_format($meters * $pii->unit_price / 1e4, 2), number_format($pieces * $pii->unit_price / 1e4, 2),
                $poi->unit_cost / 1e4, number_format($meters * $poi->unit_cost / 1e4, 2), number_format($pieces * $poi->unit_cost / 1e4, 2),
                $poi->purchaseOrder->reference);

            foreach ([$pii, $poi] as $row) {
                $row->unit = 'pcs';
                $row->quantity = $pieces;
                $row->save();
            }
            $changed = true;
        }

        if ($changed) {
            app(GeneratePaymentScheduleAction::class)->regenerate($pi->fresh());
        }

        $pi->refresh()->load('items');
        echo "\nPI total: ".number_format($pi->total / 1e4, 2)."\n";
        foreach ($pi->purchaseOrders()->with('items')->get() as $po) {
            printf("%s: custo %s\n", $po->reference, number_format($po->total / 1e4, 2));
        }
        PaymentScheduleItem::where('payable_type', ProformaInvoice::class)->where('payable_id', $pi->id)
            ->orderBy('sort_order')->get()
            ->each(fn ($s) => printf("Cronograma: %-60s %12s %s\n", $s->label, number_format($s->amount / 1e4, 2), $s->status->value ?? $s->status));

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

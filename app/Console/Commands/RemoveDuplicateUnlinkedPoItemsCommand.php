<?php

namespace App\Console\Commands;

use App\Domain\Financial\Actions\GeneratePaymentScheduleAction;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use App\Domain\PurchaseOrders\Models\PurchaseOrderItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off: remove linhas duplicadas e SEM vínculo com item de PI de uma PO.
 *
 * O bug antigo de re-sync (FK set-null órfã a chave de sync) recriava linhas
 * já existentes, deixando a cópia antiga sem proforma_invoice_item_id. Este
 * comando remove apenas órfãs que têm uma gêmea legítima (mesma PO, mesmo
 * produto, mesma quantidade, COM vínculo) — linhas manuais legítimas também
 * têm vínculo nulo, mas não têm gêmea, então ficam de fora.
 *
 * Caso real: PO-2026-00081 (PI-2026-00092) com 38 órfãs duplicadas somando
 * USD 32.206,43 de custo fantasma.
 *
 * Idempotente e seguro para prod: seleciona por referência/produto/quantidade,
 * nunca por id. Exclui via Model (hooks disparam: a guarda de linha embarcada
 * bloqueia e aborta tudo). Com --apply, regenera o cronograma da PO ao final
 * se ele tiver ficado desatualizado.
 */
class RemoveDuplicateUnlinkedPoItemsCommand extends Command
{
    protected $signature = 'purchase-orders:remove-duplicate-unlinked-items
                            {po : Referência da PO (ex.: PO-2026-00081)}
                            {--apply : Executa a exclusão (sem esta flag, apenas lista)}';

    protected $description = 'Remove linhas de PO duplicadas pelo bug de re-sync (sem vínculo com item de PI e com gêmea legítima de mesmo produto/quantidade)';

    public function handle(GeneratePaymentScheduleAction $generator): int
    {
        $po = PurchaseOrder::query()->where('reference', $this->argument('po'))->first();

        if (! $po) {
            $this->error("PO {$this->argument('po')} não encontrada.");

            return self::FAILURE;
        }

        $items = $po->items()->with('product')->orderBy('sort_order')->get();

        // Gêmeas disponíveis: linhas COM vínculo, agrupadas por produto+quantidade.
        // Cada gêmea "cobre" no máximo uma órfã (caso AH230013: 2 pares distintos).
        // Linha sem produto vinculado casa pela descrição, para nunca cruzar
        // produtos distintos que compartilhem product_id nulo.
        $twinKey = fn (PurchaseOrderItem $i): string => ($i->product_id ?? 'desc:'.mb_strtolower(trim($i->description ?? ''))).'|'.$i->quantity;

        $twinPool = $items
            ->whereNotNull('proforma_invoice_item_id')
            ->countBy($twinKey)
            ->all();

        $orphans = collect();
        $skipped = collect();

        foreach ($items->whereNull('proforma_invoice_item_id') as $item) {
            $key = $twinKey($item);

            if (($twinPool[$key] ?? 0) > 0) {
                $twinPool[$key]--;
                $orphans->push($item);
            } else {
                $skipped->push($item);
            }
        }

        if ($skipped->isNotEmpty()) {
            $this->warn('Linhas sem vínculo mas SEM gêmea (prováveis manuais legítimas — não serão tocadas):');
            $this->table(['Pos.', 'Código', 'Descrição', 'Qtd', 'Custo unit.'], $skipped->map(fn ($i) => [
                $i->sort_order,
                $i->product?->reference_code ?? '—',
                mb_strimwidth($i->description ?? '', 0, 40, '…'),
                $i->quantity,
                number_format($i->unit_cost / 10000, 4),
            ]));
        }

        if ($orphans->isEmpty()) {
            $this->info("Nenhuma órfã duplicada em {$po->reference}. Nada a fazer.");

            return self::SUCCESS;
        }

        $totalCost = $orphans->sum(fn (PurchaseOrderItem $i) => $i->quantity * $i->unit_cost);

        $this->info("PO {$po->reference}: {$orphans->count()} órfã(s) duplicada(s), custo fantasma de "
            .number_format($totalCost / 10000, 2).' '.$po->currency_code.'.');
        $this->table(['Pos.', 'Código', 'Descrição', 'Qtd', 'Custo unit.', 'Total linha'], $orphans->map(fn ($i) => [
            $i->sort_order,
            $i->product?->reference_code ?? '—',
            mb_strimwidth($i->description ?? '', 0, 40, '…'),
            $i->quantity,
            number_format($i->unit_cost / 10000, 4),
            number_format($i->quantity * $i->unit_cost / 10000, 2),
        ]));

        if (! $this->option('apply')) {
            $this->warn('Dry-run: nada foi excluído. Rode com --apply para executar.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($orphans) {
            foreach ($orphans as $item) {
                // delete() via Model: a guarda de linha embarcada retorna false
                // e aborta a transação inteira — órfã verdadeira nunca embarca.
                if ($item->delete() === false) {
                    throw new \RuntimeException(
                        "Linha {$item->id} (pos. {$item->sort_order}) bloqueada ao excluir — tem embarque vinculado. Nada foi alterado."
                    );
                }
            }
        });

        $this->info("{$orphans->count()} linha(s) excluída(s).");

        $po->refresh();
        $staleness = $po->scheduleStaleness();

        if (($staleness['state'] ?? null) === 'stale') {
            $count = $generator->regenerate($po);
            $this->info("Cronograma regenerado ({$count} parcelas).");
        } else {
            $this->info('Cronograma não precisou de regeneração (estado: '.($staleness['state'] ?? '—').').');
        }

        return self::SUCCESS;
    }
}

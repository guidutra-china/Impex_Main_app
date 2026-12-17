<?php

namespace App\Console\Commands;

use App\Domain\Financial\Actions\SetManualDueDateAction;
use App\Domain\Financial\Actions\SyncDueDatesAction;
use App\Domain\Financial\Models\PaymentScheduleItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Confere os vencimentos em aberto contra a regra única. Sem --apply só
 * mostra o que mudaria: calcula de verdade dentro de uma transação e desfaz.
 */
class SyncDueDatesCommand extends Command
{
    protected $signature = 'financial:sync-due-dates
        {--apply : Grava as datas (sem isto, só simula)}
        {--keep=* : IDs de parcelas cuja data atual deve ser mantida e travada como manual}
        {--csv= : Salva a lista completa neste arquivo}';

    protected $description = 'Preenche e recalcula os vencimentos das parcelas em aberto (simulação por padrão)';

    public function handle(SyncDueDatesAction $sync, SetManualDueDateAction $manual): int
    {
        $apply = (bool) $this->option('apply');
        $keep = collect($this->option('keep'))
            ->flatMap(fn ($ids) => explode(',', (string) $ids))
            ->map(fn (string $id) => (int) trim($id))
            ->filter()
            ->unique()
            ->values();

        $kept = PaymentScheduleItem::query()->whereKey($keep->all())->whereNotNull('due_date')->get();

        if ($kept->count() !== $keep->count()) {
            $this->error('--keep tem parcela inexistente ou sem data: '.$keep->diff($kept->modelKeys())->implode(', '));

            return self::FAILURE;
        }

        DB::beginTransaction();

        try {
            $kept->each(fn (PaymentScheduleItem $item) => $manual->lock($item, $item->due_date));
            $changes = $sync->all();
            $rows = $this->rows($changes);

            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $this->table(
            ['ID', 'Documento', 'Parcela', 'Antes', 'Depois', 'Origem'],
            array_map(fn (array $row) => array_slice($row, 0, 6), $rows),
        );

        if ($path = $this->option('csv')) {
            $handle = fopen($path, 'w');
            fputcsv($handle, ['id', 'documento', 'parcela', 'antes', 'depois', 'origem', 'tipo'], escape: '');
            foreach ($rows as $row) {
                fputcsv($handle, $row, escape: '');
            }
            fclose($handle);
        }

        $filled = count(array_filter($changes, fn (array $c) => $c['before'] === null));
        $flagOnly = count(array_filter($changes, fn (array $c) => $c['before'] !== null && $c['before'] === $c['after']));

        $this->info(sprintf(
            '%s: %d preenchidas, %d com data alterada, %d só mudam a origem, %d mantidas como manual.',
            $apply ? 'Gravado' : 'Simulação (nada gravado)',
            $filled,
            count($changes) - $filled - $flagOnly,
            $flagOnly,
            $kept->count(),
        ));

        return self::SUCCESS;
    }

    /** @return array<int, array<int, string|int|null>> */
    private function rows(array $changes): array
    {
        $items = PaymentScheduleItem::query()
            ->with('payable')
            ->whereKey(array_keys($changes))
            ->get()
            ->keyBy('id');

        return collect($changes)
            ->map(fn (array $change, int $id) => [
                $id,
                $items[$id]->payable?->reference ?? '—',
                mb_strimwidth((string) $items[$id]->label, 0, 60, '…'),
                $change['before'] === null ? '—' : $change['before'].($change['before_estimated'] ? ' (est.)' : ''),
                $change['after'],
                $change['after_estimated'] ? 'estimada' : 'confirmada',
                $change['before'] === null ? 'preenchida' : ($change['before'] === $change['after'] ? 'origem' : 'alterada'),
            ])
            ->values()
            ->all();
    }
}

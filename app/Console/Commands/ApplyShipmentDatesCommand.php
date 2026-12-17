<?php

namespace App\Console\Commands;

use App\Domain\Financial\Observers\DueDateBaseObserver;
use App\Domain\Logistics\Models\Shipment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Corrige ETD/ETA dos embarques a partir de uma lista versionada em
 * database/data/shipment-dates (conferida contra a planilha do forwarder).
 *
 * Só altera o embarque cujas datas ainda são as que foram conferidas: se
 * alguém mexeu depois, pula e avisa. Não recalcula vencimentos, para que as
 * datas combinadas possam ser travadas antes (financial:sync-due-dates --keep).
 */
class ApplyShipmentDatesCommand extends Command
{
    protected $signature = 'shipments:apply-dates
        {file : Nome do JSON em database/data/shipment-dates, ou caminho completo}
        {--apply : Grava as datas (sem isto, só simula)}';

    protected $description = 'Corrige ETD/ETA de embarques a partir de uma lista conferida (simulação por padrão)';

    public function handle(): int
    {
        $file = (string) $this->argument('file');
        $path = str_contains($file, '/') ? $file : database_path('data/shipment-dates/'.basename($file, '.json').'.json');

        if (! is_file($path)) {
            $this->error("Arquivo não encontrado: {$path}");

            return self::FAILURE;
        }

        $entries = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $apply = (bool) $this->option('apply');
        $rows = [];
        $counts = ['alterar' => 0, 'já está certo' => 0, 'PULADO' => 0];

        $correct = function () use ($entries, $apply, &$rows, &$counts): void {
            foreach ($entries as $entry) {
                $shipment = Shipment::query()->where('reference', $entry['reference'])->first();
                [$outcome, $note] = $this->decide($shipment, $entry);
                $counts[$outcome]++;

                $rows[] = [
                    $entry['reference'],
                    $entry['bl_number'],
                    ($shipment?->etd?->toDateString() ?? '—').' / '.($shipment?->eta?->toDateString() ?? '—'),
                    $entry['to']['etd'].' / '.$entry['to']['eta'],
                    $outcome.$note,
                ];

                if ($apply && $outcome === 'alterar') {
                    $shipment->update($entry['to']);
                }
            }
        };

        DueDateBaseObserver::withoutSync(fn () => DB::transaction($correct));

        $this->table(['Embarque', 'BL', 'ETD / ETA atual', 'ETD / ETA correto', 'Resultado'], $rows);
        $this->info(sprintf(
            '%s: %d %s, %d já certos, %d pulados.',
            $apply ? 'Gravado' : 'Simulação (nada gravado)',
            $counts['alterar'],
            $apply ? 'alterados' : 'a alterar',
            $counts['já está certo'],
            $counts['PULADO'],
        ));

        return self::SUCCESS;
    }

    /** @return array{0: string, 1: string} */
    private function decide(?Shipment $shipment, array $entry): array
    {
        if ($shipment === null) {
            return ['PULADO', ' — embarque não existe'];
        }

        if (trim((string) $shipment->bl_number) !== $entry['bl_number']) {
            return ['PULADO', ' — BL diferente: '.$shipment->bl_number];
        }

        $current = ['etd' => $shipment->etd?->toDateString(), 'eta' => $shipment->eta?->toDateString()];

        return match ($current) {
            $entry['to'] => ['já está certo', ''],
            $entry['from'] => ['alterar', ''],
            default => ['PULADO', ' — datas mudaram depois da conferência'],
        };
    }
}

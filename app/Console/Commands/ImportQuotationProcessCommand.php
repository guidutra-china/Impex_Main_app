<?php

namespace App\Console\Commands;

use App\Domain\Catalog\Models\CompanyProduct;
use App\Domain\Catalog\Models\Product;
use App\Domain\CRM\Actions\ResolveOrCreateCompanyAction;
use App\Domain\CRM\Enums\CompanyRole;
use App\Domain\CRM\Models\Company;
use App\Domain\Financial\Actions\GeneratePaymentScheduleAction;
use App\Domain\Financial\Actions\OverridePaymentBlocksAction;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Infrastructure\Actions\TransitionStatusAction;
use App\Domain\Infrastructure\Support\Money;
use App\Domain\Inquiries\Enums\InquirySource;
use App\Domain\Inquiries\Enums\InquiryStatus;
use App\Domain\Inquiries\Models\Inquiry;
use App\Domain\ProformaInvoices\Actions\SyncClientProductPricesAction;
use App\Domain\ProformaInvoices\Enums\ProformaInvoiceStatus;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Actions\GeneratePurchaseOrdersAction;
use App\Domain\PurchaseOrders\Enums\PurchaseOrderStatus;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use App\Domain\Quotations\Enums\Incoterm;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Abre um processo completo a partir de uma cotação de fornecedor versionada
 * em database/data/processes/*.json: fornecedor (+ contato), produtos novos
 * da marca com vínculos cliente/fornecedor, Inquiry → PI confirmada → PO do
 * fornecedor enviada.
 *
 * Preço de venda = custo ÷ câmbio × (1 + comissão embutida), arredondado a 4
 * casas (escala 10000) e conferido linha a linha contra o valor da planilha de
 * venda — diferença aborta sem gravar. Linhas repetidas do mesmo produto são
 * mantidas (são legítimas).
 *
 * Transições via TransitionStatusAction, cronograma via regenerate, override do
 * bloqueio do depósito registrado com motivo. Idempotente: produtos casam por
 * marca + model_number; a PI casa por cliente + client_reference. Padrão é
 * dry-run: roda tudo numa transação e desfaz no fim.
 */
class ImportQuotationProcessCommand extends Command
{
    protected $signature = 'processes:import-quotation
        {file : Nome do JSON em database/data/processes (ou caminho)}
        {--user=guilherme@impex.ltd : E-mail do usuário que cria os documentos e assina o override}
        {--apply : Persiste as mudanças (senão, dry-run)}';

    protected $description = 'Cria fornecedor, produtos, Inquiry, PI confirmada e PO enviada a partir de uma cotação versionada em JSON';

    /** @var array<string, mixed> */
    private array $data;

    private float $costRate;

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $path = $this->resolvePath((string) $this->argument('file'));

        if ($path === null) {
            $this->error('JSON não encontrado: '.$this->argument('file'));

            return self::FAILURE;
        }

        $this->data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->costRate = round(1 / (float) $this->data['fx_rate_cny_per_usd'], 8);

        $user = User::query()->where('email', $this->option('user'))->first();

        if (! $user) {
            $this->error('Usuário não encontrado: '.$this->option('user'));

            return self::FAILURE;
        }

        Auth::login($user);

        if (($problems = $this->validatePrices()) !== []) {
            $this->error('Preço calculado não bate com a planilha de venda — nada foi alterado:');
            foreach ($problems as $problem) {
                $this->line("  • {$problem}");
            }

            return self::FAILURE;
        }

        $client = Company::find($this->data['client_company_id']);

        if (! $client) {
            $this->error('Cliente não encontrado: '.$this->data['client_company_id']);

            return self::FAILURE;
        }

        $this->info(($apply ? '' : '[DRY RUN] ')."Processo {$client->name} ← {$this->data['supplier']['name']} (ref. {$this->data['client_reference']})");

        DB::beginTransaction();

        try {
            $supplier = $this->resolveSupplier();
            $products = $this->resolveProducts($supplier);
            $pi = $this->findOrCreateProcess($user, $supplier, $products);
            $this->confirmPi($pi);
            $this->regenerateSchedule($pi, 'PI');
            $po = $this->generatePurchaseOrder($pi, $supplier);
            $this->regenerateSchedule($po, 'PO');
            $this->sendPurchaseOrder($po);

            $this->report($pi->fresh(), $po->fresh());

            if ($apply) {
                DB::commit();
                $this->info('Aplicado.');
            } else {
                DB::rollBack();
                $this->warn('[DRY RUN] Nada foi gravado. Rode com --apply para persistir.');
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Falhou, nada foi gravado: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function resolvePath(string $file): ?string
    {
        foreach ([$file, database_path('data/processes/'.basename($file, '.json').'.json')] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function costMinor(array $line): int
    {
        return (int) round($line['cost_rmb'] * Money::SCALE);
    }

    /** Preço de venda = o da planilha enviada ao cliente (4 casas). */
    private function saleMinor(array $line): int
    {
        return (int) round($line['sale_usd_sheet'] * Money::SCALE);
    }

    /** Custo ÷ câmbio × (1 + comissão embutida), só para conferência. */
    private function formulaSaleMinor(array $line): int
    {
        return (int) round(
            $line['cost_rmb'] * Money::SCALE / (float) $this->data['fx_rate_cny_per_usd'] * (1 + (float) $this->data['embedded_commission'])
        );
    }

    /**
     * Planilha de venda pode ter preço arredondado à mão (2 casas): até
     * USD 0,01 de diferença da fórmula é aceito e reportado; acima, aborta.
     *
     * @return list<string>
     */
    private function validatePrices(): array
    {
        $problems = [];

        foreach ($this->data['lines'] as $i => $line) {
            $sheet = $this->saleMinor($line);
            $calc = $this->formulaSaleMinor($line);
            $diff = abs($sheet - $calc);

            if ($diff === 0) {
                continue;
            }

            $message = sprintf('linha %d %s: fórmula %s, planilha %s', $i + 1, $line['model'], Money::format($calc, 4), Money::format($sheet, 4));

            if ($diff > 100) {
                $problems[] = $message;
            } else {
                $this->warn("Arredondamento manual aceito — {$message}");
            }
        }

        return $problems;
    }

    private function resolveSupplier(): Company
    {
        $s = $this->data['supplier'];

        $resolved = app(ResolveOrCreateCompanyAction::class)->execute(
            $s['name'],
            array_filter([
                'phone' => $s['phone'] ?? null,
                'address_street' => $s['address_street'] ?? null,
                'address_city' => $s['address_city'] ?? null,
                'address_country' => $s['address_country'] ?? null,
                'preferred_language' => $s['preferred_language'] ?? null,
                'notes' => $s['notes'] ?? null,
                'status' => 'active',
            ]),
            CompanyRole::SUPPLIER,
        );

        $supplier = $resolved->company;

        if (! empty($s['contact']['name'])) {
            $supplier->contacts()->firstOrCreate(
                ['name' => $s['contact']['name']],
                ['phone' => $s['contact']['phone'] ?? null, 'is_primary' => true],
            );
        }

        $this->line(sprintf('• Fornecedor: %s %s (id %d)', $resolved->wasCreated ? 'criado' : 'já existe', $supplier->name, $supplier->id));

        return $supplier;
    }

    /** @return array<string, Product> keyed by model */
    private function resolveProducts(Company $supplier): array
    {
        $brand = $this->data['brand'];
        $products = [];
        $created = 0;

        foreach ($this->data['lines'] as $line) {
            $model = $line['model'];

            if (isset($products[$model])) {
                continue;
            }

            $product = Product::query()
                ->where('brand', $brand)
                ->where('model_number', $model)
                ->first();

            if (! $product) {
                $product = Product::create([
                    'name' => trim("Bearing {$model} {$brand} ".($line['name_suffix'] ?? '')),
                    'category_id' => $this->data['category_id'],
                    'brand' => $brand,
                    'model_number' => $model,
                    'origin_country' => 'CN',
                    'status' => 'active',
                ]);
                $created++;
            }

            $this->upsertLink($product, $supplier->id, 'supplier', [
                'external_code' => $line['supplier_code'],
                'unit_price' => $this->costMinor($line),
                'currency_code' => $this->data['cost_currency_code'],
                'is_preferred' => true,
            ]);

            $this->upsertLink($product, (int) $this->data['client_company_id'], 'client', [
                'external_code' => $line['client_code'],
                'external_name' => $line['client_name'] ?? null,
                'unit_price' => $this->saleMinor($line),
                'currency_code' => $this->data['currency_code'],
            ]);

            $products[$model] = $product;
        }

        $this->line(sprintf('• Produtos %s: %d criado(s), %d já existia(m)', $brand, $created, count($products) - $created));

        return $products;
    }

    /** Preenche o vínculo; campos já preenchidos à mão não são sobrescritos. */
    private function upsertLink(Product $product, int $companyId, string $role, array $values): void
    {
        $link = CompanyProduct::query()->firstOrNew([
            'company_id' => $companyId,
            'product_id' => $product->id,
            'role' => $role,
        ]);

        foreach ($values as $field => $value) {
            if ($value !== null && blank($link->{$field})) {
                $link->{$field} = $value;
            }
        }

        $link->save();
    }

    /** @param array<string, Product> $products */
    private function findOrCreateProcess(User $user, Company $supplier, array $products): ProformaInvoice
    {
        $existing = ProformaInvoice::query()
            ->where('company_id', $this->data['client_company_id'])
            ->where('client_reference', $this->data['client_reference'])
            ->get();

        if ($existing->count() > 1) {
            throw new \RuntimeException('Mais de uma PI com essa ref.: '.$existing->pluck('reference')->implode(', '));
        }

        if ($pi = $existing->first()) {
            $this->line("• Processo já existe: {$pi->inquiry?->reference} / {$pi->reference} ({$pi->status->value})");

            return $pi;
        }

        $inquiry = Inquiry::create([
            'description' => "{$this->data['brand']} bearings — {$this->data['client_reference']}",
            'company_id' => $this->data['client_company_id'],
            'contact_id' => $this->data['client_contact_id'],
            'status' => InquiryStatus::RECEIVED,
            'source' => InquirySource::EMAIL,
            'currency_code' => $this->data['currency_code'],
            'received_at' => now()->toDateString(),
            'internal_notes' => $this->data['source'],
            'created_by' => $user->id,
            'responsible_user_id' => $user->id,
        ]);

        foreach ($this->data['lines'] as $i => $line) {
            $inquiry->items()->create([
                'product_id' => $products[$line['model']]->id,
                'description' => $line['client_code'],
                'quantity' => $line['qty'],
                'unit' => 'pcs',
                'specifications' => $products[$line['model']]->name,
                'notes' => $line['supplier_note'] ?? null,
                'sort_order' => $i,
            ]);
        }

        $transition = app(TransitionStatusAction::class);
        $transition->execute($inquiry, InquiryStatus::QUOTING);
        $transition->execute($inquiry, InquiryStatus::QUOTED, 'Cotado: '.$this->data['source']);

        $this->line("• Inquiry: criada {$inquiry->reference} (".count($this->data['lines']).' linhas, received → quoting → quoted)');

        $pi = ProformaInvoice::create([
            'inquiry_id' => $inquiry->id,
            'company_id' => $this->data['client_company_id'],
            'contact_id' => $this->data['client_contact_id'],
            'client_reference' => $this->data['client_reference'],
            'payment_term_id' => $this->data['payment_term_id'],
            'status' => ProformaInvoiceStatus::DRAFT,
            'currency_code' => $this->data['currency_code'],
            'incoterm' => Incoterm::from($this->data['incoterm']),
            'issue_date' => now()->toDateString(),
            'validity_days' => 30,
            'created_by' => $user->id,
            'responsible_user_id' => $user->id,
        ]);

        foreach ($this->data['lines'] as $i => $line) {
            $product = $products[$line['model']];

            $pi->items()->create([
                'product_id' => $product->id,
                'supplier_company_id' => $supplier->id,
                'description' => $product->name,
                'quantity' => $line['qty'],
                'unit' => 'pcs',
                'unit_price' => $this->saleMinor($line),
                'unit_cost' => $this->costMinor($line),
                'cost_currency_code' => $this->data['cost_currency_code'],
                'cost_exchange_rate' => $this->costRate,
                'notes' => $line['note'] ?? null,
                'sort_order' => $i + 1,
            ]);
        }

        $this->line("• PI: criada {$pi->reference}");

        $transition->execute($pi, ProformaInvoiceStatus::SENT);
        $this->line('• PI: draft → sent');

        return $pi->fresh();
    }

    private function confirmPi(ProformaInvoice $pi): void
    {
        if ($pi->status === ProformaInvoiceStatus::CONFIRMED) {
            $this->line('• PI: já confirmada');

            return;
        }

        app(TransitionStatusAction::class)->execute(
            $pi,
            ProformaInvoiceStatus::CONFIRMED,
            'Confirmada: '.$this->data['source'],
            sideEffects: fn ($pi) => app(SyncClientProductPricesAction::class)->execute($pi),
        );

        $this->line('• PI: sent → confirmed (inquiry → won)');
    }

    private function regenerateSchedule(ProformaInvoice|PurchaseOrder $document, string $label): void
    {
        app(GeneratePaymentScheduleAction::class)->regenerate($document->fresh());
        $this->line("• Cronograma {$label}: regenerado");
    }

    private function generatePurchaseOrder(ProformaInvoice $pi, Company $supplier): PurchaseOrder
    {
        $existing = PurchaseOrder::query()
            ->where('proforma_invoice_id', $pi->id)
            ->where('supplier_company_id', $supplier->id)
            ->first();

        if ($existing) {
            $this->line("• PO: já existe {$existing->reference} ({$existing->status->value})");

            return $existing;
        }

        $pi = $pi->fresh();

        $reason = 'Processo '.$this->data['client_reference'].': PO gerada antes do depósito do cliente, autorizado por Gui.';
        $overridden = app(OverridePaymentBlocksAction::class)->execute($pi, $reason);

        if ($overridden > 0) {
            $this->line("• Override do bloqueio de pagamento: {$overridden} parcela(s)");
        }

        $remaining = PaymentScheduleItem::blockingPurchaseOrderGeneration($pi);

        if ($remaining !== []) {
            throw new \RuntimeException('Ainda há parcelas bloqueando a PO: '.collect($remaining)->pluck('label')->implode(', '));
        }

        $po = (new GeneratePurchaseOrdersAction)->execute($pi)->firstWhere('supplier_company_id', $supplier->id);

        if (! $po) {
            throw new \RuntimeException('GeneratePurchaseOrdersAction não criou a PO do fornecedor.');
        }

        $this->line("• PO: criada {$po->reference} ({$po->currency_code})");

        return $po;
    }

    private function sendPurchaseOrder(PurchaseOrder $po): void
    {
        $po = $po->fresh();

        if ($po->status !== PurchaseOrderStatus::DRAFT) {
            $this->line("• PO: status {$po->status->value}, envio pulado");

            return;
        }

        app(TransitionStatusAction::class)->execute($po, PurchaseOrderStatus::SENT, 'Cotação do fornecedor: '.$this->data['source']);

        $this->line('• PO: draft → sent');
    }

    private function report(ProformaInvoice $pi, PurchaseOrder $po): void
    {
        $sheetSale = collect($this->data['lines'])->sum(fn ($l) => $l['qty'] * $l['sale_usd_sheet']);
        $sheetCost = collect($this->data['lines'])->sum(fn ($l) => $l['qty'] * $l['cost_rmb']);

        $this->newLine();
        $this->table(
            ['#', 'Produto', 'Cód. cliente', 'Qtd', 'Custo CNY', 'Venda USD'],
            $pi->items()->with('product')->orderBy('sort_order')->get()->map(fn ($item, $i) => [
                $i + 1,
                $item->product?->name,
                $this->data['lines'][$i]['client_code'] ?? '',
                $item->quantity,
                Money::format($item->unit_cost),
                Money::format($item->unit_price, 4),
            ])->all(),
        );

        $this->info("{$pi->inquiry?->reference} — {$pi->inquiry?->status->value}");
        $this->info(sprintf('%s — %s — %s — total %s %s (planilha %s) — margem %.2f%%',
            $pi->reference, $pi->status->value, $pi->incoterm?->value, $pi->currency_code,
            Money::format($pi->total), number_format($sheetSale, 2), $pi->margin));
        $this->table(['Parcela PI', 'Valor', 'Status', 'Override'], $this->scheduleRows($pi));

        $this->info(sprintf('%s — %s — total %s %s (planilha %s)',
            $po->reference, $po->status->value, $po->currency_code, Money::format($po->total), number_format($sheetCost, 2)));
        $this->table(['Parcela PO', 'Valor', 'Status', 'Override'], $this->scheduleRows($po));
    }

    /** @return list<array{0:string,1:string,2:string,3:string}> */
    private function scheduleRows(ProformaInvoice|PurchaseOrder $document): array
    {
        return PaymentScheduleItem::query()
            ->where('payable_type', get_class($document))
            ->where('payable_id', $document->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (PaymentScheduleItem $item) => [
                $item->label,
                $item->currency_code.' '.Money::format($item->amount),
                $item->status instanceof \BackedEnum ? $item->status->value : (string) $item->status,
                $item->overridden_at ? 'sim' : '',
            ])
            ->all();
    }
}

<?php

namespace App\Console\Commands;

use App\Domain\Catalog\Models\CompanyProduct;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\CRM\Actions\ResolveOrCreateCompanyAction;
use App\Domain\CRM\Enums\CompanyRole;
use App\Domain\CRM\Models\Company;
use App\Domain\Financial\Actions\GeneratePaymentScheduleAction;
use App\Domain\Financial\Actions\OverridePaymentBlocksAction;
use App\Domain\Financial\Enums\AdditionalCostType;
use App\Domain\Financial\Enums\BillableTo;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Financial\Support\AdditionalCostScheduleSync;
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
use App\Domain\Quotations\Enums\CommissionType;
use App\Domain\Quotations\Enums\Incoterm;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Abre um processo completo a partir de uma cotação de fornecedor versionada
 * em database/data/processes/*.json: fornecedor (+ contato), produtos com
 * vínculos cliente/fornecedor, Inquiry → PI confirmada → PO enviada.
 *
 * Dois modos de preço (`pricing`):
 *  - "embedded" (padrão): venda = valor da planilha enviada ao cliente,
 *    conferido contra custo ÷ câmbio × (1 + comissão embutida); diferença
 *    acima de USD 0,01 aborta sem gravar.
 *  - "separate_commission": venda = custo (÷ câmbio) e a comissão vira
 *    AdditionalCost COMMISSION separado (`commission_rate` %) cobrado do cliente.
 *
 * `supplier.company_id` usa um fornecedor já cadastrado (fábrica);
 * `payee_company_id` emite PI/PO para quem recebe o pagamento (ex.: Xuyu
 * pagando pela fábrica) — a fábrica vai no supplier_invoice_number da PO.
 * Produtos casam por marca + model_number (ou só model_number sem marca).
 * Linhas repetidas do mesmo produto são mantidas (são legítimas).
 *
 * Transições via TransitionStatusAction, cronograma via regenerate, override do
 * bloqueio do depósito registrado com motivo. Idempotente: a PI casa por
 * cliente + client_reference. Padrão é dry-run: roda tudo numa transação e
 * desfaz no fim.
 *
 * Revisão (`revise: true`): a PI existente (casada por `client_reference` ou
 * `revises_client_reference`) tem as linhas sincronizadas com o JSON — linhas
 * casam por produto na ordem (repetidas continuam separadas), quantidade,
 * preço, custo e ordem são atualizados e linhas novas são incluídas; linha da
 * PI ausente do JSON aborta sem gravar. PI confirmada volta a sent para editar
 * e é reconfirmada; a PO (draft/sent) é ressincronizada pelo
 * GeneratePurchaseOrdersAction. O custo do vínculo do fornecedor passa a ser o
 * da revisão (cotação mais nova).
 *
 * Foto (`photo` na linha, caminho relativo ao JSON): anexada ao produto que
 * ainda não tem imagem (galeria + avatar). Processo já existente sem nada a
 * mudar não regenera cronogramas (regenerar apaga parcelas e overrides).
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

    private float $fx;

    private float $costRate;

    /** Processo já existente sem diferença: PI não é reaberta nem cronogramas/PO mexidos. */
    private bool $processUnchanged = false;

    /** Pasta do JSON — `photo` das linhas é relativo a ela. */
    private string $baseDir;

    /** @var list<string> fotos gravadas no disco public, apagadas se a transação for desfeita */
    private array $storedPhotos = [];

    private int $photosAttached = 0;

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $path = $this->resolvePath((string) $this->argument('file'));

        if ($path === null) {
            $this->error('JSON não encontrado: '.$this->argument('file'));

            return self::FAILURE;
        }

        $this->data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->baseDir = dirname($path);

        foreach ($this->data['lines'] as $line) {
            if (filled($line['photo'] ?? null) && ! is_file($this->photoPath($line))) {
                $this->error("Foto não encontrada para {$line['model']}: {$line['photo']}");

                return self::FAILURE;
            }
        }
        $this->fx = (float) ($this->data['fx_rate_cny_per_usd'] ?? 1);
        $this->costRate = round(1 / $this->fx, 8);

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
            $payee = $this->resolvePayee($supplier);
            $products = $this->resolveProducts($supplier, $payee);
            $pi = $this->findOrCreateProcess($user, $payee, $products);
            $this->confirmPi($pi);

            if (! $this->processUnchanged) {
                $this->regenerateSchedule($pi, 'PI');
            }

            $po = $this->generatePurchaseOrder($pi, $payee);
            $this->fillSupplierInvoice($po);

            if (! $this->processUnchanged) {
                $this->regenerateSchedule($po, 'PO');
            }
            $this->sendPurchaseOrder($po);

            $this->report($pi->fresh(), $po->fresh());

            if ($apply) {
                DB::commit();
                $this->info('Aplicado.');
            } else {
                DB::rollBack();
                $this->deleteStoredPhotos();
                $this->warn('[DRY RUN] Nada foi gravado. Rode com --apply para persistir.');
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->deleteStoredPhotos();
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

    private function revise(): bool
    {
        return (bool) ($this->data['revise'] ?? false);
    }

    private function separateCommission(): bool
    {
        return ($this->data['pricing'] ?? 'embedded') === 'separate_commission';
    }

    private function lineCost(array $line): float
    {
        return (float) ($line['cost'] ?? $line['cost_rmb']);
    }

    private function costMinor(array $line): int
    {
        return (int) round($this->lineCost($line) * Money::SCALE);
    }

    /** Embutida: preço da planilha enviada ao cliente. Separada: custo ÷ câmbio. */
    private function saleMinor(array $line): int
    {
        if ($this->separateCommission()) {
            return (int) round($this->lineCost($line) * Money::SCALE / $this->fx);
        }

        return (int) round($line['sale_usd_sheet'] * Money::SCALE);
    }

    /** Custo ÷ câmbio × (1 + comissão embutida), só para conferência. */
    private function formulaSaleMinor(array $line): int
    {
        return (int) round(
            $this->lineCost($line) * Money::SCALE / $this->fx * (1 + (float) $this->data['embedded_commission'])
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
        if ($this->separateCommission()) {
            return [];
        }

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

        if (! empty($s['company_id'])) {
            $supplier = Company::query()->findOrFail($s['company_id']);
            $this->line(sprintf('• Fornecedor: já cadastrado %s (id %d)', $supplier->name, $supplier->id));

            return $supplier;
        }

        // Fornecedor já cadastrado com id/nome diferentes entre dev e prod:
        // casa por trecho do nome e exige exatamente uma empresa.
        if (filled($s['match_name'] ?? null)) {
            $matches = Company::query()->where('name', 'like', '%'.$s['match_name'].'%')->get();

            if ($matches->count() !== 1) {
                throw new \RuntimeException(sprintf('Fornecedor "%s": %d empresa(s) encontrada(s)%s — esperado exatamente 1.',
                    $s['match_name'], $matches->count(),
                    $matches->isEmpty() ? '' : ' ('.$matches->map(fn ($c) => "{$c->id} {$c->name}")->implode('; ').')'));
            }

            $supplier = $matches->first();
            $this->line(sprintf('• Fornecedor: já cadastrado %s (id %d)', $supplier->name, $supplier->id));

            return $supplier;
        }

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

    /** Quem recebe o pagamento (PI/PO); por padrão a própria fábrica. */
    private function resolvePayee(Company $supplier): Company
    {
        if (empty($this->data['payee_company_id']) || (int) $this->data['payee_company_id'] === $supplier->id) {
            return $supplier;
        }

        $payee = Company::query()->findOrFail($this->data['payee_company_id']);
        $this->line(sprintf('• Pagamento via: %s (id %d) — PO emitida para ela', $payee->name, $payee->id));

        return $payee;
    }

    /** @return array<string, Product> keyed by model */
    private function resolveProducts(Company $supplier, Company $payee): array
    {
        $brand = $this->data['brand'] ?? null;
        $products = [];
        $created = 0;

        foreach ($this->data['lines'] as $line) {
            $model = $line['model'];

            if (isset($products[$model])) {
                continue;
            }

            $matches = Product::query()
                ->when($brand, fn ($q) => $q->where('brand', $brand))
                ->where('model_number', $model)
                ->get();

            if ($matches->count() > 1) {
                throw new \RuntimeException("Mais de um produto com o modelo {$model}: ".$matches->pluck('id')->implode(', '));
            }

            $product = $matches->first();

            if (! $product) {
                $product = Product::create([
                    'name' => $line['name'] ?? trim("Bearing {$model} {$brand} ".($line['name_suffix'] ?? '')),
                    'category_id' => $line['category_id'] ?? $this->data['category_id'],
                    'brand' => $brand,
                    'model_number' => $model,
                    'origin_country' => 'CN',
                    'status' => 'active',
                ]);
                $created++;
            }

            $supplierLink = [
                'external_code' => $line['supplier_code'],
                'unit_price' => $this->costMinor($line),
                'currency_code' => $this->data['cost_currency_code'],
                'is_preferred' => $payee->id === $supplier->id,
            ];

            $overwrite = $this->revise() ? ['unit_price', 'currency_code'] : [];

            $this->upsertLink($product, $supplier->id, 'supplier', $supplierLink, $overwrite);

            if ($payee->id !== $supplier->id) {
                $this->upsertLink($product, $payee->id, 'supplier', ['is_preferred' => true] + $supplierLink, $overwrite);
            }

            $this->upsertLink($product, (int) $this->data['client_company_id'], 'client', [
                'external_code' => $line['client_code'],
                'external_name' => $line['client_name'] ?? null,
                'unit_price' => $this->saleMinor($line),
                'currency_code' => $this->data['currency_code'],
            ]);

            $this->attachPhoto($product, $line);
            $products[$model] = $product;
        }

        $this->line(sprintf('• Produtos%s: %d criado(s), %d já existia(m)', $brand ? " {$brand}" : '', $created, count($products) - $created));

        if ($this->photosAttached > 0) {
            $this->line("• Fotos: {$this->photosAttached} anexada(s)");
        }

        return $products;
    }

    /**
     * Preenche o vínculo; campos já preenchidos à mão não são sobrescritos,
     * exceto os listados em $overwrite.
     *
     * @param  list<string>  $overwrite
     */
    private function upsertLink(Product $product, int $companyId, string $role, array $values, array $overwrite = []): void
    {
        $link = CompanyProduct::query()->firstOrNew([
            'company_id' => $companyId,
            'product_id' => $product->id,
            'role' => $role,
        ]);

        foreach ($values as $field => $value) {
            if ($value !== null && (blank($link->{$field}) || in_array($field, $overwrite, true))) {
                $link->{$field} = $value;
            }
        }

        $link->save();
    }

    /** @param array<string, Product> $products */
    private function findOrCreateProcess(User $user, Company $payee, array $products): ProformaInvoice
    {
        $references = array_values(array_filter([
            $this->data['client_reference'],
            $this->revise() ? ($this->data['revises_client_reference'] ?? null) : null,
        ]));

        $existing = ProformaInvoice::query()
            ->where('company_id', $this->data['client_company_id'])
            ->whereIn('client_reference', $references)
            ->get();

        if ($existing->count() > 1) {
            throw new \RuntimeException('Mais de uma PI com essa ref.: '.$existing->pluck('reference')->implode(', '));
        }

        if ($pi = $existing->first()) {
            $this->line("• Processo já existe: {$pi->inquiry?->reference} / {$pi->reference} ({$pi->status->value})");

            if ($this->revise()) {
                $this->reviseItems($pi, $payee, $products);
            } else {
                $this->processUnchanged = true;
            }

            return $pi->fresh();
        }

        if ($this->revise() && filled($this->data['revises_client_reference'] ?? null)) {
            throw new \RuntimeException('Revisão: PI a revisar não encontrada (ref. '.implode(' / ', $references).').');
        }

        $inquiry = Inquiry::create([
            'description' => $this->data['description'] ?? "{$this->data['brand']} bearings — {$this->data['client_reference']}",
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
                'unit' => $line['unit'] ?? 'pcs',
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
                'supplier_company_id' => $payee->id,
                'description' => $product->name,
                'quantity' => $line['qty'],
                'unit' => $line['unit'] ?? 'pcs',
                'unit_price' => $this->saleMinor($line),
                'unit_cost' => $this->costMinor($line),
                'cost_currency_code' => $this->data['cost_currency_code'],
                'cost_exchange_rate' => $this->costRate,
                'notes' => $line['note'] ?? null,
                'sort_order' => $i + 1,
            ]);
        }

        $this->line("• PI: criada {$pi->reference}");

        if ($this->separateCommission()) {
            $this->addCommission($user, $pi);
        }

        $transition->execute($pi, ProformaInvoiceStatus::SENT);
        $this->line('• PI: draft → sent');

        return $pi->fresh();
    }

    /**
     * Sincroniza as linhas da PI existente com o JSON. Casa por produto na
     * ordem do JSON (linhas repetidas pareiam uma a uma); linha da PI que
     * sobrar aborta — revisão nunca apaga item de documento.
     *
     * @param  array<string, Product>  $products
     */
    private function reviseItems(ProformaInvoice $pi, Company $payee, array $products): void
    {
        // 1ª passada: só calcula — nada é gravado nem reaberto se não houver diferença.
        $unmatched = $pi->items()->orderBy('sort_order')->orderBy('id')->get();
        $plan = [];

        foreach ($this->data['lines'] as $i => $line) {
            $product = $products[$line['model']];
            $key = $unmatched->search(fn ($item) => $item->product_id === $product->id);

            $values = [
                'quantity' => $line['qty'],
                'unit_price' => $this->saleMinor($line),
                'unit_cost' => $this->costMinor($line),
                'cost_currency_code' => $this->data['cost_currency_code'],
                'cost_exchange_rate' => $this->costRate,
                'sort_order' => $i + 1,
            ];

            if (array_key_exists('note', $line) && $line['note'] !== null) {
                $values['notes'] = $line['note'];
            }

            if ($key === false) {
                $plan[] = ['line' => $line, 'item' => null, 'values' => $values + [
                    'product_id' => $product->id,
                    'supplier_company_id' => $payee->id,
                    'description' => $product->name,
                    'unit' => $line['unit'] ?? 'pcs',
                    'notes' => $line['note'] ?? null,
                ]];

                continue;
            }

            $item = $unmatched->pull($key);
            $plan[] = ['line' => $line, 'item' => $item, 'before' => sprintf('%d × %s (custo %s)',
                $item->quantity, Money::format($item->unit_price, 4), Money::format($item->unit_cost, 4))];
            $item->fill($values);
        }

        if ($unmatched->isNotEmpty()) {
            throw new \RuntimeException('Revisão: linhas da PI ausentes do JSON (nada foi gravado): '
                .$unmatched->map(fn ($item) => "#{$item->id} {$item->description} ×{$item->quantity}")->implode(', '));
        }

        $referenceChanged = $pi->client_reference !== $this->data['client_reference'];
        $hasChanges = $referenceChanged || collect($plan)->contains(fn ($step) => $step['item'] === null || $step['item']->isDirty());

        if (! $hasChanges) {
            $this->processUnchanged = true;
            $this->line('• PI: revisão sem diferenças — nada a alterar');

            return;
        }

        // 2ª passada: reabre a PI confirmada e grava.
        if ($pi->status === ProformaInvoiceStatus::CONFIRMED) {
            app(TransitionStatusAction::class)->execute($pi, ProformaInvoiceStatus::SENT, 'Revisão: '.$this->data['source']);
            $pi = $pi->fresh();
            $this->line('• PI: confirmed → sent (revisão)');
        }

        if (! in_array($pi->status, [ProformaInvoiceStatus::DRAFT, ProformaInvoiceStatus::SENT], true)) {
            throw new \RuntimeException("Revisão: PI {$pi->reference} em {$pi->status->value} não pode ser editada.");
        }

        $changed = 0;
        $created = 0;

        foreach ($plan as $step) {
            $line = $step['line'];

            if ($step['item'] === null) {
                $pi->items()->create($step['values']);
                $created++;
                $this->line(sprintf('  + %s: nova linha, %d × %s', $line['model'], $line['qty'], Money::format($step['values']['unit_price'], 4)));

                continue;
            }

            $item = $step['item'];

            if ($item->isDirty(['quantity', 'unit_price', 'unit_cost'])) {
                $this->line(sprintf('  ~ %s: %s → %d × %s (custo %s)', $line['model'], $step['before'], $item->quantity,
                    Money::format($item->unit_price, 4), Money::format($item->unit_cost, 4)));
                $changed++;
            }

            $item->save();
        }

        if ($referenceChanged) {
            $pi->update(['client_reference' => $this->data['client_reference']]);
            $this->line("• PI: ref. do cliente → {$this->data['client_reference']}");
        }

        $this->line("• PI: revisão — {$changed} linha(s) alterada(s), {$created} incluída(s)");
    }

    private function photoPath(array $line): string
    {
        return $this->baseDir.'/'.ltrim((string) $line['photo'], '/');
    }

    /** Anexa a foto da linha ao produto sem imagem (galeria primária + avatar se vazio). */
    private function attachPhoto(Product $product, array $line): void
    {
        if (blank($line['photo'] ?? null) || $product->images()->exists()) {
            return;
        }

        $source = $this->photoPath($line);
        $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION) ?: 'jpg');
        $stored = "product-images/{$product->id}/".Str::uuid()->toString().'.'.$ext;

        Storage::disk('public')->put($stored, (string) file_get_contents($source));
        $this->storedPhotos[] = $stored;

        ProductImage::create([
            'product_id' => $product->id,
            'disk' => 'public',
            'path' => $stored,
            'sort_order' => 0,
            'is_primary' => true,
            'original_name' => basename($source),
            'size' => Storage::disk('public')->size($stored),
        ]);

        if (blank($product->avatar)) {
            $product->update(['avatar' => $stored]);
        }

        $this->photosAttached++;
    }

    private function deleteStoredPhotos(): void
    {
        $disk = Storage::disk('public');

        foreach ($this->storedPhotos as $stored) {
            $disk->delete($stored);

            // A pasta product-images/{id} foi criada pelo put; some se ficou vazia.
            $dir = dirname($stored);
            if ($disk->files($dir) === [] && $disk->directories($dir) === []) {
                $disk->deleteDirectory($dir);
            }
        }

        $this->storedPhotos = [];
    }

    /** Comissão separada sobre o total dos itens, cobrada do cliente (padrão "5% comission"). */
    private function addCommission(User $user, ProformaInvoice $pi): void
    {
        $rate = (float) $this->data['commission_rate'];
        $subtotal = $pi->items()->get()->sum(fn ($item) => (int) round($item->quantity * $item->unit_price));
        $amount = (int) round($subtotal * $rate / 100);
        $label = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');

        $cost = $pi->additionalCosts()->create([
            'cost_type' => AdditionalCostType::COMMISSION,
            'commission_rate' => $rate,
            'commission_mode' => CommissionType::SEPARATE,
            'description' => $this->data['commission_description'] ?? "{$label}% comission",
            'amount' => $amount,
            'currency_code' => $this->data['currency_code'],
            'amount_in_document_currency' => $amount,
            'billable_to' => BillableTo::CLIENT,
            'cost_date' => now()->toDateString(),
            'status' => 'pending',
            'created_by' => $user->id,
        ]);

        AdditionalCostScheduleSync::syncPrimaryLeg($cost->fresh(), $pi);

        $this->line(sprintf('• PI: comissão %s%% separada = %s %s', $label, $this->data['currency_code'], Money::format($amount)));
    }

    private function confirmPi(ProformaInvoice $pi): void
    {
        if ($pi->status === ProformaInvoiceStatus::CONFIRMED) {
            $this->line('• PI: já confirmada');

            return;
        }

        $this->processUnchanged = false;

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

        if ($existing && $this->revise() && ! $this->processUnchanged) {
            if (! in_array($existing->status, [PurchaseOrderStatus::DRAFT, PurchaseOrderStatus::SENT], true)) {
                throw new \RuntimeException("Revisão: PO {$existing->reference} em {$existing->status->value} não sincroniza pelo comando.");
            }

            $action = new GeneratePurchaseOrdersAction;
            $action->execute($pi->fresh());

            if ($action->getSkippedShippedItems()->isNotEmpty()) {
                throw new \RuntimeException("Revisão: PO {$existing->reference} tem linhas já alocadas em embarque abaixo da nova quantidade.");
            }

            $this->line("• PO: {$existing->reference} ressincronizada com a PI");

            return $existing->fresh();
        }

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
        $this->processUnchanged = false;

        return $po;
    }

    /** Nº/data da invoice do fornecedor na PO, só se ainda vazios. */
    private function fillSupplierInvoice(PurchaseOrder $po): void
    {
        if (empty($this->data['supplier_invoice_number']) || filled($po->supplier_invoice_number)) {
            return;
        }

        $po->update([
            'supplier_invoice_number' => $this->data['supplier_invoice_number'],
            'supplier_invoice_date' => $this->data['supplier_invoice_date'] ?? null,
        ]);

        $this->line("• PO: invoice do fornecedor {$this->data['supplier_invoice_number']}");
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
        $expectedSale = collect($this->data['lines'])->sum(fn ($l) => $l['qty'] * $this->saleMinor($l)) / Money::SCALE;
        $sheetCost = collect($this->data['lines'])->sum(fn ($l) => $l['qty'] * $this->lineCost($l));
        $costCurrency = $this->data['cost_currency_code'];

        $this->newLine();
        $this->table(
            ['#', 'Produto', 'Cód. cliente', 'Qtd', "Custo {$costCurrency}", "Venda {$pi->currency_code}"],
            $pi->items()->with('product')->orderBy('sort_order')->get()->map(fn ($item, $i) => [
                $i + 1,
                $item->product?->name,
                $this->data['lines'][$i]['client_code'] ?? '',
                $item->quantity.' '.$item->unit,
                Money::format($item->unit_cost, 4),
                Money::format($item->unit_price, 4),
            ])->all(),
        );

        $this->info("{$pi->inquiry?->reference} — {$pi->inquiry?->status->value}");
        $this->info(sprintf('%s — %s — %s — total %s %s (itens esperados %s) — margem %.2f%%',
            $pi->reference, $pi->status->value, $pi->incoterm?->value, $pi->currency_code,
            Money::format($pi->total), number_format($expectedSale, 2), $pi->margin));

        foreach ($pi->additionalCosts()->get() as $cost) {
            $this->info(sprintf('  + %s: %s %s', $cost->description, $cost->currency_code, Money::format($cost->amount)));
        }

        $this->table(['Parcela PI', 'Valor', 'Status', 'Override'], $this->scheduleRows($pi));

        $this->info(sprintf('%s — %s — %s — invoice %s — total %s %s (planilha %s)',
            $po->reference, $po->status->value, $po->supplierCompany?->name,
            $po->supplier_invoice_number ?? '—', $po->currency_code, Money::format($po->total), number_format($sheetCost, 2)));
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

<?php

namespace Tests\Feature\Console;

use App\Domain\Catalog\Actions\GenerateProductSkuAction;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\CompanyProduct;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\CRM\Models\Company;
use App\Domain\CRM\Models\Contact;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Infrastructure\Models\StateTransition;
use App\Domain\Inquiries\Enums\InquiryStatus;
use App\Domain\Inquiries\Models\Inquiry;
use App\Domain\ProformaInvoices\Enums\ProformaInvoiceStatus;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Enums\PurchaseOrderStatus;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use App\Domain\Settings\Enums\CalculationBase;
use App\Domain\Settings\Models\PaymentTerm;
use App\Domain\Settings\Models\PaymentTermStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportQuotationProcessCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    private Company $client;

    protected function setUp(): void
    {
        parent::setUp();

        // GenerateProductSkuAction usa SUBSTRING_INDEX (só MySQL).
        $this->app->instance(GenerateProductSkuAction::class, new class extends GenerateProductSkuAction
        {
            private int $next = 0;

            public function execute(int $categoryId): string
            {
                return sprintf('AGR-%05d', ++$this->next);
            }
        });

        User::factory()->create(['email' => 'guilherme@impex.ltd']);
        $this->client = Company::factory()->create();
        $contact = Contact::factory()->create(['company_id' => $this->client->id]);
        $category = Category::create(['name' => 'Bearings', 'slug' => 'bearings', 'sku_prefix' => 'AGR']);

        $term = PaymentTerm::create(['name' => '30/70', 'is_active' => true]);
        PaymentTermStage::create(['payment_term_id' => $term->id, 'sort_order' => 1, 'percentage' => 30, 'days' => 0, 'calculation_base' => CalculationBase::ORDER_DATE]);
        PaymentTermStage::create(['payment_term_id' => $term->id, 'sort_order' => 2, 'percentage' => 70, 'days' => 0, 'calculation_base' => CalculationBase::BEFORE_SHIPMENT]);

        $this->file = $this->writeJson([
            'client_company_id' => $this->client->id,
            'client_contact_id' => $contact->id,
            'payment_term_id' => $term->id,
            'category_id' => $category->id,
            'lines' => [
                ['model' => 'G1200', 'client_code' => 'G1200-PEER', 'supplier_code' => 'G1200-PEER', 'qty' => 5, 'cost_rmb' => 169, 'sale_usd_sheet' => 27.3, 'note' => null],
                ['model' => 'GE25KRRB', 'client_code' => 'GE25KRRB-PEER', 'supplier_code' => 'GE25KRRB-X', 'qty' => 100, 'cost_rmb' => 31, 'sale_usd_sheet' => 5.01, 'note' => 'Sealed for life'],
                ['model' => 'G1200', 'client_code' => 'G1200-PEER', 'supplier_code' => 'G1200-PEER', 'qty' => 2, 'cost_rmb' => 169, 'sale_usd_sheet' => 27.3, 'note' => null],
            ],
        ]);
    }

    private function writeJson(array $overrides): string
    {
        $data = array_merge([
            'source' => 'test sheets',
            'client_reference' => 'PEER TEST',
            'currency_code' => 'USD',
            'cost_currency_code' => 'CNY',
            'fx_rate_cny_per_usd' => 6.5,
            'embedded_commission' => 0.05,
            'incoterm' => 'EXW',
            'brand' => 'PEER',
            'supplier' => [
                'name' => 'Jiasheng Riji International Co., Ltd',
                'phone' => '13717843445',
                'address_city' => 'Beijing',
                'address_country' => 'CN',
                'contact' => ['name' => 'Zhao Hui Lai', 'phone' => '13683630455'],
            ],
        ], $overrides);

        $path = tempnam(sys_get_temp_dir(), 'quote').'.json';
        file_put_contents($path, json_encode($data));

        return $path;
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('processes:import-quotation', ['file' => $this->file])->assertSuccessful();

        $this->assertSame(0, Product::where('brand', 'PEER')->count());
        $this->assertSame(0, ProformaInvoice::count());
        $this->assertNull(Company::where('name', 'Jiasheng Riji International Co., Ltd')->first());
    }

    public function test_apply_creates_supplier_products_inquiry_confirmed_pi_and_sent_po(): void
    {
        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertSuccessful();

        $supplier = Company::where('name', 'Jiasheng Riji International Co., Ltd')->firstOrFail();
        $this->assertTrue($supplier->companyRoles()->where('role', 'supplier')->exists());
        $this->assertSame('Zhao Hui Lai', $supplier->contacts()->first()->name);

        // Linhas repetidas do mesmo produto viram um produto só.
        $products = Product::where('brand', 'PEER')->get()->keyBy('model_number');
        $this->assertCount(2, $products);

        $ge25 = $products['GE25KRRB'];
        $supplierLink = CompanyProduct::where(['product_id' => $ge25->id, 'company_id' => $supplier->id, 'role' => 'supplier'])->firstOrFail();
        $this->assertSame('GE25KRRB-X', $supplierLink->external_code);
        $this->assertSame(310000, $supplierLink->unit_price);
        $this->assertSame('CNY', $supplierLink->currency_code);
        $clientLink = CompanyProduct::where(['product_id' => $ge25->id, 'company_id' => $this->client->id, 'role' => 'client'])->firstOrFail();
        $this->assertSame('GE25KRRB-PEER', $clientLink->external_code);

        $pi = ProformaInvoice::where('client_reference', 'PEER TEST')->firstOrFail();
        $this->assertSame(ProformaInvoiceStatus::CONFIRMED, $pi->status);
        $this->assertSame(InquiryStatus::WON, Inquiry::find($pi->inquiry_id)->status);

        $items = $pi->items()->orderBy('sort_order')->get();
        $this->assertCount(3, $items);
        // Preço da planilha de venda (arredondado à mão) vence a fórmula 5.0077.
        $this->assertSame(50100, $items[1]->unit_price);
        $this->assertSame(310000, $items[1]->unit_cost);
        $this->assertSame('CNY', $items[1]->cost_currency_code);
        $this->assertSame(47692, $items[1]->unit_cost_in_document_currency);

        $po = PurchaseOrder::where('proforma_invoice_id', $pi->id)->firstOrFail();
        $this->assertSame(PurchaseOrderStatus::SENT, $po->status);
        $this->assertSame('CNY', $po->currency_code);
        $this->assertSame(3, $po->items()->count());
        $this->assertSame((5 + 2) * 1690000 + 100 * 310000, $po->total);

        $deposit = PaymentScheduleItem::where('payable_type', ProformaInvoice::class)->where('payable_id', $pi->id)
            ->where('percentage', 30)->firstOrFail();
        $this->assertNotNull($deposit->overridden_at);
        $this->assertSame(2, PaymentScheduleItem::where('payable_type', PurchaseOrder::class)->where('payable_id', $po->id)->count());
    }

    public function test_rerun_is_idempotent(): void
    {
        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertSuccessful();
        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertSuccessful();

        $this->assertSame(1, Company::where('name', 'Jiasheng Riji International Co., Ltd')->count());
        $this->assertSame(2, Product::where('brand', 'PEER')->count());
        $this->assertSame(1, ProformaInvoice::count());
        $this->assertSame(1, Inquiry::count());
        $this->assertSame(1, PurchaseOrder::count());
        $this->assertSame(4, CompanyProduct::count());
    }

    public function test_separate_commission_with_payee_bills_payee_and_adds_commission_cost(): void
    {
        $factory = Company::factory()->create(['name' => 'Factory Co']);
        $payee = Company::factory()->create(['name' => 'Payee Trading']);
        $existing = Product::create(['name' => 'Smith Machine', 'category_id' => Category::first()->id, 'model_number' => 'ZH020B', 'status' => 'active']);

        $data = json_decode(file_get_contents($this->file), true);
        $file = $this->writeJson([
            'client_company_id' => $data['client_company_id'],
            'client_contact_id' => $data['client_contact_id'],
            'payment_term_id' => $data['payment_term_id'],
            'category_id' => $data['category_id'],
            'client_reference' => 'FACTORY - PAYEE',
            'cost_currency_code' => 'USD',
            'fx_rate_cny_per_usd' => null,
            'embedded_commission' => null,
            'pricing' => 'separate_commission',
            'commission_rate' => 5,
            'brand' => null,
            'supplier' => ['company_id' => $factory->id, 'name' => $factory->name],
            'payee_company_id' => $payee->id,
            'supplier_invoice_number' => 'INV-1 - Factory',
            'supplier_invoice_date' => '2026-11-27',
            'lines' => [
                ['model' => 'ZH020B', 'client_code' => 'DPF-ZH020B', 'supplier_code' => 'ZH020B', 'qty' => 10, 'cost' => 808.308],
                ['model' => 'SQ-9105', 'name' => 'Round Rubber Dumbbell', 'client_code' => 'DPF-SQ-9105', 'supplier_code' => 'SQ-9105', 'qty' => 3800, 'unit' => 'kg', 'cost' => 0.85],
            ],
        ]);

        $this->artisan('processes:import-quotation', ['file' => $file, '--apply' => true])->assertSuccessful();

        // Produto existente casa só pelo modelo; o que falta é criado.
        $this->assertSame(1, Product::where('model_number', 'ZH020B')->count());
        $this->assertSame('Round Rubber Dumbbell', Product::where('model_number', 'SQ-9105')->value('name'));
        $this->assertTrue(CompanyProduct::where(['product_id' => $existing->id, 'company_id' => $factory->id, 'role' => 'supplier'])->exists());
        $this->assertTrue((bool) CompanyProduct::where(['product_id' => $existing->id, 'company_id' => $payee->id, 'role' => 'supplier'])->value('is_preferred'));

        $pi = ProformaInvoice::where('client_reference', 'FACTORY - PAYEE')->firstOrFail();
        $items = $pi->items()->orderBy('sort_order')->get();
        $this->assertSame([$payee->id, $payee->id], $items->pluck('supplier_company_id')->all());
        $this->assertSame(8083080, $items[0]->unit_price);
        $this->assertSame($items[0]->unit_cost, $items[0]->unit_price);
        $this->assertSame('kg', $items[1]->unit);

        // 5% de (10 × 808,308 + 3800 × 0,85) = 5% de 11.313,08
        $commission = $pi->additionalCosts()->firstOrFail();
        $this->assertSame('commission', $commission->cost_type->value);
        $this->assertSame('5% comission', $commission->description);
        $this->assertSame(5656540, $commission->amount);

        $po = PurchaseOrder::where('proforma_invoice_id', $pi->id)->firstOrFail();
        $this->assertSame($payee->id, $po->supplier_company_id);
        $this->assertSame('INV-1 - Factory', $po->supplier_invoice_number);
        $this->assertSame(PurchaseOrderStatus::SENT, $po->status);
        $this->assertSame(113130800, $po->total);
    }

    public function test_sale_price_far_from_formula_aborts_without_writing(): void
    {
        $data = json_decode(file_get_contents($this->file), true);
        $data['lines'][0]['sale_usd_sheet'] = 28.0; // fórmula = 27.30
        file_put_contents($this->file, json_encode($data));

        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertFailed();

        $this->assertSame(0, Product::where('brand', 'PEER')->count());
        $this->assertSame(0, ProformaInvoice::count());
    }

    /** Revisão do processo base: G1200 5→8, nova linha 30BD40 (custo inverso), G1200 repetida e GE25 mantidas. */
    private function writeRevision(array $overrides = []): string
    {
        $data = json_decode(file_get_contents($this->file), true);
        $data['revise'] = true;
        $data['revises_client_reference'] = 'PEER TEST';
        $data['client_reference'] = 'PEER TEST REV 3';
        $data['lines'] = [
            ['model' => '30BD40', 'client_code' => '30BD40', 'supplier_code' => '30BD40', 'qty' => 300, 'cost_rmb' => 25.81, 'sale_usd_sheet' => 4.17, 'note' => '4 months delivery'],
            ['model' => 'G1200', 'client_code' => 'G1200-PEER', 'supplier_code' => 'G1200-PEER', 'qty' => 8, 'cost_rmb' => 169, 'sale_usd_sheet' => 27.3, 'note' => null],
            ['model' => 'GE25KRRB', 'client_code' => 'GE25KRRB-PEER', 'supplier_code' => 'GE25KRRB-X', 'qty' => 100, 'cost_rmb' => 31, 'sale_usd_sheet' => 5.01, 'note' => null],
            ['model' => 'G1200', 'client_code' => 'G1200-PEER', 'supplier_code' => 'G1200-PEER', 'qty' => 2, 'cost_rmb' => 169, 'sale_usd_sheet' => 27.3, 'note' => null],
        ];

        $path = tempnam(sys_get_temp_dir(), 'quote').'.json';
        file_put_contents($path, json_encode(array_merge($data, $overrides)));

        return $path;
    }

    public function test_revise_updates_existing_pi_and_resyncs_po(): void
    {
        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertSuccessful();
        $pi = ProformaInvoice::where('client_reference', 'PEER TEST')->firstOrFail();
        $originalIds = $pi->items()->orderBy('sort_order')->pluck('id')->all();

        $revision = $this->writeRevision();
        $this->artisan('processes:import-quotation', ['file' => $revision, '--apply' => true])->assertSuccessful();

        // Reexecutar a revisão não reabre a PI nem regenera nada.
        $transitions = StateTransition::count();
        $scheduleIds = PaymentScheduleItem::orderBy('id')->pluck('id')->all();
        $this->artisan('processes:import-quotation', ['file' => $revision, '--apply' => true])
            ->expectsOutputToContain('revisão sem diferenças')
            ->assertSuccessful();
        $this->assertSame($transitions, StateTransition::count());
        $this->assertSame($scheduleIds, PaymentScheduleItem::orderBy('id')->pluck('id')->all());

        $this->assertSame(1, ProformaInvoice::count());
        $pi = $pi->fresh();
        $this->assertSame('PEER TEST REV 3', $pi->client_reference);
        $this->assertSame(ProformaInvoiceStatus::CONFIRMED, $pi->status);

        $items = $pi->items()->with('product')->orderBy('sort_order')->get();
        $this->assertSame(['30BD40', 'G1200', 'GE25KRRB', 'G1200'], $items->pluck('product.model_number')->all());
        $this->assertSame([300, 8, 100, 2], $items->pluck('quantity')->all());
        // Linhas existentes mantidas (mesmo id), repetidas pareadas na ordem.
        $this->assertSame($originalIds, [$items[1]->id, $items[2]->id, $items[3]->id]);
        $this->assertSame(41700, $items[0]->unit_price);
        $this->assertSame(258100, $items[0]->unit_cost);
        $this->assertSame('4 months delivery', $items[0]->notes);
        $this->assertSame('Sealed for life', $items[2]->notes);

        $po = PurchaseOrder::where('proforma_invoice_id', $pi->id)->firstOrFail();
        $this->assertSame(1, PurchaseOrder::count());
        $this->assertSame(4, $po->items()->count());
        $this->assertSame(300 * 258100 + (8 + 2) * 1690000 + 100 * 310000, $po->fresh()->total);
    }

    public function test_revise_overwrites_supplier_link_cost(): void
    {
        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertSuccessful();
        $product = Product::create(['name' => 'Bearing 30BD40 PEER', 'category_id' => Category::first()->id, 'brand' => 'PEER', 'model_number' => '30BD40', 'status' => 'active']);
        $supplier = Company::where('name', 'Jiasheng Riji International Co., Ltd')->firstOrFail();
        CompanyProduct::create(['company_id' => $supplier->id, 'product_id' => $product->id, 'role' => 'supplier', 'unit_price' => 370000, 'currency_code' => 'CNY']);

        $this->artisan('processes:import-quotation', ['file' => $this->writeRevision(), '--apply' => true])->assertSuccessful();

        $this->assertSame(258100, CompanyProduct::where(['company_id' => $supplier->id, 'product_id' => $product->id, 'role' => 'supplier'])->value('unit_price'));
    }

    public function test_revise_aborts_when_pi_has_lines_missing_from_json(): void
    {
        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertSuccessful();

        $data = json_decode(file_get_contents($this->writeRevision()), true);
        array_pop($data['lines']); // segunda linha G1200 some
        $path = tempnam(sys_get_temp_dir(), 'quote').'.json';
        file_put_contents($path, json_encode($data));

        $this->artisan('processes:import-quotation', ['file' => $path, '--apply' => true])->assertFailed();

        $pi = ProformaInvoice::firstOrFail();
        $this->assertSame('PEER TEST', $pi->client_reference);
        $this->assertSame(ProformaInvoiceStatus::CONFIRMED, $pi->status);
        $this->assertSame([5, 100, 2], $pi->items()->orderBy('sort_order')->pluck('quantity')->all());
        $this->assertSame(0, Product::where('model_number', '30BD40')->count());
    }

    public function test_revise_without_existing_pi_aborts(): void
    {
        $this->artisan('processes:import-quotation', ['file' => $this->writeRevision(), '--apply' => true])->assertFailed();

        $this->assertSame(0, ProformaInvoice::count());
    }

    /** JSON base com foto na linha GE25KRRB; a foto fica numa pasta ao lado do JSON. */
    private function writeWithPhoto(): string
    {
        $data = json_decode(file_get_contents($this->file), true);
        $dir = sys_get_temp_dir().'/quote-photos-'.uniqid();
        mkdir($dir);
        file_put_contents($dir.'/GE25KRRB.jpg', 'fake-jpeg-bytes');
        $data['lines'][1]['photo'] = basename($dir).'/GE25KRRB.jpg';

        $path = sys_get_temp_dir().'/'.uniqid('quote').'.json';
        file_put_contents($path, json_encode($data));

        return $path;
    }

    public function test_photo_is_attached_to_product_without_image(): void
    {
        Storage::fake('public');

        $this->artisan('processes:import-quotation', ['file' => $this->writeWithPhoto(), '--apply' => true])
            ->expectsOutputToContain('Fotos: 1 anexada(s)')
            ->assertSuccessful();

        $product = Product::where('model_number', 'GE25KRRB')->firstOrFail();
        $image = $product->images()->sole();
        $this->assertTrue($image->is_primary);
        $this->assertSame('GE25KRRB.jpg', $image->original_name);
        $this->assertSame($image->path, $product->fresh()->avatar);
        Storage::disk('public')->assertExists($image->path);
        $this->assertSame(0, Product::where('model_number', 'G1200')->firstOrFail()->images()->count());
    }

    public function test_photo_skips_product_that_already_has_an_image(): void
    {
        Storage::fake('public');
        $product = Product::create(['name' => 'Bearing GE25KRRB PEER', 'category_id' => Category::first()->id, 'brand' => 'PEER', 'model_number' => 'GE25KRRB', 'status' => 'active']);
        ProductImage::create(['product_id' => $product->id, 'disk' => 'public', 'path' => 'product-images/existing.jpg', 'sort_order' => 0, 'is_primary' => true]);

        $this->artisan('processes:import-quotation', ['file' => $this->writeWithPhoto(), '--apply' => true])->assertSuccessful();

        $this->assertSame(['product-images/existing.jpg'], $product->images()->pluck('path')->all());
    }

    public function test_dry_run_leaves_no_photo_files(): void
    {
        Storage::fake('public');

        $this->artisan('processes:import-quotation', ['file' => $this->writeWithPhoto()])->assertSuccessful();

        $this->assertSame(0, ProductImage::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('public')->directories('product-images'));
    }

    public function test_rerun_attaches_photo_without_touching_schedules(): void
    {
        Storage::fake('public');
        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertSuccessful();
        $pi = ProformaInvoice::firstOrFail();
        $scheduleIds = PaymentScheduleItem::orderBy('id')->pluck('id')->all();
        $transitions = StateTransition::count();

        $this->artisan('processes:import-quotation', ['file' => $this->writeWithPhoto(), '--apply' => true])->assertSuccessful();

        // Regenerar apagaria as parcelas e o override do depósito.
        $this->assertSame($scheduleIds, PaymentScheduleItem::orderBy('id')->pluck('id')->all());
        $this->assertNotNull(PaymentScheduleItem::where('payable_type', ProformaInvoice::class)->where('payable_id', $pi->id)
            ->where('percentage', 30)->value('overridden_at'));
        $this->assertSame($transitions, StateTransition::count());
        $this->assertSame(1, Product::where('model_number', 'GE25KRRB')->firstOrFail()->images()->count());
    }

    public function test_missing_photo_aborts_before_writing(): void
    {
        $data = json_decode(file_get_contents($this->file), true);
        $data['lines'][0]['photo'] = 'nao-existe/G1200.jpg';
        file_put_contents($this->file, json_encode($data));

        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertFailed();

        $this->assertSame(0, ProformaInvoice::count());
        $this->assertSame(0, Product::count());
    }

    public function test_supplier_match_name_requires_exactly_one_company(): void
    {
        $data = json_decode(file_get_contents($this->file), true);
        $data['supplier'] = ['match_name' => 'Rongchang Anda', 'name' => 'Rongchang'];
        file_put_contents($this->file, json_encode($data));

        // Nenhuma empresa: aborta sem gravar.
        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertFailed();
        $this->assertSame(0, ProformaInvoice::count());

        $factory = Company::factory()->create(['name' => 'Qingdao Rongchang Anda Machinery (Harvester Slats)']);
        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertSuccessful();
        $this->assertSame($factory->id, PurchaseOrder::firstOrFail()->supplier_company_id);

        // Duas empresas casando: aborta (nunca escolhe uma por conta própria).
        Company::factory()->create(['name' => 'Rongchang Anda Trading']);
        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertFailed();
    }
}

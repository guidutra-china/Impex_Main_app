<?php

namespace Tests\Feature\Console;

use App\Domain\Catalog\Actions\GenerateProductSkuAction;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\CompanyProduct;
use App\Domain\Catalog\Models\Product;
use App\Domain\CRM\Models\Company;
use App\Domain\CRM\Models\Contact;
use App\Domain\Financial\Models\PaymentScheduleItem;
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

    public function test_sale_price_far_from_formula_aborts_without_writing(): void
    {
        $data = json_decode(file_get_contents($this->file), true);
        $data['lines'][0]['sale_usd_sheet'] = 28.0; // fórmula = 27.30
        file_put_contents($this->file, json_encode($data));

        $this->artisan('processes:import-quotation', ['file' => $this->file, '--apply' => true])->assertFailed();

        $this->assertSame(0, Product::where('brand', 'PEER')->count());
        $this->assertSame(0, ProformaInvoice::count());
    }
}

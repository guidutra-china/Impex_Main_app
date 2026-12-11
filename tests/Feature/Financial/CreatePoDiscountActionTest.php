<?php

namespace Tests\Feature\Financial;

use App\Domain\CRM\Models\Company;
use App\Domain\Financial\Actions\CreatePoDiscountAction;
use App\Domain\Financial\Actions\GeneratePaymentScheduleAction;
use App\Domain\Financial\Enums\AdditionalCostType;
use App\Domain\Financial\Enums\BillableTo;
use App\Domain\Financial\Models\AdditionalCost;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use App\Domain\PurchaseOrders\Models\PurchaseOrderItem;
use App\Domain\Settings\Enums\CalculationBase;
use App\Domain\Settings\Models\PaymentTerm;
use App\Domain\Settings\Models\PaymentTermStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Atalho "Lançar desconto" da tela da PO: o custo (tipo Desconto, billable
 * SUPPLIER) nasce na PI do processo e o crédito ancora na PO certa — mesmo
 * numa PI multi-fornecedor.
 */
class CreatePoDiscountActionTest extends TestCase
{
    use RefreshDatabase;

    private ProformaInvoice $pi;

    private Company $supplierA;

    private Company $supplierB;

    private PurchaseOrder $poA;

    private PurchaseOrder $poB;

    protected function setUp(): void
    {
        parent::setUp();

        $client = Company::create(['name' => 'Buyer Co', 'status' => 'active']);
        $this->supplierA = Company::create(['name' => 'Supplier A', 'status' => 'active']);
        $this->supplierB = Company::create(['name' => 'Supplier B', 'status' => 'active']);

        $this->pi = ProformaInvoice::factory()->create([
            'company_id' => $client->id,
            'currency_code' => 'USD',
        ]);

        $this->poA = PurchaseOrder::create([
            'proforma_invoice_id' => $this->pi->id,
            'supplier_company_id' => $this->supplierA->id,
            'currency_code' => 'USD',
            'issue_date' => '2026-08-01',
        ]);

        $this->poB = PurchaseOrder::create([
            'proforma_invoice_id' => $this->pi->id,
            'supplier_company_id' => $this->supplierB->id,
            'currency_code' => 'USD',
            'issue_date' => '2026-08-02',
        ]);
    }

    private function creditPsiFor(AdditionalCost $cost): ?PaymentScheduleItem
    {
        return PaymentScheduleItem::where('source_type', AdditionalCost::class)
            ->where('source_id', $cost->id)
            ->where('is_credit', true)
            ->first();
    }

    public function test_po_discount_creates_cost_on_pi_and_credit_on_that_po(): void
    {
        $cost = app(CreatePoDiscountAction::class)->execute($this->poA, 1_500_000, 'Desconto negociado', 5.0);

        $cost->refresh();
        $this->assertSame(AdditionalCostType::DISCOUNT, $cost->cost_type);
        $this->assertSame(BillableTo::SUPPLIER, $cost->billable_to);
        $this->assertSame($this->supplierA->id, $cost->supplier_company_id);
        $this->assertSame(-1_500_000, $cost->amount, 'Sinal normalizado pelo model.');
        $this->assertSame(ProformaInvoice::class, $cost->costable_type, 'Custo vive na PI do processo.');
        $this->assertStringContainsString('5%', $cost->notes);

        $psi = $this->creditPsiFor($cost);
        $this->assertNotNull($psi);
        $this->assertSame(1_500_000, $psi->amount);
        $this->assertTrue($psi->is_credit);
        $this->assertStringStartsWith('Discount:', $psi->label);
    }

    public function test_credit_anchors_on_the_matching_supplier_po_not_the_first(): void
    {
        // Desconto lançado a partir da PO-B: numa PI multi-fornecedor, o
        // crédito NÃO pode cair na PO-A (primeira PO da PI).
        $cost = app(CreatePoDiscountAction::class)->execute($this->poB, 1_000_000, 'Desconto fornecedor B');

        $psi = $this->creditPsiFor($cost);
        $this->assertSame(PurchaseOrder::class, $psi->payable_type);
        $this->assertSame($this->poB->id, $psi->payable_id, 'Crédito ancora na PO do fornecedor do custo.');
    }

    public function test_generate_creates_base_installments_when_po_already_has_discount_credit(): void
    {
        // Caso PO-2026-00108: desconto lançado antes de definir a condição de pagamento.
        // O crédito do desconto não pode contar como "cronograma já existe".
        PurchaseOrderItem::create([
            'purchase_order_id' => $this->poA->id, 'description' => 'Item',
            'quantity' => 100, 'unit' => 'pcs', 'unit_cost' => 1_000_000, // 100 × 100,00 = 10.000,00
        ]);
        app(CreatePoDiscountAction::class)->execute($this->poA, 2_000_000, 'Desconto 2%', 2.0);

        $term = PaymentTerm::create(['name' => '30/70', 'is_active' => true]);
        PaymentTermStage::create(['payment_term_id' => $term->id, 'sort_order' => 1, 'percentage' => 30, 'days' => 0, 'calculation_base' => CalculationBase::ORDER_DATE]);
        PaymentTermStage::create(['payment_term_id' => $term->id, 'sort_order' => 2, 'percentage' => 70, 'days' => 0, 'calculation_base' => CalculationBase::BEFORE_SHIPMENT]);
        $this->poA->update(['payment_term_id' => $term->id]);

        $created = app(GeneratePaymentScheduleAction::class)->execute($this->poA->fresh());

        $this->assertSame(2, $created);
        $items = PaymentScheduleItem::where('payable_type', PurchaseOrder::class)
            ->where('payable_id', $this->poA->id)->get();
        $base = $items->where('is_credit', false)->sortBy('sort_order')->values();
        $this->assertSame([30_000_000, 70_000_000], $base->pluck('amount')->map(fn ($a) => (int) $a)->all());
        $this->assertCount(1, $items->where('is_credit', true), 'Crédito do desconto preservado, sem duplicar.');
        $this->assertSame(2_000_000, (int) $items->firstWhere('is_credit', true)->amount);

        // Segunda chamada continua idempotente.
        $this->assertSame(0, app(GeneratePaymentScheduleAction::class)->execute($this->poA->fresh()));
    }
}

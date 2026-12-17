<?php

namespace Tests\Feature\Financial;

use App\Domain\CRM\Models\Company;
use App\Domain\Financial\Enums\BillableTo;
use App\Domain\Financial\Enums\PaymentDirection;
use App\Domain\Financial\Enums\PaymentScheduleStatus;
use App\Domain\Financial\Enums\PaymentStatus;
use App\Domain\Financial\Models\AdditionalCost;
use App\Domain\Financial\Models\Payment;
use App\Domain\Financial\Models\PaymentAllocation;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Financial\Queries\OpenScheduleItemsQuery;
use App\Domain\Logistics\Enums\ShipmentStatus;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use App\Filament\Pages\AccountsPayableOpenItems;
use App\Filament\Pages\Widgets\AccountsPayableTotalsWidget;
use App\Filament\Resources\Finance\AccountsPayable\Pages\CreateAccountsPayable;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Paridade da worklist de Contas a Pagar com a de Contas a Receber: a página
 * renderiza, lista só o lado fornecedor e o "Registrar pagamento" leva os
 * itens escolhidos para o formulário de pagamento.
 */
class AccountsPayableOpenItemsTest extends TestCase
{
    use RefreshDatabase;

    private function adminActing(): User
    {
        $admin = User::factory()->create();
        Gate::before(fn (User $u) => $u->id === $admin->id ? true : null);
        $this->actingAs($admin);
        Filament::setCurrentPanel('admin');

        return $admin;
    }

    private function supplierPo(Company $supplier): PurchaseOrder
    {
        $pi = ProformaInvoice::factory()->create(['currency_code' => 'USD']);

        return PurchaseOrder::create([
            'proforma_invoice_id' => $pi->id,
            'supplier_company_id' => $supplier->id,
            'currency_code' => 'USD',
            'issue_date' => '2026-08-01',
        ]);
    }

    private function openPoItem(PurchaseOrder $po, int $amount = 1_000_000): PaymentScheduleItem
    {
        return PaymentScheduleItem::create([
            'payable_type' => PurchaseOrder::class,
            'payable_id' => $po->id,
            'label' => 'Installment',
            'percentage' => 100,
            'amount' => $amount,
            'currency_code' => 'USD',
            'due_date' => '2026-07-01',
            'status' => PaymentScheduleStatus::DUE,
            'is_credit' => false,
        ]);
    }

    public function test_the_page_renders_and_lists_supplier_items(): void
    {
        $this->adminActing();

        $supplier = Company::factory()->create();
        $item = $this->openPoItem($this->supplierPo($supplier));

        Livewire::test(AccountsPayableOpenItems::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$item]);
    }

    public function test_client_receivables_stay_out_of_the_payables_list(): void
    {
        $this->adminActing();

        $pi = ProformaInvoice::factory()->create(['currency_code' => 'USD']);
        $clientItem = PaymentScheduleItem::create([
            'payable_type' => ProformaInvoice::class,
            'payable_id' => $pi->id,
            'label' => 'Installment',
            'percentage' => 100,
            'amount' => 1_000_000,
            'currency_code' => 'USD',
            'due_date' => '2026-07-01',
            'status' => PaymentScheduleStatus::DUE,
            'is_credit' => false,
        ]);

        Livewire::test(AccountsPayableOpenItems::class)
            ->assertCanNotSeeTableRecords([$clientItem]);
    }

    /**
     * Regressão: o closure de busca recebia um parâmetro com nome diferente de
     * $query, o Filament não conseguia injetar e o container montava um Builder
     * sem model — "newQueryWithoutRelationships() on null" ao pesquisar.
     */
    public function test_searching_by_supplier_name_filters_the_list(): void
    {
        $this->adminActing();

        $acme = Company::factory()->create(['name' => 'Acme Industrial']);
        $globex = Company::factory()->create(['name' => 'Globex Manufacturing']);
        $mine = $this->openPoItem($this->supplierPo($acme));
        $other = $this->openPoItem($this->supplierPo($globex));

        Livewire::test(AccountsPayableOpenItems::class)
            ->searchTable('Acme')
            ->assertOk()
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_filtering_by_supplier_narrows_the_list(): void
    {
        $this->adminActing();

        $acme = Company::factory()->create(['name' => 'Acme Industrial']);
        $globex = Company::factory()->create(['name' => 'Globex Manufacturing']);
        $mine = $this->openPoItem($this->supplierPo($acme));
        $other = $this->openPoItem($this->supplierPo($globex));

        Livewire::test(AccountsPayableOpenItems::class)
            ->filterTable('counterparty', $acme->id)
            ->assertOk()
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$other]);
    }

    /**
     * A perna pagável de um custo adicional pertence ao fornecedor nomeado no
     * custo, não ao dono do documento — o filtro tem que concordar com o nome
     * exibido na coluna.
     */
    public function test_filtering_by_supplier_catches_supplier_payable_cost_rows(): void
    {
        $this->adminActing();

        $supplier = Company::factory()->create(['name' => 'Acme Industrial']);
        $pi = ProformaInvoice::factory()->create(['currency_code' => 'USD']);

        $cost = $pi->additionalCosts()->create([
            'cost_type' => 'testing',
            'description' => 'Lab test billed by the factory',
            'amount' => 500_000,
            'currency_code' => 'USD',
            'amount_in_document_currency' => 500_000,
            'billable_to' => BillableTo::CLIENT->value,
            'supplier_company_id' => $supplier->id,
            'supplier_payable_amount' => 500_000,
            'status' => 'pending',
        ]);

        $costItem = PaymentScheduleItem::create([
            'payable_type' => ProformaInvoice::class,
            'payable_id' => $pi->id,
            'label' => 'Testing payable',
            'percentage' => 0,
            'amount' => 500_000,
            'currency_code' => 'USD',
            'due_date' => '2026-07-01',
            'status' => PaymentScheduleStatus::DUE,
            'is_credit' => false,
            'source_type' => AdditionalCost::class,
            'source_id' => $cost->id,
            'notes' => PaymentScheduleItem::SUPPLIER_PAYABLE_TAG.' lab',
        ]);

        Livewire::test(AccountsPayableOpenItems::class)
            ->filterTable('counterparty', $supplier->id)
            ->assertCanSeeTableRecords([$costItem]);
    }

    /**
     * Um embarque com as duas pernas a pagar no MESMO custo: o frete é devido
     * ao forwarder e os documentos ao fornecedor. O frete não aparecia em
     * Contas a Pagar (só em aberto no embarque).
     *
     * @return array{forwarder: Company, supplier: Company, client: Company, receivable: PaymentScheduleItem, freight: PaymentScheduleItem, documents: PaymentScheduleItem}
     */
    private function shipmentWithBothPayableLegs(): array
    {
        $client = Company::factory()->create(['name' => 'Importadora Cliente']);
        $forwarder = Company::factory()->create(['name' => 'Laowai Shipping']);
        $forwarder->companyRoles()->create(['role' => 'forwarder']);
        $supplier = Company::factory()->create(['name' => 'Acme Documents']);
        $supplier->companyRoles()->create(['role' => 'supplier']);

        $shipment = Shipment::create([
            'reference' => 'SH-2026-09201',
            'company_id' => $client->id,
            'currency_code' => 'USD',
            'status' => ShipmentStatus::IN_TRANSIT,
            'transport_mode' => 'sea',
        ]);

        $cost = $shipment->additionalCosts()->create([
            'cost_type' => 'freight',
            'description' => 'Ocean freight',
            'amount' => 40_000_000,
            'currency_code' => 'USD',
            'amount_in_document_currency' => 40_000_000,
            'billable_to' => BillableTo::CLIENT->value,
            'forwarder_company_id' => $forwarder->id,
            'forwarder_amount' => 33_000_000,
            'forwarder_currency_code' => 'USD',
            'supplier_company_id' => $supplier->id,
            'supplier_payable_amount' => 2_000_000,
            'status' => 'pending',
        ]);

        $leg = fn (string $label, int $amount, ?string $tag) => PaymentScheduleItem::create([
            'payable_type' => Shipment::class,
            'payable_id' => $shipment->id,
            'label' => $label,
            'percentage' => 0,
            'amount' => $amount,
            'currency_code' => 'USD',
            'status' => PaymentScheduleStatus::DUE,
            'is_credit' => false,
            'source_type' => AdditionalCost::class,
            'source_id' => $cost->id,
            'notes' => $tag,
        ]);

        return [
            'client' => $client,
            'forwarder' => $forwarder,
            'supplier' => $supplier,
            'receivable' => $leg('Freight: Ocean freight', 40_000_000, null),
            'freight' => $leg('Freight payable', 33_000_000, PaymentScheduleItem::FORWARDER_PAYABLE_TAG),
            'documents' => $leg('Other payable', 2_000_000, PaymentScheduleItem::SUPPLIER_PAYABLE_TAG),
        ];
    }

    public function test_forwarder_freight_is_listed_under_the_forwarder(): void
    {
        $this->adminActing();
        $s = $this->shipmentWithBothPayableLegs();

        Livewire::test(AccountsPayableOpenItems::class)
            ->assertCanSeeTableRecords([$s['freight'], $s['documents']])
            ->assertCanNotSeeTableRecords([$s['receivable']])
            ->assertTableColumnStateSet('counterparty', 'Laowai Shipping', $s['freight'])
            ->assertTableColumnStateSet('counterparty', 'Acme Documents', $s['documents']);

        // A perna do forwarder é só a pagar: não vira recebível do cliente.
        $receivables = OpenScheduleItemsQuery::receivables()->pluck('id');
        $this->assertSame([$s['receivable']->id], $receivables->all());
    }

    public function test_filter_separates_the_forwarder_leg_from_the_supplier_leg(): void
    {
        $this->adminActing();
        $s = $this->shipmentWithBothPayableLegs();

        Livewire::test(AccountsPayableOpenItems::class)
            ->filterTable('counterparty', $s['forwarder']->id)
            ->assertCanSeeTableRecords([$s['freight']])
            ->assertCanNotSeeTableRecords([$s['documents']])
            ->filterTable('counterparty', $s['supplier']->id)
            ->assertCanSeeTableRecords([$s['documents']])
            ->assertCanNotSeeTableRecords([$s['freight']]);

        Livewire::test(AccountsPayableTotalsWidget::class, [
            'tableFilters' => ['counterparty' => ['value' => $s['forwarder']->id]],
        ])->assertSee('USD 3,300.00');
    }

    public function test_search_matches_who_is_paid_not_the_shipment_client(): void
    {
        $this->adminActing();
        $s = $this->shipmentWithBothPayableLegs();

        Livewire::test(AccountsPayableOpenItems::class)
            ->searchTable('Laowai')
            ->assertCanSeeTableRecords([$s['freight']])
            ->assertCanNotSeeTableRecords([$s['documents']])
            ->searchTable('Importadora')
            ->assertCanNotSeeTableRecords([$s['freight'], $s['documents']]);
    }

    public function test_register_payment_for_freight_goes_to_the_forwarder(): void
    {
        $this->adminActing();
        $s = $this->shipmentWithBothPayableLegs();
        $params = [
            'company_id' => $s['forwarder']->id,
            'schedule_item_ids' => (string) $s['freight']->id,
        ];

        Livewire::test(AccountsPayableOpenItems::class)
            ->callTableBulkAction('registrarPagamento', [$s['freight']])
            ->assertRedirect(CreateAccountsPayable::getUrl($params));

        Livewire::withQueryParams($params)
            ->test(CreateAccountsPayable::class)
            ->assertOk()
            ->assertFormSet([
                'company_id' => $s['forwarder']->id,
                'amount' => '3300.00',
            ]);
    }

    public function test_the_totals_widget_follows_the_table_filters(): void
    {
        $this->adminActing();

        $acme = Company::factory()->create(['name' => 'Acme Industrial']);
        $globex = Company::factory()->create(['name' => 'Globex Manufacturing']);
        $this->openPoItem($this->supplierPo($acme), 3_000_000);
        $this->openPoItem($this->supplierPo($globex), 2_000_000);

        // Sem filtro: soma tudo.
        Livewire::test(AccountsPayableTotalsWidget::class)
            ->assertSee('USD 500.00');

        // Filtrado por fornecedor: só o que está na tela.
        Livewire::test(AccountsPayableTotalsWidget::class, [
            'tableFilters' => ['counterparty' => ['value' => $acme->id]],
        ])
            ->assertSee('USD 300.00')
            ->assertDontSee('USD 500.00');
    }

    public function test_the_totals_widget_follows_the_search(): void
    {
        $this->adminActing();

        $acme = Company::factory()->create(['name' => 'Acme Industrial']);
        $globex = Company::factory()->create(['name' => 'Globex Manufacturing']);
        $this->openPoItem($this->supplierPo($acme), 3_000_000);
        $this->openPoItem($this->supplierPo($globex), 2_000_000);

        Livewire::test(AccountsPayableTotalsWidget::class, ['tableSearch' => 'Globex'])
            ->assertSee('USD 200.00')
            ->assertDontSee('USD 500.00');
    }

    /** Rodapé das colunas: soma por moeda, descontando pagamentos no saldo. */
    public function test_amount_and_remaining_columns_are_summed_by_currency(): void
    {
        $this->adminActing();

        $acme = Company::factory()->create(['name' => 'Acme Industrial']);
        $globex = Company::factory()->create(['name' => 'Globex Manufacturing']);
        $paid = $this->openPoItem($this->supplierPo($acme), 3_000_000);
        $this->openPoItem($this->supplierPo($acme), 2_000_000);
        $this->openPoItem($this->supplierPo($globex), 7_000_000)->update(['currency_code' => 'CNY']);

        $payment = Payment::create([
            'direction' => PaymentDirection::OUTBOUND,
            'company_id' => $acme->id,
            'amount' => 1_000_000,
            'currency_code' => 'USD',
            'payment_date' => '2026-07-01',
            'status' => PaymentStatus::APPROVED,
        ]);
        PaymentAllocation::create([
            'payment_id' => $payment->id,
            'payment_schedule_item_id' => $paid->id,
            'allocated_amount' => 1_000_000,
            'exchange_rate' => 1,
            'allocated_amount_in_document_currency' => 1_000_000,
        ]);

        $amounts = fn ($page, string $column): string => strip_tags(str_replace('<br>', ' | ', (string) $page->instance()
            ->getTable()->getColumn($column)->getSummarizers()[0]
            ->query($page->instance()->getAllTableSummaryQuery())->getState()));

        $page = Livewire::test(AccountsPayableOpenItems::class)
            ->assertSee('USD 500.00')
            ->assertSee('USD 400.00');
        $this->assertSame('USD 500.00 | CNY 700.00', $amounts($page, 'amount'));
        $this->assertSame('USD 400.00 | CNY 700.00', $amounts($page, 'remaining_amount'));

        $page->filterTable('counterparty', $globex->id)->assertSee('CNY 700.00')->assertDontSee('USD 400.00');
        $this->assertSame('CNY 700.00', $amounts($page, 'remaining_amount'));
    }

    public function test_bulk_action_same_supplier_redirects_to_create(): void
    {
        $this->adminActing();

        $supplier = Company::factory()->create();
        $po = $this->supplierPo($supplier);
        $a = $this->openPoItem($po);
        $b = $this->openPoItem($po);

        Livewire::test(AccountsPayableOpenItems::class)
            ->callTableBulkAction('registrarPagamento', [$a, $b])
            ->assertRedirect(CreateAccountsPayable::getUrl([
                'company_id' => $supplier->id,
                'schedule_item_ids' => "{$a->id},{$b->id}",
            ]));
    }

    public function test_the_create_form_is_prefilled_from_the_worklist_link(): void
    {
        $this->adminActing();

        $supplier = Company::factory()->create();
        $supplier->companyRoles()->create(['role' => 'supplier']);
        $po = $this->supplierPo($supplier);
        $a = $this->openPoItem($po);
        $b = $this->openPoItem($po);

        Livewire::withQueryParams([
            'company_id' => $supplier->id,
            'schedule_item_ids' => "{$a->id},{$b->id}",
        ])
            ->test(CreateAccountsPayable::class)
            ->assertOk()
            ->assertFormSet([
                'company_id' => $supplier->id,
                'currency_code' => 'USD',
                'amount' => '200.00',
            ]);
    }

    public function test_bulk_action_mixed_suppliers_is_blocked(): void
    {
        $this->adminActing();

        $a = $this->openPoItem($this->supplierPo(Company::factory()->create()));
        $b = $this->openPoItem($this->supplierPo(Company::factory()->create()));

        Livewire::test(AccountsPayableOpenItems::class)
            ->callTableBulkAction('registrarPagamento', [$a, $b])
            ->assertNotified()
            ->assertNoRedirect();
    }
}

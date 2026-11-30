<?php

namespace Tests\Feature\Shipments;

use App\Domain\CRM\Models\Company;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\Logistics\Models\ShipmentItem;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Filament\Resources\Shipments\Pages\EditShipment;
use App\Filament\Resources\Shipments\RelationManagers\ItemsRelationManager;
use App\Models\User;
use Database\Factories\ProformaInvoiceItemFactory;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Shipping Items: a primeira coluna numera os itens (1, 2, 3…) pela ordem
 * das linhas do embarque — a mesma numeração do Commercial Invoice.
 */
class ShipmentItemsListItemNumberTest extends TestCase
{
    use RefreshDatabase;

    private Shipment $shipment;

    /** @var array<string, ShipmentItem> */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $user = User::factory()->create();
        Gate::before(fn (User $u) => $u->id === $user->id ? true : null);
        $this->actingAs($user);

        $company = Company::factory()->create();
        $this->shipment = Shipment::factory()->create(['company_id' => $company->id]);
        $pi = ProformaInvoice::factory()->create(['company_id' => $company->id]);

        // Criados fora de ordem: o número segue o sort_order, não o id.
        foreach (['third' => 2, 'first' => 0, 'second' => 1] as $key => $sortOrder) {
            $this->items[$key] = ShipmentItem::create([
                'shipment_id' => $this->shipment->id,
                'proforma_invoice_item_id' => ProformaInvoiceItemFactory::new()->create([
                    'proforma_invoice_id' => $pi->id,
                    'quantity' => 10,
                ])->id,
                'quantity' => ['first' => 3, 'second' => 9, 'third' => 6][$key],
                'sort_order' => $sortOrder,
            ]);
        }

        // Item de outro embarque não entra na contagem.
        ShipmentItem::create([
            'shipment_id' => Shipment::factory()->create(['company_id' => $company->id])->id,
            'proforma_invoice_item_id' => ProformaInvoiceItemFactory::new()->create(['proforma_invoice_id' => $pi->id])->id,
            'quantity' => 1,
            'sort_order' => 0,
        ]);
    }

    private function table()
    {
        return Livewire::test(ItemsRelationManager::class, [
            'ownerRecord' => $this->shipment,
            'pageClass' => EditShipment::class,
        ]);
    }

    public function test_item_number_is_the_first_column_and_follows_the_line_order(): void
    {
        $component = $this->table()
            ->assertSuccessful()
            ->assertCanRenderTableColumn('item_number')
            ->assertTableColumnStateSet('item_number', 1, $this->items['first'])
            ->assertTableColumnStateSet('item_number', 2, $this->items['second'])
            ->assertTableColumnStateSet('item_number', 3, $this->items['third']);

        $this->assertSame('item_number', array_key_first($component->instance()->getTable()->getColumns()));
    }

    public function test_number_stays_with_the_item_when_the_list_is_sorted_by_another_column(): void
    {
        // Ordenado por PI (todas iguais) o banco pode devolver em outra ordem;
        // o número continua sendo o do item no embarque.
        $this->table()
            ->sortTable('proformaInvoiceItem.proformaInvoice.reference', 'desc')
            ->assertTableColumnStateSet('item_number', 1, $this->items['first'])
            ->assertTableColumnStateSet('item_number', 3, $this->items['third']);
    }

    public function test_reordering_the_lines_renumbers_the_items(): void
    {
        $this->table()
            ->call('reorderTable', [
                (string) $this->items['third']->id,
                (string) $this->items['first']->id,
                (string) $this->items['second']->id,
            ])
            ->assertTableColumnStateSet('item_number', 1, $this->items['third'])
            ->assertTableColumnStateSet('item_number', 2, $this->items['first'])
            ->assertTableColumnStateSet('item_number', 3, $this->items['second']);
    }
}

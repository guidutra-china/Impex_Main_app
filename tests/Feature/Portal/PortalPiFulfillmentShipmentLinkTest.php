<?php

namespace Tests\Feature\Portal;

use App\Domain\CRM\Models\Company;
use App\Domain\Logistics\Enums\ShipmentStatus;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\Logistics\Models\ShipmentItem;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\ProformaInvoices\Models\ProformaInvoiceItem;
use App\Filament\Portal\Resources\ProformaInvoiceResource\Widgets\PortalShipmentFulfillmentWidget;
use App\Filament\Portal\Resources\ShipmentResource;
use App\Filament\Resources\ProformaInvoices\Widgets\ShipmentFulfillmentWidget;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Portal do cliente → Proforma Invoice → Cumprimento de Remessas: na lista
 * de produtos, cada referência da coluna "Remessa" leva à remessa no Portal.
 */
class PortalPiFulfillmentShipmentLinkTest extends TestCase
{
    use RefreshDatabase;

    private Company $client;

    private ProformaInvoice $pi;

    private ProformaInvoiceItem $piItem;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::findOrCreate('portal:view-shipments', 'web');

        $this->client = Company::create(['name' => 'Client '.uniqid(), 'status' => 'active']);
        $this->client->companyRoles()->create(['role' => 'client']);

        $this->pi = ProformaInvoice::factory()->create([
            'company_id' => $this->client->id,
            'reference' => 'PI-2026-09101',
        ]);
        $this->piItem = ProformaInvoiceItem::factory()->create([
            'proforma_invoice_id' => $this->pi->id,
            'quantity' => 100,
        ]);
    }

    public function test_shipment_reference_links_to_the_shipment_in_the_portal(): void
    {
        $first = $this->ship('SH-2026-09101', 40);
        $second = $this->ship('SH-2026-09102', 60);
        $this->actingAsPortalUser();

        $expected = [
            'SH-2026-09101' => ShipmentResource::getUrl('view', ['record' => $first], panel: 'portal', tenant: $this->client),
            'SH-2026-09102' => ShipmentResource::getUrl('view', ['record' => $second], panel: 'portal', tenant: $this->client),
        ];

        $item = $this->viewData()['items'][0];
        $this->assertSame(array_keys($expected), $item['shipment_refs']);
        $this->assertSame($expected, $item['shipment_links']);

        $html = Livewire::test(PortalShipmentFulfillmentWidget::class, ['record' => $this->pi])->html();
        foreach ($expected as $reference => $url) {
            $this->assertMatchesRegularExpression(
                '/<a href="'.preg_quote(e($url), '/').'"[^>]*>\s*'.preg_quote($reference, '/').'\s*<\/a>/',
                $html,
            );
        }
    }

    public function test_the_same_shipment_on_one_line_twice_is_linked_once(): void
    {
        $shipment = $this->ship('SH-2026-09103', 40);
        ShipmentItem::create([
            'shipment_id' => $shipment->id,
            'proforma_invoice_item_id' => $this->piItem->id,
            'quantity' => 10,
            'unit' => 'pcs',
        ]);
        $this->actingAsPortalUser();

        $item = $this->viewData()['items'][0];

        $this->assertSame(['SH-2026-09103'], $item['shipment_refs']);
        $this->assertCount(1, $item['shipment_links']);
    }

    public function test_without_permission_to_see_shipments_the_reference_stays_as_text(): void
    {
        $this->ship('SH-2026-09104', 40);
        $this->actingAsPortalUser(canViewShipments: false);

        $item = $this->viewData()['items'][0];
        $this->assertSame(['SH-2026-09104'], $item['shipment_refs']);
        $this->assertSame([], $item['shipment_links']);

        Livewire::test(PortalShipmentFulfillmentWidget::class, ['record' => $this->pi])
            ->assertSee('SH-2026-09104')
            ->assertDontSeeHtml('/shipments/');
    }

    public function test_shipment_of_another_company_is_not_linked(): void
    {
        // Embarque consolidado em nome de outra empresa: a página do Portal é
        // restrita ao tenant, então o link daria 404.
        $other = Company::create(['name' => 'Other '.uniqid(), 'status' => 'active']);
        $this->ship('SH-2026-09105', 40, $other);
        $this->actingAsPortalUser();

        $item = $this->viewData()['items'][0];

        $this->assertSame(['SH-2026-09105'], $item['shipment_refs']);
        $this->assertSame([], $item['shipment_links']);
    }

    public function test_admin_widget_keeps_plain_references(): void
    {
        // A view é compartilhada com os widgets do admin e do fornecedor, que
        // não informam links: a referência continua como texto.
        $this->ship('SH-2026-09106', 40);
        $this->actingAs(User::factory()->create());

        $html = Livewire::test(ShipmentFulfillmentWidget::class, ['record' => $this->pi])->html();

        $this->assertStringContainsString('SH-2026-09106', $html);
        $this->assertStringNotContainsString('<a href', $html);
    }

    private function ship(string $reference, int $quantity, ?Company $company = null): Shipment
    {
        $shipment = Shipment::create([
            'reference' => $reference,
            'company_id' => ($company ?? $this->client)->id,
            'currency_code' => 'USD',
            'status' => ShipmentStatus::IN_TRANSIT,
            'transport_mode' => 'sea',
            'origin_port' => 'Shanghai',
            'destination_port' => 'Santos',
        ]);

        ShipmentItem::create([
            'shipment_id' => $shipment->id,
            'proforma_invoice_item_id' => $this->piItem->id,
            'quantity' => $quantity,
            'unit' => 'pcs',
        ]);

        return $shipment;
    }

    /**
     * Sempre depois de criar os registros: com o tenant definido, o hook de
     * criação reescreve o company_id para a empresa do Portal.
     */
    private function actingAsPortalUser(bool $canViewShipments = true): void
    {
        $user = User::factory()->create(['company_id' => $this->client->id]);
        if ($canViewShipments) {
            $user->givePermissionTo('portal:view-shipments');
        }
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        Filament::setTenant($this->client);
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(): array
    {
        $widget = new PortalShipmentFulfillmentWidget;
        $widget->record = $this->pi->fresh();

        return (new \ReflectionMethod($widget, 'getViewData'))->invoke($widget);
    }
}

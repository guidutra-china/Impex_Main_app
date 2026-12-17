<?php

namespace Tests\Feature\Financial;

use App\Domain\CRM\Models\Company;
use App\Domain\Financial\Actions\GeneratePaymentScheduleAction;
use App\Domain\Financial\Actions\SetManualDueDateAction;
use App\Domain\Financial\Actions\SyncDueDatesAction;
use App\Domain\Financial\Enums\DebitNoteStatus;
use App\Domain\Financial\Enums\PartyType;
use App\Domain\Financial\Enums\PaymentScheduleStatus;
use App\Domain\Financial\Models\AdditionalCost;
use App\Domain\Financial\Models\DebitNote;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\Logistics\Models\ShipmentItem;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\ProformaInvoices\Models\ProformaInvoiceItem;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use App\Domain\Settings\Enums\CalculationBase;
use App\Domain\Settings\Models\PaymentTerm;
use App\Domain\Settings\Models\PaymentTermStage;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AutomaticDueDatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-17 10:00:00');
    }

    private function pi(array $attributes = []): ProformaInvoice
    {
        return ProformaInvoice::factory()->create(array_merge([
            'issue_date' => '2026-12-01',
            'currency_code' => 'USD',
            'status' => 'confirmed',
        ], $attributes));
    }

    private function shipment(array $attributes = []): Shipment
    {
        return Shipment::factory()->create(array_merge([
            'etd' => '2027-01-10',
            'eta' => '2027-02-20',
            'actual_departure' => null,
            'actual_arrival' => null,
            'transport_mode' => 'sea',
        ], $attributes));
    }

    private function item($payable, array $attributes = []): PaymentScheduleItem
    {
        return PaymentScheduleItem::create(array_merge([
            'payable_type' => $payable::class,
            'payable_id' => $payable->id,
            'label' => 'Parcela',
            'percentage' => 50,
            'amount' => 1_000_000,
            'currency_code' => 'USD',
            'due_condition' => CalculationBase::SHIPMENT_DATE,
            'status' => PaymentScheduleStatus::PENDING,
            'is_credit' => false,
        ], $attributes))->fresh();
    }

    private function cost($payable, string $notes = ''): PaymentScheduleItem
    {
        return $this->item($payable, [
            'due_condition' => null,
            'source_type' => AdditionalCost::class,
            'source_id' => 999,
            'notes' => $notes,
        ]);
    }

    private function assertDue(string $date, string $origin, PaymentScheduleItem $item): void
    {
        $item->refresh();

        $this->assertSame([$date, $origin], [$item->due_date?->toDateString(), $item->due_date_origin]);
    }

    public function test_each_condition_follows_its_date(): void
    {
        $pi = $this->pi();
        $link = ['shipment_id' => $this->shipment()->id];

        $this->assertDue('2026-12-01', 'confirmed', $this->item($pi, ['due_condition' => CalculationBase::ORDER_DATE]));
        $this->assertDue('2027-01-08', 'confirmed', $this->item($pi, $link + ['due_condition' => CalculationBase::BEFORE_SHIPMENT]));
        $this->assertDue('2027-01-10', 'confirmed', $this->item($pi, $link));
        $this->assertDue('2027-02-20', 'confirmed', $this->item($pi, $link + ['due_condition' => CalculationBase::DELIVERY_DATE]));
    }

    public function test_shipment_costs_are_due_three_days_before_arrival_for_every_leg(): void
    {
        $shipment = $this->shipment();

        foreach (['', PaymentScheduleItem::FORWARDER_PAYABLE_TAG, PaymentScheduleItem::SUPPLIER_PAYABLE_TAG] as $tag) {
            $this->assertDue('2027-02-17', 'confirmed', $this->cost($shipment, $tag));
        }
    }

    public function test_without_shipment_the_date_is_estimated_from_the_issue_date(): void
    {
        $pi = $this->pi();

        $this->assertDue('2027-01-10', 'estimated', $this->item($pi));
        $this->assertDue('2027-02-19', 'estimated', $this->item($pi, ['due_condition' => CalculationBase::DELIVERY_DATE]));
    }

    public function test_po_expected_delivery_has_priority_and_updates_pi_and_po(): void
    {
        $pi = $this->pi();
        $po = PurchaseOrder::factory()->create([
            'proforma_invoice_id' => $pi->id,
            'issue_date' => '2026-12-01',
            'expected_delivery_date' => null,
            'status' => 'confirmed',
        ]);
        $items = [$this->item($pi), $this->item($po)];

        $po->update(['expected_delivery_date' => '2027-03-05']);

        foreach ($items as $item) {
            $this->assertDue('2027-03-05', 'estimated', $item);
        }
    }

    public function test_expired_estimate_moves_thirty_days_ahead_and_then_stays(): void
    {
        $item = $this->item($this->pi(['issue_date' => '2026-01-10']));
        $this->assertDue('2027-01-16', 'estimated', $item);

        Carbon::setTestNow('2026-12-27 10:00:00');
        $this->assertSame([], app(SyncDueDatesAction::class)->all());

        Carbon::setTestNow('2027-01-17 10:00:00');
        app(SyncDueDatesAction::class)->all();
        $this->assertDue('2027-02-16', 'estimated', $item);
    }

    public function test_shipment_without_eta_estimates_arrival_by_transport_mode(): void
    {
        $sea = $this->shipment(['eta' => null]);
        $air = $this->shipment(['eta' => null, 'transport_mode' => 'air']);

        $this->assertDue('2027-02-16', 'estimated', $this->cost($sea));
        $this->assertDue('2027-01-10', 'estimated', $this->cost($air));
    }

    public function test_changing_shipment_dates_recalculates_open_installments_only(): void
    {
        $pi = $this->pi();
        $shipment = $this->shipment();
        $open = $this->item($pi, ['shipment_id' => $shipment->id]);
        $mirror = $this->item($shipment);
        $paid = $this->item($pi, ['shipment_id' => $shipment->id, 'status' => PaymentScheduleStatus::PAID, 'due_date' => '2027-01-10']);
        $other = $this->item($pi, ['due_date' => '2027-01-15']);

        $shipment->update(['etd' => '2027-01-25']);

        $this->assertDue('2027-01-25', 'confirmed', $open);
        $this->assertDue('2027-01-25', 'confirmed', $mirror);
        $this->assertDue('2027-01-10', 'confirmed', $paid);
        $this->assertDue('2027-01-15', 'confirmed', $other);
        $this->assertSame(1_000_000, (int) $open->amount);
    }

    public function test_document_costs_follow_the_last_installment(): void
    {
        $pi = $this->pi();
        $shipment = $this->shipment();
        $cost = $this->cost($pi);
        $this->assertDue('2027-01-10', 'estimated', $cost);

        $this->item($pi, ['due_condition' => CalculationBase::ORDER_DATE]);
        $this->item($pi, ['shipment_id' => $shipment->id]);
        $this->assertDue('2027-01-10', 'confirmed', $cost);

        $shipment->update(['etd' => '2027-01-30']);
        $this->assertDue('2027-01-30', 'confirmed', $cost);
    }

    public function test_debit_note_without_due_date_gets_the_default_term(): void
    {
        $note = DebitNote::create([
            'company_id' => Company::factory()->create()->id,
            'party_type' => PartyType::CLIENT,
            'currency_code' => 'USD',
            'status' => DebitNoteStatus::ISSUED,
            'issued_at' => '2026-12-10',
        ]);
        $item = $this->item($note, ['due_condition' => null]);
        $this->assertDue('2027-01-09', 'confirmed', $item);

        $note->update(['due_date' => '2027-01-20']);
        $this->assertDue('2027-01-20', 'confirmed', $item);
    }

    public function test_credits_stay_without_due_date(): void
    {
        $this->assertNull($this->item($this->pi(), ['is_credit' => true])->due_date);
    }

    public function test_manual_date_survives_shipment_changes_and_direct_writes(): void
    {
        $shipment = $this->shipment();
        $item = $this->item($this->pi(), ['shipment_id' => $shipment->id]);

        app(SetManualDueDateAction::class)->lock($item, '2027-03-31');
        $shipment->update(['etd' => '2027-01-25']);
        app(SyncDueDatesAction::class)->all();
        $item->fresh()->update(['due_date' => '2027-05-05', 'amount' => 2_000_000]);

        $this->assertDue('2027-03-31', 'manual', $item);
        $this->assertSame(2_000_000, (int) $item->amount);

        app(SetManualDueDateAction::class)->unlock($item);
        $this->assertDue('2027-01-25', 'confirmed', $item);
    }

    public function test_manual_date_survives_schedule_regeneration_and_reaches_the_mirror(): void
    {
        $term = PaymentTerm::create(['name' => 'Term', 'is_active' => true]);
        PaymentTermStage::create([
            'payment_term_id' => $term->id, 'sort_order' => 1,
            'percentage' => 100, 'days' => 0, 'calculation_base' => CalculationBase::SHIPMENT_DATE,
        ]);
        $pi = $this->pi(['payment_term_id' => $term->id]);
        $piItem = ProformaInvoiceItem::create([
            'proforma_invoice_id' => $pi->id, 'description' => 'Widget',
            'quantity' => 100, 'unit_price' => 10_000, 'sort_order' => 1,
        ]);
        $shipment = $this->shipment(['company_id' => $pi->company_id, 'status' => 'booked', 'currency_code' => 'USD']);
        ShipmentItem::create([
            'shipment_id' => $shipment->id, 'proforma_invoice_item_id' => $piItem->id,
            'quantity' => 100, 'total_weight' => 1, 'total_volume' => 0, 'sort_order' => 1,
        ]);

        $generator = app(GeneratePaymentScheduleAction::class);
        $generator->regenerate($pi->fresh());
        $generator->regenerateForShipment($shipment->fresh());

        $onPi = fn () => PaymentScheduleItem::where('payable_type', ProformaInvoice::class)->where('shipment_id', $shipment->id)->sole();
        $mirror = fn () => PaymentScheduleItem::where('payable_type', Shipment::class)->where('payable_id', $shipment->id)->sole();
        $this->assertDue('2027-01-10', 'confirmed', $onPi());

        app(SetManualDueDateAction::class)->lock($onPi(), '2027-04-15');
        $this->assertDue('2027-04-15', 'manual', $mirror());

        $generator->regenerateForShipment($shipment->fresh());
        $generator->regenerate($pi->fresh());

        $this->assertDue('2027-04-15', 'manual', $onPi());
        $this->assertDue('2027-04-15', 'manual', $mirror());
    }

    public function test_overdue_follows_the_date_and_ignores_estimates(): void
    {
        $pi = $this->pi();
        $late = $this->item($pi, ['due_date' => '2026-12-16']);
        $today = $this->item($pi, ['due_date' => '2026-12-17']);
        $estimated = $this->item($pi, ['due_date' => '2026-12-01', 'due_date_is_estimated' => true]);
        $paid = $this->item($pi, ['due_date' => '2026-12-01', 'status' => PaymentScheduleStatus::PAID]);

        $this->assertSame([$late->id], PaymentScheduleItem::query()->overdue()->pluck('id')->all());
        $this->assertSame(
            [true, false, false, false],
            array_map(fn ($item) => $item->isOverdue(), [$late, $today, $estimated, $paid]),
        );
    }

    public function test_command_simulates_by_default_and_keeps_chosen_dates(): void
    {
        $shipment = $this->shipment();
        $pi = $this->pi();
        $stale = $this->item($pi, ['shipment_id' => $shipment->id, 'due_date' => '2026-11-01']);
        $agreed = $this->item($pi, ['shipment_id' => $shipment->id, 'due_date' => '2026-11-15']);

        $this->artisan('financial:sync-due-dates')->expectsOutputToContain('nada gravado')->assertSuccessful();
        $this->assertDue('2026-11-01', 'confirmed', $stale);

        $this->artisan('financial:sync-due-dates', ['--apply' => true, '--keep' => [$agreed->id]])->assertSuccessful();
        $this->assertDue('2027-01-10', 'confirmed', $stale);
        $this->assertDue('2026-11-15', 'manual', $agreed);
    }
}

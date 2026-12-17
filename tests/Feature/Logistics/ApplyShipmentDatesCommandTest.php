<?php

namespace Tests\Feature\Logistics;

use App\Domain\Financial\Enums\PaymentScheduleStatus;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\Settings\Enums\CalculationBase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplyShipmentDatesCommandTest extends TestCase
{
    use RefreshDatabase;

    private function shipment(string $bl, string $etd = '2026-09-24', ?string $eta = '2026-11-08'): Shipment
    {
        return Shipment::factory()->create(['bl_number' => $bl, 'etd' => $etd, 'eta' => $eta]);
    }

    private function dates(Shipment $shipment): array
    {
        $shipment->refresh();

        return [$shipment->etd?->toDateString(), $shipment->eta?->toDateString()];
    }

    public function test_corrects_only_shipments_still_matching_the_checked_dates(): void
    {
        $ok = $this->shipment('LWS1');
        $touched = $this->shipment('LWS2', '2026-09-30');
        $otherBl = $this->shipment('LWS3');
        $installment = PaymentScheduleItem::create([
            'payable_type' => Shipment::class,
            'payable_id' => $ok->id,
            'label' => 'Parcela',
            'percentage' => 100,
            'amount' => 1_000_000,
            'currency_code' => 'USD',
            'due_condition' => CalculationBase::DELIVERY_DATE,
            'status' => PaymentScheduleStatus::PENDING,
        ]);

        $entry = fn (Shipment $shipment, string $bl) => [
            'reference' => $shipment->reference,
            'bl_number' => $bl,
            'from' => ['etd' => '2026-09-24', 'eta' => '2026-11-08'],
            'to' => ['etd' => '2026-09-27', 'eta' => '2026-12-06'],
        ];
        $file = tempnam(sys_get_temp_dir(), 'dates');
        file_put_contents($file, json_encode([$entry($ok, 'LWS1'), $entry($touched, 'LWS2'), $entry($otherBl, 'LWS9')]));

        $this->artisan('shipments:apply-dates', ['file' => $file])
            ->expectsOutputToContain('1 a alterar, 0 já certos, 2 pulados')->assertSuccessful();
        $this->assertSame(['2026-09-24', '2026-11-08'], $this->dates($ok));

        $this->artisan('shipments:apply-dates', ['file' => $file, '--apply' => true])->assertSuccessful();
        $this->assertSame(['2026-09-27', '2026-12-06'], $this->dates($ok));
        $this->assertSame(['2026-09-30', '2026-11-08'], $this->dates($touched));
        $this->assertSame(['2026-09-24', '2026-11-08'], $this->dates($otherBl));

        // O vencimento espera o financial:sync-due-dates.
        $this->assertSame('2026-11-08', $installment->fresh()->due_date->toDateString());

        $this->artisan('shipments:apply-dates', ['file' => $file, '--apply' => true])
            ->expectsOutputToContain('0 alterados, 1 já certos, 2 pulados');

        unlink($file);
    }
}

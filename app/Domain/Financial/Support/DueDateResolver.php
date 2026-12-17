<?php

namespace App\Domain\Financial\Support;

use App\Domain\Financial\Models\AdditionalCost;
use App\Domain\Financial\Models\DebitNote;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Logistics\Enums\TransportMode;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\Planning\Models\ShipmentPlan;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Enums\PurchaseOrderStatus;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use App\Domain\Settings\DataTransferObjects\CompanySettings;
use App\Domain\Settings\Enums\CalculationBase;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Única fonte da regra de vencimento das parcelas a receber e a pagar:
 *
 *  - pedido / PO / fatura ........ emissão do documento + dias da condição
 *  - antes do embarque ........... ETD − max(dias, 2)
 *  - embarque / BL ............... ETD + dias
 *  - entrega ..................... ETA + dias
 *  - custo do embarque ........... ETA − 3
 *  - custo da PI/PO .............. junto com a última parcela do documento
 *  - perna de fornecedor ......... a data informada no custo, se houver
 *  - Debit Note .................. a data informada, ou emissão + prazo padrão
 *
 * Sem ETD/ETA a data é estimada pelos prazos de CompanySettings. Não grava
 * nada: quem persiste é SyncDueDatesAction e o hook de PaymentScheduleItem.
 */
final class DueDateResolver
{
    /** Custo do embarque vence antes da chegada. */
    private const SHIPMENT_COST_DAYS_BEFORE_ARRIVAL = 3;

    private const MIN_DAYS_BEFORE_DEPARTURE = 2;

    /** Estimativa que já passou sem haver embarque: nova previsão de saída. */
    private const ROLL_FORWARD_DAYS = 30;

    public function __construct(private readonly CompanySettings $settings) {}

    /** Null = não há base nenhuma para calcular; a parcela fica como está. */
    public function resolve(PaymentScheduleItem $item): ?DueDate
    {
        $payable = $item->payable;

        if ($payable === null) {
            return null;
        }

        if ($payable instanceof DebitNote) {
            return $this->forDebitNote($payable);
        }

        if ($item->source_type === AdditionalCost::class) {
            return $this->forCost($item, $payable);
        }

        return $this->forStage($item, $payable);
    }

    /**
     * Regra de uma etapa que depende do embarque, com as datas do próprio
     * embarque. Null quando ele ainda não tem a data necessária.
     */
    public static function fromShipmentDates(Shipment $shipment, ?CalculationBase $condition, int $days): ?CarbonImmutable
    {
        $base = match ($condition) {
            CalculationBase::BEFORE_SHIPMENT,
            CalculationBase::SHIPMENT_DATE,
            CalculationBase::BL_DATE => $shipment->etd ?? $shipment->actual_departure,
            CalculationBase::DELIVERY_DATE => $shipment->eta ?? $shipment->actual_arrival,
            default => null,
        };

        return $base === null
            ? null
            : self::day($base)->addDays(self::offset($condition, $days));
    }

    /** Custo de embarque com ETA conhecido. */
    public static function shipmentCostDate(Shipment $shipment): ?CarbonImmutable
    {
        $arrival = $shipment->eta ?? $shipment->actual_arrival;

        return $arrival === null
            ? null
            : self::day($arrival)->subDays(self::SHIPMENT_COST_DAYS_BEFORE_ARRIVAL);
    }

    private static function offset(?CalculationBase $condition, int $days): int
    {
        return $condition === CalculationBase::BEFORE_SHIPMENT
            ? -max($days, self::MIN_DAYS_BEFORE_DEPARTURE)
            : $days;
    }

    private function forDebitNote(DebitNote $note): DueDate
    {
        if ($note->due_date) {
            return new DueDate(self::day($note->due_date));
        }

        return new DueDate(
            self::day($note->issued_at ?? $note->created_at ?? now())
                ->addDays($this->settings->due_date_debit_note_days),
        );
    }

    private function forCost(PaymentScheduleItem $item, Model $payable): ?DueDate
    {
        $cost = $item->source;

        if ($cost instanceof AdditionalCost
            && $cost->supplier_payable_due_date
            && str_contains((string) $item->notes, PaymentScheduleItem::SUPPLIER_PAYABLE_TAG)) {
            return new DueDate(self::day($cost->supplier_payable_due_date));
        }

        if ($payable instanceof Shipment) {
            return $this->arrival($payable)->addDays(-self::SHIPMENT_COST_DAYS_BEFORE_ARRIVAL);
        }

        return $this->lastStageOf($payable)
            ?? $this->withoutShipment($payable, $item, fn (CarbonImmutable $departure) => $departure);
    }

    /** A etapa do documento que vence por último. */
    private function lastStageOf(Model $document): ?DueDate
    {
        return PaymentScheduleItem::query()
            ->where('payable_type', $document->getMorphClass())
            ->where('payable_id', $document->getKey())
            ->where('is_credit', false)
            ->whereNull('source_type')
            ->get()
            ->map(function (PaymentScheduleItem $stage) use ($document): ?DueDate {
                // Parcela antiga já paga pode nunca ter tido data: calcula só
                // para comparar, sem gravar.
                if ($stage->due_date === null) {
                    $stage->setRelation('payable', $document);

                    return $this->forStage($stage, $document);
                }

                return new DueDate(self::day($stage->due_date), $stage->due_date_is_estimated);
            })
            ->filter()
            ->sortBy(fn (DueDate $due) => $due->date->getTimestamp())
            ->last();
    }

    private function forStage(PaymentScheduleItem $item, Model $payable): ?DueDate
    {
        $condition = $item->due_condition;
        $days = (int) ($item->paymentTermStage?->days ?? 0);

        if ($condition === CalculationBase::AFTER_PRODUCTION) {
            // A data real é gravada quando a produção atinge o percentual
            // (UpdatePaymentScheduleFromProductionAction); até lá, estimativa.
            return $item->due_date !== null && ! $item->due_date_is_estimated
                ? new DueDate(self::day($item->due_date))
                : $this->withoutShipment($payable, $item, fn (CarbonImmutable $departure) => $departure->addDays($days));
        }

        if ($condition === null || ! $condition->isShipmentDependent()) {
            $issued = $payable->issue_date ?? $payable->created_at;

            return $issued === null
                ? null
                : new DueDate(self::day($issued)->addDays($days), $condition === CalculationBase::BEFORE_PRODUCTION);
        }

        $shipment = $this->shipmentOf($item, $payable);

        if ($shipment !== null) {
            $base = $condition === CalculationBase::DELIVERY_DATE
                ? $this->arrival($shipment)
                : $this->departure($shipment);

            return $base->addDays(self::offset($condition, $days));
        }

        $plan = $item->shipmentPlan;
        $transit = $condition === CalculationBase::DELIVERY_DATE ? $this->transitDays(null) : 0;

        if ($plan instanceof ShipmentPlan && ($planned = $this->fromPlan($plan, $condition)) !== null) {
            return new DueDate($planned->addDays(self::offset($condition, $days)), true);
        }

        return $this->withoutShipment(
            $payable,
            $item,
            fn (CarbonImmutable $departure) => $departure->addDays($transit + self::offset($condition, $days)),
        );
    }

    private function shipmentOf(PaymentScheduleItem $item, Model $payable): ?Shipment
    {
        return match (true) {
            $payable instanceof Shipment => $payable,
            $item->shipment_id !== null => $item->shipment,
            default => $item->shipmentPlan?->shipment,
        };
    }

    private function fromPlan(ShipmentPlan $plan, CalculationBase $condition): ?CarbonImmutable
    {
        $departure = $plan->planned_shipment_date;

        if ($condition !== CalculationBase::DELIVERY_DATE) {
            return $departure ? self::day($departure) : null;
        }

        return match (true) {
            $plan->planned_eta !== null => self::day($plan->planned_eta),
            $departure !== null => self::day($departure)->addDays($this->transitDays(null)),
            default => null,
        };
    }

    private function departure(Shipment $shipment): DueDate
    {
        $departure = $shipment->etd ?? $shipment->actual_departure;

        if ($departure) {
            return new DueDate(self::day($departure));
        }

        $arrival = $shipment->eta ?? $shipment->actual_arrival;

        if ($arrival) {
            return new DueDate(self::day($arrival)->subDays($this->transitDays($shipment)), true);
        }

        // Embarque lançado sem datas: a melhor referência é o próprio registro.
        return new DueDate(self::day($shipment->issue_date ?? $shipment->created_at ?? now()), true);
    }

    private function arrival(Shipment $shipment): DueDate
    {
        $arrival = $shipment->eta ?? $shipment->actual_arrival;

        if ($arrival) {
            return new DueDate(self::day($arrival));
        }

        return new DueDate(
            $this->departure($shipment)->date->addDays($this->transitDays($shipment)),
            true,
        );
    }

    private function transitDays(?Shipment $shipment): int
    {
        return match ($shipment?->transport_mode) {
            TransportMode::AIR => $this->settings->due_date_transit_days_air,
            TransportMode::LAND, TransportMode::RAIL => $this->settings->due_date_transit_days_land,
            default => $this->settings->due_date_transit_days_sea,
        };
    }

    /**
     * Documento ainda sem embarque. $rule leva da saída prevista ao vencimento.
     *
     * Se a saída prevista já passou, ela vai para daqui a 30 dias — e fica lá
     * até passar de novo, em vez de andar um dia a cada conferência noturna.
     *
     * @param  callable(CarbonImmutable): CarbonImmutable  $rule
     */
    private function withoutShipment(Model $document, PaymentScheduleItem $item, callable $rule): ?DueDate
    {
        $departure = $this->expectedDeparture($document);

        if ($departure === null) {
            return null;
        }

        $today = CarbonImmutable::now()->startOfDay();

        if ($departure->gte($today)) {
            return new DueDate($rule($departure), true);
        }

        $rolled = $rule($today->addDays(self::ROLL_FORWARD_DAYS));

        if ($item->due_date !== null && $item->due_date_is_estimated) {
            $current = self::day($item->due_date);

            if ($current->gte($rule($today)) && $current->lte($rolled)) {
                return new DueDate($current, true);
            }
        }

        return new DueDate($rolled, true);
    }

    /** Entrega prevista da PO tem prioridade sobre o prazo médio. */
    private function expectedDeparture(Model $document): ?CarbonImmutable
    {
        $expected = match (true) {
            $document instanceof PurchaseOrder => $document->expected_delivery_date,
            $document instanceof ProformaInvoice => PurchaseOrder::query()
                ->where('proforma_invoice_id', $document->getKey())
                ->where('status', '!=', PurchaseOrderStatus::CANCELLED->value)
                ->max('expected_delivery_date'),
            default => null,
        };

        if ($expected) {
            return self::day($expected);
        }

        $issued = $document->issue_date ?? $document->created_at;

        return $issued === null
            ? null
            : self::day($issued)->addDays($this->settings->due_date_days_to_departure);
    }

    private static function day(mixed $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date)->startOfDay();
    }
}

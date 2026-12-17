<?php

namespace App\Domain\CRM\Reports\FinancialSectionBuilders;

use App\Domain\CRM\Enums\CompanyRole;
use App\Domain\CRM\Models\Company;
use App\Domain\CRM\Reports\DTOs\FinancialReportFilters;
use App\Domain\CRM\Reports\DTOs\StatementSection;
use App\Domain\CRM\Reports\StatusScopeFilter;
use App\Domain\Financial\Enums\AdditionalCostType;
use App\Domain\Financial\Enums\BillableTo;
use App\Domain\Financial\Enums\PaymentStatus;
use App\Domain\Financial\Models\AdditionalCost;
use App\Domain\Financial\Models\PaymentAllocation;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Infrastructure\Support\Money;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ShipmentCostSectionBuilder implements FinancialSectionBuilder
{
    public function __construct(private readonly CompanyRole $role) {}

    public function key(): string
    {
        return 'shipments';
    }

    public function build(Company $company, FinancialReportFilters $filters): StatementSection
    {
        $dateExpr = DB::raw('COALESCE(issue_date, etd, created_at)');

        $query = Shipment::query()
            ->whereBetween($dateExpr, [$filters->from->toDateString(), $filters->to->toDateString()])
            ->orderBy($dateExpr);

        $isClientReport = $this->role === CompanyRole::CLIENT;
        // Forwarder mode: the FORWARDER role, or a SUPPLIER report for a
        // company that is also a forwarder (legacy hybrid behaviour).
        $isForwarder = $this->role === CompanyRole::FORWARDER
            || ($this->role === CompanyRole::SUPPLIER && ($company->isForwarder() ?? false));
        $supplierSummaryMode = $this->role === CompanyRole::SUPPLIER && ! $isForwarder;

        match (true) {
            $isClientReport => $query->where('company_id', $company->id),
            // Forwarder: shipments where it forwards (forwarder leg) or is
            // paid as supplier of a shipment cost (supplier leg).
            $isForwarder => $query->whereHas(
                'additionalCosts',
                fn ($q) => $this->scopeCostsOwedTo($q, $company),
            ),
            $supplierSummaryMode => $query->whereHas(
                'items.proformaInvoiceItem',
                fn ($q) => $q->where('supplier_company_id', $company->id),
            ),
            default => $query->whereRaw('1 = 0'),
        };

        $scope = StatusScopeFilter::whereClause($filters->statusScope);
        if ($scope !== null) {
            [$op, $values] = $scope;
            $op === 'in'
                ? $query->whereIn('status', $values)
                : $query->whereNotIn('status', $values);
        }

        $rows = [];

        $eager = ['items.proformaInvoiceItem', 'additionalCosts', 'paymentScheduleItems.allocations.payment'];
        if ($supplierSummaryMode) {
            $eager[] = 'items.purchaseOrderItem.purchaseOrder.items';
            $eager[] = 'items.purchaseOrderItem.purchaseOrder.paymentScheduleItems.allocations.payment';
        }

        foreach ($query->with($eager)->get() as $s) {
            if ($filters->isExcluded('shipments', (int) $s->id)) {
                continue;
            }

            // Filter additional costs by who is being billed in this report:
            //   client report → costs recharged to the client
            //   regular supplier report → costs debited from this supplier
            //   forwarder report → costs Impex owes this company (forwarder
            //   leg and/or supplier leg), valued at the owed amount
            $eligibleCosts = match (true) {
                $supplierSummaryMode => $s->additionalCosts
                    ->where('billable_to', BillableTo::SUPPLIER)
                    ->where('supplier_company_id', $company->id),
                $isForwarder => $s->additionalCosts
                    ->filter(fn ($cost) => $this->amountOwedToForwarder($cost, $company) > 0),
                default => $s->additionalCosts
                    ->where('billable_to', BillableTo::CLIENT),
            };

            $eligibleCosts = $eligibleCosts
                ->reject(fn ($cost) => $filters->isExcluded('additional_costs', (int) $cost->id));

            $costValue = $isForwarder
                ? fn ($cost) => $this->amountOwedToForwarder($cost, $company)
                : fn ($cost) => (int) $cost->amount_in_document_currency;

            $freight = $eligibleCosts
                ->where('cost_type', AdditionalCostType::FREIGHT)
                ->sum($costValue);

            $otherCosts = $eligibleCosts
                ->where('cost_type', '!=', AdditionalCostType::FREIGHT)
                ->sum($costValue);

            $totalCosts = $freight + $otherCosts;

            // Filter schedule items by direction:
            // - CLIENT report: exclude forwarder- and supplier-payable items (those are outbound payments)
            // - forwarder report: [forwarder-payable] rows of costs it forwards
            //   plus [supplier-payable] rows of costs where it is the supplier
            // - supplier report: only forwarder-payable rows (legacy, unused in
            //   summary mode which renders PO slices instead)
            $eligibleCostIds = $eligibleCosts->pluck('id')->map(fn ($id) => (int) $id)->all();
            $relevantScheduleItems = $s->paymentScheduleItems->filter(function ($item) use ($isClientReport, $isForwarder, $eligibleCostIds) {
                $isForwarderPayable = str_contains((string) $item->notes, PaymentScheduleItem::FORWARDER_PAYABLE_TAG);
                $isSupplierPayable = str_contains((string) $item->notes, PaymentScheduleItem::SUPPLIER_PAYABLE_TAG);

                if ($isClientReport) {
                    // Skip both payable sides (Impex outbound cash).
                    return ! ($isForwarderPayable || $isSupplierPayable);
                }

                if ($isForwarder) {
                    return ($isForwarderPayable || $isSupplierPayable)
                        && $item->source_type === AdditionalCost::class
                        && in_array((int) $item->source_id, $eligibleCostIds, true);
                }

                return $isForwarderPayable;
            });

            // Supplier-summary mode: precompute the PO-by-PO shipment slice
            // (canonical PSIs filtered by shipment_id) so the header can
            // aggregate the same numbers the detail rows display.
            $supplierPoSummaries = [];
            $supplierPoTotal = 0;
            $supplierPoPaid = 0;

            if ($supplierSummaryMode) {
                $relatedPOs = collect();
                foreach ($s->items as $shipmentItem) {
                    $po = $shipmentItem->purchaseOrderItem?->purchaseOrder;
                    if (! $po || (int) $po->supplier_company_id !== (int) $company->id) {
                        continue;
                    }
                    $relatedPOs->put($po->id, $po);
                }

                $relatedPOs = $relatedPOs->sortBy(fn ($po) => optional($po->issue_date)->getTimestamp() ?? 0);

                foreach ($relatedPOs as $po) {
                    $shipmentItems = $po->paymentScheduleItems
                        ->where('shipment_id', $s->id)
                        ->reject(fn ($psi) => (bool) $psi->is_credit);

                    if ($shipmentItems->isEmpty()) {
                        continue;
                    }

                    $shipmentShare = (int) $shipmentItems->sum('amount');
                    $shipmentPaid = (int) $shipmentItems->sum(fn ($psi) => (int) $psi->paid_amount);
                    $shipmentPaid = min($shipmentPaid, $shipmentShare);

                    $supplierPoSummaries[] = [
                        'po' => $po,
                        'share' => $shipmentShare,
                        'paid' => $shipmentPaid,
                    ];

                    $supplierPoTotal += $shipmentShare;
                    $supplierPoPaid += $shipmentPaid;
                }
            }

            // Use the paid_amount accessor which includes mirror allocations
            // from PI/PO schedule items (users pay on PI/PO, not directly on shipment)
            $paidCosts = 0;
            foreach ($relevantScheduleItems as $item) {
                if ($item->is_credit) {
                    continue;
                }
                $paidCosts += (int) $item->paid_amount;
            }

            // Header totals: client/forwarder reports stay on additional-cost
            // numbers; supplier-summary mode adds the PO shipment slice so
            // total/paid/balance reflect what the supplier was actually billed
            // and paid for this shipment.
            if ($supplierSummaryMode) {
                $headerTotal = $totalCosts + $supplierPoTotal;
                $headerPaid = $paidCosts + $supplierPoPaid;
            } else {
                $headerTotal = $totalCosts;
                $headerPaid = $paidCosts;
            }

            // Shipment header row
            $rows[] = [
                '_row_type' => 'header',
                '_entity_id' => (int) $s->id,
                'number' => $s->reference ?? (string) $s->id,
                'bl_number' => (string) ($s->bl_number ?? ''),
                'client_reference' => (string) ($s->client_reference ?? ''),
                'etd' => optional($s->etd)->format('Y-m-d'),
                'eta' => optional($s->eta)->format('Y-m-d'),
                'status' => $s->status instanceof \BackedEnum ? $s->status->value : (string) $s->status,
                'freight' => round($freight / Money::SCALE, 2),
                'other_costs' => round($otherCosts / Money::SCALE, 2),
                'total_costs' => round($headerTotal / Money::SCALE, 2),
                'paid' => round($headerPaid / Money::SCALE, 2),
                'balance' => round(max(0, $headerTotal - $headerPaid) / Money::SCALE, 2),
                'currency' => (string) ($s->currency_code ?? ''),
            ];

            if (! $filters->showDetails) {
                continue;
            }

            // Supplier (non-forwarder) report: emit one detail row per related
            // PO using the precomputed shipment-scoped totals.
            if ($supplierSummaryMode) {
                foreach ($supplierPoSummaries as $entry) {
                    $po = $entry['po'];
                    $shipmentShare = (int) $entry['share'];
                    $shipmentPaid = (int) $entry['paid'];
                    $shipmentBalance = max(0, $shipmentShare - $shipmentPaid);

                    $rows[] = [
                        '_row_type' => 'detail',
                        'number' => '  ↳ '.($po->reference ?? (string) $po->id),
                        'bl_number' => optional($po->issue_date)->format('d/m/Y') ?? '',
                        'client_reference' => __('financial_report.sections.purchase_orders'),
                        'etd' => '',
                        'eta' => '',
                        'status' => $po->status instanceof \BackedEnum ? $po->status->value : (string) $po->status,
                        'freight' => '',
                        'other_costs' => '',
                        'total_costs' => round($shipmentShare / Money::SCALE, 2),
                        'paid' => round($shipmentPaid / Money::SCALE, 2),
                        'balance' => round($shipmentBalance / Money::SCALE, 2),
                        'currency' => (string) ($po->currency_code ?? ''),
                    ];
                }

                continue;
            }

            // Schedule item detail rows with allocation breakdown
            $scheduleItems = $relevantScheduleItems->sortBy('sort_order');

            foreach ($scheduleItems as $item) {
                if ($item->is_credit) {
                    continue;
                }

                $itemAmount = (int) $item->amount;
                $itemPaid = (int) $item->paid_amount;
                $allocationDetails = [];

                // Direct allocations on this shipment schedule item
                foreach ($item->allocations as $allocation) {
                    if ($allocation->payment && $allocation->payment->status === PaymentStatus::APPROVED) {
                        $allocAmount = (int) ($allocation->allocated_amount_in_document_currency ?? 0);
                        $allocationDetails[] = $allocation->payment->number
                            .' ('.optional($allocation->payment->payment_date)->format('d/m/Y').')'
                            .': '.number_format($allocAmount / Money::SCALE, 2);
                    }
                }

                // Mirror allocations from PI/PO schedule item (same stage + shipment)
                foreach ($this->getMirrorAllocations($item) as $allocation) {
                    $allocAmount = (int) ($allocation->allocated_amount_in_document_currency ?? 0);
                    $allocationDetails[] = $allocation->payment->number
                        .' ('.optional($allocation->payment->payment_date)->format('d/m/Y').')'
                        .' [via '.$this->extractMirrorDocRef($item->label).']'
                        .': '.number_format($allocAmount / Money::SCALE, 2);
                }

                $itemRemaining = max(0, $itemAmount - $itemPaid);

                $allocationsText = empty($allocationDetails)
                    ? '(no payments)'
                    : implode(' | ', $allocationDetails);

                // Derive status from actual paid_amount (includes mirrors)
                // since shipment item status doesn't auto-sync from PI payments.
                $derivedStatus = $this->deriveDetailStatus($item, $itemPaid, $itemAmount);

                $rows[] = [
                    '_row_type' => 'detail',
                    'number' => '  ↳ '.($item->label ?? 'Installment'),
                    'bl_number' => $item->dueDateLabel() ?? '',
                    'client_reference' => $allocationsText,
                    'etd' => '',
                    'eta' => '',
                    'status' => $derivedStatus,
                    'freight' => '',
                    'other_costs' => '',
                    'total_costs' => round($itemAmount / Money::SCALE, 2),
                    'paid' => round($itemPaid / Money::SCALE, 2),
                    'balance' => round($itemRemaining / Money::SCALE, 2),
                    'currency' => (string) ($item->currency_code ?? ''),
                ];
            }
        }

        return new StatementSection(
            key: 'shipments',
            titleKey: 'financial_report.sections.shipments',
            columns: ['number', 'bl_number', 'client_reference', 'etd', 'eta', 'status', 'freight', 'other_costs', 'total_costs', 'paid', 'balance', 'currency'],
            rows: $rows,
        );
    }

    /**
     * Costs on which Impex owes this company something: as forwarder
     * (forwarder leg) or as supplier of a shipment cost (supplier leg).
     */
    private function scopeCostsOwedTo(Builder $q, Company $company): Builder
    {
        return $q->where(function (Builder $q2) use ($company) {
            $q2->where('forwarder_company_id', $company->id)
                ->orWhere(function (Builder $q3) use ($company) {
                    $q3->where('supplier_company_id', $company->id)
                        ->where('supplier_payable_amount', '>', 0)
                        ->where('billable_to', '!=', BillableTo::SUPPLIER->value);
                });
        });
    }

    /**
     * Amount Impex owes this company on a cost, in the document currency:
     * forwarder leg plus supplier leg (a company can carry both).
     */
    private function amountOwedToForwarder(AdditionalCost $cost, Company $company): int
    {
        $owed = 0;

        if ((int) $cost->forwarder_company_id === (int) $company->id) {
            $owed += (int) ($cost->forwarder_amount_in_document_currency ?? $cost->forwarder_amount ?? 0);
        }

        if ((int) $cost->supplier_company_id === (int) $company->id && $cost->hasSupplierPayableSide()) {
            $owed += (int) ($cost->supplier_payable_amount_in_document_currency ?? $cost->supplier_payable_amount ?? 0);
        }

        return $owed;
    }

    /**
     * Get approved payment allocations from mirror PI/PO schedule items.
     * Shipment schedule items often mirror PI/PO items — users record
     * payments against the PI/PO, so we need to surface those here too.
     */
    private function getMirrorAllocations(PaymentScheduleItem $item): Collection
    {
        if (! $item->label) {
            return collect();
        }

        $docRef = $this->extractMirrorDocRef($item->label);
        if ($docRef === null) {
            return collect();
        }

        // Shipment-owned items have payable_id = shipment id; fall back to shipment_id
        $shipmentId = $item->payable_type === Shipment::class
            ? $item->payable_id
            : $item->shipment_id;

        if (! $shipmentId) {
            return collect();
        }

        $docClass = str_starts_with($docRef, 'PI')
            ? ProformaInvoice::class
            : PurchaseOrder::class;

        $docId = $docClass::where('reference', $docRef)->value('id');
        if (! $docId) {
            return collect();
        }

        $query = PaymentScheduleItem::where('payable_type', $docClass)
            ->where('payable_id', $docId)
            ->where('shipment_id', $shipmentId)
            ->where('id', '!=', $item->id);

        if ($item->payment_term_stage_id) {
            $query->where('payment_term_stage_id', $item->payment_term_stage_id);
        } else {
            $cleanLabel = trim(preg_replace('#\s*\x{2014}?\s*\[[^\]]+\]\s*$#u', '', (string) $item->label));
            if ($cleanLabel !== '') {
                $query->where('label', 'LIKE', $cleanLabel.'%');
            }
        }

        $mirrorIds = $query->pluck('id');

        if ($mirrorIds->isEmpty()) {
            return collect();
        }

        return PaymentAllocation::with('payment')
            ->whereIn('payment_schedule_item_id', $mirrorIds)
            ->whereHas('payment', fn ($q) => $q->where('status', PaymentStatus::APPROVED))
            ->get();
    }

    private function extractMirrorDocRef(?string $label): ?string
    {
        if (! $label) {
            return null;
        }
        if (preg_match('#/\s*((?:PI|PO)-[\w-]+)\]#', $label, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Derive a display status for a schedule item based on actual paid amount
     * (which includes mirror allocations). The stored status doesn't auto-sync
     * when payments are recorded against the mirror PI/PO item.
     */
    private function deriveDetailStatus(PaymentScheduleItem $item, int $paid, int $amount): string
    {
        // Paid in full (100 minor unit tolerance for rounding)
        if ($amount > 0 && ($amount - $paid) <= 100) {
            return 'paid';
        }

        if ($paid > 0) {
            return 'partial';
        }

        if ($item->isOverdueAsOf(CarbonImmutable::now()->startOfDay())) {
            return 'overdue';
        }

        return $item->status instanceof \BackedEnum
            ? $item->status->value
            : (string) $item->status;
    }
}

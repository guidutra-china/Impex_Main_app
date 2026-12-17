<?php

namespace App\Filament\Resources\CRM\Companies\Widgets;

use App\Domain\CRM\Models\Company;
use App\Domain\Financial\Enums\AdditionalCostStatus;
use App\Domain\Financial\Enums\PaymentDirection;
use App\Domain\Financial\Enums\PaymentScheduleStatus;
use App\Domain\Financial\Enums\PaymentStatus;
use App\Domain\Financial\Models\AdditionalCost;
use App\Domain\Financial\Models\Payment;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Infrastructure\Support\Money;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;

class CompanyFinancialStatement extends Widget
{
    protected string $view = 'filament.widgets.company-financial-statement';

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return auth()->user()?->can('view-financial-dashboard') ?? false;
    }

    protected int|string|array $columnSpan = 'full';

    public ?Model $record = null;

    protected function getViewData(): array
    {
        if (! $this->record instanceof Company) {
            return ['sections' => []];
        }

        $company = $this->record;
        $company->loadMissing('companyRoles');
        $sections = [];

        if ($company->isClient()) {
            $sections[] = $this->buildClientStatement($company);
        }

        if ($company->isSupplier()) {
            $sections[] = $this->buildSupplierStatement($company);
        }

        if ($company->isForwarder()) {
            $sections[] = $this->buildForwarderStatement($company);
        }

        return ['sections' => $sections];
    }

    private function buildClientStatement(Company $company): array
    {
        $invoices = ProformaInvoice::where('company_id', $company->id)
            ->whereNotIn('status', ['cancelled'])
            ->with(['paymentScheduleItems'])
            ->orderByDesc('created_at')
            ->get();

        $rows = [];
        $totalInvoiced = 0;
        $totalPaid = 0;
        $totalWaived = 0;
        $totalOverdue = 0;

        foreach ($invoices as $pi) {
            $currency = $pi->currency_code ?? 'USD';
            $total = $pi->total;
            $scheduleItems = $pi->paymentScheduleItems->where('is_credit', false);
            $paid = $scheduleItems->sum(fn ($i) => $i->paid_amount);
            // Parcela waived é dívida perdoada — sai do saldo em aberto.
            $waived = $this->waivedOpen($scheduleItems);
            $remaining = max(0, $total - $paid - $waived);
            $overdue = $scheduleItems
                ->filter(fn (PaymentScheduleItem $i) => $i->isOverdue())
                ->sum(fn ($i) => $i->remaining_amount);

            $totalInvoiced += $total;
            $totalPaid += $paid;
            $totalWaived += $waived;
            $totalOverdue += $overdue;

            $rows[] = [
                'reference' => $pi->reference,
                'extra_ref' => $pi->client_reference,
                'status' => $pi->status,
                'date' => $pi->created_at->format('M d, Y'),
                'currency' => $currency,
                'total' => Money::format($total),
                'paid' => Money::format($paid),
                'remaining' => Money::format($remaining),
                'overdue' => $overdue > 0 ? Money::format($overdue) : null,
                'url' => route('filament.admin.resources.proforma-invoices.view', $pi),
            ];
        }

        $unallocatedPayments = $this->getUnallocatedPayments($company->id, PaymentDirection::INBOUND);

        return [
            'title' => __('widgets.financial_statement.client_receivables'),
            'icon' => 'heroicon-o-arrow-down-left',
            'color' => 'success',
            'rows' => $rows,
            'summary' => [
                'total_invoiced' => Money::format($totalInvoiced),
                'total_paid' => Money::format($totalPaid),
                'total_remaining' => Money::format(max(0, $totalInvoiced - $totalPaid - $totalWaived)),
                'total_overdue' => $totalOverdue > 0 ? Money::format($totalOverdue) : null,
            ],
            'unallocated_payments' => $unallocatedPayments,
            'type' => 'client',
        ];
    }

    private function buildSupplierStatement(Company $company): array
    {
        $orders = PurchaseOrder::where('supplier_company_id', $company->id)
            ->whereNotIn('status', ['cancelled'])
            ->with(['paymentScheduleItems'])
            ->orderByDesc('created_at')
            ->get();

        $rows = [];
        $totalOrdered = 0;
        $totalPaid = 0;
        $totalWaived = 0;
        $totalOverdue = 0;

        foreach ($orders as $po) {
            $currency = $po->currency_code ?? 'USD';
            $total = $po->total;
            $scheduleItems = $po->paymentScheduleItems->where('is_credit', false);
            $paid = $scheduleItems->sum(fn ($i) => $i->paid_amount);
            // Parcela waived é dívida perdoada — sai do saldo em aberto.
            $waived = $this->waivedOpen($scheduleItems);
            $remaining = max(0, $total - $paid - $waived);
            $overdue = $scheduleItems
                ->filter(fn (PaymentScheduleItem $i) => $i->isOverdue())
                ->sum(fn ($i) => $i->remaining_amount);

            $totalOrdered += $total;
            $totalPaid += $paid;
            $totalWaived += $waived;
            $totalOverdue += $overdue;

            $rows[] = [
                'reference' => $po->reference,
                'extra_ref' => $po->supplier_invoice_number,
                'status' => $po->status,
                'date' => $po->created_at->format('M d, Y'),
                'currency' => $currency,
                'total' => Money::format($total),
                'paid' => Money::format($paid),
                'remaining' => Money::format($remaining),
                'overdue' => $overdue > 0 ? Money::format($overdue) : null,
                'url' => route('filament.admin.resources.purchase-orders.view', $po),
            ];
        }

        $unallocatedPayments = $this->getUnallocatedPayments($company->id, PaymentDirection::OUTBOUND);

        return [
            'title' => __('widgets.financial_statement.supplier_payables'),
            'icon' => 'heroicon-o-arrow-up-right',
            'color' => 'danger',
            'rows' => $rows,
            'summary' => [
                'total_invoiced' => Money::format($totalOrdered),
                'total_paid' => Money::format($totalPaid),
                'total_remaining' => Money::format(max(0, $totalOrdered - $totalPaid - $totalWaived)),
                'total_overdue' => $totalOverdue > 0 ? Money::format($totalOverdue) : null,
            ],
            'unallocated_payments' => $unallocatedPayments,
            'type' => 'supplier',
        ];
    }

    private function buildForwarderStatement(Company $company): array
    {
        // Forwarder leg (freight paid to the forwarder) plus the supplier leg a
        // forwarder-only company may carry on other shipment costs (e.g.
        // export documents) — both are money Impex owes this company.
        $costs = AdditionalCost::query()
            ->where(function ($q) use ($company) {
                $q->where('forwarder_company_id', $company->id)
                    ->orWhere(function ($q2) use ($company) {
                        $q2->where('supplier_company_id', $company->id)
                            ->where('supplier_payable_amount', '>', 0)
                            ->where('billable_to', '!=', \App\Domain\Financial\Enums\BillableTo::SUPPLIER->value);
                    });
            })
            ->whereNot('status', AdditionalCostStatus::WAIVED)
            ->where('costable_type', (new Shipment)->getMorphClass())
            ->with('costable')
            ->orderByDesc('created_at')
            ->get();

        $grouped = $costs->groupBy('costable_id');

        $rows = [];
        $totalCosts = 0;
        $totalPaid = 0;

        foreach ($grouped as $shipmentId => $shipmentCosts) {
            $shipment = $shipmentCosts->first()->costable;

            if (! $shipment) {
                continue;
            }

            $total = $shipmentCosts
                ->sum(fn (AdditionalCost $c) => ((int) $c->forwarder_company_id === (int) $company->id ? (int) $c->forwarder_amount : 0)
                    + ((int) $c->supplier_company_id === (int) $company->id && $c->hasSupplierPayableSide() ? (int) $c->supplier_payable_amount : 0));
            $currency = $shipmentCosts->first()->forwarder_currency_code
                ?? $shipmentCosts->first()->supplier_payable_currency_code
                ?? 'USD';

            $paidItems = PaymentScheduleItem::where('source_type', AdditionalCost::class)
                ->whereIn('source_id', $shipmentCosts->pluck('id'))
                ->where(function ($q) {
                    $q->where('notes', 'LIKE', '%'.PaymentScheduleItem::FORWARDER_PAYABLE_TAG.'%')
                        ->orWhere('notes', 'LIKE', '%'.PaymentScheduleItem::SUPPLIER_PAYABLE_TAG.'%');
                })
                ->get();

            $paid = $paidItems->sum('paid_amount');
            $remaining = max(0, $total - $paid - $this->waivedOpen($paidItems));
            $overdue = $paidItems
                ->filter(fn (PaymentScheduleItem $i) => $i->isOverdue())
                ->sum(fn ($i) => $i->remaining_amount);

            $totalCosts += $total;
            $totalPaid += $paid;

            $rows[] = [
                'reference' => $shipment->reference ?? 'SHP-'.$shipmentId,
                'status' => $shipment->status,
                'eta' => $shipment->eta?->format('M d, Y'),
                'date' => $shipmentCosts->first()->cost_date?->format('M d, Y')
                    ?? $shipmentCosts->first()->created_at->format('M d, Y'),
                'currency' => $currency,
                'total' => Money::format($total),
                'paid' => Money::format($paid),
                'remaining' => Money::format($remaining),
                'overdue' => $overdue > 0 ? Money::format($overdue) : null,
                'url' => route('filament.admin.resources.shipments.view', $shipment),
            ];
        }

        $unallocatedPayments = $this->getUnallocatedPayments($company->id, PaymentDirection::OUTBOUND);

        return [
            'title' => __('widgets.financial_statement.forwarder_payables'),
            'icon' => 'heroicon-o-truck',
            'color' => 'warning',
            'rows' => $rows,
            'summary' => [
                'total_invoiced' => Money::format($totalCosts),
                'total_paid' => Money::format($totalPaid),
                'total_remaining' => Money::format(max(0, $totalCosts - $totalPaid)),
                'total_overdue' => null,
            ],
            'unallocated_payments' => $unallocatedPayments,
            'type' => 'forwarder',
        ];
    }

    /**
     * Valor ainda em aberto das parcelas WAIVED — dívida perdoada que não
     * deve constar no saldo restante.
     */
    private function waivedOpen($scheduleItems): int
    {
        return (int) $scheduleItems
            ->where('status', PaymentScheduleStatus::WAIVED)
            ->sum(fn ($i) => max(0, (int) $i->amount - (int) $i->paid_amount));
    }

    private function getUnallocatedPayments(int $companyId, PaymentDirection $direction): array
    {
        return Payment::where('company_id', $companyId)
            ->where('direction', $direction)
            ->where('status', PaymentStatus::APPROVED)
            ->get()
            ->filter(fn ($p) => $p->unallocated_amount > 0)
            ->map(fn ($p) => [
                'reference' => $p->reference ?? 'PAY-'.$p->id,
                'date' => $p->payment_date?->format('M d, Y') ?? $p->created_at->format('M d, Y'),
                'currency' => $p->currency_code ?? 'USD',
                'total' => Money::format($p->amount),
                'unallocated' => Money::format($p->unallocated_amount),
                'url' => Route::has('filament.admin.resources.payments.view')
                    ? route('filament.admin.resources.payments.view', $p)
                    : '#',
            ])
            ->values()
            ->toArray();
    }
}

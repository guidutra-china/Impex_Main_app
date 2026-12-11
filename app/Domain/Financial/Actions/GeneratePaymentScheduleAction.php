<?php

namespace App\Domain\Financial\Actions;

use App\Domain\Financial\Enums\AdditionalCostType;
use App\Domain\Financial\Enums\BillableTo;
use App\Domain\Financial\Enums\PaymentScheduleStatus;
use App\Domain\Financial\Models\AdditionalCost;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Financial\Services\ScheduleExpectationCalculator;
use App\Domain\Financial\Support\AdditionalCostSideStatus;
use App\Domain\Logistics\Models\Shipment;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use App\Domain\Settings\Enums\CalculationBase;
use App\Domain\Settings\Models\PaymentTerm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class GeneratePaymentScheduleAction
{
    public function execute(Model $payable): int
    {
        $paymentTermId = $payable->payment_term_id;

        if (! $paymentTermId) {
            return 0;
        }

        $paymentTerm = PaymentTerm::with('stages')->find($paymentTermId);

        if (! $paymentTerm || $paymentTerm->stages->isEmpty()) {
            return 0;
        }

        // Só parcelas da condição de pagamento contam como "cronograma já existe".
        // Itens com origem (crédito de desconto, custos adicionais, DN/CN) podem
        // nascer antes da condição — ex.: desconto lançado na PO antes de definir
        // o 30/70 — e não podem bloquear a geração das parcelas base.
        $existingCount = PaymentScheduleItem::where('payable_type', get_class($payable))
            ->where('payable_id', $payable->getKey())
            ->whereNull('source_type')
            ->count();

        if ($existingCount > 0) {
            return 0;
        }

        $totalAmount = $payable->total;
        $currencyCode = $payable->currency_code;
        $created = 0;

        foreach ($paymentTerm->stages as $stage) {
            $amount = (int) round($totalAmount * ($stage->percentage / 100));

            $isBlocking = $this->isBlockingCondition($stage->calculation_base);

            $dueDate = $this->calculateDueDate($payable, $stage);

            $label = $this->generateLabel($stage);

            PaymentScheduleItem::create([
                'payable_type' => get_class($payable),
                'payable_id' => $payable->getKey(),
                'payment_term_stage_id' => $stage->id,
                'label' => $label,
                'percentage' => $stage->percentage,
                'amount' => $amount,
                'currency_code' => $currencyCode,
                'due_condition' => $stage->calculation_base,
                'due_date' => $dueDate,
                'status' => PaymentScheduleStatus::PENDING,
                'is_blocking' => $isBlocking,
                'sort_order' => $stage->sort_order,
            ]);

            $created++;
        }

        $this->syncAdditionalCosts($payable);

        return $created;
    }

    public function regenerate(Model $payable): int
    {
        return DB::transaction(function () use ($payable) {
            $processed = $this->regenerateBaseItems($payable);

            // For PI/PO: also recalculate shipment-dependent items across all linked shipments
            if ($payable instanceof ProformaInvoice) {
                $this->regenerateShipmentItemsForPi($payable);
            } elseif ($payable instanceof PurchaseOrder) {
                $this->regenerateShipmentItemsForPo($payable);
            }

            $this->syncAdditionalCosts($payable);

            // Recalculate statuses based on actual allocations
            $this->recalculateAllStatuses($payable);

            return $processed;
        });
    }

    protected function regenerateBaseItems(Model $payable): int
    {
        $paymentTermId = $payable->payment_term_id;

        if (! $paymentTermId) {
            return 0;
        }

        $paymentTerm = PaymentTerm::with('stages')->find($paymentTermId);

        if (! $paymentTerm || $paymentTerm->stages->isEmpty()) {
            return 0;
        }

        // Calculate total directly from DB — avoids any Eloquent caching
        $totalAmount = $this->calculateTotalFromDb($payable);
        $currencyCode = $payable->currency_code;

        // Step 1: Delete ALL deletable schedule items (not paid/waived, no allocations)
        PaymentScheduleItem::where('payable_type', get_class($payable))
            ->where('payable_id', $payable->getKey())
            ->whereNull('source_type')
            ->whereNotIn('status', [
                PaymentScheduleStatus::PAID->value,
                PaymentScheduleStatus::WAIVED->value,
            ])
            ->whereDoesntHave('allocations')
            ->delete();

        // Step 2: Force-update amounts on ANY surviving items (paid/waived/with allocations)
        $survivingItems = PaymentScheduleItem::where('payable_type', get_class($payable))
            ->where('payable_id', $payable->getKey())
            ->whereNull('source_type')
            ->get();

        foreach ($survivingItems as $item) {
            if ($item->percentage > 0) {
                $correctAmount = (int) round($totalAmount * ($item->percentage / 100));
                PaymentScheduleItem::where('id', $item->id)->update(['amount' => $correctAmount]);
            }
        }

        // Step 3: Create missing base items for non-shipment-dependent stages
        $existingStageIds = $survivingItems
            ->whereNull('shipment_plan_id')
            ->whereNull('shipment_id')
            ->pluck('payment_term_stage_id')
            ->filter()
            ->all();

        $processed = 0;

        foreach ($paymentTerm->stages as $stage) {
            if ($stage->calculation_base?->isShipmentDependent()) {
                $processed++;

                continue;
            }

            // Skip if a surviving item already covers this stage
            if (in_array($stage->id, $existingStageIds)) {
                $processed++;

                continue;
            }

            $newAmount = (int) round($totalAmount * ($stage->percentage / 100));

            PaymentScheduleItem::create([
                'payable_type' => get_class($payable),
                'payable_id' => $payable->getKey(),
                'payment_term_stage_id' => $stage->id,
                'label' => $this->generateLabel($stage),
                'percentage' => $stage->percentage,
                'amount' => $newAmount,
                'currency_code' => $currencyCode,
                'due_condition' => $stage->calculation_base,
                'due_date' => $this->calculateDueDate($payable, $stage),
                'status' => PaymentScheduleStatus::PENDING,
                'is_blocking' => $this->isBlockingCondition($stage->calculation_base),
                'sort_order' => $stage->sort_order,
            ]);

            $processed++;
        }

        return $processed;
    }

    // ─── Shipment-dependent items for Proforma Invoice ───

    protected function regenerateShipmentItemsForPi(ProformaInvoice $pi): void
    {
        $paymentTerm = $pi->paymentTerm;

        if (! $paymentTerm || $paymentTerm->stages->isEmpty()) {
            return;
        }

        $shipmentDependentStages = $paymentTerm->stages->filter(
            fn ($stage) => $stage->calculation_base?->isShipmentDependent()
        );

        if ($shipmentDependentStages->isEmpty()) {
            return;
        }

        $piType = get_class($pi);

        // Step 1: Identify stages covered by base items (no shipment_id) that are paid/waived or have allocations
        $coveredStageIds = PaymentScheduleItem::where('payable_type', $piType)
            ->where('payable_id', $pi->id)
            ->whereNull('shipment_id')
            ->whereNull('source_type')
            ->where('label', 'NOT LIKE', '%[remaining]%')
            ->where(function ($q) {
                $q->whereIn('status', [
                    PaymentScheduleStatus::PAID->value,
                    PaymentScheduleStatus::WAIVED->value,
                ])->orWhereHas('allocations');
            })
            ->pluck('payment_term_stage_id')
            ->filter()
            ->all();

        // Step 2: Delete shipment-specific items AND remaining items that can be regenerated
        PaymentScheduleItem::where('payable_type', $piType)
            ->where('payable_id', $pi->id)
            ->whereNull('source_type')
            ->where(function ($q) {
                $q->whereNotNull('shipment_id')
                    ->orWhere('label', 'LIKE', '%[remaining]%');
            })
            ->whereNotIn('status', [
                PaymentScheduleStatus::PAID->value,
                PaymentScheduleStatus::WAIVED->value,
            ])
            ->whereDoesntHave('allocations')
            ->delete();

        // Step 3: Find all shipments linked to this PI
        $shipments = Shipment::whereHas('items.proformaInvoiceItem', function ($q) use ($pi) {
            $q->where('proforma_invoice_id', $pi->id);
        })->with(['items.proformaInvoiceItem' => fn ($q) => $q->where('proforma_invoice_id', $pi->id)])
            ->get();

        $totalShippedValue = 0;
        $sortOffset = PaymentScheduleItem::where('payable_type', $piType)
            ->where('payable_id', $pi->id)
            ->max('sort_order') ?? 0;

        foreach ($shipments as $shipment) {
            $shipmentValue = $shipment->items
                ->filter(fn ($item) => $item->proformaInvoiceItem && $item->proformaInvoiceItem->proforma_invoice_id === $pi->id)
                ->sum(fn ($item) => $item->proformaInvoiceItem->unit_price * $item->quantity);

            $totalShippedValue += $shipmentValue;

            if ($shipmentValue <= 0) {
                continue;
            }

            foreach ($shipmentDependentStages as $stage) {
                // Skip if a base item already covers this stage (paid/with allocations)
                if (in_array($stage->id, $coveredStageIds)) {
                    continue;
                }

                // Um [remaining] pago/alocado antes do shipment existir precisa
                // ser PROMOVIDO a ship-specific — senão o create abaixo duplica
                // a parcela (paga no [remaining] E pendente no ship-specific).
                $this->promoteRemainingItemForShipment($piType, $pi->id, $stage, $shipment, $shipmentValue, $pi->reference);

                // Check for surviving item (paid/waived/with allocations — not deleted above)
                $existingItem = PaymentScheduleItem::where('payable_type', $piType)
                    ->where('payable_id', $pi->id)
                    ->where('shipment_id', $shipment->id)
                    ->where('payment_term_stage_id', $stage->id)
                    ->first();

                if ($existingItem) {
                    // Update amount to match current shipment value
                    $correctAmount = (int) round($shipmentValue * ($stage->percentage / 100));
                    $existingItem->update(['amount' => $correctAmount]);

                    continue;
                }

                $amount = (int) round($shipmentValue * ($stage->percentage / 100));
                $dueDate = $this->calculateShipmentDueDate($shipment, $stage);
                $label = $this->generateShipmentLabel($stage, $pi->reference, $shipment->reference);
                $isBlocking = $stage->calculation_base === CalculationBase::BEFORE_SHIPMENT;

                PaymentScheduleItem::create([
                    'payable_type' => $piType,
                    'payable_id' => $pi->id,
                    'shipment_id' => $shipment->id,
                    'payment_term_stage_id' => $stage->id,
                    'label' => $label,
                    'percentage' => $stage->percentage,
                    'amount' => $amount,
                    'currency_code' => $pi->currency_code,
                    'due_condition' => $stage->calculation_base,
                    'due_date' => $dueDate,
                    'status' => PaymentScheduleStatus::PENDING,
                    'is_blocking' => $isBlocking,
                    'sort_order' => ++$sortOffset,
                ]);
            }
        }

        // Step 4: Create "remaining" items for unshipped value
        $remainingValue = max(0, $pi->total - $totalShippedValue);

        if ($remainingValue > 0) {
            foreach ($shipmentDependentStages as $stage) {
                // Skip if a base item already covers this stage
                if (in_array($stage->id, $coveredStageIds)) {
                    continue;
                }

                // Skip if a remaining item survived deletion (paid/with allocations)
                $existingRemaining = PaymentScheduleItem::where('payable_type', $piType)
                    ->where('payable_id', $pi->id)
                    ->whereNull('shipment_id')
                    ->where('payment_term_stage_id', $stage->id)
                    ->where('label', 'LIKE', '%[remaining]%')
                    ->first();

                if ($existingRemaining) {
                    $correctAmount = (int) round($remainingValue * ($stage->percentage / 100));
                    $existingRemaining->update(['amount' => $correctAmount]);

                    continue;
                }

                $amount = (int) round($remainingValue * ($stage->percentage / 100));
                $label = $this->generateShipmentLabel($stage, $pi->reference, null).' [remaining]';

                PaymentScheduleItem::create([
                    'payable_type' => $piType,
                    'payable_id' => $pi->id,
                    'payment_term_stage_id' => $stage->id,
                    'label' => $label,
                    'percentage' => $stage->percentage,
                    'amount' => $amount,
                    'currency_code' => $pi->currency_code,
                    'due_condition' => $stage->calculation_base,
                    'due_date' => null,
                    'status' => PaymentScheduleStatus::PENDING,
                    'is_blocking' => false,
                    'sort_order' => ++$sortOffset,
                ]);
            }
        }
    }

    // ─── Shipment-dependent items for Purchase Order ───

    protected function regenerateShipmentItemsForPo(PurchaseOrder $po): void
    {
        $paymentTerm = $po->paymentTerm;

        if (! $paymentTerm || $paymentTerm->stages->isEmpty()) {
            return;
        }

        $shipmentDependentStages = $paymentTerm->stages->filter(
            fn ($stage) => $stage->calculation_base?->isShipmentDependent()
        );

        if ($shipmentDependentStages->isEmpty()) {
            return;
        }

        $poType = get_class($po);

        // Step 1: Identify stages covered by base items that are paid/waived or have allocations
        $coveredStageIds = PaymentScheduleItem::where('payable_type', $poType)
            ->where('payable_id', $po->id)
            ->whereNull('shipment_id')
            ->whereNull('source_type')
            ->where('label', 'NOT LIKE', '%[remaining]%')
            ->where(function ($q) {
                $q->whereIn('status', [
                    PaymentScheduleStatus::PAID->value,
                    PaymentScheduleStatus::WAIVED->value,
                ])->orWhereHas('allocations');
            })
            ->pluck('payment_term_stage_id')
            ->filter()
            ->all();

        // Step 2: Delete shipment-specific and remaining items that can be regenerated
        PaymentScheduleItem::where('payable_type', $poType)
            ->where('payable_id', $po->id)
            ->whereNull('source_type')
            ->where(function ($q) {
                $q->whereNotNull('shipment_id')
                    ->orWhere('label', 'LIKE', '%[remaining]%');
            })
            ->whereNotIn('status', [
                PaymentScheduleStatus::PAID->value,
                PaymentScheduleStatus::WAIVED->value,
            ])
            ->whereDoesntHave('allocations')
            ->delete();

        // Step 3: Find all shipments linked to this PO
        $shipments = Shipment::whereHas('items.purchaseOrderItem', function ($q) use ($po) {
            $q->where('purchase_order_id', $po->id);
        })->with(['items.purchaseOrderItem' => fn ($q) => $q->where('purchase_order_id', $po->id)])
            ->get();

        $totalShippedValue = 0;
        $sortOffset = PaymentScheduleItem::where('payable_type', $poType)
            ->where('payable_id', $po->id)
            ->max('sort_order') ?? 0;

        foreach ($shipments as $shipment) {
            $shipmentValue = $shipment->items
                ->filter(fn ($item) => $item->purchaseOrderItem && $item->purchaseOrderItem->purchase_order_id === $po->id)
                ->sum(fn ($item) => $item->purchaseOrderItem->unit_cost * $item->quantity);

            $totalShippedValue += $shipmentValue;

            if ($shipmentValue <= 0) {
                continue;
            }

            foreach ($shipmentDependentStages as $stage) {
                if (in_array($stage->id, $coveredStageIds)) {
                    continue;
                }

                // Mesma proteção do lado PI: promover [remaining] pago em vez de duplicar.
                $this->promoteRemainingItemForShipment($poType, $po->id, $stage, $shipment, $shipmentValue, $po->reference);

                $existingItem = PaymentScheduleItem::where('payable_type', $poType)
                    ->where('payable_id', $po->id)
                    ->where('shipment_id', $shipment->id)
                    ->where('payment_term_stage_id', $stage->id)
                    ->first();

                if ($existingItem) {
                    $correctAmount = (int) round($shipmentValue * ($stage->percentage / 100));
                    $existingItem->update(['amount' => $correctAmount]);

                    continue;
                }

                $amount = (int) round($shipmentValue * ($stage->percentage / 100));
                $dueDate = $this->calculateShipmentDueDate($shipment, $stage);
                $label = $this->generateShipmentLabel($stage, $po->reference, $shipment->reference);
                $isBlocking = $stage->calculation_base === CalculationBase::BEFORE_SHIPMENT;

                PaymentScheduleItem::create([
                    'payable_type' => $poType,
                    'payable_id' => $po->id,
                    'shipment_id' => $shipment->id,
                    'payment_term_stage_id' => $stage->id,
                    'label' => $label,
                    'percentage' => $stage->percentage,
                    'amount' => $amount,
                    'currency_code' => $po->currency_code,
                    'due_condition' => $stage->calculation_base,
                    'due_date' => $dueDate,
                    'status' => PaymentScheduleStatus::PENDING,
                    'is_blocking' => $isBlocking,
                    'sort_order' => ++$sortOffset,
                ]);
            }
        }

        // Step 4: Create "remaining" items for unshipped value
        $remainingValue = max(0, $po->total - $totalShippedValue);

        if ($remainingValue > 0) {
            foreach ($shipmentDependentStages as $stage) {
                if (in_array($stage->id, $coveredStageIds)) {
                    continue;
                }

                $existingRemaining = PaymentScheduleItem::where('payable_type', $poType)
                    ->where('payable_id', $po->id)
                    ->whereNull('shipment_id')
                    ->where('payment_term_stage_id', $stage->id)
                    ->where('label', 'LIKE', '%[remaining]%')
                    ->first();

                if ($existingRemaining) {
                    $correctAmount = (int) round($remainingValue * ($stage->percentage / 100));
                    $existingRemaining->update(['amount' => $correctAmount]);

                    continue;
                }

                $amount = (int) round($remainingValue * ($stage->percentage / 100));
                $label = $this->generateShipmentLabel($stage, $po->reference, null).' [remaining]';

                PaymentScheduleItem::create([
                    'payable_type' => $poType,
                    'payable_id' => $po->id,
                    'payment_term_stage_id' => $stage->id,
                    'label' => $label,
                    'percentage' => $stage->percentage,
                    'amount' => $amount,
                    'currency_code' => $po->currency_code,
                    'due_condition' => $stage->calculation_base,
                    'due_date' => null,
                    'status' => PaymentScheduleStatus::PENDING,
                    'is_blocking' => false,
                    'sort_order' => ++$sortOffset,
                ]);
            }
        }
    }

    // ─── Shipment-specific: one schedule per PI ───

    /**
     * Promove um item [remaining] pago/alocado para ship-specific do shipment,
     * em vez de deixar a regeneração criar uma duplicata pendente do mesmo
     * stage. Mesma semântica de
     * RecalculatePaymentScheduleForShipmentAction::promoteRemainingBaseItemsWithAllocations().
     */
    protected function promoteRemainingItemForShipment(
        string $docType,
        int $docId,
        $stage,
        Shipment $shipment,
        int $shipmentValue,
        string $docReference,
    ): void {
        if ($shipmentValue <= 0) {
            return;
        }

        $remainingBase = PaymentScheduleItem::where('payable_type', $docType)
            ->where('payable_id', $docId)
            ->whereNull('shipment_id')
            ->whereNull('source_type')
            ->where('payment_term_stage_id', $stage->id)
            ->where('label', 'LIKE', '%[remaining]%')
            ->where(function ($q) {
                $q->whereHas('allocations')
                    ->orWhere('status', PaymentScheduleStatus::PAID->value);
            })
            ->first();

        if (! $remainingBase) {
            return;
        }

        // Só é seguro promover se nenhum outro shipment já reivindicou o stage.
        $otherShipmentExists = PaymentScheduleItem::where('payable_type', $docType)
            ->where('payable_id', $docId)
            ->where('payment_term_stage_id', $stage->id)
            ->whereNotNull('shipment_id')
            ->where('shipment_id', '!=', $shipment->id)
            ->exists();

        if ($otherShipmentExists) {
            return;
        }

        // Se ESTE shipment já tem a parcela coberta (paga/alocada), as
        // alocações do [remaining] pertencem ao saldo não embarcado —
        // promover aqui clamparia o valor (Overpaid) e duplicaria o stage.
        $thisShipmentCovered = PaymentScheduleItem::where('payable_type', $docType)
            ->where('payable_id', $docId)
            ->where('payment_term_stage_id', $stage->id)
            ->where('shipment_id', $shipment->id)
            ->where(function ($q) {
                $q->whereHas('allocations')
                    ->orWhereIn('status', [
                        PaymentScheduleStatus::PAID->value,
                        PaymentScheduleStatus::WAIVED->value,
                    ]);
            })
            ->exists();

        if ($thisShipmentCovered) {
            return;
        }

        // Remove o ship-specific vazio deste shipment+stage, se existir — o
        // [remaining] promovido passa a ser o canônico.
        PaymentScheduleItem::where('payable_type', $docType)
            ->where('payable_id', $docId)
            ->where('shipment_id', $shipment->id)
            ->where('payment_term_stage_id', $stage->id)
            ->whereDoesntHave('allocations')
            ->whereNotIn('status', [
                PaymentScheduleStatus::PAID->value,
                PaymentScheduleStatus::WAIVED->value,
            ])
            ->delete();

        $remainingBase->update([
            'shipment_id' => $shipment->id,
            'amount' => (int) round($shipmentValue * ($stage->percentage / 100)),
            'label' => $this->generateShipmentLabel($stage, $docReference, $shipment->reference),
            'due_date' => $this->calculateShipmentDueDate($shipment, $stage),
        ]);

        $remainingBase->refresh();
        $remainingBase->recalculateStatus();
    }

    public function executeForShipment(Shipment $shipment): int
    {
        $shipment->loadMissing(['items.proformaInvoiceItem.proformaInvoice.paymentTerm.stages']);

        // Group shipment items by PI
        $itemsByPi = $shipment->items
            ->filter(fn ($item) => $item->proformaInvoiceItem?->proformaInvoice)
            ->groupBy(fn ($item) => $item->proformaInvoiceItem->proforma_invoice_id);

        $created = 0;
        $sortOrder = 0;

        foreach ($itemsByPi as $piId => $shipmentItems) {
            $pi = $shipmentItems->first()->proformaInvoiceItem->proformaInvoice;
            $paymentTerm = $pi->paymentTerm;

            if (! $paymentTerm || $paymentTerm->stages->isEmpty()) {
                continue;
            }

            // Calculate value of this PI's items in this shipment
            $piValue = $shipmentItems->sum(function ($item) {
                $piItem = $item->proformaInvoiceItem;

                return $piItem ? $piItem->unit_price * $item->quantity : 0;
            });

            if ($piValue <= 0) {
                continue;
            }

            // Only shipment-dependent stages (before shipment, delivery date, etc.)
            // Non-shipment stages (upfront, order date) stay on the PI schedule
            $shipmentStages = $paymentTerm->stages->filter(
                fn ($stage) => $stage->calculation_base?->isShipmentDependent()
            );

            foreach ($shipmentStages as $stage) {
                $amount = (int) round($piValue * ($stage->percentage / 100));
                $dueDate = $this->calculateShipmentDueDate($shipment, $stage);
                $label = $this->generateShipmentLabel($stage, $pi->reference, $shipment->reference);

                // Idempotency guard: match by stage AND PI reference (label).
                // A shipment may contain items from multiple PIs — each PI has
                // its own schedule items for the same stage.
                $existingItem = PaymentScheduleItem::where('payable_type', get_class($shipment))
                    ->where('payable_id', $shipment->id)
                    ->where('payment_term_stage_id', $stage->id)
                    ->whereNull('source_type')
                    ->where('label', 'LIKE', '%/ '.$pi->reference.']%')
                    ->first();

                if ($existingItem) {
                    $existingItem->update([
                        'amount' => $amount,
                        'due_date' => $dueDate,
                        'label' => $label,
                    ]);

                    continue;
                }

                PaymentScheduleItem::create([
                    'payable_type' => get_class($shipment),
                    'payable_id' => $shipment->id,
                    'shipment_id' => $shipment->id,
                    'payment_term_stage_id' => $stage->id,
                    'label' => $label,
                    'percentage' => $stage->percentage,
                    'amount' => $amount,
                    'currency_code' => $pi->currency_code ?? $shipment->currency_code,
                    'due_condition' => $stage->calculation_base,
                    'due_date' => $dueDate,
                    'status' => PaymentScheduleStatus::PENDING,
                    'is_blocking' => $this->isBlockingCondition($stage->calculation_base),
                    'sort_order' => ++$sortOrder,
                ]);

                $created++;
            }
        }

        // Also update each PI's schedule to split shipped vs remaining
        foreach ($itemsByPi as $piId => $shipmentItems) {
            $pi = $shipmentItems->first()->proformaInvoiceItem->proformaInvoice;
            if ($pi->paymentTerm && $pi->hasPaymentSchedule()) {
                $this->regenerateShipmentItemsForPi($pi);
            }
        }

        $this->regeneratePoSchedulesForShipment($shipment);

        $this->syncAdditionalCosts($shipment);

        return $created;
    }

    /**
     * Split shipped vs remaining on the supplier side (AP): regenerate the
     * schedule of every PO that has items in this shipment. Without this,
     * regenerating from the shipment only rebuilds the PI side and the PO
     * ship-specific installments never appear (prod: SH-2026-00025 / PO-2026-00005).
     */
    protected function regeneratePoSchedulesForShipment(Shipment $shipment): void
    {
        $shipment->loadMissing(['items.purchaseOrderItem.purchaseOrder.paymentTerm.stages']);

        $shipment->items
            ->filter(fn ($item) => $item->purchaseOrderItem?->purchaseOrder)
            ->groupBy(fn ($item) => $item->purchaseOrderItem->purchase_order_id)
            ->each(function ($shipmentItems) {
                $po = $shipmentItems->first()->purchaseOrderItem->purchaseOrder;

                if ($po->paymentTerm && $po->hasPaymentSchedule()) {
                    $this->regenerateShipmentItemsForPo($po);
                }
            });
    }

    public function regenerateForShipment(Shipment $shipment): int
    {
        return DB::transaction(function () use ($shipment) {
            // Step 1: Sync statuses BEFORE deletion — items with approved allocations
            // should be marked PAID so they're protected by the status filter.
            $this->recalculateAllStatuses($shipment);

            // Step 2: Delete all deletable schedule items (not paid/waived, no allocations)
            PaymentScheduleItem::where('payable_type', get_class($shipment))
                ->where('payable_id', $shipment->id)
                ->whereNull('source_type')
                ->whereNotIn('status', [
                    PaymentScheduleStatus::PAID->value,
                    PaymentScheduleStatus::WAIVED->value,
                ])
                ->whereDoesntHave('allocations')
                ->delete();

            // Step 3: Rebuild — but respect surviving items (paid/waived/with allocations)
            $count = $this->rebuildShipmentSchedule($shipment);

            // Step 4: Sync additional costs
            $this->syncAdditionalCosts($shipment);

            // Step 5: Final status recalculation
            $this->recalculateAllStatuses($shipment);

            return $count;
        });
    }

    /**
     * Rebuild shipment schedule items respecting existing paid/allocated items.
     * Unlike executeForShipment() which creates blindly, this checks for
     * surviving items and only updates due_date/amount instead of duplicating.
     */
    protected function rebuildShipmentSchedule(Shipment $shipment): int
    {
        $shipment->loadMissing(['items.proformaInvoiceItem.proformaInvoice.paymentTerm.stages']);

        $itemsByPi = $shipment->items
            ->filter(fn ($item) => $item->proformaInvoiceItem?->proformaInvoice)
            ->groupBy(fn ($item) => $item->proformaInvoiceItem->proforma_invoice_id);

        $created = 0;
        $sortOrder = PaymentScheduleItem::where('payable_type', get_class($shipment))
            ->where('payable_id', $shipment->id)
            ->max('sort_order') ?? 0;

        foreach ($itemsByPi as $piId => $shipmentItems) {
            $pi = $shipmentItems->first()->proformaInvoiceItem->proformaInvoice;
            $paymentTerm = $pi->paymentTerm;

            if (! $paymentTerm || $paymentTerm->stages->isEmpty()) {
                continue;
            }

            $piValue = $shipmentItems->sum(function ($item) {
                $piItem = $item->proformaInvoiceItem;

                return $piItem ? $piItem->unit_price * $item->quantity : 0;
            });

            if ($piValue <= 0) {
                continue;
            }

            $shipmentStages = $paymentTerm->stages->filter(
                fn ($stage) => $stage->calculation_base?->isShipmentDependent()
            );

            foreach ($shipmentStages as $stage) {
                $dueDate = $this->calculateShipmentDueDate($shipment, $stage);
                $correctAmount = (int) round($piValue * ($stage->percentage / 100));
                $label = $this->generateShipmentLabel($stage, $pi->reference, $shipment->reference);

                // Match existing item by stage AND PI reference (label).
                // A single shipment can have items from multiple PIs — each PI has
                // its own schedule items for the same stage, distinguished only by
                // the PI reference in the label (e.g. "[SH-001 / PI-002]").
                $existingItem = PaymentScheduleItem::where('payable_type', get_class($shipment))
                    ->where('payable_id', $shipment->id)
                    ->where('payment_term_stage_id', $stage->id)
                    ->where('label', 'LIKE', '%/ '.$pi->reference.']%')
                    ->first();

                if ($existingItem) {
                    // Update due_date (the main purpose of regenerate on ETA change)
                    // and amount to match current value — but preserve paid status
                    $existingItem->update([
                        'due_date' => $dueDate,
                        'amount' => $correctAmount,
                        'label' => $label,
                    ]);

                    continue;
                }

                // No existing item — create new one

                PaymentScheduleItem::create([
                    'payable_type' => get_class($shipment),
                    'payable_id' => $shipment->id,
                    'shipment_id' => $shipment->id,
                    'payment_term_stage_id' => $stage->id,
                    'label' => $label,
                    'percentage' => $stage->percentage,
                    'amount' => $correctAmount,
                    'currency_code' => $pi->currency_code ?? $shipment->currency_code,
                    'due_condition' => $stage->calculation_base,
                    'due_date' => $dueDate,
                    'status' => PaymentScheduleStatus::PENDING,
                    'is_blocking' => $this->isBlockingCondition($stage->calculation_base),
                    'sort_order' => ++$sortOrder,
                ]);

                $created++;
            }
        }

        // Also update each PI's schedule to split shipped vs remaining
        foreach ($itemsByPi as $piId => $shipmentItems) {
            $pi = $shipmentItems->first()->proformaInvoiceItem->proformaInvoice;
            if ($pi->paymentTerm && $pi->hasPaymentSchedule()) {
                $this->regenerateShipmentItemsForPi($pi);
            }
        }

        $this->regeneratePoSchedulesForShipment($shipment);

        return $created;
    }

    // ─── Shared helpers ───

    protected function syncAdditionalCosts(Model $payable): void
    {
        if (! method_exists($payable, 'additionalCosts')) {
            return;
        }

        $costs = $payable->additionalCosts()
            ->whereNotIn('status', ['waived'])
            ->get();

        // First, remove orphaned additional cost schedule items (cost was
        // deleted/waived). Consumed credit legs are pinned: their history
        // lives in creditAllocations, not allocations.
        $activeCostIds = $costs->pluck('id')->all();
        PaymentScheduleItem::where('payable_type', get_class($payable))
            ->where('payable_id', $payable->getKey())
            ->where('source_type', AdditionalCost::class)
            ->whereNotIn('source_id', $activeCostIds)
            ->whereDoesntHave('allocations')
            ->whereDoesntHave('creditAllocations')
            ->delete();

        $maxSortOrder = PaymentScheduleItem::where('payable_type', get_class($payable))
            ->where('payable_id', $payable->getKey())
            ->max('sort_order') ?? 0;

        foreach ($costs as $cost) {
            $billableTo = $cost->billable_to instanceof BillableTo ? $cost->billable_to : BillableTo::from($cost->billable_to);

            if ($billableTo === BillableTo::COMPANY) {
                // Remove client schedule items (company absorbs the cost)
                PaymentScheduleItem::where('source_type', AdditionalCost::class)
                    ->where('source_id', $cost->id)
                    ->withoutSideTags()
                    ->whereDoesntHave('allocations')
                    ->delete();

                // Still create forwarder payable if forwarder data exists
                if ($cost->forwarder_amount && $cost->forwarder_company_id) {
                    $costTypeLabel = $cost->cost_type instanceof AdditionalCostType
                        ? $cost->cost_type->getEnglishLabel()
                        : $cost->cost_type;
                    $forwarderTag = '[forwarder-payable]';
                    $forwarderName = $cost->forwarderCompany?->name ?? 'Forwarder';
                    $forwarderLabel = mb_substr("{$costTypeLabel} payable: {$forwarderName} - {$cost->description}", 0, 100);

                    $existingForwarder = PaymentScheduleItem::where('source_type', AdditionalCost::class)
                        ->where('source_id', $cost->id)
                        ->where('notes', 'LIKE', "%{$forwarderTag}%")
                        ->first();

                    if (! $existingForwarder) {
                        $maxSortOrder++;
                        $forwarderItem = PaymentScheduleItem::create([
                            'payable_type' => get_class($payable),
                            'payable_id' => $payable->getKey(),
                            'label' => $forwarderLabel,
                            'percentage' => 0,
                            'amount' => $cost->forwarder_amount,
                            'currency_code' => $cost->forwarder_currency_code ?? $payable->currency_code ?? 'USD',
                            'due_date' => $this->resolveAdditionalCostDueDate($cost, $payable),
                            'status' => PaymentScheduleStatus::DUE->value,
                            'is_blocking' => false,
                            'is_credit' => false,
                            'source_type' => AdditionalCost::class,
                            'source_id' => $cost->id,
                            'sort_order' => $maxSortOrder,
                            'notes' => "{$forwarderTag} {$cost->notes}",
                        ]);
                        AdditionalCostSideStatus::seedFromScheduleItem($cost, $forwarderItem);
                    } else {
                        $existingForwarder->update([
                            'label' => $forwarderLabel,
                            'amount' => $cost->forwarder_amount,
                            'currency_code' => $cost->forwarder_currency_code ?? $payable->currency_code ?? 'USD',
                        ]);
                    }
                }

                app(SyncSupplierPayableScheduleItemAction::class)->execute($cost, $payable);

                continue;
            }

            $schedulePayable = $this->resolvePayableForCost($cost, $payable, $billableTo);
            if (! $schedulePayable) {
                continue;
            }

            $isCredit = $billableTo === BillableTo::SUPPLIER
                || $cost->cost_type === AdditionalCostType::DISCOUNT;
            $costTypeLabel = $cost->cost_type instanceof AdditionalCostType
                ? $cost->cost_type->getEnglishLabel()
                : $cost->cost_type;

            $label = $isCredit
                ? ($cost->cost_type === AdditionalCostType::DISCOUNT ? 'Discount: ' : 'Credit: ').$cost->description
                : "{$costTypeLabel}: {$cost->description}";

            // --- Client receivable item ---
            $existingClient = PaymentScheduleItem::where('source_type', AdditionalCost::class)
                ->where('source_id', $cost->id)
                ->withoutSideTags()
                ->first();

            if (! $existingClient) {
                $maxSortOrder++;
                PaymentScheduleItem::create([
                    'payable_type' => get_class($schedulePayable),
                    'payable_id' => $schedulePayable->getKey(),
                    'label' => mb_substr($label, 0, 100),
                    'percentage' => 0,
                    'amount' => abs($cost->amount_in_document_currency),
                    'currency_code' => $schedulePayable->currency_code ?? $cost->currency_code ?? 'USD',
                    'due_date' => $this->resolveAdditionalCostDueDate($cost, $schedulePayable),
                    'status' => PaymentScheduleStatus::DUE->value,
                    'is_blocking' => false,
                    'is_credit' => $isCredit,
                    'source_type' => AdditionalCost::class,
                    'source_id' => $cost->id,
                    'sort_order' => $maxSortOrder,
                    'notes' => $cost->notes,
                ]);
            } else {
                $isPinned = $existingClient->isPinnedByAllocations();

                if ($isPinned) {
                    $existingClient->update([
                        'label' => mb_substr($label, 0, 100),
                        'amount' => abs($cost->amount_in_document_currency),
                        'is_credit' => $isCredit,
                    ]);
                } else {
                    $existingClient->update([
                        'payable_type' => get_class($schedulePayable),
                        'payable_id' => $schedulePayable->getKey(),
                        'label' => mb_substr($label, 0, 100),
                        'amount' => abs($cost->amount_in_document_currency),
                        'is_credit' => $isCredit,
                    ]);
                }
            }

            // --- Forwarder payable item ---
            if ($cost->forwarder_amount_in_document_currency && $cost->forwarder_company_id) {
                $forwarderTag = '[forwarder-payable]';
                $forwarderName = $cost->forwarderCompany?->name ?? 'Forwarder';
                $forwarderLabel = mb_substr("{$costTypeLabel} payable: {$forwarderName} - {$cost->description}", 0, 100);

                $existingForwarder = PaymentScheduleItem::where('source_type', AdditionalCost::class)
                    ->where('source_id', $cost->id)
                    ->where('notes', 'LIKE', "%{$forwarderTag}%")
                    ->first();

                if (! $existingForwarder) {
                    $maxSortOrder++;
                    $forwarderItem = PaymentScheduleItem::create([
                        'payable_type' => get_class($schedulePayable),
                        'payable_id' => $schedulePayable->getKey(),
                        'label' => $forwarderLabel,
                        'percentage' => 0,
                        'amount' => $cost->forwarder_amount,
                        'currency_code' => $cost->forwarder_currency_code ?? $schedulePayable->currency_code ?? 'USD',
                        'due_date' => $this->resolveAdditionalCostDueDate($cost, $schedulePayable),
                        'status' => PaymentScheduleStatus::DUE->value,
                        'is_blocking' => false,
                        'is_credit' => false,
                        'source_type' => AdditionalCost::class,
                        'source_id' => $cost->id,
                        'sort_order' => $maxSortOrder,
                        'notes' => "{$forwarderTag} {$cost->notes}",
                    ]);
                    AdditionalCostSideStatus::seedFromScheduleItem($cost, $forwarderItem);
                } else {
                    $existingForwarder->update([
                        'label' => $forwarderLabel,
                        'amount' => $cost->forwarder_amount,
                        'currency_code' => $cost->forwarder_currency_code ?? $schedulePayable->currency_code ?? 'USD',
                    ]);
                }
            }

            // --- Supplier payable item ---
            app(SyncSupplierPayableScheduleItemAction::class)->execute($cost, $payable);
        }
    }

    protected function resolvePayableForCost(AdditionalCost $cost, Model $owner, BillableTo $billableTo): ?Model
    {
        if ($billableTo === BillableTo::CLIENT) {
            if ($owner instanceof ProformaInvoice) {
                return $owner;
            }
            if ($owner instanceof PurchaseOrder) {
                return $owner->proformaInvoice;
            }
        }

        if ($billableTo === BillableTo::SUPPLIER) {
            if ($owner instanceof PurchaseOrder) {
                return $owner;
            }
            if ($owner instanceof ProformaInvoice) {
                // PO do MESMO fornecedor do custo (PI multi-fornecedor não pode
                // ancorar crédito na PO alheia); sem PO dele, fica na PI.
                return SyncSupplierPayableScheduleItemAction::resolveSupplierPo($owner, $cost->supplier_company_id) ?? $owner;
            }
        }

        return $owner;
    }

    /**
     * Public seam: re-sincroniza apenas as linhas de custo adicional de um
     * documento (sem regenerate completo). Usado pelo atalho de desconto na
     * tela da PO e por futuros chamadores fora do fluxo de cronograma.
     */
    public function syncCostScheduleItems(Model $payable): void
    {
        $this->syncAdditionalCosts($payable);
    }

    /**
     * Business rule: when an AdditionalCost of type FREIGHT is scheduled
     * against a Shipment that has an ETA, default the due_date to ETA - 3 days.
     * Other cost types and non-Shipment payables fall through to NULL so the
     * caller's existing behavior is preserved.
     */
    protected function resolveAdditionalCostDueDate(AdditionalCost $cost, Model $payable): ?\Carbon\Carbon
    {
        if (! $payable instanceof Shipment) {
            return null;
        }

        $costType = $cost->cost_type instanceof AdditionalCostType
            ? $cost->cost_type
            : (is_string($cost->cost_type) ? AdditionalCostType::tryFrom($cost->cost_type) : null);

        if ($costType !== AdditionalCostType::FREIGHT) {
            return null;
        }

        if (! $payable->eta) {
            return null;
        }

        return \Carbon\Carbon::parse($payable->eta)->subDays(3);
    }

    protected function isBlockingCondition(?CalculationBase $condition): bool
    {
        if (! $condition) {
            return false;
        }

        return in_array($condition, [
            CalculationBase::BEFORE_PRODUCTION,
            CalculationBase::BEFORE_SHIPMENT,
            CalculationBase::ORDER_DATE,
            CalculationBase::PO_DATE,
        ]);
    }

    protected function calculateDueDate(Model $payable, $stage): ?\Carbon\Carbon
    {
        $baseDate = match ($stage->calculation_base) {
            CalculationBase::ORDER_DATE => $payable->issue_date ?? $payable->created_at,
            CalculationBase::PO_DATE => $payable->issue_date ?? $payable->created_at,
            CalculationBase::INVOICE_DATE => $payable->issue_date ?? $payable->created_at,
            default => null,
        };

        if (! $baseDate) {
            return null;
        }

        if ($baseDate instanceof \Carbon\Carbon || $baseDate instanceof \Illuminate\Support\Carbon) {
            return $stage->days != 0 ? $baseDate->copy()->addDays($stage->days) : $baseDate->copy();
        }

        $parsed = \Carbon\Carbon::parse($baseDate);

        return $stage->days != 0 ? $parsed->addDays($stage->days) : $parsed;
    }

    protected function calculateShipmentDueDate(Shipment $shipment, $stage): ?\Carbon\Carbon
    {
        $baseDate = match ($stage->calculation_base) {
            CalculationBase::BEFORE_SHIPMENT,
            CalculationBase::SHIPMENT_DATE,
            CalculationBase::BL_DATE => $shipment->etd,
            CalculationBase::DELIVERY_DATE => $shipment->eta,
            default => null,
        };

        if (! $baseDate) {
            return null;
        }

        if ($stage->calculation_base === CalculationBase::BEFORE_SHIPMENT) {
            return $baseDate->copy()->subDays(max($stage->days, 2));
        }

        return $stage->days != 0
            ? $baseDate->copy()->addDays($stage->days)
            : $baseDate->copy();
    }

    protected function generateLabel($stage): string
    {
        $parts = [$stage->percentage.'%'];

        if ($stage->calculation_base) {
            $conditionLabel = $stage->calculation_base->getLabel();
            $parts[] = $conditionLabel;
        }

        if ($stage->days > 0) {
            $parts[] = '(+'.$stage->days.' days)';
        } elseif ($stage->days < 0) {
            $parts[] = '('.$stage->days.' days)';
        }

        return implode(' — ', $parts);
    }

    protected function generateShipmentLabel($stage, string $docReference, ?string $shipmentReference): string
    {
        $parts = [
            $stage->percentage.'%',
            $stage->calculation_base->getLabel(),
        ];

        if ($stage->days > 0) {
            $parts[] = '(+'.$stage->days.' days)';
        } elseif ($stage->days < 0) {
            $parts[] = '('.$stage->days.' days)';
        }

        if ($shipmentReference) {
            $parts[] = '['.$shipmentReference.' / '.$docReference.']';
        } else {
            $parts[] = '['.$docReference.']';
        }

        return implode(' — ', $parts);
    }

    protected function calculateTotalFromDb(Model $payable): int
    {
        return app(ScheduleExpectationCalculator::class)->documentTotalFromDb($payable);
    }

    protected function recalculateAllStatuses(Model $payable): void
    {
        $items = PaymentScheduleItem::where('payable_type', get_class($payable))
            ->where('payable_id', $payable->getKey())
            ->get();

        foreach ($items as $item) {
            if ($item->status === PaymentScheduleStatus::WAIVED) {
                continue;
            }

            $item->refresh();

            if ($item->is_paid_in_full) {
                $newStatus = PaymentScheduleStatus::PAID;
            } elseif ($item->status === PaymentScheduleStatus::PAID) {
                // A regeneração pode AUMENTAR o valor de uma parcela já quitada
                // (PI atualizada → 10% maior). O saldo reaberto precisa voltar a
                // DUE, senão o item some da lista de alocação de pagamentos e a
                // diferença fica impossível de lançar.
                $newStatus = PaymentScheduleStatus::DUE;
            } elseif ($item->paid_amount > 0) {
                $newStatus = PaymentScheduleStatus::DUE;
            } else {
                $newStatus = $item->status === PaymentScheduleStatus::DUE
                    ? PaymentScheduleStatus::DUE
                    : PaymentScheduleStatus::PENDING;
            }

            if ($item->status !== $newStatus) {
                $item->update(['status' => $newStatus]);
            }
        }
    }
}

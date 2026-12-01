<?php

namespace App\Console\Commands;

use App\Domain\Financial\Actions\GeneratePaymentScheduleAction;
use App\Domain\Financial\Actions\OverridePaymentBlocksAction;
use App\Domain\Financial\Enums\AdditionalCostType;
use App\Domain\Financial\Enums\BillableTo;
use App\Domain\Financial\Models\AdditionalCost;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Financial\Support\AdditionalCostScheduleSync;
use App\Domain\Infrastructure\Actions\TransitionStatusAction;
use App\Domain\Infrastructure\Support\Money;
use App\Domain\ProformaInvoices\Actions\SyncClientProductPricesAction;
use App\Domain\ProformaInvoices\Enums\ProformaInvoiceStatus;
use App\Domain\ProformaInvoices\Models\ProformaInvoice;
use App\Domain\PurchaseOrders\Actions\GeneratePurchaseOrdersAction;
use App\Domain\PurchaseOrders\Enums\PurchaseOrderStatus;
use App\Domain\PurchaseOrders\Models\PurchaseOrder;
use App\Domain\Quotations\Enums\Incoterm;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * One-off: fecha o processo da invoice Ledmy PI# 20260930AR (PO#LEDMY007 da
 * Argia) — amostras de fita LED, 1.000 m × USD 1,45, revendidas a +3%
 * (USD 1,4935/m) com bank fee de USD 18 cobrado da Argia.
 *
 * A PI-2026-00110 já existe (item com preço/custo certos, bank fee de USD 16);
 * o comando completa o resto pelo mesmo caminho da tela: incoterm/condição/ref.
 * do cliente, bank fee → 18, confirmação, cronograma (regenerate), PO da
 * Ledmy com override do bloqueio de pagamento antecipado, cronograma da PO e
 * envio da PO. Idempotente: cada passo já feito é pulado.
 *
 * Padrão é dry-run: roda tudo numa transação e desfaz no fim.
 */
class CompleteLedmy20260930arCommand extends Command
{
    private const PI_REFERENCE = 'PI-2026-00110';

    private const CLIENT_COMPANY_ID = 9;          // ARGIA PRODUTOS DE LED

    private const SUPPLIER_COMPANY_ID = 131;      // SHENZHEN LEDMY CO., LTD

    private const PRODUCT_ID = 1874;

    private const QUANTITY = 1000;

    private const UNIT_COST = 14_500;             // USD 1,45 (invoice Ledmy)

    private const UNIT_PRICE = 14_935;            // USD 1,4935 = custo +3%

    private const BANK_FEE = 180_000;             // USD 18,00

    private const PAYMENT_TERM_ID = 2;            // 30% Deposit - 70% before ship

    private const CLIENT_REFERENCE = 'LEDMY007';  // PO# da Argia na invoice

    private const SUPPLIER_INVOICE_NUMBER = '20260930AR';

    private const SUPPLIER_INVOICE_DATE = '2026-09-30';

    private const OVERRIDE_REASON = 'Amostras Ledmy PI# 20260930AR (PO#LEDMY007): PO gerada antes do depósito da Argia, autorizado por Gui.';

    protected $signature = 'proforma-invoices:complete-ledmy-20260930ar
        {--user=guilherme@impex.ltd : E-mail do usuário que assina as transições e o override}
        {--apply : Persiste as mudanças (senão, dry-run)}';

    protected $description = 'Completa a PI-2026-00110 (Argia ← Ledmy 20260930AR): bank fee 18, confirmação, cronograma e PO da Ledmy';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $user = User::query()->where('email', $this->option('user'))->first();

        if (! $user) {
            $this->error('Usuário não encontrado: '.$this->option('user'));

            return self::FAILURE;
        }

        Auth::login($user);

        $pi = ProformaInvoice::query()->where('reference', self::PI_REFERENCE)->first();

        if (! $pi) {
            $this->error(self::PI_REFERENCE.' não encontrada.');

            return self::FAILURE;
        }

        if (($problems = $this->validatePi($pi)) !== []) {
            $this->error(self::PI_REFERENCE.' não bate com a invoice da Ledmy — nada foi alterado:');
            foreach ($problems as $problem) {
                $this->line("  • {$problem}");
            }

            return self::FAILURE;
        }

        $this->info(($apply ? '' : '[DRY RUN] ').self::PI_REFERENCE." (id {$pi->id}) — status atual: {$pi->status->value}");

        DB::beginTransaction();

        try {
            $this->completeHeader($pi);
            $this->syncBankFee($pi);
            $this->confirmPi($pi);
            $this->regenerateSchedule($pi, 'PI');
            $po = $this->generatePurchaseOrder($pi);
            $this->completePurchaseOrder($po);
            $this->regenerateSchedule($po, 'PO');
            $this->sendPurchaseOrder($po);

            $this->report($pi->fresh(), $po->fresh());

            if ($apply) {
                DB::commit();
                $this->info('Aplicado.');
            } else {
                DB::rollBack();
                $this->warn('[DRY RUN] Nada foi gravado. Rode com --apply para persistir.');
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Falhou, nada foi gravado: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function validatePi(ProformaInvoice $pi): array
    {
        $problems = [];

        if ($pi->company_id !== self::CLIENT_COMPANY_ID) {
            $problems[] = "cliente é {$pi->company_id}, esperado ".self::CLIENT_COMPANY_ID;
        }

        if ($pi->currency_code !== 'USD') {
            $problems[] = "moeda {$pi->currency_code}, esperado USD";
        }

        if (! in_array($pi->status, [ProformaInvoiceStatus::SENT, ProformaInvoiceStatus::CONFIRMED], true)) {
            $problems[] = "status {$pi->status->value}, esperado sent ou confirmed";
        }

        $items = $pi->items()->get();

        if ($items->count() !== 1) {
            $problems[] = "{$items->count()} itens, esperado 1";

            return $problems;
        }

        $item = $items->first();
        $checks = [
            'product_id' => self::PRODUCT_ID,
            'quantity' => self::QUANTITY,
            'unit_cost' => self::UNIT_COST,
            'unit_price' => self::UNIT_PRICE,
            'supplier_company_id' => self::SUPPLIER_COMPANY_ID,
        ];

        foreach ($checks as $field => $expected) {
            if ((int) $item->{$field} !== $expected) {
                $problems[] = "item.{$field} = {$item->{$field}}, esperado {$expected}";
            }
        }

        $otherPo = PurchaseOrder::query()
            ->where('proforma_invoice_id', $pi->id)
            ->where('supplier_company_id', '!=', self::SUPPLIER_COMPANY_ID)
            ->exists();

        if ($otherPo) {
            $problems[] = 'já existe PO de outro fornecedor nesta PI';
        }

        return $problems;
    }

    private function completeHeader(ProformaInvoice $pi): void
    {
        $pi->fill([
            'incoterm' => Incoterm::FOB,
            'payment_term_id' => self::PAYMENT_TERM_ID,
            'client_reference' => self::CLIENT_REFERENCE,
        ]);

        $dirty = array_keys($pi->getDirty());
        $pi->save();

        $this->line('• PI cabeçalho: '.($dirty === [] ? 'já completo' : 'atualizado ('.implode(', ', $dirty).')'));
    }

    private function syncBankFee(ProformaInvoice $pi): void
    {
        $fees = AdditionalCost::query()
            ->where('costable_type', ProformaInvoice::class)
            ->where('costable_id', $pi->id)
            ->where('cost_type', AdditionalCostType::BANK_FEE->value)
            ->get();

        if ($fees->count() > 1) {
            throw new \RuntimeException("{$fees->count()} bank fees na PI; esperado no máximo 1.");
        }

        $fee = $fees->first();

        if ($fee && $fee->amount === self::BANK_FEE && $fee->amount_in_document_currency === self::BANK_FEE) {
            $this->line('• Bank fee: já está em USD 18,00');

            return;
        }

        if ($fee) {
            $before = Money::format($fee->amount);
            $fee->update([
                'amount' => self::BANK_FEE,
                'currency_code' => 'USD',
                'amount_in_document_currency' => self::BANK_FEE,
                'billable_to' => BillableTo::CLIENT,
            ]);
            $this->line("• Bank fee: USD {$before} → 18,00");
        } else {
            $fee = $pi->additionalCosts()->create([
                'cost_type' => AdditionalCostType::BANK_FEE,
                'description' => 'Transfer fee',
                'amount' => self::BANK_FEE,
                'currency_code' => 'USD',
                'amount_in_document_currency' => self::BANK_FEE,
                'billable_to' => BillableTo::CLIENT,
                'cost_date' => now()->toDateString(),
                'status' => 'pending',
                'created_by' => Auth::id(),
            ]);
            $this->line('• Bank fee: criado USD 18,00');
        }

        AdditionalCostScheduleSync::syncPrimaryLeg($fee->fresh(), $pi);
    }

    private function confirmPi(ProformaInvoice $pi): void
    {
        if ($pi->status === ProformaInvoiceStatus::CONFIRMED) {
            $this->line('• PI: já confirmada');

            return;
        }

        app(TransitionStatusAction::class)->execute(
            $pi,
            ProformaInvoiceStatus::CONFIRMED,
            'Confirmada pela invoice Ledmy 20260930AR / PO#LEDMY007 da Argia',
            sideEffects: fn ($pi) => app(SyncClientProductPricesAction::class)->execute($pi),
        );

        $this->line('• PI: sent → confirmed');
    }

    private function regenerateSchedule(ProformaInvoice|PurchaseOrder $document, string $label): void
    {
        app(GeneratePaymentScheduleAction::class)->regenerate($document->fresh());
        $this->line("• Cronograma {$label}: regenerado");
    }

    private function generatePurchaseOrder(ProformaInvoice $pi): PurchaseOrder
    {
        $existing = PurchaseOrder::query()
            ->where('proforma_invoice_id', $pi->id)
            ->where('supplier_company_id', self::SUPPLIER_COMPANY_ID)
            ->first();

        if ($existing) {
            $this->line("• PO: já existe {$existing->reference} ({$existing->status->value})");

            return $existing;
        }

        $pi = $pi->fresh();

        $overridden = app(OverridePaymentBlocksAction::class)->execute($pi, self::OVERRIDE_REASON);

        if ($overridden > 0) {
            $this->line("• Override do bloqueio de pagamento: {$overridden} parcela(s)");
        }

        $remaining = PaymentScheduleItem::blockingPurchaseOrderGeneration($pi);

        if ($remaining !== []) {
            throw new \RuntimeException('Ainda há parcelas bloqueando a PO: '.collect($remaining)->pluck('label')->implode(', '));
        }

        $result = (new GeneratePurchaseOrdersAction)->execute($pi);
        $po = $result->firstWhere('supplier_company_id', self::SUPPLIER_COMPANY_ID);

        if (! $po) {
            throw new \RuntimeException('GeneratePurchaseOrdersAction não criou a PO da Ledmy.');
        }

        $this->line("• PO: criada {$po->reference}");

        return $po;
    }

    private function completePurchaseOrder(PurchaseOrder $po): void
    {
        $po->fill([
            'supplier_invoice_number' => self::SUPPLIER_INVOICE_NUMBER,
            'supplier_invoice_date' => self::SUPPLIER_INVOICE_DATE,
            'incoterm' => Incoterm::FOB,
            'payment_term_id' => self::PAYMENT_TERM_ID,
        ]);

        $dirty = array_keys($po->getDirty());
        $po->save();

        $this->line('• PO cabeçalho: '.($dirty === [] ? 'já completo' : 'atualizado ('.implode(', ', $dirty).')'));
    }

    private function sendPurchaseOrder(PurchaseOrder $po): void
    {
        $po = $po->fresh();

        if ($po->status !== PurchaseOrderStatus::DRAFT) {
            $this->line("• PO: status {$po->status->value}, envio pulado");

            return;
        }

        app(TransitionStatusAction::class)->execute(
            $po,
            PurchaseOrderStatus::SENT,
            'Ledmy já emitiu a invoice 20260930AR',
        );

        $this->line('• PO: draft → sent');
    }

    private function report(ProformaInvoice $pi, PurchaseOrder $po): void
    {
        $this->newLine();
        $this->info("{$pi->reference} — {$pi->status->value} — client ref {$pi->client_reference} — {$pi->incoterm?->value} — total USD ".Money::format($pi->total));
        $this->table(['Parcela PI', 'Valor', 'Status', 'Override'], $this->scheduleRows($pi));

        $this->info("{$po->reference} — {$po->status->value} — Ledmy inv. {$po->supplier_invoice_number} ({$po->supplier_invoice_date?->toDateString()}) — total USD ".Money::format($po->total));
        $this->table(['Parcela PO', 'Valor', 'Status', 'Override'], $this->scheduleRows($po));
    }

    /** @return list<array{0:string,1:string,2:string,3:string}> */
    private function scheduleRows(ProformaInvoice|PurchaseOrder $document): array
    {
        return PaymentScheduleItem::query()
            ->where('payable_type', get_class($document))
            ->where('payable_id', $document->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (PaymentScheduleItem $item) => [
                $item->label,
                $item->currency_code.' '.Money::format($item->amount),
                $item->status instanceof \BackedEnum ? $item->status->value : (string) $item->status,
                $item->overridden_at ? 'sim' : '',
            ])
            ->all();
    }
}

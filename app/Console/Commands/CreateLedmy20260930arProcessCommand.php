<?php

namespace App\Console\Commands;

use App\Domain\Financial\Actions\GeneratePaymentScheduleAction;
use App\Domain\Financial\Actions\OverridePaymentBlocksAction;
use App\Domain\Financial\Enums\AdditionalCostType;
use App\Domain\Financial\Enums\BillableTo;
use App\Domain\Financial\Models\PaymentScheduleItem;
use App\Domain\Financial\Support\AdditionalCostScheduleSync;
use App\Domain\Infrastructure\Actions\TransitionStatusAction;
use App\Domain\Infrastructure\Support\Money;
use App\Domain\Inquiries\Enums\InquirySource;
use App\Domain\Inquiries\Enums\InquiryStatus;
use App\Domain\Inquiries\Models\Inquiry;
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
 * One-off: abre um processo NOVO para a invoice Ledmy PI# 20260930AR
 * (PO#LEDMY007 da Argia) — amostras de fita LED, 1.000 m × USD 1,45,
 * revendidas a +3% (USD 1,4935/m) com bank fee de USD 18 cobrado da Argia.
 *
 * Cria Inquiry → PI (confirmada) → PO da Ledmy (enviada) pelo mesmo caminho
 * da tela: transições via TransitionStatusAction, cronograma via regenerate,
 * override do bloqueio do depósito registrado com motivo. A PI-2026-00110
 * antiga (mesmo item, bank fee 16) não é tocada.
 *
 * Idempotente: a PI nova é localizada pela ref. do cliente LEDMY007 na Argia;
 * se já existe, os passos feitos são pulados. Padrão é dry-run: roda tudo numa
 * transação e desfaz no fim.
 */
class CreateLedmy20260930arProcessCommand extends Command
{
    private const CLIENT_COMPANY_ID = 9;          // ARGIA PRODUTOS DE LED

    private const CLIENT_CONTACT_ID = 14;         // Daniel (Attn na invoice)

    private const SUPPLIER_COMPANY_ID = 131;      // SHENZHEN LEDMY CO., LTD

    private const PRODUCT_ID = 1874;

    private const PRODUCT_CODE = 'FE12M-P5-G2 COBG 24V480S W10RL05';

    private const DESCRIPTION = 'Flexible LED Strip/12W/Green/IP65/Gen2/Essential COB/24V/480LED/White PCB 10mm/5m';

    private const QUANTITY = 1000;

    private const UNIT = 'meters';

    private const UNIT_COST = 14_500;             // USD 1,45 (invoice Ledmy)

    private const UNIT_PRICE = 14_935;            // USD 1,4935 = custo +3%

    private const BANK_FEE = 180_000;             // USD 18,00

    private const PAYMENT_TERM_ID = 2;            // 30% Deposit - 70% before ship

    private const CLIENT_REFERENCE = 'LEDMY007';  // PO# da Argia na invoice

    private const SUPPLIER_INVOICE_NUMBER = '20260930AR';

    private const SUPPLIER_INVOICE_DATE = '2026-09-30';

    private const NOTE = 'Amostras para teste — Ledmy PI# 20260930AR / PO#LEDMY007';

    private const OVERRIDE_REASON = 'Amostras Ledmy PI# 20260930AR (PO#LEDMY007): PO gerada antes do depósito da Argia, autorizado por Gui.';

    protected $signature = 'proforma-invoices:create-ledmy-20260930ar
        {--user=guilherme@impex.ltd : E-mail do usuário que cria os documentos e assina o override}
        {--apply : Persiste as mudanças (senão, dry-run)}';

    protected $description = 'Abre processo novo Argia ← Ledmy 20260930AR: Inquiry, PI +3% com bank fee 18 (confirmada) e PO da Ledmy';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $user = User::query()->where('email', $this->option('user'))->first();

        if (! $user) {
            $this->error('Usuário não encontrado: '.$this->option('user'));

            return self::FAILURE;
        }

        Auth::login($user);

        $this->info(($apply ? '' : '[DRY RUN] ').'Processo Argia ← Ledmy 20260930AR (ref. cliente '.self::CLIENT_REFERENCE.')');

        DB::beginTransaction();

        try {
            $pi = $this->findOrCreateProcess($user);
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

    private function findOrCreateProcess(User $user): ProformaInvoice
    {
        $existing = ProformaInvoice::query()
            ->where('company_id', self::CLIENT_COMPANY_ID)
            ->where('client_reference', self::CLIENT_REFERENCE)
            ->get();

        if ($existing->count() > 1) {
            throw new \RuntimeException('Mais de uma PI da Argia com ref. '.self::CLIENT_REFERENCE.': '.$existing->pluck('reference')->implode(', '));
        }

        if ($pi = $existing->first()) {
            $this->line("• Processo já existe: {$pi->inquiry?->reference} / {$pi->reference} ({$pi->status->value})");

            return $pi;
        }

        $inquiry = Inquiry::create([
            'description' => 'Flexible LED Strip Ledmy — amostras PO#LEDMY007',
            'company_id' => self::CLIENT_COMPANY_ID,
            'contact_id' => self::CLIENT_CONTACT_ID,
            'status' => InquiryStatus::RECEIVED,
            'source' => InquirySource::EMAIL,
            'currency_code' => 'USD',
            'received_at' => self::SUPPLIER_INVOICE_DATE,
            'notes' => self::NOTE,
            'created_by' => $user->id,
            'responsible_user_id' => $user->id,
        ]);

        $inquiry->items()->create([
            'product_id' => self::PRODUCT_ID,
            'description' => self::PRODUCT_CODE,
            'quantity' => self::QUANTITY,
            'unit' => self::UNIT,
            'target_price' => self::UNIT_COST,
            'specifications' => self::DESCRIPTION,
            'sort_order' => 0,
        ]);

        $transition = app(TransitionStatusAction::class);
        $transition->execute($inquiry, InquiryStatus::QUOTING);
        $transition->execute($inquiry, InquiryStatus::QUOTED, 'Cotado pela invoice Ledmy 20260930AR');

        $this->line("• Inquiry: criada {$inquiry->reference} (received → quoting → quoted)");

        $pi = ProformaInvoice::create([
            'inquiry_id' => $inquiry->id,
            'company_id' => self::CLIENT_COMPANY_ID,
            'contact_id' => self::CLIENT_CONTACT_ID,
            'client_reference' => self::CLIENT_REFERENCE,
            'payment_term_id' => self::PAYMENT_TERM_ID,
            'status' => ProformaInvoiceStatus::DRAFT,
            'currency_code' => 'USD',
            'incoterm' => Incoterm::FOB,
            'issue_date' => now()->toDateString(),
            'validity_days' => 30,
            'notes' => self::NOTE,
            'created_by' => $user->id,
            'responsible_user_id' => $user->id,
        ]);

        $pi->items()->create([
            'product_id' => self::PRODUCT_ID,
            'supplier_company_id' => self::SUPPLIER_COMPANY_ID,
            'description' => self::DESCRIPTION,
            'specifications' => self::DESCRIPTION,
            'quantity' => self::QUANTITY,
            'unit' => self::UNIT,
            'unit_price' => self::UNIT_PRICE,
            'unit_cost' => self::UNIT_COST,
            'cost_currency_code' => 'USD',
            'cost_exchange_rate' => 1,
            'sort_order' => 1,
        ]);

        $fee = $pi->additionalCosts()->create([
            'cost_type' => AdditionalCostType::BANK_FEE,
            'description' => 'Transfer fee',
            'amount' => self::BANK_FEE,
            'currency_code' => 'USD',
            'amount_in_document_currency' => self::BANK_FEE,
            'billable_to' => BillableTo::CLIENT,
            'cost_date' => now()->toDateString(),
            'status' => 'pending',
            'created_by' => $user->id,
        ]);

        AdditionalCostScheduleSync::syncPrimaryLeg($fee->fresh(), $pi);

        $this->line("• PI: criada {$pi->reference} (1.000 m × USD 1,4935 + bank fee USD 18,00)");

        $transition->execute($pi, ProformaInvoiceStatus::SENT);
        $this->line('• PI: draft → sent');

        return $pi->fresh();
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

        $this->line('• PI: sent → confirmed (inquiry → won)');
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

        $po = (new GeneratePurchaseOrdersAction)->execute($pi)
            ->firstWhere('supplier_company_id', self::SUPPLIER_COMPANY_ID);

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
        $this->info("{$pi->inquiry?->reference} — {$pi->inquiry?->status->value}");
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

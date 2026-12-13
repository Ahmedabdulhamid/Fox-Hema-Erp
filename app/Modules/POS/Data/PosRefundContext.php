<?php

namespace App\Modules\POS\Data;

use App\Modules\AccessManagement\Models\User;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\Payments\Services\PaymentMoney;
use App\Modules\POS\Models\PosDevice;
use App\Modules\POS\Models\PosDevicePaymentMethod;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Models\PosTransaction;
use App\Modules\POS\Services\PosAccess;
use App\Modules\POS\Services\PosPermissions;
use App\Modules\Sales\Models\SalesCreditNote;
use App\Modules\Sales\Services\SalesCreditNoteService;
use App\Modules\Treasury\Models\TreasuryAccount;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class PosRefundContext
{
    private function __construct(public int $sessionId, public int $sourceSessionId, public int $transactionId, public int $paymentId, public int $creditId, public ?int $treasuryAccountId, public int $refundMethodId) {}

    public static function fromPayment(User $actor, Payment $payment, SalesCreditNote $credit, bool $historical = false, ?int $executionSessionId = null, ?PaymentMethod $refundMethod = null): self
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('POS refund context requires the caller transaction.');
        }
        app(PosAccess::class)->authorize($actor, PosPermissions::VIEW, (int) $payment->location_id);
        app(PosAccess::class)->authorize($actor, PosPermissions::RETURNS, (int) $payment->location_id);
        $transaction = PosTransaction::whereKey($payment->pos_transaction_id)->lockForUpdate()->first();
        $session = PosSession::whereKey($payment->pos_session_id)->lockForUpdate()->first();
        $device = $session === null ? null : PosDevice::whereKey($session->pos_device_id)->lockForUpdate()->first();
        $executionSession = PosSession::query()->where('location_id', $payment->location_id)
            ->when($executionSessionId !== null, fn ($query) => $query->whereKey($executionSessionId), fn ($query) => $query->where('opened_by', $actor->id)->where('status', 'open')->whereNull('closing_started_at')->whereNull('closed_at'))
            ->lockForUpdate()->first();
        $executionDevice = $executionSession === null ? null : PosDevice::whereKey($executionSession->pos_device_id)->lockForUpdate()->first();
        $account = $payment->treasury_account_id === null
            ? null
            : TreasuryAccount::whereKey($payment->treasury_account_id)->lockForUpdate()->first();
        $method = PaymentMethod::whereKey($payment->payment_method_id)->lockForUpdate()->first();
        $refundMethod ??= $method;
        $validAccount = $method?->type === 'cash'
            ? $account !== null
                && (int) $session?->cash_treasury_account_id === (int) $account->id
                && (int) $account->location_id === (int) $payment->location_id
                && $account->currency === 'EGP'
                && $account->ownership === 'location'
                && in_array($account->type, ['branch_cashbox', 'location_cashbox'], true)

            : $payment->treasury_account_id === null && $account === null;
        $baseAmount = $payment->base_amount ?? $payment->amount;
        $surchargeAmount = $payment->surcharge_amount ?? '0.0000';
        $validPaymentSnapshot = BigDecimal::of($baseAmount)->plus($surchargeAmount)->isEqualTo($payment->amount)
            && self::hasMatchingPaymentSnapshot($transaction, $payment, $method, $baseAmount, $surchargeAmount);
        if ($transaction === null || $session === null || $device === null || $method === null
            || ! $payment->isSettlementReceipt() || $payment->status !== 'posted' || $payment->direction !== 'in' || $payment->currency !== 'EGP'
            || ! in_array($method->type, PaymentMethod::TYPES, true) || $credit->status !== 'posted' || $credit->cancelled_at !== null
            || ! $validAccount || ! $validPaymentSnapshot
            || $credit->salesReturn?->status !== 'posted'
            || (int) $credit->location_id !== (int) $payment->location_id
            || (int) $transaction->sales_invoice_id !== (int) $credit->sales_invoice_id
            || (int) $credit->salesReturn->sales_order_id !== (int) $transaction->sales_order_id
            || $payment->source_document_type !== 'sales_invoice' || $payment->source_document_reference !== $credit->salesInvoice->uuid
            || $transaction->transaction_type !== 'sale' || $transaction->sync_status !== 'completed'
            || ! collect($transaction->request_payload['tenders'] ?? [])->contains(fn (array $tender): bool => (int) ($tender['payment_method_id'] ?? 0) === (int) $method->id
                && app(PaymentMoney::class)->normalize($tender['amount'] ?? null, 'EGP') === $baseAmount)
            || (int) $transaction->pos_session_id !== (int) $session->id || (int) $transaction->pos_device_id !== (int) $device->id
            || (int) $transaction->cashier_id !== (int) $session->opened_by
            || (int) $payment->created_by !== (int) $transaction->cashier_id
            || (int) $transaction->location_id !== (int) $payment->location_id || (int) $session->location_id !== (int) $payment->location_id
            || (int) $device->location_id !== (int) $payment->location_id
            || $session->currency !== 'EGP'
            || $executionSession === null || $executionDevice === null
            || (int) $executionSession->opened_by !== (int) $actor->id
            || (int) $executionDevice->location_id !== (int) $payment->location_id
            || $executionSession->currency !== 'EGP'
            || (! $historical && ($executionSession->status !== 'open' || $executionSession->closing_started_at !== null || $executionSession->closed_at !== null
                || ! $executionDevice->is_active || $executionDevice->revoked_at !== null))) {
            self::invalid();
        }

        $executionAccountId = $refundMethod->type === 'cash' ? $executionSession->cash_treasury_account_id : null;
        if (! $historical) {
            $mapping = PosDevicePaymentMethod::where('pos_device_id', $executionDevice->id)->where('payment_method_id', $refundMethod->id)->where('is_active', true)->lockForUpdate()->first();
            $executionAccount = $executionAccountId === null ? null : TreasuryAccount::whereKey($executionAccountId)->lockForUpdate()->first();
            if (! $refundMethod->is_active || ! $refundMethod->available_in_pos || $mapping === null
                || ($refundMethod->type === 'cash' && ($executionAccount === null || ! $executionAccount->is_active
                    || (int) $mapping->treasury_account_id !== (int) $executionAccountId
                    || (int) $executionAccount->location_id !== (int) $payment->location_id
                    || $executionAccount->ownership !== 'location' || $executionAccount->currency !== 'EGP'
                    || ! in_array($executionAccount->type, ['branch_cashbox', 'location_cashbox'], true)))
                || ($refundMethod->type !== 'cash' && $mapping->treasury_account_id !== null)) {
                self::invalid();
            }
        }

        app(SalesCreditNoteService::class)->verifyPosted($credit);

        return new self((int) $executionSession->id, (int) $session->id, (int) $transaction->id, (int) $payment->id, (int) $credit->id, $executionAccountId === null ? null : (int) $executionAccountId, (int) $refundMethod->id);
    }

    private static function hasMatchingPaymentSnapshot(
        ?PosTransaction $transaction,
        Payment $payment,
        ?PaymentMethod $method,
        string $baseAmount,
        string $surchargeAmount,
    ): bool {
        if ($transaction === null || $method === null) {
            return false;
        }

        $snapshot = collect($transaction->result_payload['payments'] ?? [])
            ->first(fn (mixed $entry): bool => is_array($entry)
                && (int) ($entry['payment_method_id'] ?? 0) === (int) $method->id);
        if (! is_array($snapshot)) {
            return $payment->base_amount === null && BigDecimal::of($surchargeAmount)->isZero();
        }

        return app(PaymentMoney::class)->normalize($snapshot['amount'] ?? null, 'EGP') === $payment->amount
            && (! array_key_exists('base_amount', $snapshot)
                ? $payment->base_amount === null
                : app(PaymentMoney::class)->normalize($snapshot['base_amount'], 'EGP') === $baseAmount)
            && (! array_key_exists('surcharge_amount', $snapshot)
                ? BigDecimal::of($surchargeAmount)->isZero()
                : BigDecimal::of($snapshot['surcharge_amount'])->isEqualTo($surchargeAmount));
    }

    public function validate(User $actor, Payment $payment, SalesCreditNote $credit, bool $historical = false, ?PaymentMethod $refundMethod = null): void
    {
        $current = self::fromPayment($actor, $payment, $credit, $historical, $this->sessionId, $refundMethod ?? PaymentMethod::findOrFail($this->refundMethodId));
        if ($current != $this) {
            self::invalid();
        }
    }

    /** @return array{pos_session_id: int, pos_transaction_id: int, execution_pos_session_id?: int} */
    public function refundFields(): array
    {
        $fields = ['pos_session_id' => $this->sourceSessionId, 'pos_transaction_id' => $this->transactionId];
        if ($this->sessionId !== $this->sourceSessionId) {
            $fields['execution_pos_session_id'] = $this->sessionId;
        }

        return $fields;
    }

    public static function forRefund(User $actor, PaymentRefund $refund, Payment $payment): ?self
    {
        $isPosPayment = $payment->pos_session_id !== null && $payment->pos_transaction_id !== null;
        $requiresPosContext = $isPosPayment && (
            $payment->paymentMethod->type === 'cash' || $payment->treasury_account_id === null
        );
        if (! $requiresPosContext && $refund->pos_session_id === null && $refund->pos_transaction_id === null) {
            return null;
        }
        if (! $requiresPosContext || $refund->sales_credit_note_id === null
            || $refund->pos_session_id === null || $refund->pos_transaction_id === null) {
            self::invalid();
        }
        $context = self::fromPayment($actor, $payment, $refund->creditNote, $refund->status === 'posted', (int) ($refund->execution_pos_session_id ?? $refund->pos_session_id), PaymentMethod::find($refund->payment_method_id));
        if ((int) $refund->pos_session_id !== $context->sourceSessionId || (int) $refund->pos_transaction_id !== $context->transactionId
            || (int) $refund->created_by !== (int) $actor->id
            || $refund->treasury_account_id !== $context->treasuryAccountId
            || $refund->payment_method_id === null) {
            self::invalid();
        }

        return $context;
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['pos_context' => __('pos.validation.cash_refund_context')]);
    }
}

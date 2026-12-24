<?php

namespace App\Modules\Payments\Services;

use App\Filament\RequestDisplayData;
use App\Modules\AccessManagement\Models\User;
use App\Modules\Payments\Models\CustomerInvoiceAccount;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentAllocation;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\POS\Data\PosRefundContext;
use App\Modules\POS\Data\PosReturnContext;
use App\Modules\Sales\Models\SalesCreditNote;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesAccess;
use App\Modules\Sales\Services\SalesCreditNoteService;
use App\Modules\Sales\Services\SalesPermissions;
use App\Modules\Treasury\Models\TreasuryOperation;
use App\Modules\Treasury\Services\TreasuryService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CustomerRefunds
{
    private static int $recovering = 0;

    /** @var array<int, true> */
    private static array $postingPosRefunds = [];

    /** @var array<int, array{actor: int, payment: int}> */
    private static array $processingPosReturns = [];

    public static function isProcessingPosReturn(PosReturnContext $context, User $actor, Payment $payment): bool
    {
        return (self::$processingPosReturns[spl_object_id($context)] ?? null) === ['actor' => (int) $actor->id, 'payment' => (int) $payment->id];
    }

    public static function isPostingPosRefund(int $refundId): bool
    {
        return isset(self::$postingPosRefunds[$refundId]);
    }

    public static function isRecovering(): bool
    {
        return self::$recovering > 0;
    }

    public function refundCreditNote(User $actor, SalesCreditNote $credit, array $data, string $key, ?int $posSessionId = null, ?PosReturnContext $returnContext = null): PaymentRefund
    {
        return DB::transaction(function () use ($actor, $credit, $data, $key, $posSessionId, $returnContext): PaymentRefund {
            $access = app(CustomerAccess::class);
            $access->lock();
            $access->key($key);
            if (array_diff(array_keys($data), ['payment_id', 'refund_payment_method_id', 'amount', 'refund_date', 'external_reference', 'reason']) !== []) {
                $access->invalid('refund', 'Unsupported refund fields.');
            }
            Validator::make($data, ['payment_id' => ['required', 'integer']], [], __('payments.validation_attributes'))->validate();
            $payment = Payment::whereKey($data['payment_id'])->lockForUpdate()->firstOrFail();
            $refundMethod = PaymentMethod::whereKey($data['refund_payment_method_id'] ?? $payment->payment_method_id)->where('is_active', true)->lockForUpdate()->firstOrFail();
            if ($returnContext !== null && ! self::isProcessingPosReturn($returnContext, $actor, $payment)) {
                $returnContext->validateRefund($actor, $payment, $credit, app(PaymentMoney::class)->normalize($data['amount'] ?? null, 'EGP'), $key, $refundMethod);
                $identity = spl_object_id($returnContext);
                if (isset(self::$processingPosReturns[$identity])) {
                    abort(403);
                }
                self::$processingPosReturns[$identity] = ['actor' => (int) $actor->id, 'payment' => (int) $payment->id];
                try {
                    return $this->refundCreditNote($actor, $credit, $data, $key, $posSessionId, $returnContext);
                } finally {
                    unset(self::$processingPosReturns[$identity]);
                }
            }
            if ($returnContext === null) {
                $access->operation($actor, PaymentsPermissions::REFUNDS_CREATE, (int) $payment->location_id);
                $access->operation($actor, PaymentsPermissions::REFUNDS_POST, (int) $payment->location_id);
            }
            $credit = $this->credit($actor, $payment, (int) $credit->id, $returnContext);
            app(SalesCreditNoteService::class)->verifyPosted($credit);
            $data['sales_credit_note_id'] = $credit->id;
            $data['amount'] = app(PaymentMoney::class)->normalize($data['amount'] ?? null, 'EGP');
            $existing = PaymentRefund::where('idempotency_key', $key)->lockForUpdate()->first();
            $posContext = $this->posContext($actor, $payment, $credit, $existing?->status === 'posted', $existing?->execution_pos_session_id ?? $existing?->pos_session_id ?? $posSessionId, $refundMethod);
            if ($returnContext !== null && $posContext != $returnContext->validateRefund($actor, $payment, $credit, $data['amount'], $key, $refundMethod)) {
                $access->invalid('pos_context', 'pos.validation.cash_refund_context');
            }
            if ($existing === null) {
                $financials = app(CustomerFinancials::class);
                $needed = BigDecimal::of($data['amount'])->minus($financials->available($payment, $actor, true, returnContext: $returnContext));
                if ($needed->isPositive()) {
                    $invoice = $credit->salesInvoice()->lockForUpdate()->firstOrFail();
                    $excess = $financials->invoice($actor, $invoice, true, returnContext: $returnContext, returnPayment: $payment)['excess_allocation'];
                    if ($needed->isGreaterThan($excess)) {
                        $access->invalid('amount', 'payments.refund_exceeds_balance');
                    }
                    $allocations = app(CustomerAllocations::class);
                    foreach (PaymentAllocation::where('payment_id', $payment->id)->where('sales_invoice_id', $invoice->id)->whereNull('released_at')->orderBy('id')->lockForUpdate()->get() as $allocation) {
                        $allocations->release($actor, $allocation, (string) Str::uuid7(), __('payments.credit_refund_adjustment').' '.$credit->credit_note_number, $returnContext);
                        $remaining = BigDecimal::min($allocation->amount, $financials->invoice($actor, $invoice, true, returnContext: $returnContext, returnPayment: $payment)['outstanding']);
                        if ($remaining->isPositive()) {
                            $allocations->allocate($actor, $payment, $invoice, (string) $remaining, (string) Str::uuid7(), returnContext: $returnContext);
                        }
                        if (BigDecimal::of($data['amount'])->isLessThanOrEqualTo($financials->available($payment, $actor, true, returnContext: $returnContext))) {
                            break;
                        }
                    }
                }
            }

            return $this->post($actor, $this->createDraft($actor, $data, $key, $posContext, $returnContext), $returnContext);
        }, 3);
    }

    /**
     * @param  Collection<int, Payment>  $payments
     * @param  array{
     *     refund_payment_method_id?: ?int,
     *     refund_payments?: list<array{payment_method_id: int, amount: string, external_reference?: ?string}>,
     *     amount: string,
     *     refund_date: string,
     *     external_reference?: ?string,
     *     reason: string
     * }  $data
     * @return Collection<int, PaymentRefund>
     */
    public function refundPosReturnAcrossReceipts(
        User $actor,
        SalesCreditNote $credit,
        Collection $payments,
        array $data,
        int $posSessionId,
        PosReturnContext $returnContext,
    ): Collection {
        return DB::transaction(function () use ($actor, $credit, $payments, $data, $posSessionId, $returnContext): Collection {
            $credit = SalesCreditNote::query()->whereKey($credit->id)->lockForUpdate()->firstOrFail();
            $invoice = $credit->salesInvoice()->lockForUpdate()->firstOrFail();
            $paymentIds = $payments->modelKeys();
            if ($paymentIds === [] || count($paymentIds) !== count(array_unique($paymentIds))) {
                app(CustomerAccess::class)->invalid('payment_id', 'pos.validation.cash_refund_context');
            }
            $payments = Payment::query()->whereIn('id', $paymentIds)->orderBy('id')->lockForUpdate()->get();
            if ($payments->count() !== count($paymentIds)) {
                app(CustomerAccess::class)->invalid('payment_id', 'pos.validation.cash_refund_context');
            }

            $remainingAmount = BigDecimal::of($data['amount']);
            if (! $remainingAmount->isPositive() || ! $remainingAmount->isEqualTo($credit->total_amount)) {
                app(CustomerAccess::class)->invalid('amount', 'payments.refund_exceeds_balance');
            }

            $refundPayments = $data['refund_payments'] ?? [[
                'payment_method_id' => $data['refund_payment_method_id'] ?? $payments->first()->payment_method_id,
                'amount' => $data['amount'],
                'external_reference' => $data['external_reference'] ?? null,
            ]];
            Validator::make(['refund_payments' => $refundPayments], [
                'refund_payments' => ['required', 'array', 'list', 'min:1', 'max:20'],
                'refund_payments.*' => ['required', 'array:payment_method_id,amount,external_reference'],
                'refund_payments.*.payment_method_id' => ['required', 'integer', 'min:1', 'distinct'],
                'refund_payments.*.amount' => ['required'],
                'refund_payments.*.external_reference' => ['nullable', 'string', 'max:191'],
            ])->validate();
            $allocatedAmount = BigDecimal::zero();
            foreach ($refundPayments as &$refundPayment) {
                $refundPayment['amount'] = app(PaymentMoney::class)->normalize($refundPayment['amount']);
                $allocatedAmount = $allocatedAmount->plus($refundPayment['amount']);
            }
            unset($refundPayment);
            if (! $allocatedAmount->isEqualTo($remainingAmount)) {
                app(CustomerAccess::class)->invalid('refund_payments', 'pos.invoice_search.refund_total_mismatch');
            }

            $refunds = collect();
            foreach ($refundPayments as $refundPayment) {
                $refundMethod = PaymentMethod::query()->whereKey($refundPayment['payment_method_id'])
                    ->where('is_active', true)->lockForUpdate()->firstOrFail();
                $methodRemaining = BigDecimal::of($refundPayment['amount']);
                foreach ($payments as $payment) {
                    $capacity = BigDecimal::of($this->posReturnReceiptCapacity($actor, $payment, $invoice, $returnContext));
                    $refundAmount = BigDecimal::min($methodRemaining, $capacity)->toScale(4);
                    if (! $refundAmount->isPositive()) {
                        continue;
                    }

                    $refundKey = isset($data['refund_payments'])
                        ? $returnContext->refundIdempotencyKey($payment, $refundMethod)
                        : ($refundAmount->isEqualTo($credit->total_amount)
                            ? $returnContext->refundIdempotencyKey()
                            : $returnContext->refundIdempotencyKey($payment));
                    $refunds->push($this->refundCreditNote($actor, $credit, [
                        'payment_id' => $payment->id,
                        'refund_payment_method_id' => $refundMethod->id,
                        'amount' => (string) $refundAmount,
                        'refund_date' => $data['refund_date'],
                        'external_reference' => $refundPayment['external_reference'] ?? null,
                        'reason' => $data['reason'],
                    ], $refundKey, $posSessionId, $returnContext));
                    $remainingAmount = $remainingAmount->minus($refundAmount);
                    $methodRemaining = $methodRemaining->minus($refundAmount);
                    if ($methodRemaining->isZero()) {
                        break;
                    }
                }
                if ($methodRemaining->isPositive()) {
                    app(CustomerAccess::class)->invalid('amount', 'payments.refund_exceeds_balance');
                }
            }

            if ($remainingAmount->isPositive()) {
                app(CustomerAccess::class)->invalid('amount', 'payments.refund_exceeds_balance');
            }

            return $refunds;
        }, 3);
    }

    /** @return array{refunded: string, remaining: string} */
    public function creditBalance(User $actor, SalesCreditNote $credit): array
    {
        app(CustomerAccess::class)->operation($actor, PaymentsPermissions::VIEW, (int) $credit->location_id);
        app(SalesAccess::class)->authorize($actor, SalesPermissions::CREDITS_VIEW, (int) $credit->location_id);

        return RequestDisplayData::remember('customer.credit-balance.'.$credit->getKey(), function () use ($credit): array {
            $refunded = (string) PaymentRefund::where('sales_credit_note_id', $credit->id)->where('status', 'posted')->whereNull('recovered_at')->sum('amount');

            return ['refunded' => $refunded, 'remaining' => (string) BigDecimal::max('0', BigDecimal::of($credit->total_amount)->minus($refunded))];
        });
    }

    public function refundableAmount(User $actor, SalesCreditNote $credit, Payment $payment): string
    {
        $remaining = $this->creditBalance($actor, $credit)['remaining'];
        $available = $this->availablePaymentAmount($payment, $actor);
        $excess = app(CustomerFinancials::class)->invoice($actor, $credit->salesInvoice)['excess_allocation'];
        $allocated = (string) PaymentAllocation::where('payment_id', $payment->id)->where('sales_invoice_id', $credit->sales_invoice_id)->whereNull('released_at')->sum('amount');

        return (string) BigDecimal::max('0', BigDecimal::min($remaining, BigDecimal::of($available)->plus(BigDecimal::min($allocated, $excess))));
    }

    public function recover(User $actor, PaymentRefund $refund, string $key, string $reason, string $reference): PaymentRefund
    {
        return DB::transaction(function () use ($actor, $refund, $key, $reason, $reference): PaymentRefund {
            $access = app(CustomerAccess::class);
            $access->lock();
            $access->key($key);
            $refund = PaymentRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
            $access->operation($actor, PaymentsPermissions::REFUNDS_RECOVER, (int) $payment->location_id);
            Validator::make(['reason' => $reason, 'reference' => $reference], ['reason' => ['required', 'string', 'max:16000'], 'reference' => ['required', 'string', 'max:191']], [], __('payments.validation_attributes'))->validate();
            $hash = app(PaymentFingerprint::class)->make('payments', 'refund_recovery', ['refund_id' => $refund->id, 'reason' => $reason, 'reference' => $reference, 'actor_id' => $actor->id]);
            if ($refund->recovered_at !== null) {
                if ($refund->recovery_key !== $key) {
                    $access->invalid('refund', 'This refund was already recovered.');
                }
                $access->match($refund->recovery_fingerprint, $hash);

                return $refund;
            }
            if ($refund->status !== 'posted' || $refund->treasury_operation_id === null || ! $payment->isSettlementReceipt()) {
                $access->invalid('refund', 'Recover only a posted customer refund with Treasury evidence.');
            }
            app(CustomerTreasury::class)->receipt($payment);
            app(CustomerTreasury::class)->account($actor, (int) $refund->treasury_account_id, (int) $payment->location_id, (int) $refund->payment_method_id, $reference, true, true);
            $movement = TreasuryOperation::whereKey($refund->treasury_operation_id)->lockForUpdate()->firstOrFail();
            if ($movement->status !== 'posted' || $movement->amount !== $refund->amount || (int) $movement->account_id !== (int) $refund->treasury_account_id ||
                $movement->source_reference !== 'customer-refund:'.$refund->uuid) {
                $access->invalid('refund', 'Refund Treasury evidence does not match.');
            }
            self::$recovering++;
            try {
                $reversal = app(TreasuryService::class)->reverse($actor, $movement, $key, $reason.' | '.$reference);
                CustomerAccess::write(fn () => $refund->fill(['recovered_at' => now(), 'recovered_by' => $actor->id, 'recovery_key' => $key, 'recovery_fingerprint' => $hash,
                    'recovery_reason' => $reason, 'recovery_reference' => $reference, 'recovery_operation_id' => $reversal->id])->save());
            } finally {
                self::$recovering--;
            }

            return $refund->refresh();
        }, 3);
    }

    public function createDraft(User $actor, array $data, string $key, ?PosRefundContext $posContext = null, ?PosReturnContext $returnContext = null): PaymentRefund
    {
        return DB::transaction(function () use ($actor, $data, $key, $posContext, $returnContext): PaymentRefund {
            $access = app(CustomerAccess::class);
            $access->lock();
            $access->key($key);
            if (array_diff(array_keys($data), ['payment_id', 'refund_payment_method_id', 'sales_credit_note_id', 'amount', 'refund_date', 'external_reference', 'reason']) !== []) {
                $access->invalid('refund', 'Unsupported refund fields.');
            }
            $data = array_replace(['sales_credit_note_id' => null, 'external_reference' => null], $data);
            Validator::make($data, ['payment_id' => ['required', 'integer'], 'sales_credit_note_id' => ['nullable', 'integer'], 'refund_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'external_reference' => ['nullable', 'string', 'max:191'], 'reason' => ['required', 'string', 'max:16000']], [], __('payments.validation_attributes'))->validate();
            $payment = Payment::whereKey($data['payment_id'])->lockForUpdate()->firstOrFail();
            $refundMethod = PaymentMethod::whereKey($data['refund_payment_method_id'] ?? $payment->payment_method_id)->where('is_active', true)->lockForUpdate()->firstOrFail();
            if ($returnContext === null) {
                $access->operation($actor, PaymentsPermissions::REFUNDS_CREATE, (int) $payment->location_id);
            } else {
                abort_unless(self::isProcessingPosReturn($returnContext, $actor, $payment), 403);
                $returnContext->validateRefund($actor, $payment, SalesCreditNote::findOrFail($data['sales_credit_note_id']), $data['amount'], $key, $refundMethod);
            }
            $data['amount'] = app(PaymentMoney::class)->normalize($data['amount'] ?? null, 'EGP');
            $data['payment_id'] = (int) $payment->id;
            $data['sales_credit_note_id'] = $data['sales_credit_note_id'] === null ? null : (int) $data['sales_credit_note_id'];
            $existing = PaymentRefund::where('idempotency_key', $key)->lockForUpdate()->first();
            $requiresPosContext = ($payment->pos_session_id !== null || $payment->pos_transaction_id !== null)
                && ($payment->paymentMethod->type === 'cash' || $payment->treasury_account_id === null);
            if ($posContext === null && $requiresPosContext) {
                if ($data['sales_credit_note_id'] === null) {
                    $access->invalid('pos_context', 'pos.validation.cash_refund_context');
                }
                $posContext = $this->posContext($actor, $payment, $this->credit($actor, $payment, $data['sales_credit_note_id']), $existing?->status === 'posted', $existing?->execution_pos_session_id ?? $existing?->pos_session_id, $refundMethod);
            }
            if ($posContext !== null) {
                $posContext->validate($actor, $payment, $this->credit($actor, $payment, $data['sales_credit_note_id'], $returnContext), $existing?->status === 'posted', $refundMethod);
                $data += $posContext->refundFields();
            }
            $hash = app(PaymentFingerprint::class)->make('payments', 'refund', $data + ['actor_id' => $actor->id]);
            if ($existing !== null) {
                $access->match($existing->payload_fingerprint, $hash);

                return $existing;
            }
            $this->validateAvailable($actor, $payment, $data['amount'], $data['sales_credit_note_id'], $returnContext);
            $refundAccountId = $posContext === null ? $payment->treasury_account_id : ($refundMethod->type === 'cash' ? $posContext->treasuryAccountId : null);
            if ($refundAccountId !== null) {
                app(CustomerTreasury::class)->account($actor, (int) $refundAccountId, (int) $payment->location_id, (int) $refundMethod->id, $data['external_reference'], historicalMethod: true, returnContext: $returnContext, returnPayment: $payment);
            } elseif ($posContext === null || $refundMethod->type === 'cash') {
                $access->invalid('treasury_account_id', 'An account-less refund requires an authorized non-cash POS receipt.');
            } else {
                app(PaymentMethods::class)->resolve((int) $refundMethod->id, $data['external_reference'], true);
            }
            if ($data['refund_date'] < $payment->payment_date->format('Y-m-d')) {
                $access->invalid('refund_date', 'Refund date cannot precede the receipt.');
            }

            return CustomerAccess::write(fn () => PaymentRefund::create($data + ['payment_method_id' => $refundMethod->id, 'treasury_account_id' => $refundAccountId,
                'status' => 'draft', 'created_by' => $actor->id, 'idempotency_key' => $key, 'payload_fingerprint' => $hash]));
        }, 3);
    }

    public function post(User $actor, PaymentRefund $refund, ?PosReturnContext $returnContext = null): PaymentRefund
    {
        return DB::transaction(function () use ($actor, $refund, $returnContext): PaymentRefund {
            $access = app(CustomerAccess::class);
            $access->lock();
            $refund = PaymentRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
            if ($returnContext === null) {
                $access->operation($actor, PaymentsPermissions::REFUNDS_POST, (int) $payment->location_id);
            } else {
                abort_unless(self::isProcessingPosReturn($returnContext, $actor, $payment), 403);
                $returnContext->validateRefund($actor, $payment, $refund->creditNote, $refund->amount, $refund->idempotency_key, PaymentMethod::find($refund->payment_method_id));
            }
            $posContext = PosRefundContext::forRefund($actor, $refund, $payment);
            if ($refund->status === 'posted') {
                if ($posContext !== null) {
                    $access->match($refund->payload_fingerprint, $this->refundFingerprint($refund));
                }
                if ($payment->treasury_account_id === null && $payment->paymentMethod->type !== 'cash'
                    && $refund->treasury_account_id === null && $refund->treasury_operation_id === null
                    && $posContext !== null) {
                    return $refund;
                }
                $movement = TreasuryOperation::whereKey($refund->treasury_operation_id)->first();
                if ($movement === null || $movement->status !== 'posted' || $movement->amount !== $refund->amount
                    || ($posContext !== null && ((int) $movement->account_id !== (int) $refund->treasury_account_id || $movement->type !== 'cash_withdrawal'
                        || $movement->source_reference !== 'customer-refund:'.$refund->uuid || $movement->idempotency_key !== $refund->idempotency_key))
                    || ($refund->recovered_at === null && $movement->reversal()->exists())) {
                    $access->invalid('refund', 'Refund Treasury evidence is invalid.');
                }

                return $refund;
            }
            if ($refund->status !== 'draft' || $refund->payload_fingerprint === null) {
                $access->invalid('refund', 'Only controlled refund drafts can be posted.');
            }
            $access->match($refund->payload_fingerprint, $this->refundFingerprint($refund));
            $this->validateAvailable($actor, $payment, $refund->amount, $refund->sales_credit_note_id, $returnContext);
            if (($posContext === null && $refund->treasury_account_id !== $payment->treasury_account_id)
                || ($posContext === null && (int) $refund->payment_method_id !== (int) $payment->payment_method_id)) {
                $access->invalid('refund', 'Refunds must use the original receipt account and method.');
            }
            $account = $refund->treasury_account_id === null
                ? null
                : app(CustomerTreasury::class)->account($actor, (int) $refund->treasury_account_id, (int) $payment->location_id, (int) $refund->payment_method_id, $refund->external_reference, true, true, returnContext: $returnContext, returnPayment: $payment);
            if ($account === null && ($posContext === null || PaymentMethod::findOrFail($refund->payment_method_id)->type === 'cash')) {
                $access->invalid('refund', 'An account-less refund requires an authorized non-cash POS receipt.');
            }
            $movement = null;
            if ($account !== null && $returnContext === null) {
                $treasury = app(TreasuryService::class);
                $movement = $treasury->createDraft($actor, ['type' => in_array($account->type, ['bank', 'provider_settlement'], true) ? 'bank_withdrawal' : 'cash_withdrawal', 'account_id' => $account->id,
                    'amount' => $refund->amount, 'currency' => 'EGP', 'effective_date' => $refund->refund_date->format('Y-m-d'), 'source_type' => 'external_other',
                    'source_reference' => 'customer-refund:'.$refund->uuid, 'reason' => 'Customer refund '.$refund->refund_number.': '.$refund->reason], $refund->idempotency_key);
            }
            if ($posContext !== null) {
                self::$postingPosRefunds[(int) $refund->id] = true;
            }
            try {
                if ($account !== null && $returnContext !== null) {
                    $movement = app(TreasuryService::class)->disbursePosRefund($actor, $refund, $returnContext);
                } elseif ($movement !== null) {
                    $treasury->post($actor, $movement);
                }
            } finally {
                unset(self::$postingPosRefunds[(int) $refund->id]);
            }
            CustomerAccess::write(fn () => $refund->fill([
                'status' => 'posted',
                'posted_at' => now(),
                'posted_by' => $actor->id,
                'refunded_at' => now(),
                'treasury_operation_id' => $movement?->id,
            ])->save());

            return $refund->refresh();
        }, 3);
    }

    private function posContext(User $actor, Payment $payment, SalesCreditNote $credit, bool $historical, ?int $sessionId = null, ?PaymentMethod $refundMethod = null): ?PosRefundContext
    {
        if (($payment->pos_session_id !== null || $payment->pos_transaction_id !== null)
            && ($payment->paymentMethod->type === 'cash' || $payment->treasury_account_id === null)) {
            return PosRefundContext::fromPayment($actor, $payment, $credit, $historical, $sessionId, $refundMethod);
        }

        return null;
    }

    private function refundFingerprint(PaymentRefund $refund): string
    {
        $data = $refund->only(['payment_id', 'sales_credit_note_id', 'amount', 'external_reference', 'reason']);
        $data['refund_payment_method_id'] = (int) $refund->payment_method_id;
        $data['refund_date'] = $refund->refund_date->format('Y-m-d');
        if ($refund->pos_session_id !== null || $refund->pos_transaction_id !== null) {
            $data += ['pos_session_id' => (int) $refund->pos_session_id, 'pos_transaction_id' => (int) $refund->pos_transaction_id];
        }
        if ($refund->execution_pos_session_id !== null) {
            $data['execution_pos_session_id'] = (int) $refund->execution_pos_session_id;
        }

        return app(PaymentFingerprint::class)->make('payments', 'refund', $data + ['actor_id' => $refund->created_by]);
    }

    private function validateAvailable(User $actor, Payment $payment, string $amount, ?int $creditId, ?PosReturnContext $returnContext = null): void
    {
        $access = app(CustomerAccess::class);
        if (! $payment->isSettlementReceipt() || ($payment->customer_id === null && $creditId === null) || $payment->status !== 'posted' || $payment->currency !== 'EGP') {
            $access->invalid('payment', 'Refund a posted customer receipt only.');
        }
        app(CustomerTreasury::class)->receipt($payment);
        if (BigDecimal::of($amount)->isGreaterThan($this->availablePaymentAmount($payment, $actor, true, $returnContext))) {
            $access->invalid('amount', 'Refund exceeds the unallocated receipt. Release excess invoice allocations first.');
        }
        if ($creditId === null) {
            return;
        }
        $credit = $this->credit($actor, $payment, $creditId, $returnContext);
        $refunded = BigDecimal::of('0.0000');
        foreach (PaymentRefund::where('sales_credit_note_id', $creditId)->where('status', 'posted')->whereNull('recovered_at')->orderBy('id')->lockForUpdate()->get(['amount']) as $postedRefund) {
            $refunded = $refunded->plus($postedRefund->amount);
        }
        if (BigDecimal::of($amount)->plus($refunded)->isGreaterThan($credit->total_amount)) {
            $access->invalid('amount', 'Refund exceeds the credit note amount.');
        }
    }

    private function availablePaymentAmount(Payment $payment, User $actor, bool $locking = false, ?PosReturnContext $returnContext = null): string
    {
        $available = BigDecimal::of(app(CustomerFinancials::class)->available($payment, $actor, $locking, returnContext: $returnContext));
        $refunded = PaymentRefund::where('payment_id', $payment->id)
            ->where('status', 'posted')
            ->whereNull('recovered_at')
            ->when($locking, fn ($query) => $query->lockForUpdate())
            ->sum('amount');
        $baseRemaining = BigDecimal::max('0', BigDecimal::of($payment->base_amount ?? $payment->amount)->minus($refunded));

        return (string) BigDecimal::min($available, $baseRemaining)->toScale(4);
    }

    private function posReturnReceiptCapacity(
        User $actor,
        Payment $payment,
        SalesInvoice $invoice,
        PosReturnContext $returnContext,
    ): string {
        $identity = spl_object_id($returnContext);
        if (isset(self::$processingPosReturns[$identity])) {
            abort(403);
        }
        self::$processingPosReturns[$identity] = ['actor' => (int) $actor->id, 'payment' => (int) $payment->id];

        try {
            $available = BigDecimal::of($this->availablePaymentAmount($payment, $actor, true, $returnContext));
            $allocations = PaymentAllocation::query()
                ->where('payment_id', $payment->id)
                ->where('sales_invoice_id', $invoice->id)
                ->whereNull('released_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['amount']);
            $allocatedToInvoice = BigDecimal::of('0.0000');
            foreach ($allocations as $allocation) {
                $allocatedToInvoice = $allocatedToInvoice->plus($allocation->amount);
            }
            $invoiceBalance = app(CustomerFinancials::class)->invoice(
                $actor,
                $invoice,
                true,
                returnContext: $returnContext,
                returnPayment: $payment,
            );
            $refunded = BigDecimal::of((string) PaymentRefund::query()
                ->where('payment_id', $payment->id)
                ->where('status', 'posted')
                ->whereNull('recovered_at')
                ->sum('amount'));
            $receiptBalance = BigDecimal::max(
                '0',
                BigDecimal::of($payment->base_amount ?? $payment->amount)->minus($refunded),
            );

            return (string) BigDecimal::min(
                $receiptBalance,
                $available->plus(BigDecimal::min($allocatedToInvoice, $invoiceBalance['excess_allocation'])),
            )->toScale(4);
        } finally {
            unset(self::$processingPosReturns[$identity]);
        }
    }

    private function credit(User $actor, Payment $payment, int $creditId, ?PosReturnContext $returnContext = null): SalesCreditNote
    {
        $access = app(CustomerAccess::class);
        $credit = SalesCreditNote::whereKey($creditId)->lockForUpdate()->firstOrFail();
        if ($returnContext === null) {
            app(SalesAccess::class)->authorize($actor, SalesPermissions::CREDITS_VIEW, (int) $credit->location_id);
        } else {
            abort_unless(self::isProcessingPosReturn($returnContext, $actor, $payment)
                && (int) $returnContext->validateRefundPayment($actor, $payment)->id === $creditId, 403);
        }
        $link = CustomerInvoiceAccount::where('sales_invoice_id', $credit->sales_invoice_id)->lockForUpdate()->first();
        if ($credit->status !== 'posted' || $credit->cancelled_at !== null || $credit->salesInvoice->currency !== 'EGP' || (! (($payment->customer_id !== null && $link !== null && (int) $link->customer_id === (int) $payment->customer_id)
            || ($payment->customer_id === null && $link === null && $payment->source_document_type === 'sales_invoice' && $payment->source_document_reference === $credit->salesInvoice->uuid))) || (int) $credit->location_id !== (int) $payment->location_id ||
        ! PaymentAllocation::where('payment_id', $payment->id)->where('sales_invoice_id', $credit->sales_invoice_id)->exists()) {
            $access->invalid('sales_credit_note_id', 'Credit note must belong to the same customer invoice and original payment.');
        }

        return $credit;
    }
}

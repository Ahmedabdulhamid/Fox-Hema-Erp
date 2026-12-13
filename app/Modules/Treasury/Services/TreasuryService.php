<?php

namespace App\Modules\Treasury\Services;

use App\Modules\AccessManagement\Models\Module;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\AuditLogger;
use App\Modules\AccessManagement\Services\ModuleAccess;
use App\Modules\AccessManagement\Services\ModuleRegistryLock;
use App\Modules\Payments\Data\PostedPaymentReference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\Payments\Services\CustomerAccess;
use App\Modules\Payments\Services\CustomerPayments;
use App\Modules\Payments\Services\CustomerRefunds;
use App\Modules\Payments\Services\PaymentFingerprint;
use App\Modules\Payments\Services\PaymentMoney;
use App\Modules\Payments\Services\PaymentsAccess;
use App\Modules\Payments\Services\PaymentsPermissions;
use App\Modules\POS\Data\PosContext;
use App\Modules\POS\Data\PosReturnContext;
use App\Modules\POS\Models\PosCashMovement;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Services\PosAccess;
use App\Modules\POS\Services\PosCashMovementService;
use App\Modules\POS\Services\PosCheckoutService;
use App\Modules\Purchasing\Models\VendorPayment;
use App\Modules\Purchasing\Services\PurchasingPermissions;
use App\Modules\Purchasing\Services\VendorPaymentAccess;
use App\Modules\Purchasing\Services\VendorPaymentService;
use App\Modules\Purchasing\Services\VendorPaymentTreasury;
use App\Modules\Treasury\Models\TreasuryAccount;
use App\Modules\Treasury\Models\TreasuryEntry;
use App\Modules\Treasury\Models\TreasuryOperation;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TreasuryService
{
    /** Controlled model boundary; database triggers additionally freeze posted history. */
    private static int $writing = 0;

    private const FIELDS = ['type', 'account_id', 'destination_account_id', 'amount', 'currency', 'effective_date',
        'source_type', 'source_reference', 'reason', 'payment_id', 'opening_account_id', 'reversal_of_id', 'vendor_payment_id'];

    public function __construct(
        private readonly TreasuryAccess $access,
        private readonly PaymentMoney $money,
        private readonly PaymentFingerprint $fingerprints,
    ) {}

    public static function isWriting(): bool
    {
        return self::$writing > 0;
    }

    /** @param array{type: string, account_id: int, destination_account_id?: ?int, amount: string|int, currency?: string, effective_date: string, source_type?: string, source_reference?: string, reason: string} $data */
    public function createDraft(User $actor, array $data, string $operationKey): TreasuryOperation
    {
        return DB::transaction(function () use ($actor, $data, $operationKey): TreasuryOperation {
            $this->lockRegistry();
            if (array_diff(array_keys($data), array_diff(self::FIELDS, ['payment_id', 'opening_account_id', 'reversal_of_id', 'vendor_payment_id'])) !== []) {
                $this->invalid('operation', __('treasury.validation.unsupported_fields'));
            }
            Validator::make($data, ['type' => ['required', Rule::in([
                'opening_balance', 'cash_deposit', 'cash_withdrawal', 'bank_deposit', 'bank_withdrawal', 'transfer',
            ])]])->validate();

            return $this->draft($actor, $data, $operationKey);
        }, 3);
    }

    public function disbursePosRefund(User $actor, PaymentRefund $refund, PosReturnContext $context): TreasuryOperation
    {
        return DB::transaction(function () use ($actor, $refund, $context): TreasuryOperation {
            $this->lockRegistry();
            $refund = PaymentRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            $data = ['type' => 'cash_withdrawal', 'account_id' => (int) $refund->treasury_account_id,
                'amount' => $refund->amount, 'currency' => 'EGP', 'effective_date' => $refund->refund_date->format('Y-m-d'),
                'source_type' => 'external_other', 'source_reference' => 'customer-refund:'.$refund->uuid,
                'reason' => 'Customer refund '.$refund->refund_number.': '.$refund->reason];
            $operation = $this->draft($actor, $data, $refund->idempotency_key, returnContext: $context, refund: $refund);

            return $this->post($actor, $operation, returnContext: $context, refund: $refund);
        }, 3);
    }

    /** Explicit opt-in only. No historical import, POS adoption, or vendor payment posting. */
    public function createPaymentDraft(User $actor, TreasuryAccount $account, Payment $payment, string $operationKey, string $effectiveDate, string $reason, ?PosContext $posContext = null): TreasuryOperation
    {
        return DB::transaction(function () use ($actor, $account, $payment, $operationKey, $effectiveDate, $reason, $posContext): TreasuryOperation {
            $this->lockRegistry();
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->isSettlementReceipt() && (! CustomerPayments::isPosting() || (int) $payment->treasury_account_id !== (int) $account->id)) {
                $this->invalid('payment', __('treasury.validation.customer_receipts_workflow'));
            }
            $evidence = PostedPaymentReference::fromPayment($payment);
            $this->validatePayment($actor, $payment, $account->id, $evidence->amount, $evidence->currency, $posContext);

            return $this->draft($actor, [
                'type' => $payment->direction === 'in' ? 'payment_receipt' : 'payment_disbursement',
                'account_id' => $account->id, 'amount' => $evidence->amount, 'currency' => $evidence->currency,
                'effective_date' => $effectiveDate, 'reason' => $reason,
                'source_type' => 'payment', 'source_reference' => $evidence->uuid, 'payment_id' => $payment->id,
            ], $operationKey, $posContext);
        }, 3);
    }

    /** Synchronous Purchasing orchestration; no generic Payment or historical adoption. */
    public function disburseVendorPayment(User $actor, VendorPayment $payment): TreasuryOperation
    {
        abort_unless(VendorPaymentService::isWriting((int) $payment->id), 403);

        return DB::transaction(function () use ($actor, $payment): TreasuryOperation {
            $this->lockRegistry();
            $payment = VendorPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status !== 'posted' || $payment->voided_at !== null || $payment->treasury_account_id === null
                || $payment->idempotency_key === null || $payment->payload_fingerprint === null) {
                $this->invalid('payment', __('treasury.validation.vendor_payment_not_postable'));
            }
            app(VendorPaymentAccess::class)->operation($actor, PurchasingPermissions::PAYMENTS_POST, (int) $payment->location_id);
            app(VendorPaymentTreasury::class)->validateSource($actor, (int) $payment->treasury_account_id, (int) $payment->payment_method_id, $payment->external_reference, posting: true);
            $operation = $this->draft($actor, [
                'type' => 'payment_disbursement', 'account_id' => (int) $payment->treasury_account_id,
                'amount' => $payment->amount, 'currency' => $payment->currency,
                'effective_date' => $payment->payment_date->format('Y-m-d'), 'reason' => 'Vendor payment '.$payment->payment_number,
                'source_type' => 'vendor_payment', 'source_reference' => $payment->uuid, 'vendor_payment_id' => (int) $payment->id,
            ], $payment->idempotency_key);

            return $this->post($actor, $operation);
        }, 3);
    }

    private function validateVendorPayment(User $actor, TreasuryOperation $operation): VendorPayment
    {
        $payment = VendorPayment::whereKey($operation->vendor_payment_id)->lockForUpdate()->firstOrFail();
        app(VendorPaymentAccess::class)->operation($actor, PurchasingPermissions::PAYMENTS_POST, (int) $payment->location_id);
        app(VendorPaymentTreasury::class)->validateSource($actor, (int) $payment->treasury_account_id, (int) $payment->payment_method_id, $payment->external_reference, posting: true);
        if ($payment->status !== 'posted' || $payment->voided_at !== null || $operation->source_type !== 'vendor_payment'
            || $operation->source_reference !== $payment->uuid || $operation->type !== 'payment_disbursement'
            || $operation->amount !== $payment->amount || $operation->currency !== $payment->currency
            || (int) $operation->account_id !== (int) $payment->treasury_account_id || $operation->payment_id !== null) {
            $this->invalid('payment', __('treasury.validation.vendor_evidence_changed'));
        }

        return $payment;
    }

    /** @param array{account_id?: int|string, destination_account_id?: int|string} $shiftSelections */
    public function post(User $actor, TreasuryOperation $operation, array $shiftSelections = [], ?PosContext $posContext = null, ?PosReturnContext $returnContext = null, ?PaymentRefund $refund = null): TreasuryOperation
    {
        return DB::transaction(function () use ($actor, $operation, $shiftSelections, $posContext, $returnContext, $refund): TreasuryOperation {
            $this->lockRegistry();
            $operation = TreasuryOperation::whereKey($operation->id)->lockForUpdate()->firstOrFail();
            if ($posContext !== null) {
                abort_unless($operation->payment_id !== null && $operation->type === 'payment_receipt'
                    && $operation->source_type === 'payment' && $operation->destination_account_id === null
                    && $operation->reversal_of_id === null && $operation->vendor_payment_id === null, 403);
            }
            $vendorPayment = null;
            if ($operation->vendor_payment_id !== null) {
                $vendorPayment = $this->validateVendorPayment($actor, $operation);
            }
            if ($operation->reversal_of_id !== null && TreasuryOperation::whereKey($operation->reversal_of_id)->whereNotNull('vendor_payment_id')->exists()
                && ! VendorPaymentTreasury::isRecovering()) {
                $this->invalid('reversal', __('treasury.validation.vendor_recovery_workflow'));
            }
            $payload = $this->payload($operation);
            $this->match($operation->payload_fingerprint, $this->fingerprint($payload, (int) $operation->created_by));
            if ($operation->payment_id !== null) {
                $payment = Payment::whereKey($operation->payment_id)->lockForUpdate()->firstOrFail();
                $this->validatePayment($actor, $payment, (int) $operation->account_id, $operation->amount, $operation->currency, $posContext);
                if ($operation->source_reference !== $payment->uuid
                    || $operation->type !== ($payment->direction === 'in' ? 'payment_receipt' : 'payment_disbursement')) {
                    $this->invalid('payment', __('treasury.validation.payment_identity_changed'));
                }
            }
            $accounts = $this->accounts($payload);
            $managedPosCashMovement = $this->isManagedPosCashMovement($actor, $payload, $operation->idempotency_key, $accounts);
            $managedPosRefund = $this->isManagedPosRefund($actor, $payload, $operation->idempotency_key, $accounts, $returnContext, $refund);
            if (! $managedPosCashMovement && ! $managedPosRefund) {
                $this->authorizeAccounts($actor, TreasuryPermissions::POST, $accounts, $posContext);
            }
            if ($operation->destination_account_id !== null) {
                $this->authorizeAccounts($actor, TreasuryPermissions::TRANSFER, $accounts, $posContext);
            }
            if ($operation->type === 'reversal') {
                $this->authorizeAccounts($actor, TreasuryPermissions::REVERSE, $accounts, $posContext);
            }
            if ($operation->status === 'posted') {
                return $operation;
            }
            if ($operation->status !== 'draft' || $operation->cancelled_at !== null || $operation->entries()->exists()) {
                $this->invalid('operation', __('treasury.validation.draft_not_postable'));
            }
            if ($operation->reversal_of_id !== null) {
                $this->assertNotPosCashMovement((int) $operation->reversal_of_id);
            }
            $this->validateAccountTypes($payload, $accounts);
            $entries = $this->plannedEntries($operation);
            $cashEffects = $this->assertShiftAwarePosting($operation, $accounts, $entries, $shiftSelections);
            foreach ($entries as $entry) {
                $balance = $this->ledgerBalance($entry['account_id'], true);
                $next = $entry['direction'] === 'in' ? $balance->plus($operation->amount) : $balance->minus($operation->amount);
                if ($next->isNegative()) {
                    $account = $accounts->find($entry['account_id']);
                    $this->invalid(
                        'balance',
                        in_array($account->type, ['branch_cashbox', 'central_cashbox', 'location_cashbox'], true)
                            ? __('treasury.validation.insufficient_cash_balance')
                            : __('treasury.validation.insufficient_available_balance'),
                    );
                }
                if ($next->isGreaterThanOrEqualTo('10000000000000000')) {
                    $this->invalid('balance', __('treasury.validation.balance_limit'));
                }
                if ($operation->type === 'opening_balance'
                    && TreasuryEntry::where('account_id', $entry['account_id'])->lockForUpdate()->first() !== null) {
                    $this->invalid('opening_balance', __('treasury.validation.opening_balance_order'));
                }
            }
            $this->write(function () use ($operation, $entries, $accounts, $actor): void {
                foreach ($entries as $entry) {
                    $account = $accounts->find($entry['account_id']);
                    TreasuryEntry::create($entry + [
                        'operation_id' => $operation->id, 'amount' => $operation->amount, 'currency' => $operation->currency,
                        'ownership' => $account->ownership, 'location_id' => $account->location_id,
                    ]);
                }
                $operation->fill(['status' => 'posted', 'posted_by' => $actor->id, 'posted_at' => now()])->save();
            });
            if ($cashEffects['vendor_session'] !== null && $vendorPayment !== null) {
                app(PosCashMovementService::class)->recordVendorPaymentCashOut($actor, $cashEffects['vendor_session'], $vendorPayment, $operation);
            }
            foreach ($cashEffects['movements'] as $cashEffect) {
                app(PosCashMovementService::class)->recordTreasuryOperationCashEffect(
                    $actor,
                    $cashEffect['session'],
                    $operation,
                    $cashEffect['direction'],
                );
            }
            $this->audit($actor, $operation, 'treasury_operation_posted');

            return $operation->refresh();
        }, 3);
    }

    /** Cancellation preserves the unposted draft and its source identity; it never returns money. */
    public function cancel(User $actor, TreasuryOperation $operation, string $operationKey, string $reason): TreasuryOperation
    {
        return DB::transaction(function () use ($actor, $operation, $operationKey, $reason): TreasuryOperation {
            $this->lockRegistry();
            $operation = TreasuryOperation::whereKey($operation->id)->lockForUpdate()->firstOrFail();
            $accounts = $this->accounts($this->payload($operation));
            $this->authorizeAccounts($actor, TreasuryPermissions::CREATE, $accounts);
            $this->validateKey($operationKey);
            $reason = trim($reason);
            Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:16000']])->validate();
            $fingerprint = $this->fingerprints->make('treasury', 'cancel', ['operation_id' => $operation->id, 'reason' => $reason, 'actor_id' => $actor->id]);
            if ($operation->cancelled_at !== null) {
                if ($operation->cancellation_key !== $operationKey) {
                    $this->invalid('operation', __('treasury.validation.draft_already_cancelled'));
                }
                $this->match($operation->cancellation_fingerprint, $fingerprint);

                return $operation;
            }
            if ($operation->status !== 'draft' || $operation->entries()->exists()
                || $operation->type === 'opening_balance' || $operation->vendor_payment_id !== null || $operation->payment_id !== null || $operation->reversal_of_id !== null) {
                $this->invalid('operation', __('treasury.validation.standalone_draft_only'));
            }
            $this->match($operation->payload_fingerprint, $this->fingerprint($this->payload($operation), (int) $operation->created_by));
            $this->write(fn (): bool => $operation->fill(['cancelled_at' => now(), 'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason, 'cancellation_key' => $operationKey, 'cancellation_fingerprint' => $fingerprint])->save());
            $this->audit($actor, $operation, 'treasury_draft_cancelled');

            return $operation->refresh();
        }, 3);
    }

    /** @param array{account_id?: int|string, destination_account_id?: int|string} $shiftSelections */
    public function reverse(
        User $actor,
        TreasuryOperation $operation,
        string $operationKey,
        string $reason,
        array $shiftSelections = [],
    ): TreasuryOperation {
        return DB::transaction(function () use ($actor, $operation, $operationKey, $reason, $shiftSelections): TreasuryOperation {
            $this->lockRegistry();
            $original = TreasuryOperation::whereKey($operation->id)->lockForUpdate()->firstOrFail();
            $this->assertNotPosCashMovement((int) $original->id);
            if (app(CustomerAccess::class)->ready()
                && (($original->payment_id !== null && Payment::whereKey($original->payment_id)->where(fn ($query) => $query->whereNotNull('customer_id')->orWhereNotNull('treasury_account_id'))->exists())
                || (PaymentRefund::where('treasury_operation_id', $original->id)->exists() && ! CustomerRefunds::isRecovering()))) {
                $this->invalid('reversal', __('treasury.validation.customer_reversal_workflow'));
            }
            if ($original->vendor_payment_id !== null && ! VendorPaymentTreasury::isRecovering()) {
                $this->invalid('reversal', __('treasury.validation.vendor_recovery_workflow'));
            }
            if ($original->status !== 'posted' || $original->reversal_of_id !== null) {
                $this->invalid('reversal', __('treasury.validation.original_posted_only'));
            }
            $accounts = $this->accounts($this->payload($original));
            $this->authorizeAccounts($actor, TreasuryPermissions::REVERSE, $accounts);
            $this->validateKey($operationKey);
            $reason = trim($reason);
            Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:16000']])->validate();
            $existing = TreasuryOperation::where('idempotency_key', $operationKey)->lockForUpdate()->first();
            if ($existing !== null) {
                $expected = $this->payload($existing);
                $expected['reason'] = $reason;
                $expected['reversal_of_id'] = (int) $original->id;
                $expected['source_reference'] = $original->uuid;
                $this->match($existing->payload_fingerprint, $this->fingerprint($expected, (int) $actor->id));
                if ($existing->type !== 'reversal') {
                    $this->invalid('idempotency_key', __('treasury.validation.idempotency_key_conflict'));
                }

                return $this->post($actor, $existing, $shiftSelections);
            }
            if (TreasuryOperation::where('reversal_of_id', $original->id)->lockForUpdate()->first() !== null) {
                $this->invalid('reversal', __('treasury.validation.reversal_already_exists'));
            }
            $data = [
                'type' => 'reversal', 'account_id' => (int) $original->account_id,
                'destination_account_id' => $original->destination_account_id === null ? null : (int) $original->destination_account_id,
                'amount' => $original->amount, 'currency' => $original->currency, 'effective_date' => now()->format('Y-m-d'),
                'source_type' => 'treasury_reversal', 'source_reference' => $original->uuid, 'reason' => $reason,
                'reversal_of_id' => (int) $original->id, 'payment_id' => null, 'opening_account_id' => null,
            ];
            $reversal = $this->insert($actor, $data, $operationKey);

            return $this->post($actor, $reversal, $shiftSelections);
        }, 3);
    }

    public function balance(User $actor, TreasuryAccount $account): string
    {
        $account = TreasuryAccount::findOrFail($account->id);
        $this->access->operation($actor, TreasuryPermissions::BALANCES, $account->location_id);

        return (string) $this->ledgerBalance((int) $account->id, false);
    }

    public function balanceForDisplay(User $actor, TreasuryAccount $account): string
    {
        $this->access->operation($actor, TreasuryPermissions::BALANCES, $account->location_id);

        return (string) $this->ledgerBalance((int) $account->id, false);
    }

    /**
     * @return array{source_shift_id?: array<int, string>, destination_shift_id?: array<int, string>}
     */
    public function shiftSelectionOptions(User $actor, TreasuryOperation $operation, bool $reversal = false): array
    {
        $permission = $reversal ? TreasuryPermissions::REVERSE : TreasuryPermissions::POST;
        $accountIds = array_values(array_unique(array_filter([
            (int) $operation->account_id,
            $operation->destination_account_id === null ? null : (int) $operation->destination_account_id,
        ])));
        $accounts = TreasuryAccount::query()->whereIn('id', $accountIds)->get()->keyBy('id');
        foreach ($accounts as $account) {
            $this->access->operation($actor, $permission, $account->location_id);
        }

        $drawerAccountIds = $accounts->filter(fn (TreasuryAccount $account): bool => in_array(
            $account->type,
            ['branch_cashbox', 'central_cashbox', 'location_cashbox'],
            true,
        ))->modelKeys();
        if ($drawerAccountIds === []) {
            return [];
        }

        $sessions = PosSession::query()
            ->with('openedBy:id,name')
            ->whereIn('cash_treasury_account_id', $drawerAccountIds)
            ->whereIn('status', ['open', 'closing'])
            ->orderBy('id')
            ->get()
            ->groupBy('cash_treasury_account_id');

        $options = [];
        foreach ([
            'source_shift_id' => (int) $operation->account_id,
            'destination_shift_id' => $operation->destination_account_id === null ? null : (int) $operation->destination_account_id,
        ] as $field => $accountId) {
            if ($accountId === null || ! $accounts->has($accountId)) {
                continue;
            }

            $accountSessions = $sessions->get($accountId, collect());
            if ($accountSessions->count() < 2 || $accountSessions->contains(
                fn (PosSession $session): bool => $session->status !== 'open'
                    || $session->closing_started_at !== null
                    || $session->closed_at !== null,
            )) {
                continue;
            }

            $options[$field] = $accountSessions->mapWithKeys(fn (PosSession $session): array => [
                (int) $session->id => __('treasury.shift_option', [
                    'shift' => $session->session_number,
                    'cashier' => $session->openedBy?->name ?? '—',
                ]),
            ])->all();
        }

        return $options;
    }

    public function history(User $actor, TreasuryAccount $account): Collection
    {
        $account = TreasuryAccount::findOrFail($account->id);
        $this->access->authorize($actor, TreasuryPermissions::VIEW, $account->location_id);

        return TreasuryEntry::where('account_id', $account->id)->with('operation')->orderBy('id')->get();
    }

    /** @param array<string, mixed> $data */
    private function draft(User $actor, array $data, string $key, ?PosContext $posContext = null, ?PosReturnContext $returnContext = null, ?PaymentRefund $refund = null): TreasuryOperation
    {
        $this->validateKey($key);
        $data = array_replace(['destination_account_id' => null, 'currency' => 'EGP', 'source_type' => null,
            'source_reference' => null, 'payment_id' => null, 'opening_account_id' => null, 'reversal_of_id' => null, 'vendor_payment_id' => null], $data);
        if (is_string($data['source_reference'])) {
            $data['source_reference'] = trim($data['source_reference']) ?: null;
        }
        Validator::make($data, [
            'account_id' => ['required', 'integer'], 'destination_account_id' => ['nullable', 'integer', 'different:account_id'],
            'effective_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:16000'], 'currency' => ['required', 'string'],
        ])->validate();
        foreach (['account_id', 'destination_account_id', 'payment_id', 'vendor_payment_id'] as $field) {
            $data[$field] = $data[$field] === null ? null : (int) $data[$field];
        }
        $data['amount'] = $this->money->normalize($data['amount'] ?? null, $data['currency']);
        $data['reason'] = trim($data['reason']);
        if ($data['reason'] === '') {
            $this->invalid('reason', __('treasury.validation.business_reason_required'));
        }
        if ($data['type'] === 'opening_balance') {
            $data['opening_account_id'] = $data['account_id'];
            $data['source_type'] = 'opening_balance';
            $data['source_reference'] = (string) $data['account_id'];
        } elseif ($data['type'] === 'transfer') {
            $data['source_type'] = 'internal_transfer';
            $data['source_reference'] = $key;
        } elseif ($data['payment_id'] === null && $data['vendor_payment_id'] === null) {
            Validator::make($data, [
                'source_type' => ['required', Rule::in(['external_capital', 'external_expense', 'external_other'])],
                'source_reference' => ['nullable', 'string', 'max:191'],
            ])->validate();
        }
        $accounts = $this->accounts($data);
        if ($posContext !== null) {
            abort_unless($data['type'] === 'payment_receipt' && $data['source_type'] === 'payment'
                && $data['payment_id'] !== null && $data['vendor_payment_id'] === null
                && $data['destination_account_id'] === null && $data['reversal_of_id'] === null, 403);
        }
        if (! $this->isManagedPosCashMovement($actor, $data, $key, $accounts)
            && ! $this->isManagedPosRefund($actor, $data, $key, $accounts, $returnContext, $refund)) {
            $this->authorizeAccounts($actor, TreasuryPermissions::CREATE, $accounts, $posContext);
        }
        if ($data['type'] === 'transfer') {
            $this->authorizeAccounts($actor, TreasuryPermissions::TRANSFER, $accounts, $posContext);
        }
        $this->validateAccountTypes($data, $accounts);
        $hash = $this->fingerprint($data, (int) $actor->id);
        $existing = TreasuryOperation::where('idempotency_key', $key)->lockForUpdate()->first();
        if ($existing !== null) {
            $this->match($existing->payload_fingerprint, $hash);

            return $existing;
        }
        if (($data['source_reference'] !== null && TreasuryOperation::where('source_type', $data['source_type'])
            ->where('source_reference', $data['source_reference'])->lockForUpdate()->first() !== null)
            || ($data['payment_id'] !== null && TreasuryOperation::where('payment_id', $data['payment_id'])->lockForUpdate()->first() !== null)) {
            $this->invalid('source_reference', __('treasury.validation.duplicate_source'));
        }

        return $this->insert($actor, $data, $key);
    }

    /** @param array<string, mixed> $data */
    private function insert(User $actor, array $data, string $key): TreasuryOperation
    {
        $operation = $this->write(fn (): TreasuryOperation => TreasuryOperation::create($data + [
            'idempotency_key' => $key, 'payload_fingerprint' => $this->fingerprint($data, (int) $actor->id),
            'status' => 'draft', 'created_by' => $actor->id,
        ]));
        $this->audit($actor, $operation, 'treasury_draft_created');

        return $operation;
    }

    /** @param array<string, mixed> $data */
    private function accounts(array $data): Collection
    {
        $ids = array_values(array_filter([$data['account_id'], $data['destination_account_id'] ?? null]));
        $ids = array_unique($ids);
        sort($ids, SORT_NUMERIC);
        $accounts = new Collection;
        foreach ($ids as $id) {
            $account = TreasuryAccount::whereKey($id)->lockForUpdate()->first();
            if ($account === null || ! $account->is_active || $account->currency !== $data['currency']) {
                $this->invalid('account', __('treasury.validation.account_selection'));
            }
            $accounts->push($account);
        }

        return $accounts;
    }

    private function authorizeAccounts(User $actor, string $permission, Collection $accounts, ?PosContext $posContext = null): void
    {
        foreach ($accounts as $account) {
            $this->access->operation($actor, $permission, $account->location_id, $posContext);
        }
    }

    private function isManagedPosCashMovement(User $actor, array $data, string $key, Collection $accounts): bool
    {
        $movement = PosCashMovement::query()->where('idempotency_key', $key)->with('posSession')->first();
        if ($movement === null || ! PosCashMovementService::isPosting((int) $movement->id)) {
            return false;
        }

        $session = $movement->posSession;

        return $session !== null
            && (int) $movement->created_by === (int) $actor->id
            && (int) $movement->pos_session_id === (int) $session->id
            && $movement->amount === $data['amount']
            && $movement->direction === ($data['type'] === 'cash_deposit' ? 'in' : 'out')
            && $data['type'] === ($movement->direction === 'in' ? 'cash_deposit' : 'cash_withdrawal')
            && $data['source_type'] === 'external_other'
            && $data['source_reference'] === 'pos-cash-movement:'.$movement->uuid
            && (int) $data['account_id'] === (int) $session->cash_treasury_account_id
            && ($data['destination_account_id'] ?? null) === null
            && $accounts->count() === 1
            && (int) $accounts->first()->id === (int) $session->cash_treasury_account_id;
    }

    private function isManagedPosRefund(User $actor, array $data, string $key, Collection $accounts, ?PosReturnContext $context, ?PaymentRefund $refund): bool
    {
        if ($context === null || $refund === null) {
            return false;
        }
        $refund = PaymentRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
        $payment = Payment::whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
        abort_unless(CustomerRefunds::isPostingPosRefund((int) $refund->id)
            && CustomerRefunds::isProcessingPosReturn($context, $actor, $payment), 403);
        $posRefund = $context->validateRefund($actor, $payment, $refund->creditNote, $refund->amount, $key, PaymentMethod::find($refund->payment_method_id));
        abort_unless(app(ModuleAccess::class)->isActive('treasury')
            && app(ModuleAccess::class)->isPermissionMappedToModule('treasury', TreasuryPermissions::CREATE)
            && app(ModuleAccess::class)->isPermissionMappedToModule('treasury', TreasuryPermissions::POST)
            && $refund->status === 'draft' && (int) $refund->created_by === (int) $actor->id
            && $refund->idempotency_key === $key && PaymentMethod::find($refund->payment_method_id)?->type === 'cash'
            && (int) $refund->pos_transaction_id === $posRefund->transactionId
            && (int) $refund->pos_session_id === $posRefund->sourceSessionId
            && (int) ($refund->execution_pos_session_id ?? $refund->pos_session_id) === $posRefund->sessionId
            && $posRefund->treasuryAccountId !== null && (int) $refund->treasury_account_id === $posRefund->treasuryAccountId
            && $data['type'] === 'cash_withdrawal' && $data['currency'] === 'EGP' && $data['amount'] === $refund->amount
            && $data['effective_date'] === $refund->refund_date->format('Y-m-d')
            && $data['reason'] === 'Customer refund '.$refund->refund_number.': '.$refund->reason
            && (int) $data['account_id'] === $posRefund->treasuryAccountId && ($data['destination_account_id'] ?? null) === null
            && ($data['payment_id'] ?? null) === null && ($data['vendor_payment_id'] ?? null) === null
            && ($data['reversal_of_id'] ?? null) === null && ($data['opening_account_id'] ?? null) === null && $data['source_type'] === 'external_other'
            && $data['source_reference'] === 'customer-refund:'.$refund->uuid && $accounts->count() === 1, 403);

        return true;
    }

    /** @param array<string, mixed> $data */
    private function validateAccountTypes(array $data, Collection $accounts): void
    {
        $accountType = $accounts->find($data['account_id'])->type;
        $bankLike = in_array($accountType, ['bank', 'provider_settlement'], true);
        $cashbox = in_array($accountType, ['branch_cashbox', 'central_cashbox', 'location_cashbox'], true);
        if (($data['type'] === 'transfer') !== ($data['destination_account_id'] !== null) && $data['type'] !== 'reversal') {
            $this->invalid('destination_account_id', __('treasury.validation.transfer_destination_only'));
        }
        if ((str_starts_with($data['type'], 'bank_') && ! $bankLike)
            || (str_starts_with($data['type'], 'cash_') && ! $cashbox)) {
            $this->invalid('type', __('treasury.validation.movement_type_mismatch'));
        }
    }

    /** @return list<array{account_id: int, direction: string}> */
    private function plannedEntries(TreasuryOperation $operation): array
    {
        if ($operation->type === 'reversal') {
            $original = TreasuryOperation::whereKey($operation->reversal_of_id)->lockForUpdate()->firstOrFail();
            if ($original->status !== 'posted' || $original->reversal_of_id !== null) {
                $this->invalid('reversal', __('treasury.validation.invalid_original_movement'));
            }

            return $original->entries()->orderBy('account_id')->lockForUpdate()->get()->map(fn (TreasuryEntry $entry): array => [
                'account_id' => (int) $entry->account_id, 'direction' => $entry->direction === 'in' ? 'out' : 'in',
            ])->all();
        }
        if ($operation->type === 'transfer') {
            return [
                ['account_id' => (int) $operation->account_id, 'direction' => 'out'],
                ['account_id' => (int) $operation->destination_account_id, 'direction' => 'in'],
            ];
        }

        return [['account_id' => (int) $operation->account_id,
            'direction' => in_array($operation->type, ['cash_withdrawal', 'bank_withdrawal', 'payment_disbursement'], true) ? 'out' : 'in']];
    }

    /** A locking read sees latest committed entries even inside a repeatable-read outer transaction. */
    private function ledgerBalance(int $accountId, bool $locking): BigDecimal
    {
        $query = DB::table('treasury_entries')
            ->join('treasury_operations', 'treasury_operations.id', '=', 'treasury_entries.operation_id')
            ->where('treasury_entries.account_id', $accountId)->where('treasury_operations.status', 'posted')
            ->select('treasury_entries.amount', 'treasury_entries.direction')->orderBy('treasury_entries.id');
        if ($locking) {
            $query->lockForUpdate();
        }
        $balance = BigDecimal::of('0.0000');
        foreach ($query->get() as $entry) {
            $balance = $entry->direction === 'in' ? $balance->plus($entry->amount) : $balance->minus($entry->amount);
        }

        return $balance;
    }

    private function assertNotPosCashMovement(int $operationId): void
    {
        $operation = TreasuryOperation::query()->whereKey($operationId)
            ->select(['id', 'vendor_payment_id', 'source_type', 'source_reference'])->firstOrFail();
        $isPosOwnedMovement = $operation->vendor_payment_id === null
            && $operation->source_type === 'external_other'
            && is_string($operation->source_reference)
            && str_starts_with($operation->source_reference, 'pos-cash-movement:')
            && PosCashMovement::query()->where('treasury_operation_id', $operationId)->exists();
        if ($isPosOwnedMovement) {
            $this->invalid('reversal', __('pos.validation.cash_movement_reversal_forbidden'));
        }
    }

    /**
     * @param  Collection<int, TreasuryAccount>  $accounts
     * @param  list<array{account_id: int, direction: string}>  $entries
     * @param  array{account_id?: int|string, destination_account_id?: int|string}  $shiftSelections
     * @return array{vendor_session: ?PosSession, movements: list<array{session: PosSession, direction: string}>}
     */
    private function assertShiftAwarePosting(
        TreasuryOperation $operation,
        Collection $accounts,
        array $entries,
        array $shiftSelections,
    ): array {
        Validator::make([
            'account_id' => $shiftSelections['account_id'] ?? null,
            'destination_account_id' => $shiftSelections['destination_account_id'] ?? null,
        ], [
            'account_id' => ['nullable', 'integer', 'min:1'],
            'destination_account_id' => ['nullable', 'integer', 'min:1'],
        ])->validate();
        if (array_diff(array_keys($shiftSelections), ['account_id', 'destination_account_id']) !== []) {
            $this->invalid('account', __('treasury.validation.shift_selection_invalid'));
        }

        $latePayment = $operation->payment_id === null ? null : Payment::findOrFail($operation->payment_id);
        if (CustomerPayments::isPosting() && $latePayment?->pos_session_id !== null
            && PosCheckoutService::isPostingLate((int) $latePayment->pos_session_id)
            && $operation->destination_account_id === null && $operation->reversal_of_id === null) {
            return ['vendor_session' => null, 'movements' => []];
        }

        $sessions = PosSession::query()
            ->whereIn('cash_treasury_account_id', $accounts->modelKeys())
            ->whereIn('status', ['open', 'closing'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('cash_treasury_account_id');

        if ($operation->vendor_payment_id !== null) {
            $accountSessions = $sessions->get((int) $operation->account_id, collect());
            if ($accountSessions->isEmpty()) {
                if (array_filter($shiftSelections) !== []) {
                    $this->invalid('account', __('treasury.validation.shift_selection_invalid'));
                }

                return ['vendor_session' => null, 'movements' => []];
            }
            if ($accountSessions->contains(fn (PosSession $session): bool => $session->status !== 'open'
                || $session->closing_started_at !== null || $session->closed_at !== null)) {
                $this->invalid('account', __('vendor_payments.drawer_closing'));
            }
            $session = $this->selectShift(
                $accountSessions,
                $shiftSelections['account_id'] ?? null,
                'account_id',
            );
            if ($operation->type !== 'payment_disbursement' || $operation->destination_account_id !== null
                || $operation->reversal_of_id !== null) {
                $this->invalid('account', __('vendor_payments.drawer_closing'));
            }

            return ['vendor_session' => $session, 'movements' => []];
        }

        $movements = [];
        $usedSelectionFields = [];
        foreach ($entries as $entry) {
            $accountId = (int) $entry['account_id'];
            $account = $accounts->find($accountId);
            if (! in_array($account->type, ['branch_cashbox', 'location_cashbox'], true)) {
                continue;
            }

            $accountSessions = $sessions->get($accountId, collect());
            if ($accountSessions->isEmpty()) {
                continue;
            }
            if ($accountSessions->contains(fn (PosSession $session): bool => $session->status !== 'open'
                || $session->closing_started_at !== null || $session->closed_at !== null)) {
                $this->invalid('account', __('treasury.validation.drawer_closing'));
            }

            if ($this->isManagedPosShiftPosting($operation, $accountSessions)) {
                continue;
            }

            if (in_array($operation->type, ['cash_deposit', 'cash_withdrawal'], true)) {
                $this->invalid('account', __('pos.validation.drawer_requires_shift_workflow'));
            }

            if (! in_array($operation->type, [
                'cash_deposit', 'cash_withdrawal', 'payment_receipt', 'payment_disbursement', 'transfer', 'reversal',
            ], true)) {
                $this->invalid('account', __('pos.validation.drawer_requires_shift_workflow'));
            }

            $field = $accountId === (int) $operation->account_id ? 'account_id' : 'destination_account_id';
            $usedSelectionFields[] = $field;
            $session = $this->selectShift($accountSessions, $shiftSelections[$field] ?? null, $field);
            if ((int) $session->cash_treasury_account_id !== $accountId
                || (int) $session->location_id !== (int) $account->location_id) {
                $this->invalid('account', __('treasury.validation.shift_selection_invalid'));
            }
            $movements[] = ['session' => $session, 'direction' => $entry['direction']];
        }

        foreach (array_unique(array_keys($shiftSelections)) as $field) {
            if (! in_array($field, ['account_id', 'destination_account_id'], true)
                || ! in_array($field, $usedSelectionFields, true)) {
                $this->invalid('account', __('treasury.validation.shift_selection_invalid'));
            }
        }

        return ['vendor_session' => null, 'movements' => $movements];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, PosSession>  $sessions
     */
    private function selectShift(\Illuminate\Support\Collection $sessions, int|string|null $selectedId, string $field): PosSession
    {
        if ($sessions->count() > 1 && $selectedId === null) {
            $this->invalid($field, __('treasury.validation.shift_selection_required'));
        }
        if ($selectedId !== null) {
            $session = $sessions->first(fn (PosSession $session): bool => (int) $session->id === (int) $selectedId);
            if ($session === null) {
                $this->invalid($field, __('treasury.validation.shift_selection_invalid'));
            }

            return $session;
        }

        return $sessions->first();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, PosSession>  $sessions
     */
    private function isManagedPosShiftPosting(TreasuryOperation $operation, \Illuminate\Support\Collection $sessions): bool
    {
        foreach ($sessions as $session) {
            if ($operation->destination_account_id === null && $operation->reversal_of_id === null
                && (int) $operation->account_id === (int) $session->cash_treasury_account_id) {
                $payment = $operation->payment_id === null ? null : Payment::findOrFail($operation->payment_id);
                if (CustomerPayments::isPosting() && $payment !== null
                    && (int) $payment->pos_session_id === (int) $session->id) {
                    return true;
                }

                $refund = PaymentRefund::query()
                    ->whereRaw('COALESCE(execution_pos_session_id, pos_session_id) = ?', [$session->id])
                    ->where('treasury_account_id', $session->cash_treasury_account_id)
                    ->where('idempotency_key', $operation->idempotency_key)
                    ->where('amount', $operation->amount)
                    ->where('created_by', $operation->created_by)
                    ->where('status', 'draft')
                    ->first();
                if ($refund !== null && CustomerRefunds::isPostingPosRefund((int) $refund->id)
                    && $operation->payment_id === null && $operation->type === 'cash_withdrawal'
                    && $operation->currency === 'EGP' && $operation->source_type === 'external_other'
                    && $operation->source_reference === 'customer-refund:'.$refund->uuid) {
                    return true;
                }

                $movement = PosCashMovement::query()
                    ->where('pos_session_id', $session->id)
                    ->where('idempotency_key', $operation->idempotency_key)
                    ->where('amount', $operation->amount)
                    ->where('created_by', $operation->created_by)
                    ->first();
                if ($movement !== null && PosCashMovementService::isPosting((int) $movement->id)
                    && $operation->source_type === 'external_other'
                    && $operation->source_reference === 'pos-cash-movement:'.$movement->uuid
                    && $operation->type === ($movement->direction === 'in' ? 'cash_deposit' : 'cash_withdrawal')) {
                    return true;
                }
            }
        }

        return false;
    }

    private function validatePayment(User $actor, Payment $payment, int $accountId, string $amount, string $currency, ?PosContext $posContext = null): void
    {
        $reference = PostedPaymentReference::fromPayment($payment);
        app(PaymentsAccess::class)->authorize($actor, PaymentsPermissions::VIEW, $reference->locationId, $posContext);
        $account = TreasuryAccount::findOrFail($accountId);
        if ($payment->pos_session_id !== null || $payment->pos_transaction_id !== null) {
            if (! CustomerPayments::isPosting()) {
                $this->invalid('payment', __('treasury.validation.payment_workflow_required'));
            }
            if ($posContext !== null) {
                abort_unless((int) $payment->pos_session_id === $posContext->sessionId
                    && (int) $payment->pos_transaction_id === $posContext->transactionId
                    && (int) $payment->location_id === $posContext->locationId, 403);
                $posContext->validate($actor);
            }
            app(PosAccess::class)->payment($actor, $payment);
        }
        if ($reference->reversalOfId !== null
            || Payment::where('reversal_of_id', $payment->id)->lockForUpdate()->first() !== null
            || $account->location_id !== $reference->locationId || $account->currency !== $currency
            || $reference->currency !== $currency || $reference->amount !== $amount) {
            $this->invalid('payment', __('treasury.validation.payment_must_be_original'));
        }
    }

    /** @return array<string, mixed> */
    private function payload(TreasuryOperation $operation): array
    {
        $data = $operation->only(self::FIELDS);
        foreach (['account_id', 'destination_account_id', 'payment_id', 'opening_account_id', 'reversal_of_id', 'vendor_payment_id'] as $field) {
            $data[$field] = $data[$field] === null ? null : (int) $data[$field];
        }
        $data['effective_date'] = $operation->effective_date->format('Y-m-d');

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function fingerprint(array $data, int $actorId): string
    {
        if (($data['vendor_payment_id'] ?? null) === null) {
            unset($data['vendor_payment_id']);
        }

        return $this->fingerprints->make('treasury', 'operation', $data + ['actor_id' => $actorId]);
    }

    private function match(string $stored, string $expected): void
    {
        if (! hash_equals($stored, $expected)) {
            $this->invalid('idempotency_key', __('treasury.validation.conflicting_retry'));
        }
    }

    private function validateKey(string $key): void
    {
        Validator::make(['operation_key' => $key], ['operation_key' => ['required', 'uuid']])->validate();
    }

    private function lockRegistry(): void
    {
        ModuleRegistryLock::acquire();
        abort_unless(Module::where('code', 'access_management')->exists(), 403);
    }

    private function write(Closure $callback): mixed
    {
        self::$writing++;
        try {
            return $callback();
        } finally {
            self::$writing--;
        }
    }

    private function audit(User $actor, TreasuryOperation $operation, string $event): void
    {
        app(AuditLogger::class)->record($event, metadata: [
            'treasury_operation_id' => $operation->id, 'account_id' => $operation->account_id,
            'destination_account_id' => $operation->destination_account_id, 'reversal_of_id' => $operation->reversal_of_id,
        ], actor: $actor);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}

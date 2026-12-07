<?php

namespace App\Modules\POS\Services;

use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\AuditLogger;
use App\Modules\AccessManagement\Services\ModuleRegistryLock;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentMoney;
use App\Modules\POS\Models\PosCashMovement;
use App\Modules\POS\Models\PosDevice;
use App\Modules\POS\Models\PosSession;
use App\Modules\Purchasing\Models\VendorPayment;
use App\Modules\Treasury\Models\TreasuryAccount;
use App\Modules\Treasury\Models\TreasuryEntry;
use App\Modules\Treasury\Models\TreasuryOperation;
use App\Modules\Treasury\Services\TreasuryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosCashMovementService
{
    /** @var array<int, true> */
    private static array $posting = [];

    public static function isPosting(int $movementId): bool
    {
        return isset(self::$posting[$movementId]);
    }

    public function recordTreasuryOperationCashEffect(
        User $actor,
        PosSession $session,
        TreasuryOperation $operation,
        string $direction,
    ): PosCashMovement {
        $entry = TreasuryEntry::query()
            ->where('operation_id', $operation->id)
            ->where('account_id', $session->cash_treasury_account_id)
            ->lockForUpdate()
            ->first();
        $accountId = (int) $session->cash_treasury_account_id;
        $account = TreasuryAccount::query()->whereKey($accountId)->lockForUpdate()->firstOrFail();
        $device = PosDevice::query()->whereKey($session->pos_device_id)->lockForUpdate()->firstOrFail();
        $branchIsActive = Location::query()
            ->whereKey($session->location_id)
            ->where('type', 'branch')
            ->where('is_active', true)
            ->exists();
        $payment = in_array($operation->type, ['payment_receipt', 'payment_disbursement'], true)
            && $operation->payment_id !== null
            ? Payment::query()->whereKey($operation->payment_id)->lockForUpdate()->first()
            : null;
        $paymentMatches = $payment !== null
            && $payment->status === 'posted'
            && $payment->origin_module === 'payments'
            && $payment->uuid === $operation->source_reference
            && (int) $payment->treasury_account_id === $accountId
            && $payment->amount === $operation->amount
            && $payment->currency === $operation->currency
            && $payment->direction === $direction
            && ($operation->type !== 'payment_receipt' || $payment->isSettlementReceipt());
        $isCashLeg = match ($operation->type) {
            'cash_deposit' => $direction === 'in' && (int) $operation->account_id === $accountId
                && $operation->destination_account_id === null,
            'cash_withdrawal' => $direction === 'out' && (int) $operation->account_id === $accountId
                && $operation->destination_account_id === null,
            'payment_receipt' => $paymentMatches && $direction === 'in'
                && $operation->source_type === 'payment' && (int) $operation->account_id === $accountId
                && $operation->destination_account_id === null,
            'payment_disbursement' => $paymentMatches && $direction === 'out'
                && $operation->source_type === 'payment' && (int) $operation->account_id === $accountId
                && $operation->destination_account_id === null,
            'transfer' => ($direction === 'out' && (int) $operation->account_id === $accountId)
                || ($direction === 'in' && (int) $operation->destination_account_id === $accountId),
            'reversal' => $operation->reversal_of_id !== null
                && $operation->source_type === 'treasury_reversal'
                && ((int) $operation->account_id === $accountId
                    || ($operation->destination_account_id !== null && (int) $operation->destination_account_id === $accountId)),
            default => false,
        };
        if ($entry === null || ! $isCashLeg || ! in_array($direction, ['in', 'out'], true) || $operation->status !== 'posted'
            || $operation->currency !== 'EGP' || $entry->direction !== $direction
            || $entry->amount !== $operation->amount || $session->status !== 'open'
            || $session->closing_started_at !== null || $session->closed_at !== null
            || (int) $entry->account_id !== $accountId || ! $account->is_active
            || $account->currency !== 'EGP' || $account->ownership !== 'location'
            || ! in_array($account->type, ['branch_cashbox', 'location_cashbox'], true)
            || (int) $session->location_id !== (int) $account->location_id
            || (int) $device->location_id !== (int) $session->location_id
            || ! $device->is_active || $device->revoked_at !== null || ! $branchIsActive) {
            $this->invalid('cash_movement', __('treasury.validation.cash_movement_evidence_mismatch'));
        }

        $fingerprint = hash('sha256', json_encode([
            'session_id' => (int) $session->id,
            'treasury_operation_id' => (int) $operation->id,
            'account_id' => $accountId,
            'direction' => $direction,
            'amount' => $operation->amount,
            'actor_id' => (int) $actor->id,
        ], JSON_THROW_ON_ERROR));
        $existing = PosCashMovement::query()
            ->where('treasury_operation_id', $operation->id)
            ->where('pos_session_id', $session->id)
            ->lockForUpdate()
            ->first();
        if ($existing !== null) {
            if (! hash_equals((string) $existing->payload_fingerprint, $fingerprint)
                || $existing->movement_type !== ($direction === 'in' ? 'cash_in' : 'cash_out')
                || $existing->direction !== $direction || $existing->amount !== $operation->amount) {
                $this->invalid('cash_movement', __('treasury.validation.cash_movement_duplicate'));
            }

            return $existing;
        }

        $linkedMovements = PosCashMovement::query()
            ->where('treasury_operation_id', $operation->id)
            ->lockForUpdate()
            ->get();
        foreach ($linkedMovements as $linkedMovement) {
            $linkedSession = PosSession::query()->whereKey($linkedMovement->pos_session_id)
                ->lockForUpdate()->firstOrFail();
            $counterpartAccountId = $accountId === (int) $operation->account_id
                ? (int) $operation->destination_account_id
                : (int) $operation->account_id;
            $isTwoLegTransfer = $operation->type === 'transfer'
                || ($operation->type === 'reversal' && $operation->destination_account_id !== null);
            if ((int) $linkedSession->cash_treasury_account_id !== $counterpartAccountId
                || ! $isTwoLegTransfer
                || $linkedMovement->direction === $direction
                || $linkedMovement->amount !== $operation->amount) {
                $this->invalid('cash_movement', __('treasury.validation.cash_movement_duplicate'));
            }
        }

        $movement = PosCashMovement::create([
            'reference_number' => 'TRS-'.$operation->id.'-'.$session->id,
            'payload_fingerprint' => $fingerprint,
            'treasury_operation_id' => $operation->id,
            'pos_session_id' => $session->id,
            'movement_type' => $direction === 'in' ? 'cash_in' : 'cash_out',
            'direction' => $direction,
            'amount' => $operation->amount,
            'reason' => __('treasury.pos_cash_movement_reason', ['reference' => $operation->code ?? $operation->uuid]),
            'created_by' => $actor->id,
            'occurred_at' => $operation->posted_at,
        ]);

        app(AuditLogger::class)->record('pos_cash_movement_posted', metadata: [
            'pos_cash_movement_id' => $movement->id,
            'pos_session_id' => $session->id,
            'treasury_operation_id' => $operation->id,
            'movement_type' => $movement->movement_type,
            'direction' => $direction,
            'amount' => $operation->amount,
            'source' => 'treasury',
        ], actor: $actor);

        return $movement;
    }

    public function recordVendorPaymentCashOut(
        User $actor,
        PosSession $session,
        VendorPayment $payment,
        TreasuryOperation $operation,
    ): PosCashMovement {
        if ($session->status !== 'open' || $session->closing_started_at !== null || $session->closed_at !== null
            || (int) $session->cash_treasury_account_id !== (int) $payment->treasury_account_id
            || $payment->status !== 'posted' || $payment->voided_at !== null
            || $operation->status !== 'posted' || $operation->type !== 'payment_disbursement'
            || (int) $operation->vendor_payment_id !== (int) $payment->id
            || (int) $operation->account_id !== (int) $session->cash_treasury_account_id
            || $operation->amount !== $payment->amount || $operation->currency !== $payment->currency
            || $operation->source_type !== 'vendor_payment' || $operation->source_reference !== $payment->uuid
            || $payment->idempotency_key === null || (int) $operation->created_by !== (int) $actor->id
            || (int) $payment->posted_by !== (int) $actor->id) {
            $this->invalid('payment', __('vendor_payments.cash_movement_evidence_mismatch'));
        }

        $fingerprint = hash('sha256', json_encode([
            'session_id' => (int) $session->id,
            'vendor_payment_id' => (int) $payment->id,
            'treasury_operation_id' => (int) $operation->id,
            'amount' => $payment->amount,
            'actor_id' => (int) $actor->id,
        ], JSON_THROW_ON_ERROR));

        $existing = PosCashMovement::query()
            ->where('treasury_operation_id', $operation->id)
            ->lockForUpdate()
            ->first();
        if ($existing === null) {
            $existing = PosCashMovement::query()
                ->where('idempotency_key', $payment->idempotency_key)
                ->lockForUpdate()
                ->first();
        }
        if ($existing !== null) {
            if (! hash_equals((string) $existing->payload_fingerprint, $fingerprint)
                || (int) $existing->pos_session_id !== (int) $session->id
                || (int) $existing->treasury_operation_id !== (int) $operation->id
                || $existing->movement_type !== 'cash_out' || $existing->direction !== 'out'
                || $existing->amount !== $payment->amount) {
                $this->invalid('payment', __('vendor_payments.cash_movement_evidence_mismatch'));
            }

            return $existing;
        }

        return PosCashMovement::create([
            'reference_number' => $payment->payment_number,
            'idempotency_key' => $payment->idempotency_key,
            'payload_fingerprint' => $fingerprint,
            'treasury_operation_id' => $operation->id,
            'pos_session_id' => $session->id,
            'movement_type' => 'cash_out',
            'direction' => 'out',
            'amount' => $payment->amount,
            'reason' => __('vendor_payments.cash_movement_reason', ['number' => $payment->payment_number]),
            'created_by' => $actor->id,
            'occurred_at' => $operation->posted_at,
        ]);
    }

    public function post(
        User $actor,
        int $sessionId,
        string $movementType,
        mixed $amount,
        string $reason,
        string $idempotencyKey,
    ): PosCashMovement {
        Validator::make([
            'movement_type' => $movementType,
            'idempotency_key' => $idempotencyKey,
            'reason' => trim($reason),
        ], [
            'movement_type' => ['required', Rule::in(['cash_in', 'cash_out', 'cash_drop'])],
            'idempotency_key' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:191'],
        ])->validate();
        $reason = trim($reason);
        $amount = app(PaymentMoney::class)->normalize($amount, 'EGP');
        $direction = $movementType === 'cash_in' ? 'in' : 'out';
        $fingerprint = hash('sha256', json_encode([
            'session_id' => $sessionId,
            'movement_type' => $movementType,
            'direction' => $direction,
            'amount' => $amount,
            'reason' => $reason,
            'actor_id' => (int) $actor->id,
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $sessionId, $movementType, $amount, $reason, $idempotencyKey, $direction, $fingerprint): PosCashMovement {
            ModuleRegistryLock::acquire();
            $initial = PosSession::query()->select(['id', 'location_id'])->whereKey($sessionId)->firstOrFail();
            app(PosAccess::class)->authorize($actor, PosPermissions::CASH_MOVEMENTS, (int) $initial->location_id);
            $session = PosSession::whereKey($sessionId)->lockForUpdate()->firstOrFail();
            $device = PosDevice::whereKey($session->pos_device_id)->lockForUpdate()->firstOrFail();
            $existing = PosCashMovement::where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if (! hash_equals((string) $existing->payload_fingerprint, $fingerprint)) {
                    $this->invalid('idempotency_key', __('pos.validation.cash_movement_key_conflict'));
                }
                $operation = TreasuryOperation::whereKey($existing->treasury_operation_id)->first();
                if ($operation === null || $operation->status !== 'posted') {
                    $this->invalid('cash_movement', __('pos.validation.cash_movement_treasury_evidence_missing'));
                }

                return $existing;
            }

            if ($session->status !== 'open' || $session->closed_at !== null
                || (int) $session->location_id !== (int) $device->location_id
                || $session->cash_treasury_account_id === null) {
                $this->invalid('session', __('pos.validation.cash_movement_requires_open_shift'));
            }
            if ((int) $actor->id !== (int) $session->opened_by
                && ! $actor->can(PosPermissions::SHIFTS_APPROVE)) {
                $this->invalid('session', __('pos.validation.cash_movement_authorization'));
            }
            if (! $device->is_active || $device->revoked_at !== null) {
                $this->invalid('device', __('pos.validation.cash_movement_active_device'));
            }
            $branch = Location::whereKey($session->location_id)->where('type', 'branch')->where('is_active', true)->exists();
            if (! $branch) {
                $this->invalid('session', __('pos.validation.cash_movement_active_branch'));
            }

            $account = TreasuryAccount::whereKey($session->cash_treasury_account_id)->lockForUpdate()->firstOrFail();
            if (! $account->is_active || (int) $account->location_id !== (int) $session->location_id
                || $account->ownership !== 'location' || $account->currency !== 'EGP'
                || ! in_array($account->type, ['branch_cashbox', 'location_cashbox'], true)) {
                $this->invalid('cash_treasury_account_id', __('pos.validation.cash_movement_drawer_unavailable'));
            }

            $movement = PosCashMovement::create([
                'reference_number' => 'POS-CASH-'.strtoupper(str_replace('-', '', (string) Str::uuid7())),
                'idempotency_key' => $idempotencyKey,
                'payload_fingerprint' => $fingerprint,
                'pos_session_id' => $session->id,
                'movement_type' => $movementType,
                'direction' => $direction,
                'amount' => $amount,
                'reason' => $reason,
                'created_by' => $actor->id,
                'occurred_at' => now(),
            ]);
            $treasury = app(TreasuryService::class);
            self::$posting[(int) $movement->id] = true;
            try {
                $operation = $treasury->createDraft($actor, [
                    'type' => $direction === 'in' ? 'cash_deposit' : 'cash_withdrawal',
                    'account_id' => (int) $account->id,
                    'amount' => $amount,
                    'currency' => 'EGP',
                    'effective_date' => now()->toDateString(),
                    'source_type' => 'external_other',
                    'source_reference' => 'pos-cash-movement:'.$movement->uuid,
                    'reason' => 'POS '.$movementType.': '.$reason,
                ], $idempotencyKey);
                $operation = $treasury->post($actor, $operation);
            } finally {
                unset(self::$posting[(int) $movement->id]);
            }
            $movement->fill(['treasury_operation_id' => $operation->id])->save();

            app(AuditLogger::class)->record('pos_cash_movement_posted', metadata: [
                'pos_cash_movement_id' => $movement->id,
                'pos_session_id' => $session->id,
                'treasury_operation_id' => $operation->id,
                'movement_type' => $movementType,
                'direction' => $direction,
                'amount' => $amount,
            ], actor: $actor);

            return $movement;
        }, 3);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}

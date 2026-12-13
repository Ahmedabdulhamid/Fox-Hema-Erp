<?php

namespace App\Modules\Payments\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\POS\Data\PosContext;
use App\Modules\POS\Data\PosReturnContext;
use App\Modules\Treasury\Models\TreasuryAccount;
use App\Modules\Treasury\Models\TreasuryOperation;
use App\Modules\Treasury\Services\TreasuryAccess;
use App\Modules\Treasury\Services\TreasuryPermissions;
use Illuminate\Database\Eloquent\Builder;
use Ramsey\Uuid\Uuid;

class CustomerTreasury
{
    private const METHOD_TYPES = ['cash', 'card', 'bank_transfer'];

    public function methods(): Builder
    {
        return PaymentMethod::query()->where('is_active', true)->whereIn('type', self::METHOD_TYPES)->orderBy('sort_order')->orderBy('id');
    }

    /** @return list<string> */
    public function compatibleAccountTypes(PaymentMethod $method): array
    {
        return match ($method->type) {
            'cash' => ['branch_cashbox', 'location_cashbox'],
            'bank_transfer' => ['bank'],
            'card' => ['bank', 'provider_settlement'],
            'wallet', 'other' => ['provider_settlement'],
            default => [],
        };
    }

    public function account(User $actor, int $id, int $location, int $methodId, ?string $reference, bool $posting = false, bool $historicalMethod = false, ?PosContext $posContext = null, ?PosReturnContext $returnContext = null, ?Payment $returnPayment = null): TreasuryAccount
    {
        $method = app(PaymentMethods::class)->resolve($methodId, $reference, $historicalMethod);
        $account = TreasuryAccount::whereKey($id)->lockForUpdate()->firstOrFail();
        if ($returnContext === null) {
            app(TreasuryAccess::class)->operation($actor, $posting ? TreasuryPermissions::POST : TreasuryPermissions::CREATE, $account->location_id, $posContext);
        } else {
            abort_unless($returnPayment !== null && CustomerRefunds::isProcessingPosReturn($returnContext, $actor, $returnPayment), 403);
            $credit = $returnContext->validateRefundPayment($actor, $returnPayment);
            $key = (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'fox-hema:pos:return:'.$credit->salesReturn->uuid.':refund');
            $context = $returnContext->validateRefund($actor, $returnPayment, $credit, $credit->total_amount, $key);
            abort_unless($method->type === 'cash' && (int) $context->treasuryAccountId === $id
                && (int) $returnPayment->payment_method_id === $methodId, 403);
        }
        $accountTypes = $this->compatibleAccountTypes($method);
        if (! $account->is_active || $account->currency !== 'EGP' || (int) $account->location_id !== $location
            || $account->ownership !== 'location' || ! in_array($account->type, $accountTypes, true)) {
            app(CustomerAccess::class)->invalid('treasury_account_id', 'Choose an active account in the customer branch matching the payment method.');
        }

        return $account;
    }

    public function receipt(Payment $payment): ?TreasuryOperation
    {
        $operation = TreasuryOperation::where('payment_id', $payment->id)->lockForUpdate()->first();
        if ($payment->treasury_account_id === null
            && $payment->pos_session_id !== null
            && $payment->pos_transaction_id !== null
            && $payment->paymentMethod?->type !== 'cash'
            && $operation === null) {
            return null;
        }
        if ($operation === null || $operation->status !== 'posted' || $operation->type !== 'payment_receipt' ||
        (int) $operation->account_id !== (int) $payment->treasury_account_id || $operation->amount !== $payment->amount ||
        $operation->currency !== $payment->currency || $operation->reversal()->exists()) {
            app(CustomerAccess::class)->invalid('payment', 'The customer receipt requires intact posted Treasury evidence.');
        }

        return $operation;
    }
}

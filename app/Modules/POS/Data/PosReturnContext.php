<?php

namespace App\Modules\POS\Data;

use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\ModuleAccess;
use App\Modules\AccessManagement\Services\ModuleRegistryLock;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentsPermissions;
use App\Modules\POS\Models\PosDevice;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Services\PosAccess;
use App\Modules\POS\Services\PosInvoiceSearch;
use App\Modules\POS\Services\PosOfflineReturnSources;
use App\Modules\POS\Services\PosPermissions;
use App\Modules\Sales\Models\SalesCreditNote;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesPermissions;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

final readonly class PosReturnContext
{
    private function __construct(private int $sessionId, private int $cashierId, private string $submissionId, private string $payloadHash, private array $data) {}

    public static function forReturn(User $actor, int $sessionId, string $submissionId, array $data): self
    {
        $context = new self($sessionId, (int) $actor->id, strtolower($submissionId), self::hash($data), $data);
        $context->validate($actor, $submissionId, $data);
        if (SalesReturn::where('uuid', strtolower($submissionId))->lockForUpdate()->exists()) {
            self::invalid();
        }

        return $context;
    }

    public function validate(User $actor, string $submissionId, array $data): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('POS return context requires the caller transaction.');
        }
        ModuleRegistryLock::acquire();
        if ((int) $actor->id !== $this->cashierId || strtolower($submissionId) !== $this->submissionId
            || ! hash_equals($this->payloadHash, self::hash($data))
            || array_diff(array_keys($data), ['sales_order_id', 'sales_invoice_id', 'return_date', 'reason', 'notes', 'items']) !== []
            || ! isset($data['items']) || ! is_array($data['items']) || $data['items'] === []) {
            self::invalid();
        }
        $session = $this->validateSession($actor);
        $invoice = app(PosInvoiceSearch::class)->posReturnInvoices($actor, (int) $session->location_id)
            ->whereKey($data['sales_invoice_id'] ?? 0)->lockForUpdate()->first();
        if ($invoice === null || (int) $invoice->sales_order_id !== (int) ($data['sales_order_id'] ?? 0)) {
            self::invalid();
        }
        app(SalesInvoiceService::class)->verifyPosted($invoice);
        $sources = collect(app(PosOfflineReturnSources::class)->forInvoices(collect([$invoice]))[$invoice->id] ?? [])
            ->keyBy('sales_delivery_item_id');
        $seen = [];
        foreach ($data['items'] as $item) {
            if (! is_array($item) || array_diff(array_keys($item), ['sales_delivery_item_id', 'sales_invoice_item_id', 'quantity', 'disposition', 'notes']) !== []) {
                self::invalid();
            }
            $source = $sources->get($item['sales_delivery_item_id'] ?? 0);
            if ($source === null || (int) $source['sales_invoice_item_id'] !== (int) ($item['sales_invoice_item_id'] ?? 0)
                || in_array((int) $item['sales_delivery_item_id'], $seen, true)
                || ! isset($item['quantity']) || ! BigDecimal::of($item['quantity'])->isPositive()
                || BigDecimal::of($source['remaining_quantity'])->isLessThan($item['quantity'])) {
                self::invalid();
            }
            $seen[] = (int) $item['sales_delivery_item_id'];
        }
    }

    private function validateSession(User $actor): PosSession
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('POS return context requires the caller transaction.');
        }
        ModuleRegistryLock::acquire();
        if ((int) $actor->id !== $this->cashierId) {
            self::invalid();
        }
        $session = PosSession::whereKey($this->sessionId)->lockForUpdate()->firstOrFail();
        app(PosAccess::class)->authorize($actor, PosPermissions::RETURNS, (int) $session->location_id);
        $device = PosDevice::whereKey($session->pos_device_id)->lockForUpdate()->firstOrFail();
        if ((int) $session->opened_by !== $this->cashierId || $session->status !== 'open'
            || $session->closing_started_at !== null || $session->closed_at !== null
            || ! $device->is_active || $device->revoked_at !== null || (int) $device->location_id !== (int) $session->location_id) {
            self::invalid();
        }

        return $session;
    }

    public function validateReturn(User $actor, SalesReturn $return): void
    {
        $session = $this->validateSession($actor);
        $modules = app(ModuleAccess::class);
        abort_unless($modules->isActive('sales')
            && $modules->isPermissionMappedToModule('sales', SalesPermissions::RETURNS_VIEW)
            && $modules->isPermissionMappedToModule('sales', SalesPermissions::RETURNS_APPROVE)
            && $modules->isPermissionMappedToModule('sales', SalesPermissions::RETURNS_POST), 403);
        $return = SalesReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
        $invoice = app(PosInvoiceSearch::class)->posReturnInvoices($actor, (int) $session->location_id)
            ->whereKey($this->data['sales_invoice_id'])->lockForUpdate()->first();
        if ($invoice === null || (int) $invoice->sales_order_id !== (int) $this->data['sales_order_id']
            || $return->uuid !== $this->submissionId || (int) $return->created_by !== $this->cashierId
            || (int) $return->location_id !== (int) $session->location_id
            || (int) $return->sales_order_id !== (int) $invoice->sales_order_id || (int) $return->sales_invoice_id !== (int) $invoice->id
            || $return->return_date->toDateString() !== $this->data['return_date']
            || $return->reason !== ($this->data['reason'] ?? null)
            || $return->notes !== ($this->data['notes'] ?? null)) {
            self::invalid();
        }
        app(SalesInvoiceService::class)->verifyPosted($invoice);
        $items = $return->items()->lockForUpdate()->get()->keyBy('sales_delivery_item_id');
        if ($items->count() !== count($this->data['items'])) {
            self::invalid();
        }
        foreach ($this->data['items'] as $input) {
            $item = $items->get($input['sales_delivery_item_id']);
            if ($item === null || (int) $item->sales_invoice_item_id !== (int) $input['sales_invoice_item_id']
                || ! BigDecimal::of($item->quantity)->isEqualTo($input['quantity'])
                || $item->disposition !== $input['disposition'] || $item->notes !== ($input['notes'] ?? null)) {
                self::invalid();
            }
        }
    }

    public function validateCredit(User $actor, SalesReturn $return, int $invoiceId, string $identity, array $items): void
    {
        $this->validateReturn($actor, $return);
        $modules = app(ModuleAccess::class);
        abort_unless($modules->isPermissionMappedToModule('sales', SalesPermissions::CREDITS_VIEW)
            && $modules->isPermissionMappedToModule('sales', SalesPermissions::CREDITS_CREATE)
            && $modules->isPermissionMappedToModule('sales', SalesPermissions::CREDITS_POST), 403);
        $expectedIdentity = (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'fox-hema:pos:return:'.$return->uuid.':credit');
        $allocations = $return->postedAllocations()->where('sales_invoice_id', $invoiceId)->lockForUpdate()->get()->keyBy('id');
        if ($return->status !== 'posted' || $invoiceId !== (int) $return->sales_invoice_id || strtolower($identity) !== $expectedIdentity
            || $allocations->isEmpty() || $allocations->count() !== count($items)) {
            self::invalid();
        }
        $seen = [];
        foreach ($items as $item) {
            $id = (int) ($item['sales_return_posted_allocation_id'] ?? 0);
            $allocation = $allocations->get($id);
            if ($allocation === null || in_array($id, $seen, true) || ! isset($item['quantity'])
                || ! BigDecimal::of($allocation->quantity)->isEqualTo($item['quantity'])) {
                self::invalid();
            }
            $seen[] = $id;
        }
    }

    public function validateRefund(User $actor, Payment $payment, SalesCreditNote $credit, string $amount, string $key, ?PaymentMethod $refundMethod = null): PosRefundContext
    {
        abort_unless((int) auth()->id() === (int) $actor->id, 403);
        $modules = app(ModuleAccess::class);
        abort_unless($modules->isActive('payments')
            && $modules->isPermissionMappedToModule('payments', PaymentsPermissions::VIEW)
            && $modules->isPermissionMappedToModule('payments', PaymentsPermissions::REFUNDS_CREATE)
            && $modules->isPermissionMappedToModule('payments', PaymentsPermissions::REFUNDS_POST)
            && $modules->isPermissionMappedToModule('payments', PaymentsPermissions::ALLOCATIONS_RELEASE)
            && $modules->isPermissionMappedToModule('payments', PaymentsPermissions::ALLOCATE), 403);
        $credit = SalesCreditNote::whereKey($credit->id)->lockForUpdate()->firstOrFail();
        $return = $credit->salesReturn()->lockForUpdate()->firstOrFail();
        $this->validateCredit($actor, $return, (int) $credit->sales_invoice_id, $credit->uuid,
            $credit->items()->orderBy('id')->lockForUpdate()->get()->map(fn ($item): array => [
                'sales_return_posted_allocation_id' => $item->sales_return_posted_allocation_id, 'quantity' => $item->quantity,
            ])->all());
        $fullRefundKey = $this->refundIdempotencyKey();
        $receiptRefundKey = $this->refundIdempotencyKey($payment);
        $methodRefundKey = $refundMethod === null ? null : $this->refundIdempotencyKey($payment, $refundMethod);
        $isFullRefund = $key === $fullRefundKey && BigDecimal::of($amount)->isEqualTo($credit->total_amount);
        $isReceiptRefund = in_array($key, [$receiptRefundKey, $methodRefundKey], true) && BigDecimal::of($amount)->isLessThanOrEqualTo($credit->total_amount);
        if ((! $isFullRefund && ! $isReceiptRefund) || $credit->status !== 'posted' || $credit->cancelled_at !== null
            || ! BigDecimal::of($amount)->isPositive()) {
            self::invalid();
        }

        return PosRefundContext::fromPayment($actor, $payment, $credit, false, $this->sessionId, $refundMethod);
    }

    public function refundIdempotencyKey(?Payment $payment = null, ?PaymentMethod $refundMethod = null): string
    {
        $purpose = $payment === null ? 'refund' : 'refund:payment:'.$payment->id;
        if ($payment !== null && $refundMethod !== null) {
            $purpose .= ':method:'.$refundMethod->id;
        }

        return (string) Uuid::uuid5(
            Uuid::NAMESPACE_URL,
            'fox-hema:pos:return:'.$this->submissionId.':'.$purpose,
        );
    }

    public function validateRefundPayment(User $actor, Payment $payment): SalesCreditNote
    {
        $return = SalesReturn::where('uuid', $this->submissionId)->lockForUpdate()->firstOrFail();
        $creditKey = (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'fox-hema:pos:return:'.$return->uuid.':credit');
        $credit = SalesCreditNote::where('uuid', $creditKey)->lockForUpdate()->firstOrFail();
        $refundKey = $this->refundIdempotencyKey();
        $this->validateRefund($actor, $payment, $credit, $credit->total_amount, $refundKey);

        return $credit;
    }

    private static function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['pos_context' => __('pos.validation.invalid_context')]);
    }
}

<?php

namespace App\Modules\Purchasing\Services;

use App\Filament\ReadModelCache;
use App\Filament\RequestDisplayData;
use App\Modules\AccessManagement\Models\User;
use App\Modules\Purchasing\Models\VendorBill;
use App\Modules\Purchasing\Models\VendorPayment;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

class SupplierFinancialBalances
{
    public function __construct(private readonly VendorPaymentAccess $access, private readonly VendorPaymentService $payments) {}

    /** @return array{paid: string, outstanding: string} */
    public function bill(User $actor, VendorBill $bill): array
    {
        return DB::transaction(function () use ($actor, $bill): array {
            $this->payments->lockRegistry();
            $bill = VendorBill::with('purchaseOrder')->findOrFail($bill->id);
            $order = $bill->purchaseOrder;
            if ($order === null || (int) $order->supplier_id !== (int) $bill->supplier_id) {
                $this->payments->invalid('bill', 'Bill ownership requires explicit reconciliation.');
            }
            $this->access->authorize($actor, PurchasingPermissions::PAYMENTS_VIEW, (int) $order->location_id);

            return $this->billAmounts($bill);
        }, 3);
    }

    /** Read-only rendering; mutations continue to use bill() and allocation services.
     * @return array{paid: string, outstanding: string}
     */
    public function billForDisplay(User $actor, VendorBill $bill): array
    {
        if (! $bill->relationLoaded('purchaseOrder')) {
            $bill = RequestDisplayData::remember('supplier.bill-display-record.'.$bill->id,
                fn (): VendorBill => VendorBill::without('documentNumber')->with(['purchaseOrder' => fn ($query) => $query->without('documentNumber')])->findOrFail($bill->id));
        }
        $order = $bill->purchaseOrder;
        if ($order === null || (int) $order->supplier_id !== (int) $bill->supplier_id) {
            $this->payments->invalid('bill', 'Bill ownership requires explicit reconciliation.');
        }
        $this->access->authorize($actor, PurchasingPermissions::PAYMENTS_VIEW, (int) $order->location_id);

        return RequestDisplayData::remember('supplier.bill-display-amounts.'.$bill->id,
            fn (): array => app(ReadModelCache::class)->remember('purchasing', ['bill-display-amounts', $actor->id, $bill->id, $order->location_id],
                fn (): array => $this->billAmounts($bill), config('read_cache.report_ttl'), $bill->getConnection()));
    }

    /** @return array{allocated: string, unallocated: string} */
    public function payment(User $actor, VendorPayment $payment): array
    {
        return DB::transaction(function () use ($actor, $payment): array {
            $this->payments->lockRegistry();
            $payment = VendorPayment::findOrFail($payment->id);
            $this->payments->managed($payment);
            $this->access->authorize($actor, PurchasingPermissions::PAYMENTS_VIEW, (int) $payment->location_id);

            return $this->paymentAmounts($payment);
        }, 3);
    }

    /**
     * Read-only rendering snapshot. Submissions must use payment() and the allocation services.
     *
     * @return array{allocated: string, unallocated: string}
     */
    public function paymentForDisplay(User $actor, VendorPayment $payment): array
    {
        $this->payments->managed($payment);
        $this->access->authorize($actor, PurchasingPermissions::PAYMENTS_VIEW, (int) $payment->location_id);

        return RequestDisplayData::remember('supplier.payment-display-amounts.'.$payment->id,
            fn (): array => app(ReadModelCache::class)->remember('purchasing', ['payment-display-amounts', $actor->id, $payment->id, $payment->location_id],
                fn (): array => $this->paymentAmounts($payment), config('read_cache.report_ttl'), $payment->getConnection()));
    }

    /**
     * Scope follows document ownership. Unknown legacy ownership fails closed rather than implying a complete balance.
     *
     * @return array{gross_open_invoices: string, unallocated_advances: string, net_supplier_balance: string}
     */
    public function supplier(User $actor, int $supplierId): array
    {
        return DB::transaction(function () use ($actor, $supplierId): array {
            $this->payments->lockRegistry();
            $this->access->authorize($actor, PurchasingPermissions::PAYMENTS_VIEW);
            if (VendorPayment::where('supplier_id', $supplierId)->where('status', 'posted')->whereNull('voided_at')
                ->where(fn ($query) => $query->whereNull('location_id')->orWhereNull('currency')->orWhereNull('payment_method_id')->orWhereNull('idempotency_key')->orWhereNull('payload_fingerprint'))->exists()
                || VendorBill::where('supplier_id', $supplierId)->where('status', 'posted')->whereDoesntHave('purchaseOrder', fn ($query) => $query->where('supplier_id', $supplierId))->exists()) {
                $this->payments->invalid('supplier', __('purchasing.supplier_financial.unreconciled'));
            }
            $open = BigDecimal::zero();
            $advances = BigDecimal::zero();
            $bills = VendorBill::where('supplier_id', $supplierId)->where('status', 'posted')
                ->whereHas('purchaseOrder', fn ($query) => $this->access->scope($query, $actor))
                ->with(['purchaseOrder', 'paymentAllocations' => fn ($query) => $query->whereNull('released_at')->with('vendorPayment')])
                ->get();
            $billCredits = $bills->isEmpty() ? collect() : DB::table('supplier_return_bill_credits')
                ->whereIn('vendor_bill_id', $bills->modelKeys())
                ->selectRaw('vendor_bill_id, SUM(amount) as credited')->groupBy('vendor_bill_id')->pluck('credited', 'vendor_bill_id');
            foreach ($bills as $bill) {
                $paid = BigDecimal::zero();
                foreach ($bill->paymentAllocations as $allocation) {
                    $payment = $allocation->vendorPayment;
                    if ($payment->status === 'posted' && $payment->voided_at === null) {
                        $this->payments->managed($payment);
                        if ((int) $payment->location_id !== (int) $bill->purchaseOrder->location_id || (int) $payment->supplier_id !== (int) $bill->supplier_id) {
                            $this->payments->invalid('allocation', 'Allocation ownership requires reconciliation.');
                        }
                        $paid = $paid->plus($allocation->amount);
                    }
                }
                $credits = BigDecimal::of($billCredits[$bill->id] ?? '0');
                $outstanding = BigDecimal::of($bill->total_amount)->minus($paid)->minus($credits);
                if ($outstanding->isNegative()) {
                    $outstanding = BigDecimal::zero();
                }
                $open = $open->plus($outstanding);
                $excess = $paid->plus($credits)->minus($bill->total_amount);
                if ($excess->isPositive()) {
                    $advances = $advances->plus($excess);
                }
            }
            $payments = $this->access->scope(VendorPayment::query(), $actor)->where('supplier_id', $supplierId)
                ->where('status', 'posted')->whereNull('voided_at')->get();
            $allocatedByPayment = [];
            if ($payments->isNotEmpty()) {
                $paymentsById = $payments->keyBy('id');
                $allocations = DB::table('vendor_payment_allocations')
                    ->leftJoin('vendor_bills as allocation_bills', 'allocation_bills.id', '=', 'vendor_payment_allocations.vendor_bill_id')
                    ->leftJoin('purchase_orders as allocation_orders', 'allocation_orders.id', '=', 'allocation_bills.purchase_order_id')
                    ->whereIn('vendor_payment_allocations.vendor_payment_id', $payments->modelKeys())
                    ->whereNull('vendor_payment_allocations.released_at')
                    ->get([
                        'vendor_payment_allocations.vendor_payment_id',
                        'vendor_payment_allocations.amount',
                        'allocation_bills.status as allocation_bill_status',
                        'allocation_bills.supplier_id as allocation_bill_supplier_id',
                        'allocation_orders.location_id as allocation_order_location_id',
                    ]);
                foreach ($allocations as $allocation) {
                    $payment = $paymentsById->get($allocation->vendor_payment_id);
                    if ($payment === null || $allocation->allocation_bill_status !== 'posted' || $allocation->allocation_order_location_id === null
                        || (int) $allocation->allocation_order_location_id !== (int) $payment->location_id
                        || (int) $allocation->allocation_bill_supplier_id !== (int) $payment->supplier_id) {
                        $this->payments->invalid('allocation', 'Existing allocation evidence requires reconciliation.');
                    }
                    $allocatedByPayment[$payment->id] = ($allocatedByPayment[$payment->id] ?? BigDecimal::zero())->plus($allocation->amount);
                }
            }
            foreach ($payments as $payment) {
                $this->payments->managed($payment);
                $unallocated = BigDecimal::of($payment->amount)->minus($allocatedByPayment[$payment->id] ?? BigDecimal::zero());
                if ($unallocated->isNegative()) {
                    $this->payments->invalid('payment', 'Existing allocations exceed the payment amount.');
                }
                $advances = $advances->plus($unallocated);
            }

            return ['gross_open_invoices' => $this->decimal($open), 'unallocated_advances' => $this->decimal($advances), 'net_supplier_balance' => $this->decimal($open->minus($advances))];
        }, 3);
    }

    /** @return array{paid: string, outstanding: string} */
    private function billAmounts(VendorBill $bill): array
    {
        $paid = BigDecimal::zero();
        if ($bill->status !== 'posted') {
            return ['paid' => '0.0000', 'outstanding' => '0.0000'];
        }
        foreach ($bill->paymentAllocations()->whereNull('released_at')->with('vendorPayment')->get() as $allocation) {
            $payment = $allocation->vendorPayment;
            if ($payment->status === 'posted' && $payment->voided_at === null) {
                $this->payments->managed($payment);
                if ((int) $payment->location_id !== (int) $bill->purchaseOrder->location_id || (int) $payment->supplier_id !== (int) $bill->supplier_id) {
                    $this->payments->invalid('allocation', 'Allocation ownership requires reconciliation.');
                }
                $paid = $paid->plus($allocation->amount);
            }
        }
        $credits = BigDecimal::of(DB::table('supplier_return_bill_credits')->where('vendor_bill_id', $bill->id)->sum('amount'));
        $outstanding = BigDecimal::of($bill->total_amount)->minus($paid)->minus($credits);
        if ($outstanding->isNegative()) {
            $outstanding = BigDecimal::zero();
        }

        return ['paid' => $this->decimal($paid), 'outstanding' => $this->decimal($outstanding)];
    }

    /** @return array{allocated: string, unallocated: string} */
    private function paymentAmounts(VendorPayment $payment): array
    {
        if ($payment->status !== 'posted' || $payment->voided_at !== null) {
            return ['allocated' => '0.0000', 'unallocated' => '0.0000'];
        }
        $allocated = BigDecimal::zero();
        $allocations = $payment->allocations()->whereNull('released_at')
            ->leftJoin('vendor_bills as allocation_bills', 'allocation_bills.id', '=', 'vendor_payment_allocations.vendor_bill_id')
            ->leftJoin('purchase_orders as allocation_orders', 'allocation_orders.id', '=', 'allocation_bills.purchase_order_id')
            ->get([
                'vendor_payment_allocations.*',
                'allocation_bills.status as allocation_bill_status',
                'allocation_bills.supplier_id as allocation_bill_supplier_id',
                'allocation_orders.location_id as allocation_order_location_id',
            ]);
        foreach ($allocations as $allocation) {
            if ($allocation->allocation_bill_status !== 'posted' || $allocation->allocation_order_location_id === null
                || (int) $allocation->allocation_order_location_id !== (int) $payment->location_id
                || (int) $allocation->allocation_bill_supplier_id !== (int) $payment->supplier_id) {
                $this->payments->invalid('allocation', 'Existing allocation evidence requires reconciliation.');
            }
            $allocated = $allocated->plus($allocation->amount);
        }
        $remaining = BigDecimal::of($payment->amount)->minus($allocated);
        if ($remaining->isNegative()) {
            $this->payments->invalid('payment', 'Existing allocations exceed the payment amount.');
        }

        return ['allocated' => $this->decimal($allocated), 'unallocated' => $this->decimal($remaining)];
    }

    private function decimal(BigDecimal $amount): string
    {
        return (string) $amount->toScale(4);
    }
}

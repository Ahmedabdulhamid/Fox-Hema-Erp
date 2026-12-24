<?php

namespace App\Modules\POS\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesAccess;
use App\Modules\Sales\Services\SalesPermissions;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Validator;

class PosInvoiceSearch
{
    /**
     * @param  array{search?: string, from?: ?string, until?: ?string, payment_method_id?: ?int, location_id?: ?int}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function search(User $actor, array $filters, int $page = 1): LengthAwarePaginator
    {
        return $this->searchInvoices($actor, $filters, $page);
    }

    public function searchForPosReturns(User $actor, array $filters, int $page = 1): LengthAwarePaginator
    {
        $locationId = (int) getPermissionsTeamId();
        app(PosAccess::class)->authorize($actor, PosPermissions::RETURNS, $locationId);

        return $this->searchInvoices($actor, $filters, $page, $locationId);
    }

    private function searchInvoices(User $actor, array $filters, int $page, ?int $posLocationId = null): LengthAwarePaginator
    {
        Validator::make($filters + ['page' => $page], [
            'search' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'payment_method_id' => ['nullable', 'integer', 'min:1'],
            'location_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['required', 'integer', 'min:1', 'max:1000000'],
        ])->validate();
        $access = app(SalesAccess::class);
        if ($posLocationId === null) {
            $access->authorize($actor, SalesPermissions::INVOICES_VIEW);
        }

        $query = ($posLocationId === null
            ? $access->scopeInvoices(SalesInvoice::query(), $actor)
            : $this->posReturnInvoices($actor, $posLocationId))
            ->where('sales_invoices.status', 'posted')
            ->with([
                'location:id,name',
                'createdBy:id,name',
                'posTransaction:id,sales_invoice_id,cashier_id,uuid,client_occurred_at',
                'posTransaction.cashier:id,name',
                'paymentAllocations' => fn ($allocations) => $allocations->whereNull('released_at')->select([
                    'id', 'sales_invoice_id', 'payment_id', 'amount',
                ]),
                'paymentAllocations.payment' => fn ($payments) => $payments->where('status', 'posted')->select([
                    'id', 'payment_method_id', 'status', 'amount', 'treasury_account_id',
                    'pos_session_id', 'pos_transaction_id',
                ]),
                'paymentAllocations.payment.paymentMethod:id,name,type,requires_reference',
                'returns' => fn ($returns) => $returns
                    ->whereIn('status', ['draft', 'approved', 'posted'])
                    ->select(['id', 'sales_invoice_id', 'status']),
            ]);

        if (filled($filters['location_id'] ?? null)) {
            $locationId = (int) $filters['location_id'];
            if ($posLocationId === null) {
                $access->authorize($actor, SalesPermissions::INVOICES_VIEW, $locationId);
            } else {
                abort_unless($locationId === $posLocationId, 403);
            }
            $query->where('sales_invoices.location_id', $locationId);
        }
        if (filled($filters['search'] ?? null)) {
            $term = trim((string) $filters['search']);
            $partial = '%'.addcslashes($term, '\\%_').'%';
            $query->where(fn (Builder $invoices) => $invoices
                ->where('sales_invoices.invoice_number', $term)
                ->orWhere('sales_invoices.invoice_number', 'like', $partial)
                ->orWhereHas('posTransaction', fn (Builder $transaction) => $transaction->where('uuid', $term)));
        }
        if (filled($filters['from'] ?? null)) {
            $query->where('sales_invoices.invoice_date', '>=', $filters['from']);
        }
        if (filled($filters['until'] ?? null)) {
            $query->where('sales_invoices.invoice_date', '<=', $filters['until']);
        }
        if (filled($filters['payment_method_id'] ?? null)) {
            $paymentMethodId = (int) $filters['payment_method_id'];
            abort_unless(PaymentMethod::query()->whereKey($paymentMethodId)->exists(), 404);
            $query->whereExists(function ($payments) use ($paymentMethodId): void {
                $payments->selectRaw('1')
                    ->from('payment_allocations')
                    ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
                    ->whereColumn('payment_allocations.sales_invoice_id', 'sales_invoices.id')
                    ->whereNull('payment_allocations.released_at')
                    ->where('payments.status', 'posted')
                    ->where('payments.payment_method_id', $paymentMethodId);
            });
        }

        $paginator = $query->orderByDesc('sales_invoices.invoice_date')
            ->orderByDesc('sales_invoices.id')
            ->paginate(10, ['sales_invoices.*'], 'invoicePage', $page);
        $returnLines = app(PosOfflineReturnSources::class)->forInvoices($paginator->getCollection());

        return $paginator->through(function (SalesInvoice $invoice) use ($returnLines): array {
            $lines = $returnLines[$invoice->id] ?? [];
            $returnStatuses = $invoice->returns->pluck('status');
            $hasPendingReturn = $returnStatuses->contains(fn (string $status): bool => in_array($status, ['draft', 'approved'], true));
            $hasReturnedQuantity = collect($lines)->contains(fn (array $line): bool => BigDecimal::of($line['returned_quantity'])->isPositive());
            $hasRefundableQuantity = collect($lines)->contains(fn (array $line): bool => BigDecimal::of($line['remaining_quantity'])->isPositive());

            return [
                'id' => (int) $invoice->id,
                'uuid' => (string) $invoice->uuid,
                'invoice_number' => (string) $invoice->invoice_number,
                'date' => $invoice->invoice_date?->format('Y-m-d'),
                'date_time' => ($invoice->posTransaction?->client_occurred_at ?? $invoice->created_at)?->format('d/m/Y H:i'),
                'customer_name' => $invoice->customer_name,
                'location_id' => (int) $invoice->location_id,
                'branch' => $invoice->location?->name,
                'cashier' => $invoice->posTransaction?->cashier?->name ?? $invoice->createdBy?->name,
                'pos_transaction_uuid' => $invoice->posTransaction?->uuid,
                'pos_transaction_id' => $invoice->posTransaction?->id === null ? null : (int) $invoice->posTransaction->id,
                'pos_cashier_id' => $invoice->posTransaction?->cashier_id === null ? null : (int) $invoice->posTransaction->cashier_id,
                'payment_methods' => $invoice->paymentAllocations
                    ->map(fn ($allocation): ?string => $allocation->payment?->paymentMethod?->name)
                    ->filter()
                    ->unique()
                    ->values()
                    ->all(),
                'payments' => $invoice->paymentAllocations
                    ->map(fn ($allocation): ?array => $allocation->payment === null ? null : [
                        'id' => (int) $allocation->payment->id,
                        'method_id' => (int) $allocation->payment->payment_method_id,
                        'method' => $allocation->payment->paymentMethod?->name,
                        'type' => $allocation->payment->paymentMethod?->type,
                        'requires_reference' => (bool) $allocation->payment->paymentMethod?->requires_reference,
                        'amount' => (string) $allocation->payment->amount,
                        'treasury_account_id' => $allocation->payment->treasury_account_id === null
                            ? null : (int) $allocation->payment->treasury_account_id,
                        'pos_session_id' => $allocation->payment->pos_session_id === null
                            ? null : (int) $allocation->payment->pos_session_id,
                        'pos_transaction_id' => $allocation->payment->pos_transaction_id === null
                            ? null : (int) $allocation->payment->pos_transaction_id,
                    ])
                    ->filter()
                    ->unique('id')
                    ->values()
                    ->all(),
                'total' => (string) $invoice->total_amount,
                'currency' => (string) $invoice->currency,
                'return_status' => $hasPendingReturn ? 'pending'
                    : ($hasReturnedQuantity ? ($hasRefundableQuantity ? 'partial' : 'full') : 'none'),
                'can_return' => $hasRefundableQuantity,
                'remaining_refundable_amount' => (string) collect($lines)->reduce(
                    fn (BigDecimal $sum, array $line): BigDecimal => $sum->plus($line['refundable_amount']),
                    BigDecimal::zero(),
                )->toScale(4),
                'items' => $lines,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function find(User $actor, int $invoiceId): array
    {
        $invoice = app(SalesAccess::class)->scopeInvoices(SalesInvoice::query(), $actor)
            ->whereKey($invoiceId)
            ->where('status', 'posted')
            ->firstOrFail();
        $result = $this->search($actor, [
            'search' => $invoice->invoice_number,
            'location_id' => (int) $invoice->location_id,
        ]);
        $record = collect($result->items())->firstWhere('id', $invoiceId);
        if ($record === null) {
            throw (new ModelNotFoundException)->setModel(SalesInvoice::class, [$invoiceId]);
        }

        return $record;
    }

    public function findForPosReturns(User $actor, int $invoiceId): array
    {
        $locationId = (int) getPermissionsTeamId();
        app(PosAccess::class)->authorize($actor, PosPermissions::RETURNS, $locationId);
        $invoice = $this->posReturnInvoices($actor, $locationId)->whereKey($invoiceId)->firstOrFail();
        $result = $this->searchForPosReturns($actor, ['search' => $invoice->invoice_number, 'location_id' => $locationId]);
        $record = collect($result->items())->firstWhere('id', $invoiceId);
        if ($record === null) {
            throw (new ModelNotFoundException)->setModel(SalesInvoice::class, [$invoiceId]);
        }

        return $record;
    }

    public function posReturnInvoices(User $actor, int $locationId): Builder
    {
        app(PosAccess::class)->authorize($actor, PosPermissions::RETURNS, $locationId);

        return SalesInvoice::query()->where('sales_invoices.location_id', $locationId)
            ->where('sales_invoices.status', 'posted')->whereNull('sales_invoices.cancelled_at')
            ->whereHas('posTransaction', fn (Builder $query) => $query->where('transaction_type', 'sale')
                ->where('sync_status', 'completed')->where('location_id', $locationId));
    }
}

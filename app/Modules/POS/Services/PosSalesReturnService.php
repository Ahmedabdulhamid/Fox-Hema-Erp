<?php

namespace App\Modules\POS\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\Payments\Services\CustomerRefunds;
use App\Modules\POS\Data\PosReturnContext;
use App\Modules\POS\Models\PosDevice;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Models\PosTransaction;
use App\Modules\POS\Rules\WholeQuantity;
use App\Modules\Sales\Models\SalesCreditNote;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Services\SalesCreditNoteService;
use App\Modules\Sales\Services\SalesDocumentLocks;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Sales\Services\SalesReturnApprovalService;
use App\Modules\Sales\Services\SalesReturnPostingService;
use App\Modules\Sales\Services\SalesReturnQuantityService;
use App\Modules\Sales\Services\SalesReturnService;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class PosSalesReturnService
{
    /**
     * @param array{
     *     sales_invoice_id: int,
     *     items: list<array{sales_delivery_item_id: int, sales_invoice_item_id: int, quantity: int|string, disposition: string, notes?: ?string}>,
     *     reason: string,
     *     refund_payment_method_id?: ?int,
     *     refund_payments?: list<array{payment_method_id: int, amount: string, external_reference?: ?string}>,
     *     external_reference?: ?string
     * } $data
     * @return array<string, mixed>
     */
    public function complete(User $actor, int $sessionId, string $clientTransactionId, array $data): array
    {
        abort_unless(request()->isMethod('POST') && ! request()->routeIs('pos.offline.*'), 409);
        $validated = Validator::make($data + [
            'client_transaction_id' => $clientTransactionId,
            'refund_payment_method_id' => null,
            'payment_id' => null,
        ], [
            'client_transaction_id' => ['required', 'uuid', 'lowercase'],
            'sales_invoice_id' => ['required', 'integer', 'min:1'],
            'refund_payment_method_id' => ['nullable', 'integer', 'min:1'],
            'refund_payments' => ['sometimes', 'array', 'list', 'min:1', 'max:20'],
            'refund_payments.*' => ['required', 'array:payment_method_id,amount,external_reference'],
            'refund_payments.*.payment_method_id' => ['required', 'integer', 'min:1', 'distinct'],
            'refund_payments.*.amount' => ['required'],
            'refund_payments.*.external_reference' => ['nullable', 'string', 'max:191'],
            'payment_id' => ['nullable', 'integer', 'min:1'],
            'external_reference' => ['nullable', 'string', 'max:191'],
            'reason' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:200'],
            'items.*' => ['required', 'array:sales_delivery_item_id,sales_invoice_item_id,quantity,disposition,notes'],
            'items.*.sales_delivery_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.sales_invoice_item_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', new WholeQuantity],
            'items.*.disposition' => ['required', 'in:restock,damaged,scrap'],
            'items.*.notes' => ['nullable', 'string', 'max:5000'],
        ])->validate();
        $clientTransactionId = strtolower($clientTransactionId);
        $validated['items'] = array_map(fn (array $item): array => [
            'sales_delivery_item_id' => (int) $item['sales_delivery_item_id'],
            'sales_invoice_item_id' => (int) $item['sales_invoice_item_id'],
            'quantity' => (string) BigDecimal::of((string) $item['quantity'])->toScale(4),
            'disposition' => $item['disposition'],
            'notes' => $item['notes'] ?? null,
        ], $validated['items']);
        usort($validated['items'], fn (array $left, array $right): int => $left['sales_delivery_item_id'] <=> $right['sales_delivery_item_id']);
        $payloadHash = hash('sha256', json_encode($validated, JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(fn (): array => $this->process($actor, $sessionId, $clientTransactionId, $validated, $payloadHash), 3);
        } catch (QueryException $exception) {
            if (! $this->isUniqueConstraintViolation($exception)) {
                throw $exception;
            }

            return DB::transaction(function () use ($actor, $sessionId, $clientTransactionId, $payloadHash, $exception): array {
                $transaction = PosTransaction::query()
                    ->where('client_transaction_id', $clientTransactionId)
                    ->lockForUpdate()
                    ->first();

                if ($transaction === null) {
                    throw $exception;
                }

                return $this->assertReplay($actor, $sessionId, $transaction, $payloadHash);
            }, 3);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function process(User $actor, int $sessionId, string $clientTransactionId, array $data, string $payloadHash): array
    {
        $existing = PosTransaction::query()->where('client_transaction_id', $clientTransactionId)->lockForUpdate()->first();
        if ($existing !== null) {
            return $this->assertReplay($actor, $sessionId, $existing, $payloadHash);
        }

        $session = PosSession::query()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
        app(PosAccess::class)->authorize($actor, PosPermissions::RETURNS, (int) $session->location_id);
        abort_unless((int) $session->opened_by === (int) $actor->id && $session->status === 'open'
            && $session->closing_started_at === null && $session->closed_at === null, 403);
        $devices = PosDevice::query()->whereKey($session->pos_device_id)->lockForUpdate()->firstOrFail();
        abort_unless($devices->is_active && $devices->revoked_at === null
            && (int) $devices->location_id === (int) $session->location_id, 403);
        $invoices = app(PosInvoiceSearch::class);
        $invoiceReference = $invoices->posReturnInvoices($actor, (int) $session->location_id)
            ->whereKey((int) $data['sales_invoice_id'])
            ->where('status', 'posted')
            ->firstOrFail();
        abort_unless($invoiceReference->sales_order_id !== null, 422);
        $order = SalesOrder::query()->whereKey($invoiceReference->sales_order_id)->lockForUpdate()->firstOrFail();
        app(SalesDocumentLocks::class)->acquire($order);
        $invoice = $invoices->posReturnInvoices($actor, (int) $session->location_id)
            ->whereKey($invoiceReference->id)
            ->where('status', 'posted')
            ->lockForUpdate()
            ->firstOrFail();
        abort_unless((int) $invoice->location_id === (int) $session->location_id, 403);
        app(SalesInvoiceService::class)->verifyPosted($invoice);
        $sourceTransaction = PosTransaction::query()
            ->where('sales_invoice_id', $invoice->id)
            ->where('transaction_type', 'sale')
            ->where('sync_status', 'completed')
            ->where('location_id', $invoice->location_id)
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
        $payments = Payment::query()
            ->where('pos_transaction_id', $sourceTransaction?->id ?? 0)
            ->where('location_id', $invoice->location_id)
            ->where('status', 'posted')
            ->where('direction', 'in')
            ->whereHas('allocations', fn ($query) => $query->where('sales_invoice_id', $invoice->id))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        app(SalesReturnQuantityService::class)->assertAvailable($data['items']);
        $available = collect(app(PosOfflineReturnSources::class)->forInvoices(collect([$invoice]))[$invoice->id] ?? [])
            ->keyBy('sales_delivery_item_id');
        foreach ($data['items'] as $item) {
            $source = $available->get($item['sales_delivery_item_id']);
            abort_unless($source !== null
                && (int) $source['sales_invoice_item_id'] === (int) $item['sales_invoice_item_id']
                && BigDecimal::of($source['remaining_quantity'])->isGreaterThanOrEqualTo($item['quantity']), 422);
        }

        $returnData = [
            'sales_order_id' => (int) $invoice->sales_order_id,
            'sales_invoice_id' => (int) $invoice->id,
            'return_date' => today()->toDateString(),
            'reason' => $data['reason'],
            'items' => $data['items'],
        ];
        $context = PosReturnContext::forReturn($actor, $sessionId, $clientTransactionId, $returnData);
        $return = app(SalesReturnService::class)->create($actor, $returnData, $clientTransactionId, $context);
        $return = app(SalesReturnApprovalService::class)->approve($actor, $return, app(SalesReturnService::class)->revision($return), $context);
        $return = app(SalesReturnPostingService::class)->post($actor, $return, app(SalesReturnService::class)->revision($return), $context);
        $returnStatus = $return->status;

        $credit = $this->createCreditNote($actor, $return, $invoice, $context);
        $refunds = collect();
        if ($return->status === 'posted') {
            if (BigDecimal::of($credit->total_amount)->isPositive()) {
                if ($payments->isEmpty()) {
                    throw ValidationException::withMessages([
                        'payment_id' => __('pos.invoice_search.refund_method_required'),
                    ]);
                }
                $refunds = app(CustomerRefunds::class)->refundPosReturnAcrossReceipts($actor, $credit, $payments, [
                    ...array_intersect_key($data, array_flip(['refund_payments', 'refund_payment_method_id'])),
                    'amount' => $credit->total_amount,
                    'refund_date' => today()->toDateString(),
                    'external_reference' => $data['external_reference'] ?? null,
                    'reason' => $data['reason'],
                ], (int) $session->id, $context);
            }
        }

        $refundNumbers = $refunds->pluck('refund_number')->values()->all();
        $result = [
            'invoice_number' => $invoice->invoice_number,
            'return_uuid' => $return->uuid,
            'return_number' => $return->return_number,
            'return_status' => $returnStatus,
            'credit_note_number' => $credit?->credit_note_number,
            'credit_note_status' => $credit?->status ?? 'not_started',
            'credit_amount' => $credit === null ? null : (string) $credit->total_amount,
            'refund_status' => $refunds->isEmpty() ? 'not_started' : ($refunds->every(fn (PaymentRefund $refund): bool => $refund->status === 'posted') ? 'posted' : 'draft'),
            'refund_number' => $refundNumbers[0] ?? null,
            'refund_numbers' => $refundNumbers,
            'refund_amount' => $refunds->isEmpty() ? null : (string) $refunds->reduce(
                fn (BigDecimal $amount, PaymentRefund $refund): BigDecimal => $amount->plus($refund->amount),
                BigDecimal::of('0.0000'),
            ),
            'inventory_status' => $return->status === 'posted' ? 'posted' : 'not_posted',
        ];
        $transaction = PosTransaction::query()->create([
            'client_transaction_id' => $clientTransactionId,
            'source_pos_transaction_id' => $sourceTransaction?->id,
            'pos_device_id' => $session->pos_device_id,
            'pos_session_id' => $session->id,
            'location_id' => $session->location_id,
            'cashier_id' => $actor->id,
            'sales_return_id' => $return->id,
            'sales_credit_note_id' => $credit?->id,
            'transaction_type' => 'return',
            'sync_status' => 'completed',
            'client_occurred_at' => now(),
            'server_received_at' => now(),
            'processed_at' => now(),
            'payload_hash' => $payloadHash,
            'request_payload' => $data,
            'result_payload' => $result,
            'attempts' => 1,
            'last_attempt_at' => now(),
        ]);

        return [
            'client_transaction_id' => $transaction->client_transaction_id,
            'status' => $transaction->sync_status,
            'transaction_uuid' => $transaction->uuid,
            'result' => $result,
        ];
    }

    private function createCreditNote(User $actor, SalesReturn $return, SalesInvoice $invoice, PosReturnContext $context): SalesCreditNote
    {
        $allocations = $return->postedAllocations()->where('sales_invoice_id', $invoice->id)->orderBy('id')->get();
        if ($allocations->isEmpty()) {
            throw new \LogicException('A posted POS return must contain billed invoice allocations.');
        }
        $noteId = $this->derivedUuid((string) $return->uuid, 'credit');
        $service = app(SalesCreditNoteService::class);
        $note = $service->create($actor, [
            'sales_return_id' => (int) $return->id,
            'sales_invoice_id' => (int) $invoice->id,
            'credit_date' => today()->toDateString(),
            'reason' => $return->reason,
            'items' => $allocations->map(fn ($allocation): array => [
                'sales_return_posted_allocation_id' => (int) $allocation->id,
                'quantity' => (string) $allocation->quantity,
            ])->all(),
        ], $noteId, $context);

        return $service->post($actor, $note, $service->revision($note), $context);
    }

    /**
     * @return array<string, mixed>
     */
    private function assertReplay(User $actor, int $sessionId, PosTransaction $transaction, string $payloadHash): array
    {
        app(PosAccess::class)->authorize($actor, PosPermissions::RETURNS, (int) $transaction->location_id);
        abort_unless($transaction->transaction_type === 'return' && $transaction->sync_status === 'completed'
            && (int) $transaction->pos_session_id === $sessionId
            && (int) $transaction->cashier_id === (int) $actor->id
            && hash_equals((string) $transaction->payload_hash, $payloadHash), 409);

        return [
            'client_transaction_id' => $transaction->client_transaction_id,
            'status' => $transaction->sync_status,
            'transaction_uuid' => $transaction->uuid,
            'result' => $transaction->result_payload,
        ];
    }

    private function derivedUuid(string $identity, string $purpose): string
    {
        return (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'fox-hema:pos:return:'.$identity.':'.$purpose);
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            && (str_contains(strtolower($exception->getMessage()), 'unique')
                || str_contains(strtolower($exception->getMessage()), 'duplicate'));
    }
}

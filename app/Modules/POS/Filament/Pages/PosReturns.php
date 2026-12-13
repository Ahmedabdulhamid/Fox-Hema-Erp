<?php

namespace App\Modules\POS\Filament\Pages;

use App\Modules\AccessManagement\Filament\Pages\Dashboard;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\User;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Services\PosAccess;
use App\Modules\POS\Services\PosInvoiceSearch;
use App\Modules\POS\Services\PosPermissions;
use App\Modules\POS\Services\PosSalesReturnService;
use App\Services\AppearanceSettings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PosReturns extends Page
{
    protected string $view = 'pos.returns';

    protected static ?string $slug = 'pos-returns';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public int $locationId;

    #[Locked]
    public ?int $posSessionId = null;

    /** @var array<string, mixed> */
    #[Locked]
    public array $branding = [];

    #[Url(as: 'q', history: true)]
    public string $invoiceSearch = '';

    #[Url(as: 'from')]
    public ?string $invoiceFrom = null;

    #[Url(as: 'until')]
    public ?string $invoiceUntil = null;

    #[Url(as: 'payment')]
    public ?int $invoicePaymentMethodId = null;

    #[Url(as: 'branch')]
    public ?int $invoiceLocationId = null;

    #[Url(as: 'page')]
    public int $invoiceSearchPage = 1;

    public ?int $selectedInvoiceId = null;

    public ?int $returnInvoiceId = null;

    /** @var array<int, array{selected: bool, quantity: int|string, disposition: string, notes: ?string}> */
    public array $posReturnLines = [];

    public string $posReturnReason = '';

    public ?int $posRefundPaymentId = null;

    public string $posRefundExternalReference = '';

    #[Locked]
    public string $posReturnIdempotencyKey = '';

    public bool $showReturnModal = false;

    /** @var array<string, mixed>|null */
    public ?array $posReturnReceipt = null;

    public static function canAccess(): bool
    {
        $actor = auth()->user();

        $locationId = getPermissionsTeamId();
        if (! $actor instanceof User || $locationId === null) {
            return false;
        }

        try {
            app(PosAccess::class)->authorize($actor, PosPermissions::RETURNS, (int) $locationId);

            return true;
        } catch (AuthorizationException $exception) {
            return false;
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() !== 403) {
                throw $exception;
            }

            return false;
        }
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $locationId = getPermissionsTeamId();
        abort_unless($locationId !== null, 403);
        $this->locationId = (int) $locationId;
        $this->posSessionId = PosSession::query()
            ->where('location_id', $this->locationId)
            ->where('opened_by', auth()->id())
            ->where('status', 'open')
            ->whereNull('closing_started_at')
            ->whereNull('closed_at')
            ->latest('id')
            ->value('id');

        $appearance = app(AppearanceSettings::class);
        $this->branding = [
            ...$appearance->get(),
            'logo_url' => $appearance->logoUrl(),
            'receipt_logo_url' => $appearance->receiptLogoUrl(),
            'business' => $appearance->group('business'),
            'receipt' => $appearance->group('receipt'),
            'pos' => $appearance->group('pos'),
        ];
    }

    public function getTitle(): string
    {
        return __('pos.invoice_search.title');
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function updated(string $property): void
    {
        if ($property === 'posRefundPaymentId') {
            $this->posRefundExternalReference = '';
        }

        if (in_array($property, [
            'invoiceSearch',
            'invoiceFrom',
            'invoiceUntil',
            'invoicePaymentMethodId',
            'invoiceLocationId',
        ], true)) {
            $this->invoiceSearchPage = 1;
            unset($this->invoiceSearchResults);
        }
    }

    public function clearFilters(): void
    {
        $this->invoiceSearch = '';
        $this->invoiceFrom = null;
        $this->invoiceUntil = null;
        $this->invoicePaymentMethodId = null;
        $this->invoiceLocationId = null;
        $this->invoiceSearchPage = 1;
        unset($this->invoiceSearchResults);
    }

    public function previousInvoiceSearchPage(): void
    {
        $this->invoiceSearchPage = max(1, $this->invoiceSearchPage - 1);
        unset($this->invoiceSearchResults);
    }

    public function nextInvoiceSearchPage(): void
    {
        $this->invoiceSearchPage = min($this->invoiceSearchResults->lastPage(), $this->invoiceSearchPage + 1);
        unset($this->invoiceSearchResults);
    }

    public function setInvoiceSearchPage(int $page): void
    {
        $this->invoiceSearchPage = min(max(1, $page), $this->invoiceSearchResults->lastPage());
        unset($this->invoiceSearchResults);
    }

    public function selectInvoice(int $invoiceId): void
    {
        app(PosInvoiceSearch::class)->findForPosReturns($this->actor(), $invoiceId);
        $this->selectedInvoiceId = $invoiceId;
        $this->returnInvoiceId = null;
        $this->posReturnLines = [];
        $this->posReturnReason = '';
        $this->posRefundPaymentId = null;
        $this->posRefundExternalReference = '';
        $this->posReturnIdempotencyKey = '';
        $this->posReturnReceipt = null;
        $this->showReturnModal = false;
        unset($this->selectedInvoice);
    }

    public function openReturnModal(): void
    {
        abort_unless($this->selectedInvoiceId !== null, 409);
        abort_unless($this->currentSession !== null, 409);
        $invoice = app(PosInvoiceSearch::class)->findForPosReturns($this->actor(), $this->selectedInvoiceId);
        app(PosAccess::class)->authorize($this->actor(), PosPermissions::RETURNS, (int) $invoice['location_id']);
        abort_unless($invoice['can_return'] && $invoice['items'] !== [], 422);

        $this->returnInvoiceId = (int) $invoice['id'];
        $this->posReturnLines = collect($invoice['items'])->mapWithKeys(fn (array $line): array => [
            (int) $line['sales_delivery_item_id'] => [
                'selected' => false,
                'quantity' => '1',
                'disposition' => 'restock',
                'notes' => null,
            ],
        ])->all();
        $this->posRefundPaymentId = $this->refundPaymentMethods($invoice)[0]['id'] ?? null;
        $this->posReturnReason = '';
        $this->posReturnIdempotencyKey = (string) Str::uuid7();
        $this->posRefundExternalReference = '';
        $this->posReturnReceipt = null;
        $this->showReturnModal = true;
        unset($this->returnInvoice, $this->returnRefundAmount);
    }

    public function closeReturnModal(): void
    {
        $this->showReturnModal = false;
        $this->returnInvoiceId = null;
        $this->posReturnLines = [];
        $this->posReturnReason = '';
        $this->posRefundPaymentId = null;
        $this->posRefundExternalReference = '';
        $this->posReturnIdempotencyKey = '';
        unset($this->returnInvoice, $this->returnRefundAmount);
    }

    public function submitPosReturn(): void
    {
        try {
            $this->completePosReturn();
        } catch (AuthorizationException) {
            $this->notifyReturnFailure('return_unauthorized');
        } catch (HttpException $exception) {
            $message = match ($exception->getStatusCode()) {
                403 => 'return_unauthorized',
                409 => 'return_context_changed',
                422 => 'return_invalid',
                default => null,
            };

            if ($message === null) {
                throw $exception;
            }

            $this->notifyReturnFailure($message);
        }
    }

    private function completePosReturn(): void
    {
        abort_unless($this->showReturnModal && $this->returnInvoiceId !== null
            && filled($this->posReturnIdempotencyKey), 409);
        abort_unless($this->currentSession !== null, 409);

        $invoice = app(PosInvoiceSearch::class)->findForPosReturns($this->actor(), $this->returnInvoiceId);
        app(PosAccess::class)->authorize($this->actor(), PosPermissions::RETURNS, (int) $invoice['location_id']);
        $items = [];
        foreach ($this->posReturnLines as $deliveryItemId => $line) {
            if (! is_array($line) || ! ($line['selected'] ?? false)) {
                continue;
            }
            $source = collect($invoice['items'])->firstWhere('sales_delivery_item_id', (int) $deliveryItemId);
            abort_unless($source !== null, 403);
            $items[] = [
                'sales_delivery_item_id' => (int) $deliveryItemId,
                'sales_invoice_item_id' => (int) $source['sales_invoice_item_id'],
                'quantity' => $line['quantity'] ?? '1',
                'disposition' => $line['disposition'] ?? 'restock',
                'notes' => $line['notes'] ?? null,
            ];
        }

        $selectedRefundPayment = collect($this->refundPaymentMethods($invoice))->firstWhere('id', $this->posRefundPaymentId);
        $requiresRefundReference = (bool) ($selectedRefundPayment['requires_reference'] ?? false);
        Validator::make([
            'reason' => $this->posReturnReason,
            'items' => $items,
            'refund_payment_method_id' => $this->posRefundPaymentId,
            'external_reference' => $this->posRefundExternalReference,
        ], [
            'reason' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'payment_id' => ['nullable', 'integer', 'min:1'],
            'external_reference' => [$requiresRefundReference ? 'required' : 'nullable', 'string', 'max:191'],
        ])->validate();

        $result = app(PosSalesReturnService::class)->complete(
            $this->actor(),
            (int) $this->currentSession->id,
            $this->posReturnIdempotencyKey,
            [
                'sales_invoice_id' => $this->returnInvoiceId,
                'refund_payment_method_id' => $this->posRefundPaymentId,
                'external_reference' => $this->posRefundExternalReference,
                'reason' => $this->posReturnReason,
                'items' => $items,
            ],
        );
        $this->posReturnReceipt = [
            ...$result['result'],
            'branch' => $this->currentSession->location?->name,
            'branch_address' => $this->currentSession->location?->address,
            'branch_phone' => $this->currentSession->location?->phone,
            'cashier' => $this->actor()->name,
            'date' => now()->format('Y-m-d H:i'),
            'currency' => $invoice['currency'],
            'items' => collect($items)->map(function (array $item) use ($invoice): array {
                $source = collect($invoice['items'])->firstWhere('sales_delivery_item_id', $item['sales_delivery_item_id']);

                return [...$source, ...$item];
            })->all(),
        ];
        $this->showReturnModal = false;
        $this->returnInvoiceId = null;
        $this->posReturnLines = [];
        $this->posReturnReason = '';
        $this->posRefundPaymentId = null;
        $this->posRefundExternalReference = '';
        $this->posReturnIdempotencyKey = '';
        unset($this->invoiceSearchResults, $this->selectedInvoice, $this->returnInvoice, $this->returnRefundAmount);
        Notification::make()
            ->title(__('pos.invoice_search.return_saved'))
            ->body($this->posReturnReceipt['return_number'])
            ->success()
            ->send();
        $this->dispatch('pos-return-stock-updated', branchId: $this->currentSession->location_id);
    }

    private function notifyReturnFailure(string $message): void
    {
        Notification::make()
            ->title(__('pos.invoice_search.return_failed'))
            ->body(__('pos.invoice_search.'.$message))
            ->danger()
            ->send();
    }

    #[Computed]
    public function administrationUrl(): ?string
    {
        $actor = auth()->user();

        return $actor instanceof User && $actor->is_active && ! $actor->must_change_password
            && $actor->hasPanelPermissions() && Dashboard::canAccess() ? Dashboard::getUrl(panel: 'admin') : null;
    }

    #[Computed]
    public function currentSession(): ?PosSession
    {
        if ($this->posSessionId === null) {
            return null;
        }

        return PosSession::query()->with(['location:id,name,address,phone', 'posDevice:id,device_code'])
            ->whereKey($this->posSessionId)
            ->where('location_id', $this->locationId)
            ->where('opened_by', auth()->id())
            ->where('status', 'open')
            ->whereNull('closing_started_at')
            ->whereNull('closed_at')
            ->first();
    }

    #[Computed]
    public function invoiceSearchResults(): LengthAwarePaginator
    {
        return app(PosInvoiceSearch::class)->searchForPosReturns($this->actor(), [
            'search' => $this->invoiceSearch,
            'from' => $this->invoiceFrom,
            'until' => $this->invoiceUntil,
            'payment_method_id' => $this->invoicePaymentMethodId,
            'location_id' => $this->invoiceLocationId,
        ], $this->invoiceSearchPage);
    }

    /** @return array<int, string> */
    #[Computed]
    public function invoiceBranches(): array
    {
        $locationId = (int) getPermissionsTeamId();
        app(PosAccess::class)->authorize($this->actor(), PosPermissions::RETURNS, $locationId);

        return Location::query()->whereKey($locationId)->where('type', 'branch')->where('is_active', true)->pluck('name', 'id')->all();
    }

    /** @return array<int, string> */
    #[Computed]
    public function invoicePaymentMethods(): array
    {
        return PaymentMethod::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<string, mixed>|null */
    #[Computed]
    public function selectedInvoice(): ?array
    {
        return $this->selectedInvoiceId === null
            ? null
            : app(PosInvoiceSearch::class)->findForPosReturns($this->actor(), $this->selectedInvoiceId);
    }

    /** @return array<string, mixed>|null */
    #[Computed]
    public function returnInvoice(): ?array
    {
        if ($this->returnInvoiceId === null) {
            return null;
        }

        $invoice = app(PosInvoiceSearch::class)->findForPosReturns($this->actor(), $this->returnInvoiceId);

        return [...$invoice, 'payments' => $this->eligibleReturnPayments($invoice), 'refund_payment_methods' => $this->refundPaymentMethods($invoice)];
    }

    #[Computed]
    public function returnRefundAmount(): string
    {
        $invoice = $this->returnInvoice;
        if ($invoice === null) {
            return '0.0000';
        }

        $amount = BigDecimal::zero();
        foreach ($invoice['items'] as $line) {
            $deliveryItemId = (int) $line['sales_delivery_item_id'];
            $selection = $this->posReturnLines[$deliveryItemId] ?? [];
            if (! is_array($selection)) {
                continue;
            }
            $quantity = $selection['quantity'] ?? '0';
            if (! ($selection['selected'] ?? false) || ! is_numeric($quantity) || (float) $quantity <= 0) {
                continue;
            }

            $amount = $amount->plus(
                BigDecimal::of($line['refundable_per_unit'])->multipliedBy((string) $quantity),
            );
        }

        return (string) $amount->toScale(4, RoundingMode::HalfUp);
    }

    #[Computed]
    public function selectedRefundPaymentRequiresReference(): bool
    {
        $payment = collect($this->returnInvoice['refund_payment_methods'] ?? [])->firstWhere('id', $this->posRefundPaymentId);

        return (bool) ($payment['requires_reference'] ?? false);
    }

    #[Computed]
    public function selectedReturnLineCount(): int
    {
        return collect($this->posReturnLines)
            ->filter(fn (mixed $line): bool => is_array($line) && (bool) ($line['selected'] ?? false))
            ->count();
    }

    /** @return list<array<string, mixed>> */
    private function eligibleReturnPayments(array $invoice): array
    {
        return collect($invoice['payments'])
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function refundPaymentMethods(array $invoice): array
    {
        return PaymentMethod::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (PaymentMethod $method): array => [
                'id' => (int) $method->id,
                'method' => $method->name,
                'type' => $method->type,
                'requires_reference' => (bool) $method->requires_reference,
            ])->all();
    }

    private function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}

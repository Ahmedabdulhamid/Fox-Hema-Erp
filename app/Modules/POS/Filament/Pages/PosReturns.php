<?php

namespace App\Modules\POS\Filament\Pages;

use App\Models\NumericFormatter;
use App\Modules\AccessManagement\Filament\Pages\Dashboard;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\User;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Rules\WholeQuantity;
use App\Modules\POS\Services\PosAccess;
use App\Modules\POS\Services\PosInvoiceSearch;
use App\Modules\POS\Services\PosPermissions;
use App\Modules\POS\Services\PosSalesReturnService;
use App\Services\AppearanceSettings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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

    /** @var array<int, array{payment_method_id: int|null, amount: string, external_reference: string}> */
    public array $posRefundPayments = [];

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
        unset($this->remainingRefundAmount, $this->allocatedRefundAmount);
        if ($property === 'posRefundPaymentId') {
            $this->posRefundExternalReference = '';
            if (count($this->posRefundPayments) === 1) {
                $index = array_key_first($this->posRefundPayments);
                $this->posRefundPayments[$index]['payment_method_id'] = $this->posRefundPaymentId;
                $this->posRefundPayments[$index]['external_reference'] = '';
            }
        }
        if ($property === 'posRefundExternalReference' && count($this->posRefundPayments) === 1) {
            $this->posRefundPayments[array_key_first($this->posRefundPayments)]['external_reference'] = $this->posRefundExternalReference;
        }
        if (str_starts_with($property, 'posReturnLines.') && count($this->posRefundPayments) === 1) {
            unset($this->returnRefundAmount);
            $this->posRefundPayments[array_key_first($this->posRefundPayments)]['amount'] = NumericFormatter::formatInput($this->returnRefundAmount);
        }
        if (str_starts_with($property, 'posRefundPayments.') && str_ends_with($property, '.payment_method_id')) {
            $index = explode('.', $property)[1];
            $this->posRefundPayments[$index]['external_reference'] = '';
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

    public function returnForm(Schema $schema): Schema
    {
        return $schema->components(fn (): array => $this->returnFormFields());
    }

    /** @return list<Field> */
    private function returnFormFields(): array
    {
        $fields = [Textarea::make('posReturnReason')->key('reason')
            ->label(__('pos.invoice_search.reason'))->placeholder(__('pos.offline.returnReasonPlaceholder'))
            ->required()->maxLength(255)->rows(2)];
        $invoice = $this->returnInvoice;
        foreach ($invoice['items'] ?? [] as $line) {
            $deliveryId = (int) $line['sales_delivery_item_id'];
            $path = 'posReturnLines.'.$deliveryId;
            $selected = (bool) ($this->posReturnLines[$deliveryId]['selected'] ?? false);
            $fields[] = Checkbox::make($path.'.selected')->key('selected-'.$deliveryId)
                ->label(__('pos.invoice_search.select_item').' '.$line['product_name'])->hiddenLabel()
                ->extraInputAttributes(['aria-label' => __('pos.invoice_search.select_item').': '.$line['product_name']])
                ->disabled((float) $line['remaining_quantity'] <= 0)->live();
            $fields[] = TextInput::make($path.'.quantity')->key('quantity-'.$deliveryId)
                ->label(__('pos.invoice_search.quantity'))->hiddenLabel()->numeric()->minValue(1)
                ->maxValue(NumericFormatter::formatInput($line['remaining_quantity']))->step(1)->rules([new WholeQuantity])
                ->extraInputAttributes(['aria-label' => __('pos.invoice_search.quantity').': '.$line['product_name']])
                ->disabled(! $selected)->required($selected)->live(debounce: 250);
            $fields[] = Select::make($path.'.disposition')->key('condition-'.$deliveryId)
                ->label(__('pos.invoice_search.condition'))->hiddenLabel()->options([
                    'restock' => __('returns.restock'), 'damaged' => __('returns.damaged'), 'scrap' => __('returns.scrap'),
                ])->selectablePlaceholder(false)->disabled(! $selected);
        }
        $methods = collect($invoice['refund_payment_methods'] ?? []);
        $requiresRefund = BigDecimal::of($this->returnRefundAmount)->isPositive();
        foreach ($this->posRefundPayments as $index => $payment) {
            $path = 'posRefundPayments.'.$index;
            $requiresReference = (bool) ($methods->firstWhere('id', $payment['payment_method_id'])['requires_reference'] ?? false);
            $fields[] = Select::make($path.'.payment_method_id')->key('method-'.$index)
                ->label(__('pos.invoice_search.refund_method'))->placeholder(__('pos.invoice_search.select_refund_method'))
                ->options($methods->pluck('method', 'id')->all())->required($requiresRefund)->disabled(! $requiresRefund)->live();
            $fields[] = TextInput::make($path.'.amount')->key('amount-'.$index)
                ->label(__('pos.invoice_search.refund_amount'))->numeric()->minValue('0.0001')->step('0.0001')
                ->suffix(__('pos.currency'))->required($requiresRefund)->disabled(! $requiresRefund)->live(debounce: 300);
            $fields[] = TextInput::make($path.'.external_reference')->key('reference-'.$index)
                ->label(__('payments.fields.external_reference'))->maxLength(191)->required($requiresReference && $requiresRefund)
                ->extraInputAttributes(['autocomplete' => 'off', 'dir' => 'ltr'])->visible($requiresReference && $requiresRefund);
        }

        return $fields;
    }

    public function addReturnRefundAction(): Action
    {
        return Action::make('addReturnRefund')->label(__('pos.invoice_search.add_refund_method'))
            ->icon('heroicon-o-plus')->outlined()->color('primary')
            ->disabled(fn (): bool => count($this->posRefundPayments) >= min(20, count($this->returnInvoice['refund_payment_methods'] ?? [])))
            ->action(fn () => $this->addRefundPayment());
    }

    public function removeReturnRefundAction(): Action
    {
        return Action::make('removeReturnRefund')->label(__('pos.invoice_search.remove_refund_method'))
            ->icon('heroicon-o-trash')->iconButton()->color('danger')
            ->disabled(fn (): bool => count($this->posRefundPayments) <= 1)
            ->action(fn (array $arguments) => $this->removeRefundPayment((int) $arguments['index']));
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
        $this->posRefundPayments = [];
        $this->posRefundExternalReference = '';
        $this->posReturnIdempotencyKey = '';
        $this->posReturnReceipt = null;
        $this->showReturnModal = false;
        unset($this->selectedInvoice, $this->returnInvoice, $this->returnRefundAmount, $this->remainingRefundAmount, $this->allocatedRefundAmount, $this->cachedSchemas['returnForm']);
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
        $refundMethods = $this->refundPaymentMethods($invoice);
        $originalMethodId = $invoice['payments'][0]['method_id'] ?? null;
        $this->posRefundPaymentId = collect($refundMethods)->firstWhere('id', $originalMethodId)['id'] ?? $refundMethods[0]['id'] ?? null;
        $this->posRefundPayments = [[
            'payment_method_id' => $this->posRefundPaymentId,
            'amount' => '0',
            'external_reference' => '',
        ]];
        $this->posReturnReason = '';
        $this->posReturnIdempotencyKey = (string) Str::uuid7();
        $this->posRefundExternalReference = '';
        $this->posReturnReceipt = null;
        $this->showReturnModal = true;
        $this->resetValidation();
        unset($this->returnInvoice, $this->returnRefundAmount, $this->remainingRefundAmount, $this->allocatedRefundAmount, $this->cachedSchemas['returnForm']);
    }

    public function closeReturnModal(): void
    {
        $this->showReturnModal = false;
        $this->returnInvoiceId = null;
        $this->posReturnLines = [];
        $this->posReturnReason = '';
        $this->posRefundPaymentId = null;
        $this->posRefundPayments = [];
        $this->posRefundExternalReference = '';
        $this->posReturnIdempotencyKey = '';
        unset($this->returnInvoice, $this->returnRefundAmount, $this->remainingRefundAmount, $this->allocatedRefundAmount, $this->cachedSchemas['returnForm']);
    }

    public function addRefundPayment(): void
    {
        if (! $this->showReturnModal || count($this->posRefundPayments) >= 20) {
            return;
        }
        $method = collect($this->returnInvoice['refund_payment_methods'] ?? [])
            ->first(fn (array $method): bool => ! in_array($method['id'], array_column($this->posRefundPayments, 'payment_method_id')));
        if ($method === null) {
            return;
        }
        $this->posRefundPayments[] = [
            'payment_method_id' => $method['id'],
            'amount' => NumericFormatter::formatInput((string) BigDecimal::max('0', $this->remainingRefundAmount)),
            'external_reference' => '',
        ];
        unset($this->remainingRefundAmount, $this->allocatedRefundAmount, $this->cachedSchemas['returnForm']);
    }

    public function removeRefundPayment(int $index): void
    {
        if (count($this->posRefundPayments) <= 1) {
            return;
        }
        unset($this->posRefundPayments[$index]);
        unset($this->remainingRefundAmount, $this->allocatedRefundAmount, $this->cachedSchemas['returnForm']);
        if (count($this->posRefundPayments) === 1) {
            $this->posRefundPayments[array_key_first($this->posRefundPayments)]['amount'] = NumericFormatter::formatInput($this->returnRefundAmount);
        }
        $this->resetValidation();
    }

    public function submitPosReturn(): void
    {
        $this->resetValidation();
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

        $requiresRefund = BigDecimal::of($this->returnRefundAmount)->isPositive();
        Validator::make([
            'reason' => $this->posReturnReason,
            'items' => $items,
            'posRefundPayments' => $requiresRefund ? $this->posRefundPayments : [],
        ], [
            'reason' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'posRefundPayments' => [$requiresRefund ? 'required' : 'nullable', 'array', 'max:20'],
            'posRefundPayments.*.payment_method_id' => ['required', 'integer', 'min:1', 'distinct'],
            'posRefundPayments.*.amount' => ['required', 'regex:/^\d+(?:\.\d{1,4})?$/D', 'numeric', 'gt:0'],
            'posRefundPayments.*.external_reference' => ['nullable', 'string', 'max:191'],
        ])->validate();
        if ($requiresRefund && ! BigDecimal::of($this->remainingRefundAmount)->isZero()) {
            throw ValidationException::withMessages([
                'posRefundPayments' => __('pos.invoice_search.refund_total_mismatch'),
            ]);
        }
        $refundPayments = $requiresRefund ? array_values($this->posRefundPayments) : [];
        $this->posRefundPaymentId = isset($refundPayments[0]) ? (int) $refundPayments[0]['payment_method_id'] : null;
        $this->posRefundExternalReference = $refundPayments[0]['external_reference'] ?? '';

        $result = app(PosSalesReturnService::class)->complete(
            $this->actor(),
            (int) $this->currentSession->id,
            $this->posReturnIdempotencyKey,
            [
                'sales_invoice_id' => $this->returnInvoiceId,
                'refund_payment_method_id' => $this->posRefundPaymentId,
                'external_reference' => $this->posRefundExternalReference,
                ...(count($refundPayments) > 1 ? ['refund_payments' => $refundPayments] : []),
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
        $this->posRefundPayments = [];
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
            $amount = $amount->plus($this->returnLineRefundAmount($line));
        }

        return (string) $amount->toScale(4, RoundingMode::HalfUp);
    }

    /** @param array<string, mixed> $line */
    public function returnLineRefundAmount(array $line): string
    {
        $deliveryItemId = (int) $line['sales_delivery_item_id'];
        $selection = $this->posReturnLines[$deliveryItemId] ?? [];
        if (! is_array($selection)) {
            return '0';
        }
        $quantity = $selection['quantity'] ?? '0';
        if (! ($selection['selected'] ?? false) || ! is_numeric($quantity) || (float) $quantity <= 0) {
            return '0';
        }

        return (string) BigDecimal::of($line['refundable_per_unit'])->multipliedBy((string) $quantity);
    }

    #[Computed]
    public function allocatedRefundAmount(): string
    {
        $allocated = BigDecimal::zero();
        foreach ($this->posRefundPayments as $payment) {
            $amount = $payment['amount'] ?? '';
            if (is_string($amount) && preg_match('/^\d+(?:\.\d{1,4})?$/D', $amount)) {
                $allocated = $allocated->plus($amount);
            }
        }

        return (string) $allocated->toScale(4);
    }

    #[Computed]
    public function remainingRefundAmount(): string
    {
        return (string) BigDecimal::of($this->returnRefundAmount)->minus($this->allocatedRefundAmount)->toScale(4);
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
        return PaymentMethod::query()->where('is_active', true)->where('available_in_pos', true)
            ->whereHas('posDevices', fn ($query) => $query->where('pos_devices.id', $this->currentSession?->pos_device_id ?? 0)
                ->where('pos_device_payment_methods.is_active', true))
            ->orderBy('sort_order')->orderBy('name')->get()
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

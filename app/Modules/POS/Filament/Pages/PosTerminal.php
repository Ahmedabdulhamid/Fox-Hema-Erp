<?php

namespace App\Modules\POS\Filament\Pages;

use App\Http\Middleware\BindPosOfflineContext;
use App\Models\NumericFormatter;
use App\Modules\AccessManagement\Filament\Pages\Dashboard;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\RequestAuthorizationFacts;
use App\Modules\Payments\Filament\CustomerPaymentMutation;
use App\Modules\Payments\Filament\CustomerSettlementActions;
use App\Modules\Payments\Models\Customer;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\CustomerAccess;
use App\Modules\Payments\Services\CustomerRefunds;
use App\Modules\Payments\Services\PaymentsPermissions;
use App\Modules\POS\Data\PosContext;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Models\PosTransaction;
use App\Modules\POS\Rules\WholeQuantity;
use App\Modules\POS\Services\PosAccess;
use App\Modules\POS\Services\PosCashMovementService;
use App\Modules\POS\Services\PosCheckoutService;
use App\Modules\POS\Services\PosOfflineAuthorizationLease;
use App\Modules\POS\Services\PosOfflineReturnSources;
use App\Modules\POS\Services\PosPermissions;
use App\Modules\POS\Services\PosReadModels;
use App\Modules\POS\Services\PosTerminalCatalog;
use App\Modules\POS\Services\StockExplorerService;
use App\Modules\POS\Services\StockReplenishmentRequests;
use App\Modules\Products\Services\CommercialMedia;
use App\Modules\Sales\Models\SalesCreditNote;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoiceItem;
use App\Services\AppearanceSettings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

class PosTerminal extends Page
{
    use WithPagination;

    /** @var array<string, string>|null */
    private ?array $posCashRefundSourceCache = null;

    /** @var array<string, string> */
    private array $posCashRefundAmounts = [];

    protected string $view = 'pos.terminal';

    protected static ?string $slug = 'pos-terminal';

    #[Locked]
    public ?int $locationId = null;

    #[Locked]
    public ?int $posSessionId = null;

    #[Locked]
    public string $clientTransactionId = '';

    #[Locked]
    public ?string $completedClientTransactionId = null;

    /** @var array<string, mixed> */
    #[Locked]
    public array $branding = [];

    #[Locked]
    public ?string $lastCheckoutPayloadHash = null;

    #[Locked]
    public bool $checkoutOutcomeResolved = true;

    #[Url(as: 'receipt', history: true)]
    public ?string $receiptUuid = null;

    public string $search = '';

    public ?int $categoryId = null;

    public ?int $brandId = null;

    public ?int $sizeId = null;

    public ?int $colorId = null;

    /** @var array<int, string> */
    public array $selectedVariantIds = [];

    /** @var array<int, array{quantity: int|string, discount_id: int|null}> */
    public array $cart = [];

    /** @var array<string, mixed> */
    public array $cartQuote = [
        'items' => [],
        'subtotal' => '0.0000',
        'discount_amount' => '0.0000',
        'tax_amount' => '0.0000',
        'total_amount' => '0.0000',
        'manual_discount_type' => null,
        'manual_discount_value' => '0.0000',
        'manual_discount_amount' => '0.0000',
    ];

    /** @var array<int, array{amount: string, external_reference: string}> */
    public array $tenders = [];

    public string $cashReceived = '0';

    public bool $cashReceivedEdited = false;

    public bool $applyTaxes = true;

    public bool $showAdditionalPaymentMethodSelector = false;

    public ?int $pendingPaymentMethodId = null;

    public ?int $selectedPaymentMethodId = null;

    public ?string $manualDiscountType = null;

    public string $manualDiscountValue = '0';

    public string $customerSearch = '';

    public ?int $customerId = null;

    public ?string $customerName = null;

    public ?string $customerPhone = null;

    public bool $showCheckout = false;

    public bool $showStockRequest = false;

    public string $stockRequestQuantity = '1';

    public string $stockRequestNotes = '';

    #[Locked]
    public ?int $stockRequestVariantId = null;

    #[Locked]
    public string $stockRequestAvailableQuantity = '0.0000';

    #[Locked]
    public string $stockRequestVariantLabel = '';

    #[Locked]
    public string $stockRequestProductName = '';

    #[Locked]
    public string $stockRequestVariantImage = '';

    #[Locked]
    public string $stockRequestColor = '';

    #[Locked]
    public string $stockRequestSize = '';

    #[Locked]
    public string $stockRequestIdempotencyKey = '';

    public bool $showStockExplorer = false;

    public string $stockExplorerName = '';

    public string $stockExplorerQuery = '';

    public string $stockExplorerSku = '';

    public string $stockExplorerBarcode = '';

    public ?int $stockExplorerBrandId = null;

    public ?int $stockExplorerCategoryId = null;

    public ?int $stockExplorerSizeId = null;

    public ?int $stockExplorerColorId = null;

    public ?int $stockExplorerLocationId = null;

    public bool $stockExplorerAvailableOnly = false;

    public bool $stockExplorerOutOfStock = false;

    public int $stockExplorerPage = 1;

    public string $stockExplorerViewMode = 'grid';

    public bool $showStockExplorerDetails = false;

    #[Locked]
    public ?int $stockExplorerProductId = null;

    public ?int $stockExplorerDetailColorId = null;

    public ?string $stockExplorerRefreshedAt = null;

    public static function canAccess(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && app(PosAccess::class)->can($actor, PosPermissions::VIEW);
    }

    public static function getNavigationLabel(): string
    {
        return __('pos.terminal');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('pos.navigation_group');
    }

    public static function getNavigationIcon(): ?string
    {
        return 'heroicon-o-shopping-cart';
    }

    public static function getNavigationSort(): ?int
    {
        return 10;
    }

    public function getTitle(): string
    {
        return __('pos.terminal');
    }

    public function posCashRefundAction(): Action
    {
        return Action::make('posCashRefund')->label(__('pos.cash_refund.action'))->button()->color('success')
            ->icon('heroicon-o-banknotes')->extraAttributes(['class' => 'fox-pos-pending-refund-action', 'data-pos-online-only' => true])
            ->visible(fn (): bool => $this->currentSession !== null
                && app(PosAccess::class)->can($this->actor(), PosPermissions::RETURNS)
                && CustomerSettlementActions::can(PaymentsPermissions::REFUNDS_CREATE, $this->branchId())
                && CustomerSettlementActions::can(PaymentsPermissions::REFUNDS_POST, $this->branchId()))
            ->modalHeading(__('pos.cash_refund.action'))
            ->modalDescription(__('pos.cash_refund.notice'))
            ->modalSubmitActionLabel(__('pos.cash_refund.submit'))
            ->schema([
                Hidden::make('operation_key')->default(fn (): string => (string) Str::uuid7())->required(),
                Select::make('source')->label(__('pos.cash_refund.source'))->options(fn (): array => $this->posCashRefundSources())->searchable()->live()->required()
                    ->afterStateUpdated(fn (Set $set, ?string $state): mixed => $set('amount', $state === null ? null : ($this->posCashRefundAmounts[$state] ?? null))),
                TextInput::make('amount')->label(__('pos.cash_refund.amount'))->inputMode('decimal')->suffix(__('pos.currency'))->required(),
                Textarea::make('reason')->label(__('payments.fields.reason'))->required()->maxLength(16000),
            ])
            ->action(function (array $data): void {
                $this->authorizeCheckout();
                Validator::make($data, ['source' => ['required', 'regex:/^[1-9][0-9]*:[1-9][0-9]*$/']])->validate();
                [$creditId, $paymentId] = array_map('intval', explode(':', $data['source']));
                $payment = Payment::whereNotNull('pos_session_id')->where('location_id', $this->branchId())->findOrFail($paymentId);
                $credit = SalesCreditNote::where('location_id', $this->branchId())->findOrFail($creditId);
                $refund = CustomerPaymentMutation::run(fn () => app(CustomerRefunds::class)->refundCreditNote($this->actor(), $credit, [
                    'payment_id' => $payment->id, 'amount' => $data['amount'], 'refund_date' => today()->toDateString(),
                    'external_reference' => null, 'reason' => $data['reason'],
                ], $data['operation_key'], (int) $this->currentSession->id));
                $this->refreshPendingRefunds();
                Notification::make()->title(__('payments.refund_posted'))->body($refund->refund_number)->success()->send();
            });
    }

    public function cashInAction(): Action
    {
        return $this->cashMovementAction('cash_in');
    }

    public function cashOutAction(): Action
    {
        return $this->cashMovementAction('cash_out');
    }

    private function cashMovementAction(string $movementType): Action
    {
        return Action::make($movementType === 'cash_in' ? 'cashIn' : 'cashOut')
            ->label(__('pos.movement_types.'.$movementType))
            ->icon($movementType === 'cash_in' ? 'heroicon-o-arrow-down-left' : 'heroicon-o-arrow-up-right')
            ->button()->color($movementType === 'cash_in' ? 'success' : 'warning')
            ->extraAttributes(['class' => 'fox-pos-cash-movement-action'])
            ->modalHeading(__('pos.movement_types.'.$movementType))
            ->modalWidth(Width::Small)
            ->visible(fn (): bool => $this->currentSession !== null
                && app(PosAccess::class)->can($this->actor(), PosPermissions::CASH_MOVEMENTS))
            ->schema([
                Hidden::make('idempotency_key')->default(fn (): string => (string) Str::uuid7())->required(),
                TextInput::make('amount')->label(__('pos.fields.amount'))->inputMode('decimal')->suffix(__('pos.currency'))->required(),
                Textarea::make('reason')->label(__('pos.fields.reason'))->rows(3)->required()->maxLength(191),
            ])
            ->action(function (array $data) use ($movementType): void {
                $session = $this->currentSession;
                abort_unless($session !== null, 409);
                app(PosCashMovementService::class)->post(
                    $this->actor(),
                    (int) $session->id,
                    $movementType,
                    $data['amount'],
                    $data['reason'],
                    $data['idempotency_key'],
                );
                Notification::make()->title(__('pos.notifications.cash_movement_posted'))->success()->send();
            });
    }

    /** @return array<string, string> */
    private function posCashRefundSources(): array
    {
        if ($this->posCashRefundSourceCache !== null) {
            return $this->posCashRefundSourceCache;
        }

        $this->authorizeCheckout();
        app(PosAccess::class)->authorize($this->actor(), PosPermissions::RETURNS, $this->branchId());
        $payments = Payment::whereNotNull('pos_session_id')
            ->where('location_id', $this->branchId())->where('status', 'posted')->whereHas('paymentMethod', fn ($query) => $query->where('type', 'cash'))
            ->with(['allocations:id,payment_id,sales_invoice_id'])->get();
        $creditsByInvoice = SalesCreditNote::whereIn('sales_invoice_id', $payments->flatMap->allocations->pluck('sales_invoice_id')->unique())
            ->where('location_id', $this->branchId())->where('status', 'posted')->whereNull('cancelled_at')->with('salesInvoice')->get()->groupBy('sales_invoice_id');
        $options = [];
        foreach ($payments as $payment) {
            foreach ($payment->allocations->pluck('sales_invoice_id')->unique()->flatMap(fn (int $invoiceId) => $creditsByInvoice->get($invoiceId, collect())) as $credit) {
                $amount = app(CustomerRefunds::class)->refundableAmount($this->actor(), $credit, $payment);
                if (BigDecimal::of($amount)->isPositive()) {
                    $source = $credit->id.':'.$payment->id;
                    $options[$source] = $credit->credit_note_number.' / '.$payment->payment_number.' / '.$amount.' '.__('pos.currency');
                    $this->posCashRefundAmounts[$source] = $amount;
                }
            }
        }

        return $this->posCashRefundSourceCache = $options;
    }

    public function refreshPendingRefunds(): void
    {
        $this->posCashRefundSourceCache = null;
        $this->posCashRefundAmounts = [];
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    #[Computed]
    public function administrationUrl(): ?string
    {
        $actor = auth()->user();
        if (! $actor instanceof User || ! $actor->is_active || $actor->must_change_password
            || ! $actor->hasPanelPermissions() || ! Dashboard::canAccess()) {
            return null;
        }

        return Dashboard::getUrl(panel: 'admin');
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
            ->value('id');
        $this->clientTransactionId = (string) Str::uuid7();
        $this->restoreCartDraft();
        $this->customerDetailsForm->fill([
            'customerId' => $this->customerId,
            'customerName' => $this->customerName,
            'customerPhone' => $this->customerPhone,
        ]);
        $this->discountForm->fill([
            'manualDiscountType' => $this->manualDiscountType,
            'manualDiscountValue' => $this->manualDiscountValue,
        ]);
        $appearance = app(AppearanceSettings::class);
        $this->branding = [
            ...$appearance->get(),
            'logo_url' => $appearance->logoUrl(),
            'receipt_logo_url' => $appearance->receiptLogoUrl(),
            'business' => $appearance->group('business'),
            'receipt' => $appearance->group('receipt'),
            'pos' => $appearance->group('pos'),
        ];
        $this->refreshCartQuote();
        $this->stockExplorerRefreshedAt = now()->format('Y-m-d H:i');
    }

    public function customerDetailsForm(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('customerId')
                ->label(__('pos.payment.customer'))
                ->placeholder(__('pos.payment.walk_in'))
                ->native(false)
                ->searchable()
                ->options(fn (): array => collect($this->customers)->mapWithKeys(fn (array $customer): array => [
                    $customer['id'] => $customer['name'].(filled($customer['phone']) ? ' — '.$customer['phone'] : ''),
                ])->all())
                ->getSearchResultsUsing(function (string $search): array {
                    return collect(app(PosTerminalCatalog::class)->customers($this->actor(), $this->branchId(), $search))
                        ->mapWithKeys(fn (array $customer): array => [$customer['id'] => $customer['name'].(filled($customer['phone']) ? ' — '.$customer['phone'] : '')])->all();
                })
                ->visible(fn (): bool => $this->canSelectCustomer)
                ->live()
                ->afterStateUpdated(fn (?string $state) => $this->updatedCustomerId(filled($state) ? (int) $state : null))
                ->columnSpanFull(),
            TextInput::make('customerName')
                ->label(__('pos.payment.customer_name'))
                ->prefixIcon('heroicon-o-user')
                ->maxLength(255)
                ->readOnly(fn (): bool => $this->customerId !== null)
                ->columnSpanFull(),
            TextInput::make('customerPhone')
                ->label(__('pos.payment.customer_phone'))
                ->tel()
                ->prefixIcon('heroicon-o-phone')
                ->maxLength(30)
                ->extraInputAttributes(['dir' => 'ltr'])
                ->readOnly(fn (): bool => $this->customerId !== null)
                ->columnSpanFull(),
        ]);
    }

    public function discountForm(Schema $schema): Schema
    {
        return $schema->components([
            ToggleButtons::make('manualDiscountType')
                ->label(__('pos.cart.manual_discount_type'))
                ->hiddenLabel()
                ->options([
                    '' => __('pos.cart.no_manual_discount'),
                    'fixed' => __('pos.discount_types.fixed'),
                    'percentage' => __('pos.discount_types.percentage'),
                ])
                ->colors(['' => 'gray', 'fixed' => 'primary', 'percentage' => 'primary'])
                ->icons(['' => 'heroicon-o-minus', 'fixed' => 'heroicon-o-banknotes', 'percentage' => 'heroicon-o-receipt-percent'])
                ->grouped()
                ->inline()
                ->live()
                ->afterStateUpdated(function (?string $state): void {
                    $this->manualDiscountType = filled($state) ? $state : null;
                })
                ->columnSpanFull(),
            TextInput::make('manualDiscountValue')
                ->label(__('pos.cart.manual_discount_value'))
                ->type('number')
                ->minValue(0)
                ->step('0.01')
                ->suffix(fn (): string => $this->manualDiscountType === 'percentage' ? '%' : __('pos.currency'))
                ->visible(fn (): bool => filled($this->manualDiscountType))
                ->live(debounce: 350)
                ->columnSpanFull(),
        ]);
    }

    public function paymentMethodForm(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('selectedPaymentMethodId')
                ->label(__('pos.payment.select_method'))
                ->native(false)
                ->selectablePlaceholder(false)
                ->options(fn (): array => collect($this->checkoutMethods)->pluck('name', 'id')->all())
                ->live()
                ->afterStateUpdated(fn (string $state) => $this->selectPaymentMethod((int) $state))
                ->columnSpanFull(),
        ]);
    }

    public function additionalPaymentMethodForm(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('pendingPaymentMethodId')
                ->label(__('pos.payment.select_additional_method'))
                ->placeholder(__('pos.payment.select_method'))
                ->native(false)
                ->options(fn (): array => collect($this->additionalCheckoutMethods)->pluck('name', 'id')->all())
                ->live()
                ->columnSpanFull(),
        ]);
    }

    public function tenderForm(Schema $schema): Schema
    {
        $methods = collect($this->checkoutMethods)->keyBy('id');

        return $schema->columns(1)->components(collect($this->tenders)->map(function (array $tender, int $methodId) use ($methods): ?Section {
            $method = $methods->get($methodId);
            if ($method === null) {
                return null;
            }

            return Section::make($method['name'])
                ->key('tender-'.$methodId)
                ->icon(match ($method['type']) {
                    'cash' => 'heroicon-o-banknotes',
                    'bank_transfer' => 'heroicon-o-building-library',
                    'wallet' => 'heroicon-o-wallet',
                    default => 'heroicon-o-credit-card',
                })
                ->description($method['account_name'] ?? null)
                ->compact()
                ->columns(['default' => 2])
                ->columnSpanFull()
                ->extraAttributes(['class' => 'fox-pos-tender-card'])
                ->headerActions([
                    Action::make('removeTender'.$methodId)
                        ->label(__('pos.actions.remove'))->icon('heroicon-o-trash')->color('danger')->iconButton()
                        ->visible(count($this->tenders) > 1)
                        ->action(fn () => $this->removePaymentMethod($methodId)),
                ])
                ->schema([
                    TextInput::make('tenders.'.$methodId.'.amount')
                        ->label(__('pos.payment.applied_amount'))
                        ->numeric()->minValue(0)->step('0.01')->inputMode('decimal')
                        ->maxValue(fn (): string => $this->checkoutTotals['max_amounts'][$methodId] ?? $this->cartQuote['total_amount'])
                        ->suffix(__('pos.currency'))
                        ->columnSpan($method['type'] === 'cash' ? 1 : 'full')
                        ->live(debounce: 300),
                    TextInput::make('cashReceived')
                        ->label(__('pos.payment.cash_received'))
                        ->numeric()->minValue(0)->step('0.01')->inputMode('decimal')
                        ->extraInputAttributes(['x-on:input' => '$wire.$set("cashReceivedEdited", true, false)'])
                        ->suffix(__('pos.currency'))
                        ->visible($method['type'] === 'cash')
                        ->live(onBlur: true),
                    TextInput::make('tenders.'.$methodId.'.external_reference')
                        ->label(__('pos.payment.reference'))
                        ->prefixIcon('heroicon-o-hashtag')
                        ->maxLength(191)
                        ->extraInputAttributes(['dir' => 'ltr'])
                        ->visible((bool) $method['requires_reference'])
                        ->required(fn (): bool => $this->checkoutDecimal($this->tenders[$methodId]['amount'] ?? '0')->isPositive())
                        ->live(onBlur: true)
                        ->columnSpanFull(),
                ]);
        })->filter()->values()->all());
    }

    public function confirmCheckoutAction(): Action
    {
        return Action::make('confirmCheckout')
            ->label(__('pos.actions.pay_complete'))->icon('heroicon-o-check-circle')->color('primary')->button()
            ->disabled(fn (): bool => $this->tenders === [] || ! $this->checkoutTotals['fully_allocated']
                || ! $this->checkoutTotals['valid_cash_received'] || $this->showAdditionalPaymentMethodSelector || $this->hasMissingTenderReferences())
            ->action(fn () => $this->checkout());
    }

    public function cancelCheckoutAction(): Action
    {
        return Action::make('cancelCheckout')
            ->label(__('pos.actions.cancel'))->icon('heroicon-o-x-mark')->color('gray')->button()
            ->action(function (): void {
                $this->showCheckout = false;
                $this->renderPayment();
            });
    }

    public function addTenderAction(): Action
    {
        return Action::make('addTender')
            ->label(__('pos.payment.add_another_method'))->icon('heroicon-o-plus')->color('primary')->outlined()->button()
            ->disabled(fn (): bool => ! BigDecimal::of($this->checkoutTotals['remaining'])->isPositive())
            ->action(fn () => $this->beginAddPaymentMethod());
    }

    public function dehydrate(): void
    {
        $this->persistCartDraft();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedCategoryId(): void
    {
        $this->resetPage();
    }

    public function updatedBrandId(): void
    {
        $this->resetPage();
    }

    public function updatedSizeId(): void
    {
        $this->resetPage();
    }

    public function updatedColorId(): void
    {
        $this->resetPage();
    }

    public function openStockExplorer(): void
    {
        $this->showStockExplorer = true;
        $this->showStockExplorerDetails = false;
        $this->stockExplorerRefreshedAt = now()->format('Y-m-d H:i');
    }

    public function closeStockExplorer(): void
    {
        $this->showStockExplorer = false;
        $this->showStockExplorerDetails = false;
        $this->stockExplorerProductId = null;
    }

    public function refreshStockExplorer(): void
    {
        app(StockExplorerService::class)->locations($this->actor(), $this->branchId());
        $this->stockExplorerRefreshedAt = now()->format('Y-m-d H:i');
        unset($this->stockExplorerLocations, $this->stockExplorerFilterOptions, $this->stockExplorerResults);
    }

    public function clearStockExplorerFilters(): void
    {
        $this->stockExplorerName = '';
        $this->stockExplorerQuery = '';
        $this->stockExplorerSku = '';
        $this->stockExplorerBarcode = '';
        $this->stockExplorerBrandId = null;
        $this->stockExplorerCategoryId = null;
        $this->stockExplorerSizeId = null;
        $this->stockExplorerColorId = null;
        $this->stockExplorerLocationId = null;
        $this->stockExplorerAvailableOnly = false;
        $this->stockExplorerOutOfStock = false;
        $this->stockExplorerPage = 1;
        unset($this->stockExplorerResults);
    }

    public function updatedStockExplorerName(): void
    {
        $this->stockExplorerPage = 1;
    }

    public function updatedStockExplorerSku(): void
    {
        $this->stockExplorerPage = 1;
    }

    public function updatedStockExplorerBarcode(): void
    {
        $this->stockExplorerPage = 1;
    }

    public function updated(string $property): void
    {
        $field = explode('.', $property)[0];
        if ($field === 'tenders') {
            $this->resetValidation();
            if (preg_match('/^tenders\.(\d+)\.amount$/', $property, $matches) === 1) {
                $methodId = (int) $matches[1];
                $this->tenders[$methodId]['amount'] = $this->formatDecimalInput($this->tenders[$methodId]['amount'] ?? '0');
                $method = collect($this->checkoutMethods)->firstWhere('id', $methodId);
                if ($method !== null && $method['type'] === 'cash') {
                    $amount = $this->checkoutDecimal($this->tenders[$methodId]['amount'] ?? '0');
                    if (! $amount->isPositive()) {
                        $this->cashReceived = '0';
                        $this->cashReceivedEdited = false;
                    } elseif (! $this->cashReceivedEdited) {
                        $this->cashReceived = $this->formatDecimalInput((string) $amount->toScale(4));
                    }
                }
            }
        } elseif ($field === 'cashReceived') {
            $this->resetValidation();
            $this->cashReceived = $this->formatDecimalInput($this->cashReceived);
            $this->cashReceivedEdited = true;
        } elseif ($field === 'manualDiscountValue') {
            $this->manualDiscountValue = $this->formatDecimalInput($this->manualDiscountValue);
        }
        if (in_array($field, ['customerSearch', 'customerId', 'customerName', 'customerPhone', 'cashReceived', 'tenders', 'showCheckout', 'manualDiscountType', 'manualDiscountValue', 'applyTaxes'], true)) {
            $this->renderPayment();
        }
        if (in_array($field, ['manualDiscountType', 'manualDiscountValue', 'applyTaxes'], true)) {
            $this->refreshCartQuote();
            $this->renderCart();
        }
        if (str_starts_with($field, 'stockExplorer')) {
            $this->stockExplorerPage = 1;
        }
    }

    #[Computed]
    public function filters(): array
    {
        return app(PosTerminalCatalog::class)->filters($this->actor(), $this->branchId());
    }

    #[Computed]
    public function stockExplorerLocations(): array
    {
        return app(StockExplorerService::class)->locations($this->actor(), $this->branchId());
    }

    #[Computed]
    public function stockExplorerFilterOptions(): array
    {
        return app(StockExplorerService::class)->filterOptions($this->actor(), $this->branchId());
    }

    #[Computed]
    public function stockExplorerResults(): array
    {
        return app(StockExplorerService::class)->search($this->actor(), $this->branchId(), [
            'name' => $this->stockExplorerName,
            'q' => $this->stockExplorerQuery,
            'sku' => $this->stockExplorerSku,
            'barcode' => $this->stockExplorerBarcode,
            'brand_id' => $this->stockExplorerBrandId,
            'category_id' => $this->stockExplorerCategoryId,
            'size_id' => $this->stockExplorerSizeId,
            'color_id' => $this->stockExplorerColorId,
            'location_id' => $this->stockExplorerLocationId,
            'available_only' => $this->stockExplorerAvailableOnly,
            'out_of_stock' => $this->stockExplorerOutOfStock,
        ], $this->stockExplorerPage);
    }

    #[Computed]
    public function stockExplorerDetails(): ?array
    {
        if ($this->stockExplorerProductId === null) {
            return null;
        }

        return app(StockExplorerService::class)->details($this->actor(), $this->branchId(), $this->stockExplorerProductId);
    }

    public function openStockExplorerDetails(int $productId): void
    {
        app(StockExplorerService::class)->details($this->actor(), $this->branchId(), $productId);
        $this->stockExplorerProductId = $productId;
        $this->stockExplorerDetailColorId = null;
        $this->showStockExplorerDetails = true;
    }

    public function closeStockExplorerDetails(): void
    {
        $this->showStockExplorerDetails = false;
        $this->stockExplorerProductId = null;
        $this->stockExplorerDetailColorId = null;
    }

    public function openStockExplorerStockRequest(int $variantId): void
    {
        $this->authorizeCheckout();
        $details = $this->stockExplorerDetails;
        abort_unless($details !== null, 403);
        $variant = collect($details['matrix'])->firstWhere('id', $variantId);
        abort_unless($variant !== null, 403);

        $this->stockRequestVariantId = $variantId;
        $this->stockRequestAvailableQuantity = (string) DB::table('stock_balances')
            ->where('variant_id', $variantId)
            ->where('location_id', $this->branchId())
            ->value('quantity_available') ?? '0.0000';
        $this->stockRequestVariantLabel = $variant['size'] ?? $variant['color'] ?? $details['name'];
        $this->stockRequestProductName = $details['name'];
        $this->stockRequestVariantImage = $variant['image'] ?: '';
        $this->stockRequestColor = (string) ($variant['color'] ?? '');
        $this->stockRequestSize = (string) ($variant['size'] ?? '');
        $this->stockRequestQuantity = '1';
        $this->stockRequestNotes = '';
        $this->stockRequestIdempotencyKey = (string) Str::uuid7();
        $this->showStockRequest = true;
    }

    #[Computed]
    public function branchName(): ?string
    {
        return Location::query()->whereKey($this->branchId())->value('name');
    }

    #[Computed]
    public function canSelectCustomer(): bool
    {
        return app(PosAccess::class)->can($this->actor(), PosPermissions::CHECKOUT)
            && app(CustomerAccess::class)->allows($this->actor(), PaymentsPermissions::ALLOCATE, $this->branchId());
    }

    #[Computed]
    public function customers(): array
    {
        if (! $this->canSelectCustomer) {
            return [];
        }

        return app(PosTerminalCatalog::class)->customers($this->actor(), $this->branchId(), $this->customerSearch);
    }

    public function updatedCustomerId(?int $customerId): void
    {
        abort_unless(app(CustomerAccess::class)->allows($this->actor(), PaymentsPermissions::ALLOCATE, $this->branchId()), 403);

        $customer = $customerId === null
            ? null
            : Customer::query()
                ->whereKey($customerId)
                ->where('location_id', $this->branchId())
                ->where('is_active', true)
                ->first();

        abort_if($customerId !== null && $customer === null, 404);
        $this->customerName = $customer?->name;
        $this->customerPhone = $customer?->phone;
    }

    #[Computed]
    public function products(): array
    {
        return app(PosTerminalCatalog::class)->productPage($this->actor(), $this->branchId(), [
            'search' => $this->search,
            'category_id' => $this->categoryId,
            'brand_id' => $this->brandId,
            'size_id' => $this->sizeId,
            'color_id' => $this->colorId,
        ], $this->getPage());
    }

    #[Computed]
    public function currentSession(): ?PosSession
    {
        if ($this->posSessionId === null) {
            return null;
        }

        return PosSession::query()
            ->with(['location:id,name,code,address,phone', 'posDevice:id,name,device_code,is_active,revoked_at'])
            ->whereKey($this->posSessionId)
            ->where('location_id', $this->branchId())
            ->where('opened_by', $this->actor()->id)
            ->where('status', 'open')
            ->whereNull('closing_started_at')
            ->whereNull('closed_at')
            ->whereHas('posDevice', fn ($query) => $query->where('is_active', true)->whereNull('revoked_at'))
            ->first();
    }

    #[Computed]
    public function checkoutMethods(): array
    {
        $session = $this->currentSession;
        if ($session === null || ! app(PosAccess::class)->can($this->actor(), PosPermissions::CHECKOUT)) {
            return [];
        }

        return app(PosReadModels::class)->checkoutTenderOptions(
            $this->actor(),
            (int) $session->pos_device_id,
            (int) $session->id,
        );
    }

    /** @return array{branch_id: int, device_id: int, session_id: int, cashier_id: int}|null */
    #[Computed]
    public function offlineScope(): ?array
    {
        $session = $this->currentSession;
        if ($session === null) {
            return null;
        }

        return [
            'branch_id' => (int) $session->location_id,
            'device_id' => (int) $session->pos_device_id,
            'session_id' => (int) $session->id,
            'cashier_id' => (int) $this->actor()->id,
        ];
    }

    /** @return array{scope: array{branch_id: int, device_id: int, session_id: int, cashier_id: int}, catalog: array<string, mixed>, payment_methods: list<array<string, mixed>>} */
    #[Renderless]
    public function offlineCatalogPage(int $page): array
    {
        abort_unless($page > 0 && $this->offlineScope !== null, 409);

        return [
            'scope' => $this->offlineScope,
            'context' => app(BindPosOfflineContext::class)->bind(request(), $this->offlineScope),
            'catalog' => app(PosTerminalCatalog::class)->offlineCatalogPage($this->actor(), $this->branchId(), $page),
            'payment_methods' => $this->checkoutMethods,
            'return_authorization' => app(PosOfflineAuthorizationLease::class)->issue($this->actor(), $this->offlineScope),
        ];
    }

    /** @return array{scope: array{branch_id: int, device_id: int, session_id: int, cashier_id: int}, context: string, return_authorization: array{can_create_returns: bool, expires_at: ?string, token: ?string}} */
    #[Renderless]
    public function offlineReturnAuthorization(): array
    {
        abort_unless($this->offlineScope !== null, 409);

        return [
            'scope' => $this->offlineScope,
            'context' => app(BindPosOfflineContext::class)->bind(request(), $this->offlineScope),
            'return_authorization' => app(PosOfflineAuthorizationLease::class)->issue($this->actor(), $this->offlineScope),
        ];
    }

    /**
     * @param  list<string>|null  $clientTransactionIds
     * @return array<string, mixed>
     */
    #[Renderless]
    public function offlineReturnSources(?array $clientTransactionIds = null, int $afterId = 0): array
    {
        $this->authorizeCheckout();
        Validator::make(['client_transaction_ids' => $clientTransactionIds, 'after_id' => $afterId], [
            'client_transaction_ids' => ['nullable', 'array', 'list', 'max:100'],
            'client_transaction_ids.*' => ['required', 'uuid', 'distinct'],
            'after_id' => ['required', 'integer', 'min:0'],
        ])->validate();
        app(PosAccess::class)->authorize($this->actor(), PosPermissions::RETURNS, $this->branchId());

        $transactions = PosTransaction::query()
            ->select(['id', 'client_transaction_id', 'sales_invoice_id', 'created_at'])
            ->when($clientTransactionIds !== null, fn ($query) => $query->whereIn('client_transaction_id', $clientTransactionIds))
            ->where('id', '>', $afterId)
            ->where('location_id', $this->branchId())
            ->where('transaction_type', 'sale')
            ->where('sync_status', 'completed')
            ->whereNotNull('sales_invoice_id')
            ->whereNotNull('sales_order_id')
            ->with('salesInvoice:id,invoice_number,total_amount,customer_name')
            ->orderBy('id')
            ->limit(101)
            ->get();
        $hasMore = $transactions->count() > 100;
        $transactions = $transactions->take(100);
        $invoices = $transactions->pluck('salesInvoice')->filter()->unique('id')->keyBy('id');
        $linesByInvoice = app(PosOfflineReturnSources::class)->forInvoices($invoices);

        return [
            'scope' => $this->offlineScope,
            'next_after_id' => $hasMore ? (int) $transactions->last()->id : null,
            'sales' => $transactions->map(fn (PosTransaction $transaction): array => [
                'client_transaction_id' => $transaction->client_transaction_id,
                'created_at' => $transaction->created_at?->toIso8601String(),
                'scope' => $this->offlineScope,
                'status' => 'completed',
                'quote' => ['total_amount' => $transaction->salesInvoice->total_amount],
                'result' => [
                    'invoice_number' => $transaction->salesInvoice->invoice_number,
                    'customer_name' => $transaction->salesInvoice->customer_name,
                    'return_lines' => $linesByInvoice[$transaction->sales_invoice_id] ?? [],
                ],
            ])->values()->all(),
            'sources' => $transactions->mapWithKeys(fn (PosTransaction $transaction): array => [
                $transaction->client_transaction_id => $linesByInvoice[$transaction->sales_invoice_id] ?? [],
            ])->all(),
        ];
    }

    #[Computed]
    public function recentTransactions(): array
    {
        return PosTransaction::query()
            ->where('location_id', $this->branchId())
            ->where('cashier_id', $this->actor()->id)
            ->where('transaction_type', 'sale')
            ->where('sync_status', 'completed')
            ->whereNotNull('sales_invoice_id')
            ->whereHas('salesInvoice')
            ->with([
                'cashier' => fn ($query) => $query->withTrashed()->select(['id', 'name']),
                'salesInvoice:id,invoice_number,customer_name,status,subtotal,discount_amount,tax_amount,total_amount,currency,invoice_date,posted_at',
                'salesInvoice.items:id,sales_invoice_id,variant_id,description,quantity,unit_price,subtotal,discount_amount,tax_amount,line_total,commercial_snapshot',
                'salesInvoice.items.variant:id,product_id,size_id,color_id,sku,barcode',
                'salesInvoice.items.variant.product:id,brand_id,name,default_sku',
                'salesInvoice.items.variant.product.brand:id,name',
                'salesInvoice.items.variant.product.images' => fn ($query) => $query
                    ->select(['id', 'product_id', 'product_variant_id', 'disk', 'path', 'is_primary', 'sort_order'])
                    ->whereNull('product_variant_id')
                    ->where('disk', 'public')
                    ->orderByDesc('is_primary')
                    ->orderBy('sort_order'),
                'salesInvoice.items.variant.images' => fn ($query) => $query
                    ->select(['id', 'product_variant_id', 'disk', 'path', 'is_primary', 'sort_order'])
                    ->where('disk', 'public')
                    ->orderByDesc('is_primary')
                    ->orderBy('sort_order'),
                'salesInvoice.items.variant.color:id,name,hex_code',
                'salesInvoice.items.variant.size:id,name',
            ])
            ->orderByDesc('processed_at')
            ->limit(8)
            ->get(['id', 'uuid', 'sales_invoice_id', 'cashier_id', 'request_payload', 'result_payload', 'processed_at'])
            ->map(function (PosTransaction $transaction): ?array {
                $invoice = $transaction->salesInvoice;
                if ($invoice === null) {
                    return null;
                }

                $result = $transaction->result_payload ?? [];
                $dateTime = $transaction->processed_at ?? $invoice->posted_at ?? $invoice->invoice_date;

                return [
                    'uuid' => $transaction->uuid,
                    'invoice_number' => $invoice->invoice_number,
                    'date_time' => $dateTime?->format('Y-m-d H:i'),
                    'cashier' => $transaction->cashier?->name,
                    'customer_name' => $invoice->customer_name ?? ($transaction->request_payload['customer_name'] ?? null),
                    'quantity_total' => (string) $invoice->items->reduce(
                        fn (BigDecimal $total, SalesInvoiceItem $item): BigDecimal => $total->plus($item->quantity),
                        BigDecimal::zero(),
                    )->toScale(4),
                    'subtotal' => $invoice->subtotal,
                    'discount_amount' => $invoice->discount_amount,
                    'tax_amount' => $invoice->tax_amount,
                    'surcharge_amount' => $result['surcharge_amount'] ?? '0.0000',
                    'payment_methods' => collect($result['payments'] ?? [])
                        ->filter(fn (mixed $payment): bool => is_array($payment))
                        ->map(fn (array $payment): array => [
                            'name' => isset($payment['payment_method']) ? (string) $payment['payment_method'] : ($payment['method'] ?? null),
                            'amount' => isset($payment['amount']) ? (string) $payment['amount'] : null,
                        ])
                        ->filter(fn (array $payment): bool => filled($payment['name']) || filled($payment['amount']))
                        ->values()
                        ->all(),
                    'paid_amount' => $result['payable_amount'] ?? $result['paid_amount'] ?? $invoice->total_amount,
                    'status' => $invoice->status,
                    'status_label' => __('invoices.'.$invoice->status),
                    'currency' => $invoice->currency,
                    'items' => $invoice->items
                        ->map(fn (SalesInvoiceItem $item): array => $this->recentInvoiceItem($item))
                        ->all(),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    public function openStockRequest(int $productId, int $variantId): void
    {
        $this->authorizeCheckout();
        $product = collect($this->products['items'])->firstWhere('id', $productId);
        $variant = $product === null
            ? null
            : collect($product['variants'])->firstWhere('id', $variantId);
        abort_unless($variant !== null, 403);

        $this->stockRequestVariantId = $variantId;
        $this->stockRequestAvailableQuantity = (string) (DB::table('stock_balances')
            ->where('variant_id', $variantId)
            ->where('location_id', $this->branchId())
            ->value('quantity_available') ?? '0.0000');
        $this->stockRequestVariantLabel = $variant['label'];
        $this->stockRequestProductName = $product['name'];
        $this->stockRequestVariantImage = $variant['image'] ?: $product['image'] ?: '';
        $this->stockRequestColor = (string) ($variant['color'] ?? '');
        $this->stockRequestSize = (string) ($variant['size'] ?? '');
        $this->stockRequestQuantity = '1';
        $this->stockRequestNotes = '';
        $this->stockRequestIdempotencyKey = (string) Str::uuid7();
        $this->showStockRequest = true;
    }

    public function submitStockRequest(): void
    {
        $this->authorizeCheckout();
        abort_unless($this->stockRequestVariantId !== null && filled($this->stockRequestIdempotencyKey), 403);

        app(StockReplenishmentRequests::class)->create(
            $this->actor(),
            (int) $this->currentSession->id,
            $this->stockRequestVariantId,
            $this->stockRequestQuantity,
            $this->stockRequestNotes === '' ? null : $this->stockRequestNotes,
            $this->stockRequestIdempotencyKey,
        );

        $this->showStockRequest = false;
        Notification::make()->title(__('pos.stock_requests.notifications.submitted'))->success()->send();
    }

    #[Computed]
    public function receipt(): ?array
    {
        if (! filled($this->receiptUuid)) {
            return null;
        }

        return DB::transaction(fn (): array => RequestAuthorizationFacts::duringLockedTransaction(function (): array {
            $transaction = PosTransaction::query()
                ->where('uuid', $this->receiptUuid)
                ->where('transaction_type', 'sale')
                ->where('sync_status', 'completed')
                ->firstOrFail();
            $context = PosContext::fromTransactionForPayment($this->actor(), $transaction, historical: true);
            $invoice = SalesInvoice::query()
                ->with([
                    'location:id,name,address,phone',
                    'items',
                    'items.variant.images' => fn ($images) => $images
                        ->where('disk', 'public')
                        ->orderByDesc('is_primary')
                        ->orderBy('sort_order'),
                    'items.variant.product.images' => fn ($images) => $images
                        ->whereNull('product_variant_id')
                        ->where('disk', 'public')
                        ->orderByDesc('is_primary')
                        ->orderBy('sort_order'),
                    'items.variant.color:id,name',
                    'items.variant.size:id,name',
                ])
                ->whereKey($transaction->sales_invoice_id)
                ->firstOrFail();
            app(PosAccess::class)->invoice($this->actor(), $context, $invoice, historical: true);

            $payments = Payment::query()
                ->where('pos_transaction_id', $transaction->id)
                ->where('pos_session_id', $transaction->pos_session_id)
                ->where('status', 'posted')
                ->with('paymentMethod:id,name,type')
                ->orderBy('id')
                ->get()
                ->map(fn (Payment $payment): array => [
                    'method' => $payment->paymentMethod?->name,
                    'type' => $payment->paymentMethod?->type,
                    'amount' => $payment->amount,
                    'base_amount' => $payment->base_amount ?? $payment->amount,
                    'surcharge_amount' => $payment->surcharge_amount ?? '0.0000',
                    'reference' => $payment->external_reference,
                ])
                ->all();

            return [
                'invoice_number' => $invoice->invoice_number,
                'notes' => $invoice->notes,
                'branch' => $invoice->location->name,
                'branch_address' => $invoice->location->address,
                'branch_phone' => $invoice->location->phone,
                'cashier' => $transaction->cashier()->value('name'),
                'customer_name' => $invoice->customer_name ?? ($transaction->request_payload['customer_name'] ?? null),
                'date' => $invoice->posted_at?->format('Y-m-d H:i'),
                'items' => $invoice->items->map(fn ($item): array => [
                    'name' => $item->commercial_snapshot['product_name'] ?? $item->description ?? $item->variant?->product?->name,
                    'sku' => $item->commercial_snapshot['sku'] ?? $item->variant?->sku,
                    'brand' => $item->commercial_snapshot['brand_name'] ?? null,
                    'variant' => $item->commercial_snapshot['variant_name'] ?? null,
                    'size' => $item->commercial_snapshot['size'] ?? $item->variant?->size?->name,
                    'color' => $item->commercial_snapshot['color'] ?? $item->variant?->color?->name,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_discount' => $this->lineDiscount($item),
                    'order_discount' => $this->orderDiscount($item),
                    'tax' => $item->tax_amount,
                    'total' => $item->line_total,
                    'image' => $this->invoiceItemImageUrl($item),
                ])->all(),
                'quantity_total' => (string) $invoice->items->reduce(
                    fn (BigDecimal $total, SalesInvoiceItem $item): BigDecimal => $total->plus($item->quantity),
                    BigDecimal::zero(),
                )->toScale(4),
                'subtotal' => $invoice->subtotal,
                'product_discount_amount' => (string) BigDecimal::of($invoice->discount_amount)
                    ->minus($transaction->result_payload['manual_discount_amount'] ?? '0.0000')->toScale(4),
                'discount_amount' => $invoice->discount_amount,
                'manual_discount_amount' => $transaction->result_payload['manual_discount_amount'] ?? '0.0000',
                'tax_amount' => $invoice->tax_amount,
                'total_amount' => $invoice->total_amount,
                'surcharge_amount' => $transaction->result_payload['surcharge_amount'] ?? '0.0000',
                'payable_amount' => $transaction->result_payload['payable_amount'] ?? $invoice->total_amount,
                'paid_amount' => $transaction->result_payload['payable_amount']
                    ?? $transaction->result_payload['paid_amount']
                    ?? $invoice->total_amount,
                'payments' => $payments,
                'cash_used' => collect($payments)->contains(fn (array $payment): bool => $payment['type'] === 'cash' && BigDecimal::of($payment['base_amount'])->isPositive()
                ),
                'cash_received' => $transaction->request_payload['cash_received'] ?? '0.0000',
                'change' => $transaction->result_payload['cash_change'] ?? '0.0000',
            ];
        }), 3);
    }

    public function selectVariant(int $productId, int $variantId): void
    {
        $product = collect($this->products['items'])->firstWhere('id', $productId);
        abort_unless($product !== null && collect($product['variants'])->contains('id', $variantId), 403);
        $this->selectedVariantIds[$productId] = (string) $variantId;
        $this->triggerImplicitIslandRender('catalog');
    }

    public function addProduct(int $productId, ?int $selectedVariantId = null): void
    {
        $this->authorizeCheckout();
        $this->renderCart();
        $selectedVariantId ??= isset($this->selectedVariantIds[$productId])
            ? (int) $this->selectedVariantIds[$productId]
            : null;
        $selection = app(PosTerminalCatalog::class)->cartSelection(
            $this->actor(), $this->branchId(), $productId,
            $selectedVariantId,
            sizeId: $this->sizeId, colorId: $this->colorId,
        );
        $variantId = $selection['variant_id'];
        if (isset($this->cart[$variantId])) {
            Validator::make($this->cart[$variantId], ['quantity' => ['required', new WholeQuantity]])->validate();
        }
        $current = $this->cart[$variantId] ?? ['quantity' => 0, 'discount_id' => $selection['discount_id']];
        $this->cart[$variantId] = [
            'quantity' => (int) $current['quantity'] + 1,
            'discount_id' => $current['discount_id'],
        ];
        $this->refreshCartQuote();
    }

    public function setQuantity(int $variantId, mixed $quantity): void
    {
        $this->authorizeCheckout();
        $this->renderCart();
        abort_unless(isset($this->cart[$variantId]), 404);
        Validator::make(['quantity' => $quantity], [
            'quantity' => ['required', new WholeQuantity],
        ])->validate();

        $cart = $this->cart;
        $cart[$variantId]['quantity'] = (string) BigDecimal::of((string) $quantity)
            ->toScale(0, RoundingMode::UNNECESSARY);
        $quote = app(PosTerminalCatalog::class)->quote(
            $this->actor(),
            $this->branchId(),
            $cart,
            $this->manualDiscountType,
            $this->manualDiscountValue,
            $this->applyTaxes,
        );

        $this->cart = $cart;
        $this->cartQuote = $quote;
    }

    public function changeQuantity(int $variantId, mixed $delta): void
    {
        $this->authorizeCheckout();
        $this->renderCart();
        abort_unless(in_array($delta, [-1, 1], true), 422);
        if (! isset($this->cart[$variantId])) {
            return;
        }

        Validator::make($this->cart[$variantId], ['quantity' => ['required', new WholeQuantity]])->validate();
        $quantity = (int) $this->cart[$variantId]['quantity'] + $delta;
        if ($quantity < 1) {
            return;
        } else {
            $this->cart[$variantId]['quantity'] = $quantity;
        }
        $this->refreshCartQuote();
    }

    public function setDiscount(int $variantId, int|string|null $discountId): void
    {
        $this->authorizeCheckout();
        $this->renderCart();
        abort_unless(isset($this->cart[$variantId]), 404);
        $discountId = $discountId === '' ? null : $discountId;
        Validator::make(['discount_id' => $discountId], ['discount_id' => ['nullable', 'integer', 'min:1']])->validate();
        $discountId = $discountId === null ? null : (int) $discountId;
        $item = collect($this->cartQuote['items'])->firstWhere('variant_id', $variantId);
        abort_unless($item !== null && ($discountId === null || collect($item['discounts'])->contains('id', $discountId)), 403);
        $this->cart[$variantId]['discount_id'] = $discountId;
        $this->refreshCartQuote();
    }

    public function removeFromCart(int $variantId): void
    {
        $this->authorizeCheckout();
        $this->renderCart();
        unset($this->cart[$variantId]);
        $this->refreshCartQuote();
    }

    public function clearCart(): void
    {
        $this->authorizeCheckout();
        $this->renderCart();
        $this->cart = [];
        $this->tenders = [];
        $this->cashReceived = '0';
        $this->cashReceivedEdited = false;
        $this->showAdditionalPaymentMethodSelector = false;
        $this->pendingPaymentMethodId = null;
        $this->manualDiscountType = null;
        $this->manualDiscountValue = '0';
        $this->applyTaxes = true;
        $this->refreshCartQuote();
    }

    public function openCheckout(): void
    {
        $this->authorizeCheckout();
        $this->renderCart();
        $this->resetValidation();
        $this->refreshCartQuote();
        if ($this->cartQuote['items'] === []) {
            throw ValidationException::withMessages(['cart' => __('pos.validation.cart_empty')]);
        }
        $methods = $this->checkoutMethods;
        if ($methods === []) {
            throw ValidationException::withMessages(['tenders' => __('pos.validation.payment_configuration_missing')]);
        }

        $this->tenders = [];
        $method = collect($methods)->firstWhere('type', 'cash') ?? $methods[0];
        $this->selectedPaymentMethodId = (int) $method['id'];
        $this->tenders[$method['id']] = [
            'amount' => $this->formatDecimalInput($this->cartQuote['total_amount']),
            'external_reference' => '',
        ];
        $this->cashReceived = $method['type'] === 'cash' ? $this->formatDecimalInput($this->cartQuote['total_amount']) : '0';
        $this->cashReceivedEdited = false;
        $this->showAdditionalPaymentMethodSelector = false;
        $this->pendingPaymentMethodId = null;
        $this->showCheckout = true;
        $this->renderPayment();
    }

    public function selectPaymentMethod(int $paymentMethodId): void
    {
        $this->authorizeCheckout();
        $this->resetValidation();
        $method = collect($this->checkoutMethods)->firstWhere('id', $paymentMethodId);
        abort_unless($method !== null, 403);
        $this->selectedPaymentMethodId = $paymentMethodId;
        $this->tenders = [$paymentMethodId => [
            'amount' => $this->formatDecimalInput((string) BigDecimal::of($this->cartQuote['total_amount'])->toScale(4)),
            'external_reference' => '',
        ]];
        $this->cashReceived = $method['type'] === 'cash' ? $this->tenders[$paymentMethodId]['amount'] : '0';
        $this->cashReceivedEdited = false;
        $this->showAdditionalPaymentMethodSelector = false;
        $this->pendingPaymentMethodId = null;
        $this->renderPayment();
    }

    public function beginAddPaymentMethod(): void
    {
        $this->authorizeCheckout();
        $this->resetValidation();

        if (BigDecimal::of($this->checkoutTotals()['remaining'])->isPositive()
            && $this->additionalCheckoutMethods !== []) {
            $this->showAdditionalPaymentMethodSelector = true;
            $this->pendingPaymentMethodId = null;
        }
        $this->renderPayment();
    }

    public function cancelAddPaymentMethod(): void
    {
        $this->authorizeCheckout();
        $this->showAdditionalPaymentMethodSelector = false;
        $this->pendingPaymentMethodId = null;
        $this->renderPayment();
    }

    public function addPaymentMethod(): void
    {
        $this->authorizeCheckout();
        if (! $this->showAdditionalPaymentMethodSelector || $this->pendingPaymentMethodId === null || count($this->tenders) >= 10) {
            return;
        }

        $paymentMethodId = $this->pendingPaymentMethodId;
        $method = collect($this->additionalCheckoutMethods)->firstWhere('id', $paymentMethodId);
        abort_unless($method !== null, 403);
        $remaining = BigDecimal::of($this->checkoutTotals()['remaining']);
        if (! $remaining->isPositive()) {
            $this->showAdditionalPaymentMethodSelector = false;
            $this->pendingPaymentMethodId = null;
            $this->renderPayment();

            return;
        }

        $this->tenders[$paymentMethodId] = [
            'amount' => $this->formatDecimalInput((string) $remaining->toScale(4)),
            'external_reference' => '',
        ];
        if ($method['type'] === 'cash' && ! $this->cashReceivedEdited) {
            $this->cashReceived = $this->formatDecimalInput((string) $remaining->toScale(4));
        }
        $this->showAdditionalPaymentMethodSelector = false;
        $this->pendingPaymentMethodId = null;
        $this->resetValidation();
        $this->renderPayment();
    }

    public function removePaymentMethod(int $paymentMethodId): void
    {
        $this->authorizeCheckout();
        if (count($this->tenders) < 2) {
            return;
        }

        unset($this->tenders[$paymentMethodId]);
        $this->selectedPaymentMethodId = (int) array_key_first($this->tenders);
        $cashTenderId = collect($this->tenders)->keys()->first(function (int|string $methodId): bool {
            $method = collect($this->checkoutMethods)->firstWhere('id', (int) $methodId);

            return $method !== null && $method['type'] === 'cash';
        });
        if ($cashTenderId === null) {
            $this->cashReceived = '0';
            $this->cashReceivedEdited = false;
        }
        $this->showAdditionalPaymentMethodSelector = false;
        $this->pendingPaymentMethodId = null;
        $this->resetValidation();
        $this->renderPayment();
    }

    /** @return array{surcharge: string, payable: string, allocated: string, remaining: string, cash_allocation: string, cash_change: string, fully_allocated: bool, valid_cash_received: bool, max_amounts: array<int, string>, method_surcharges: array<int, string>} */
    #[Computed]
    public function checkoutTotals(): array
    {
        $surcharge = BigDecimal::zero();
        $methodSurcharges = [];
        $amounts = [];
        $allocated = BigDecimal::zero();
        $cashAllocation = BigDecimal::zero();
        $validTenderAmounts = true;
        $methods = collect($this->checkoutMethods)->keyBy('id');
        foreach ($this->tenders as $methodId => $tender) {
            $method = $methods->get((int) $methodId);
            $validTenderAmounts = $validTenderAmounts && $this->isValidCheckoutAmount($tender['amount'] ?? null);
            $amount = $this->checkoutDecimal($tender['amount'] ?? '0');
            $amounts[(int) $methodId] = $amount;
            $allocated = $allocated->plus($amount);
            if ($method === null) {
                continue;
            }
            $methodSurcharge = BigDecimal::zero();
            if ($amount->isPositive() && $method['type'] !== 'cash' && $method['surcharge_enabled']) {
                $methodSurcharge = $method['surcharge_type'] === 'percentage'
                    ? $amount->multipliedBy($method['surcharge_value'])->dividedBy('100', 4, RoundingMode::HalfUp)
                    : BigDecimal::of($method['surcharge_value']);
            }
            $methodSurcharges[(int) $methodId] = (string) $methodSurcharge->toScale(4);
            $surcharge = $surcharge->plus($methodSurcharge);
            if ($method['type'] === 'cash') {
                $cashAllocation = $cashAllocation->plus($amount);
            }
        }

        $netAmount = BigDecimal::of($this->cartQuote['total_amount']);
        $remaining = $netAmount->minus($allocated);
        $cashReceived = $this->checkoutDecimal($this->cashReceived);
        $maxAmounts = [];
        foreach ($amounts as $methodId => $amount) {
            $otherAllocated = $allocated->minus($amount);
            $maxAmounts[$methodId] = (string) BigDecimal::max('0', $netAmount->minus($otherAllocated))->toScale(4);
        }

        return [
            'surcharge' => (string) $surcharge->toScale(4),
            'payable' => (string) $netAmount->plus($surcharge)->toScale(4),
            'allocated' => (string) $allocated->toScale(4),
            'remaining' => (string) $remaining->toScale(4),
            'cash_allocation' => (string) $cashAllocation->toScale(4),
            'cash_change' => (string) BigDecimal::max('0', $cashReceived->minus($cashAllocation))->toScale(4),
            'fully_allocated' => $remaining->isZero() && $validTenderAmounts,
            'valid_cash_received' => ! $cashAllocation->isPositive() || $this->isValidCheckoutAmount($this->cashReceived),
            'max_amounts' => $maxAmounts,
            'method_surcharges' => $methodSurcharges,
        ];
    }

    #[Computed]
    public function additionalCheckoutMethods(): array
    {
        if (count($this->tenders) >= 10) {
            return [];
        }

        $usedMethodIds = array_map('intval', array_keys($this->tenders));

        return array_values(array_filter(
            $this->checkoutMethods,
            fn (array $method): bool => ! in_array((int) $method['id'], $usedMethodIds, true),
        ));
    }

    public function hasMissingTenderReferences(): bool
    {
        $methods = collect($this->checkoutMethods)->keyBy('id');
        foreach ($this->tenders as $methodId => $tender) {
            $method = $methods->get((int) $methodId);
            if ($method !== null && $method['requires_reference']
                && $this->checkoutDecimal($tender['amount'] ?? '0')->isPositive()
                && ! filled($tender['external_reference'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function checkoutDecimal(mixed $value): BigDecimal
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return BigDecimal::zero();
        }

        $amount = trim((string) $value);
        if (preg_match('/^-?(?:\d+(?:\.\d+)?|\.\d+)$/D', $amount) !== 1) {
            return BigDecimal::zero();
        }

        return BigDecimal::of($amount);
    }

    private function formatDecimalInput(mixed $value): string
    {
        if (is_string($value) && preg_match('/^[+-]?\d+(?:\.\d+)?$/D', $value) !== 1) {
            return $value;
        }

        return NumericFormatter::formatInput($value) ?? '0';
    }

    private function isValidCheckoutAmount(mixed $value): bool
    {
        return (is_string($value) || is_int($value) || is_float($value))
            && preg_match('/^\d+(?:\.\d{1,4})?$/D', trim((string) $value)) === 1;
    }

    public function checkout(): void
    {
        $this->authorizeCheckout();
        $session = $this->currentSession;
        abort_unless($session !== null, 403);

        try {
            $checkout = app(PosCheckoutService::class);
            $payload = [
                'customer_id' => $this->customerId,
                'customer_name' => $this->customerName,
                'customer_phone' => $this->customerPhone,
                'items' => collect($this->cart)->map(fn (array $line, int|string $variantId): array => [
                    'variant_id' => (int) $variantId,
                    'quantity' => $line['quantity'],
                    'discount_id' => $line['discount_id'],
                ])->values()->all(),
                'tenders' => collect($this->tenders)
                    ->reject(fn (array $tender): bool => $this->isValidCheckoutAmount($tender['amount'] ?? null)
                        && $this->checkoutDecimal($tender['amount'])->isZero())
                    ->map(fn (array $tender, int|string $methodId): array => [
                        'payment_method_id' => (int) $methodId,
                        'amount' => $tender['amount'],
                        'external_reference' => $tender['external_reference'] ?? null,
                    ])->values()->all(),
                'cash_received' => $this->cashReceived,
                'manual_discount_type' => $this->manualDiscountType,
                'manual_discount_value' => $this->manualDiscountValue,
                'apply_taxes' => $this->applyTaxes,
            ];
            $payloadHash = $checkout->payloadFingerprint($payload);

            if ($this->lastCheckoutPayloadHash !== null
                && ! hash_equals($this->lastCheckoutPayloadHash, $payloadHash)) {
                $reconciled = $checkout->reconcile($this->actor(), (int) $session->id, $this->clientTransactionId);
                if ($reconciled !== null) {
                    $this->restoreReconciledCheckout($reconciled);

                    return;
                }

                if (! $this->checkoutOutcomeResolved) {
                    $this->addError('client_transaction_id', __('pos.validation.transaction_outcome_unknown'));
                    $this->renderCart();
                    $this->renderPayment();

                    return;
                }

                $this->clientTransactionId = (string) Str::uuid7();
            }

            $this->lastCheckoutPayloadHash = $payloadHash;
            $this->checkoutOutcomeResolved = false;
            $transaction = $checkout->checkout(
                $this->actor(),
                (int) $session->id,
                $this->clientTransactionId,
                $payload,
                expectedQuote: $this->cartQuote,
            );
        } catch (ValidationException $exception) {
            $reconciled = app(PosCheckoutService::class)->reconcile(
                $this->actor(),
                (int) $session->id,
                $this->clientTransactionId,
            );
            if ($reconciled !== null) {
                $this->restoreReconciledCheckout($reconciled);

                return;
            }

            $this->checkoutOutcomeResolved = true;
            if (array_key_exists('cart', $exception->errors())) {
                $this->showCheckout = false;
                $this->tenders = [];
                $this->refreshCartQuote();
            }
            $this->renderCart();
            $this->renderPayment();
            throw $exception;
        }

        $this->completeCheckout($transaction);
    }

    private function completeCheckout(PosTransaction $transaction): void
    {
        $this->receiptUuid = $transaction->uuid;
        $this->completedClientTransactionId = $this->clientTransactionId;
        $this->checkoutOutcomeResolved = true;
        $this->resetValidation();
        $this->showCheckout = false;
        $this->cart = [];
        $this->tenders = [];
        $this->showAdditionalPaymentMethodSelector = false;
        $this->pendingPaymentMethodId = null;
        $this->customerName = null;
        $this->customerPhone = null;
        $this->customerId = null;
        $this->customerSearch = '';
        $this->manualDiscountType = null;
        $this->manualDiscountValue = '0';
        $this->applyTaxes = true;
        $this->refreshCartQuote();
        $this->cashReceived = '0';
        $this->cashReceivedEdited = false;
        $this->pendingPaymentMethodId = null;
        $this->showAdditionalPaymentMethodSelector = false;
        $this->renderCart();
        $this->renderPayment();
        $this->triggerImplicitIslandRender('receipt');
        $this->triggerImplicitIslandRender('catalog');
        $this->triggerImplicitIslandRender('recent');
    }

    private function restoreReconciledCheckout(PosTransaction $transaction): void
    {
        $this->completeCheckout($transaction);
        Notification::make()
            ->title(__('pos.receipt.sale_complete'))
            ->body(__('pos.receipt.checkout_reconciled'))
            ->success()
            ->send();
    }

    public function startNewSale(): void
    {
        if (! $this->checkoutOutcomeResolved) {
            throw ValidationException::withMessages([
                'client_transaction_id' => __('pos.validation.transaction_outcome_unknown'),
            ]);
        }

        $this->triggerImplicitIslandRender('receipt');
        $this->triggerImplicitIslandRender('cart-errors');
        $this->receiptUuid = null;
        $this->clientTransactionId = (string) Str::uuid7();
        $this->completedClientTransactionId = null;
        $this->lastCheckoutPayloadHash = null;
        $this->checkoutOutcomeResolved = true;
        $this->customerId = null;
        $this->customerName = null;
        $this->customerPhone = null;
        $this->customerSearch = '';
    }

    public function closeCompletedReceipt(): void
    {
        if ($this->checkoutOutcomeResolved && $this->completedClientTransactionId !== null
            && $this->completedClientTransactionId === $this->clientTransactionId) {
            $this->clientTransactionId = (string) Str::uuid7();
            $this->lastCheckoutPayloadHash = null;
            $this->completedClientTransactionId = null;
        }
    }

    public function openReceipt(string $uuid): void
    {
        $this->triggerImplicitIslandRender('receipt');
        $this->triggerImplicitIslandRender('cart-errors');
        Validator::make(['uuid' => $uuid], ['uuid' => ['required', 'uuid']])->validate();
        $this->receiptUuid = strtolower($uuid);
    }

    #[Renderless]
    public function printReceipt(): void
    {
        abort_unless($this->receipt !== null, 404);
        $this->dispatch('pos-print-receipt');
    }

    private function renderPayment(): void
    {
        $this->triggerImplicitIslandRender('payment');
        $this->triggerImplicitIslandRender('cart-errors');
    }

    private function renderCart(): void
    {
        $this->triggerImplicitIslandRender('cart');
        $this->triggerImplicitIslandRender('cart-errors');
        if ($this->showCheckout) {
            $this->triggerImplicitIslandRender('payment');
        }
    }

    private function refreshCartQuote(): void
    {
        if ($this->locationId === null || ! app(PosAccess::class)->can($this->actor(), PosPermissions::CHECKOUT)) {
            return;
        }

        $previousTotal = $this->cartQuote['total_amount'];
        $this->cartQuote = app(PosTerminalCatalog::class)->quote($this->actor(), $this->locationId, $this->cart, $this->manualDiscountType, $this->manualDiscountValue, $this->applyTaxes);
        if ($this->showCheckout && count($this->tenders) === 1
            && ! BigDecimal::of($previousTotal)->isEqualTo($this->cartQuote['total_amount'])) {
            $methodId = array_key_first($this->tenders);
            $this->tenders[$methodId]['amount'] = $this->formatDecimalInput($this->cartQuote['total_amount']);
            $method = collect($this->checkoutMethods)->firstWhere('id', (int) $methodId);
            if ($method !== null && $method['type'] === 'cash' && ! $this->cashReceivedEdited) {
                $this->cashReceived = $this->tenders[$methodId]['amount'];
            }
        }
        unset($this->checkoutTotals);
    }

    private function authorizeCheckout(): void
    {
        abort_unless($this->posSessionId !== null && $this->currentSession !== null, 403);
        app(PosAccess::class)->authorize($this->actor(), PosPermissions::CHECKOUT, $this->branchId());
    }

    private function orderDiscount(SalesInvoiceItem $item): string
    {
        return (string) ($item->commercial_snapshot['order_pricing']['order_discount_amount']
            ?? $item->commercial_snapshot['order_discount_amount']
            ?? '0.0000');
    }

    private function lineDiscount(SalesInvoiceItem $item): string
    {
        return (string) BigDecimal::of($item->discount_amount)->minus($this->orderDiscount($item))->toScale(4);
    }

    /** @return array<string, mixed> */
    private function recentInvoiceItem(SalesInvoiceItem $item): array
    {
        $snapshot = $item->commercial_snapshot ?? [];
        $variant = $item->variant;
        $product = $variant?->product;
        $productName = filled($snapshot['product_name'] ?? null)
            ? (string) $snapshot['product_name']
            : (filled($item->description) ? (string) $item->description : (string) ($product?->name ?? __('invoices.product')));
        $color = filled($snapshot['color'] ?? null)
            ? (string) $snapshot['color']
            : $variant?->color?->name;
        $size = filled($snapshot['size'] ?? null)
            ? (string) $snapshot['size']
            : $variant?->size?->name;
        $sku = filled($snapshot['sku'] ?? null)
            ? (string) $snapshot['sku']
            : ($variant?->sku ?? $product?->default_sku);

        return [
            'product_name' => $productName,
            'brand_name' => $snapshot['brand_name'] ?? $product?->brand?->name,
            'variant_name' => $this->recentVariantName($snapshot, $item, $productName, $color, $size),
            'image' => $this->invoiceItemImageUrl($item),
            'color' => $color,
            'color_swatch' => $this->recentColorSwatch($snapshot['color_hex'] ?? $variant?->color?->hex_code),
            'size' => $size,
            'sku' => $sku,
            'barcode' => $snapshot['barcode'] ?? $variant?->barcode,
            'quantity' => $item->quantity,
            'unit_price' => $item->unit_price,
            'product_discount' => $this->lineDiscount($item),
            'order_discount' => $this->orderDiscount($item),
            'tax_amount' => $item->tax_amount,
            'line_total' => $item->line_total,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function recentVariantName(array $snapshot, SalesInvoiceItem $item, string $productName, ?string $color, ?string $size): string
    {
        if (filled($snapshot['variant_name'] ?? null)) {
            return (string) $snapshot['variant_name'];
        }

        $description = trim((string) $item->description);
        $prefix = $productName.' — ';
        if ($productName !== '' && str_starts_with($description, $prefix)) {
            $description = substr($description, strlen($prefix));
        }

        if ($description !== '' && $description !== $productName) {
            return $description;
        }

        $attributes = array_values(array_filter([$color, $size], fn (?string $value): bool => filled($value)));

        return $attributes !== [] ? implode(' / ', $attributes) : __('pos.history.standard_variant');
    }

    private function recentColorSwatch(?string $color): ?string
    {
        if (! is_string($color)) {
            return null;
        }

        $color = trim($color);
        if (preg_match('/\A#?(?:[A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})\z/', $color) !== 1) {
            return null;
        }

        return str_starts_with($color, '#') ? $color : '#'.$color;
    }

    private function invoiceItemImageUrl(SalesInvoiceItem $item): string
    {
        $snapshot = $item->commercial_snapshot ?? [];
        $media = app(CommercialMedia::class);
        $placeholder = asset('images/product-placeholder.svg');
        $variantImage = $media->publicUrl(
            $snapshot['variant_image'] ?? $item->variant?->images->first()?->path,
            'products/',
        );
        if ($variantImage !== $placeholder) {
            return $variantImage;
        }

        $productImage = $media->publicUrl(
            $snapshot['product_image'] ?? $item->variant?->product?->images->first()?->path,
            'products/',
        );

        return $productImage !== $placeholder ? $productImage : $placeholder;
    }

    private function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function cartDraftKey(): ?string
    {
        if ($this->locationId === null || $this->posSessionId === null || auth()->id() === null) {
            return null;
        }

        return 'pos.cart-draft.'.auth()->id().'.'.$this->locationId.'.'.$this->posSessionId;
    }

    private function restoreCartDraft(): void
    {
        $key = $this->cartDraftKey();
        $draft = $key === null ? null : session()->get($key);
        if (! is_array($draft)) {
            return;
        }

        $cart = $draft['cart'] ?? [];
        if (is_array($cart)) {
            $this->cart = collect($cart)->mapWithKeys(function (mixed $line, int|string $variantId): array {
                if (! is_array($line) || ! isset($line['quantity']) || ! is_numeric($variantId)) {
                    return [];
                }

                return [(int) $variantId => [
                    'quantity' => (int) $line['quantity'],
                    'discount_id' => isset($line['discount_id']) ? (int) $line['discount_id'] : null,
                ]];
            })->all();
        }

        $this->manualDiscountType = in_array($draft['manual_discount_type'] ?? null, ['fixed', 'percentage'], true)
            ? $draft['manual_discount_type'] : null;
        $this->manualDiscountValue = $this->formatDecimalInput(is_string($draft['manual_discount_value'] ?? null) ? $draft['manual_discount_value'] : '0');
        $this->applyTaxes = (bool) ($draft['apply_taxes'] ?? true);
        $this->customerId = is_int($draft['customer_id'] ?? null) ? $draft['customer_id'] : null;
        $this->customerName = is_string($draft['customer_name'] ?? null) ? $draft['customer_name'] : null;
        $this->customerPhone = is_string($draft['customer_phone'] ?? null) ? $draft['customer_phone'] : null;
    }

    private function persistCartDraft(): void
    {
        $key = $this->cartDraftKey();
        if ($key === null) {
            return;
        }

        if ($this->cart === [] && $this->manualDiscountType === null && $this->customerId === null) {
            session()->forget($key);

            return;
        }

        session()->put($key, [
            'cart' => $this->cart,
            'manual_discount_type' => $this->manualDiscountType,
            'manual_discount_value' => $this->manualDiscountValue,
            'apply_taxes' => $this->applyTaxes,
            'customer_id' => $this->customerId,
            'customer_name' => $this->customerName,
            'customer_phone' => $this->customerPhone,
        ]);
    }

    private function branchId(): int
    {
        abort_unless($this->locationId !== null, 403);

        return $this->locationId;
    }
}

<?php

namespace App\Modules\Inventory\Filament\Pages;

use App\Models\NumericFormatter;
use App\Models\QuantityFormatter;
use App\Modules\AccessManagement\Services\RequestAuthorizationFacts;
use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\InventoryAccess;
use App\Modules\Inventory\Services\InventoryAdjustmentDrafts;
use App\Modules\Inventory\Services\InventoryAdjustmentLifecycle;
use App\Modules\Inventory\Services\InventoryInsights;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\Inventory\Services\InventoryProductPresentation;
use App\Modules\InventoryCosting\Services\AdjustmentValuationService;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use Brick\Math\BigDecimal;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

class ProductInventory extends Page
{
    use WithPagination;

    protected string $view = 'inventory.product';

    protected static ?string $slug = 'inventory-product/{productUuid}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $productUuid;

    #[Url]
    public string $location = '';

    public string $draftLocation = '';

    #[Url]
    public string $variant = '';

    public string $metric = 'available';

    public bool $showActivity = false;

    #[Locked]
    public array $adjustmentSnapshot = [];

    #[Locked]
    public array $policySnapshot = [];

    public static function canAccess(): bool
    {
        return InventoryOverview::canAccess();
    }

    public function mount(string $productUuid): void
    {
        abort_unless(static::canAccess(), 403);
        $this->productUuid = $productUuid;
        $this->location = $this->location ?: (string) app(InventoryAccess::class)->locations(auth()->user(), InventoryPermissions::BALANCES)->value('id');
        $this->authorizeLocation();
        $this->draftLocation = $this->location;
        $this->productRecord;
    }

    private function authorizeLocation(): void
    {
        abort_unless(ctype_digit($this->location) && (int) $this->location > 0, 403);
        app(InventoryAccess::class)->authorize(auth()->user(), InventoryPermissions::BALANCES, (int) $this->location);
        abort_unless(app(InventoryAccess::class)->locations(auth()->user(), InventoryPermissions::BALANCES)->whereKey($this->location)->exists(), 403);
    }

    #[Computed]
    public function productRecord(): Product
    {
        $this->authorizeLocation();

        return Product::where('uuid', $this->productUuid)->with(['brand', 'category', 'images'])->firstOrFail();
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function details(): array
    {
        $this->authorizeLocation();
        $service = app(InventoryInsights::class);
        $query = $service->query(auth()->user(), ['product' => $this->productRecord->id, 'location' => $this->location]);
        $selected = $this->variant === '' ? null : (clone $query)->where('id', $this->variant)->firstOrFail();
        $movements = $this->showActivity ? app(InventoryAccess::class)->scope(StockMovement::query(), auth()->user(), InventoryPermissions::MOVEMENTS)
            ->where('location_id', $this->location)->whereIn('variant_id', (clone $query)->select('id'))
            ->when($selected, fn ($q) => $q->where('variant_id', $selected->id))
            ->select(['id', 'variant_id', 'type', 'quantity', 'created_at'])->with('variant:id,sku')->latest()->limit(10)->get() : collect();
        $sales = $this->showActivity && RequestAuthorizationFacts::tableExists('sales_delivery_items') ? $service->sales(auth()->user())->where('location_id', $this->location)->whereIn('variant_id', (clone $query)->select('id'))
            ->when($selected, fn ($q) => $q->where('variant_id', $selected->id))->orderByDesc('occurred_at')->limit(10)->get() : collect();
        $drafts = $this->showActivity && $this->canAdjust()
            ? InventoryAdjustment::with('documentNumber')->where('location_id', $this->location)->whereIn('variant_id', (clone $query)->select('id'))->latest()->limit(10)->get() : collect();

        return ['summary' => $service->summary($query), 'selected' => $selected, 'movements' => $movements, 'sales' => $sales, 'drafts' => $drafts,
            'allocationPool' => app(InventoryProductPresentation::class)->allocationPool(auth()->user(), $this->productRecord->id, (int) $this->location),
            'stockValue' => $selected === null ? null : $service->stockValue(auth()->user(), $selected),
            'matrix' => $service->matrix(auth()->user(), $this->productRecord->id, (int) $this->location, $this->metric, $this->getPage('colorsPage'))];
    }

    public function selectedVariant(): ProductVariant
    {
        $this->authorizeLocation();

        return app(InventoryInsights::class)->query(auth()->user(), ['product' => $this->productRecord->id, 'location' => $this->location])->where('id', $this->variant)->firstOrFail();
    }

    public function selectVariant(int $variant): void
    {
        $this->variant = (string) $variant;
        $this->selectedVariant();
    }

    public function updatedLocation(): void
    {
        $this->variant = '';
        $this->resetPage('colorsPage');
        $this->authorizeLocation();
    }

    public function applyInventoryFilters(): void
    {
        abort_unless(ctype_digit($this->draftLocation) && (int) $this->draftLocation > 0, 403);
        app(InventoryAccess::class)->authorize(auth()->user(), InventoryPermissions::BALANCES, (int) $this->draftLocation);
        abort_unless(app(InventoryAccess::class)->locations(auth()->user(), InventoryPermissions::BALANCES)->whereKey($this->draftLocation)->exists(), 403);

        if ($this->location !== $this->draftLocation) {
            $this->location = $this->draftLocation;
            $this->variant = '';
        }

        $this->resetPage('colorsPage');
        $this->authorizeLocation();
        $this->dispatch('inventory-filters-applied');
    }

    public function resetInventoryFilters(): void
    {
        $this->draftLocation = (string) app(InventoryAccess::class)->locations(auth()->user(), InventoryPermissions::BALANCES)->value('id');
        $this->applyInventoryFilters();
    }

    private function canAdjust(): bool
    {
        return app(InventoryAccess::class)->allows(auth()->user(), InventoryPermissions::POST, (int) $this->location);
    }

    public function saveAdjustmentAction(): Action
    {
        return $this->adjustmentAction('saveAdjustment', false);
    }

    public function postAdjustmentAction(): Action
    {
        return $this->adjustmentAction('postAdjustment', true);
    }

    private function adjustmentAction(string $name, bool $post): Action
    {
        $action = Action::make($name)->label($post ? __('inventory.adjustments.ui.post') : __('inventory.adjustments.ui.save_draft'))
            ->icon('heroicon-o-adjustments-horizontal')->color($post ? 'primary' : 'gray')->slideOver()
            ->visible(fn (): bool => $this->variant !== '' && $this->canAdjust() && $this->selectedVariant()->balance_id !== null)
            ->modalHeading(__('inventory.adjustments.ui.heading'))->modalDescription(__('inventory.adjustments.ui.form_help'))
            ->fillForm(function (): array {
                $v = $this->selectedVariant();
                $this->adjustmentSnapshot = ['uuid' => (string) Str::uuid7(), 'variant_id' => (int) $v->id, 'location_id' => (int) $this->location, 'observed_on_hand' => $v->quantity_on_hand, 'observed_reserved' => $v->quantity_reserved];

                return $this->adjustmentSnapshot + ['physical_quantity' => $v->quantity_on_hand];
            })
            ->schema([
                Hidden::make('uuid')->required(),
                Text::make(fn (): string => $this->selectedVariant()->displayName().' · '.$this->selectedVariant()->location_name),
                TextInput::make('observed_on_hand')->label(__('inventory.adjustments.ui.current_quantity'))->disabled()->dehydrated()
                    ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state)),
                TextInput::make('observed_reserved')->label(__('inventory.adjustments.ui.reserved_quantity'))->disabled()->dehydrated()
                    ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state)),
                TextInput::make('physical_quantity')->label(__('inventory.adjustments.ui.actual_quantity'))->required()->type('number')->step('1')->integer()->minValue(0)->inputMode('numeric')
                    ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state))->live(debounce: 300),
                Text::make(function (Get $get): string {
                    $physical = (string) $get('physical_quantity');

                    return __('inventory.adjustments.ui.difference_value', ['difference' => preg_match('/^\d{1,14}(?:\.\d{1,4})?$/D', $physical)
                        ? QuantityFormatter::format((string) BigDecimal::of($physical)->minus($get('observed_on_hand') ?? '0')) : '—']);
                }),
                TextInput::make('acquisition_unit_cost')->label(__('inventory.adjustments.ui.acquisition_cost'))->helperText(__('inventory.adjustments.ui.acquisition_cost_help'))
                    ->numeric()->minValue(0.000001)->step(0.000001)
                    ->visible(fn (Get $get): bool => $this->adjustmentRequiresCost($get))
                    ->dehydrated(fn (Get $get): bool => $this->adjustmentRequiresCost($get))
                    ->required(fn (Get $get): bool => $this->adjustmentRequiresCost($get)),
                TextInput::make('reason')->label(__('inventory.adjustments.ui.reason'))->required()->maxLength(255),
            ])->modalSubmitActionLabel($post ? __('inventory.adjustments.ui.post') : __('inventory.adjustments.ui.save_draft'))
            ->action(function (array $data) use ($post): void {
                $adjustment = $this->saveAdjustment($data);
                if ($post) {
                    $adjustment = $this->mutate(fn (): InventoryAdjustment => app(InventoryAdjustmentLifecycle::class)->post(auth()->user(), $adjustment));
                }
                Notification::make()->success()
                    ->title($post ? __('inventory.adjustments.ui.posted') : __('inventory.adjustments.ui.saved'))
                    ->body($adjustment->display_reference.' · '.__('inventory.adjustments.ui.register_available'))->send();
                $this->showActivity = true;
                unset($this->details);
            });

        if ($post) {
            $action->requiresConfirmation();
        }

        return $action;
    }

    private function adjustmentRequiresCost(Get $get): bool
    {
        $physical = (string) $get('physical_quantity');
        if (! preg_match('/^\d{1,14}(?:\.\d{1,4})?$/D', $physical)) {
            return false;
        }

        return app(AdjustmentValuationService::class)->requiresAcquisitionCost(
            $this->selectedVariant(), (int) $this->location, (string) ($this->adjustmentSnapshot['observed_on_hand'] ?? '0'), $physical,
        );
    }

    private function saveAdjustment(array $data): InventoryAdjustment
    {
        $variant = $this->selectedVariant();
        abort_unless(($this->adjustmentSnapshot['variant_id'] ?? null) === (int) $variant->id && ($this->adjustmentSnapshot['location_id'] ?? null) === (int) $this->location, 409);
        $uuid = $this->mutate(fn (): string => app(InventoryAdjustmentDrafts::class)->save(auth()->user(), $this->adjustmentSnapshot + array_intersect_key($data, array_flip(['physical_quantity', 'acquisition_unit_cost', 'reason']))));

        return InventoryAdjustment::where('uuid', $uuid)->firstOrFail();
    }

    public function policyAction(): Action
    {
        return Action::make('policy')->label(__('Stock policy'))->icon('heroicon-o-cog-6-tooth')->slideOver()->modalWidth('lg')->modalHeading(__('Stock policy'))
            ->visible(fn (): bool => $this->variant !== '' && $this->canAdjust())
            ->fillForm(function (): array {
                $v = $this->selectedVariant();
                $this->policySnapshot = ['variant_id' => (int) $v->id, 'location_id' => (int) $this->location];

                return ['threshold' => $v->reorder_threshold, 'days' => $v->dead_stock_days];
            })
            ->schema([
                TextInput::make('threshold')->label(__('Reorder threshold'))->helperText(__('Leave empty to disable low-stock alerts for this variant and location.'))
                    ->type('number')->step('1')->integer()->minValue(0)->inputMode('numeric')
                    ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state)),
                TextInput::make('days')->label(__('Dead stock period (days)'))->required()->integer()->minValue(1)->maxValue(3650),
            ])->action(function (array $data): void {
                $v = $this->selectedVariant();
                abort_unless(($this->policySnapshot['variant_id'] ?? null) === (int) $v->id && ($this->policySnapshot['location_id'] ?? null) === (int) $this->location, 409);
                $this->mutate(fn () => app(InventoryAdjustmentDrafts::class)->policy(auth()->user(), (int) $v->id, (int) $this->location, filled($data['threshold'] ?? null) ? (string) $data['threshold'] : null, (int) $data['days']));
                Notification::make()->success()->title(__('Stock policy saved'))->send();
            });
    }

    public function getTitle(): string
    {
        return __('Product Inventory');
    }

    private function mutate(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (ValidationException $exception) {
            $path = $this->getMountedActionSchema()->getStatePath();
            $errors = [];
            $formFields = ['physical_quantity', 'acquisition_unit_cost', 'reason'];
            foreach ($exception->errors() as $field => $messages) {
                $errors[$path.'.'.(in_array($field, $formFields, true) ? $field : 'physical_quantity')] = $messages;
            }

            Notification::make()->danger()->title(__('inventory.adjustments.ui.failed'))
                ->body(collect($exception->errors())->flatten()->implode("\n"))->send();

            throw ValidationException::withMessages($errors);
        }
    }

    public function getBreadcrumbs(): array
    {
        return [InventoryOverview::getUrl(['location' => $this->location]) => __('Inventory Overview'), __('Product Inventory')];
    }

    public function getPageClasses(): array
    {
        return [...parent::getPageClasses(), 'fox-inventory-page'];
    }
}

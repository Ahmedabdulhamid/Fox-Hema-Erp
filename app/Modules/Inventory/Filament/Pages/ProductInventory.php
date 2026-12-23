<?php

namespace App\Modules\Inventory\Filament\Pages;

use App\Models\ColorPresentation;
use App\Models\NumericFormatter;
use App\Models\QuantityFormatter;
use App\Modules\AccessManagement\Services\RequestAuthorizationFacts;
use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\BulkInventoryAdjustments;
use App\Modules\Inventory\Services\InventoryAccess;
use App\Modules\Inventory\Services\InventoryAdjustmentDrafts;
use App\Modules\Inventory\Services\InventoryAdjustmentLifecycle;
use App\Modules\Inventory\Services\InventoryInsights;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\Inventory\Services\InventoryProductPresentation;
use App\Modules\Inventory\Services\ProductInventoryMetadata;
use App\Modules\InventoryCosting\Services\AdjustmentValuationService;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use Brick\Math\BigDecimal;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Collection;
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

    #[Locked]
    public array $bulkSnapshot = [];

    #[Locked]
    public array $bulkCatalog = [];

    #[Locked]
    public array $bulkCostRequirements = [];

    public array $bulkEntries = [];

    public string $bulkReason = '';

    public string $bulkNotes = '';

    private ?string $authorizedLocation = null;

    private ?bool $adjustmentAllowed = null;

    public function openBulkAdjustment(?string $batchUuid = null): void
    {
        $this->authorizeLocation();
        abort_unless($this->canAdjust(), 403);
        if ($this->bulkSnapshot !== []) {
            return;
        }
        $drafts = $batchUuid === null ? collect() : InventoryAdjustment::where('batch_uuid', $batchUuid)
            ->where('location_id', $this->location)->whereHas('variant', fn ($query) => $query->where('product_id', $this->productRecord->id))
            ->where('status', 'draft')->get()->keyBy('variant_id');
        abort_if($batchUuid !== null && $drafts->isEmpty(), 404);
        $this->bulkSnapshot = ['uuid' => $batchUuid ?? (string) Str::uuid7(), 'location_id' => (int) $this->location, 'product_id' => (int) $this->productRecord->id, 'lines' => []];
        $this->bulkReason = $drafts->first()?->reason ?? '';
        $this->bulkNotes = $drafts->first()?->notes ?? '';
        foreach ($this->inventoryRows->whereNull('unallocated_product_id') as $variant) {
            $id = (int) $variant->id;
            $color = $variant->color_id ?? 0;
            $draft = $drafts->get($id);
            $this->bulkCatalog[$color]['label'] = $variant->color?->name ?? __('No color');
            $this->bulkCatalog[$color]['hex'] = ColorPresentation::hex($variant->color?->hex_code);
            $this->bulkCatalog[$color]['variants'][$id] = ['label' => $variant->size?->name ?? __('No size'), 'sku' => $variant->sku,
                'registered' => $variant->balance_id !== null, 'on_hand' => $variant->quantity_on_hand,
                'reserved' => $variant->quantity_reserved, 'available' => $variant->quantity_available];
            if ($variant->balance_id === null) {
                continue;
            }
            $this->bulkSnapshot['lines'][$id] = ['uuid' => $draft?->uuid ?? (string) Str::uuid7(),
                'observed_on_hand' => $draft?->observed_on_hand ?? $variant->quantity_on_hand,
                'observed_reserved' => $draft?->observed_reserved ?? $variant->quantity_reserved, 'payload_hash' => $draft?->payload_hash];
            $this->bulkEntries[$id] = ['selected' => $batchUuid === null || $draft !== null, 'color' => (string) $color,
                'physical_quantity' => NumericFormatter::formatInput($draft?->physical_quantity ?? $variant->quantity_on_hand),
                'on_hand' => $variant->quantity_on_hand,
                'acquisition_unit_cost' => NumericFormatter::formatInput($draft?->acquisition_unit_cost) ?? ''];
        }
        $this->refreshBulkCostRequirements();
        $this->resetValidation();
    }

    public function bulkAdjustmentAction(): Action
    {
        return Action::make('bulkAdjustment')
            ->label(__('inventory.bulk.heading'))
            ->icon('heroicon-o-adjustments-horizontal')
            ->color('gray')
            ->slideOver()
            ->modalWidth('7xl')
            ->modalHeading(__('inventory.bulk.heading'))
            ->modalDescription(__('inventory.bulk.help'))
            ->modalSubmitAction(false)
            ->modalCancelAction(false)
            ->modalCloseButton(false)
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            ->mountUsing(function (array $arguments): void {
                $this->openBulkAdjustment($arguments['batchUuid'] ?? null);
            })
            ->modalContent(fn () => view('inventory.bulk-adjustment', [
                'bulkSnapshot' => $this->bulkSnapshot,
                'bulkCatalog' => $this->bulkCatalog,
                'bulkCostRequirements' => $this->bulkCostRequirements,
                'bulkColorOptions' => $this->bulkColorOptions(),
                'product' => $this->productRecord,
                'locationName' => $this->bulkLocationName(),
            ]))
            ->registerModalActions([
                Action::make('confirmBulkPost')
                    ->label(__('inventory.bulk.confirm_post_button'))
                    ->icon('heroicon-o-paper-airplane')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->cancelParentActions(false)
                    ->modalIcon('heroicon-o-exclamation-triangle')
                    ->modalIconColor('warning')
                    ->modalWidth('lg')
                    ->modalHeading(__('inventory.bulk.confirm_heading'))
                    ->modalDescription(__('inventory.bulk.confirm_description'))
                    ->modalContent(fn () => view('inventory.bulk-post-confirmation', $this->bulkPostingConfirmationData()))
                    ->modalSubmitActionLabel(__('inventory.bulk.confirm_post_button'))
                    ->modalCancelActionLabel(__('inventory.bulk.cancel'))
                    ->action(function (): void {
                        $this->confirmBulkPosting();
                    }),
            ])
            ->visible(fn (): bool => $this->canAdjust());
    }

    public function closeBulkAdjustment(): void
    {
        $this->bulkSnapshot = $this->bulkCatalog = $this->bulkEntries = [];
        $this->bulkCostRequirements = [];
        $this->bulkReason = $this->bulkNotes = '';
        $this->resetValidation();
    }

    public function cancelBulkAdjustment(): void
    {
        $this->closeBulkAdjustment();
        $this->unmountAction();
    }

    public function saveBulkAdjustment(): void
    {
        $this->persistBulkAdjustment(false);
    }

    public function postBulkAdjustment(): void
    {
        $this->authorizeBulkAdjustment();
        $this->refreshBulkCostRequirements();
        try {
            app(BulkInventoryAdjustments::class)->validateSubmission(
                auth()->user(),
                $this->bulkSnapshot,
                $this->bulkEntries,
                $this->bulkReason,
                $this->bulkNotes,
            );
        } catch (ValidationException $exception) {
            throw $this->mapBulkValidationException($exception);
        }

        $this->mountAction('confirmBulkPost');
    }

    private function persistBulkAdjustment(bool $post): void
    {
        $this->authorizeBulkAdjustment();
        try {
            $references = app(BulkInventoryAdjustments::class)->save(auth()->user(), $this->bulkSnapshot, $this->bulkEntries, $this->bulkReason, $this->bulkNotes, $post);
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title(__('inventory.adjustments.ui.failed'))->body(collect($exception->errors())->flatten()->implode("\n"))->send();
            throw $this->mapBulkValidationException($exception);
        }
        $batchUuid = $this->bulkSnapshot['uuid'];
        $this->closeBulkAdjustment();
        unset($this->details, $this->inventoryRows);
        $this->showActivity = true;
        if (! $post) {
            $this->openBulkAdjustment($batchUuid);
        } else {
            $this->unmountAction(cancelParentActions: true);
        }
        $summary = __(
            $post ? 'inventory.adjustments.ui.bulk_posted_summary' : 'inventory.adjustments.ui.bulk_saved_summary',
            ['count' => count($references)],
        );
        Notification::make()->success()
            ->title($post ? __('inventory.adjustments.ui.posted') : __('inventory.adjustments.ui.saved'))
            ->body($summary)
            ->send();
    }

    private function confirmBulkPosting(): void
    {
        try {
            $this->persistBulkAdjustment(true);
        } catch (ValidationException $exception) {
            $this->refreshBulkCostRequirements();
            $this->unmountAction(cancelParentActions: false);

            throw $exception;
        }
    }

    private function authorizeBulkAdjustment(): void
    {
        $this->authorizeLocation();
        abort_unless($this->canAdjust() && $this->bulkSnapshot !== [], 403);
        if ($this->bulkSnapshot['location_id'] !== (int) $this->location) {
            throw ValidationException::withMessages(['bulkEntries' => __('inventory.bulk.location_changed')]);
        }
    }

    private function mapBulkValidationException(ValidationException $exception): ValidationException
    {
        $errors = [];
        foreach ($exception->errors() as $field => $messages) {
            $field = match (true) {
                $field === 'reason' => 'bulkReason',
                $field === 'notes' => 'bulkNotes',
                $field === 'entries' => 'bulkEntries',
                str_starts_with($field, 'entries.') => 'bulkEntries.'.substr($field, strlen('entries.')),
                default => $field,
            };
            $errors[$field] = $messages;
        }

        return ValidationException::withMessages($errors);
    }

    /** @return array{changedVariants: int, current: string, physical: string, difference: string, product: Product, locationName: ?string} */
    private function bulkPostingConfirmationData(): array
    {
        $current = BigDecimal::zero();
        $physical = BigDecimal::zero();
        $difference = BigDecimal::zero();
        $changedVariants = 0;
        foreach ($this->bulkEntries as $variantId => $entry) {
            if (! ($entry['selected'] ?? false)) {
                continue;
            }
            $line = $this->bulkSnapshot['lines'][$variantId];
            $onHand = BigDecimal::of($line['observed_on_hand']);
            $counted = BigDecimal::of($entry['physical_quantity']);
            $variantDifference = $counted->minus($onHand);
            $current = $current->plus($onHand);
            $physical = $physical->plus($counted);
            $difference = $difference->plus($variantDifference);
            if (! $variantDifference->isZero()) {
                $changedVariants++;
            }
        }

        return [
            'changedVariants' => $changedVariants,
            'current' => QuantityFormatter::format((string) $current),
            'physical' => QuantityFormatter::format((string) $physical),
            'difference' => ($difference->isPositive() ? '+' : '').QuantityFormatter::format((string) $difference),
            'product' => $this->productRecord,
            'locationName' => $this->bulkLocationName(),
        ];
    }

    private function bulkLocationName(): ?string
    {
        return $this->inventoryRows->first()?->location_name
            ?? app(InventoryAccess::class)->locations(auth()->user(), InventoryPermissions::BALANCES)->whereKey($this->location)->value('name');
    }

    private function refreshBulkCostRequirements(): void
    {
        $this->bulkCostRequirements = app(AdjustmentValuationService::class)->acquisitionCostRequirements(
            $this->productRecord->category_id,
            (int) $this->location,
            array_map('intval', array_keys($this->bulkSnapshot['lines'])),
        );
    }

    /** @return array<int, array{id: string, label: string, hex: ?string}> */
    private function bulkColorOptions(): array
    {
        $options = [];
        foreach ($this->bulkCatalog as $colorId => $group) {
            $options[] = ['id' => (string) $colorId, 'label' => $group['label'], 'hex' => $group['hex'] ?? null];
        }

        return $options;
    }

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
        if ($this->authorizedLocation === $this->location) {
            return;
        }
        abort_unless(ctype_digit($this->location) && (int) $this->location > 0, 403);
        app(InventoryAccess::class)->authorize(auth()->user(), InventoryPermissions::BALANCES, (int) $this->location);
        abort_unless(app(InventoryAccess::class)->locations(auth()->user(), InventoryPermissions::BALANCES)->whereKey($this->location)->exists(), 403);
        $this->authorizedLocation = $this->location;
        $this->adjustmentAllowed = null;
    }

    #[Computed]
    public function productRecord(): Product
    {
        $this->authorizeLocation();

        return app(ProductInventoryMetadata::class)->product($this->productUuid);
    }

    /** @return Collection<int, ProductVariant> */
    #[Computed]
    public function inventoryRows(): Collection
    {
        $this->authorizeLocation();
        $product = $this->productRecord;

        return app(InventoryInsights::class)->query(auth()->user(), ['product' => $product->id, 'location' => $this->location])
            ->setEagerLoads([])->orderBy('color_id')->orderBy('id')->get()
            ->map(fn (ProductVariant $variant): ProductVariant => app(ProductInventoryMetadata::class)->decorate($variant, $product));
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function details(): array
    {
        $this->authorizeLocation();
        $service = app(InventoryInsights::class);
        $query = $service->query(auth()->user(), ['product' => $this->productRecord->id, 'location' => $this->location]);
        $selected = $this->variant === '' ? null : $this->selectedVariant();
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
            'matrix' => app(ProductInventoryMetadata::class)->matrix($this->inventoryRows, $this->metric, $this->getPage('colorsPage'))];
    }

    public function selectedVariant(): ProductVariant
    {
        $this->authorizeLocation();

        $variant = $this->inventoryRows->firstWhere('id', $this->variant);
        abort_unless($variant, 404);

        return $variant;
    }

    public function selectVariant(int $variant): void
    {
        $this->variant = (string) $variant;
        $this->selectedVariant();
    }

    public function updatedLocation(): void
    {
        unset($this->inventoryRows, $this->details);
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
        $this->authorizeLocation();

        return $this->adjustmentAllowed ??= app(InventoryAccess::class)->allows(auth()->user(), InventoryPermissions::POST, (int) $this->location);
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
                Textarea::make('notes')->label(__('Notes'))->maxLength(8000),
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
                unset($this->details, $this->inventoryRows);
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
        $uuid = $this->mutate(fn (): string => app(InventoryAdjustmentDrafts::class)->save(auth()->user(), $this->adjustmentSnapshot + array_intersect_key($data, array_flip(['physical_quantity', 'acquisition_unit_cost', 'reason', 'notes']))));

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
            $formFields = ['physical_quantity', 'acquisition_unit_cost', 'reason', 'notes'];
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

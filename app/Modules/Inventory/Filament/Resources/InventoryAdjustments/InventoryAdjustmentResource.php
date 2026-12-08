<?php

namespace App\Modules\Inventory\Filament\Resources\InventoryAdjustments;

use App\Filament\ActionMenu;
use App\Models\QuantityFormatter;
use App\Modules\Inventory\Filament\InventoryFilters;
use App\Modules\Inventory\Filament\Resources\InventoryAdjustments\Pages\ListInventoryAdjustments;
use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Services\InventoryAccess;
use App\Modules\Inventory\Services\InventoryAdjustmentLifecycle;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\InventoryCosting\Services\AdjustmentValuationService;
use BackedEnum;
use Brick\Math\BigDecimal;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class InventoryAdjustmentResource extends Resource
{
    protected static ?string $model = InventoryAdjustment::class;

    protected static bool $isGloballySearchable = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    public static function getNavigationGroup(): string
    {
        return __('Inventory');
    }

    public static function getModelLabel(): string
    {
        return __('inventory.adjustments.ui.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('inventory.adjustments.ui.plural');
    }

    public static function getNavigationItems(): array
    {
        return static::canAccess() ? parent::getNavigationItems() : [];
    }

    public static function canAccess(): bool
    {
        return auth()->check() && app(InventoryAccess::class)->locations(auth()->user(), InventoryPermissions::BALANCES)->exists();
    }

    public static function getEloquentQuery(): Builder
    {
        return app(InventoryAccess::class)->scope(parent::getEloquentQuery(), auth()->user(), InventoryPermissions::BALANCES)
            ->with(['documentNumber', 'variant.product', 'variant.color', 'variant.size', 'location', 'createdBy', 'updatedBy', 'postedBy', 'cancelledBy', 'reversedBy']);
    }

    public static function table(Table $table): Table
    {
        return InventoryFilters::configure($table)->columns([
            TextColumn::make('display_reference')->label(__('Reference'))->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('documentNumber', fn (Builder $numbers): Builder => $numbers->where('number', 'like', "%{$search}%"))),
            TextColumn::make('variant.product.name')->label(__('Product'))->searchable()->limit(40)
                ->tooltip(fn (?string $state): ?string => filled($state) && mb_strlen($state) > 40 ? $state : null)->width('18rem'),
            TextColumn::make('variant')->label(__('inventory.adjustments.ui.variant'))->state(fn (InventoryAdjustment $record): string => $record->variant->imageLabel()),
            TextColumn::make('location.name')->label(__('Location'))->sortable(),
            TextColumn::make('difference')->label(__('inventory.adjustments.ui.difference'))->state(fn (InventoryAdjustment $record): string => QuantityFormatter::format((string) BigDecimal::of($record->physical_quantity)->minus($record->observed_on_hand))),
            TextColumn::make('status')->label(__('Status'))->badge()->formatStateUsing(fn (string $state): string => __(ucfirst($state))),
            TextColumn::make('created_at')->label(__('inventory.adjustments.ui.date'))->dateTime('Y-m-d H:i')->sortable(),
        ])->filters([
            SelectFilter::make('status')->label(__('Status'))->options([
                'draft' => __('Draft'), 'posted' => __('Posted'), 'cancelled' => __('Cancelled'), 'reversed' => __('Reversed'),
            ]),
            ...InventoryFilters::catalog(InventoryPermissions::BALANCES, 'balances'),
        ])->defaultSort('created_at', 'desc')->recordActions(ActionMenu::forTable([
            Action::make('view')->label(__('View'))->color('gray')->modalSubmitAction(false)->schema([
                Section::make()->columns(2)->schema([
                    TextEntry::make('display_reference')->label(__('Reference')),
                    TextEntry::make('status')->label(__('Status'))->badge(),
                    TextEntry::make('variant.product.name')->label(__('Product')),
                    TextEntry::make('variant.sku')->label(__('SKU')),
                    TextEntry::make('location.name')->label(__('Location')),
                    TextEntry::make('observed_on_hand')->label(__('inventory.adjustments.ui.current_quantity')),
                    TextEntry::make('observed_reserved')->label(__('inventory.adjustments.ui.reserved_quantity')),
                    TextEntry::make('physical_quantity')->label(__('inventory.adjustments.ui.actual_quantity')),
                    TextEntry::make('acquisition_unit_cost')->label(__('inventory.adjustments.ui.acquisition_cost'))
                        ->visible(fn (InventoryAdjustment $record): bool => filled($record->acquisition_unit_cost)),
                    TextEntry::make('reason')->label(__('inventory.adjustments.ui.reason')),
                    TextEntry::make('notes')->label(__('Notes')),
                    TextEntry::make('createdBy.name')->label(__('Created by')),
                    TextEntry::make('updatedBy.name')->label(__('Updated by')),
                    TextEntry::make('postedBy.name')->label(__('Posted by')),
                    TextEntry::make('cancelledBy.name')->label(__('Cancelled by')),
                    TextEntry::make('reversedBy.name')->label(__('Reversed by')),
                ]),
            ]),
            Action::make('edit')->label(__('Edit'))->visible(fn (InventoryAdjustment $record): bool => $record->status === 'draft' && self::canPost($record))
                ->fillForm(fn (InventoryAdjustment $record): array => $record->only(['observed_on_hand', 'observed_reserved', 'physical_quantity', 'acquisition_unit_cost', 'reason']))
                ->schema(self::editSchema())->action(function (InventoryAdjustment $record, array $data): void {
                    $data['notes'] = $record->notes;
                    app(InventoryAdjustmentLifecycle::class)->update(auth()->user(), $record, $data);
                    Notification::make()->success()->title(__('Adjustment draft saved'))->send();
                }),
            Action::make('cancel')->label(__('Cancel'))->color('danger')->requiresConfirmation()->visible(fn (InventoryAdjustment $record): bool => $record->status === 'draft' && self::canPost($record))
                ->schema([TextInput::make('reason')->label(__('Cancellation reason'))->required()->maxLength(255)])
                ->action(function (InventoryAdjustment $record, array $data): void {
                    app(InventoryAdjustmentLifecycle::class)->cancel(auth()->user(), $record, $data['reason']);
                    Notification::make()->success()->title(__('Adjustment cancelled'))->send();
                }),
            Action::make('post')->label(__('inventory.adjustments.ui.post'))->requiresConfirmation()->visible(fn (InventoryAdjustment $record): bool => $record->status === 'draft' && self::canPost($record))
                ->action(function (InventoryAdjustment $record): void {
                    app(InventoryAdjustmentLifecycle::class)->post(auth()->user(), $record);
                    Notification::make()->success()->title(__('Adjustment posted'))->send();
                }),
            Action::make('reverse')->label(__('Reverse'))->color('danger')->requiresConfirmation()->visible(fn (InventoryAdjustment $record): bool => $record->status === 'posted' && self::canPost($record))
                ->schema([TextInput::make('reason')->label(__('Reversal reason'))->required()->maxLength(255)])
                ->action(function (InventoryAdjustment $record, array $data): void {
                    app(InventoryAdjustmentLifecycle::class)->reverse(auth()->user(), $record, $data['reason']);
                    Notification::make()->success()->title(__('Adjustment reversed'))->send();
                }),
        ]))->toolbarActions([]);
    }

    private static function editSchema(): array
    {
        return [
            TextInput::make('observed_on_hand')->label(__('inventory.adjustments.ui.current_quantity'))->disabled()->dehydrated(false),
            TextInput::make('observed_reserved')->label(__('inventory.adjustments.ui.reserved_quantity'))->disabled()->dehydrated(false),
            TextInput::make('physical_quantity')->label(__('inventory.adjustments.ui.actual_quantity'))->required()->integer()->minValue(0)->live(debounce: 300),
            Text::make(fn (InventoryAdjustment $record, Get $get): string => __('inventory.adjustments.ui.difference_value', [
                'difference' => QuantityFormatter::format((string) BigDecimal::of($get('physical_quantity') ?? $record->physical_quantity)->minus($record->observed_on_hand)),
            ])),
            TextInput::make('acquisition_unit_cost')->label(__('inventory.adjustments.ui.acquisition_cost'))->numeric()->minValue(0.000001)->step(0.000001)
                ->helperText(__('inventory.adjustments.ui.acquisition_cost_help'))
                ->visible(fn (InventoryAdjustment $record, Get $get): bool => app(AdjustmentValuationService::class)->requiresAcquisitionCost(
                    $record->variant, (int) $record->location_id, (string) $record->observed_on_hand, (string) ($get('physical_quantity') ?? $record->physical_quantity),
                ))
                ->dehydrated(fn (InventoryAdjustment $record, Get $get): bool => app(AdjustmentValuationService::class)->requiresAcquisitionCost(
                    $record->variant, (int) $record->location_id, (string) $record->observed_on_hand, (string) ($get('physical_quantity') ?? $record->physical_quantity),
                ))
                ->required(fn (InventoryAdjustment $record, Get $get): bool => app(AdjustmentValuationService::class)->requiresAcquisitionCost(
                    $record->variant, (int) $record->location_id, (string) $record->observed_on_hand, (string) ($get('physical_quantity') ?? $record->physical_quantity),
                )),
            TextInput::make('reason')->label(__('inventory.adjustments.ui.reason'))->required()->maxLength(255),
        ];
    }

    private static function canPost(InventoryAdjustment $record): bool
    {
        return app(InventoryAccess::class)->allows(auth()->user(), InventoryPermissions::POST, (int) $record->location_id);
    }

    public static function getPages(): array
    {
        return ['index' => ListInventoryAdjustments::route('/')];
    }
}

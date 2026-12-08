<?php

namespace App\Modules\Inventory\Filament\Resources\StockReplenishmentRequests;

use App\Filament\ActionMenu;
use App\Models\NumericFormatter;
use App\Models\QuantityFormatter;
use App\Modules\AccessManagement\Models\User;
use App\Modules\Inventory\Filament\Resources\StockReplenishmentRequests\Pages\ListStockReplenishmentRequests;
use App\Modules\Inventory\Filament\Resources\StockReplenishmentRequests\Pages\ViewStockReplenishmentRequest;
use App\Modules\Inventory\Services\InventoryAccess;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\Inventory\Services\StockReplenishmentWorkflow;
use App\Modules\POS\Models\StockReplenishmentRequest;
use App\Modules\StockTransfer\Models\StockTransfer;
use App\Modules\StockTransfer\Services\StockTransferAccess;
use App\Modules\StockTransfer\Services\StockTransferPermissions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class StockReplenishmentRequestResource extends Resource
{
    protected static ?string $model = StockReplenishmentRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBoxArrowDown;

    protected static ?int $navigationSort = 73;

    protected static ?string $slug = 'stock-replenishment-requests';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationItems(): array
    {
        return static::canViewAny() ? parent::getNavigationItems() : [];
    }

    public static function canViewAny(): bool
    {
        return app(InventoryAccess::class)->allows(auth()->user(), InventoryPermissions::REPLENISHMENT_REQUESTS_LIST);
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof StockReplenishmentRequest
            && app(InventoryAccess::class)->allows(auth()->user(), InventoryPermissions::REPLENISHMENT_REQUESTS_VIEW, (int) $record->location_id);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getNavigationGroup(): string
    {
        return __('Inventory');
    }

    public static function getNavigationLabel(): string
    {
        return __('pos.stock_requests.title');
    }

    public static function getModelLabel(): string
    {
        return __('pos.stock_requests.request');
    }

    public static function getPluralModelLabel(): string
    {
        return __('pos.stock_requests.title');
    }

    public static function getEloquentQuery(): Builder
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);
        $access = app(InventoryAccess::class);
        abort_unless(
            $access->allows($actor, InventoryPermissions::REPLENISHMENT_REQUESTS_LIST)
            || $access->allows($actor, InventoryPermissions::REPLENISHMENT_REQUESTS_VIEW),
            403,
        );
        $query = parent::getEloquentQuery();
        if (! $actor->isGlobalSuperAdmin()) {
            $query->where('location_id', getPermissionsTeamId());
        }

        return $query->with([
            'location:id,name,type', 'requestedBy:id,name', 'approvedBy:id,name', 'rejectedBy:id,name',
            'variant:id,product_id,color_id,size_id,sku,barcode', 'variant.product:id,name', 'variant.color:id,name', 'variant.size:id,name',
            'stockTransfers:id,transfer_number,from_location_id,to_location_id,status',
            'stockTransfers.fromLocation:id,name', 'stockTransfers.toLocation:id,name',
        ])->orderByDesc('requested_at')->orderByDesc('id');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('pos.stock_requests.sections.identity'))->schema([
                TextEntry::make('id')->label(__('pos.stock_requests.reference'))->formatStateUsing(fn (int $state): string => '#'.$state),
                TextEntry::make('status')->label(__('pos.stock_requests.status'))->badge()
                    ->formatStateUsing(fn (string $state): string => __('pos.stock_requests.statuses.'.$state)),
                TextEntry::make('requested_at')->label(__('pos.stock_requests.requested_at'))->dateTime(),
                TextEntry::make('location.name')->label(__('pos.fields.branch')),
                TextEntry::make('requestedBy.name')->label(__('pos.fields.cashier')),
            ])->columns(3),
            Section::make(__('pos.stock_requests.sections.product'))->schema([
                ImageEntry::make('product_image')->hiddenLabel()->state(fn (StockReplenishmentRequest $record): ?string => static::imagePath($record))
                    ->disk('public')->defaultImageUrl(asset('images/product-placeholder.svg'))->height(120)->square(),
                TextEntry::make('product_name')->label(__('pos.stock_requests.product')),
                TextEntry::make('variant.sku')->label(__('SKU'))->placeholder('—')->copyable(),
                TextEntry::make('color')->label(__('invoices.color'))->placeholder('—'),
                TextEntry::make('size')->label(__('invoices.size'))->placeholder('—'),
            ])->columns(3),
            Section::make(__('pos.stock_requests.sections.quantities'))->schema([
                TextEntry::make('requested_quantity')->label(__('pos.stock_requests.requested_quantity'))->formatStateUsing(fn ($state): string => QuantityFormatter::format($state)),
                TextEntry::make('available_quantity')->label(__('pos.stock_requests.available_at_request'))->formatStateUsing(fn ($state): string => QuantityFormatter::format($state))
                    ->helperText(__('pos.stock_requests.historical_snapshot')),
                TextEntry::make('current_available_quantity')->label(__('pos.stock_requests.current_available'))
                    ->state(fn (StockReplenishmentRequest $record): string => QuantityFormatter::format((string) (DB::table('stock_balances')
                        ->where('location_id', $record->location_id)->where('variant_id', $record->variant_id)->value('quantity_available') ?? '0.0000')))
                    ->helperText(__('pos.stock_requests.current_stock_notice')),
                TextEntry::make('approved_quantity')->label(__('pos.stock_requests.approved_quantity'))->formatStateUsing(fn ($state): string => QuantityFormatter::format($state))->placeholder('—'),
                TextEntry::make('notes')->label(__('pos.fields.notes'))->placeholder('—')->columnSpanFull(),
            ])->columns(2),
            Section::make(__('pos.stock_requests.sections.decision'))->schema([
                TextEntry::make('approvedBy.name')->label(__('pos.stock_requests.approved_by'))->placeholder('—'),
                TextEntry::make('approved_at')->label(__('pos.stock_requests.approved_at'))->dateTime()->placeholder('—'),
                TextEntry::make('approval_notes')->label(__('pos.stock_requests.approval_notes'))->placeholder('—'),
                TextEntry::make('rejectedBy.name')->label(__('pos.stock_requests.rejected_by'))->placeholder('—'),
                TextEntry::make('rejected_at')->label(__('pos.stock_requests.rejected_at'))->dateTime()->placeholder('—'),
                TextEntry::make('rejection_reason')->label(__('pos.stock_requests.rejection_reason'))->placeholder('—'),
            ])->columns(3)->collapsible(),
            Section::make(__('pos.stock_requests.sections.transfers'))->schema([
                TextEntry::make('related_transfers')->hiddenLabel()
                    ->state(fn (StockReplenishmentRequest $record): array => $record->stockTransfers->map(fn (StockTransfer $transfer): string => sprintf(
                        '%s — %s → %s — %s', $transfer->transfer_number, $transfer->fromLocation->name, $transfer->toLocation->name,
                        __(ucwords(str_replace('_', ' ', $transfer->status))),
                    ))->all())->listWithLineBreaks()->placeholder(__('pos.stock_requests.no_transfers')),
                TextEntry::make('fulfilled_at')->label(__('pos.stock_requests.fulfilled_at'))->dateTime()->placeholder('—'),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            ImageColumn::make('variant_image_path')->label(__('pos.stock_requests.variant_image'))
                ->getStateUsing(fn (StockReplenishmentRequest $record): ?string => static::imagePath($record))
                ->disk('public')->defaultImageUrl(asset('images/product-placeholder.svg'))->imageSize(40),
            TextColumn::make('product_name')->label(__('pos.stock_requests.product'))->searchable()->sortable()
                ->limit(40)->tooltip(fn (mixed $state): ?string => is_string($state) && mb_strlen($state) > 40 ? $state : null)->width('18rem')
                ->description(fn (StockReplenishmentRequest $record): string => collect([
                    filled($record->color) ? __('invoices.color').': '.$record->color : null,
                    filled($record->size) ? __('invoices.size').': '.$record->size : null,
                ])->filter()->implode(' / '))->wrap(),
            TextColumn::make('location.name')->label(__('pos.fields.branch'))->sortable(),
            TextColumn::make('available_quantity')->label(__('pos.stock_requests.available_at_request'))->formatStateUsing(fn ($state): string => QuantityFormatter::format($state))->alignEnd(),
            TextColumn::make('requested_quantity')->label(__('pos.stock_requests.requested_quantity'))->formatStateUsing(fn ($state): string => QuantityFormatter::format($state))->alignEnd(),
            TextColumn::make('approved_quantity')->label(__('pos.stock_requests.approved_quantity'))->formatStateUsing(fn ($state): string => QuantityFormatter::format($state))->placeholder('—')->alignEnd(),
            TextColumn::make('requestedBy.name')->label(__('pos.stock_requests.requested_by'))->sortable(),
            TextColumn::make('status')->label(__('pos.stock_requests.status'))->badge()
                ->formatStateUsing(fn (string $state): string => __('pos.stock_requests.statuses.'.$state))
                ->color(fn (string $state): string => match ($state) {
                    'approved', 'fulfilled' => 'success', 'rejected' => 'danger', default => 'warning',
                }),
            TextColumn::make('requested_at')->label(__('pos.stock_requests.requested_at'))->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('notes')->label(__('pos.fields.notes'))->limit(48)->wrap()->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            SelectFilter::make('status')->label(__('pos.stock_requests.status'))->options(static::statusOptions()),
            SelectFilter::make('location_id')->label(__('pos.fields.branch'))->options(fn (): array => app(InventoryAccess::class)
                ->locations(auth()->user(), InventoryPermissions::REPLENISHMENT_REQUESTS_LIST)
                ->where('type', 'branch')->orderBy('name')->pluck('name', 'id')->all()),
            Filter::make('requested_at')->label(__('pos.stock_requests.requested_at'))->schema([
                DatePicker::make('from')->label(__('From')), DatePicker::make('until')->label(__('Until')),
            ])->columns(2)->query(fn (Builder $query, array $data): Builder => $query
                ->when($data['from'] ?? null, fn (Builder $query, $date): Builder => $query->whereDate('requested_at', '>=', $date))
                ->when($data['until'] ?? null, fn (Builder $query, $date): Builder => $query->whereDate('requested_at', '<=', $date))),
        ])->columnManagerTriggerAction(fn (Action $action): Action => $action
            ->label(__('pos.stock_requests.column_visibility'))
            ->icon(Heroicon::OutlinedTableCells))
            ->recordActions(ActionMenu::forTable([
                ViewAction::make()->visible(fn (StockReplenishmentRequest $record): bool => static::canView($record)),
                ...static::workflowActions(),
            ]))->recordActionsPosition(RecordActionsPosition::BeforeColumns)
            ->recordUrl(fn (StockReplenishmentRequest $record): ?string => static::canView($record) ? static::getUrl('view', ['record' => $record]) : null)
            ->toolbarActions([])->defaultSort('requested_at', 'desc')->paginationPageOptions([25, 50, 100]);
    }

    /** @return array<Action> */
    public static function workflowActions(): array
    {
        return [
            Action::make('approve')->label(__('pos.stock_requests.actions.approve'))->icon(Heroicon::OutlinedCheckCircle)->color('success')
                ->visible(fn (StockReplenishmentRequest $record): bool => $record->status === 'pending'
                    && app(InventoryAccess::class)->allows(auth()->user(), InventoryPermissions::REPLENISHMENT_REQUESTS_APPROVE, (int) $record->location_id))
                ->schema([
                    TextInput::make('approved_quantity')->label(__('pos.stock_requests.approved_quantity'))->required()->type('number')->step('1')->integer()->minValue(1)->inputMode('numeric')
                        ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state))
                        ->maxValue(fn (StockReplenishmentRequest $record): string => $record->requested_quantity),
                    Textarea::make('approval_notes')->label(__('pos.stock_requests.approval_notes'))->maxLength(16000),
                ])->fillForm(fn (StockReplenishmentRequest $record): array => ['approved_quantity' => $record->requested_quantity])
                ->requiresConfirmation()->action(fn (StockReplenishmentRequest $record, array $data) => app(StockReplenishmentWorkflow::class)->approve(
                    auth()->user(), (int) $record->id, $data['approved_quantity'], $data['approval_notes'] ?? null,
                )),
            Action::make('reject')->label(__('pos.stock_requests.actions.reject'))->icon(Heroicon::OutlinedXCircle)->color('danger')
                ->visible(fn (StockReplenishmentRequest $record): bool => $record->status === 'pending'
                    && app(InventoryAccess::class)->allows(auth()->user(), InventoryPermissions::REPLENISHMENT_REQUESTS_REJECT, (int) $record->location_id))
                ->schema([Textarea::make('rejection_reason')->label(__('pos.stock_requests.rejection_reason'))->required()->maxLength(16000)])
                ->requiresConfirmation()->action(fn (StockReplenishmentRequest $record, array $data) => app(StockReplenishmentWorkflow::class)->reject(
                    auth()->user(), (int) $record->id, $data['rejection_reason'],
                )),
            Action::make('linkTransfer')->label(__('pos.stock_requests.actions.link_transfer'))->icon(Heroicon::OutlinedLink)
                ->visible(fn (StockReplenishmentRequest $record): bool => in_array($record->status, ['approved', 'fulfilled'], true) && static::canView($record))
                ->schema([
                    Select::make('stock_transfer_id')->label(__('Stock Transfer'))->required()->searchable()
                        ->options(fn (StockReplenishmentRequest $record): array => app(StockTransferAccess::class)->scope(
                            StockTransfer::query(), auth()->user(), StockTransferPermissions::VIEW,
                        )->where('to_location_id', $record->location_id)->where('status', '!=', 'cancelled')
                            ->whereHas('items', fn (Builder $query): Builder => $query->where('variant_id', $record->variant_id))
                            ->whereDoesntHave('stockReplenishmentRequests')->orderByDesc('id')->pluck('transfer_number', 'id')->all()),
                ])->action(fn (StockReplenishmentRequest $record, array $data) => app(StockReplenishmentWorkflow::class)->linkTransfer(
                    auth()->user(), (int) $record->id, (int) $data['stock_transfer_id'],
                )),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockReplenishmentRequests::route('/'),
            'view' => ViewStockReplenishmentRequest::route('/{record}'),
        ];
    }

    private static function imagePath(StockReplenishmentRequest $record): ?string
    {
        return collect([$record->variant_image_path, $record->product_image_path])
            ->first(fn (?string $path): bool => filled($path) && Storage::disk('public')->exists($path));
    }

    /** @return array<string, string> */
    private static function statusOptions(): array
    {
        return collect(['pending', 'approved', 'rejected', 'fulfilled'])
            ->mapWithKeys(fn (string $status): array => [$status => __('pos.stock_requests.statuses.'.$status)])->all();
    }
}

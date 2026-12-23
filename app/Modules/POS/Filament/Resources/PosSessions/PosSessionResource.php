<?php

namespace App\Modules\POS\Filament\Resources\PosSessions;

use App\Filament\ActionMenu;
use App\Models\MoneyFormatter;
use App\Modules\AccessManagement\Models\User;
use App\Modules\POS\Models\PosCashMovement;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Services\PosAccess;
use App\Modules\POS\Services\PosCashMovementService;
use App\Modules\POS\Services\PosPermissions;
use App\Modules\POS\Services\PosShiftService;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PosSessionResource extends Resource
{
    protected static ?string $model = PosSession::class;

    protected static ?string $recordRouteKeyName = 'uuid';

    protected static ?string $recordTitleAttribute = 'display_code';

    protected static bool $isGloballySearchable = false;

    protected static ?int $navigationSort = 72;

    public static function getNavigationGroup(): string
    {
        return __('pos.navigation_group');
    }

    public static function getNavigationLabel(): string
    {
        return __('pos.shifts');
    }

    public static function getModelLabel(): string
    {
        return __('pos.shift');
    }

    public static function getPluralModelLabel(): string
    {
        return __('pos.shifts');
    }

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(PosAccess::class)->can($user, PosPermissions::VIEW);
    }

    public static function getEloquentQuery(): Builder
    {
        $locationId = (int) getPermissionsTeamId();
        app(PosAccess::class)->authorize(auth()->user(), PosPermissions::VIEW, $locationId);

        return parent::getEloquentQuery()
            ->where('location_id', $locationId)
            ->with([
                'openedBy:id,name',
                'closedBy:id,name',
                'closingApprovedBy:id,name',
                'posDevice:id,device_code,name',
                'location:id,name,code',
                'cashTreasuryAccount:id,name',
            ])
            ->withCount(['transactions as incomplete_transactions_count' => fn (Builder $query) => $query
                ->whereIn('sync_status', ['received', 'processing'])]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('pos.sections.session_overview'))
                ->icon('heroicon-o-briefcase')
                ->columns(['default' => 1, 'md' => 2])
                ->extraAttributes(['class' => 'fox-pos-session-hero'])
                ->schema([
                    TextEntry::make('display_code')
                        ->label(__('pos.fields.shift_number'))
                        ->weight('bold')
                        ->copyable(),
                    TextEntry::make('status')
                        ->label(__('pos.fields.status'))
                        ->badge()
                        ->formatStateUsing(fn (string $state): string => __('pos.status.'.$state))
                        ->color(fn (string $state): string => match ($state) {
                            'open', 'closed' => 'success',
                            'closing' => 'warning',
                            default => 'gray',
                        }),
                ]),
            Grid::make(['default' => 1, 'lg' => 2])->columnSpanFull()->schema([
                Section::make(__('pos.sections.session_details'))
                    ->icon('heroicon-o-user-group')
                    ->columns(['default' => 1, 'sm' => 2])
                    ->schema([
                        TextEntry::make('openedBy.name')->label(__('pos.fields.cashier')),
                        TextEntry::make('location.name')->label(__('pos.fields.branch')),
                        TextEntry::make('posDevice.device_code')->label(__('pos.fields.device_code')),
                        TextEntry::make('cashTreasuryAccount.name')->label(__('pos.fields.cash_drawer'))->placeholder('—'),
                    ]),
                Section::make(__('pos.sections.session_timeline'))
                    ->icon('heroicon-o-calendar-days')
                    ->columns(['default' => 1, 'sm' => 2])
                    ->schema([
                        TextEntry::make('opened_at')->label(__('pos.fields.opened_at'))->dateTime(),
                        TextEntry::make('closing_started_at')->label(__('pos.fields.closing_started_at'))->dateTime()->placeholder('—'),
                        TextEntry::make('closed_at')->label(__('pos.fields.closed_at'))->dateTime()->placeholder('—'),
                        TextEntry::make('closedBy.name')->label(__('pos.fields.closed_by'))->placeholder('—'),
                        TextEntry::make('closing_approved_at')->label(__('pos.fields.approved_at'))->dateTime()->placeholder('—'),
                        TextEntry::make('closingApprovedBy.name')->label(__('pos.fields.approved_by'))->placeholder('—'),
                    ]),
                Section::make(__('pos.sections.cash_summary'))
                    ->icon('heroicon-o-banknotes')
                    ->columns(['default' => 1, 'sm' => 2])
                    ->extraAttributes(['class' => 'fox-pos-financial-section'])
                    ->schema([
                        TextEntry::make('opening_cash')->label(__('pos.fields.opening_cash'))
                            ->formatStateUsing(fn (?string $state, PosSession $record): string => MoneyFormatter::precise($state, $record->currency ?: 'EGP')),
                        TextEntry::make('expected_cash')->label(__('pos.fields.expected_cash'))
                            ->formatStateUsing(fn (?string $state, PosSession $record): string => MoneyFormatter::precise($state, $record->currency ?: 'EGP')),
                        TextEntry::make('counted_cash')->label(__('pos.fields.counted_cash'))
                            ->formatStateUsing(fn (?string $state, PosSession $record): string => MoneyFormatter::precise($state, $record->currency ?: 'EGP')),
                        TextEntry::make('cash_difference')->label(__('pos.fields.cash_difference'))
                            ->formatStateUsing(fn (?string $state, PosSession $record): string => MoneyFormatter::precise($state, $record->currency ?: 'EGP')),
                    ]),
                Section::make(__('pos.sections.closing_details'))
                    ->icon('heroicon-o-clipboard-document-check')
                    ->columns(['default' => 1, 'sm' => 2])
                    ->schema([
                        TextEntry::make('cash_difference_reason')->label(__('pos.fields.difference_reason'))->placeholder('—')->columnSpanFull(),
                        TextEntry::make('incomplete_transactions_count')
                            ->label(__('pos.fields.incomplete_transactions'))
                            ->badge()
                            ->color(fn (int $state): string => $state > 0 ? 'warning' : 'success'),
                        TextEntry::make('notes')->label(__('pos.fields.notes'))->placeholder('—')->columnSpanFull(),
                    ]),
                Section::make(__('pos.sections.cash_movement_history'))
                    ->icon('heroicon-o-arrows-right-left')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('cash_movement_history')
                            ->hiddenLabel()
                            ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                            ->placeholder(__('pos.fields.no_cash_movements'))
                            ->state(fn (PosSession $record) => PosCashMovement::query()
                                ->where('pos_session_id', $record->id)
                                ->with(['createdBy:id,name', 'treasuryOperation:id,uuid'])
                                ->orderByDesc('occurred_at')
                                ->orderByDesc('id')
                                ->limit(100)
                                ->get())
                            ->schema([
                                TextEntry::make('movement_type')->label(__('pos.fields.movement_type'))
                                    ->formatStateUsing(fn (string $state): string => __('pos.movement_types.'.$state)),
                                TextEntry::make('reference_number')->label(__('pos.fields.movement_reference'))->copyable(),
                                TextEntry::make('reason')->label(__('pos.fields.reason')),
                                TextEntry::make('amount')->label(__('pos.fields.amount'))
                                    ->formatStateUsing(fn (?string $state): string => MoneyFormatter::precise($state)),
                                TextEntry::make('createdBy.name')->label(__('pos.fields.cashier')),
                                TextEntry::make('occurred_at')->label(__('pos.fields.opened_at'))->dateTime(),
                                TextEntry::make('treasuryOperation.uuid')->label(__('pos.fields.treasury_reference'))->copyable(),
                            ]),
                    ]),
            ]),
        ])->columns(1);
    }

    public static function closeAction(): Action
    {
        return Action::make('closeShift')
            ->label(__('pos.actions.close_shift'))
            ->button()
            ->color('danger')
            ->visible(fn (PosSession $record): bool => in_array($record->status, ['open', 'closing'], true)
                && app(PosAccess::class)->can(auth()->user(), PosPermissions::SHIFTS_CLOSE)
                && ((int) $record->opened_by === (int) auth()->id()
                    || app(PosAccess::class)->can(auth()->user(), PosPermissions::SHIFTS_APPROVE)))
            ->schema(function (PosSession $record): array {
                $service = app(PosShiftService::class);
                $expectedCash = $service->expectedClosingCash(auth()->user(), (int) $record->id);
                $tenders = $service->expectedTenders(auth()->user(), (int) $record->id);

                return [
                    Hidden::make('closing_key')
                        ->default($record->closing_key ?? (string) Str::uuid7())
                        ->required(),
                    Section::make(__('pos.sections.drawer_reconciliation'))->schema([
                        TextInput::make('counted_cash')
                            ->label(__('pos.fields.counted_cash'))
                            ->helperText(fn (PosSession $record): string => __('pos.fields.closing_cash_help', [
                                'expected' => MoneyFormatter::amount($expectedCash),
                                'opening' => MoneyFormatter::amount($record->opening_cash),
                            ]))
                            ->inputMode('decimal')
                            ->live(debounce: 300)
                            ->extraInputAttributes(fn (Get $get): array => static::differenceAttributes(static::closingDifference($get('counted_cash'), $expectedCash)))
                            ->required(),
                        TextEntry::make('drawer_difference')->label(__('pos.fields.cash_difference'))
                            ->state(fn (Get $get): ?string => static::closingDifference($get('counted_cash'), $expectedCash))
                            ->formatStateUsing(fn (?string $state): string => MoneyFormatter::precise($state))
                            ->color(fn (?string $state): string => static::hasDifference($state) ? 'danger' : 'gray'),
                    ]),
                    Section::make(__('pos.sections.payment_reconciliation'))->schema([
                        ...array_map(
                            fn (array $tender): Section => Section::make($tender['name'])->columns(['default' => 1, 'sm' => 2])->schema([
                                TextEntry::make('collections_'.$tender['payment_method_id'])->label(__('pos.fields.collections'))
                                    ->state(MoneyFormatter::precise($tender['collections'])),
                                TextEntry::make('refunds_'.$tender['payment_method_id'])->label(__('pos.fields.refunds'))
                                    ->state(MoneyFormatter::precise($tender['refunds'])),
                                TextEntry::make('expected_'.$tender['payment_method_id'])->label(__('pos.fields.expected_net'))
                                    ->state(MoneyFormatter::precise($tender['expected_amount'])),
                                TextInput::make('tender_counts.'.$tender['payment_method_id'])
                                    ->label(__('pos.fields.declared_net'))
                                    ->inputMode('decimal')
                                    ->live(debounce: 300)
                                    ->extraInputAttributes(fn (Get $get): array => static::differenceAttributes(static::closingDifference($get('tender_counts.'.$tender['payment_method_id']), $tender['expected_amount'])))
                                    ->required(),
                                TextEntry::make('difference_'.$tender['payment_method_id'])->label(__('pos.fields.net_difference'))
                                    ->state(fn (Get $get): ?string => static::closingDifference($get('tender_counts.'.$tender['payment_method_id']), $tender['expected_amount']))
                                    ->formatStateUsing(fn (?string $state): string => MoneyFormatter::precise($state))
                                    ->color(fn (?string $state): string => static::hasDifference($state) ? 'danger' : 'gray'),
                            ]),
                            $tenders,
                        ),
                    ]),
                    Textarea::make('difference_reason')
                        ->label(__('pos.fields.difference_reason'))
                        ->required(fn (Get $get): bool => static::closingHasDifference($get, $expectedCash, $tenders))
                        ->validationMessages(['required' => __('pos.validation.discrepancy_reason_required')])
                        ->helperText(__('pos.fields.difference_reason_help'))
                        ->maxLength(16000),
                    Textarea::make('notes')->label(__('pos.fields.notes'))->maxLength(16000),
                ];
            })
            ->action(function (Action $action, PosSession $record, array $data): void {
                $closingKey = (string) Arr::pull($data, 'closing_key');
                try {
                    $session = app(PosShiftService::class)->close(auth()->user(), (int) $record->id, $data, $closingKey);
                } catch (ValidationException $exception) {
                    Notification::make()->title(__('pos.notifications.shift_close_failed'))
                        ->body(collect($exception->errors())->flatten()->implode(' '))
                        ->danger()->persistent()->send();
                    $livewire = $action->getLivewire();
                    $statePath = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                    $errors = [];
                    foreach ($exception->errors() as $field => $messages) {
                        $errors[$statePath.'.'.$field] = $messages;
                    }
                    throw ValidationException::withMessages($errors);
                }
                $record->refresh();
                if ($session->status === 'closed') {
                    Notification::make()->title(__('pos.notifications.shift_closed'))->success()->send();

                    return;
                }
                Notification::make()->title(__('pos.notifications.closing_pending'))->warning()->send();
            });
    }

    private static function closingDifference(mixed $declared, string $expected): ?string
    {
        if ((! is_string($declared) && ! is_int($declared)) || ! preg_match('/^-?\d+(?:\.\d+)?$/D', (string) $declared)) {
            return null;
        }
        try {
            return (string) BigDecimal::of((string) $declared)->toScale(4, RoundingMode::Unnecessary)->minus($expected);
        } catch (MathException) {
            return null;
        }
    }

    private static function hasDifference(?string $difference): bool
    {
        return $difference !== null && ! BigDecimal::of($difference)->isZero();
    }

    /** @return array<string, string> */
    private static function differenceAttributes(?string $difference): array
    {
        return ['dir' => 'ltr', 'style' => static::hasDifference($difference) ? 'box-shadow: inset 0 0 0 1px var(--danger-500);' : '', 'data-discrepancy' => static::hasDifference($difference) ? 'true' : 'false'];
    }

    /** @param list<array{payment_method_id: int, expected_amount: string}> $tenders */
    private static function closingHasDifference(Get $get, string $expectedCash, array $tenders): bool
    {
        if (static::hasDifference(static::closingDifference($get('counted_cash'), $expectedCash))) {
            return true;
        }
        foreach ($tenders as $tender) {
            if (static::hasDifference(static::closingDifference($get('tender_counts.'.$tender['payment_method_id']), $tender['expected_amount']))) {
                return true;
            }
        }

        return false;
    }

    public static function approveAction(): Action
    {
        return Action::make('approveClosing')
            ->label(__('pos.actions.approve_closing'))
            ->visible(fn (PosSession $record): bool => $record->status === 'closing'
                && $record->expected_cash !== null
                && app(PosAccess::class)->can(auth()->user(), PosPermissions::SHIFTS_APPROVE))
            ->schema([
                Textarea::make('reason')->label(__('pos.fields.approval_reason'))->required()->maxLength(16000),
            ])
            ->requiresConfirmation()
            ->action(function (PosSession $record, array $data): void {
                app(PosShiftService::class)->approveClosing(auth()->user(), (int) $record->id, $data['reason']);
                Notification::make()->title(__('pos.notifications.shift_closed'))->success()->send();
            });
    }

    public static function cashMovementAction(): Action
    {
        return Action::make('cashMovement')
            ->label(__('pos.actions.cash_movement'))
            ->visible(fn (PosSession $record): bool => $record->status === 'open'
                && app(PosAccess::class)->can(auth()->user(), PosPermissions::CASH_MOVEMENTS))
            ->schema([
                Hidden::make('idempotency_key')->default(fn (): string => (string) Str::uuid7())->required(),
                Select::make('movement_type')->label(__('pos.fields.movement_type'))
                    ->options([
                        'cash_in' => __('pos.movement_types.cash_in'),
                        'cash_out' => __('pos.movement_types.cash_out'),
                        'cash_drop' => __('pos.movement_types.cash_drop'),
                    ])->required(),
                TextInput::make('amount')->label(__('pos.fields.amount'))->inputMode('decimal')->required(),
                Textarea::make('reason')->label(__('pos.fields.reason'))->required()->maxLength(191),
            ])
            ->action(function (PosSession $record, array $data): void {
                app(PosCashMovementService::class)->post(
                    auth()->user(),
                    (int) $record->id,
                    $data['movement_type'],
                    $data['amount'],
                    $data['reason'],
                    $data['idempotency_key'],
                );
                Notification::make()->title(__('pos.notifications.cash_movement_posted'))->success()->send();
            });
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('display_code')->label(__('pos.fields.shift_number'))->searchable()->sortable(),
            TextColumn::make('status')->label(__('pos.fields.status'))->badge()->sortable(),
            TextColumn::make('openedBy.name')->label(__('pos.fields.cashier'))->searchable()->sortable(),
            TextColumn::make('location.name')->label(__('pos.fields.branch'))->searchable(),
            TextColumn::make('posDevice.device_code')->label(__('pos.fields.device_code'))->searchable()->sortable(),
            TextColumn::make('cashTreasuryAccount.name')->label(__('pos.fields.cash_drawer')),
            TextColumn::make('opening_cash')->label(__('pos.fields.opening_cash'))->formatStateUsing(fn (?string $state): string => MoneyFormatter::precise($state)),
            TextColumn::make('expected_cash')->label(__('pos.fields.expected_cash'))->placeholder('—')->formatStateUsing(fn (?string $state): string => MoneyFormatter::precise($state)),
            TextColumn::make('counted_cash')->label(__('pos.fields.counted_cash'))->placeholder('—')->formatStateUsing(fn (?string $state): string => MoneyFormatter::precise($state)),
            TextColumn::make('cash_difference')->label(__('pos.fields.cash_difference'))->placeholder('—')->formatStateUsing(fn (?string $state): string => MoneyFormatter::precise($state)),
            TextColumn::make('late_reconciliation')->label(__('pos.fields.late_reconciliation'))
                ->state(function (PosSession $record): string {
                    if ($record->status !== 'closed') {
                        return '—';
                    }
                    $summary = app(PosShiftService::class)->lateReconciliation(auth()->user(), (int) $record->id);

                    return $summary['late_sales'] === 0 ? '—' : __('pos.late_summary', [
                        'count' => $summary['late_sales'], 'amount' => MoneyFormatter::amount($summary['late_amount']), 'difference' => MoneyFormatter::amount($summary['cash_difference']),
                    ]).($summary['requires_review'] ? ' · '.__('pos.late_review_required') : '');
                })->wrap(),
            TextColumn::make('incomplete_transactions_count')->label(__('pos.fields.incomplete_transactions'))->numeric(),
            TextColumn::make('opened_at')->label(__('pos.fields.opened_at'))->dateTime()->sortable(),
            TextColumn::make('closed_at')->label(__('pos.fields.closed_at'))->dateTime()->placeholder('—')->sortable(),
        ])->filters([
            SelectFilter::make('status')->label(__('pos.fields.status'))
                ->options(['open' => __('pos.status.open'), 'closing' => __('pos.status.closing'), 'closed' => __('pos.status.closed')]),
        ])->recordAction(null)
            ->recordActions(ActionMenu::forTable([
                ViewAction::make(),
                static::cashMovementAction(),
                static::closeAction(),
                static::approveAction(),
            ]))->toolbarActions([])->defaultSort('opened_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPosSessions::route('/'),
            'view' => Pages\ViewPosSession::route('/{record}'),
        ];
    }
}

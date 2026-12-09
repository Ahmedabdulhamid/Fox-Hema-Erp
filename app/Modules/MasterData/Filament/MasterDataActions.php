<?php

namespace App\Modules\MasterData\Filament;

use App\Modules\AccessManagement\Models\User;
use App\Modules\MasterData\Models\MasterDataOperation;
use App\Modules\MasterData\Services\MasterDataManager;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Livewire\Component;

class MasterDataActions
{
    public static function headerActions(string $resource): array
    {
        $excelActions = [
            Action::make('importMasterData')->label(__('Import Excel'))->icon('heroicon-o-arrow-up-tray')
                ->visible(fn (): bool => self::can($resource, 'import'))
                ->form([
                    Select::make('mode')->label(__('Import mode'))
                        ->options(['create_only' => __('Create only'), 'update_existing' => __('Update existing'), 'create_or_update' => __('Create or update')])
                        ->default('create_or_update')->required(),
                    FileUpload::make('file')->label(__('Excel file'))->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    ])->storeFiles(false)->maxSize(10240)->required(),
                ])
                ->action(function (array $data) use ($resource): void {
                    try {
                        app(MasterDataManager::class)->submitImport(auth()->user(), $resource, $data['file'], $data['mode']);
                        Notification::make()->title(__('master_data.queued'))->success()->send();
                    } catch (\Throwable $exception) {
                        Log::warning('Master data import could not be queued.', ['resource' => $resource, 'exception' => $exception]);
                        Notification::make()->title(__('master_data.failed'))->body(__('master_data.try_again'))->danger()->send();
                    }
                }),
            Action::make('exportMasterData')->label(__('Export Excel'))->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => self::can($resource, 'export'))
                ->form([
                    Select::make('locale')->label(__('master_data.template_language'))
                        ->options(['ar' => __('master_data.arabic'), 'en' => __('master_data.english')])
                        ->default(in_array(app()->getLocale(), ['ar', 'en'], true) ? app()->getLocale() : 'en')
                        ->required(),
                ])
                ->action(function (array $data) use ($resource): void {
                    app(MasterDataManager::class)->submitExport(auth()->user(), $resource, locale: $data['locale']);
                    Notification::make()->title(__('master_data.queued'))->success()->send();
                }),
            Action::make('exportFilteredMasterData')->label(__('master_data.Export filtered'))->icon('heroicon-o-funnel')
                ->visible(fn (): bool => self::can($resource, 'export'))
                ->form([
                    Select::make('locale')->label(__('master_data.template_language'))
                        ->options(['ar' => __('master_data.arabic'), 'en' => __('master_data.english')])
                        ->default(in_array(app()->getLocale(), ['ar', 'en'], true) ? app()->getLocale() : 'en')
                        ->required(),
                ])
                ->action(function (array $data, Component $livewire) use ($resource): void {
                    abort_unless($livewire instanceof HasTable, 403);
                    $table = $livewire->getTable();
                    $searchFields = [];
                    $columnSearchFields = [];
                    foreach ($table->getVisibleColumns() as $column) {
                        if ($column->isGloballySearchable()) {
                            $searchFields[] = $column->getName();
                        }
                        if ($column->isIndividuallySearchable()) {
                            $columnSearchFields[] = $column->getName();
                        }
                    }
                    app(MasterDataManager::class)->submitExport(
                        auth()->user(),
                        $resource,
                        null,
                        [
                            'filters' => $livewire->getTableFiltersForm()->getState(),
                            'column_searches' => method_exists($livewire, 'getTableColumnSearches')
                                ? $livewire->getTableColumnSearches()
                                : [],
                            'column_search_fields' => $columnSearchFields,
                            'search_fields' => $searchFields,
                            'split_search_terms' => $table->shouldSplitSearchTerms(),
                        ],
                        $livewire->getTableSearch(),
                        'filtered',
                        $data['locale'],
                    );
                    Notification::make()->title(__('master_data.queued'))->success()->send();
                }),
            Action::make('downloadMasterDataTemplate')->label(__('Download template'))->icon('heroicon-o-document-arrow-down')
                ->visible(fn (): bool => self::can($resource, 'template'))
                ->form([
                    Select::make('locale')->label(__('master_data.template_language'))
                        ->options(['ar' => __('master_data.arabic'), 'en' => __('master_data.english')])
                        ->default(in_array(app()->getLocale(), ['ar', 'en'], true) ? app()->getLocale() : 'en')
                        ->required(),
                ])
                ->action(fn (array $data) => redirect()->route('master-data.download', [
                    'resource' => $resource,
                    'kind' => 'template',
                    'locale' => $data['locale'],
                ])),
            Action::make('masterDataHistory')->label(__('Operation history'))->icon('heroicon-o-clock')
                ->visible(fn (): bool => self::can($resource, 'history'))
                ->modalContent(function () use ($resource) {
                    app(MasterDataManager::class)->purgeExpired();
                    $operations = MasterDataOperation::query()
                        ->where('resource', $resource)
                        ->where('actor_id', auth()->id())
                        ->when(! self::can($resource, 'import'), fn ($query) => $query->where('operation', 'export'))
                        ->when(! self::can($resource, 'export'), fn ($query) => $query->where('operation', 'import'))
                        ->latest('id')->limit(20)->get();

                    return view('master-data.history', compact('operations'));
                })
                ->modalSubmitAction(false)->modalCancelActionLabel(__('Close')),
        ];

        return [
            ActionGroup::make($excelActions)
                ->label(__('Excel'))
                ->icon('heroicon-o-table-cells')
                ->visible(fn (): bool => self::can($resource, 'import')
                    || self::can($resource, 'export')
                    || self::can($resource, 'template')
                    || self::can($resource, 'history'))
                ->button(),
        ];
    }

    public static function bulkActions(string $resource): array
    {
        return [
            BulkAction::make('exportSelectedMasterData')->label(__('Export selected'))->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => self::can($resource, 'export'))
                ->fetchSelectedRecords(false)
                ->form([
                    Select::make('locale')->label(__('master_data.template_language'))
                        ->options(['ar' => __('master_data.arabic'), 'en' => __('master_data.english')])
                        ->default(in_array(app()->getLocale(), ['ar', 'en'], true) ? app()->getLocale() : 'en')
                        ->required(),
                ])
                ->action(function (array $data, Collection $records) use ($resource): void {
                    app(MasterDataManager::class)->submitExport(
                        auth()->user(),
                        $resource,
                        $records->map(fn (mixed $id): int => (int) $id)->all(),
                        selectionType: 'selected',
                        locale: $data['locale'],
                    );
                    Notification::make()->title(__('master_data.queued'))->success()->send();
                })
                ->deselectRecordsAfterCompletion(),
        ];
    }

    private static function can(string $resource, string $operation): bool
    {
        /** @var User|null $actor */
        $actor = auth()->user();
        if (! $actor) {
            return false;
        }
        $prefix = match ($resource) {
            'brands' => 'products.brands',
            'categories' => 'products.categories',
            'sizes' => 'products.sizes',
            'colors' => 'products.colors',
            'suppliers' => 'purchasing.suppliers',
            'taxes' => 'taxes',
            'discounts' => 'discounts',
        };
        $isSuperAdmin = $actor->isGlobalSuperAdmin();
        $canView = $isSuperAdmin || $actor->hasPermissionTo($prefix.'.view');
        $canImport = $isSuperAdmin || $actor->hasPermissionTo($prefix.'.import');
        $canExport = $isSuperAdmin || $actor->hasPermissionTo($prefix.'.export');

        return match ($operation) {
            'import' => $canView && $canImport,
            'export' => $canView && $canExport,
            'history' => $canView && ($canImport || $canExport),
            'template' => $canView,
        };
    }
}

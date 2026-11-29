<?php

namespace App\Modules\Purchasing\Filament;

use App\Modules\AccessManagement\Models\User;
use App\Modules\Purchasing\Models\PurchaseOrderExcelOperation;
use App\Modules\Purchasing\Services\PurchaseOrderExcelManager;
use App\Modules\Purchasing\Services\PurchasingAccess;
use App\Modules\Purchasing\Services\PurchasingPermissions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Contracts\HasTable;
use Livewire\Component;

class PurchaseOrderExcelActions
{
    public static function headerActions(): array
    {
        return [ActionGroup::make([
            Action::make('importPurchaseOrders')->label(__('Import Excel'))->icon('heroicon-o-arrow-up-tray')
                ->visible(fn (): bool => self::canImport())->requiresConfirmation()
                ->modalHeading(__('Import and automatically receive purchase orders?'))
                ->modalDescription(__('Every valid purchase order will be confirmed and fully received. Stock and inventory costing will be updated. No vendor bill or payment will be created.'))
                ->schema([FileUpload::make('file')->label(__('Excel file'))->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->storeFiles(false)->maxSize(config('purchase-order-excel.max_file_kb'))->required()])
                ->action(function (array $data): void {
                    app(PurchaseOrderExcelManager::class)->submitImport(auth()->user(), $data['file']);
                    Notification::make()->title(__('Purchase order import queued'))->success()->send();
                }),
            Action::make('purchaseOrderTemplate')->label(__('Download template'))->icon('heroicon-o-document-arrow-down')
                ->visible(fn (): bool => self::canImport())->schema([Select::make('locale')->label(__('Language'))->options(['ar' => 'العربية', 'en' => 'English'])->default(app()->getLocale() === 'ar' ? 'ar' : 'en')->required()])
                ->action(fn (array $data) => redirect()->route('purchase-orders.excel.download', ['kind' => 'template', 'locale' => $data['locale']])),
            Action::make('exportPurchaseOrders')->label(__('Export Excel'))->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => self::canExport())
                ->schema([
                    Select::make('locale')->label(__('Language'))->options(['ar' => 'العربية', 'en' => 'English'])->default(app()->getLocale() === 'ar' ? 'ar' : 'en')->required(),
                ])
                ->action(function (array $data): void {
                    app(PurchaseOrderExcelManager::class)->submitExport(auth()->user(), locale: $data['locale']);
                    Notification::make()->title(__('Purchase order export queued'))->success()->send();
                }),
            Action::make('exportFilteredPurchaseOrders')->label(__('Export filtered records'))->icon('heroicon-o-funnel')
                ->visible(fn (): bool => self::canExport())
                ->schema([
                    Select::make('locale')->label(__('Language'))->options(['ar' => 'العربية', 'en' => 'English'])->default(app()->getLocale() === 'ar' ? 'ar' : 'en')->required(),
                ])
                ->action(function (array $data, Component $livewire): void {
                    abort_unless($livewire instanceof HasTable, 403);
                    app(PurchaseOrderExcelManager::class)->submitExport(auth()->user(), $livewire->getFilteredTableQuery()->pluck('purchase_orders.id')->all(), $data['locale']);
                    Notification::make()->title(__('Purchase order export queued'))->success()->send();
                }),
            Action::make('purchaseOrderExcelHistory')->label(__('Operation history'))->icon('heroicon-o-clock')
                ->visible(fn (): bool => self::canImport() || self::canExport())
                ->modalContent(fn () => view('purchasing.purchase-order-excel-history', ['operations' => PurchaseOrderExcelOperation::where('actor_id', auth()->id())->latest()->limit(20)->get()]))
                ->modalSubmitAction(false),
        ])->label(__('Excel'))->icon('heroicon-o-table-cells')->button()];
    }

    public static function bulkActions(): array
    {
        return [BulkAction::make('exportSelectedPurchaseOrders')->label(__('Export selected'))->icon('heroicon-o-arrow-down-tray')
            ->visible(fn (): bool => self::canExport())
            ->form([
                Select::make('locale')->label(__('Language'))->options(['ar' => 'العربية', 'en' => 'English'])->default(app()->getLocale() === 'ar' ? 'ar' : 'en')->required(),
            ])
            ->action(function (array $data, $records): void {
                app(PurchaseOrderExcelManager::class)->submitExport(auth()->user(), $records->pluck('id')->all(), $data['locale']);
                Notification::make()->title(__('Purchase order export queued'))->success()->send();
            })->deselectRecordsAfterCompletion()];
    }

    private static function canImport(): bool
    {
        /** @var User|null $actor */
        $actor = auth()->user();
        if (! $actor) {
            return false;
        }

        return collect([PurchasingPermissions::ORDERS_VIEW, PurchasingPermissions::ORDERS_IMPORT, PurchasingPermissions::ORDERS_CREATE, PurchasingPermissions::ORDERS_CONFIRM, PurchasingPermissions::RECEIPTS_VIEW, PurchasingPermissions::RECEIPTS_CREATE, PurchasingPermissions::RECEIPTS_UPDATE, PurchasingPermissions::RECEIPTS_POST])
            ->every(fn (string $permission): bool => app(PurchasingAccess::class)->allows($actor, $permission));
    }

    private static function canExport(): bool
    {
        $actor = auth()->user();

        return $actor && app(PurchasingAccess::class)->allows($actor, PurchasingPermissions::ORDERS_VIEW) && app(PurchasingAccess::class)->allows($actor, PurchasingPermissions::ORDERS_EXPORT);
    }
}

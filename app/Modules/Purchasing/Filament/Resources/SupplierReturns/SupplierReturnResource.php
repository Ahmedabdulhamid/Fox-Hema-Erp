<?php

namespace App\Modules\Purchasing\Filament\Resources\SupplierReturns;

use App\Modules\Purchasing\Filament\Resources\SupplierReturns\Pages\CreateSupplierReturn;
use App\Modules\Purchasing\Filament\Resources\SupplierReturns\Pages\ListSupplierReturns;
use App\Modules\Purchasing\Filament\Resources\SupplierReturns\Pages\ViewSupplierReturn;
use App\Modules\Purchasing\Filament\Resources\SupplierReturns\Schemas\SupplierReturnForm;
use App\Modules\Purchasing\Filament\Resources\SupplierReturns\Schemas\SupplierReturnInfolist;
use App\Modules\Purchasing\Filament\Resources\SupplierReturns\Tables\SupplierReturnsTable;
use App\Modules\Purchasing\Models\SupplierReturn;
use App\Modules\Purchasing\Services\PurchasingAccess;
use App\Modules\Purchasing\Services\PurchasingPermissions;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SupplierReturnResource extends Resource
{
    protected static ?string $model = SupplierReturn::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $recordRouteKeyName = 'uuid';

    protected static ?string $recordTitleAttribute = 'return_number';

    public static function getNavigationGroup(): string
    {
        return __('Purchasing');
    }

    public static function getModelLabel(): string
    {
        return __('supplier_returns.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('supplier_returns.plural');
    }

    public static function canViewAny(): bool
    {
        return app(PurchasingAccess::class)->allows(auth()->user(), PurchasingPermissions::RECEIPTS_VIEW);
    }

    public static function canCreate(): bool
    {
        return app(PurchasingAccess::class)->allows(auth()->user(), PurchasingPermissions::RECEIPTS_POST);
    }

    public static function canView($record): bool
    {
        return app(PurchasingAccess::class)->allows(auth()->user(), PurchasingPermissions::RECEIPTS_VIEW, (int) $record->location_id);
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['supplier', 'location', 'items.variant.product', 'items.variant.color', 'items.variant.size'])->withSum('items as total_quantity', 'quantity');

        return auth()->user()?->isGlobalSuperAdmin() ? $query : $query->where('location_id', getPermissionsTeamId());
    }

    public static function form(Schema $schema): Schema
    {
        return SupplierReturnForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return SupplierReturnInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SupplierReturnsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSupplierReturns::route('/'),
            'create' => CreateSupplierReturn::route('/create'),
            'view' => ViewSupplierReturn::route('/{record}'),
        ];
    }
}

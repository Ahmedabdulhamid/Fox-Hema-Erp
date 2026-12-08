<?php

namespace App\Modules\Purchasing\Filament\Resources\Suppliers\Pages;

use App\Filament\ActionMenu;
use App\Modules\MasterData\Filament\MasterDataActions;
use App\Modules\Purchasing\Filament\Resources\Suppliers\SupplierResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListSuppliers extends ListRecords
{
    protected static string $resource = SupplierResource::class;

    public function getTabs(): array
    {
        return [
            'active' => Tab::make(__('supplier_lifecycle.tabs.active'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('is_active', true)),
            'archived' => Tab::make(__('supplier_lifecycle.tabs.archived'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('is_active', false)),
            'all' => Tab::make(__('supplier_lifecycle.tabs.all')),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'active';
    }

    protected function getHeaderActions(): array
    {
        return [ActionMenu::forHeader([
            CreateAction::make(),
            ...MasterDataActions::headerActions('suppliers'),
        ])];
    }
}

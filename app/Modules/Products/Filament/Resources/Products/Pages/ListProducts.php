<?php

namespace App\Modules\Products\Filament\Resources\Products\Pages;

use App\Modules\Products\Filament\Resources\Products\ProductResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    public function getTabs(): array
    {
        return [
            'active' => Tab::make(__('product_lifecycle.tabs.active'))->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', 'active')),
            'out_of_stock' => Tab::make(__('product_lifecycle.tabs.out_of_stock'))->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', 'active')->whereDoesntHave('variants.stockBalances', fn (Builder $balances): Builder => $balances->where('quantity_on_hand', '>', 0))),
            'archived' => Tab::make(__('product_lifecycle.tabs.archived'))->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', 'archived')),
            'all' => Tab::make(__('product_lifecycle.tabs.all')),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'active';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}

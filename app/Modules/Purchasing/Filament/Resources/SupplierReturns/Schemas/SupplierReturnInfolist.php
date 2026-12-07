<?php

namespace App\Modules\Purchasing\Filament\Resources\SupplierReturns\Schemas;

use App\Models\MoneyFormatter;
use App\Models\QuantityFormatter;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class SupplierReturnInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('supplier_returns.details'))->columns(3)->schema([
                TextEntry::make('return_number')->label(__('supplier_returns.number')),
                TextEntry::make('supplier.name')->label(__('Supplier')),
                TextEntry::make('location.name')->label(__('supplier_returns.location')),
                TextEntry::make('return_date')->label(__('supplier_returns.date'))->date(),
                TextEntry::make('total_amount')->label(__('supplier_returns.total_value'))->formatStateUsing(fn (?string $state): string => MoneyFormatter::format($state)),
                TextEntry::make('credit_amount')->label(__('supplier_returns.credit_value'))->formatStateUsing(fn (?string $state): string => MoneyFormatter::format($state)),
                TextEntry::make('reason')->label(__('supplier_returns.reason'))->columnSpanFull(),
            ]),
            RepeatableEntry::make('items')->label(__('supplier_returns.lines'))->columns(5)->schema([
                TextEntry::make('variant.product.name')->label(__('Product')),
                TextEntry::make('variant.color.name')->label(__('Color'))->placeholder(__('supplier_returns.no_color')),
                TextEntry::make('variant.size.name')->label(__('Size'))->placeholder(__('supplier_returns.no_size')),
                TextEntry::make('quantity')->label(__('supplier_returns.quantity'))->formatStateUsing(fn (?string $state): string => QuantityFormatter::format($state)),
                TextEntry::make('line_total')->label(__('supplier_returns.total_value'))->formatStateUsing(fn (?string $state): string => MoneyFormatter::format($state)),
            ])->columnSpanFull(),
        ]);
    }
}

<?php

namespace App\Modules\Purchasing\Filament\Resources\SupplierReturns\Tables;

use App\Models\MoneyFormatter;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class SupplierReturnsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('return_number')->label(__('supplier_returns.number'))->searchable()->sortable(),
                TextColumn::make('supplier.name')->label(__('Supplier'))->searchable()->sortable(),
                TextColumn::make('location.name')->label(__('supplier_returns.location'))->sortable(),
                TextColumn::make('total_quantity')->label(__('supplier_returns.total_quantity'))->numeric(decimalPlaces: 0),
                TextColumn::make('total_amount')->label(__('supplier_returns.total_value'))->formatStateUsing(fn (?string $state): string => MoneyFormatter::format($state))->sortable(),
                TextColumn::make('return_date')->label(__('supplier_returns.date'))->date()->sortable(),
                TextColumn::make('status')->label(__('Status'))->badge()->formatStateUsing(fn (): string => __('supplier_returns.posted_status'))->color('success'),
            ])
            ->filters([
                SelectFilter::make('supplier_id')->label(__('Supplier'))->relationship('supplier', 'name')->searchable()->preload(),
                SelectFilter::make('location_id')->label(__('supplier_returns.location'))->relationship('location', 'name'),
            ])
            ->recordActions([
                ViewAction::make(),
            ])->defaultSort('id', 'desc')->paginationPageOptions([25, 50, 100]);
    }
}

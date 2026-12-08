<?php

namespace App\Modules\Purchasing\Filament\Resources\Suppliers\Tables;

use App\Filament\ActionMenu;
use App\Modules\MasterData\Filament\MasterDataActions;
use App\Modules\Purchasing\Filament\SupplierLifecycleActions;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class SuppliersTable
{
    public static function configure(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('code')->label(__('Supplier code'))->searchable()->sortable(),
            TextColumn::make('name')->label(__('Supplier name'))->searchable()->sortable(),
            TextColumn::make('contact')->label(__('Contact person'))->sortable()->placeholder('—'),
            TextColumn::make('phone')->label(__('Phone'))->placeholder('—'),
            TextColumn::make('email')->label(__('Email'))->placeholder('—')->toggleable(),
            TextColumn::make('payment_terms_days')->label(__('Payment terms (days)'))->sortable(),
            TextColumn::make('is_active')->label(__('Status'))->badge()->sortable()
                ->formatStateUsing(fn (bool $state): string => __($state ? 'supplier_lifecycle.status.active' : 'supplier_lifecycle.status.archived'))
                ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
        ])->filters([TernaryFilter::make('is_active')->label(__('Active'))])
            ->defaultSort('name')->paginationPageOptions([25, 50, 100])
            ->recordAction(null)->recordActions(ActionMenu::forTable([
                ViewAction::make(), EditAction::make(), ...SupplierLifecycleActions::rowActions(),
            ]))->toolbarActions([
                ...SupplierLifecycleActions::bulkActions(),
                ...MasterDataActions::bulkActions('suppliers'),
            ]);
    }
}

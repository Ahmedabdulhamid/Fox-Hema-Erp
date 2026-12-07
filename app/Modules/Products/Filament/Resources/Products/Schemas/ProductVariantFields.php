<?php

namespace App\Modules\Products\Filament\Resources\Products\Schemas;

use App\Modules\InventoryCosting\Services\ProfitabilityCalculator;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Models\Size;
use App\Modules\Products\Services\ProductsAccess;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;

class ProductVariantFields
{
    public static function make(bool $duringProductCreation = false, bool $batchVariantCreation = false): array
    {
        $access = app(ProductsAccess::class);
        $size = Select::make('size_id')->label($batchVariantCreation ? __('Sizes') : __('Size'))->searchable()->preload();
        $color = Select::make('color_id')->label(__('Color'))->searchable()->preload()->allowHtml()->getOptionLabelFromRecordUsing(fn (Color $record): string => view('components.inventory-color', ['color' => $record])->render());
        if ($duringProductCreation || $batchVariantCreation) {
            $size->options(fn (): array => Size::where('is_active', true)->orderBy('sort_order')->pluck('name', 'id')->all());
            $color->options(fn (): array => Color::where('is_active', true)->orderBy('sort_order')->get(['id', 'name', 'hex_code'])->mapWithKeys(fn (Color $record): array => [$record->id => view('components.inventory-color', ['color' => $record])->render()])->all());
        } else {
            $size->relationship('size', 'name', modifyQueryUsing: fn ($query, ?ProductVariant $record) => $query->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $record?->size_id)));
            $color->relationship('color', 'name', modifyQueryUsing: fn ($query, ?ProductVariant $record) => $query->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $record?->color_id)));
        }
        if ($batchVariantCreation) {
            $size->multiple()->helperText(__('All available sizes are selected when you choose a color. Remove any unwanted size with the X button.'));
            $color->live()->afterStateUpdated(fn (mixed $state, Set $set) => $state
                ? $set('size_id', Size::where('is_active', true)->orderBy('sort_order')->pluck('id')->all())
                : null);
        }
        $fields = $batchVariantCreation ? [$color, $size] : [$size, $color];
        if (! $duringProductCreation) {
            $fields[] = TextEntry::make('identifier_sku')->label(__('SKU'))->state(fn (?ProductVariant $record): ?string => $record?->sku)->visible(fn (?ProductVariant $record): bool => $record?->exists ?? false)->copyable();
            $fields[] = TextEntry::make('identifier_barcode')->label(__('Barcode'))->formatStateUsing(fn ($state) => view('components.barcode-preview', ['value' => $state]))->state(fn (?ProductVariant $record): ?string => $record?->barcode)->visible(fn (?ProductVariant $record): bool => $record?->exists ?? false)->copyable();
        }
        $fixed = fn ($livewire, Get $get): bool => $duringProductCreation ? (bool) $get('../../has_fixed_selling_price') : $livewire->usesUnifiedPrice();
        $shared = fn ($livewire, Get $get): mixed => $duringProductCreation ? $get('../../sale_price') : $livewire->sharedSellingPrice();
        $fields[] = TextInput::make('sale_price')->label(__('Sale price'))->type('number')->inputMode('decimal')->minValue(0)->step('0.0001')->live(onBlur: true)
            ->rules(['numeric', 'decimal:0,4', 'regex:/^\d{1,14}(?:\.\d{1,4})?$/D'])
            ->default(fn ($livewire, Get $get): mixed => $shared($livewire, $get) ?? '0.0000')
            ->view('components.variant-selling-price', fn ($livewire, Get $get): array => ['unified' => $fixed($livewire, $get), 'sharedPrice' => $shared($livewire, $get)])
            ->disabled(fn ($livewire, Get $get): bool => ! $access->allows(auth()->user(), 'products.update_prices') || $fixed($livewire, $get))
            ->dehydrated(fn ($livewire, Get $get): bool => $access->allows(auth()->user(), 'products.update_prices') && ! $fixed($livewire, $get));
        $fields[] = Toggle::make('is_active')->label(__('Active'))->default(true);
        if ($access->referenceCost(auth()->user())) {
            $fields[] = TextInput::make('cost_price')->label(__('Reference cost (not accounting valuation)'))->numeric()->minValue(0)->step('0.0001')->live(onBlur: true)->disabled(! $access->allows(auth()->user(), 'products.update_reference_cost'))->dehydrated($access->allows(auth()->user(), 'products.update_reference_cost'));
            $fields[] = View::make('components.profitability-summary')->columnSpanFull()
                ->viewData(fn ($livewire, Get $get): array => ['profitability' => app(ProfitabilityCalculator::class)->preview(
                    $fixed($livewire, $get) ? $shared($livewire, $get) : $get('sale_price'), $get('cost_price'),
                ), 'source' => __('Reference unit cost; before configured discounts and taxes')]);
        }

        return $fields;
    }
}

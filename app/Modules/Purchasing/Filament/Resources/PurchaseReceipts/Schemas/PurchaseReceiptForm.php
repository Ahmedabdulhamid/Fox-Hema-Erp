<?php

namespace App\Modules\Purchasing\Filament\Resources\PurchaseReceipts\Schemas;

use App\Models\NumericFormatter;
use App\Models\QuantityFormatter;
use App\Modules\POS\Rules\WholeQuantity;
use App\Modules\Products\Filament\ProductLinePreview;
use App\Modules\Purchasing\Services\PurchaseOrderCalculator;
use Brick\Math\BigDecimal;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

class PurchaseReceiptForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Goods Receipt'))->columns(['default' => 1, 'md' => 2, 'lg' => 4])->schema([
                TextInput::make('po_number')->label(__('PO number'))->disabled()->dehydrated(false),
                TextInput::make('supplier_name')->label(__('Supplier'))->disabled()->dehydrated(false),
                TextInput::make('destination')->label(__('Destination location'))->disabled()->dehydrated(false),
                DateTimePicker::make('received_at')->label(__('Received date'))->maxDate(now()),
            ]),
            Group::make()->columns(['default' => 1, 'md' => 3])->schema([
                Select::make('receipt_product_id')->label(__('Product'))->searchable()->live()->dehydrated(false)
                    ->options(fn (Get $get): array => collect($get('items') ?? [])->filter(fn (array $item): bool => filled($item['product_id'] ?? null))
                        ->mapWithKeys(fn (array $item): array => [(string) $item['product_id'] => (string) $item['product_name']])->unique()->all())
                    ->afterStateUpdated(function (Set $set): void {
                        $set('receipt_color_ids', []);
                        $set('receipt_variant_ids', []);
                    }),
                Select::make('receipt_color_ids')->label(__('Colors'))->multiple()->searchable()->preload()->live()->dehydrated(false)
                    ->disabled(fn (Get $get): bool => blank($get('receipt_product_id')))
                    ->options(fn (Get $get): array => collect($get('items') ?? [])->filter(fn (array $item): bool => (string) ($item['product_id'] ?? '') === (string) $get('receipt_product_id') && filled($item['color_id'] ?? null))
                        ->mapWithKeys(fn (array $item): array => [(string) $item['color_id'] => (string) $item['color_name']])->all())
                    ->afterStateUpdated(function (Get $get, Set $set, ?array $state): void {
                        $colors = array_map('intval', $state ?? []);
                        $set('receipt_variant_ids', collect($get('items') ?? [])->filter(fn (array $item): bool => (string) ($item['product_id'] ?? '') === (string) $get('receipt_product_id') && in_array((int) ($item['color_id'] ?? 0), $colors, true))->pluck('variant_id')->values()->all());
                    }),
                Select::make('receipt_variant_ids')->label(fn (): string => app()->getLocale() === 'ar' ? 'المقاسات والمتغيرات' : __('Sizes and variants'))->multiple()->searchable()->preload()->live()->dehydrated(false)
                    ->disabled(fn (Get $get): bool => blank($get('receipt_product_id')) || blank($get('receipt_color_ids')))
                    ->options(fn (Get $get): array => collect($get('items') ?? [])->filter(fn (array $item): bool => (string) ($item['product_id'] ?? '') === (string) $get('receipt_product_id') && in_array((int) ($item['color_id'] ?? 0), array_map('intval', $get('receipt_color_ids') ?? []), true))
                        ->mapWithKeys(fn (array $item): array => [(string) $item['variant_id'] => collect([$item['color_name'] ?? null, $item['size_name'] ?? null])->filter()->implode(' — ')])->all())
                    ->afterStateUpdated(function (Get $get, Set $set, ?array $state): void {
                        $selected = array_map('intval', $state ?? []);
                        $set('items', collect($get('items') ?? [])->map(function (array $item) use ($selected): array {
                            if (filled($item['variant_id'] ?? null) && array_key_exists('size_name', $item)) {
                                $item['quantity'] = in_array((int) $item['variant_id'], $selected, true) ? ($item['quantity'] ?? '0') : '0';
                            }

                            return $item;
                        })->all());
                    }),
            ]),
            Section::make(__('purchasing.receipt_bulk_entry'))->columns(['default' => 1, 'md' => 3])
                ->extraAttributes(['class' => 'fox-receipt-bulk-entry'])->schema([
                    TextInput::make('bulk_received_quantity')->label(__('purchasing.receipt_quantity_per_line'))
                        ->type('number')->step(1)->integer()->minValue(0)->inputMode('numeric')
                        ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state))->dehydrated(false),
                    TextInput::make('bulk_unit_cost')->label(__('purchasing.receipt_actual_unit_cost'))
                        ->type('number')->step('0.000001')->rule('numeric')->minValue(0)->inputMode('decimal')
                        ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state))->dehydrated(false),
                    Select::make('bulk_color_id')->label(__('purchasing.receipt_apply_to_color'))
                        ->searchable()->preload()->live()->default('all')->dehydrated(false)
                        ->options(fn (Get $get): array => ['all' => __('purchasing.receipt_all_colors')] + collect($get('items') ?? [])
                            ->filter(fn (array $item): bool => filled($item['color_id'] ?? null) && filled($item['color_name'] ?? null))
                            ->mapWithKeys(fn (array $item): array => [(string) $item['color_id'] => (string) $item['color_name']])->all()),
                    Actions::make([
                        Action::make('applyBulkReceiptValues')->label(__('purchasing.receipt_apply_to_selected_lines'))
                            ->icon('heroicon-o-check')->action(function (Get $get, Set $set): void {
                                self::applyBulkReceiptValues($get, $set);
                            }),
                    ])->key('receiptBulkActions')->columnSpanFull(),
                ]),
            Repeater::make('items')->label(__('Receipt lines'))->addable(false)->deletable(false)->reorderable(false)->collapsible()
                ->itemLabel(fn (array $state): ?string => $state['color_name'] ?? $state['variant_label'] ?? null)
                ->columns(['default' => 1, 'md' => 2, 'lg' => 3])->schema([
                    Hidden::make('id')->required(),
                    Hidden::make('variant_id')->dehydrated(false),
                    Hidden::make('product_id')->dehydrated(false),
                    Hidden::make('product_name')->dehydrated(false),
                    Hidden::make('color_id')->dehydrated(false),
                    Hidden::make('color_name')->dehydrated(false),
                    Hidden::make('color_hex')->dehydrated(false),
                    Hidden::make('size_name')->dehydrated(false),
                    ProductLinePreview::make(self::class, 'id', function (Get $get, array $ids, ?Model $record): Collection {
                        if ($record === null) {
                            return collect();
                        }
                        $record->loadMissing(['items.purchaseOrderItem.variant.images', 'items.purchaseOrderItem.variant.product.images']);
                        $keys = array_map('strval', $ids);

                        return $record->items->filter(fn (Model $item): bool => in_array((string) $item->getKey(), $keys, true)
                            || in_array((string) $item->uuid, $keys, true))->keyBy('id');
                    }, 'purchaseOrderItem.variant'),
                    TextInput::make('variant_label')->label(__('Product variant'))->disabled()->dehydrated(false),
                    TextInput::make('ordered')->formatStateUsing(fn (?string $state): string => QuantityFormatter::format($state))->label(__('Ordered quantity'))->disabled()->dehydrated(false),
                    TextInput::make('expected')->formatStateUsing(fn (?string $state): string => QuantityFormatter::format($state))->label(__('Expected quantity'))->disabled()->dehydrated(false),
                    TextInput::make('previously_received')->formatStateUsing(fn (?string $state): string => QuantityFormatter::format($state))->label(__('Previously received quantity'))->disabled()->dehydrated(false),
                    TextInput::make('remaining')->formatStateUsing(fn (?string $state): string => QuantityFormatter::format($state))->label(__('Remaining quantity'))->disabled()->dehydrated(false),
                    TextInput::make('quantity')->label(__('Quantity to receive'))->required()->type('number')->step('1')->integer()->minValue(0)->inputMode('numeric')
                        ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state)),
                    TextInput::make('unit_cost')->label(__('Actual unit purchase cost (EGP)'))->required()->inputMode('decimal')
                        ->helperText(__('Supplier unit cost excludes tax; review discounts before validation.')),
                ]),
            Textarea::make('notes')->label(__('Notes'))->maxLength(16000),
        ])->columns(1);
    }

    private static function applyBulkReceiptValues(Get $get, Set $set): void
    {
        $bulkQuantity = $get('bulk_received_quantity');
        if (filled($bulkQuantity)) {
            Validator::make(
                ['data' => ['bulk_received_quantity' => $bulkQuantity]],
                ['data.bulk_received_quantity' => ['required', new WholeQuantity(allowZero: true)]],
            )->validate();
            $bulkQuantity = app(PurchaseOrderCalculator::class)->decimal($bulkQuantity, 'data.bulk_received_quantity', 18, 4);
        } else {
            $bulkQuantity = null;
        }

        $bulkUnitCost = $get('bulk_unit_cost');
        $bulkUnitCost = filled($bulkUnitCost)
            ? app(PurchaseOrderCalculator::class)->decimal($bulkUnitCost, 'data.bulk_unit_cost', 18, 6)
            : null;
        $bulkColorId = (string) ($get('bulk_color_id') ?: 'all');
        $selectedProductId = $get('receipt_product_id');
        $selectedColorIds = array_map('strval', $get('receipt_color_ids') ?? []);
        $selectedVariantIds = array_map('strval', $get('receipt_variant_ids') ?? []);

        if ($bulkQuantity === null && $bulkUnitCost === null) {
            return;
        }

        $items = $get('items') ?? [];
        foreach ($items as $index => $item) {
            if (filled($selectedProductId) && (string) ($item['product_id'] ?? '') !== (string) $selectedProductId) {
                continue;
            }
            if ($selectedColorIds !== [] && ! in_array((string) ($item['color_id'] ?? ''), $selectedColorIds, true)) {
                continue;
            }
            if ($selectedVariantIds !== [] && ! in_array((string) ($item['variant_id'] ?? ''), $selectedVariantIds, true)) {
                continue;
            }
            if ($bulkColorId !== 'all' && (string) ($item['color_id'] ?? '') !== $bulkColorId) {
                continue;
            }

            if ($bulkUnitCost !== null) {
                $item['unit_cost'] = $bulkUnitCost;
            }

            $remaining = BigDecimal::of((string) ($item['remaining'] ?? '0'));
            if ($remaining->isPositive()) {
                $quantity = $bulkQuantity === null ? null : BigDecimal::of($bulkQuantity);

                if ($quantity !== null) {
                    if ($quantity->isGreaterThan($remaining)) {
                        $quantity = $remaining;
                    }

                    $item['quantity'] = QuantityFormatter::formatInput((string) $quantity->toScale(4));
                }
            }

            $items[$index] = $item;
        }

        $set('items', $items);
    }
}

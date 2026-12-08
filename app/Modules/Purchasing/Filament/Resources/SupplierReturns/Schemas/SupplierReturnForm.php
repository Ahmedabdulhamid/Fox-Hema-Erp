<?php

namespace App\Modules\Purchasing\Filament\Resources\SupplierReturns\Schemas;

use App\Modules\Products\Models\Product;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Services\PurchasingAccess;
use App\Modules\Purchasing\Services\SupplierReturnService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class SupplierReturnForm
{
    public static function configure(Schema $schema): Schema
    {
        $refresh = function (Get $get, Set $set): void {
            $supplierId = (int) $get('supplier_id');
            $locationId = (int) $get('location_id');
            $productIds = array_map('intval', $get('product_ids') ?? []);
            if ($supplierId === 0 || $locationId === 0 || $productIds === []) {
                $set('items', []);

                return;
            }
            $set('items', app(SupplierReturnService::class)->eligibleVariants($supplierId, $locationId, $productIds)->map(fn (object $row): array => [
                'variant_id' => $row->variant_id, 'product_id' => $row->product_id, 'product' => $row->product_name, 'color' => $row->color_name ?: __('supplier_returns.no_color'), 'color_hex' => $row->color_hex,
                'size' => $row->size_name ?: __('supplier_returns.no_size'), 'on_hand' => $row->on_hand, 'reserved' => $row->reserved,
                'available' => $row->available, 'maximum' => $row->maximum, 'unit_value' => (string) BigDecimal::of($row->unit_value ?? 0)->toScale(4, RoundingMode::HalfUp), 'quantity' => null,
            ])->all());
        };

        return $schema->components([
            Section::make(__('supplier_returns.details'))->columns(['default' => 1, 'md' => 3])->schema([
                Hidden::make('idempotency_key')->default(fn (): string => (string) Str::uuid7()),
                Select::make('supplier_id')->label(__('Supplier'))->required()->searchable()->preload()->live()
                    ->options(fn (): array => Supplier::query()->where(function ($query): void {
                        $query->where('is_active', true)->orWhereHas('purchaseOrders.receipts', fn ($receipts) => $receipts->where('status', 'posted'));
                    })->orderBy('name')->pluck('name', 'id')->all())
                    ->afterStateUpdated(function (Set $set): void {
                        $set('product_ids', []);
                        $set('items', []);
                    }),
                Select::make('location_id')->label(__('supplier_returns.location'))->required()->live()
                    ->options(fn (): array => app(PurchasingAccess::class)->receiptLocations(auth()->user())->pluck('name', 'id')->all())
                    ->afterStateUpdated($refresh),
                Select::make('product_ids')->label(__('supplier_returns.products'))->multiple()->searchable()->preload()->live()
                    ->options(function (Get $get): array {
                        $supplierId = (int) $get('supplier_id');
                        if ($supplierId === 0) {
                            return [];
                        }

                        return Product::query()->whereHas('variants.purchaseOrderItems.purchaseOrder.receipts', fn ($query) => $query->where('status', 'posted'))
                            ->whereHas('variants.purchaseOrderItems.purchaseOrder', fn ($query) => $query->where('supplier_id', $supplierId))
                            ->orderBy('name')->limit(50)->pluck('name', 'id')->all();
                    })->getSearchResultsUsing(function (string $search, Get $get): array {
                        $supplierId = (int) $get('supplier_id');
                        if ($supplierId === 0) {
                            return [];
                        }

                        return Product::query()->where('name', 'like', '%'.$search.'%')
                            ->whereHas('variants.purchaseOrderItems.purchaseOrder.receipts', fn ($query) => $query->where('status', 'posted'))
                            ->whereHas('variants.purchaseOrderItems.purchaseOrder', fn ($query) => $query->where('supplier_id', $supplierId))
                            ->orderBy('name')->limit(50)->pluck('name', 'id')->all();
                    })->getOptionLabelsUsing(fn (array $values): array => Product::whereIn('id', $values)->pluck('name', 'id')->all())
                    ->afterStateUpdated($refresh)->columnSpanFull(),
            ]),
            ViewField::make('items')->hiddenLabel()->view('purchasing::filament.forms.supplier-return-items')->default([])
                ->rules(['array', fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    foreach ($value ?? [] as $item) {
                        $quantity = $item['quantity'] ?? null;
                        if ($quantity === null || $quantity === '') {
                            continue;
                        }
                        if (filter_var($quantity, FILTER_VALIDATE_INT) === false || (int) $quantity < 0) {
                            $fail(__('validation.integer', ['attribute' => __('supplier_returns.quantity')]));

                            return;
                        }
                        if (BigDecimal::of((string) $quantity)->isGreaterThan(BigDecimal::of($item['maximum'] ?? 0))) {
                            $fail(__('supplier_returns.exceeds_received'));

                            return;
                        }
                    }
                }])->columnSpanFull(),
            Section::make(__('supplier_returns.reason'))->compact()->schema([
                Textarea::make('reason')->hiddenLabel()->placeholder(__('supplier_returns.reason_placeholder'))->required()->maxLength(255)->rows(3),
            ]),
        ])->columns(1);
    }
}

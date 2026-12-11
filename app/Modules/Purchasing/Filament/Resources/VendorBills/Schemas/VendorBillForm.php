<?php

namespace App\Modules\Purchasing\Filament\Resources\VendorBills\Schemas;

use App\Filament\ReadModelCache;
use App\Filament\RequestDisplayData;
use App\Models\MoneyFormatter;
use App\Models\NumericFormatter;
use App\Models\QuantityFormatter;
use App\Modules\AccessManagement\Services\DocumentSelectors;
use App\Modules\Products\Filament\ProductLinePreview;
use App\Modules\Purchasing\Filament\BillMutation;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\VendorBillReceiptMatch;
use App\Modules\Purchasing\Services\PurchaseOrderCalculator;
use App\Modules\Purchasing\Services\PurchasingAccess;
use App\Modules\Purchasing\Services\PurchasingPermissions;
use App\Modules\Purchasing\Services\VendorBillService;
use Brick\Math\BigDecimal;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VendorBillForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'xl' => 4])->columnSpanFull()->schema([
                Grid::make(1)->columnSpan(['default' => 1, 'xl' => 3])->schema([
            Section::make(__('purchasing.vendor_bills.ui.invoice_information'))->columns(['default' => 1, 'md' => 2, '2xl' => 4])->schema([
                Select::make('purchase_order_id')->label(__('Purchase Order'))->required()->searchable()->live()
                    ->disabled(fn (string $operation): bool => $operation === 'edit')->dehydrated()
                    ->options(fn (): array => app(DocumentSelectors::class)->orders(auth()->user(), 'purchase'))
                    ->getSearchResultsUsing(fn (string $search): array => app(DocumentSelectors::class)->orders(auth()->user(), 'purchase', $search))
                    ->getOptionLabelUsing(fn ($value): ?string => app(DocumentSelectors::class)->selectedLabel(auth()->user(), 'purchase', $value))
                    ->formatStateUsing(fn ($state): ?string => app(DocumentSelectors::class)->orderValue(auth()->user(), 'purchase', $state))
                    ->afterStateUpdated(function ($state, Set $set): void {
                        $set('items', []);
                        $set('supplier_id', null);
                        if (! $state) {
                            return;
                        }
                        try {
                            $order = self::authorizedOrder($state);
                            if ($order === null) {
                                $set('purchase_order_id', null);

                                return;
                            }
                            $data = self::normalizeNumericInputs(
                                BillMutation::run(fn (): array => app(VendorBillService::class)->prefill(auth()->user(), $order)),
                            );
                            $data['purchase_order_id'] = $order->uuid;
                            foreach ($data as $field => $value) {
                                $set($field, $value);
                            }
                        } catch (ValidationException $exception) {
                            $set('purchase_order_id', null);
                        }
                    }),
                Hidden::make('supplier_id')->required(),
                Text::make(fn (Get $get): string => __('Supplier').': '.(self::authorizedOrder($get('purchase_order_id'))?->supplier?->name ?? '—')),
                TextInput::make('bill_number')->label(__('Supplier invoice reference'))->nullable()->maxLength(255)
                    ->helperText(__('Optional external reference used to reconcile the supplier invoice.')),
                DatePicker::make('bill_date')->label(__('Bill date'))->default(now())->required(),
            ]),
            Section::make(__('purchasing.vendor_bills.ui.additional_information'))->columns(['default' => 1, 'md' => 2])->schema([
                DatePicker::make('due_date')->label(__('Due date'))->afterOrEqual('bill_date'),
                Select::make('settlement_terms')->label(__('Commercial settlement terms'))
                    ->options(['cash' => __('Cash'), 'credit' => __('Credit'), 'mixed' => __('Mixed')])->live()
                    ->helperText(__('Commercial terms record intent only. Payment requires a posted payment and allocation.')),
                TextInput::make('planned_immediate_amount')->label(__('Planned immediate settlement'))->suffix('EGP')->inputMode('decimal'),
                Textarea::make('notes')->label(__('Notes'))->maxLength(16000)->columnSpanFull(),
                Text::make(__('Draft bills do not reserve quantities. Posting checks the saved allocations.'))->columnSpanFull(),
            ]),
            Section::make(__('purchasing.vendor_bills.ui.invoice_items'))->schema([
                Repeater::make('items')->label(__('Bill lines'))->minItems(1)->maxItems(200)->defaultItems(0)
                    ->addable(false)->reorderable(false)->columns(['default' => 1, 'md' => 2, '2xl' => 6])->schema([
                        Hidden::make('variant_id')->required(),
                        ProductLinePreview::make(self::class, 'variant_id', function (Get $get, array $ids): Collection {
                            $order = self::authorizedOrder($get('../../purchase_order_id'));

                            return $order === null ? collect() : $order->items()->whereIn('variant_id', $ids)
                                ->with(['variant.images', 'variant.product.images', 'variant.product.brand', 'variant.color', 'variant.size'])->get()->keyBy('variant_id');
                        }),
                        TextInput::make('description')->label(__('purchasing.vendor_bills.ui.product_variant'))->required()->maxLength(255)->columnSpan(['default' => 1, 'md' => 2, '2xl' => 2]),
                        TextInput::make('quantity')->label(__('Quantity to bill'))->required()->type('number')->step('1')->integer()->minValue(1)->inputMode('numeric')->live(onBlur: true)
                            ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state))
                            ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                                $quantity = NumericFormatter::formatInput($state);
                                if ($quantity !== $state) {
                                    $set('quantity', $quantity);
                                }
                                $allocations = $get('allocations') ?? [];
                                if (count($allocations) === 1) {
                                    $key = array_key_first($allocations);
                                    $set('allocations.'.$key.'.quantity', $quantity);
                                }
                            }),
                        TextInput::make('unit_price')->label(__('Invoice unit price'))->required()->inputMode('decimal')->live(onBlur: true)
                            ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state))
                            ->afterStateUpdated(fn (mixed $state, Set $set) => self::normalizeField($state, 'unit_price', $set)),
                        TextInput::make('discount_amount')->label(__('Invoice discount'))->default('0')->required()->inputMode('decimal')->live(onBlur: true)
                            ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state))
                            ->afterStateUpdated(fn (mixed $state, Set $set) => self::normalizeField($state, 'discount_amount', $set))
                            ->readOnly(fn (Get $get): bool => self::usesConfiguredPricing($get))
                            ->helperText(fn (Get $get): ?string => self::usesConfiguredPricing($get)
                                ? __('purchasing.vendor_bills.confirmed_terms_helper') : null),
                        TextInput::make('tax_amount')->label(__('Invoice tax'))->default('0')->required()->inputMode('decimal')->live(onBlur: true)
                            ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state))
                            ->afterStateUpdated(fn (mixed $state, Set $set) => self::normalizeField($state, 'tax_amount', $set))
                            ->readOnly(fn (Get $get): bool => self::usesConfiguredPricing($get))
                            ->helperText(fn (Get $get): string => self::usesConfiguredPricing($get)
                                ? __('purchasing.vendor_bills.confirmed_terms_tax_helper')
                                : __('purchasing.vendor_bills.historical_pricing_helper')),
                        Text::make(fn (Get $get): string => self::preview($get))->columnSpanFull(),
                        Repeater::make('allocations')->label(__('Receipt allocations'))->minItems(1)->maxItems(200)->addable(false)->reorderable(false)->deletable(false)->collapsible()->collapsed()->columnSpanFull()->schema([
                            Hidden::make('purchase_receipt_item_id')->required(),
                            Text::make(fn (Get $get): string => self::receiptSummary($get))->columnSpanFull(),
                            TextInput::make('quantity')->label(__('Matched quantity'))->required()->type('number')->step('1')->integer()->minValue(1)->inputMode('numeric')->live(onBlur: true)
                                ->formatStateUsing(fn (mixed $state): ?string => NumericFormatter::formatInput($state)),
                        ]),
                    ]),
                Text::make(fn (Get $get): string => self::preview($get, true)),
            ]),
                ]),
                Section::make(__('purchasing.vendor_bills.ui.invoice_summary'))->columnSpan(['default' => 1, 'xl' => 1])->schema([
                    Text::make(fn (Get $get): string => __('purchasing.vendor_bills.ui.summary_lines').': '.count($get('items') ?? [])),
                    Text::make(fn (Get $get): string => __('purchasing.vendor_bills.ui.summary_quantity').': '.self::summary($get, 'quantity')),
                    Text::make(fn (Get $get): string => __('purchasing.vendor_bills.ui.summary_subtotal').': '.self::summary($get, 'subtotal')),
                    Text::make(fn (Get $get): string => __('purchasing.vendor_bills.ui.summary_discounts').': '.self::summary($get, 'discount')),
                    Text::make(fn (Get $get): string => __('purchasing.vendor_bills.ui.summary_taxes').': '.self::summary($get, 'tax')),
                    Text::make(fn (Get $get): string => __('purchasing.vendor_bills.ui.summary_total').': '.self::summary($get, 'total'))
                        ->extraAttributes(['class' => 'rounded-xl bg-teal-50 px-4 py-3 text-teal-800']),
                ]),
            ]),
        ]);
    }

    private static function summary(Get $get, string $key): string
    {
        try {
            $calculator = app(PurchaseOrderCalculator::class);
            $lines = array_map(fn (array $line): array => $calculator->line($line), array_values($get('items') ?? []));
            if ($key === 'quantity') {
                return QuantityFormatter::format((string) array_reduce($lines, fn (BigDecimal $sum, array $line): BigDecimal => $sum->plus($line['quantity']), BigDecimal::zero()));
            }

            $totals = $calculator->totals($lines);
            $totalKey = ['subtotal' => 'subtotal', 'discount' => 'discount_amount', 'tax' => 'tax_amount', 'total' => 'total_amount'][$key];

            return MoneyFormatter::format($totals[$totalKey]);
        } catch (ValidationException $exception) {
            return $key === 'quantity' ? QuantityFormatter::format('0') : MoneyFormatter::format('0');
        }
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public static function normalizeNumericInputs(array $data): array
    {
        if (! is_array($data['items'] ?? null)) {
            return $data;
        }

        foreach ($data['items'] as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            foreach (['quantity', 'unit_price', 'discount_amount', 'tax_amount'] as $field) {
                if (array_key_exists($field, $item)) {
                    $item[$field] = NumericFormatter::formatInput($item[$field]);
                }
            }

            if (is_array($item['allocations'] ?? null)) {
                foreach ($item['allocations'] as $allocationIndex => $allocation) {
                    if (is_array($allocation) && array_key_exists('quantity', $allocation)) {
                        $allocation['quantity'] = NumericFormatter::formatInput($allocation['quantity']);
                        $item['allocations'][$allocationIndex] = $allocation;
                    }
                }
            }

            $data['items'][$index] = $item;
        }

        return $data;
    }

    private static function normalizeField(mixed $state, string $field, Set $set): void
    {
        $formatted = NumericFormatter::formatInput($state);
        if ($formatted !== $state) {
            $set($field, $formatted);
        }
    }

    public static function authorizedOrder(mixed $id): ?PurchaseOrder
    {
        if (! is_scalar($id) || (! ctype_digit((string) $id) && ! Str::isUuid((string) $id))) {
            return null;
        }
        if (! app(PurchasingAccess::class)->allows(auth()->user(), PurchasingPermissions::ORDERS_VIEW)) {
            return null;
        }

        return RequestDisplayData::remember('vendor-bill.order.'.$id,
            fn (): ?PurchaseOrder => app(DocumentSelectors::class)->selectedOrder(auth()->user(), 'purchase', $id));
    }

    private static function usesConfiguredPricing(Get $get): bool
    {
        $order = self::authorizedOrder($get('../../purchase_order_id'));

        return $order !== null && RequestDisplayData::remember('vendor-bill.configured-pricing.'.$order->id,
            fn (): bool => $order->items()->whereNotNull('commercial_snapshot')->exists());
    }

    private static function receiptSummary(Get $get): string
    {
        $order = self::authorizedOrder($get('../../../../purchase_order_id'));
        if ($order === null) {
            return __('purchasing.vendor_bills.ui.select_purchase_order');
        }
        $ids = collect($get('../../../../items') ?? [])->flatMap(fn (array $item): array => array_column($item['allocations'] ?? [], 'purchase_receipt_item_id'))
            ->filter(fn ($id): bool => is_scalar($id) && ctype_digit((string) $id))->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
        $summary = RequestDisplayData::remember('vendor-bill.receipts.'.$order->id.'.'.hash('sha256', json_encode($ids, JSON_THROW_ON_ERROR)), fn (): array => app(ReadModelCache::class)->remember('purchasing', ['bill-receipt-display', $order->id, $order->location_id, $ids], function () use ($order, $ids): array {
            $lines = $order->receiptItems()->whereIn('id', $ids)
                ->whereHas('purchaseReceipt', fn ($query) => $query->where('status', 'posted')->where('location_id', $order->location_id))
                ->with(['purchaseReceipt', 'purchaseOrderItem'])->get()->keyBy('id');
            $billed = $lines->isEmpty() ? collect() : VendorBillReceiptMatch::whereIn('purchase_receipt_item_id', $lines->modelKeys())
                ->whereHas('vendorBillItem.vendorBill', fn ($query) => $query->where('status', 'posted'))
                ->selectRaw('purchase_receipt_item_id, SUM(matched_quantity) as billed_quantity')
                ->groupBy('purchase_receipt_item_id')->pluck('billed_quantity', 'purchase_receipt_item_id');

            return ['lines' => $lines->map(fn ($line): array => ['id' => $line->id, 'quantity' => $line->quantity, 'unit_cost' => $line->unit_cost,
                'reference' => $line->purchaseReceipt->display_reference, 'unit_price' => $line->purchaseOrderItem->unit_price])->all(), 'billed' => $billed->all()];
        }, config('read_cache.report_ttl'), $order->getConnection()));
        $line = $summary['lines'][$get('purchase_receipt_item_id')] ?? null;
        if ($line === null) {
            return __('purchasing.vendor_bills.ui.invalid_receipt_allocation');
        }
        $remaining = (string) BigDecimal::of($line['quantity'])->minus(($summary['billed'][$line['id']] ?? '0'))->toScale(4);
        $price = $get('../../unit_price');
        $variance = '';
        try {
            $price = app(PurchaseOrderCalculator::class)->decimal($price, 'unit_price', 18, 6);
            if (! BigDecimal::of($price)->isEqualTo($line['unit_cost'])) {
                $variance = ' | '.__('purchasing.vendor_bills.ui.price_difference_requires_review').': '.MoneyFormatter::precise((string) BigDecimal::of($price)->minus($line['unit_cost']));
            }
        } catch (ValidationException $exception) {
        }

        return $line['reference'].' | '.__('purchasing.vendor_bills.ui.received_quantity').': '.QuantityFormatter::format($line['quantity'])
            .' | '.__('purchasing.vendor_bills.ui.previously_billed').': '.QuantityFormatter::format((string) BigDecimal::of($line['quantity'])->minus($remaining))
            .' | '.__('purchasing.vendor_bills.ui.remaining_billable').': '.QuantityFormatter::format($remaining)
            .' | '.__('purchasing.vendor_bills.ui.po_unit_price').': '.MoneyFormatter::precise($line['unit_price'])
            .' | '.__('purchasing.vendor_bills.ui.receipt_purchase_cost').': '.MoneyFormatter::precise($line['unit_cost']).$variance;
    }

    private static function preview(Get $get, bool $total = false): string
    {
        try {
            $calculator = app(PurchaseOrderCalculator::class);
            if ($total) {
                $lines = array_map(fn (array $line): array => $calculator->line($line), array_values($get('items') ?? []));

                return __('purchasing.vendor_bills.ui.bill_total').': '.MoneyFormatter::format($calculator->totals($lines)['total_amount']);
            }

            return __('purchasing.vendor_bills.ui.line_total').': '.MoneyFormatter::format($calculator->line($get())['line_total']);
        } catch (ValidationException $exception) {
            return __('purchasing.vendor_bills.ui.enter_valid_line_amounts');
        }
    }
}

<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\Discounts\Models\Discount;
use App\Modules\Taxes\Models\Tax;
use DOMDocument;
use DOMXPath;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use ZipArchive;

class PurchaseOrderWorkbook
{
    public const HEADERS = ['import_reference', 'supplier', 'receiving_location', 'order_date', 'expected_date', 'notes'];

    public const ITEMS = ['import_reference', 'product', 'receiving_mode', 'product_variant', 'quantity', 'unit_price', 'discount', 'taxes', 'notes'];

    public const SHEETS = [
        'en' => ['orders' => 'Purchase Orders', 'items' => 'Purchase Order Items', 'instructions' => 'Instructions', 'references' => 'References'],
        'ar' => ['orders' => 'أوامر الشراء', 'items' => 'بنود أوامر الشراء', 'instructions' => 'التعليمات', 'references' => 'المراجع'],
    ];

    public function template(User $actor, string $path, string $locale): void
    {
        $access = app(PurchasingAccess::class);
        $access->authorize($actor, PurchasingPermissions::ORDERS_VIEW);
        $suppliers = app(PurchaseOrderService::class)->suppliers($actor)->orderBy('name')->get()->mapWithKeys(
            fn ($supplier): array => [$supplier->code.' | '.$supplier->name => (string) $supplier->id]
        )->all();
        $locations = $access->locations($actor)->orderBy('name')->get()->mapWithKeys(
            fn ($location): array => [$location->code.' | '.$location->name => (string) $location->id]
        )->all();
        $products = app(PurchaseOrderProductSelection::class)->products($actor)->with(['brand', 'variants.color', 'variants.size'])->orderBy('name')->orderBy('id')->get();
        $productLabels = [];
        $usedProductLabels = [];
        foreach ($products as $product) {
            $base = implode(' | ', array_filter([$product->name, $product->brand?->name, $product->default_sku]));
            $number = ($usedProductLabels[$base] ?? 0) + 1;
            $usedProductLabels[$base] = $number;
            $productLabels[$product->id] = $number === 1 ? $base : $base.' ('.$number.')';
        }
        $productOptions = [];
        $variantLists = ['empty_variants' => ['' => '']];
        foreach ($products as $product) {
            $productOptions[$productLabels[$product->id]] = (string) $product->id;
            $rangeName = 'variants_'.$product->id;
            $variantLists[$rangeName] = $product->variants->where('is_active', true)->reject->isUnallocated()->mapWithKeys(function ($variant) use ($product): array {
                $label = implode(' | ', array_filter([$product->name, $variant->color?->name, $variant->size?->name, $variant->sku]));

                return [$label => (string) $variant->id];
            })->all() ?: ['' => ''];
        }
        $discounts = Discount::query()->where('is_active', true)->whereIn('usage', ['purchases', 'both'])->orderBy('name')->get()->mapWithKeys(
            fn ($discount): array => [$discount->code.' | '.$discount->name => (string) $discount->id]
        )->all();
        $taxes = Tax::query()->where('is_active', true)->whereIn('usage', ['purchases', 'both'])->where('price_inclusion', 'excluded')->orderBy('name')->get()->mapWithKeys(
            fn ($tax): array => [$tax->code.' | '.$tax->name => (string) $tax->id]
        )->all();
        $modes = $locale === 'ar'
            ? ['مقاسات غير معروفة' => 'unknown', 'مقاسات معروفة' => 'known', 'قياسي' => 'standard']
            : ['Unknown sizes' => 'unknown', 'Known sizes' => 'known', 'Standard' => 'standard'];
        $lists = ['suppliers' => $suppliers, 'locations' => $locations, 'receiving_modes' => $modes, 'discounts' => $discounts, 'taxes' => $taxes,
            'products' => $productOptions, ...$variantLists];
        $sheets = self::SHEETS[$locale];
        $header = (new Style)->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('008C74')->setShouldWrapText();
        $writer = new Writer;
        $writer->openToFile($path);
        try {
            $sheet = $writer->getCurrentSheet();
            $sheet->setName($sheets['orders'])->setSheetView((new SheetView)->setFreezeRow(2)->setRightToLeft($locale === 'ar'));
            foreach ([18, 34, 30, 16, 20, 42] as $index => $width) {
                $sheet->setColumnWidth($width, $index + 1);
            }
            $writer->addRow($this->row($this->labels(self::HEADERS, $locale), $header));
            $maximumOrders = (int) config('purchase-order-excel.max_orders');
            for ($row = 1; $row <= $maximumOrders; $row++) {
                $writer->addRow($this->row(['PO-'.str_pad((string) $row, 3, '0', STR_PAD_LEFT)]));
            }
            $sheet = $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($sheets['items'])->setSheetView((new SheetView)->setFreezeRow(2)->setRightToLeft($locale === 'ar'));
            foreach ([18, 34, 22, 42, 14, 16, 30, 42, 42] as $index => $width) {
                $sheet->setColumnWidth($width, $index + 1);
            }
            $writer->addRow($this->row($this->labels(self::ITEMS, $locale), $header));
            $sheet = $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($sheets['instructions'])->setSheetView((new SheetView)->setRightToLeft($locale === 'ar'))->setColumnWidth(110, 1);
            foreach ($this->instructions($locale) as $instruction) {
                $writer->addRow($this->row([$instruction]));
            }
            $sheet = $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($sheets['references'])->setIsVisible(false);
            $writer->addRow($this->row(array_keys($lists), $header));
            $maximum = max([1, ...array_map('count', $lists)]);
            for ($row = 0; $row < $maximum; $row++) {
                $writer->addRow($this->row(array_map(fn (array $values): string => (string) (array_keys($values)[$row] ?? ''), array_values($lists))));
            }
        } finally {
            $writer->close();
        }
        $this->decorate($path, $lists, $locale);
    }

    public function writeExport(string $path, iterable $orders, string $locale = 'en'): void
    {
        $locale = in_array($locale, ['ar', 'en'], true) ? $locale : 'en';
        $rtl = $locale === 'ar';
        $labels = $locale === 'ar'
            ? [
                'orders' => 'أمر الشراء', 'supplier' => 'المورد', 'location' => 'موقع الاستلام',
                'status' => 'حالة الأمر', 'order_date' => 'تاريخ الأمر', 'expected_date' => 'التسليم المتوقع',
                'subtotal' => 'الإجمالي قبل الخصم والضريبة', 'discount' => 'إجمالي الخصم',
                'tax' => 'إجمالي الضريبة', 'total' => 'الإجمالي المعتمد', 'notes' => 'ملاحظات',
                'items' => 'بنود أمر الشراء', 'product' => 'المنتج', 'variant' => 'متغير المنتج',
                'sku' => 'رمز المتغير', 'quantity' => 'الكمية', 'unit_price' => 'سعر الوحدة',
                'line_discount' => 'خصم البند', 'line_tax' => 'ضريبة البند', 'line_total' => 'إجمالي البند',
                'receipts' => 'الإيصالات', 'receipt_number' => 'رقم الإيصال', 'received_at' => 'تاريخ الاستلام',
                'posted_at' => 'تاريخ الترحيل', 'bills' => 'فواتير الموردين', 'bill_number' => 'رقم فاتورة المورد',
            ]
            : [
                'orders' => 'Purchase Order', 'supplier' => 'Supplier', 'location' => 'Receiving location',
                'status' => 'Order status', 'order_date' => 'Order date', 'expected_date' => 'Expected delivery date',
                'subtotal' => 'Subtotal', 'discount' => 'Discount amount', 'tax' => 'Tax amount',
                'total' => 'Authoritative total', 'notes' => 'Notes',
                'items' => 'Purchase Order Items', 'product' => 'Product', 'variant' => 'Product variant',
                'sku' => 'Variant SKU', 'quantity' => 'Quantity', 'unit_price' => 'Unit price',
                'line_discount' => 'Line discount', 'line_tax' => 'Line tax', 'line_total' => 'Line total',
                'receipts' => 'Purchase Receipts', 'receipt_number' => 'Receipt number',
                'received_at' => 'Received at', 'posted_at' => 'Posted at',
                'bills' => 'Vendor Bills', 'bill_number' => 'Vendor bill number',
            ];
        $sheetNames = $locale === 'ar'
            ? ['orders' => 'أوامر الشراء', 'items' => 'بنود أوامر الشراء', 'receipts' => 'إيصالات الشراء', 'bills' => 'فواتير الموردين']
            : ['orders' => 'Purchase Orders', 'items' => 'Purchase Order Items', 'receipts' => 'Purchase Receipts', 'bills' => 'Related Vendor Bills'];
        $writer = new Writer;
        $writer->openToFile($path);
        $header = (new Style)->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('008C74')->setShouldWrapText();
        try {
            $sheet = $writer->getCurrentSheet();
            $sheet->setName($sheetNames['orders'])->setSheetView((new SheetView)->setFreezeRow(2)->setRightToLeft($rtl));
            foreach ([20, 30, 28, 22, 18, 20, 18, 18, 18, 18, 42] as $index => $width) {
                $sheet->setColumnWidth($width, $index + 1);
            }
            $writer->addRow($this->row([
                $locale === 'ar' ? 'رقم أمر الشراء' : 'Purchase order number',
                $labels['supplier'], $labels['location'], $labels['status'], $labels['order_date'], $labels['expected_date'],
                $labels['subtotal'], $labels['discount'], $labels['tax'], $labels['total'], $labels['notes'],
            ], $header));
            $items = [];
            $receipts = [];
            $bills = [];
            foreach ($orders as $order) {
                $writer->addRow(Row::fromValues(array_map($this->sanitizeExportCell(...), [
                    $order->order_number,
                    $order->supplier?->name,
                    $order->location?->name,
                    $this->localizedStatus($order->status, $locale, 'order'),
                    $order->order_date?->toDateString(),
                    $order->expected_date?->toDateString(),
                    (float) $order->subtotal,
                    (float) $order->discount_amount,
                    (float) $order->tax_amount,
                    (float) $order->total_amount,
                    (string) $order->notes,
                ])));
                foreach ($order->items as $item) {
                    $variant = $item->variant;
                    $product = $variant?->product;
                    $items[] = array_map($this->sanitizeExportCell(...), [
                        $order->order_number,
                        (string) ($product?->name ?? ''),
                        (string) ($variant ? $variant->displayName() : ''),
                        (string) ($variant?->sku ?? ''),
                        (float) $item->quantity,
                        (float) $item->unit_price,
                        (float) $item->discount_amount,
                        (float) $item->tax_amount,
                        (float) $item->line_total,
                        (string) $item->notes,
                    ]);
                }
                foreach ($order->receipts as $receipt) {
                    $receipts[] = array_map($this->sanitizeExportCell(...), [
                        $order->order_number, $receipt->receipt_number,
                        $this->localizedStatus($receipt->status, $locale, 'receipt'),
                        $receipt->received_at?->toDateTimeString(),
                        $receipt->posted_at?->toDateTimeString(),
                    ]);
                }
                foreach ($order->vendorBills as $bill) {
                    $bills[] = array_map($this->sanitizeExportCell(...), [
                        $order->order_number, $bill->bill_number,
                        $this->localizedStatus($bill->status, $locale, 'bill'),
                        (float) $bill->total_amount,
                    ]);
                }
            }
            $sections = [
                [$sheetNames['items'], [
                    $locale === 'ar' ? 'رقم أمر الشراء' : 'Purchase order number',
                    $labels['product'], $labels['variant'], $labels['sku'], $labels['quantity'],
                    $labels['unit_price'], $labels['line_discount'], $labels['line_tax'], $labels['line_total'], $labels['notes'],
                ], $items],
                [$sheetNames['receipts'], [
                    $locale === 'ar' ? 'رقم أمر الشراء' : 'Purchase order number',
                    $labels['receipt_number'], $labels['status'], $labels['received_at'], $labels['posted_at'],
                ], $receipts],
                [$sheetNames['bills'], [
                    $locale === 'ar' ? 'رقم أمر الشراء' : 'Purchase order number',
                    $labels['bill_number'], $labels['status'], $labels['total'],
                ], $bills],
            ];
            foreach ($sections as [$name, $columns, $rows]) {
                $section = $writer->addNewSheetAndMakeItCurrent();
                $section->setName($name)->setSheetView((new SheetView)->setFreezeRow(2)->setRightToLeft($rtl));
                foreach (array_fill(0, count($columns), 22) as $index => $width) {
                    $section->setColumnWidth($width, $index + 1);
                }
                $writer->addRow($this->row($columns, $header));
                foreach ($rows as $row) {
                    $writer->addRow(Row::fromValues($row));
                }
            }
        } finally {
            $writer->close();
        }
        $this->decorateExport($path, $locale);
    }

    private function localizedStatus(string $status, string $locale, string $kind): string
    {
        $ar = [
            'order' => ['draft' => 'مسودة', 'rfq' => 'طلب عرض سعر', 'confirmed' => 'مؤكد', 'partially_received' => 'مستلم جزئياً', 'received' => 'مستلم', 'cancelled' => 'ملغى'],
            'receipt' => ['draft' => 'مسودة', 'posted' => 'مرحّل', 'cancelled' => 'ملغي'],
            'bill' => ['draft' => 'مسودة', 'posted' => 'مرحّلة', 'cancelled' => 'ملغاة'],
        ];
        $en = [
            'order' => ['draft' => 'Draft', 'rfq' => 'Request for quotation', 'confirmed' => 'Confirmed', 'partially_received' => 'Partially received', 'received' => 'Received', 'cancelled' => 'Cancelled'],
            'receipt' => ['draft' => 'Draft', 'posted' => 'Posted', 'cancelled' => 'Cancelled'],
            'bill' => ['draft' => 'Draft', 'posted' => 'Posted', 'cancelled' => 'Cancelled'],
        ];
        $map = $locale === 'ar' ? $ar : $en;

        return $map[$kind][$status] ?? $status;
    }

    private function sanitizeExportCell(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $value = mb_substr($value, 0, 32767, 'UTF-8');
        if (preg_match('/^[\s\x00-\x20]*[=+\-@]/u', $value)) {
            return "'".mb_substr($value, 0, 32766, 'UTF-8');
        }

        return $value;
    }

    private function decorateExport(string $path, string $locale): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Cannot open purchase-order export workbook.');
        }
        try {
            $numericStyle = $this->decorateStyles($zip)['numeric'];
            $numericColumns = [
                1 => [7, 8, 9, 10],
                2 => [5, 6, 7, 8, 9],
                4 => [4],
            ];
            for ($sheetNumber = 1; $sheetNumber <= 4; $sheetNumber++) {
                $part = 'xl/worksheets/sheet'.$sheetNumber.'.xml';
                $sheet = new DOMDocument;
                if (! $sheet->loadXML((string) $zip->getFromName($part), LIBXML_NONET)) {
                    throw new \RuntimeException('Cannot read purchase-order export sheet.');
                }
                $xpath = new DOMXPath($sheet);
                $rows = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]');
                $lastRow = $rows->length;
                $header = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"][@r="1"]')->item(0);
                if ($header instanceof \DOMElement) {
                    $header->setAttribute('ht', '38');
                    $header->setAttribute('customHeight', '1');
                }
                $columns = $sheet->getElementsByTagNameNS('*', 'col');
                $lastColumnIndex = $columns->length > 0
                    ? (int) $columns->item($columns->length - 1)?->getAttribute('max')
                    : 1;
                foreach ($columns as $column) {
                    $columnRange = range((int) $column->getAttribute('min'), (int) $column->getAttribute('max'));
                    if (array_intersect($columnRange, $numericColumns[$sheetNumber] ?? []) !== []) {
                        $column->setAttribute('style', (string) $numericStyle);
                    }
                }
                $lastColumn = $this->columnName(max(1, $lastColumnIndex));
                $filter = $sheet->createElementNS($sheet->documentElement->namespaceURI, 'autoFilter');
                $filter->setAttribute('ref', 'A1:'.$lastColumn.max(1, $lastRow));
                $sheet->documentElement->appendChild($filter);
                $zip->addFromString($part, $sheet->saveXML());
            }
        } finally {
            $zip->close();
        }
    }

    private function decorate(string $path, array $lists, string $locale): void
    {
        $zip = new ZipArchive;
        throw_unless($zip->open($path) === true, new \RuntimeException('Cannot open generated workbook.'));
        try {
            $book = new DOMDocument;
            $book->loadXML($zip->getFromName('xl/workbook.xml'), LIBXML_NONET);
            $namespace = $book->documentElement->namespaceURI;
            $names = $book->createElementNS($namespace, 'definedNames');
            foreach (array_keys($lists) as $index => $name) {
                $column = $this->columnName($index + 1);
                $node = $book->createElementNS($namespace, 'definedName', "'".self::SHEETS[$locale]['references']."'!$".$column.'$2:$'.$column.'$'.max(2, count($lists[$name]) + 1));
                $node->setAttribute('name', 'PO_'.$name);
                $names->appendChild($node);
            }
            $variantMatrixStart = $this->columnName(array_search('empty_variants', array_keys($lists), true) + 1);
            $variantMatrixEnd = $this->columnName(count($lists));
            $variantMatrixEndRow = max(2, max(array_map('count', $lists)) + 1);
            $variantMatrix = $book->createElementNS($namespace, 'definedName', "'".self::SHEETS[$locale]['references']."'!$".$variantMatrixStart.'$2:$'.$variantMatrixEnd.'$'.$variantMatrixEndRow);
            $variantMatrix->setAttribute('name', 'PO_ProductVariants');
            $names->appendChild($variantMatrix);
            $knownMode = $locale === 'ar' ? 'مقاسات معروفة' : 'Known sizes';
            $variantFormula = 'IF($B2="",PO_empty_variants,IF($C2="'.$knownMode.'",OFFSET(PO_ProductVariants,0,MATCH($B2,PO_products,0),MAX(1,COUNTA(INDEX(PO_ProductVariants,0,MATCH($B2,PO_products,0)+1))),1),PO_empty_variants))';
            $references = $book->createElementNS($namespace, 'definedName', 'OFFSET('.$this->quotedSheet(self::SHEETS[$locale]['orders']).'!$A$2,0,0,MAX(1,COUNTA('.$this->quotedSheet(self::SHEETS[$locale]['orders']).'!$A$2:$A$'.(config('purchase-order-excel.max_orders') + 1).')),1)');
            $references->setAttribute('name', 'PO_ImportReferences');
            $names->appendChild($references);
            $calculation = $book->getElementsByTagNameNS($namespace, 'calcPr')->item(0);
            if ($calculation instanceof \DOMElement) {
                $book->documentElement->insertBefore($names, $calculation);
            } else {
                $book->documentElement->appendChild($names);
                $calculation = $book->createElementNS($namespace, 'calcPr');
                $book->documentElement->appendChild($calculation);
            }
            $calculation->setAttribute('calcMode', 'auto');
            $calculation->setAttribute('fullCalcOnLoad', '1');
            $calculation->setAttribute('forceFullCalc', '1');
            $zip->addFromString('xl/workbook.xml', $book->saveXML());
            $styles = $this->decorateStyles($zip);
            $dateStyle = $styles['date'];
            $numericStyle = $styles['numeric'];
            $validationSets = [
                1 => [
                    ['column' => 'B', 'type' => 'list', 'formula' => 'PO_suppliers'],
                    ['column' => 'C', 'type' => 'list', 'formula' => 'PO_locations'],
                    ['column' => 'D', 'type' => 'custom_date', 'allowBlank' => '1'],
                    ['column' => 'E', 'type' => 'custom_date', 'allowBlank' => '1'],
                ],
                2 => [
                    ['column' => 'A', 'type' => 'list', 'formula' => 'PO_ImportReferences'],
                    ['column' => 'B', 'type' => 'list', 'formula' => 'PO_products'],
                    ['column' => 'C', 'type' => 'list', 'formula' => 'PO_receiving_modes'],
                    ['column' => 'D', 'type' => 'list', 'formula' => $variantFormula],
                    ['column' => 'E', 'type' => 'decimal', 'operator' => 'greaterThan', 'formula' => '0', 'allowBlank' => '0'],
                    ['column' => 'F', 'type' => 'decimal', 'operator' => 'greaterThanOrEqual', 'formula' => '0', 'allowBlank' => '0'],
                    ['column' => 'G', 'type' => 'list', 'formula' => 'PO_discounts'],
                ],
            ];
            foreach ($validationSets as $sheetNumber => $validations) {
                $part = 'xl/worksheets/sheet'.$sheetNumber.'.xml';
                $sheet = new DOMDocument;
                $sheet->loadXML($zip->getFromName($part), LIBXML_NONET);
                $container = $sheet->createElementNS($sheet->documentElement->namespaceURI, 'dataValidations');
                $container->setAttribute('count', (string) count($validations));
                foreach ($validations as $definition) {
                    $validation = $sheet->createElementNS($sheet->documentElement->namespaceURI, 'dataValidation');
                    $lastRow = $sheetNumber === 1 ? config('purchase-order-excel.max_orders') + 1 : config('purchase-order-excel.max_items') + 1;
                    foreach (['type' => $definition['type'] === 'custom_date' ? 'custom' : $definition['type'], 'allowBlank' => $definition['allowBlank'] ?? '1', 'showErrorMessage' => '1', 'errorStyle' => 'stop',
                        'errorTitle' => $locale === 'ar' ? 'قيمة غير صالحة' : 'Invalid value', 'error' => $locale === 'ar' ? 'اختر قيمة صالحة من القائمة أو أدخل تاريخاً صحيحاً.' : 'Choose a valid list value or enter a valid date.',
                        'sqref' => $definition['column'].'2:'.$definition['column'].$lastRow] as $key => $value) {
                        $validation->setAttribute($key, $value);
                    }
                    if ($definition['type'] === 'custom_date') {
                        $cell = $definition['column'].'2';
                        $validation->appendChild($sheet->createElementNS($sheet->documentElement->namespaceURI, 'formula1',
                            'OR('.$cell.'="",AND(ISNUMBER('.$cell.'),'.$cell.'>=1,'.$cell.'<=2958465),AND(ISTEXT('.$cell.'),LEN('.$cell.')=10,MID('.$cell.',3,1)="/",MID('.$cell.',6,1)="/",IFERROR(TEXT(DATE(RIGHT('.$cell.',4),MID('.$cell.',4,2),LEFT('.$cell.',2)),"dd/mm/yyyy")='.$cell.',FALSE)))'));
                    } elseif ($definition['type'] === 'decimal') {
                        $validation->setAttribute('operator', $definition['operator']);
                        $validation->appendChild($sheet->createElementNS($sheet->documentElement->namespaceURI, 'formula1', $definition['formula']));
                    } else {
                        $validation->appendChild($sheet->createElementNS($sheet->documentElement->namespaceURI, 'formula1', $definition['formula']));
                    }
                    $container->appendChild($validation);
                }
                $xpath = new DOMXPath($sheet);
                if ($sheetNumber === 1) {
                    $columns = $xpath->query('//*[local-name()="cols"]')->item(0);
                    if ($columns instanceof \DOMElement) {
                        foreach ($columns->getElementsByTagNameNS('*', 'col') as $column) {
                            if (in_array((int) $column->getAttribute('min'), [4, 5], true)) {
                                $column->setAttribute('style', (string) $dateStyle);
                            }
                        }
                    }
                } elseif ($sheetNumber === 2) {
                    $columns = $xpath->query('//*[local-name()="cols"]')->item(0);
                    if ($columns instanceof \DOMElement) {
                        foreach ($columns->getElementsByTagNameNS('*', 'col') as $column) {
                            if (array_intersect(range((int) $column->getAttribute('min'), (int) $column->getAttribute('max')), [5, 6]) !== []) {
                                $column->setAttribute('style', (string) $numericStyle);
                            }
                        }
                    }
                } else {
                    $conditional = $sheet->createElementNS($sheet->documentElement->namespaceURI, 'conditionalFormatting');
                    $conditional->setAttribute('sqref', 'D2:D'.(config('purchase-order-excel.max_items') + 1));
                    $rule = $sheet->createElementNS($sheet->documentElement->namespaceURI, 'cfRule');
                    $rule->setAttribute('type', 'expression');
                    $rule->setAttribute('dxfId', '0');
                    $rule->setAttribute('priority', '1');
                    $unknown = $locale === 'ar' ? 'مقاسات غير معروفة' : 'Unknown sizes';
                    $rule->appendChild($sheet->createElementNS($sheet->documentElement->namespaceURI, 'formula', '$C2="'.$unknown.'"'));
                    $conditional->appendChild($rule);
                    $sheet->documentElement->insertBefore($conditional, $xpath->query('/*/*[local-name()="dataValidations" or local-name()="pageMargins" or local-name()="drawing" or local-name()="extLst"]')->item(0));
                }
                $before = $xpath->query('/*/*[local-name()="pageMargins" or local-name()="drawing" or local-name()="extLst"]')->item(0);
                $sheet->documentElement->insertBefore($container, $before);
                $zip->addFromString($part, $sheet->saveXML());
            }
        } finally {
            $zip->close();
        }
    }

    /** @return array{date: int, numeric: int} */
    private function decorateStyles(ZipArchive $zip): array
    {
        $styles = new DOMDocument;
        $styles->loadXML($zip->getFromName('xl/styles.xml'), LIBXML_NONET);
        $namespace = $styles->documentElement->namespaceURI;
        $formats = $styles->getElementsByTagNameNS($namespace, 'numFmts')->item(0);
        if (! $formats instanceof \DOMElement) {
            $formats = $styles->createElementNS($namespace, 'numFmts');
            $styles->documentElement->insertBefore($formats, $styles->documentElement->firstChild);
        }
        $formatId = 166;
        foreach ($formats->getElementsByTagNameNS($namespace, 'numFmt') as $existingFormat) {
            $formatId = max($formatId, (int) $existingFormat->getAttribute('numFmtId') + 1);
        }
        foreach ([
            [$formatId, 'dd/mm/yyyy'],
            [$formatId + 1, '#,##0.################'],
        ] as [$id, $code]) {
            $format = $styles->createElementNS($namespace, 'numFmt');
            $format->setAttribute('numFmtId', (string) $id);
            $format->setAttribute('formatCode', $code);
            $formats->appendChild($format);
        }
        $formats->setAttribute('count', (string) $formats->getElementsByTagNameNS($namespace, 'numFmt')->length);
        $cellFormats = $styles->getElementsByTagNameNS($namespace, 'cellXfs')->item(0);
        $styleId = $cellFormats->getElementsByTagNameNS($namespace, 'xf')->length;
        foreach ([$formatId, $formatId + 1] as $index => $numberFormatId) {
            $xf = $styles->createElementNS($namespace, 'xf');
            foreach (['numFmtId' => (string) $numberFormatId, 'fontId' => '0', 'fillId' => '0', 'borderId' => '0', 'xfId' => '0', 'applyNumberFormat' => '1'] as $name => $value) {
                $xf->setAttribute($name, $value);
            }
            $cellFormats->appendChild($xf);
        }
        $cellFormats->setAttribute('count', (string) $cellFormats->getElementsByTagNameNS($namespace, 'xf')->length);
        $dxfs = $styles->getElementsByTagNameNS($namespace, 'dxfs')->item(0);
        if (! $dxfs instanceof \DOMElement) {
            $dxfs = $styles->createElementNS($namespace, 'dxfs');
            $styles->documentElement->appendChild($dxfs);
        }
        $dxf = $styles->createElementNS($namespace, 'dxf');
        $fill = $styles->createElementNS($namespace, 'fill');
        $pattern = $styles->createElementNS($namespace, 'patternFill');
        $pattern->setAttribute('patternType', 'solid');
        $color = $styles->createElementNS($namespace, 'fgColor');
        $color->setAttribute('rgb', 'FFD9D9D9');
        $pattern->appendChild($color);
        $fill->appendChild($pattern);
        $dxf->appendChild($fill);
        $dxfs->appendChild($dxf);
        $dxfs->setAttribute('count', (string) $dxfs->getElementsByTagNameNS($namespace, 'dxf')->length);
        $zip->addFromString('xl/styles.xml', $styles->saveXML());

        return ['date' => $styleId, 'numeric' => $styleId + 1];
    }

    private function columnName(int $index): string
    {
        $name = '';
        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)).$name;
            $index = intdiv($index, 26);
        }

        return $name;
    }

    private function quotedSheet(string $name): string
    {
        return "'".str_replace("'", "''", $name)."'";
    }

    private function labels(array $keys, string $locale): array
    {
        $labels = $locale === 'ar' ? ['import_reference' => 'مرجع الاستيراد *', 'supplier' => 'المورد *', 'receiving_location' => 'موقع الاستلام *', 'order_date' => 'تاريخ أمر الشراء (اختياري، الافتراضي تاريخ الإرسال)', 'expected_date' => 'تاريخ التسليم المتوقع', 'notes' => 'ملاحظات', 'product' => 'المنتج *', 'receiving_mode' => 'وضع الاستلام *', 'product_variant' => 'متغير المنتج (مطلوب للمقاسات المعروفة)', 'quantity' => 'الكمية المطلوبة *', 'unit_price' => 'سعر الوحدة *', 'discount' => 'الخصم', 'taxes' => 'الضرائب', 'line_notes' => 'ملاحظات البند'] : [
            'import_reference' => 'Import reference *', 'supplier' => 'Supplier *', 'receiving_location' => 'Receiving location *',
            'order_date' => 'Purchase order date (optional; defaults to submission date)', 'expected_date' => 'Expected delivery date', 'notes' => 'Notes',
            'product' => 'Product *', 'receiving_mode' => 'Receiving mode *', 'product_variant' => 'Product variant (required for known sizes)',
            'quantity' => 'Ordered quantity *', 'unit_price' => 'Unit price *', 'discount' => 'Discount', 'taxes' => 'Taxes',
        ];

        return array_map(fn (string $key): string => $labels[$key] ?? str($key)->replace('_', ' ')->title(), $keys);
    }

    private function instructions(string $locale): array
    {
        return $locale === 'ar' ? [
            'استخدم مرجع استيراد فريداً لكل أمر. اختر المرجع نفسه من القائمة في ورقة البنود؛ الرقم الرسمي لأمر الشراء يُنشأ تلقائياً.',
            'يمكن ترك تاريخ أمر الشراء فارغاً؛ سيُستخدم تاريخ إرسال ملف الاستيراد بتوقيت التطبيق، ويظل ثابتاً عند إعادة المحاولة. أدخل التاريخ بصيغة يوم/شهر/سنة للطلبات التاريخية.',
            'اختر المنتج أولاً، ثم وضع الاستلام: مقاسات معروفة، مقاسات غير معروفة، أو قياسي حسب المنتج.',
            'للمقاسات المعروفة اختر متغيراً تابعاً للمنتج. للمقاسات غير المعروفة اترك المتغير فارغاً؛ سيستخدم النظام مخزون القطع غير الموزعة المعتمد.',
            'افصل الضرائب المتعددة بفاصلة منقوطة. تحديد الضرائب المتعددة يظل نصياً لأن XLSX القياسي لا يدعم قائمة متعددة الاختيار دون ماكرو.',
            'سيتم تأكيد كل أمر صالح واستلامه بالكامل وتحديث المخزون والتكلفة. لا تُنشأ فاتورة مورد أو دفعة.',
        ] : [
            'Use one unique import reference per order. Select the same reference from the item-sheet dropdown; the official PO number is generated automatically.',
            'The purchase-order date may be blank. It defaults to the import submission date in the application timezone and remains stable on retries. Use DD/MM/YYYY for historical orders.',
            'Select Product first, then the Filament receiving mode: Known sizes, Unknown sizes, or Standard as applicable to that product.',
            'For known sizes select a variant belonging to the product. For unknown sizes leave Variant blank; the authoritative unallocated-pieces workflow is used.',
            'Separate multiple taxes with semicolons. Multi-tax entry remains textual because standard macro-free XLSX has no portable multi-select dropdown.',
            'Every valid order is confirmed and fully received, updating stock and inventory cost. No vendor bill or payment is created.',
        ];
    }

    private function row(array $values, ?Style $style = null): Row
    {
        return new Row(array_map(fn ($value): StringCell => new StringCell((string) $value, null), $values), $style);
    }
}

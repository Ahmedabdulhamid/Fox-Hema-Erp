<?php

namespace App\Modules\MasterData\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\InventoryCosting\Services\CategoryCostingManager;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Services\ProductsAccess;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Services\PurchasingAccess;
use App\Modules\Purchasing\Services\PurchasingPermissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use ZipArchive;

class MasterDataEmployeeTemplate
{
    private const FIRST_DATA_ROW = 2;

    /**
     * @return list<array{key: string, label: string, required: bool|string, type: string, default: string, width: float, options: list<string>, values: list<string>}>
     */
    public function fields(User $actor, string $resource, string $locale): array
    {
        $translate = fn (string $key): string => __('master_data.employee_headers.'.match (true) {
            $resource === 'suppliers' && $key === 'name' => 'supplier_name',
            $resource === 'categories' && $key === 'status' => 'active_category',
            default => $key,
        }, [], $locale);
        $field = fn (string $key, bool|string $required, string $type = 'text', string $default = '', float $width = 24, array $options = [], array $values = []): array => [
            'key' => $key,
            'label' => $translate($key).match ($required) {
                true => ' *',
                'conditional' => ' ('.__('master_data.employee_options.conditional', [], $locale).')',
                default => ' ('.__('master_data.optional', [], $locale).')',
            },
            'required' => $required,
            'type' => $type,
            'default' => $default,
            'width' => $width,
            'options' => $options,
            'values' => $values,
        ];
        $options = fn (string $key): array => $this->options($key, $resource, $actor, $locale);
        $status = $options('status');
        $active = array_search($status[0] ?? '', $status, true) === false ? '' : 'true';
        $base = match ($resource) {
            'brands' => [
                $field('name', true),
                $field('icon', false, 'image', '', 30),
                $field('status', false, 'list', $active, 20, $status, ['true', 'false']),
            ],
            'categories' => [
                $field('name', true),
                $field('parent_category', false, 'list', '', 38, $options('parent_category'), $this->parentValues($actor, $locale)),
                $field('status', false, 'list', $active, 20, $status, ['true', 'false']),
            ],
            'sizes' => [
                $field('name', true),
                $field('sort_order', true, 'whole', '0', 18),
                $field('status', false, 'list', $active, 20, $status, ['true', 'false']),
            ],
            'colors' => [
                $field('name', true),
                $field('hex_code', false, 'color', '', 18),
                $field('sort_order', true, 'whole', '0', 18),
                $field('status', false, 'list', $active, 20, $status, ['true', 'false']),
            ],
            'suppliers' => [
                $field('code', true, 'text', '', 20),
                $field('name', true),
                $field('contact', false),
                $field('phone', false, 'text', '', 22),
                $field('email', false, 'text', '', 28),
                $field('address', false, 'text', '', 36),
                $field('tax_number', false, 'text', '', 22),
                $field('payment_terms_days', true, 'whole', '0', 24),
                $field('notes', false, 'text', '', 36),
                $field('status', false, 'list', $active, 20, $status, ['true', 'false']),
            ],
            'taxes' => [
                $field('name', true),
                $field('type', true, 'list', 'percentage', 20, $options('type'), ['percentage', 'fixed']),
                $field('rate', true, 'decimal', '0.0000', 18),
                $field('price_inclusion', true, 'list', 'excluded', 24, $options('price_inclusion'), ['excluded', 'included']),
                $field('usage', true, 'list', 'sales', 20, $options('usage'), ['sales', 'purchases', 'both']),
                $field('purchase_treatment', 'conditional', 'list', '', 38, $options('purchase_treatment'), ['recoverable', 'capitalizable']),
                $field('effective_from', false, 'date', '', 20),
                $field('effective_to', false, 'date', '', 20),
                $field('status', false, 'list', $active, 20, $status, ['true', 'false']),
            ],
            'discounts' => [
                $field('name', true),
                $field('type', true, 'list', 'percentage', 20, $options('type'), ['percentage', 'fixed']),
                $field('value', true, 'decimal', '0.0000', 18),
                $field('scope', true, 'list', 'product', 20, $options('scope'), ['product', 'order']),
                $field('usage', true, 'list', 'sales', 20, $options('usage'), ['sales', 'purchases', 'both']),
                $field('supplier', false, 'list', '', 32, $options('supplier'), $this->supplierValues($actor, $locale)),
                $field('starts_at', false, 'datetime', '', 22),
                $field('ends_at', false, 'datetime', '', 22),
                $field('is_stackable', false, 'list', 'false', 20, $options('boolean'), ['true', 'false']),
                $field('status', false, 'list', $active, 20, $status, ['true', 'false']),
            ],
            default => throw new RuntimeException('Unsupported master data resource.'),
        };

        if ($resource === 'categories' && app(CategoryCostingManager::class)->canUpdate($actor)) {
            $methodOptions = [];
            $methodValues = [];
            foreach (CategoryCostingManager::METHODS as $value => $label) {
                $methodValues[] = $value;
                $methodOptions[] = __($label, [], $locale);
            }
            $base[] = $field('costing_method', 'conditional', 'list', 'avco', 30, $methodOptions, $methodValues);
            $base[] = $field('costing_note', false, 'text', '', 40);
        }

        return $base;
    }

    public function write(User $actor, string $resource, string $path, string $locale): void
    {
        if (! in_array($locale, ['ar', 'en'], true)) {
            throw new RuntimeException(__('master_data.invalid_locale'));
        }
        $lock = @fopen($path.'.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot lock generated template.');
        }
        $temporary = tempnam(dirname($path), 'master-data-template-');
        if ($temporary === false) {
            fclose($lock);
            throw new RuntimeException('Cannot allocate generated template.');
        }
        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock generated template.');
            }
            $fields = $this->fields($actor, $resource, $locale);
            $headers = array_column($fields, 'label');
            $headers[] = 'record_identity';
            $writer = new Writer;
            $writer->openToFile($temporary);
            try {
                $sheet = $writer->getCurrentSheet();
                $sheet->setName(__('master_data.template_sheet', [], $locale));
                $sheet->setSheetView((new SheetView)->setFreezeRow(2)->setRightToLeft($locale === 'ar'));
                foreach ($fields as $index => $field) {
                    $sheet->setColumnWidth($field['width'], $index + 1);
                }
                $sheet->setColumnWidth(20, count($fields) + 1);
                $headerStyle = (new Style)->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('008C74')->setShouldWrapText();
                $writer->addRow($this->row($headers, $headerStyle));

                $writer->addNewSheetAndMakeItCurrent()->setName(__('master_data.instructions_sheet', [], $locale))->setColumnWidth(110, 1);
                $writer->getCurrentSheet()->setSheetView((new SheetView)->setRightToLeft($locale === 'ar'));
                foreach ($this->instructions($resource, $fields, $locale) as $instruction) {
                    $writer->addRow($this->row([$instruction]));
                }

                $references = $this->referenceLists($fields);
                if ($references === []) {
                    $references = ['List0' => ['']];
                }
                $writer->addNewSheetAndMakeItCurrent()->setName(__('master_data.references_sheet', [], $locale))->setIsVisible(false);
                $writer->getCurrentSheet()->setSheetView((new SheetView)->setRightToLeft($locale === 'ar'));
                $referenceHeaders = array_keys($references);
                $writer->addRow($this->row($referenceHeaders));
                $maximum = max([1, ...array_map('count', $references)]);
                foreach (range(0, $maximum - 1) as $row) {
                    $writer->addRow($this->row(array_map(
                        fn (array $values): string => (string) ($values[$row] ?? ''),
                        array_values($references),
                    )));
                }
            } finally {
                $writer->close();
            }
            $this->decorate($temporary, $fields, $references, $locale);
            if (! is_file($temporary) || filesize($temporary) === false || filesize($temporary) < 1) {
                throw new RuntimeException('Generated template is empty.');
            }
            if (! @rename($temporary, $path)) {
                throw new RuntimeException('Cannot publish generated template.');
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public function writeExport(User $actor, string $resource, string $path, string $locale, iterable $records): void
    {
        if (! in_array($locale, ['ar', 'en'], true)) {
            throw new RuntimeException(__('master_data.invalid_locale'));
        }
        $fields = $this->fields($actor, $resource, $locale);
        $headers = array_column($fields, 'label');
        $headers[] = __('master_data.record_identity', [], $locale);

        $writer = new Writer;
        $writer->openToFile($path);
        try {
            $sheet = $writer->getCurrentSheet();
            $sheet->setName(__('master_data.export_sheet', [], $locale));
            $sheet->setSheetView((new SheetView)->setFreezeRow(2)->setRightToLeft($locale === 'ar'));
            foreach ($fields as $index => $field) {
                $sheet->setColumnWidth($field['width'], $index + 1);
            }
            $sheet->setColumnWidth(20, count($fields) + 1);
            $headerStyle = (new Style)->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('008C74')->setShouldWrapText();
            $writer->addRow(Row::fromValues($headers, $headerStyle));

            foreach ($records as $record) {
                $writer->addRow(Row::fromValues($this->exportValues($actor, $record, $resource, $locale, $fields)));
            }
        } finally {
            $writer->close();
        }
        $this->decorateExport($path, $fields, $locale);
    }

    /**
     * @param  list<array{key: string, label: string, required: bool|string, type: string, default: string, width: float, options: list<string>, values: list<string>}>  $fields
     * @return list<mixed>
     */
    private function exportValues(User $actor, Model $record, string $resource, string $locale, array $fields): array
    {
        $active = fn (bool $value): string => __(
            'master_data.employee_options.status.'.($value ? 'active' : 'inactive'),
            [],
            $locale,
        );
        $enum = fn (string $key, ?string $value): string => $value === null
            ? ''
            : __("master_data.employee_options.{$key}.{$value}", [], $locale);

        $values = match ($resource) {
            'brands' => [
                $record->name,
                (string) ($record->icon ?? ''),
                $active((bool) $record->is_active),
            ],
            'categories' => [
                $record->name,
                $record->parent ? $record->parent->name.' — '.$record->parent->code : __('master_data.employee_options.none', [], $locale),
                $active((bool) $record->is_active),
            ],
            'sizes' => [
                $record->name,
                (int) $record->sort_order,
                $active((bool) $record->is_active),
            ],
            'colors' => [
                $record->name,
                (string) ($record->hex_code ?? ''),
                (int) $record->sort_order,
                $active((bool) $record->is_active),
            ],
            'suppliers' => [
                (string) $record->code,
                $record->name,
                (string) ($record->contact ?? ''),
                (string) ($record->phone ?? ''),
                (string) ($record->email ?? ''),
                (string) ($record->address ?? ''),
                (string) ($record->tax_number ?? ''),
                (int) $record->payment_terms_days,
                (string) ($record->notes ?? ''),
                $active((bool) $record->is_active),
            ],
            'taxes' => [
                $record->name,
                $enum('type', $record->type),
                (float) $record->rate,
                $enum('price_inclusion', $record->price_inclusion),
                $enum('usage', $record->usage),
                $record->purchase_treatment
                    ? __('master_data.employee_options.purchase_treatment.'.($record->purchase_treatment === 'capitalizable' ? 'capitalizable' : 'recoverable'), [], $locale)
                    : __('master_data.employee_options.none', [], $locale),
                $record->effective_from?->toDateString(),
                $record->effective_to?->toDateString(),
                $active((bool) $record->is_active),
            ],
            'discounts' => [
                $record->name,
                $enum('type', $record->type),
                (float) $record->value,
                $enum('scope', $record->scope),
                $enum('usage', $record->usage),
                $record->supplier ? $record->supplier->name.' — '.$record->supplier->code : __('master_data.employee_options.supplier_empty', [], $locale),
                $record->starts_at?->format('Y-m-d H:i'),
                $record->ends_at?->format('Y-m-d H:i'),
                __(
                    'master_data.employee_options.boolean.'.($record->is_stackable ? 'yes' : 'no'),
                    [],
                    $locale,
                ),
                $active((bool) $record->is_active),
            ],
            default => throw new RuntimeException('Unsupported master data resource.'),
        };

        if ($resource === 'categories') {
            $costing = $record->inventoryValuationSetting;
            if (app(CategoryCostingManager::class)->canUpdate($actor)) {
                $method = $costing?->costing_method;
                $values[] = $method
                    ? __(CategoryCostingManager::METHODS[$method], [], $locale)
                    : __('master_data.employee_options.none', [], $locale);
                $values[] = (string) ($costing?->note ?? '');
            }
        }

        $values[] = (string) $record->uuid;

        return array_map($this->sanitizeExportCell(...), $values);
    }

    private function sanitizeExportCell(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $value = mb_substr($value, 0, config('master-data.max_cell_chars'), 'UTF-8');
        if (preg_match('/^[\s\x00-\x20]*[=+\-@]/u', $value)) {
            return "'".mb_substr($value, 0, config('master-data.max_cell_chars') - 1, 'UTF-8');
        }

        return $value;
    }

    /**
     * @param  list<array{key: string, label: string, required: bool|string, type: string, default: string, width: float, options: list<string>, values: list<string>}>  $fields
     */
    private function decorateExport(string $path, array $fields, string $locale): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Cannot open generated export workbook.');
        }
        try {
            $sheet = new \DOMDocument;
            if (! $sheet->loadXML((string) $zip->getFromName('xl/worksheets/sheet1.xml'), LIBXML_NONET)) {
                throw new RuntimeException('Cannot read generated export sheet.');
            }
            $xpath = new \DOMXPath($sheet);
            $sheetNamespace = $sheet->documentElement->namespaceURI;
            $data = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]')->length;
            $lastColumn = $this->columnName(count($fields) + 1);
            $lastRow = max(1, $data);

            $sheetFormat = $xpath->query('//*[local-name()="sheetFormatPr"]')->item(0);
            if ($sheetFormat instanceof \DOMElement) {
                $sheetFormat->setAttribute('defaultRowHeight', '22');
            }
            $headerRow = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"][@r="1"]')->item(0);
            if ($headerRow instanceof \DOMElement) {
                $headerRow->setAttribute('ht', '38');
                $headerRow->setAttribute('customHeight', '1');
            }
            foreach ($xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row) {
                if ($row instanceof \DOMElement && $row->getAttribute('r') !== '1') {
                    $row->setAttribute('ht', '22');
                    $row->setAttribute('customHeight', '1');
                }
            }

            $identity = count($fields) + 1;
            $columns = $xpath->query('//*[local-name()="cols"]')->item(0);
            if (! $columns instanceof \DOMElement) {
                $columns = $sheet->createElementNS($sheetNamespace, 'cols');
                $sheet->documentElement->insertBefore($columns, $xpath->query('//*[local-name()="sheetData"]')->item(0));
            }
            $identityColumn = $sheet->createElementNS($sheetNamespace, 'col');
            $identityColumn->setAttribute('min', (string) $identity);
            $identityColumn->setAttribute('max', (string) $identity);
            $identityColumn->setAttribute('hidden', '1');
            $identityColumn->setAttribute('width', '20');
            $columns->appendChild($identityColumn);

            $autoFilter = $sheet->createElementNS($sheetNamespace, 'autoFilter');
            $autoFilter->setAttribute('ref', 'A1:'.$lastColumn.$lastRow);
            $sheet->documentElement->appendChild($autoFilter);
            $zip->addFromString('xl/worksheets/sheet1.xml', $sheet->saveXML());
        } finally {
            $zip->close();
        }
    }

    /** @param list<string> $values */
    private function row(array $values, ?Style $style = null): Row
    {
        return new Row(array_map(static fn (string $value): StringCell => new StringCell($value, null), $values), $style);
    }

    private function options(string $key, string $resource, User $actor, string $locale): array
    {
        return match ($key) {
            'status' => [
                __('master_data.employee_options.status.active', [], $locale),
                __('master_data.employee_options.status.inactive', [], $locale),
            ],
            'boolean' => [
                __('master_data.employee_options.boolean.yes', [], $locale),
                __('master_data.employee_options.boolean.no', [], $locale),
            ],
            'type' => [
                __('master_data.employee_options.type.percentage', [], $locale),
                __('master_data.employee_options.type.fixed', [], $locale),
            ],
            'usage' => [
                __('master_data.employee_options.usage.sales', [], $locale),
                __('master_data.employee_options.usage.purchases', [], $locale),
                __('master_data.employee_options.usage.both', [], $locale),
            ],
            'scope' => [
                __('master_data.employee_options.scope.product', [], $locale),
                __('master_data.employee_options.scope.order', [], $locale),
            ],
            'price_inclusion' => [
                __('master_data.employee_options.price_inclusion.excluded', [], $locale),
                __('master_data.employee_options.price_inclusion.included', [], $locale),
            ],
            'purchase_treatment' => [
                __('master_data.employee_options.purchase_treatment.recoverable', [], $locale),
                __('master_data.employee_options.purchase_treatment.capitalizable', [], $locale),
                __('master_data.employee_options.none', [], $locale),
            ],
            'parent_category' => $this->categoryOptions($actor, $locale),
            'supplier' => $this->authorizedSupplierOptions($actor, $locale),
            default => [],
        };
    }

    private function categoryOptions(User $actor, string $locale): array
    {
        app(ProductsAccess::class)->authorize($actor, 'products.categories.view');
        $categories = Category::query()->whereNull('parent_id')->where('is_active', true)->orderBy('name')->orderBy('code')->get(['id', 'name', 'code']);
        $labels = $this->uniqueLabels($categories);

        return [__('master_data.employee_options.none', [], $locale), ...$labels];
    }

    private function authorizedSupplierOptions(User $actor, string $locale): array
    {
        if (! app(PurchasingAccess::class)->allows($actor, PurchasingPermissions::VIEW)) {
            return [__('master_data.employee_options.supplier_empty', [], $locale)];
        }
        $suppliers = Supplier::query()->where('is_active', true)->orderBy('name')->orderBy('code')->get(['id', 'name', 'code']);

        return [__('master_data.employee_options.supplier_empty', [], $locale), ...$this->uniqueLabels($suppliers)];
    }

    /**
     * @param  Collection<int, Model>  $records
     * @return list<string>
     */
    private function uniqueLabels(Collection $records): array
    {
        $labels = [];
        foreach ($records as $record) {
            $name = (string) $record->name;
            $code = trim((string) $record->code);
            $labels[] = $code === '' ? $name : $name.' — '.$code;
        }

        return $labels;
    }

    private function parentValues(User $actor, string $locale): array
    {
        app(ProductsAccess::class)->authorize($actor, 'products.categories.view');
        $categories = Category::query()->whereNull('parent_id')->where('is_active', true)->orderBy('name')->orderBy('code')->get(['id', 'name', 'code']);

        return ['', ...$categories->map(fn (Category $category): string => $category->name.' — '.$category->code)->all()];
    }

    private function supplierValues(User $actor, string $locale): array
    {
        if (! app(PurchasingAccess::class)->allows($actor, PurchasingPermissions::VIEW)) {
            return [''];
        }
        $suppliers = Supplier::query()->where('is_active', true)->orderBy('name')->orderBy('code')->get(['id', 'name', 'code']);

        return ['', ...$suppliers->map(fn (Supplier $supplier): string => $supplier->name.' — '.$supplier->code)->all()];
    }

    /**
     * @param  list<array{key: string, label: string, required: bool|string, type: string, default: string, width: float, options: list<string>, values: list<string>}>  $fields
     * @return array<string, list<string>>
     */
    private function referenceLists(array $fields): array
    {
        $references = [];
        foreach ($fields as $field) {
            if ($field['type'] === 'list') {
                $references['List'.count($references)] = array_values($field['options']);
            }
        }

        return $references;
    }

    private function decorate(string $path, array $fields, array $references, string $locale): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Cannot open generated template.');
        }
        try {
            $workbook = new \DOMDocument;
            $workbookXml = $zip->getFromName('xl/workbook.xml');
            if (! is_string($workbookXml) || $workbookXml === '' || ! $workbook->loadXML($workbookXml, LIBXML_NONET)) {
                throw new RuntimeException('Cannot read generated workbook metadata.');
            }
            $sheet = new \DOMDocument;
            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            if (! is_string($sheetXml) || $sheetXml === '' || ! $sheet->loadXML($sheetXml, LIBXML_NONET)) {
                throw new RuntimeException('Cannot read generated import sheet.');
            }
            $styles = new \DOMDocument;
            $stylesXml = $zip->getFromName('xl/styles.xml');
            if (! is_string($stylesXml) || $stylesXml === '' || ! $styles->loadXML($stylesXml, LIBXML_NONET)) {
                throw new RuntimeException('Cannot read generated workbook styles.');
            }
            $namespace = $workbook->documentElement->namespaceURI;
            $names = $workbook->getElementsByTagNameNS($namespace, 'definedNames')->item(0);
            if (! $names instanceof \DOMElement) {
                $names = $workbook->createElementNS($namespace, 'definedNames');
            } else {
                while ($names->firstChild !== null) {
                    $names->removeChild($names->firstChild);
                }
            }
            $listIndex = 0;
            foreach ($fields as $index => $field) {
                if (! in_array($field['type'], ['list', 'whole', 'decimal', 'date', 'datetime', 'color'], true)) {
                    continue;
                }
                if ($field['type'] === 'list') {
                    $name = 'MasterDataList'.$listIndex;
                    $list = $workbook->createElementNS($namespace, 'definedName');
                    $list->setAttribute('name', $name);
                    $column = $this->columnName($listIndex + 1);
                    $last = max(2, count($field['options']) + 1);
                    $referenceSheet = str_replace("'", "''", __('master_data.references_sheet', [], $locale));
                    $list->appendChild($workbook->createTextNode("'".$referenceSheet."'!$".$column.'$2:$'.$column.'$'.$last));
                    $names->appendChild($list);
                }
                $sheetNamespace = $sheet->documentElement->namespaceURI;
                $validations = $sheet->getElementsByTagNameNS($sheetNamespace, 'dataValidations')->item(0);
                $isNewValidations = ! $validations instanceof \DOMElement;
                if (! $validations instanceof \DOMElement) {
                    $validations = $sheet->createElementNS($sheetNamespace, 'dataValidations');
                }
                $validation = $sheet->createElementNS($sheetNamespace, 'dataValidation');
                $attributes = [
                    'allowBlank' => '1',
                    'showErrorMessage' => '1',
                    'showInputMessage' => '1',
                    'errorStyle' => $field['key'] === 'parent_category' ? 'warning' : 'stop',
                    'sqref' => $this->columnName($index + 1).self::FIRST_DATA_ROW.':'.$this->columnName($index + 1).(config('master-data.max_rows') + 1),
                ];
                if ($field['type'] === 'list') {
                    $attributes += ['type' => 'list', 'showDropDown' => '0'];
                    $validation->appendChild($sheet->createElementNS($sheetNamespace, 'formula1', $name));
                } elseif ($field['type'] === 'whole') {
                    $attributes += ['type' => 'whole', 'operator' => 'between'];
                    $validation->appendChild($sheet->createElementNS($sheetNamespace, 'formula1', '0'));
                    $validation->appendChild($sheet->createElementNS($sheetNamespace, 'formula2', $field['key'] === 'payment_terms_days' ? '65535' : '4294967295'));
                } elseif ($field['type'] === 'decimal') {
                    $attributes += ['type' => 'custom'];
                    $cell = $this->columnName($index + 1).self::FIRST_DATA_ROW;
                    $typeCell = '$B'.self::FIRST_DATA_ROW;
                    $percentage = str_replace('"', '""', __('master_data.employee_options.type.percentage', [], $locale));
                    $maximum = $field['key'] === 'rate' ? '99999999.9999' : '9999999999999999.9999';
                    $validation->appendChild($sheet->createElementNS(
                        $sheetNamespace,
                        'formula1',
                        'AND(ISNUMBER('.$cell.'),'.$cell.'>=0,ROUND('.$cell.',4)='.$cell.',IF('.$typeCell.'="'.$percentage.'",'.$cell.'<=100,'.$cell.'<='.$maximum.'))',
                    ));
                } elseif ($field['type'] === 'color') {
                    $attributes += ['type' => 'custom'];
                    $cell = $this->columnName($index + 1).self::FIRST_DATA_ROW;
                    $clear = str_replace('"', '""', __('master_data.employee_options.clear', [], $locale));
                    $validation->appendChild($sheet->createElementNS(
                        $sheetNamespace,
                        'formula1',
                        'OR('.$cell.'="",'.$cell.'="'.$clear.'",AND(LEN('.$cell.')=7,LEFT('.$cell.',1)="#",IFERROR(HEX2DEC(RIGHT('.$cell.',6))>=0,FALSE)))',
                    ));
                } else {
                    $attributes += ['type' => 'custom'];
                    $cell = $this->columnName($index + 1).self::FIRST_DATA_ROW;
                    $clear = str_replace('"', '""', __('master_data.employee_options.clear', [], $locale));
                    $validation->appendChild($sheet->createElementNS(
                        $sheetNamespace,
                        'formula1',
                        'OR('.$cell.'="",'.$cell.'="'.$clear.'",AND(ISNUMBER('.$cell.'),'.$cell.'>=2,'.$cell.'<=2958465))',
                    ));
                }
                foreach ($attributes as $attribute => $value) {
                    $validation->setAttribute($attribute, $value);
                }
                $validations->appendChild($validation);
                $validations->setAttribute('count', (string) $validations->getElementsByTagNameNS($sheetNamespace, 'dataValidation')->length);
                $before = null;
                foreach ($sheet->documentElement->childNodes as $node) {
                    if (in_array($node->localName, ['hyperlinks', 'printOptions', 'pageMargins', 'pageSetup', 'headerFooter', 'drawing', 'legacyDrawing', 'extLst'], true)) {
                        $before = $node;
                        break;
                    }
                }
                if ($isNewValidations) {
                    $sheet->documentElement->insertBefore($validations, $before);
                }
                if ($field['type'] === 'list') {
                    $listIndex++;
                }
            }
            $calculation = $workbook->getElementsByTagNameNS($namespace, 'calcPr')->item(0);
            if ($names->parentNode === null) {
                $workbook->documentElement->insertBefore($names, $calculation);
            }
            $xpath = new \DOMXPath($sheet);
            $column = $sheet->createElementNS($sheet->documentElement->namespaceURI, 'col');
            $column->setAttribute('min', (string) (count($fields) + 1));
            $column->setAttribute('max', (string) (count($fields) + 1));
            $column->setAttribute('hidden', '1');
            $column->setAttribute('width', '20');
            $columns = $xpath->query('//*[local-name()="cols"]')->item(0);
            if ($columns instanceof \DOMElement) {
                $columns->appendChild($column);
            }
            $sheetFormat = $xpath->query('//*[local-name()="sheetFormatPr"]')->item(0);
            if ($sheetFormat instanceof \DOMElement) {
                $sheetFormat->setAttribute('defaultRowHeight', '42');
            }
            $headerRow = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"][@r="1"]')->item(0);
            if ($headerRow instanceof \DOMElement) {
                $headerRow->setAttribute('ht', '38');
                $headerRow->setAttribute('customHeight', '1');
            }
            $this->applyColumnFormats($styles, $sheet, $fields);

            $modifications = [
                'xl/workbook.xml' => $workbook->saveXML(),
                'xl/worksheets/sheet1.xml' => $sheet->saveXML(),
                'xl/styles.xml' => $styles->saveXML(),
            ];
            foreach ($modifications as $entry => $xml) {
                if (! is_string($xml) || $xml === '') {
                    throw new RuntimeException('Cannot serialize generated workbook entry: '.$entry);
                }
                if ($zip->locateName($entry) === false) {
                    throw new RuntimeException('Generated workbook entry is missing: '.$entry);
                }
                if ($zip->addFromString($entry, $xml) !== true) {
                    throw new RuntimeException('Cannot write generated workbook entry: '.$entry);
                }
            }
            if ($zip->close() !== true) {
                throw new RuntimeException('Cannot finalize generated workbook.');
            }
            $zip = null;
        } finally {
            if ($zip instanceof ZipArchive) {
                $zip->close();
            }
        }
    }

    /**
     * @param  list<array{key: string, label: string, required: bool|string, type: string, default: string, width: float, options: list<string>, values: list<string>}>  $fields
     */
    private function applyColumnFormats(\DOMDocument $styles, \DOMDocument $sheet, array $fields): void
    {
        $namespace = $styles->documentElement->namespaceURI;
        $cellXfs = $styles->getElementsByTagNameNS($namespace, 'cellXfs')->item(0);
        if (! $cellXfs instanceof \DOMElement) {
            throw new RuntimeException('Generated workbook styles are incomplete.');
        }
        $nextFormatId = 164;
        foreach ($styles->getElementsByTagNameNS($namespace, 'numFmt') as $numberFormat) {
            $nextFormatId = max($nextFormatId, (int) $numberFormat->getAttribute('numFmtId') + 1);
        }
        $styleIds = [];
        foreach ([
            'text' => ['format' => '@', 'numFmtId' => 49],
            'whole' => ['format' => '0', 'numFmtId' => 1],
            'decimal' => ['format' => '0.0000', 'numFmtId' => null],
            'date' => ['format' => 'yyyy-mm-dd', 'numFmtId' => null],
            'datetime' => ['format' => 'yyyy-mm-dd hh:mm', 'numFmtId' => null],
        ] as $type => $format) {
            $numFmtId = $format['numFmtId'];
            if ($numFmtId === null) {
                $numberFormats = $styles->getElementsByTagNameNS($namespace, 'numFmts')->item(0);
                if (! $numberFormats instanceof \DOMElement) {
                    $numberFormats = $styles->createElementNS($namespace, 'numFmts');
                    $fonts = $styles->getElementsByTagNameNS($namespace, 'fonts')->item(0);
                    $styles->documentElement->insertBefore($numberFormats, $fonts);
                }
                $numberFormat = null;
                foreach ($numberFormats->getElementsByTagNameNS($namespace, 'numFmt') as $existingFormat) {
                    if ($existingFormat->getAttribute('formatCode') === $format['format']) {
                        $numberFormat = $existingFormat;
                        break;
                    }
                }
                if ($numberFormat === null) {
                    $numberFormat = $styles->createElementNS($namespace, 'numFmt');
                    $numberFormat->setAttribute('numFmtId', (string) $nextFormatId);
                    $numberFormat->setAttribute('formatCode', $format['format']);
                    $numberFormats->appendChild($numberFormat);
                    $numberFormats->setAttribute('count', (string) $numberFormats->getElementsByTagNameNS($namespace, 'numFmt')->length);
                    $numFmtId = $nextFormatId++;
                } else {
                    $numFmtId = (int) $numberFormat->getAttribute('numFmtId');
                }
            }
            $xf = $styles->createElementNS($namespace, 'xf');
            foreach (['numFmtId' => (string) $numFmtId, 'fontId' => '0', 'fillId' => '0', 'borderId' => '0', 'xfId' => '0', 'applyNumberFormat' => '1'] as $name => $value) {
                $xf->setAttribute($name, $value);
            }
            $styleIds[$type] = $cellXfs->getElementsByTagNameNS($namespace, 'xf')->length;
            $cellXfs->appendChild($xf);
        }
        $cellXfs->setAttribute('count', (string) $cellXfs->getElementsByTagNameNS($namespace, 'xf')->length);
        $xpath = new \DOMXPath($sheet);
        $columns = $xpath->query('//*[local-name()="cols"]')->item(0);
        if (! $columns instanceof \DOMElement) {
            $columns = $sheet->createElementNS($sheet->documentElement->namespaceURI, 'cols');
            $sheet->documentElement->insertBefore($columns, $xpath->query('//*[local-name()="sheetData"]')->item(0));
        }
        $attributesByIndex = [];
        foreach ($columns->getElementsByTagNameNS('*', 'col') as $existingColumn) {
            $start = (int) $existingColumn->getAttribute('min');
            $end = (int) $existingColumn->getAttribute('max');
            $attributes = [];
            foreach ($existingColumn->attributes as $attribute) {
                if (! in_array($attribute->name, ['min', 'max'], true)) {
                    $attributes[$attribute->name] = $attribute->value;
                }
            }
            for ($index = $start; $index <= $end; $index++) {
                $attributesByIndex[$index] = $attributes;
            }
        }
        foreach ($fields as $index => $field) {
            $format = match ($field['type']) {
                'whole' => 'whole',
                'decimal' => 'decimal',
                'date' => 'date',
                'datetime' => 'datetime',
                default => 'text',
            };
            $attributesByIndex[$index + 1] = [...($attributesByIndex[$index + 1] ?? []), 'style' => (string) $styleIds[$format]];
        }
        $identityIndex = count($fields) + 1;
        $attributesByIndex[$identityIndex] = [
            ...($attributesByIndex[$identityIndex] ?? []),
            'hidden' => '1',
            'style' => (string) $styleIds['text'],
        ];
        while ($columns->firstChild !== null) {
            $columns->removeChild($columns->firstChild);
        }
        ksort($attributesByIndex);
        foreach ($attributesByIndex as $index => $attributes) {
            $column = $sheet->createElementNS($sheet->documentElement->namespaceURI, 'col');
            $column->setAttribute('min', (string) $index);
            $column->setAttribute('max', (string) $index);
            foreach ($attributes as $name => $value) {
                $column->setAttribute($name, $value);
            }
            $columns->appendChild($column);
        }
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

    private function instructions(string $resource, array $fields, string $locale): array
    {
        $instructions = [
            __('master_data.employee_instructions.title', [], $locale),
            __('master_data.employee_instructions.blank', [], $locale),
            __('master_data.employee_instructions.clear', [], $locale),
            __('master_data.employee_instructions.required', [], $locale),
        ];
        if ($resource === 'brands') {
            $instructions[] = __('master_data.employee_instructions.brand_image', [], $locale);
        }
        if ($resource === 'categories') {
            $instructions[] = __('master_data.employee_instructions.category_parent', [], $locale);
            if (in_array('costing_method', array_column($fields, 'key'), true)) {
                $instructions[] = __('master_data.employee_instructions.category_costing', [], $locale);
            }
        }
        if (in_array($resource, ['taxes', 'discounts'], true)) {
            $instructions[] = __('master_data.employee_instructions.conditional', [], $locale);
        }
        if (in_array('date', array_column($fields, 'type'), true) || in_array('datetime', array_column($fields, 'type'), true)) {
            $instructions[] = __('master_data.employee_instructions.datetime', [], $locale);
        }

        return $instructions;
    }
}

<?php

namespace App\Modules\MasterData\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\RequestAuthorizationFacts;
use App\Modules\Discounts\Models\Discount;
use App\Modules\Discounts\Services\DiscountManager;
use App\Modules\InventoryCosting\Services\CategoryCostingManager;
use App\Modules\MasterData\Jobs\RunMasterDataExport;
use App\Modules\MasterData\Jobs\RunMasterDataImport;
use App\Modules\MasterData\Models\MasterDataOperation;
use App\Modules\MasterData\Models\MasterDataOperationChunk;
use App\Modules\MasterData\Models\MasterDataOperationRow;
use App\Modules\Products\Models\Brand;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\Size;
use App\Modules\Products\Services\ProductCatalogManager;
use App\Modules\Products\Services\ProductImageManager;
use App\Modules\Products\Services\ProductsAccess;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Services\PurchasingAccess;
use App\Modules\Purchasing\Services\PurchasingPermissions;
use App\Modules\Purchasing\Services\SupplierService;
use App\Modules\Taxes\Models\Tax;
use App\Modules\Taxes\Services\DefinitionAccess;
use App\Modules\Taxes\Services\TaxManager;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use XMLReader;
use ZipArchive;

class MasterDataManager
{
    private const CLEAR_VALUE = '__MASTER_DATA_CLEAR__';

    public const RESOURCES = [
        'brands' => Brand::class,
        'categories' => Category::class,
        'sizes' => Size::class,
        'colors' => Color::class,
        'suppliers' => Supplier::class,
        'taxes' => Tax::class,
        'discounts' => Discount::class,
    ];

    public const HEADERS = [
        'brands' => ['uuid', 'name', 'slug', 'is_active'],
        'categories' => ['uuid', 'code', 'name', 'parent_uuid', 'parent_code', 'is_active'],
        'sizes' => ['uuid', 'name', 'sort_order', 'is_active'],
        'colors' => ['uuid', 'name', 'hex_code', 'sort_order', 'is_active'],
        'suppliers' => ['uuid', 'code', 'name', 'contact', 'phone', 'email', 'address', 'tax_number', 'payment_terms_days', 'notes', 'is_active'],
        'taxes' => ['uuid', 'code', 'name', 'type', 'rate', 'price_inclusion', 'usage', 'purchase_treatment', 'effective_from', 'effective_to', 'is_active'],
        'discounts' => ['uuid', 'code', 'name', 'type', 'value', 'scope', 'usage', 'supplier_code', 'starts_at', 'ends_at', 'is_stackable', 'is_active'],
    ];

    public function authorize(User $actor, string $resource, string $operation): void
    {
        abort_unless(isset(self::RESOURCES[$resource]), 404);
        $this->authorizeResourceView($actor, $resource);
        if ($operation === 'template') {
            return;
        }
        abort_unless(in_array($operation, ['import', 'export'], true), 403);
        if (! $actor->isGlobalSuperAdmin()) {
            abort_unless($actor->hasPermissionTo($this->requiredPermission($resource, $operation)), 403);
        }
    }

    private function requiredPermission(string $resource, string $operation): string
    {
        $prefix = match ($resource) {
            'brands' => 'products.brands',
            'categories' => 'products.categories',
            'sizes' => 'products.sizes',
            'colors' => 'products.colors',
            'suppliers' => 'purchasing.suppliers',
            'taxes' => 'taxes',
            'discounts' => 'discounts',
        };

        return match ($operation) {
            'import' => $prefix.'.import',
            'export' => $prefix.'.export',
        };
    }

    private function authorizeImportMode(User $actor, string $resource, string $mode): void
    {
        $operations = match ($mode) {
            'create_only' => ['create'],
            'update_existing' => ['update'],
            'create_or_update' => ['create', 'update'],
            default => abort(422),
        };
        if ($resource === 'suppliers') {
            $operations[] = 'deactivate';
        }
        foreach ($operations as $operation) {
            match ($resource) {
                'brands', 'categories', 'sizes', 'colors' => app(ProductsAccess::class)->authorize($actor, 'products.'.$resource.'.'.$operation),
                'suppliers' => app(PurchasingAccess::class)->authorize($actor, 'purchasing.suppliers.'.$operation),
                'taxes', 'discounts' => app(DefinitionAccess::class)->authorize($actor, $resource, $operation),
            };
        }
    }

    private function authorizeResourceView(User $actor, string $resource): void
    {
        match ($resource) {
            'brands', 'categories', 'sizes', 'colors' => app(ProductsAccess::class)->authorize($actor, 'products.'.$resource.'.view'),
            'suppliers' => app(PurchasingAccess::class)->authorize($actor, PurchasingPermissions::VIEW),
            'taxes', 'discounts' => app(DefinitionAccess::class)->authorize($actor, $resource, 'view'),
        };
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function normalizeExportState(string $resource, array $state): array
    {
        $allowedFilters = match ($resource) {
            'brands' => ['is_active' => 'boolean'],
            'categories' => ['is_active' => 'boolean', 'parent' => 'id'],
            'sizes', 'colors' => ['is_active' => 'boolean'],
            'suppliers' => ['is_active' => 'boolean'],
            'taxes' => [
                'is_active' => 'boolean',
                'type' => ['percentage', 'fixed'],
                'usage' => ['sales', 'purchases', 'both'],
                'price_inclusion' => ['excluded', 'included'],
                'currently_effective' => 'active',
            ],
            'discounts' => [
                'is_active' => 'boolean',
                'type' => ['percentage', 'fixed'],
                'usage' => ['sales', 'purchases', 'both'],
                'scope' => ['product', 'order'],
                'currently_effective' => 'active',
            ],
        };
        $searchableFields = match ($resource) {
            'brands' => ['name', 'slug'],
            'categories' => ['name', 'code'],
            'sizes', 'colors' => ['name'],
            'suppliers' => ['code', 'name'],
            'taxes', 'discounts' => ['name', 'code'],
        };
        $rawFilters = is_array($state['filters'] ?? null) ? $state['filters'] : $state;
        $filters = [];
        foreach ($allowedFilters as $name => $rule) {
            if (! array_key_exists($name, $rawFilters)) {
                continue;
            }
            $value = $rawFilters[$name];
            if (is_array($value)) {
                $value = $name === 'currently_effective'
                    ? ($value['isActive'] ?? false)
                    : ($value['value'] ?? null);
            }
            if ($rule === 'boolean' || $rule === 'active') {
                $boolean = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($boolean !== null && ($rule === 'boolean' || $boolean)) {
                    $filters[$name] = $boolean;
                }

                continue;
            }
            if ($rule === 'id') {
                $id = filter_var($value, FILTER_VALIDATE_INT);
                if ($id !== false && $id > 0) {
                    $filters[$name] = $id;
                }

                continue;
            }
            if (is_string($value) && in_array($value, $rule, true)) {
                $filters[$name] = $value;
            }
        }

        $rawColumnSearches = is_array($state['column_searches'] ?? null) ? $state['column_searches'] : [];
        $rawColumnSearchFields = is_array($state['column_search_fields'] ?? null)
            ? $state['column_search_fields']
            : $searchableFields;
        $columnSearchFields = array_values(array_intersect(
            $searchableFields,
            array_filter($rawColumnSearchFields, 'is_string'),
        ));
        $columnSearches = [];
        foreach ($rawColumnSearches as $column => $value) {
            if (! is_string($column) || ! in_array($column, $columnSearchFields, true) || ! is_scalar($value)) {
                continue;
            }
            $value = trim((string) $value);
            if ($value !== '' && mb_strlen($value, 'UTF-8') <= 255) {
                $columnSearches[$column] = $value;
            }
        }

        $rawSearchFields = is_array($state['search_fields'] ?? null) ? $state['search_fields'] : $searchableFields;
        $searchFields = array_values(array_intersect($searchableFields, array_filter($rawSearchFields, 'is_string')));

        return [
            'filters' => $filters,
            'column_searches' => $columnSearches,
            'search_fields' => $searchFields,
            'split_search_terms' => is_bool($state['split_search_terms'] ?? null) ? $state['split_search_terms'] : true,
        ];
    }

    public function inspectWorkbook(string $path, string $resource): int
    {
        $size = filesize($path);
        abort_unless(isset(self::HEADERS[$resource]), 404);
        if ($size === false || $size < 1 || $size > config('master-data.workbook_bytes')) {
            abort(413);
        }
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            abort(422, __('master_data.invalid_workbook'));
        }
        try {
            $requiredParts = [
                '[Content_Types].xml',
                '_rels/.rels',
                'xl/workbook.xml',
                'xl/_rels/workbook.xml.rels',
                'xl/worksheets/sheet1.xml',
            ];
            if ($zip->numFiles > 500) {
                abort(422, __('master_data.invalid_workbook'));
            }
            foreach ($requiredParts as $part) {
                if ($zip->locateName($part) === false) {
                    abort(422, __('master_data.invalid_workbook'));
                }
            }
            $expanded = 0;
            $compressed = 0;
            $embeddedImages = 0;
            $embeddedImageBytes = 0;
            $names = [];
            $worksheetParts = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false) {
                    abort(422, __('master_data.invalid_workbook'));
                }
                $name = (string) ($stat['name'] ?? '');
                $entrySize = (int) ($stat['size'] ?? -1);
                $compressedSize = (int) ($stat['comp_size'] ?? -1);
                if ($name === '' || isset($names[$name]) || $entrySize < 0 || $compressedSize < 0) {
                    abort(422, __('master_data.invalid_workbook'));
                }
                $names[$name] = true;
                $expanded += $entrySize;
                $compressed += $compressedSize;
                $isEmbeddedImage = $resource === 'brands'
                    && preg_match('~\Axl/media/image[0-9]+\.(?:png|jpe?g|webp)\z~iD', $name) === 1;
                $isImageRelationship = $resource === 'brands'
                    && preg_match('~\Axl/(?:drawings/drawing[0-9]+\.xml|drawings/_rels/drawing[0-9]+\.xml\.rels|worksheets/_rels/sheet1\.xml\.rels)\z~D', $name) === 1;
                $isOpenSpoutAnnotationPart = preg_match('~\Axl/(?:comments[0-9]+\.xml|drawings/vmlDrawing[0-9]+\.vml)\z~D', $name) === 1;
                if ($isEmbeddedImage) {
                    $embeddedImages++;
                    $embeddedImageBytes += $entrySize;
                }
                if ($expanded > config('master-data.expanded_bytes') || $compressed > $size || $entrySize > 32 * 1024 * 1024
                    || ($entrySize > 1024 * 1024 && $entrySize > max(1, $compressedSize) * 1000)
                    || str_contains($name, '..') || str_contains($name, '\\') || str_starts_with($name, '/')
                    || str_contains($name, ':') || preg_match('~(?:externalLinks|vbaProject|embeddings)~i', $name)
                    || (str_contains($name, 'media') && ! $isEmbeddedImage)
                    || (str_contains($name, 'drawings') && ! $isImageRelationship && ! $isOpenSpoutAnnotationPart)
                    || ($isImageRelationship && $resource !== 'brands')) {
                    abort(422, __('master_data.invalid_workbook'));
                }
                if (preg_match('~^xl/worksheets/sheet[0-9]+\.xml$~D', $name)) {
                    $worksheetParts[] = $name;
                }
                if ($embeddedImages > config('product-import.images') || $embeddedImageBytes > config('product-import.image_total_bytes')) {
                    abort(422, __('master_data.image_limit'));
                }
            }
            sort($worksheetParts);
            if (! in_array($worksheetParts, [
                ['xl/worksheets/sheet1.xml'],
                ['xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml', 'xl/worksheets/sheet3.xml'],
            ], true)) {
                abort(422, __('master_data.invalid_workbook'));
            }

            $workbookSheets = [];
            $workbookSheetNames = [];
            $worksheetRows = 0;
            $relationshipTargets = [];
            $supplierMailtoRelationships = [];
            $supplierMailtoReferences = [];
            foreach ($names as $name => $_) {
                if (! str_ends_with($name, '.xml') && ! str_ends_with($name, '.rels')) {
                    continue;
                }
                $stream = $zip->getStream($name);
                if ($stream === false) {
                    abort(422, __('master_data.invalid_workbook'));
                }
                $bytes = stream_get_contents($stream);
                fclose($stream);
                if (! is_string($bytes)) {
                    abort(422, __('master_data.invalid_workbook'));
                }
                $xml = new XMLReader;
                if (! $xml->XML($bytes, null, LIBXML_NONET | LIBXML_COMPACT)) {
                    abort(422, __('master_data.invalid_workbook'));
                }
                $cellCharacters = 0;
                $sharedStringCharacters = 0;
                try {
                    while ($xml->read()) {
                        if ($xml->nodeType === XMLReader::DOC_TYPE || $xml->nodeType === XMLReader::ENTITY_REF) {
                            abort(422, __('master_data.invalid_workbook'));
                        }
                        if ($xml->nodeType !== XMLReader::ELEMENT) {
                            if ($xml->nodeType === XMLReader::END_ELEMENT) {
                                if ($xml->localName === 'c') {
                                    $cellCharacters = 0;
                                } elseif ($xml->localName === 'si') {
                                    $sharedStringCharacters = 0;
                                }
                            }

                            continue;
                        }
                        if ($name === 'xl/workbook.xml' && $xml->localName === 'sheet') {
                            $workbookSheetNames[] = $xml->getAttribute('name');
                            $workbookSheets[] = $xml->getAttributeNs(
                                'id',
                                'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                            );
                        }
                        if (str_ends_with($name, '.rels') && $xml->localName === 'Relationship'
                            && $xml->getAttribute('TargetMode') === 'External') {
                            $relationshipId = (string) $xml->getAttribute('Id');
                            $relationshipType = (string) $xml->getAttribute('Type');
                            $relationshipTarget = (string) $xml->getAttribute('Target');
                            if ($resource !== 'suppliers'
                                || $name !== 'xl/worksheets/_rels/sheet1.xml.rels'
                                || ! str_ends_with($relationshipType, '/hyperlink')
                                || $relationshipId === ''
                                || isset($supplierMailtoRelationships[$relationshipId])
                                || ! $this->isSafeMailtoTarget($relationshipTarget)) {
                                abort(422, __('master_data.invalid_workbook'));
                            }
                            $supplierMailtoRelationships[$relationshipId] = true;
                        }
                        if ($name === 'xl/_rels/workbook.xml.rels' && $xml->localName === 'Relationship'
                            && str_ends_with((string) $xml->getAttribute('Type'), '/worksheet')) {
                            $target = (string) $xml->getAttribute('Target');
                            if (str_contains($target, '..') || str_starts_with($target, '/')) {
                                abort(422, __('master_data.invalid_workbook'));
                            }
                            $relationshipTargets[(string) $xml->getAttribute('Id')] = 'xl/'.$target;
                        }
                        if ($name === 'xl/worksheets/sheet1.xml' && $xml->localName === 'row') {
                            $worksheetRows++;
                            $rowNumber = filter_var($xml->getAttribute('r'), FILTER_VALIDATE_INT);
                            if ($worksheetRows > config('master-data.max_rows') + 1
                                || ($rowNumber !== false && $rowNumber > config('master-data.max_rows') + 1)) {
                                abort(422, __('master_data.row_limit'));
                            }
                        }
                        if ($name === 'xl/worksheets/sheet1.xml' && $xml->localName === 'c') {
                            $reference = $xml->getAttribute('r') ?? '';
                            if (! preg_match('/^[A-Z]{1,3}[0-9]+$/D', $reference)) {
                                abort(422, __('master_data.invalid_cells'));
                            }
                            preg_match('/^([A-Z]+)[0-9]+$/D', $reference, $match);
                            $column = 0;
                            foreach (str_split($match[1] ?? '') as $letter) {
                                $column = $column * 26 + ord($letter) - 64;
                            }
                            if ($column > count(self::HEADERS[$resource])) {
                                abort(422, __('master_data.invalid_cells'));
                            }
                        }
                        if ($name === 'xl/worksheets/sheet1.xml' && $xml->localName === 'f') {
                            abort(422, __('master_data.formula_cells'));
                        }
                        if ($name === 'xl/worksheets/sheet1.xml' && $xml->localName === 'hyperlink') {
                            $relationshipId = (string) $xml->getAttributeNs(
                                'id',
                                'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                            );
                            if ($relationshipId !== '') {
                                $reference = (string) $xml->getAttribute('ref');
                                if ($resource !== 'suppliers'
                                    || isset($supplierMailtoReferences[$relationshipId])
                                    || preg_match('/\A[EF]([2-9]|[1-9][0-9]+)\z/D', $reference) !== 1
                                    || (int) substr($reference, 1) > config('master-data.max_rows') + 1) {
                                    abort(422, __('master_data.invalid_workbook'));
                                }
                                $supplierMailtoReferences[$relationshipId] = true;
                            }
                        }
                        if (($name === 'xl/worksheets/sheet1.xml' || $name === 'xl/sharedStrings.xml')
                            && in_array($xml->localName, ['t', 'v'], true)) {
                            $characters = mb_strlen($xml->readString(), 'UTF-8');
                            if ($name === 'xl/sharedStrings.xml') {
                                $sharedStringCharacters += $characters;
                                if ($sharedStringCharacters > config('master-data.max_cell_chars')) {
                                    abort(422, __('master_data.cell_limit'));
                                }
                            } else {
                                $cellCharacters += $characters;
                                if ($cellCharacters > config('master-data.max_cell_chars')) {
                                    abort(422, __('master_data.cell_limit'));
                                }
                            }
                        }
                    }
                } finally {
                    $xml->close();
                }
            }
            $relatedWorksheets = array_values(array_intersect(array_values($relationshipTargets), $worksheetParts));
            sort($relatedWorksheets);
            if (array_diff_key($supplierMailtoRelationships, $supplierMailtoReferences) !== []
                || array_diff_key($supplierMailtoReferences, $supplierMailtoRelationships) !== []) {
                abort(422, __('master_data.invalid_workbook'));
            }
            if (! in_array(count($workbookSheets), [1, 3], true)
                || count($workbookSheets) !== count($worksheetParts)
                || count(array_unique($workbookSheetNames)) !== count($workbookSheetNames)
                || $workbookSheets[0] === null
                || ($relationshipTargets[$workbookSheets[0]] ?? null) !== 'xl/worksheets/sheet1.xml'
                || $relatedWorksheets !== $worksheetParts
                || $worksheetRows === 0) {
                abort(422, __('master_data.invalid_workbook'));
            }

            return max(0, $worksheetRows - 1);
        } finally {
            $zip->close();
        }
    }

    public function template(User $actor, string $resource, string $locale): string
    {
        abort_unless(isset(self::HEADERS[$resource]), 404);
        abort_unless(in_array($locale, ['ar', 'en'], true), 422);
        $directory = $this->privateDirectory('templates');
        $path = $directory.'/'.$resource.'-'.$locale.'-template.xlsx';
        app(MasterDataEmployeeTemplate::class)->write($actor, $resource, $path, $locale);
        $this->restrictFilePermissions($path);

        return $path;
    }

    private function canonicalHeader(string $resource, string $header): string
    {
        $header = preg_replace('/\s+\*$/u', '', $header) ?? $header;
        foreach (['en', 'ar'] as $locale) {
            foreach ([
                __('master_data.optional', [], $locale),
                __('master_data.employee_options.conditional', [], $locale),
            ] as $suffix) {
                $localizedSuffix = ' ('.$suffix.')';
                if (str_ends_with($header, $localizedSuffix)) {
                    $header = substr($header, 0, -strlen($localizedSuffix));
                    break 2;
                }
            }
        }
        $technical = Str::snake($header);
        $mapping = [
            'record_identity' => 'uuid',
            'parent_category' => 'parent_code',
            'status' => 'is_active',
            'active_category' => 'is_active',
            'supplier' => 'supplier_code',
            'supplier_name' => 'name',
            'costing_method' => 'inventory_costing.costing_method',
            'costing_note' => 'inventory_costing.note',
            'brand_icon' => 'icon',
        ];
        foreach (['en', 'ar'] as $locale) {
            $labels = (array) __('master_data.employee_headers', [], $locale);
            foreach ($labels as $key => $label) {
                if ($header === $label) {
                    return $mapping[$key] ?? $key;
                }
            }
        }

        return $mapping[$technical] ?? $technical;
    }

    /**
     * @param  list<string>  $headers
     */
    private function validHeaders(string $resource, array $headers): bool
    {
        if ($headers === self::HEADERS[$resource]) {
            return true;
        }
        $allowed = match ($resource) {
            'brands' => ['name', 'icon', 'is_active', 'uuid'],
            'categories' => ['name', 'parent_code', 'is_active', 'inventory_costing.costing_method', 'inventory_costing.note', 'uuid'],
            'sizes' => ['name', 'sort_order', 'is_active', 'uuid'],
            'colors' => ['name', 'hex_code', 'sort_order', 'is_active', 'uuid'],
            'suppliers' => ['code', 'name', 'contact', 'phone', 'email', 'address', 'tax_number', 'payment_terms_days', 'notes', 'is_active', 'uuid'],
            'taxes' => ['name', 'type', 'rate', 'price_inclusion', 'usage', 'purchase_treatment', 'effective_from', 'effective_to', 'is_active', 'uuid'],
            'discounts' => ['name', 'type', 'value', 'scope', 'usage', 'supplier_code', 'starts_at', 'ends_at', 'is_stackable', 'is_active', 'uuid'],
        };
        $required = match ($resource) {
            'suppliers' => ['name', 'code', 'payment_terms_days'],
            'sizes', 'colors' => ['name', 'sort_order'],
            default => ['name'],
        };

        return count($headers) === count(array_unique($headers))
            && array_diff($headers, $allowed) === []
            && array_diff($required, $headers) === [];
    }

    public function submitImport(User $actor, string $resource, UploadedFile $file, string $mode): MasterDataOperation
    {
        $this->authorize($actor, $resource, 'import');
        $this->purgeExpired();
        abort_unless(in_array($mode, ['create_only', 'update_existing', 'create_or_update'], true), 422);
        $this->authorizeImportMode($actor, $resource, $mode);
        abort_unless($file->isValid() && strtolower($file->getClientOriginalExtension()) === 'xlsx', 422);
        if ($file->getSize() > config('master-data.workbook_bytes')) {
            abort(413);
        }
        try {
            $totalRows = $this->inspectWorkbook($file->getRealPath(), $resource);
        } catch (Throwable $exception) {
            $this->logImportFailure($exception, $resource, 'workbook_security_inspection');

            throw $exception;
        }
        try {
            $embeddedImages = app(MasterDataEmbeddedImageExtractor::class)->extract($file->getRealPath(), $resource);
            app(MasterDataEmbeddedImageExtractor::class)->deleteTemporaryFiles(array_column($embeddedImages, 'path'));
        } catch (Throwable $exception) {
            $this->logImportFailure($exception, $resource, 'embedded_image_security_inspection');

            throw $exception;
        }

        $uuid = (string) Str::uuid();
        $hash = hash_file('sha256', $file->getRealPath());
        abort_unless(is_string($hash), 422);
        $extension = 'xlsx';
        $disk = Storage::disk('local');
        $directory = 'master-data/imports';
        $sourcePath = $directory.'/'.$uuid.'.'.$extension;
        $operationCreated = false;
        $processingStage = 'private_upload_storage';
        try {
            $this->privateDirectory('imports');
            if (! $disk->putFileAs($directory, $file, $uuid.'.'.$extension)) {
                throw new RuntimeException('Cannot store the source workbook.');
            }
            $this->restrictFilePermissions($disk->path($sourcePath));

            $processingStage = 'operation_creation';

            return DB::transaction(function () use ($actor, $resource, $mode, $uuid, $hash, $totalRows, &$operationCreated, &$processingStage): MasterDataOperation {
                User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $existing = MasterDataOperation::where([
                    'resource' => $resource,
                    'operation' => 'import',
                    'source_hash' => $hash,
                    'actor_id' => $actor->id,
                    'location_id' => getPermissionsTeamId(),
                    'mode' => $mode,
                ])->whereIn('status', ['pending', 'queued', 'running'])->first();
                abort_unless($existing === null, 409, __('master_data.duplicate_operation'));

                $operation = MasterDataOperation::create([
                    'uuid' => $uuid,
                    'resource' => $resource,
                    'operation' => 'import',
                    'status' => 'queued',
                    'actor_id' => $actor->id,
                    'location_id' => getPermissionsTeamId(),
                    'locale' => app()->getLocale(),
                    'mode' => $mode,
                    'source_hash' => $hash,
                    'access_fingerprint' => $this->accessFingerprint($actor, $resource),
                    'total_rows' => $totalRows,
                    'expires_at' => now()->addDays(config('master-data.retention_days')),
                ]);
                $operationCreated = true;
                $processingStage = 'queue_dispatch';
                RunMasterDataImport::dispatch($operation->id)->afterCommit();

                return $operation;
            });
        } catch (Throwable $exception) {
            $this->logImportFailure($exception, $resource, $processingStage);
            if (! $operationCreated && $disk->exists($sourcePath) && ! $disk->delete($sourcePath)) {
                throw new RuntimeException('Cannot remove the unqueued source workbook.', 0, $exception);
            }

            throw $exception;
        }
    }

    private function isSafeMailtoTarget(string $target): bool
    {
        if (strlen($target) > 327 || preg_match('/[\x00-\x20\x7F]/', $target) === 1
            || ! str_starts_with(strtolower($target), 'mailto:')) {
            return false;
        }

        $address = rawurldecode(substr($target, 7));

        return ! str_contains($address, '?')
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    private function logImportFailure(Throwable $exception, string $resource, string $processingStage): void
    {
        Log::warning('Master Data import submission failed.', [
            'resource' => $resource,
            'processing_stage' => $processingStage,
            'exception_class' => $exception::class,
            'exception_message' => Str::limit($exception->getMessage(), 1000),
            'exception_file' => $exception->getFile(),
            'exception_line' => $exception->getLine(),
        ]);
    }

    public function submitExport(User $actor, string $resource, ?array $selectedIds = null, array $filterState = [], ?string $search = null, string $selectionType = 'all', ?string $locale = null): MasterDataOperation
    {
        $this->authorize($actor, $resource, 'export');
        abort_unless(in_array($selectionType, ['all', 'filtered', 'selected'], true), 422);
        $locale ??= app()->getLocale();
        $locale = in_array($locale, ['ar', 'en'], true) ? $locale : 'en';
        if ($search !== null) {
            $search = trim($search);
            abort_unless(mb_strlen($search, 'UTF-8') <= 255, 422);
        }
        if ($selectedIds !== null) {
            abort_unless(count($selectedIds) <= 30000, 422);
            foreach ($selectedIds as $id) {
                abort_unless(filter_var($id, FILTER_VALIDATE_INT) !== false && (int) $id > 0, 422);
            }
            $selectedIds = array_values(array_unique(array_map('intval', $selectedIds)));
            $selectionType = 'selected';
        }
        $filterState = $this->normalizeExportState($resource, $filterState);
        $this->purgeExpired();
        $operation = DB::transaction(function () use ($actor, $resource, $selectedIds, $filterState, $search, $selectionType, $locale): MasterDataOperation {
            $operation = MasterDataOperation::create([
                'uuid' => (string) Str::uuid(),
                'resource' => $resource,
                'operation' => 'export',
                'status' => 'queued',
                'actor_id' => $actor->id,
                'location_id' => getPermissionsTeamId(),
                'locale' => $locale,
                'selected_ids' => $selectedIds,
                'filter_state' => $filterState,
                'search' => $search,
                'selection_type' => $selectionType,
                'access_fingerprint' => $this->accessFingerprint($actor, $resource),
                'expires_at' => now()->addDays(config('master-data.retention_days')),
            ]);
            RunMasterDataExport::dispatch($operation->id)->afterCommit();

            return $operation;
        });

        return $operation;
    }

    public function accessFingerprint(User $actor, string $resource): string
    {
        $operations = ['view', 'create', 'update', 'delete', 'import', 'export'];
        $facts = array_map(fn (string $operation): bool => $actor->isGlobalSuperAdmin()
            || $actor->hasPermissionTo($this->permissionForAccessCheck($resource, $operation)), $operations);

        return hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR));
    }

    private function permissionForAccessCheck(string $resource, string $operation): string
    {
        $prefix = match ($resource) {
            'brands' => 'products.brands',
            'categories' => 'products.categories',
            'sizes' => 'products.sizes',
            'colors' => 'products.colors',
            'suppliers' => 'purchasing.suppliers',
            'taxes' => 'taxes',
            'discounts' => 'discounts',
        };

        return $prefix.'.'.$operation;
    }

    public function authorizeOperation(User $actor, MasterDataOperation $operation): void
    {
        abort_unless($operation->actor_id === $actor->id || $actor->isGlobalSuperAdmin(), 403);
        abort_unless($operation->location_id === null || $operation->location_id === getPermissionsTeamId() || $actor->isGlobalSuperAdmin(), 403);
        abort_unless(hash_equals($operation->access_fingerprint, $this->accessFingerprint($actor, $operation->resource)), 403);
        $this->authorize($actor, $operation->resource, $operation->operation);
    }

    public function canRetry(User $actor, MasterDataOperation $operation): bool
    {
        if (! in_array($operation->status, ['failed', 'partially_completed'], true)
            || ! $operation->expires_at?->isFuture()
            || ($operation->lease_until !== null && $operation->lease_until->isFuture())) {
            return false;
        }
        try {
            $this->authorizeOperation($actor, $operation);

            return true;
        } catch (AuthorizationException|HttpException) {
            return false;
        }
    }

    public function authorizeDownload(User $actor, MasterDataOperation $operation, string $kind): void
    {
        $this->authorizeOperation($actor, $operation);
        abort_unless($operation->expires_at?->isFuture(), 410);
        if ($kind === 'export') {
            abort_unless($operation->operation === 'export' && $operation->status === 'completed', 409);

            return;
        }
        if ($kind === 'import') {
            abort_unless($operation->operation === 'import', 409);

            return;
        }
        abort_unless($kind === 'errors' && $operation->operation === 'import'
            && in_array($operation->status, ['failed', 'partially_completed'], true)
            && ($operation->failed_rows > 0 || ! empty($operation->errors)), 409);
    }

    public function canDownload(User $actor, MasterDataOperation $operation, string $kind): bool
    {
        try {
            $this->authorizeDownload($actor, $operation, $kind);

            return true;
        } catch (AuthorizationException|HttpException) {
            return false;
        }
    }

    public function markQueueFailure(int $operationId): void
    {
        $operation = DB::transaction(function () use ($operationId): ?MasterDataOperation {
            $operation = MasterDataOperation::query()->whereKey($operationId)
                ->where('status', 'running')
                ->where(fn (Builder $query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
                ->lockForUpdate()->first();
            if ($operation === null) {
                return null;
            }
            $operation->update([
                'status' => 'failed',
                'lease_until' => null,
                'lease_token' => null,
                'errors' => ['queue' => [__('master_data.failed')]],
                'finished_at' => now(),
            ]);

            return $operation->fresh();
        });
        if ($operation !== null) {
            $this->notifyTerminal($operation);
        }
    }

    public function recoverExpiredLeases(): void
    {
        MasterDataOperation::query()
            ->where('status', 'running')
            ->where(fn (Builder $query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
            ->orderBy('id')
            ->chunkById(100, function ($operations): void {
                foreach ($operations as $operation) {
                    $recovered = DB::transaction(function () use ($operation): ?MasterDataOperation {
                        $current = MasterDataOperation::query()
                            ->whereKey($operation->id)
                            ->where('status', 'running')
                            ->where(fn (Builder $query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
                            ->lockForUpdate()
                            ->first();

                        if ($current === null) {
                            return null;
                        }

                        $current->update([
                            'status' => 'failed',
                            'lease_token' => null,
                            'lease_until' => null,
                            'finished_at' => now(),
                            'errors' => ['processing' => [__('master_data.lease_expired')]],
                        ]);

                        return $current->fresh();
                    });

                    if ($recovered !== null) {
                        $this->notifyTerminal($recovered);
                    }
                }
            });
        MasterDataOperation::query()
            ->whereIn('status', ['completed', 'partially_completed', 'failed'])
            ->where('notification_sent', false)
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->each(fn (MasterDataOperation $operation) => $this->notifyTerminal($operation));
    }

    public function retry(User $actor, MasterDataOperation $operation): void
    {
        DB::transaction(function () use ($actor, $operation): void {
            $operation = MasterDataOperation::query()->whereKey($operation->id)->lockForUpdate()->firstOrFail();
            $this->authorizeOperation($actor, $operation);
            abort_unless(in_array($operation->status, ['failed', 'partially_completed'], true), 409);
            abort_unless($operation->lease_until === null || $operation->lease_until->isPast(), 409);
            abort_unless($operation->expires_at?->isFuture(), 410);
            $operation->update([
                'status' => 'queued',
                'lease_token' => null,
                'lease_until' => null,
                'finished_at' => null,
                'errors' => null,
                'notification_sent' => false,
            ]);
            if ($operation->operation === 'import') {
                RunMasterDataImport::dispatch($operation->id)->afterCommit();
            } else {
                RunMasterDataExport::dispatch($operation->id)->afterCommit();
            }
        });
    }

    public function runImport(int $operationId): void
    {
        $operation = $this->claim($operationId);
        if ($operation->status === 'completed') {
            return;
        }

        try {
            $this->authorizeJob($operation);
            $path = $this->importPath($operation);
            if (! is_file($path)) {
                $this->fail($operation, __('master_data.missing_source'));

                return;
            }
            $embeddedImages = app(MasterDataEmbeddedImageExtractor::class)->extract($path, $operation->resource);
            $reader = new Reader;
            $readerOpened = false;
            try {
                $reader->open($path);
                $readerOpened = true;
                $header = null;
                $chunk = [];
                $chunkIndex = 0;
                $totalRows = 0;
                foreach ($reader->getSheetIterator() as $sheet) {
                    foreach ($sheet->getRowIterator() as $number => $row) {
                        $values = [];
                        foreach ($row->getCells() as $cell) {
                            $values[] = $cell->getValue();
                        }
                        if ($header === null) {
                            $header = array_map(
                                fn ($value) => $this->canonicalHeader($operation->resource, trim((string) $value)),
                                $values,
                            );
                            if (! $this->validHeaders($operation->resource, $header)) {
                                throw new RuntimeException(__('master_data.invalid_headers'));
                            }

                            continue;
                        }
                        $totalRows++;
                        if ($totalRows > config('master-data.max_rows')) {
                            throw new RuntimeException(__('master_data.row_limit'));
                        }
                        $chunk[] = [$number, $values, $embeddedImages[$number]['path'] ?? null];
                        if (count($chunk) >= config('master-data.import_chunk_size')) {
                            $chunkIndex++;
                            $this->processStoredChunk($operation, $header, $chunk, $chunkIndex);
                            $chunk = [];
                        }
                    }
                    break;
                }
                $reader->close();
                $readerOpened = false;
                if ($chunk !== []) {
                    $chunkIndex++;
                    $this->processStoredChunk($operation, $header ?? [], $chunk, $chunkIndex);
                }
                if ($header === null) {
                    throw new RuntimeException(__('master_data.invalid_headers'));
                }
                if ($totalRows !== $operation->total_rows) {
                    throw new RuntimeException(__('master_data.invalid_workbook'));
                }

                if ($operation->resource === 'categories') {
                    $this->retryCategoryDependencies($operation);
                }
            } finally {
                try {
                    if ($readerOpened) {
                        $reader->close();
                    }
                } finally {
                    app(MasterDataEmbeddedImageExtractor::class)->deleteTemporaryFiles(array_column($embeddedImages, 'path'));
                }
            }
            $operation = $this->finishImport($operation);
            $this->notifyTerminal($operation);
        } catch (Throwable $exception) {
            $this->fail($operation, $exception->getMessage());
            throw $exception;
        }
    }

    private function processStoredChunk(MasterDataOperation $operation, array $header, array $chunk, int $chunkIndex): void
    {
        DB::transaction(function () use ($operation, $header, $chunk, $chunkIndex): void {
            $this->assertLease($operation);
            $chunkRecord = MasterDataOperationChunk::firstOrCreate([
                'operation_id' => $operation->id,
                'chunk_number' => $chunkIndex,
            ]);
            if ($chunkRecord->status === 'completed' && $chunkRecord->failed_rows === 0) {
                return;
            }
            $counts = $this->processChunk($operation, $header, $chunk, $chunkIndex);
            $chunkRecord->update([
                'status' => 'completed',
                'processed_rows' => $counts['processed'],
                'successful_rows' => $counts['successful'],
                'failed_rows' => $counts['failed'],
                'completed_at' => now(),
            ]);
            $this->reconcileCounters($operation);
        });
    }

    private function reconcileCounters(MasterDataOperation $operation): void
    {
        $operation->update([
            'processed_rows' => $operation->rows()->count(),
            'successful_rows' => $operation->rows()->where('status', 'success')->count(),
            'failed_rows' => $operation->rows()->where('status', 'failed')->count(),
        ]);
    }

    private function reconcileChunkCounters(MasterDataOperation $operation, int $chunkNumber): void
    {
        $rows = $operation->rows()->where('chunk_number', $chunkNumber);
        $chunk = MasterDataOperationChunk::where('operation_id', $operation->id)
            ->where('chunk_number', $chunkNumber)
            ->first();

        if ($chunk === null) {
            return;
        }

        $chunk->update([
            'processed_rows' => (clone $rows)->count(),
            'successful_rows' => (clone $rows)->where('status', 'success')->count(),
            'failed_rows' => (clone $rows)->where('status', 'failed')->count(),
        ]);
    }

    private function retryCategoryDependencies(MasterDataOperation $operation): void
    {
        while (true) {
            $pending = $operation->rows()->where('status', 'failed')->where('message', 'like', '%'.__('master_data.missing_parent').'%')->get();
            if ($pending->isEmpty()) {
                break;
            }
            $resolved = false;
            foreach ($pending as $row) {
                try {
                    DB::transaction(function () use ($operation, $row): void {
                        $this->assertLease($operation);
                        $this->importRow($operation, $row->data ?? []);
                        $row->update(['status' => 'success', 'message' => null]);
                        if ($row->chunk_number !== null) {
                            $this->reconcileChunkCounters($operation, $row->chunk_number);
                        }
                    });
                    $resolved = true;
                } catch (ValidationException|RuntimeException|HttpException $exception) {
                    DB::transaction(function () use ($operation, $row, $exception): void {
                        $this->assertLease($operation);
                        $row->update(['message' => $exception->getMessage()]);
                    });
                }
            }
            if (! $resolved) {
                break;
            }
        }
    }

    private function claim(int $operationId): MasterDataOperation
    {
        $operation = MasterDataOperation::findOrFail($operationId);
        abort_unless($operation->operation === 'import', 409);
        if ($operation->status === 'completed') {
            return $operation;
        }
        $token = (string) Str::uuid();
        $claimed = MasterDataOperation::whereKey($operationId)->whereIn('status', ['queued', 'running', 'failed'])
            ->where(fn (Builder $query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
            ->update(['status' => 'running', 'lease_token' => $token, 'lease_until' => now()->addSeconds(config('master-data.timeout') + 60), 'started_at' => now()]);
        abort_unless($claimed, 409);
        $operation->refresh();

        return $operation;
    }

    private function authorizeJob(MasterDataOperation $operation): void
    {
        $actor = User::findOrFail($operation->actor_id);
        abort_unless(! $actor->trashed() && $actor->is_active, 403);
        if ($operation->location_id !== null) {
            setPermissionsTeamId($operation->location_id);
        } else {
            setPermissionsTeamId(null);
        }
        RequestAuthorizationFacts::forget();
        $this->authorizeOperation($actor, $operation);
        if ($operation->operation === 'import') {
            $this->authorizeImportMode($actor, $operation->resource, (string) $operation->mode);
        }
    }

    private function fail(MasterDataOperation $operation, string $message): void
    {
        $failed = DB::transaction(function () use ($operation, $message): ?MasterDataOperation {
            $current = MasterDataOperation::query()->whereKey($operation->id)
                ->where('status', 'running')->where('lease_token', $operation->lease_token)
                ->lockForUpdate()->first();
            if ($current === null) {
                return null;
            }
            $current->update([
                'status' => 'failed',
                'lease_token' => null,
                'lease_until' => null,
                'finished_at' => now(),
                'errors' => ['processing' => [$message]],
            ]);

            return $current->fresh();
        });
        if ($failed !== null) {
            $this->notifyTerminal($failed);
        }
    }

    private function assertLease(MasterDataOperation $operation): void
    {
        $claimed = MasterDataOperation::query()->whereKey($operation->id)
            ->where('status', 'running')
            ->where('lease_token', $operation->lease_token)
            ->where('lease_until', '>', now())
            ->lockForUpdate()
            ->exists();
        abort_unless($claimed, 409);
    }

    private function finishImport(MasterDataOperation $operation): MasterDataOperation
    {
        return DB::transaction(function () use ($operation): MasterDataOperation {
            $this->assertLease($operation);
            $operation->refresh();
            $this->reconcileCounters($operation);
            $status = $operation->failed_rows > 0
                ? ($operation->successful_rows > 0 ? 'partially_completed' : 'failed')
                : 'completed';
            $operation->update([
                'total_rows' => $operation->total_rows,
                'status' => $status,
                'lease_token' => null,
                'lease_until' => null,
                'finished_at' => now(),
            ]);

            return $operation->fresh();
        });
    }

    private function notifyTerminal(MasterDataOperation $operation): void
    {
        DB::transaction(function () use ($operation): void {
            $current = MasterDataOperation::query()->whereKey($operation->id)->lockForUpdate()->first();
            if ($current === null || $current->notification_sent
                || ! in_array($current->status, ['completed', 'partially_completed', 'failed'], true)) {
                return;
            }
            $actor = User::find($current->actor_id);
            if ($actor === null) {
                $current->update(['notification_sent' => true]);

                return;
            }
            $notification = Notification::make()
                ->title(match ($current->status) {
                    'completed' => __('master_data.completed'),
                    'partially_completed' => __('master_data.partially_completed'),
                    default => __('master_data.failed'),
                });
            if ($current->status === 'completed') {
                $notification->success();
                if ($current->operation === 'export') {
                    $notification->actions([
                        Action::make('download')
                            ->label(__('Download'))
                            ->url($this->downloadUrl($current))
                            ->markAsRead(),
                    ]);
                }
            } else {
                $notification->danger();
            }
            $actor->notifyNow($notification->toDatabase());
            $current->update(['notification_sent' => true]);
        });
    }

    private function processChunk(MasterDataOperation $operation, array $header, array $rows, int $chunkNumber): array
    {
        $processed = $successful = $failed = 0;
        foreach ($rows as [$rowNumber, $values, $embeddedImagePath]) {
            $processed++;
            $data = array_combine($header, array_pad($values, count($header), null));
            $existingRow = MasterDataOperationRow::where('operation_id', $operation->id)->where('row_number', $rowNumber)->first();
            if ($existingRow !== null && $existingRow->status === 'success') {
                if ($existingRow->chunk_number !== $chunkNumber) {
                    $existingRow->update(['chunk_number' => $chunkNumber]);
                }
                $successful++;

                continue;
            }
            try {
                DB::transaction(function () use ($operation, $data, $rowNumber, $chunkNumber, $embeddedImagePath): void {
                    $this->assertLease($operation);
                    $this->importRow($operation, $data, $embeddedImagePath);
                    MasterDataOperationRow::updateOrCreate(
                        ['operation_id' => $operation->id, 'row_number' => $rowNumber],
                        ['status' => 'success', 'message' => null, 'data' => $data, 'chunk_number' => $chunkNumber],
                    );
                });
                $successful++;
            } catch (ValidationException|RuntimeException|HttpException $exception) {
                $failed++;
                DB::transaction(function () use ($operation, $rowNumber, $data, $exception, $chunkNumber): void {
                    $this->assertLease($operation);
                    MasterDataOperationRow::updateOrCreate(
                        ['operation_id' => $operation->id, 'row_number' => $rowNumber],
                        ['status' => 'failed', 'message' => $exception->getMessage(), 'data' => $data, 'chunk_number' => $chunkNumber],
                    );
                });
            }
        }

        return compact('processed', 'successful', 'failed');
    }

    private function importRow(MasterDataOperation $operation, array $data, ?string $embeddedImagePath = null): void
    {
        $data = array_map(fn ($value) => is_string($value) ? trim($value) : $value, $data);
        $data = $this->normalizeEmployeeValues($operation, $data);
        $mode = $operation->mode;
        $match = $this->findExisting($operation->resource, $data);
        if (filled($data['uuid'] ?? null) && $match === null) {
            throw new RuntimeException(__('master_data.record_not_found'));
        }
        if ($match && $mode === 'create_only') {
            throw new RuntimeException(__('master_data.record_exists'));
        }
        if (! $match && $mode === 'update_existing') {
            throw new RuntimeException(__('master_data.record_not_found'));
        }

        $actor = User::findOrFail($operation->actor_id);
        $attributes = $this->attributes($operation->resource, $data, $match, $actor);
        if ($embeddedImagePath !== null) {
            abort_unless($operation->resource === 'brands', 422);
            $upload = new UploadedFile($embeddedImagePath, basename($embeddedImagePath), test: true);
            $attributes['icon'] = app(ProductImageManager::class)
                ->storeImmutableUpload($upload, 'brands/icons');
        }
        if (in_array($operation->resource, ['brands', 'categories', 'sizes', 'colors'], true)) {
            $class = match ($operation->resource) {
                'brands' => Brand::class,
                'categories' => Category::class,
                'sizes' => Size::class,
                'colors' => Color::class,
            };
            app(ProductCatalogManager::class)->save($actor, $class, $attributes, $match);
        } elseif ($operation->resource === 'suppliers') {
            if ($match) {
                $supplier = app(SupplierService::class)->update($actor, $match, $attributes);
            } else {
                $supplier = app(SupplierService::class)->create($actor, $attributes);
            }
            if (filled($data['is_active'] ?? null)) {
                $isActive = (bool) $data['is_active'];
                if ($supplier->is_active !== $isActive) {
                    $supplier = $isActive
                        ? app(SupplierService::class)->activate($actor, $supplier)
                        : app(SupplierService::class)->deactivate($actor, $supplier);
                }
            }
        } elseif ($operation->resource === 'taxes') {
            app(TaxManager::class)->save($actor, $attributes, $match);
        } elseif ($operation->resource === 'discounts') {
            app(DiscountManager::class)->save($actor, $attributes, $match);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeEmployeeValues(MasterDataOperation $operation, array $data): array
    {
        $locale = in_array($operation->locale, ['ar', 'en'], true) ? $operation->locale : 'en';
        $clearLabel = __('master_data.employee_options.clear', [], $locale);
        foreach (['name', 'code', 'contact', 'phone', 'email', 'address', 'tax_number', 'notes', 'hex_code', 'icon', 'purchase_treatment', 'parent_code', 'supplier_code', 'inventory_costing.note', 'effective_from', 'effective_to', 'starts_at', 'ends_at'] as $field) {
            if (($data[$field] ?? null) === $clearLabel) {
                $data[$field] = self::CLEAR_VALUE;
            }
        }
        foreach (['parent_code', 'supplier_code'] as $field) {
            if (($data[$field] ?? null) === __('master_data.employee_options.none', [], $locale)) {
                $data[$field] = self::CLEAR_VALUE;
            }
        }
        if (($data['supplier_code'] ?? null) === __('master_data.employee_options.supplier_empty', [], $locale)) {
            $data['supplier_code'] = self::CLEAR_VALUE;
        }
        $enumFields = [
            'is_active' => [
                'true' => __('master_data.employee_options.status.active', [], $locale),
                'false' => __('master_data.employee_options.status.inactive', [], $locale),
            ],
            'is_stackable' => [
                'true' => __('master_data.employee_options.boolean.yes', [], $locale),
                'false' => __('master_data.employee_options.boolean.no', [], $locale),
            ],
            'type' => [
                'percentage' => __('master_data.employee_options.type.percentage', [], $locale),
                'fixed' => __('master_data.employee_options.type.fixed', [], $locale),
            ],
            'usage' => [
                'sales' => __('master_data.employee_options.usage.sales', [], $locale),
                'purchases' => __('master_data.employee_options.usage.purchases', [], $locale),
                'both' => __('master_data.employee_options.usage.both', [], $locale),
            ],
            'scope' => [
                'product' => __('master_data.employee_options.scope.product', [], $locale),
                'order' => __('master_data.employee_options.scope.order', [], $locale),
            ],
            'price_inclusion' => [
                'excluded' => __('master_data.employee_options.price_inclusion.excluded', [], $locale),
                'included' => __('master_data.employee_options.price_inclusion.included', [], $locale),
            ],
            'purchase_treatment' => [
                'recoverable' => __('master_data.employee_options.purchase_treatment.recoverable', [], $locale),
                'capitalizable' => __('master_data.employee_options.purchase_treatment.capitalizable', [], $locale),
                self::CLEAR_VALUE => __('master_data.employee_options.none', [], $locale),
            ],
        ];
        if ($operation->resource === 'categories') {
            foreach (CategoryCostingManager::METHODS as $value => $label) {
                $enumFields['inventory_costing.costing_method'][$value] = __($label, [], $locale);
            }
        }
        foreach ($enumFields as $field => $values) {
            if (! array_key_exists($field, $data) || $data[$field] === '' || $data[$field] === null) {
                continue;
            }
            $value = (string) $data[$field];
            $canonicalValue = in_array($value, array_keys($values), true)
                ? $value
                : $this->canonicalEmployeeOption($field, $value, $values);
            if ($canonicalValue !== null) {
                $data[$field] = in_array($field, ['is_active', 'is_stackable'], true)
                    ? $canonicalValue === 'true'
                    : $canonicalValue;

                continue;
            }
            if (in_array($field, ['is_active', 'is_stackable'], true)) {
                $boolean = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($boolean !== null || in_array($value, ['0', '1'], true)) {
                    $data[$field] = in_array($value, ['1', 'true'], true) || $boolean;

                    continue;
                }
            }
            throw new RuntimeException(__('master_data.invalid_option'));
        }

        foreach (['effective_from', 'effective_to', 'starts_at', 'ends_at'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== '' && $data[$field] !== null && $data[$field] !== self::CLEAR_VALUE) {
                $data[$field] = $this->normalizeExcelDate($data[$field]);
            }
        }
        foreach (['parent_code', 'supplier_code'] as $field) {
            if (! isset($data[$field]) || $data[$field] === '' || $data[$field] === self::CLEAR_VALUE) {
                continue;
            }
            if (preg_match('/\s+—\s+(.+)$/u', (string) $data[$field], $matches) === 1) {
                $data[$field] = trim($matches[1]);
            }
        }
        if (isset($data['icon']) && trim((string) $data['icon']) !== '') {
            throw new RuntimeException(__('master_data.embedded_image_required'));
        }

        return $data;
    }

    /**
     * @param  array<string, string>  $localizedValues
     */
    private function canonicalEmployeeOption(string $field, string $value, array $localizedValues): ?string
    {
        $canonical = array_search($value, $localizedValues, true);
        if ($canonical !== false) {
            return (string) $canonical;
        }

        foreach (['ar', 'en'] as $locale) {
            foreach ($localizedValues as $candidate => $localizedValue) {
                $translationKey = match ($field) {
                    'is_active' => 'master_data.employee_options.status.'.($candidate === 'true' ? 'active' : 'inactive'),
                    'is_stackable' => 'master_data.employee_options.boolean.'.($candidate === 'true' ? 'yes' : 'no'),
                    default => "master_data.employee_options.{$field}.{$candidate}",
                };
                if ($value === __($translationKey, [], $locale)) {
                    return (string) $candidate;
                }
            }
        }

        return null;
    }

    private function normalizeExcelDate(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format($value->format('H:i:s') === '00:00:00' ? 'Y-m-d' : 'Y-m-d H:i:s');
        }
        if (is_numeric($value)) {
            $days = (int) floor((float) $value);
            $seconds = (int) round(((float) $value - $days) * 86400);
            $date = new \DateTimeImmutable('1899-12-30 00:00:00', new \DateTimeZone('UTC'));
            $date = $date->modify("+{$days} days")->modify("+{$seconds} seconds");

            return $date->format($seconds === 0 ? 'Y-m-d' : 'Y-m-d H:i:s');
        }
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException(__('master_data.invalid_date'));
        }

        try {
            return (new \DateTimeImmutable($value))->format(str_contains($value, ':') ? 'Y-m-d H:i:s' : 'Y-m-d');
        } catch (Throwable) {
            throw new RuntimeException(__('master_data.invalid_date'));
        }
    }

    private function findExisting(string $resource, array $data): ?Model
    {
        $uuid = (string) ($data['uuid'] ?? '');
        if ($uuid !== '') {
            return $this->unambiguousRecord($resource, self::RESOURCES[$resource]::query()->where('uuid', $uuid));
        }
        $key = match ($resource) {
            'brands' => filled($data['slug'] ?? null) ? 'slug' : 'name',
            'categories' => filled($data['code'] ?? null) ? 'code' : 'name',
            'sizes', 'colors' => 'name',
            'suppliers', 'taxes', 'discounts' => filled($data['code'] ?? null) ? 'code' : 'name',
        };
        $value = trim((string) ($data[$key] ?? ''));
        if ($value === '') {
            return null;
        }
        $query = self::RESOURCES[$resource]::query()->where($key, $value);
        if ($resource === 'categories' && $key === 'name' && array_key_exists('parent_code', $data)) {
            $parent = trim((string) $data['parent_code']);
            if ($parent === self::CLEAR_VALUE) {
                $query->whereNull('parent_id');
            } elseif ($parent !== '') {
                $query->whereHas('parent', fn (Builder $builder) => $builder->where('code', $parent)->orWhere('name', $parent));
            }
        }

        return $this->unambiguousRecord($resource, $query);
    }

    private function unambiguousRecord(string $resource, Builder $query): ?Model
    {
        $records = $query->limit(2)->get();
        if ($records->count() > 1) {
            throw new RuntimeException(__('master_data.ambiguous_match'));
        }

        return $records->first();
    }

    private function attributes(string $resource, array $data, ?Model $match, User $actor): array
    {
        return match ($resource) {
            'brands' => $this->importFields($data, $match, ['name' => '', 'icon' => null, 'is_active' => true]),
            'categories' => $this->categoryAttributes($data, $match),
            'sizes' => $this->importFields($data, $match, ['name' => '', 'sort_order' => 0, 'is_active' => true], ['sort_order']),
            'colors' => $this->importFields($data, $match, ['name' => '', 'hex_code' => null, 'sort_order' => 0, 'is_active' => true], ['sort_order']),
            'suppliers' => $this->importFields($data, $match, [
                'code' => null, 'name' => '', 'contact' => null, 'phone' => null, 'email' => null,
                'address' => null, 'tax_number' => null, 'payment_terms_days' => 0, 'notes' => null,
            ], ['payment_terms_days']),
            'taxes' => $this->importFields($data, $match, [
                'code' => null, 'name' => '', 'type' => 'percentage', 'rate' => '0.0000',
                'price_inclusion' => 'excluded', 'usage' => 'sales', 'purchase_treatment' => null,
                'effective_from' => null, 'effective_to' => null, 'is_active' => true,
            ], [], ['effective_from', 'effective_to']),
            'discounts' => $this->discountAttributes($data, $match, $actor),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $defaults
     * @param  list<string>  $integers
     * @param  list<string>  $dates
     * @return array<string, mixed>
     */
    private function importFields(array $data, ?Model $match, array $defaults, array $integers = [], array $dates = []): array
    {
        $attributes = [];
        foreach ($defaults as $field => $default) {
            if (! array_key_exists($field, $data)) {
                if ($match === null) {
                    $attributes[$field] = $default;
                }

                continue;
            }
            $value = $data[$field];
            if ($value === self::CLEAR_VALUE) {
                $attributes[$field] = null;

                continue;
            }
            if ($value === '' || $value === null) {
                if ($match === null) {
                    $attributes[$field] = $default;
                }

                continue;
            }
            if (in_array($field, $integers, true)) {
                $maximum = $field === 'payment_terms_days' ? 65535 : 4294967295;
                if (! is_numeric($value) || (float) $value < 0 || floor((float) $value) !== (float) $value
                    || (float) $value > $maximum) {
                    throw new RuntimeException(__('master_data.invalid_number'));
                }
                $value = (int) $value;
            }
            if (in_array($field, $dates, true)) {
                $value = $this->normalizeExcelDate($value);
            }
            $attributes[$field] = $value;
        }

        return $attributes;
    }

    private function categoryAttributes(array $data, ?Model $match): array
    {
        $attributes = $this->importFields($data, $match, ['name' => '', 'is_active' => true]);
        if (array_key_exists('code', $data) && trim((string) $data['code']) !== '') {
            $attributes['code'] = $data['code'];
        }
        $parentUuid = trim((string) ($data['parent_uuid'] ?? ''));
        $parentCode = trim((string) ($data['parent_code'] ?? ''));
        if (($parentUuid !== '' && $parentUuid === trim((string) ($data['uuid'] ?? '')))
            || ($parentCode !== '' && $parentCode === trim((string) ($data['code'] ?? '')))
            || ($parentCode !== '' && $parentCode === trim((string) ($data['name'] ?? '')))) {
            throw new RuntimeException(__('master_data.circular_category'));
        }
        if ($parentUuid !== '' || ($parentCode !== '' && $parentCode !== self::CLEAR_VALUE)) {
            $query = Category::query();
            if ($parentUuid !== '') {
                $query->where('uuid', $parentUuid);
            } elseif ($parentCode !== '') {
                $query->where(function (Builder $query) use ($parentCode): void {
                    $query->where('code', $parentCode)->orWhere('name', $parentCode);
                });
            }
            $parents = $query->limit(2)->get();
            if ($parents->count() !== 1) {
                throw new RuntimeException(__('master_data.missing_parent'));
            }
            $parent = $parents->first();
            if (! $parent->is_active || $parent->parent_id !== null) {
                throw new RuntimeException(__('master_data.invalid_parent'));
            }
            $candidate = $match;
            if ($candidate) {
                $cursor = $parent;
                $seen = [];
                while ($cursor) {
                    if ($cursor->id === $candidate->id) {
                        throw new RuntimeException(__('master_data.circular_category'));
                    }
                    if (isset($seen[$cursor->id])) {
                        throw new RuntimeException(__('master_data.circular_category'));
                    }
                    $seen[$cursor->id] = true;
                    $cursor = $cursor->parent;
                }
            }
            $attributes['parent_id'] = $parent->id;
        } elseif ($parentCode === self::CLEAR_VALUE) {
            $attributes['parent_id'] = null;
        } elseif (array_key_exists('parent_code', $data) && $parentCode === '' && $match === null) {
            $attributes['parent_id'] = null;
        }
        if (array_key_exists('inventory_costing.costing_method', $data)) {
            $value = trim((string) ($data['inventory_costing.costing_method'] ?? ''));
            if ($value !== '' || $match === null) {
                $attributes['inventory_costing']['costing_method'] = $value === '' ? 'avco' : $value;
            }
        } elseif ($match === null && array_key_exists('inventory_costing.note', $data)) {
            $attributes['inventory_costing']['costing_method'] = 'avco';
        }
        if (array_key_exists('inventory_costing.note', $data)) {
            $value = $data['inventory_costing.note'];
            if ($value === self::CLEAR_VALUE) {
                $attributes['inventory_costing']['note'] = null;
            } elseif ($value !== '' || $match === null) {
                $attributes['inventory_costing']['note'] = $value;
            }
        }
        if (isset($attributes['inventory_costing']) && $attributes['inventory_costing'] === []) {
            unset($attributes['inventory_costing']);
        }

        return $attributes;
    }

    private function discountAttributes(array $data, ?Model $match, User $actor): array
    {
        $attributes = $this->importFields($data, $match, [
            'code' => null, 'name' => '', 'type' => 'percentage', 'value' => '0.0000',
            'scope' => 'product', 'usage' => 'sales', 'starts_at' => null, 'ends_at' => null,
            'is_stackable' => false, 'is_active' => true,
        ], [], ['starts_at', 'ends_at']);
        $supplierCode = trim((string) ($data['supplier_code'] ?? ''));
        if (array_key_exists('supplier_code', $data)) {
            if (($data['usage'] ?? $match?->usage) === 'sales') {
                $attributes['supplier_id'] = null;
            } elseif ($supplierCode === self::CLEAR_VALUE) {
                $attributes['supplier_id'] = null;
            } elseif ($supplierCode !== '') {
                if (! app(PurchasingAccess::class)->allows($actor, PurchasingPermissions::VIEW)) {
                    throw new RuntimeException(__('master_data.unauthorized_supplier'));
                }
                $supplierQuery = Supplier::query()->where('is_active', true)
                    ->where(fn (Builder $query) => $query->where('code', $supplierCode)->orWhere('name', $supplierCode));
                $supplierRecords = $supplierQuery->limit(2)->get();
                if ($supplierRecords->count() !== 1) {
                    throw new RuntimeException(__('master_data.missing_supplier'));
                }
                $attributes['supplier_id'] = $supplierRecords->first()->id;
            } elseif ($match === null) {
                $attributes['supplier_id'] = null;
            }
        }
        if (($data['usage'] ?? $match?->usage) === 'sales') {
            $attributes['supplier_id'] = null;
        }

        return $attributes;
    }

    public function runExport(int $operationId): void
    {
        $operation = MasterDataOperation::findOrFail($operationId);
        abort_unless($operation->operation === 'export', 409);
        $token = (string) Str::uuid();
        $claimed = MasterDataOperation::whereKey($operationId)->whereIn('status', ['queued', 'running', 'failed'])
            ->where(fn (Builder $query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
            ->update(['status' => 'running', 'lease_token' => $token, 'lease_until' => now()->addSeconds(config('master-data.timeout') + 60), 'started_at' => now()]);
        if (! $claimed) {
            return;
        }
        $operation->refresh();
        $writer = null;
        $temporary = '';
        try {
            $this->authorizeJob($operation);
            $path = $this->exportPath($operation);
            $temporary = $path.'.'.$token.'.tmp';
            $query = self::RESOURCES[$operation->resource]::query()->reorder()->orderBy('id');
            if ($operation->resource === 'categories') {
                $query->with(['parent', 'inventoryValuationSetting']);
            } elseif ($operation->resource === 'discounts') {
                $query->with('supplier');
            }
            $query = $this->applyExportScope($operation, $query);
            if ($operation->selected_ids !== null) {
                $query->whereKey($operation->selected_ids);
            }
            $total = (clone $query)->count();
            $this->updateExportProgress($operation, $total, 0);
            $chunkSize = config('master-data.export_chunk_size');
            $records = $query->lazyById($chunkSize, 'id');
            $actor = User::findOrFail($operation->actor_id);
            app(MasterDataEmployeeTemplate::class)->writeExport(
                $actor,
                $operation->resource,
                $temporary,
                in_array($operation->locale, ['ar', 'en'], true) ? $operation->locale : 'en',
                $records,
            );
            $exported = $total;
            $this->updateExportProgress($operation, $total, $total);
            $this->restrictFilePermissions($temporary);
            if (is_file($path) && ! unlink($path)) {
                throw new RuntimeException('Cannot replace the previous export workbook.');
            }
            if (! rename($temporary, $path)) {
                throw new RuntimeException('Cannot publish export workbook.');
            }
            $operation = $this->finishExport($operation, $exported);
            $this->notifyTerminal($operation);
        } catch (Throwable $exception) {
            $failure = $exception;
            if ($writer !== null) {
                try {
                    $writer->close();
                } catch (Throwable $closeException) {
                    report($closeException);
                    $failure = new RuntimeException('Cannot close the temporary export workbook.', 0, $exception);
                }
            }
            if ($temporary !== '' && is_file($temporary) && ! unlink($temporary)) {
                $this->fail($operation, 'Cannot remove temporary export workbook.');

                throw new RuntimeException('Cannot remove temporary export workbook.', 0, $failure);
            }
            $this->fail($operation, $failure->getMessage());
            throw $failure;
        }
    }

    private function updateExportProgress(MasterDataOperation $operation, int $total, int $processed): void
    {
        DB::transaction(function () use ($operation, $total, $processed): void {
            $this->assertLease($operation);
            MasterDataOperation::whereKey($operation->id)->update([
                'total_rows' => $total,
                'processed_rows' => $processed,
                'successful_rows' => $processed,
                'failed_rows' => 0,
            ]);
        });
    }

    private function finishExport(MasterDataOperation $operation, int $exported): MasterDataOperation
    {
        return DB::transaction(function () use ($operation, $exported): MasterDataOperation {
            $this->assertLease($operation);
            $operation->update([
                'status' => 'completed',
                'lease_token' => null,
                'lease_until' => null,
                'finished_at' => now(),
                'total_rows' => $exported,
                'processed_rows' => $exported,
                'successful_rows' => $exported,
                'failed_rows' => 0,
            ]);

            return $operation->fresh();
        });
    }

    private function applyExportScope(MasterDataOperation $operation, Builder $query): Builder
    {
        $state = $this->normalizeExportState($operation->resource, (array) $operation->filter_state);
        $filters = $state['filters'];
        $search = trim((string) $operation->search);
        if ($search !== '') {
            foreach ($this->searchTerms($search, $state['split_search_terms']) as $term) {
                $query->where(function (Builder $query) use ($state, $term): void {
                    foreach ($state['search_fields'] as $index => $field) {
                        $method = $index === 0 ? 'where' : 'orWhere';
                        $query->{$method}($field, 'like', '%'.$term.'%');
                    }
                });
            }
        }
        foreach ($state['column_searches'] as $field => $columnSearch) {
            foreach ($this->searchTerms($columnSearch, $state['split_search_terms']) as $term) {
                $query->where($field, 'like', '%'.$term.'%');
            }
        }

        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', $filters['is_active']);
        }
        if (array_key_exists('type', $filters)) {
            $query->where('type', $filters['type']);
        }
        if (array_key_exists('usage', $filters)) {
            $query->where('usage', $filters['usage']);
        }
        if (array_key_exists('scope', $filters)) {
            $query->where('scope', $filters['scope']);
        }
        if (array_key_exists('price_inclusion', $filters)) {
            $query->where('price_inclusion', $filters['price_inclusion']);
        }
        if (array_key_exists('parent', $filters)) {
            $query->where('parent_id', $filters['parent']);
        }
        if ($filters['currently_effective'] ?? false) {
            $query->where('is_active', true)->where(function (Builder $query) use ($operation): void {
                $start = $operation->resource === 'taxes' ? 'effective_from' : 'starts_at';
                $end = $operation->resource === 'taxes' ? 'effective_to' : 'ends_at';
                if ($operation->resource === 'taxes') {
                    $now = now()->toDateString();
                    $query->where(fn (Builder $query) => $query->whereNull($start)->orWhereDate($start, '<=', $now))
                        ->where(fn (Builder $query) => $query->whereNull($end)->orWhereDate($end, '>=', $now));

                    return;
                }
                $now = now();
                $query->where(fn (Builder $query) => $query->whereNull($start)->orWhere($start, '<=', $now))
                    ->where(fn (Builder $query) => $query->whereNull($end)->orWhere($end, '>=', $now));
            });
        }

        return $query;
    }

    /**
     * @return list<string>
     */
    private function searchTerms(string $search, bool $split): array
    {
        if (! $split) {
            return [$search];
        }
        $normalized = preg_replace('/(\s|\x{3164}|\x{1160})+/u', ' ', $search);

        return array_values(array_filter(
            str_getcsv((string) $normalized, separator: ' ', escape: '\\'),
            fn (string $term): bool => trim($term) !== '',
        ));
    }

    private function exportRow(string $resource, Model $record): array
    {
        return array_map($this->sanitizeCell(...), match ($resource) {
            'brands' => [$record->uuid, $record->name, $record->slug, $record->is_active ? 'true' : 'false'],
            'categories' => [$record->uuid, $record->code, $record->name, $record->parent?->uuid, $record->parent?->code, $record->is_active ? 'true' : 'false'],
            'sizes' => [$record->uuid, $record->name, $record->sort_order, $record->is_active ? 'true' : 'false'],
            'colors' => [$record->uuid, $record->name, $record->hex_code, $record->sort_order, $record->is_active ? 'true' : 'false'],
            'suppliers' => [$record->uuid, $record->code, $record->name, $record->contact, $record->phone, $record->email, $record->address, $record->tax_number, $record->payment_terms_days, $record->notes, $record->is_active ? 'true' : 'false'],
            'taxes' => [$record->uuid, $record->code, $record->name, $record->type, $record->rate, $record->price_inclusion, $record->usage, $record->purchase_treatment, $record->effective_from?->toDateString(), $record->effective_to?->toDateString(), $record->is_active ? 'true' : 'false'],
            'discounts' => [$record->uuid, $record->code, $record->name, $record->type, $record->value, $record->scope, $record->usage, $record->supplier?->code, $record->starts_at?->toDateTimeString(), $record->ends_at?->toDateTimeString(), $record->is_stackable ? 'true' : 'false', $record->is_active ? 'true' : 'false'],
        });
    }

    public function downloadUrl(MasterDataOperation $operation, string $kind = 'export'): string
    {
        return route('master-data.download', [
            'resource' => $operation->resource,
            'kind' => $kind,
            'uuid' => $operation->uuid,
        ]);
    }

    public function importPath(MasterDataOperation $operation): string
    {
        return $this->privateDirectory('imports').DIRECTORY_SEPARATOR.$operation->uuid.'.xlsx';
    }

    public function exportPath(MasterDataOperation $operation): string
    {
        return $this->privateDirectory('exports').'/'.$operation->uuid.'.xlsx';
    }

    public function errorPath(MasterDataOperation $operation): string
    {
        $path = $this->privateDirectory('reports').'/'.$operation->uuid.'-errors.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['row_number', 'status', 'message']));
        foreach ($operation->rows()->where('status', 'failed')->orderBy('row_number')->cursor() as $row) {
            $writer->addRow(Row::fromValues(array_map($this->sanitizeCell(...), [$row->row_number, $row->status, $row->message])));
        }
        foreach ((array) $operation->errors as $category => $messages) {
            foreach ((array) $messages as $message) {
                $writer->addRow(Row::fromValues(array_map($this->sanitizeCell(...), [null, $category, $message])));
            }
        }
        $writer->close();
        $this->restrictFilePermissions($path);

        return $path;
    }

    public function purgeExpired(): void
    {
        $this->recoverExpiredLeases();
        $purged = 0;
        MasterDataOperation::where('expires_at', '<', now())
            ->whereIn('status', ['completed', 'partially_completed', 'failed'])
            ->whereNull('lease_until')->orderBy('id')->chunkById(100, function ($operations) use (&$purged): bool {
                foreach ($operations as $operation) {
                    if (($operation->errors['retention'][0] ?? null) === 'purged') {
                        continue;
                    }
                    $paths = [
                        $this->exportPath($operation),
                        $this->importPath($operation),
                        $this->privateDirectory('reports').'/'.$operation->uuid.'-errors.xlsx',
                    ];
                    foreach ($paths as $path) {
                        if (is_file($path) && ! unlink($path)) {
                            throw new RuntimeException('Cannot remove an expired master data file.');
                        }
                    }
                    foreach (glob($this->exportPath($operation).'.*.tmp') ?: [] as $temporary) {
                        if (dirname($temporary) !== dirname($this->exportPath($operation))
                            || ! preg_match('/^'.preg_quote($operation->uuid, '/').'\.[0-9a-f-]{36}\.tmp$/D', basename($temporary))) {
                            throw new RuntimeException('Unsafe temporary master data file path.');
                        }
                        if (is_file($temporary) && ! unlink($temporary)) {
                            throw new RuntimeException('Cannot remove an expired temporary master data file.');
                        }
                    }
                    $operation->update(['errors' => array_merge((array) $operation->errors, ['retention' => ['purged']])]);
                    $purged++;
                    if ($purged >= 50) {
                        return false;
                    }
                }

                return true;
            });
    }

    private function sanitizeCell(mixed $value): mixed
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

    private function restrictFilePermissions(string $path): void
    {
        if (PHP_OS_FAMILY !== 'Windows' && ! chmod($path, 0640)) {
            throw new RuntimeException('Cannot restrict master data file permissions.');
        }
    }

    public function privateDirectory(string $kind): string
    {
        abort_unless(in_array($kind, ['imports', 'exports', 'reports', 'templates'], true), 404);
        $rootPath = Storage::disk('local')->path('');
        if (! is_dir($rootPath) && ! mkdir($rootPath, 0770, true)) {
            throw new RuntimeException('Cannot create private master data storage.');
        }
        $root = realpath($rootPath);
        $directory = Storage::disk('local')->path('master-data/'.$kind);
        if (! is_dir($directory) && ! mkdir($directory, 0770, true)) {
            throw new RuntimeException('Cannot create master data storage.');
        }
        $resolved = realpath($directory);
        if ($root === false || $resolved === false || ! str_starts_with($resolved, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Unsafe master data storage.');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            if (! chmod($resolved, 0770)) {
                throw new RuntimeException('Cannot restrict master data directory permissions.');
            }
        }

        return $resolved;
    }

    public function isPrivateFile(string $path): bool
    {
        $root = realpath(Storage::disk('local')->path(''));
        $resolved = realpath($path);

        return $root !== false && $resolved !== false && is_file($resolved)
            && str_starts_with($resolved, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }
}

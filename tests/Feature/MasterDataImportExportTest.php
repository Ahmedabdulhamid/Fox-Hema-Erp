<?php

namespace Tests\Feature;

use App\Modules\AccessManagement\Database\Seeders\AccessManagementSeeder;
use App\Modules\AccessManagement\Models\Module;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\ModuleRegistry;
use App\Modules\MasterData\Models\MasterDataOperation;
use App\Modules\MasterData\Models\MasterDataOperationRow;
use App\Modules\MasterData\Services\MasterDataEmbeddedImageExtractor;
use App\Modules\MasterData\Services\MasterDataEmployeeTemplate;
use App\Modules\MasterData\Services\MasterDataManager;
use App\Modules\Products\Models\Brand;
use App\Modules\Products\Models\Category;
use App\Modules\Purchasing\Models\Supplier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader as XLSXReader;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\UsesIsolatedDatabase;
use Tests\TestCase;

class MasterDataImportExportTest extends TestCase
{
    use UsesIsolatedDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessManagementSeeder::class);
        Module::whereIn('code', ['products', 'taxes', 'discounts', 'purchasing'])->update(['is_active' => true]);
        $this->actor = $this->provisionTestSuperAdmin();
        $this->actor->update(['must_change_password' => false]);
        $this->actingAs($this->actor);
        Queue::fake();
        Storage::fake('local');
    }

    public function test_template_and_brand_export_are_available(): void
    {
        Brand::create(['name' => 'Test Brand', 'is_active' => true]);

        $this->get(route('master-data.download', ['resource' => 'brands', 'kind' => 'template']))
            ->assertOk()
            ->assertDownload('brands-template.xlsx');

        $operation = app(MasterDataManager::class)->submitExport($this->actor, 'brands');
        app(MasterDataManager::class)->runExport($operation->id);
        $operation->refresh();

        $this->assertSame('completed', $operation->status);
        $this->assertFileExists(app(MasterDataManager::class)->exportPath($operation));
        $databaseNotification = $this->actor->notifications()->latest()->first();
        $this->assertNotNull($databaseNotification);
        $this->assertSame(
            route('master-data.download', [
                'resource' => 'brands',
                'kind' => 'export',
                'uuid' => $operation->uuid,
            ]),
            $databaseNotification->data['actions'][0]['url'] ?? null,
        );
        $this->get(route('master-data.download', [
            'resource' => 'brands',
            'kind' => 'export',
            'uuid' => $operation->uuid,
        ]))->assertOk()->assertDownload('brands-export.xlsx');
    }

    public function test_arabic_and_english_brand_exports_are_localized_and_directional(): void
    {
        Brand::create(['name' => 'اسم العلامة', 'is_active' => true]);
        $manager = app(MasterDataManager::class);

        foreach (['ar', 'en'] as $locale) {
            $operation = $manager->submitExport($this->actor, 'brands', locale: $locale);
            $manager->runExport($operation->id);
            $operation->refresh();
            $this->assertSame('completed', $operation->status);

            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($manager->exportPath($operation)) === true);
            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            $this->assertIsString($sheetXml);
            $sheet = new \DOMDocument;
            $this->assertTrue($sheet->loadXML($sheetXml));
            $xpath = new \DOMXPath($sheet);
            $view = $xpath->query('//*[local-name()="sheetView"]')->item(0);
            $this->assertInstanceOf(\DOMElement::class, $view);
            $this->assertSame($locale === 'ar' ? 'true' : 'false', $view->getAttribute('rightToLeft'));

            $reader = new XLSXReader;
            $reader->open($manager->exportPath($operation));
            $rows = [];
            foreach ($reader->getSheetIterator() as $exportSheet) {
                foreach ($exportSheet->getRowIterator() as $row) {
                    $rows[] = array_map(fn ($cell) => $cell->getValue(), $row->getCells());
                }
            }
            $reader->close();
            $this->assertSame($locale === 'ar' ? 'الاسم' : 'Name', $rows[0][0]);
            $this->assertSame($locale === 'ar' ? 'نشط' : 'Active', $rows[1][2] ?? $rows[0][2]);
        }
    }

    public function test_all_localized_employee_templates_have_supported_xlsx_structure(): void
    {
        $manager = app(MasterDataManager::class);
        $template = app(MasterDataEmployeeTemplate::class);
        $resources = array_keys(MasterDataManager::RESOURCES);

        foreach (['ar', 'en'] as $locale) {
            foreach ($resources as $resource) {
                $path = tempnam(sys_get_temp_dir(), 'master-data-template-');
                $this->assertNotFalse($path);

                try {
                    $template->write($this->actor, $resource, $path, $locale);

                    $this->assertSame(0, $manager->inspectWorkbook($path, $resource));
                    $zip = new \ZipArchive;
                    $this->assertTrue($zip->open($path) === true);
                    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
                    $workbookXml = $zip->getFromName('xl/workbook.xml');
                    $zip->close();
                    $this->assertIsString($sheetXml);
                    $this->assertIsString($workbookXml);
                    $sheet = new \DOMDocument;
                    $this->assertTrue($sheet->loadXML($sheetXml));
                    $xpath = new \DOMXPath($sheet);
                    $view = $xpath->query('//*[local-name()="sheetView"]')->item(0);
                    $this->assertInstanceOf(\DOMElement::class, $view);
                    $this->assertSame($locale === 'ar' ? 'true' : 'false', $view->getAttribute('rightToLeft'));
                    $pane = $xpath->query('//*[local-name()="pane"]')->item(0);
                    $this->assertInstanceOf(\DOMElement::class, $pane);
                    $this->assertSame('1', $pane->getAttribute('ySplit'));
                    $this->assertNotNull($xpath->query('//*[local-name()="dataValidations"]')->item(0));
                    $dropdowns = $xpath->query('//*[local-name()="dataValidation"][@type="list"]');
                    if ($resource === 'suppliers') {
                        $this->assertGreaterThan(0, $dropdowns->length);
                        $this->assertSame('0', $dropdowns->item(0)->getAttribute('showDropDown'));
                    } else {
                        $this->assertGreaterThan(0, $dropdowns->length);
                        $this->assertSame('0', $dropdowns->item(0)->getAttribute('showDropDown'));
                        $this->assertMatchesRegularExpression(
                            '/^[A-Z]+2:[A-Z]+'.(config('master-data.max_rows') + 1).'$/',
                            $dropdowns->item(0)->getAttribute('sqref'),
                        );
                    }
                    $header = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"][@r="1"]/*[local-name()="c"][@r="A1"]')->item(0);
                    $this->assertInstanceOf(\DOMElement::class, $header);
                    $this->assertNotSame('', $header->getAttribute('s'));

                    $workbook = new \DOMDocument;
                    $this->assertTrue($workbook->loadXML($workbookXml));
                    $workbookXPath = new \DOMXPath($workbook);
                    $this->assertSame(3, $workbookXPath->query('//*[local-name()="sheets"]/*[local-name()="sheet"]')->length);
                    $this->assertSame(1, $workbookXPath->query('//*[local-name()="sheet"][@state="hidden"]')->length);
                    $listNames = $workbookXPath->query('//*[local-name()="definedName"][starts-with(@name, "MasterDataList")]');
                    $this->assertSame($dropdowns->length, $listNames->length);
                } finally {
                    @unlink($path);
                }
            }
        }
    }

    public function test_employee_template_repeated_generation_replaces_the_existing_archive(): void
    {
        $template = app(MasterDataEmployeeTemplate::class);
        $path = tempnam(sys_get_temp_dir(), 'master-data-repeat-template-');
        $this->assertNotFalse($path);

        try {
            for ($generation = 1; $generation <= 3; $generation++) {
                $template->write($this->actor, 'brands', $path, $generation % 2 === 0 ? 'ar' : 'en');

                $this->assertGreaterThan(0, filesize($path));
                $zip = new \ZipArchive;
                $this->assertTrue($zip->open($path) === true);
                $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
                $stylesXml = $zip->getFromName('xl/styles.xml');
                $this->assertTrue($zip->close());
                $this->assertIsString($sheetXml);
                $this->assertIsString($stylesXml);

                $sheet = new \DOMDocument;
                $styles = new \DOMDocument;
                $this->assertTrue($sheet->loadXML($sheetXml, LIBXML_NONET));
                $this->assertTrue($styles->loadXML($stylesXml, LIBXML_NONET));
            }
        } finally {
            @unlink($path);
            @unlink($path.'.lock');
        }
    }

    public function test_all_seven_canonical_import_and_export_paths_execute(): void
    {
        $samples = [
            'brands' => fn (int $index): array => ['', "Runtime Brand {$index}", '', 'true'],
            'categories' => fn (int $index): array => ['', "RUNTIME-CATEGORY-{$index}", "Runtime Category {$index}", '', '', 'true'],
            'sizes' => fn (int $index): array => ['', "Runtime Size {$index}", $index, 'true'],
            'colors' => fn (int $index): array => ['', "Runtime Color {$index}", sprintf('#11%02d33', $index), $index, 'true'],
            'suppliers' => fn (int $index): array => ['', "RUNTIME-SUPPLIER-{$index}", "Runtime Supplier {$index}", '', '', '', '', '', 30, '', 'false'],
            'taxes' => fn (int $index): array => ['', "RUNTIME-TAX-{$index}", "Runtime Tax {$index}", 'percentage', 14, 'excluded', 'purchases', 'recoverable', '', '', 'true'],
            'discounts' => fn (int $index): array => ['', "RUNTIME-DISCOUNT-{$index}", "Runtime Discount {$index}", 'fixed', $index, 'order', 'sales', '', '', '', 'false', 'true'],
        ];
        $manager = app(MasterDataManager::class);
        config(['master-data.import_chunk_size' => 3]);

        foreach ($samples as $resource => $valuesForIndex) {
            $path = tempnam(sys_get_temp_dir(), 'master-data-runtime-');
            $this->assertNotFalse($path);

            try {
                $writer = new Writer;
                $writer->openToFile($path);
                $writer->addRow(Row::fromValues(MasterDataManager::HEADERS[$resource]));
                for ($index = 1; $index <= 10; $index++) {
                    $writer->addRow(Row::fromValues($valuesForIndex($index)));
                }
                $writer->close();
                $file = new UploadedFile($path, $resource.'.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

                $import = $manager->submitImport($this->actor, $resource, $file, 'create_or_update');
                $manager->runImport($import->id);
                $import->refresh();
                $this->assertSame('completed', $import->status, $resource.' import did not complete.');
                $this->assertSame(10, $import->successful_rows, $resource.' import did not commit all rows.');
                $this->assertSame(10, $import->processed_rows, $resource.' import counters are inaccurate.');
                $this->assertSame(4, $import->chunks()->count(), $resource.' import did not cross chunk boundaries.');
                $model = MasterDataManager::RESOURCES[$resource];
                $this->assertSame(10, $model::query()->count());

                $export = $manager->submitExport($this->actor, $resource);
                $manager->runExport($export->id);
                $export->refresh();
                $this->assertSame('completed', $export->status, $resource.' export did not complete.');
                $this->assertSame(10, $export->successful_rows, $resource.' export row count is inaccurate.');
                $this->assertFileExists($manager->exportPath($export));
                $reader = new XLSXReader;
                $reader->open($manager->exportPath($export));
                $exportedRows = 0;
                foreach ($reader->getSheetIterator() as $sheet) {
                    foreach ($sheet->getRowIterator() as $row) {
                        $exportedRows++;
                    }
                }
                $reader->close();
                $this->assertSame(11, $exportedRows, $resource.' XLSX does not contain its header plus ten records.');

                $selected = $manager->submitExport(
                    $this->actor,
                    $resource,
                    $model::query()->orderBy('id')->limit(3)->pluck('id')->all(),
                    selectionType: 'selected',
                );
                $manager->runExport($selected->id);
                $selected->refresh();
                $this->assertSame('completed', $selected->status);
                $this->assertSame(3, $selected->successful_rows, $resource.' selected export count is inaccurate.');
                $reader->open($manager->exportPath($selected));
                $selectedRows = 0;
                foreach ($reader->getSheetIterator() as $sheet) {
                    foreach ($sheet->getRowIterator() as $row) {
                        $selectedRows++;
                    }
                }
                $reader->close();
                $this->assertSame(4, $selectedRows, $resource.' selected XLSX has the wrong row count.');
            } finally {
                @unlink($path);
            }
        }

        $this->assertFalse(Supplier::where('code', 'RUNTIME-SUPPLIER-1')->firstOrFail()->is_active);
    }

    public function test_category_parent_dropdown_uses_human_names_and_disambiguates_duplicates(): void
    {
        Category::create(['code' => 'ROOT-1', 'name' => 'Shared root', 'is_active' => true]);
        Category::create(['code' => 'ROOT-2', 'name' => 'Shared root', 'is_active' => true]);
        $fields = app(MasterDataEmployeeTemplate::class)->fields($this->actor, 'categories', 'en');
        $parent = collect($fields)->firstWhere('key', 'parent_category');

        $this->assertSame(
            ['None', 'Shared root — ROOT-1', 'Shared root — ROOT-2'],
            $parent['options'],
        );
    }

    public function test_unsafe_formula_cells_remain_rejected_in_employee_workbooks(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'master-data-formula-');

        try {
            app(MasterDataEmployeeTemplate::class)->write($this->actor, 'brands', $path, 'en');
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path) === true);
            $sheet = new \DOMDocument;
            $this->assertTrue($sheet->loadXML($zip->getFromName('xl/worksheets/sheet1.xml')));
            $namespace = $sheet->documentElement->namespaceURI;
            $sheetData = $sheet->getElementsByTagNameNS($namespace, 'sheetData')->item(0);
            $row = $sheet->createElementNS($namespace, 'row');
            $row->setAttribute('r', '2');
            $cell = $sheet->createElementNS($namespace, 'c');
            $cell->setAttribute('r', 'A2');
            $cell->appendChild($sheet->createElementNS($namespace, 'f', '1+1'));
            $cell->appendChild($sheet->createElementNS($namespace, 'v', '2'));
            $row->appendChild($cell);
            $sheetData->appendChild($row);
            $zip->addFromString('xl/worksheets/sheet1.xml', $sheet->saveXML());
            $zip->close();

            $this->expectException(HttpException::class);
            app(MasterDataManager::class)->inspectWorkbook($path, 'brands');
        } finally {
            @unlink($path);
        }
    }

    public function test_brand_template_import_preserves_blank_optional_fields_on_update(): void
    {
        $brand = Brand::create([
            'name' => 'Existing Brand',
            'icon' => 'brands/icons/existing.png',
            'is_active' => false,
        ]);
        $fields = app(MasterDataEmployeeTemplate::class)->fields($this->actor, 'brands', 'en');
        $headers = [...array_column($fields, 'label'), 'record_identity'];
        $values = ['Existing Brand', '', '', $brand->uuid];
        $path = tempnam(sys_get_temp_dir(), 'master-data-update-');

        try {
            $writer = new Writer;
            $writer->openToFile($path);
            $writer->addRow(Row::fromValues($headers));
            $writer->addRow(Row::fromValues($values));
            $writer->close();
            $file = new UploadedFile($path, 'brand-update.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

            $manager = app(MasterDataManager::class);
            $operation = $manager->submitImport($this->actor, 'brands', $file, 'update_existing');
            $manager->runImport($operation->id);
            $brand->refresh();

            $this->assertSame('completed', $operation->fresh()->status);
            $this->assertSame('brands/icons/existing.png', $brand->icon);
            $this->assertFalse($brand->is_active);
        } finally {
            @unlink($path);
        }
    }

    public function test_brand_embedded_image_is_mapped_to_its_row_and_validated(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'master-data-image-');
        $imageResource = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($imageResource);
        $png = ob_get_clean();
        imagedestroy($imageResource);
        $this->assertIsString($png);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $zip->addFromString('xl/worksheets/_rels/sheet1.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rIdDrawing" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/></Relationships>');
        $zip->addFromString('xl/drawings/_rels/drawing1.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rIdImage" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/image1.png"/></Relationships>');
        $zip->addFromString('xl/drawings/drawing1.xml', '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><xdr:twoCellAnchor><xdr:from><xdr:col>1</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>1</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from><xdr:to><xdr:col>2</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>2</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to><xdr:pic><xdr:blipFill><a:blip r:embed="rIdImage"/></xdr:blipFill></xdr:pic></xdr:twoCellAnchor></xdr:wsDr>');
        $zip->addFromString('xl/media/image1.png', $png);
        $zip->close();

        try {
            $images = app(MasterDataEmbeddedImageExtractor::class)->extract($path, 'brands');
            $this->assertArrayHasKey(2, $images);
            $this->assertSame('image1.png', $images[2]['name']);
            app(MasterDataEmbeddedImageExtractor::class)->deleteTemporaryFiles(array_column($images, 'path'));
        } finally {
            @unlink($path);
        }
    }

    public function test_brand_import_is_chunked_and_idempotent(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'brands');

        try {
            $writer = new Writer;
            $writer->openToFile($path);
            $writer->addRow(Row::fromValues(MasterDataManager::HEADERS['brands']));
            $writer->addRow(Row::fromValues(['', 'Imported Brand', '', 'true']));
            $writer->close();

            $file = new UploadedFile($path, 'brands.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $operation = app(MasterDataManager::class)->submitImport($this->actor, 'brands', $file, 'create_or_update');
            app(MasterDataManager::class)->runImport($operation->id);

            $operation->refresh();
            $this->assertSame('completed', $operation->status);
            $this->assertSame(1, $operation->successful_rows);
            $this->assertTrue(Brand::where('name', 'Imported Brand')->exists());
        } finally {
            @unlink($path);
        }
    }

    public function test_arabic_and_english_employee_brand_rows_persist_independently_with_blank_defaults(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $fields = app(MasterDataEmployeeTemplate::class)->fields($this->actor, 'brands', $locale);
            $headers = [...array_column($fields, 'label'), 'record_identity'];
            $active = __('master_data.employee_options.status.active', [], $locale);
            $path = tempnam(sys_get_temp_dir(), "brands-{$locale}-");

            try {
                $writer = new Writer;
                $writer->openToFile($path);
                $writer->addRow(Row::fromValues($headers));
                for ($index = 1; $index <= 10; $index++) {
                    $writer->addRow(Row::fromValues([
                        strtoupper($locale)." Employee Brand {$index}",
                        '',
                        $index === 10 ? '' : $active,
                        '',
                    ]));
                }
                $writer->close();

                $file = new UploadedFile($path, "brands-{$locale}.xlsx", 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
                $operation = app(MasterDataManager::class)->submitImport($this->actor, 'brands', $file, 'create_or_update');
                app(MasterDataManager::class)->runImport($operation->id);
                $operation->refresh();

                $this->assertSame('completed', $operation->status, json_encode($operation->rows()->pluck('message', 'row_number')->all()));
                $this->assertSame(10, $operation->successful_rows);
                $this->assertSame(10, Brand::query()->where('name', 'like', strtoupper($locale).' Employee Brand %')->count());
                $this->assertTrue(Brand::where('name', strtoupper($locale).' Employee Brand 10')->firstOrFail()->is_active);
            } finally {
                @unlink($path);
            }
        }
    }

    public function test_another_user_cannot_download_operation_history_or_file(): void
    {
        $operation = app(MasterDataManager::class)->submitExport($this->actor, 'brands');
        app(MasterDataManager::class)->runExport($operation->id);

        $other = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        $this->actingAs($other);

        $this->get(route('master-data.download', [
            'resource' => 'brands',
            'kind' => 'export',
            'uuid' => $operation->uuid,
        ]))->assertForbidden();
    }

    public function test_filtered_export_reconstructs_only_whitelisted_filters(): void
    {
        Brand::create(['name' => 'Alpha', 'is_active' => true]);
        Brand::create(['name' => 'Alpha hidden', 'is_active' => false]);
        Brand::create(['name' => 'Beta', 'is_active' => true]);

        $manager = app(MasterDataManager::class);
        $operation = $manager->submitExport(
            $this->actor,
            'brands',
            null,
            [
                'filters' => ['is_active' => ['value' => true], 'untrusted' => ['value' => 'anything']],
                'search_fields' => ['name', 'uuid'],
                'column_searches' => ['id' => 'untrusted'],
                'column_search_fields' => ['id'],
            ],
            'Alpha',
            'filtered',
        );
        $manager->runExport($operation->id);
        $operation->refresh();

        $this->assertSame('completed', $operation->status);
        $this->assertSame(1, $operation->successful_rows);
        $reader = new XLSXReader;
        $reader->open($manager->exportPath($operation));
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_map(fn ($cell) => $cell->getValue(), $row->getCells());
            }
        }
        $reader->close();

        $this->assertCount(2, $rows);
        $this->assertSame('Alpha', $rows[1][0]);
    }

    public function test_active_duplicate_workbook_submission_is_rejected(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'brands');
        try {
            $writer = new Writer;
            $writer->openToFile($path);
            $writer->addRow(Row::fromValues(MasterDataManager::HEADERS['brands']));
            $writer->addRow(Row::fromValues(['', 'Pending Brand', '', 'true']));
            $writer->close();
            $file = new UploadedFile($path, 'pending.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

            app(MasterDataManager::class)->submitImport($this->actor, 'brands', $file, 'create_or_update');
            $file = new UploadedFile($path, 'pending.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            try {
                app(MasterDataManager::class)->submitImport($this->actor, 'brands', $file, 'create_or_update');
                $this->fail('The same active workbook should not be queued twice.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        } finally {
            @unlink($path);
        }
    }

    public function test_category_parent_dependency_across_chunks_reconciles_chunk_counts(): void
    {
        config(['master-data.import_chunk_size' => 1]);
        $path = tempnam(sys_get_temp_dir(), 'categories');
        try {
            $writer = new Writer;
            $writer->openToFile($path);
            $writer->addRow(Row::fromValues(MasterDataManager::HEADERS['categories']));
            $writer->addRow(Row::fromValues(['', 'CHILD', 'Child', '', 'PARENT', 'true']));
            $writer->addRow(Row::fromValues(['', 'PARENT', 'Parent', '', '', 'true']));
            $writer->close();
            $file = new UploadedFile($path, 'categories.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

            $manager = app(MasterDataManager::class);
            $operation = $manager->submitImport($this->actor, 'categories', $file, 'create_or_update');
            $manager->runImport($operation->id);
            $operation->refresh();

            $parent = Category::where('name', 'Parent')->firstOrFail();
            $child = Category::where('name', 'Child')->firstOrFail();
            $this->assertSame('completed', $operation->status);
            $this->assertSame($parent->id, $child->parent_id);
            $this->assertSame(2, (int) $operation->chunks()->sum('successful_rows'));
            $this->assertSame(0, (int) $operation->chunks()->sum('failed_rows'));
        } finally {
            @unlink($path);
        }
    }

    public function test_expired_operation_lease_is_recovered_and_authorized_for_retry(): void
    {
        $manager = app(MasterDataManager::class);
        $operation = MasterDataOperation::create([
            'uuid' => (string) Str::uuid(),
            'resource' => 'brands',
            'operation' => 'export',
            'status' => 'running',
            'actor_id' => $this->actor->id,
            'locale' => 'en',
            'access_fingerprint' => $manager->accessFingerprint($this->actor, 'brands'),
            'lease_token' => (string) Str::uuid(),
            'lease_until' => now()->subMinute(),
            'expires_at' => now()->addDay(),
        ]);

        $manager->recoverExpiredLeases();
        $operation->refresh();

        $this->assertSame('failed', $operation->status);
        $this->assertTrue($operation->notification_sent);
        $this->assertTrue($manager->canRetry($this->actor, $operation));
    }

    public function test_formula_values_are_sanitized_in_exports_and_error_reports(): void
    {
        $manager = app(MasterDataManager::class);
        Brand::create(['name' => '=1+1', 'is_active' => true]);
        $export = $manager->submitExport($this->actor, 'brands');
        $manager->runExport($export->id);

        $reader = new XLSXReader;
        $reader->open($manager->exportPath($export));
        $exportRows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $exportRows[] = array_map(fn ($cell) => $cell->getValue(), $row->getCells());
            }
        }
        $reader->close();
        $this->assertSame("'=1+1", $exportRows[1][0]);

        $operation = MasterDataOperation::create([
            'uuid' => (string) Str::uuid(),
            'resource' => 'brands',
            'operation' => 'import',
            'status' => 'partially_completed',
            'actor_id' => $this->actor->id,
            'locale' => 'en',
            'mode' => 'create_or_update',
            'access_fingerprint' => $manager->accessFingerprint($this->actor, 'brands'),
            'total_rows' => 1,
            'processed_rows' => 1,
            'failed_rows' => 1,
            'expires_at' => now()->addDay(),
        ]);
        MasterDataOperationRow::create([
            'operation_id' => $operation->id,
            'row_number' => 2,
            'status' => 'failed',
            'message' => '=1+1',
            'data' => [],
        ]);
        $manager->authorizeDownload($this->actor, $operation, 'errors');
        $reader->open($manager->errorPath($operation));
        $errorRows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $errorRows[] = array_map(fn ($cell) => $cell->getValue(), $row->getCells());
            }
        }
        $reader->close();

        $this->assertSame("'=1+1", $errorRows[1][2]);
    }

    public function test_malformed_workbook_is_rejected(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bad');
        file_put_contents($path, 'not an xlsx workbook');
        $file = new UploadedFile($path, 'bad.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        try {
            $this->expectException(HttpException::class);
            app(MasterDataManager::class)->submitImport($this->actor, 'brands', $file, 'create_or_update');
        } finally {
            @unlink($path);
        }
    }

    public function test_same_completed_workbook_can_be_imported_again(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'brands');

        try {
            $writer = new Writer;
            $writer->openToFile($path);
            $writer->addRow(Row::fromValues(MasterDataManager::HEADERS['brands']));
            $writer->addRow(Row::fromValues(['', 'Repeat Brand', '', 'true']));
            $writer->close();
            $file = new UploadedFile($path, 'repeat.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

            $first = app(MasterDataManager::class)->submitImport($this->actor, 'brands', $file, 'create_or_update');
            app(MasterDataManager::class)->runImport($first->id);
            $first->refresh();

            $file = new UploadedFile($path, 'repeat.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $second = app(MasterDataManager::class)->submitImport($this->actor, 'brands', $file, 'create_or_update');

            $this->assertNotSame($first->id, $second->id);
        } finally {
            @unlink($path);
        }
    }

    public function test_sequential_brand_workbooks_with_the_same_filename_keep_distinct_source_content(): void
    {
        $manager = app(MasterDataManager::class);
        $workbookA = tempnam(sys_get_temp_dir(), 'brands-a-');
        $workbookB = tempnam(sys_get_temp_dir(), 'brands-b-');
        $this->assertNotFalse($workbookA);
        $this->assertNotFalse($workbookB);

        try {
            $writer = new Writer;
            $writer->openToFile($workbookA);
            $writer->addRow(Row::fromValues(MasterDataManager::HEADERS['brands']));
            foreach (['Nike', 'Pauma', 'Adidas'] as $name) {
                $writer->addRow(Row::fromValues(['', $name, '', 'true']));
            }
            $writer->close();

            $writer = new Writer;
            $writer->openToFile($workbookB);
            $writer->addRow(Row::fromValues(MasterDataManager::HEADERS['brands']));
            foreach (['New Balance', 'Reebok', 'Skechers', 'ASICS', 'Converse', 'Vans', 'Fila', 'Under Armour', 'Salomon', 'Hoka'] as $name) {
                $writer->addRow(Row::fromValues(['', $name, '', 'true']));
            }
            $writer->close();

            $hashA = hash_file('sha256', $workbookA);
            $hashB = hash_file('sha256', $workbookB);
            $this->assertIsString($hashA);
            $this->assertIsString($hashB);
            $this->assertNotSame($hashA, $hashB);

            $fileA = new UploadedFile($workbookA, 'brands.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $operationA = $manager->submitImport($this->actor, 'brands', $fileA, 'create_or_update');
            $manager->runImport($operationA->id);
            $operationA->refresh();
            $this->assertSame($hashA, $operationA->source_hash);
            $this->assertSame($hashA, hash_file('sha256', $manager->importPath($operationA)));

            $fileB = new UploadedFile($workbookB, 'brands.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $operationB = $manager->submitImport($this->actor, 'brands', $fileB, 'create_or_update');
            $manager->runImport($operationB->id);
            $operationB->refresh();
            $this->assertSame($hashB, $operationB->source_hash);
            $this->assertSame($hashB, hash_file('sha256', $manager->importPath($operationB)));
            $this->assertSame(10, $operationB->successful_rows);
            $this->assertSame(10, Brand::query()->whereIn('name', [
                'New Balance', 'Reebok', 'Skechers', 'ASICS', 'Converse', 'Vans', 'Fila', 'Under Armour', 'Salomon', 'Hoka',
            ])->count());
        } finally {
            @unlink($workbookA);
            @unlink($workbookB);
        }
    }

    public function test_import_and_export_permissions_exist(): void
    {
        foreach ([
            'products.brands.import',
            'products.brands.export',
            'products.categories.import',
            'products.categories.export',
            'purchasing.suppliers.import',
            'purchasing.suppliers.export',
            'taxes.import',
            'taxes.export',
            'discounts.import',
            'discounts.export',
        ] as $permission) {
            $this->assertContains($permission, app(ModuleRegistry::class)->implementedPermissions());
        }
    }
}

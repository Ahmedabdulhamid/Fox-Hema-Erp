<?php

namespace Tests\Unit;

use App\Modules\AccessManagement\Models\User;
use App\Modules\InventoryCosting\Services\CategoryCostingManager;
use App\Modules\MasterData\Models\MasterDataOperation;
use App\Modules\MasterData\Services\MasterDataEmbeddedImageExtractor;
use App\Modules\MasterData\Services\MasterDataEmployeeTemplate;
use App\Modules\MasterData\Services\MasterDataManager;
use App\Modules\Products\Models\Brand;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Services\ProductsAccess;
use App\Modules\Purchasing\Services\PurchasingAccess;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenSpout\Reader\XLSX\Reader as XLSXReader;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use ZipArchive;

class MasterDataEmployeeTemplateTest extends TestCase
{
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = new User;

        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->boolean('is_active')->default(true);
        });
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->boolean('is_active')->default(true);
        });
        DB::table('categories')->insert([
            ['name' => 'Shared root', 'code' => 'ROOT-1', 'parent_id' => null, 'is_active' => true],
            ['name' => 'Shared root', 'code' => 'ROOT-2', 'parent_id' => null, 'is_active' => true],
        ]);
        DB::table('suppliers')->insert([
            ['name' => 'Supplier One', 'code' => 'SUP-1', 'is_active' => true],
            ['name' => 'Supplier One', 'code' => 'SUP-2', 'is_active' => true],
            ['name' => 'Inactive Supplier', 'code' => 'SUP-3', 'is_active' => false],
        ]);

        $productsAccess = \Mockery::mock(ProductsAccess::class);
        $productsAccess->shouldReceive('authorize')->andReturnNull();
        $this->app->instance(ProductsAccess::class, $productsAccess);

        $purchasingAccess = \Mockery::mock(PurchasingAccess::class);
        $purchasingAccess->shouldReceive('allows')->andReturn(true);
        $this->app->instance(PurchasingAccess::class, $purchasingAccess);

        $costing = \Mockery::mock(CategoryCostingManager::class);
        $costing->shouldReceive('canUpdate')->andReturn(true);
        $this->app->instance(CategoryCostingManager::class, $costing);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('suppliers');
        Schema::dropIfExists('categories');

        parent::tearDown();
    }

    #[Test]
    public function it_generates_and_inspects_all_fourteen_localized_workbooks(): void
    {
        $template = app(MasterDataEmployeeTemplate::class);
        $manager = app(MasterDataManager::class);

        foreach (['ar', 'en'] as $locale) {
            foreach (array_keys(MasterDataManager::RESOURCES) as $resource) {
                $path = tempnam(sys_get_temp_dir(), 'master-data-template-');
                $this->assertNotFalse($path);

                try {
                    $fields = $template->fields($this->actor, $resource, $locale);
                    $template->write($this->actor, $resource, $path, $locale);
                    $this->assertSame(0, $manager->inspectWorkbook($path, $resource));
                    $reader = new XLSXReader;
                    $reader->open($path);
                    $sheets = $reader->getSheetIterator();
                    $sheets->rewind();
                    $rows = $sheets->current()->getRowIterator();
                    $rows->rewind();
                    $this->assertCount(count($fields) + 1, $rows->current()->getCells());
                    $reader->close();

                    $zip = new ZipArchive;
                    $this->assertTrue($zip->open($path) === true);
                    $sheet = $this->document($zip, 'xl/worksheets/sheet1.xml');
                    $workbook = $this->document($zip, 'xl/workbook.xml');
                    $styleXml = (string) $zip->getFromName('xl/styles.xml');
                    $referenceSheetXml = (string) $zip->getFromName('xl/worksheets/sheet3.xml');
                    $this->assertNotFalse($zip->getFromName('xl/worksheets/sheet2.xml'));
                    $this->assertNotFalse($zip->getFromName('xl/worksheets/sheet3.xml'));
                    $zip->close();

                    $sheetXPath = new \DOMXPath($sheet);
                    $sheetView = $sheetXPath->query('//*[local-name()="sheetView"]')->item(0);
                    $this->assertInstanceOf(\DOMElement::class, $sheetView);
                    $this->assertSame($locale === 'ar' ? 'true' : 'false', $sheetView->getAttribute('rightToLeft'));
                    $this->assertSame('1', $sheetXPath->query('//*[local-name()="pane"]')->item(0)->getAttribute('ySplit'));
                    $this->assertSame(1, $sheetXPath->query('//*[local-name()="sheetData"]/*[local-name()="row"][@r="1"][@ht="38"]')->length);
                    $this->assertNotSame(
                        '',
                        $sheetXPath->query('//*[local-name()="sheetData"]/*[local-name()="row"][@r="1"]/*[local-name()="c"][@r="A1"]')->item(0)->getAttribute('s'),
                    );

                    $listFields = array_values(array_filter($fields, static fn (array $field): bool => $field['type'] === 'list'));
                    $validations = $sheetXPath->query('//*[local-name()="dataValidation"][@type="list"]');
                    $this->assertSame(count($listFields), $validations->length);
                    foreach ($listFields as $index => $field) {
                        $validation = $validations->item($index);
                        $this->assertSame('0', $validation->getAttribute('showDropDown'));
                        $this->assertMatchesRegularExpression(
                            '/^[A-Z]+2:[A-Z]+'.(config('master-data.max_rows') + 1).'$/',
                            $validation->getAttribute('sqref'),
                        );
                        $this->assertSame(
                            "'".__('master_data.references_sheet', [], $locale)."'!$".chr(65 + $index).'$2:$'.chr(65 + $index).'$'.(count($field['options']) + 1),
                            $this->definedNameFormula($workbook, 'MasterDataList'.$index),
                        );
                    }

                    $workbookXPath = new \DOMXPath($workbook);
                    $this->assertSame(3, $workbookXPath->query('//*[local-name()="sheets"]/*[local-name()="sheet"]')->length);
                    $this->assertSame(1, $workbookXPath->query('//*[local-name()="sheet"][@state="hidden"]')->length);
                    $sheetNames = [];
                    foreach ($workbookXPath->query('//*[local-name()="sheets"]/*[local-name()="sheet"]') as $workbookSheet) {
                        $sheetNames[] = $workbookSheet->getAttribute('name');
                    }
                    $this->assertSame([
                        __('master_data.template_sheet', [], $locale),
                        __('master_data.instructions_sheet', [], $locale),
                        __('master_data.references_sheet', [], $locale),
                    ], $sheetNames);
                    foreach ($fields as $field) {
                        if ($field['required'] === true) {
                            $this->assertStringContainsString('*', $field['label']);
                        }
                    }
                    if ($resource === 'taxes' || $resource === 'discounts') {
                        $this->assertStringContainsString('formatCode="0.0000"', $styleXml);
                    }
                    if ($resource === 'taxes') {
                        $this->assertStringContainsString('formatCode="yyyy-mm-dd"', $styleXml);
                    }
                    if ($resource === 'discounts') {
                        $this->assertStringContainsString('formatCode="yyyy-mm-dd hh:mm"', $styleXml);
                    }

                    if ($resource === 'categories') {
                        $parents = collect($fields)->firstWhere('key', 'parent_category');
                        $this->assertContains('Shared root — ROOT-1', $parents['options']);
                        $this->assertContains('Shared root — ROOT-2', $parents['options']);
                        $this->assertStringContainsString('Shared root — ROOT-1', $referenceSheetXml);
                        $this->assertStringContainsString('Shared root — ROOT-2', $referenceSheetXml);
                    }
                    if ($resource === 'discounts') {
                        $suppliers = collect($fields)->firstWhere('key', 'supplier');
                        $this->assertContains('Supplier One — SUP-1', $suppliers['options']);
                        $this->assertContains('Supplier One — SUP-2', $suppliers['options']);
                        $this->assertNotContains('Inactive Supplier — SUP-3', $suppliers['options']);
                        $this->assertStringContainsString('Supplier One — SUP-1', $referenceSheetXml);
                        $this->assertStringContainsString('Supplier One — SUP-2', $referenceSheetXml);
                    }
                } finally {
                    @unlink($path);
                }
            }
        }
    }

    #[Test]
    public function it_maps_a_valid_embedded_brand_image_to_its_data_row(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'master-data-image-');
        $imageResource = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($imageResource);
        $image = ob_get_clean();
        imagedestroy($imageResource);
        $this->assertIsString($image);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $zip->addFromString('xl/worksheets/_rels/sheet1.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rIdDrawing" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/></Relationships>');
        $zip->addFromString('xl/drawings/_rels/drawing1.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rIdImage" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/image1.png"/></Relationships>');
        $zip->addFromString('xl/drawings/drawing1.xml', '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><xdr:twoCellAnchor><xdr:from><xdr:col>1</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>1</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from><xdr:to><xdr:col>2</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>2</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to><xdr:pic><xdr:blipFill><a:blip r:embed="rIdImage"/></xdr:blipFill></xdr:pic></xdr:twoCellAnchor></xdr:wsDr>');
        $zip->addFromString('xl/media/image1.png', $image);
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

    #[Test]
    public function it_accepts_validation_formulas_and_rejects_formula_cells(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'master-data-formula-');

        try {
            $template = app(MasterDataEmployeeTemplate::class);
            $template->write($this->actor, 'brands', $path, 'en');
            $manager = app(MasterDataManager::class);
            $this->assertSame(0, $manager->inspectWorkbook($path, 'brands'));

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path) === true);
            $sheet = $this->document($zip, 'xl/worksheets/sheet1.xml');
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

            try {
                $manager->inspectWorkbook($path, 'brands');
                $this->fail('Formula cells must remain unsupported.');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function it_accepts_wps_mailto_links_only_on_supplier_email_cells(): void
    {
        $template = app(MasterDataEmployeeTemplate::class);
        $manager = app(MasterDataManager::class);

        foreach (array_keys(MasterDataManager::RESOURCES) as $resource) {
            $path = tempnam(sys_get_temp_dir(), 'master-data-wps-');
            $this->assertNotFalse($path);

            try {
                $template->write($this->actor, $resource, $path, 'ar');
                $this->addWpsHyperlink($path, 'E2', 'mailto:supplier@example.com');

                if ($resource === 'suppliers') {
                    $this->assertSame(0, $manager->inspectWorkbook($path, $resource));
                    $this->assertSame([], app(MasterDataEmbeddedImageExtractor::class)->extract($path, $resource));

                    continue;
                }

                try {
                    $manager->inspectWorkbook($path, $resource);
                    $this->fail('WPS mailto relationships must remain supplier-email specific.');
                } catch (HttpException $exception) {
                    $this->assertSame(422, $exception->getStatusCode());
                }
            } finally {
                @unlink($path);
            }
        }
    }

    #[Test]
    public function it_rejects_non_mailto_external_links_in_supplier_workbooks(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'master-data-external-link-');
        $this->assertNotFalse($path);

        try {
            app(MasterDataEmployeeTemplate::class)->write($this->actor, 'suppliers', $path, 'en');
            $this->addWpsHyperlink($path, 'E2', 'https://example.com/untrusted');

            try {
                app(MasterDataManager::class)->inspectWorkbook($path, 'suppliers');
                $this->fail('Non-mailto external relationships must remain unsupported.');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function it_preserves_blank_update_values_and_uses_create_defaults(): void
    {
        $manager = app(MasterDataManager::class);
        $importFields = new \ReflectionMethod($manager, 'importFields');
        $existingBrand = new Brand;
        $existingBrand->exists = true;
        $defaults = ['name' => '', 'icon' => null, 'is_active' => true];

        $updated = $importFields->invoke($manager, [
            'name' => 'Renamed brand',
            'icon' => null,
            'is_active' => '',
        ], $existingBrand, $defaults);
        $created = $importFields->invoke($manager, [
            'name' => 'New brand',
            'icon' => null,
            'is_active' => '',
        ], null, $defaults);

        $this->assertSame(['name' => 'Renamed brand'], $updated);
        $this->assertSame(['name' => 'New brand', 'icon' => null, 'is_active' => true], $created);

        $categoryAttributes = new \ReflectionMethod($manager, 'categoryAttributes');
        $newCategory = $categoryAttributes->invoke($manager, [
            'name' => 'New category',
            'inventory_costing.costing_method' => null,
        ], null);
        $existingCategory = new Category;
        $existingCategory->exists = true;
        $updatedCategory = $categoryAttributes->invoke($manager, [
            'name' => 'Existing category',
            'inventory_costing.costing_method' => null,
        ], $existingCategory);

        $this->assertSame('avco', $newCategory['inventory_costing']['costing_method']);
        $this->assertArrayNotHasKey('inventory_costing', $updatedCategory);
    }

    #[Test]
    public function it_normalizes_employee_headers_without_removing_form_label_parentheses(): void
    {
        $manager = app(MasterDataManager::class);
        $canonicalHeader = new \ReflectionMethod($manager, 'canonicalHeader');

        $this->assertSame('payment_terms_days', $canonicalHeader->invoke($manager, 'suppliers', 'Payment terms (days) *'));
        $this->assertSame('name', $canonicalHeader->invoke($manager, 'suppliers', 'Supplier name *'));
        $this->assertSame('is_active', $canonicalHeader->invoke($manager, 'categories', 'Active category (Optional)'));
        $this->assertSame('supplier_code', $canonicalHeader->invoke($manager, 'discounts', 'Supplier restriction (Optional)'));
        $this->assertSame(
            'inventory_costing.costing_method',
            $canonicalHeader->invoke($manager, 'categories', 'Costing method (Conditional)'),
        );
    }

    #[Test]
    public function it_normalizes_canonical_and_localized_values_for_every_resource(): void
    {
        $manager = app(MasterDataManager::class);
        $normalize = new \ReflectionMethod($manager, 'normalizeEmployeeValues');

        foreach (['ar', 'en'] as $locale) {
            foreach (array_keys(MasterDataManager::RESOURCES) as $resource) {
                $operation = new MasterDataOperation([
                    'resource' => $resource,
                    'locale' => $locale,
                ]);
                $canonical = ['is_active' => 'true'];
                $localized = [
                    'is_active' => __('master_data.employee_options.status.active', [], $locale),
                ];
                $expected = ['is_active' => true];
                if ($resource === 'categories') {
                    $canonical['inventory_costing.costing_method'] = 'avco';
                    $localized['inventory_costing.costing_method'] = __(CategoryCostingManager::METHODS['avco'], [], $locale);
                    $expected['inventory_costing.costing_method'] = 'avco';
                } elseif ($resource === 'taxes') {
                    $canonical += [
                        'type' => 'percentage',
                        'usage' => 'purchases',
                        'price_inclusion' => 'excluded',
                        'purchase_treatment' => 'recoverable',
                    ];
                    $localized += [
                        'type' => __('master_data.employee_options.type.percentage', [], $locale),
                        'usage' => __('master_data.employee_options.usage.purchases', [], $locale),
                        'price_inclusion' => __('master_data.employee_options.price_inclusion.excluded', [], $locale),
                        'purchase_treatment' => __('master_data.employee_options.purchase_treatment.recoverable', [], $locale),
                    ];
                    $expected += array_intersect_key($canonical, array_flip(['type', 'usage', 'price_inclusion', 'purchase_treatment']));
                } elseif ($resource === 'discounts') {
                    $canonical += [
                        'type' => 'fixed',
                        'usage' => 'both',
                        'scope' => 'order',
                        'is_stackable' => 'false',
                    ];
                    $localized += [
                        'type' => __('master_data.employee_options.type.fixed', [], $locale),
                        'usage' => __('master_data.employee_options.usage.both', [], $locale),
                        'scope' => __('master_data.employee_options.scope.order', [], $locale),
                        'is_stackable' => __('master_data.employee_options.boolean.no', [], $locale),
                    ];
                    $expected += array_intersect_key($canonical, array_flip(['type', 'usage', 'scope']));
                    $expected['is_stackable'] = false;
                }

                $this->assertSame($expected, $normalize->invoke($manager, $operation, $canonical));
                $this->assertSame($expected, $normalize->invoke($manager, $operation, $localized));
            }
        }
    }

    private function document(ZipArchive $zip, string $part): \DOMDocument
    {
        $document = new \DOMDocument;
        $this->assertTrue($document->loadXML((string) $zip->getFromName($part)));

        return $document;
    }

    private function addWpsHyperlink(string $path, string $cellReference, string $target): void
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);

        try {
            $sheet = $this->document($zip, 'xl/worksheets/sheet1.xml');
            $namespace = (string) $sheet->documentElement?->namespaceURI;
            $hyperlinks = $sheet->createElementNS($namespace, 'hyperlinks');
            $hyperlink = $sheet->createElementNS($namespace, 'hyperlink');
            $hyperlink->setAttribute('ref', $cellReference);
            $hyperlink->setAttributeNS(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                'r:id',
                'rIdWpsMailto',
            );
            $hyperlinks->appendChild($hyperlink);
            $sheet->documentElement?->appendChild($hyperlinks);
            $zip->addFromString('xl/worksheets/sheet1.xml', (string) $sheet->saveXML());

            $relationships = new \DOMDocument;
            $relationships->loadXML('<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>');
            $relationship = $relationships->createElementNS(
                'http://schemas.openxmlformats.org/package/2006/relationships',
                'Relationship',
            );
            $relationship->setAttribute('Id', 'rIdWpsMailto');
            $relationship->setAttribute('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink');
            $relationship->setAttribute('Target', $target);
            $relationship->setAttribute('TargetMode', 'External');
            $relationships->documentElement?->appendChild($relationship);
            $zip->addFromString(
                'xl/worksheets/_rels/sheet1.xml.rels',
                (string) $relationships->saveXML(),
            );

            $zip->addFromString(
                'docProps/custom.xml',
                '<?xml version="1.0"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/custom-properties"><property name="KSOProductBuildVer"/></Properties>',
            );
        } finally {
            $zip->close();
        }
    }

    private function definedNameFormula(\DOMDocument $workbook, string $name): string
    {
        $xpath = new \DOMXPath($workbook);
        $node = $xpath->query('//*[local-name()="definedName"][@name="'.$name.'"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $node);

        return $node->textContent;
    }
}

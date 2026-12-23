<?php

namespace Tests\Feature;

use App\Modules\AccessManagement\Database\Seeders\AccessManagementSeeder;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\Module;
use App\Modules\AccessManagement\Models\Permission;
use App\Modules\AccessManagement\Models\Role;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\LocationContext;
use App\Modules\AccessManagement\Services\ModuleRegistry;
use App\Modules\AccessManagement\Services\PermissionGroups;
use App\Modules\Discounts\Models\Discount;
use App\Modules\Inventory\Models\SizeAllocationItem;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\InventoryCosting\Models\FifoLayer;
use App\Modules\InventoryCosting\Models\InventoryCostState;
use App\Modules\InventoryCosting\Models\InventoryStandardCost;
use App\Modules\InventoryCosting\Models\InventoryValuationSetting;
use App\Modules\InventoryCosting\Services\CategoryCostingManager;
use App\Modules\Products\Enums\ProductStatus;
use App\Modules\Products\Filament\Resources\Categories\Pages\CreateCategory;
use App\Modules\Products\Filament\Resources\Categories\Pages\EditCategory;
use App\Modules\Products\Filament\Resources\Categories\RelationManagers\ProductsRelationManager;
use App\Modules\Products\Filament\Resources\Products\Pages\CreateProduct;
use App\Modules\Products\Filament\Resources\Products\Pages\EditProduct;
use App\Modules\Products\Filament\Resources\Products\Pages\ListProducts;
use App\Modules\Products\Filament\Resources\Products\Pages\ViewProduct;
use App\Modules\Products\Filament\Resources\Products\ProductResource;
use App\Modules\Products\Filament\Resources\Products\RelationManagers\ImagesRelationManager;
use App\Modules\Products\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Modules\Products\Models\Brand;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductImage;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Models\Size;
use App\Modules\Products\Services\CommercialMedia;
use App\Modules\Products\Services\ProductAssignmentManager;
use App\Modules\Products\Services\ProductCatalogManager;
use App\Modules\Products\Services\ProductImageManager;
use App\Modules\Products\Services\ProductLifecycleManager;
use App\Modules\Products\Services\ProductPermissions;
use App\Modules\Products\Services\ProductReferenceChecker;
use App\Modules\Products\Services\ProductsAccess;
use App\Modules\Products\Services\ProductVariantManager;
use App\Modules\Products\Services\UnallocatedVariantService;
use App\Modules\Purchasing\Models\PurchaseOrderItem;
use App\Modules\Purchasing\Models\VendorBillItem;
use App\Modules\Sales\Models\SalesDelivery;
use App\Modules\Sales\Models\SalesDeliveryItem;
use App\Modules\Sales\Models\SalesInvoiceItem;
use App\Modules\Sales\Models\SalesOrderItem;
use App\Modules\Sales\Models\SalesReturnItem;
use App\Modules\Sales\Services\SalesOrderConfirmationService;
use App\Modules\Sales\Services\SalesOrderService;
use App\Modules\StockTransfer\Models\StockTransferItem;
use App\Modules\Taxes\Models\Tax;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class ProductsManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessManagementSeeder::class);
        Module::where('code', 'products')->update(['is_active' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function admin(): User
    {
        $user = $this->provisionTestSuperAdmin();
        $user->forceFill(['must_change_password' => false])->save();
        $this->actingAs($user);
        app(LocationContext::class)->setFor($user, null);

        return $user;
    }

    private function scoped(array $permissions): array
    {
        $location = Location::create(['name' => 'Branch', 'type' => 'branch', 'is_active' => true]);
        $user = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        $user->locations()->attach($location);
        app(LocationContext::class)->setFor($user, $location->id);
        $role = Role::create(['name' => 'catalog-manager', 'guard_name' => 'web', 'location_id' => $location->id]);
        $role->givePermissionTo($permissions);
        $user->assignRole($role);
        $this->actingAs($user);

        return [$user, $location, $role];
    }

    private function stockBalance(ProductVariant $variant, string $onHand, string $reserved, string $available): StockBalance
    {
        $location = Location::create(['name' => 'Lifecycle test '.Str::uuid(), 'type' => 'warehouse', 'is_active' => true]);

        return StockBalance::create([
            'variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity_on_hand' => $onHand,
            'quantity_reserved' => $reserved,
            'quantity_available' => $available,
        ]);
    }

    private function reject(callable $operation, string $exception = ValidationException::class): void
    {
        try {
            $operation();
        } catch (\Throwable $error) {
            $this->assertInstanceOf($exception, $error);

            return;
        }
        $this->fail('The forbidden mutation was accepted.');
    }

    private function upload(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('product.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
    }

    private function dependencyMigrations(array $modules): void
    {
        $paths = [];
        foreach ($modules as $module) {
            $paths = [...$paths, ...glob(app_path('Modules/'.$module.'/Database/Migrations/*.php'))];
        }
        sort($paths);
        // Sort by migration filename across the swapped Taxes/Discounts directories.
        usort($paths, fn (string $a, string $b): int => basename($a) <=> basename($b));
        foreach ($paths as $path) {
            if (DB::table('migrations')->where('migration', basename($path, '.php'))->exists()) {
                continue;
            }
            (require $path)->up();
        }
    }

    public function test_permissions_are_registered_grouped_and_synchronized_without_resetting_settings(): void
    {
        $actor = $this->admin();
        $historical = Permission::create(['name' => 'legacy.catalog_export', 'guard_name' => 'web']);
        app(ModuleRegistry::class)->register();
        app(ModuleRegistry::class)->register();
        $this->assertTrue(Module::where('code', 'products')->firstOrFail()->is_active);
        $this->assertEqualsCanonicalizing(ProductPermissions::all(), Module::where('code', 'products')->firstOrFail()->permissions->pluck('name')->all());
        $super = Role::where('name', 'super_admin')->whereNull('location_id')->firstOrFail();
        $this->assertTrue($super->permissions()->whereKey($historical)->exists());
        $this->assertSame(count(ProductPermissions::all()), $super->permissions()->whereIn('name', ProductPermissions::all())->count());
        $this->assertArrayHasKey('Products', app(PermissionGroups::class)->options($actor));
    }

    public function test_product_form_keeps_identifiers_and_prices_in_the_variant_form(): void
    {
        $this->admin();
        $component = Livewire::test(CreateProduct::class)->assertDontSee('Inventory costing');
        foreach (['default_sku', 'sku', 'barcode', 'sale_price', 'cost_price', 'simple_variant.sku', 'simple_variant.barcode', 'simple_variant.sale_price', 'simple_variant.cost_price'] as $field) {
            $component->assertFormFieldDoesNotExist($field);
        }
        $component->fillForm([
            'name' => 'Wizard product',
            'description' => '<p>A <strong>formatted</strong> description.</p>',
        ])->call('create')->assertHasNoFormErrors();
        $product = Product::where('name', 'Wizard product')->firstOrFail();
        $this->assertSame(ProductStatus::Draft, $product->status);
        $this->assertFalse($product->is_active);
        $this->assertSame(0, $product->variants()->count());
        $this->assertStringContainsString('<strong>formatted</strong>', $product->description);

        $variants = Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class]);
        $variants->set('variantEditorData.sale_price', '125.5000')
            ->set('variantEditorData.cost_price', '80.2500')
            ->call('saveVariantEditor')->assertHasNoErrors();
        $variant = $product->variants()->firstOrFail();
        $this->assertMatchesRegularExpression('/^[A-Z0-9]+(?:-[A-Z0-9]+)*$/', $variant->sku);
        $this->assertMatchesRegularExpression('/^20[0-9]{11}$/', $variant->barcode);
        $originalSku = $variant->sku;
        $originalBarcode = $variant->barcode;
        $this->assertSame('125.5000', $variant->sale_price);
        $this->assertSame('80.2500', $variant->cost_price);

        $edit = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);
        foreach (['default_sku', 'sku', 'barcode', 'sale_price', 'cost_price', 'simple_variant.sku', 'simple_variant.barcode', 'simple_variant.sale_price', 'simple_variant.cost_price'] as $field) {
            $edit->assertFormFieldDoesNotExist($field);
        }
        $this->assertNull($edit->get('data.simple_variant'));
        $edit->fillForm(['name' => 'Updated product'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Updated product', $product->fresh()->name);
        $this->assertSame('125.5000', $variant->fresh()->sale_price);
        $this->assertSame('80.2500', $variant->fresh()->cost_price);

        $variantRowKey = array_key_first($variants->get('variantEditorData.variants'));
        $variants->set('variantEditorData.variants.'.$variantRowKey.'.sale_price', '130.0000')
            ->set('variantEditorData.variants.'.$variantRowKey.'.cost_price', '85.0000')
            ->call('saveVariantEditor')->assertHasNoErrors();
        $this->assertSame($originalSku, $variant->fresh()->sku);
        $this->assertSame($originalBarcode, $variant->fresh()->barcode);
        $this->assertSame('130.0000', $variant->fresh()->sale_price);
        $this->assertSame('85.0000', $variant->fresh()->cost_price);
    }

    public function test_product_creation_builds_independent_color_size_combinations_before_parent_exists(): void
    {
        $this->admin();
        $colors = Color::factory()->count(3)->create(['is_active' => true]);
        $sizes = Size::factory()->count(4)->create(['is_active' => true]);
        $component = Livewire::test(CreateProduct::class)
            ->fillForm(['color_ids' => [$colors[0]->id]]);

        $this->assertEmpty($component->get('data.size_ids'));
        $this->assertCount(1, $component->get('data.variants'));
        $this->assertNull(array_values($component->get('data.variants'))[0]['size_id']);
        $component->fillForm(['color_ids' => $colors->modelKeys()]);
        $this->assertCount(3, $component->get('data.variants'));
        $component->fillForm(['size_ids' => $sizes->take(2)->modelKeys()]);
        $this->assertCount(6, $component->get('data.variants'));

        $variants = $component->get('data.variants');
        $editedKey = collect($variants)->search(fn (array $variant): bool => $variant['color_id'] == $colors[0]->id && $variant['size_id'] == $sizes[0]->id);
        $this->assertNotFalse($editedKey);
        $component->set('data.variants.'.$editedKey.'.sale_price', '17.0000')
            ->fillForm(['size_ids' => $sizes->modelKeys()]);
        $variants = $component->get('data.variants');
        $this->assertCount(12, $variants);
        $this->assertSame(12, collect($variants)->map(fn (array $variant): string => $variant['color_id'].':'.$variant['size_id'])->unique()->count());
        $preservedVariant = collect($variants)->first(fn (array $variant): bool => $variant['color_id'] == $colors[0]->id && $variant['size_id'] == $sizes[0]->id);
        $this->assertSame('17.0000', $preservedVariant['sale_price']);
        $submissionVariants = array_values($variants);
        foreach ($submissionVariants as $index => $variant) {
            $submissionVariants[$index]['sale_price'] = number_format(10 + $index, 4, '.', '');
            $submissionVariants[$index]['cost_price'] = '5.0000';
            $submissionVariants[$index]['is_active'] = true;
        }
        $component->fillForm(['name' => 'Matrix product', 'color_ids' => $colors->modelKeys(), 'size_ids' => $sizes->modelKeys(), 'variants' => $submissionVariants])
            ->call('create')->assertHasNoFormErrors();

        $product = Product::query()->where('name', 'Matrix product')->firstOrFail();
        $this->assertSame(12, $product->variants()->count());
        $this->assertSame(array_map(fn (int $price): string => number_format($price, 4, '.', ''), range(10, 21)), $product->variants()->orderBy('sale_price')->pluck('sale_price')->all());
        $this->assertSame(12, $product->variants()->distinct()->count('sku'));
        $this->assertSame(12, $product->variants()->distinct()->count('barcode'));
    }

    public function test_variant_creation_supports_size_only_combinations(): void
    {
        $this->admin();
        $sizes = Size::factory()->count(2)->create(['is_active' => true]);
        $component = Livewire::test(CreateProduct::class)
            ->fillForm(['size_ids' => $sizes->modelKeys()]);

        $this->assertEmpty($component->get('data.color_ids'));
        $variants = $component->get('data.variants');
        $this->assertCount(2, $variants);
        $this->assertSame([null, null], collect($variants)->pluck('color_id')->all());
        $this->assertEqualsCanonicalizing($sizes->modelKeys(), collect($variants)->pluck('size_id')->all());
    }

    public function test_variant_editor_creates_selected_combinations_and_preserves_saved_identities(): void
    {
        $this->admin();
        $product = Product::factory()->create();
        $color = Color::factory()->create(['is_active' => true]);
        $sizes = Size::factory()->count(2)->create(['is_active' => true]);
        $component = Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->set('variantEditorData.color_ids', [$color->id])
            ->set('variantEditorData.size_ids', $sizes->modelKeys());
        $rows = $component->get('variantEditorData.variants');
        foreach (array_values($rows) as $index => $row) {
            $rowKey = array_keys($rows)[$index];
            $component->set('variantEditorData.variants.'.$rowKey.'.sale_price', $index === 0 ? '20.0000' : '25.0000')
                ->set('variantEditorData.variants.'.$rowKey.'.cost_price', $index === 0 ? '7.0000' : '8.0000');
        }
        $component->call('saveVariantEditor')->assertHasNoErrors();
        $created = $product->variants()->orderBy('size_id')->get();
        $this->assertSame(['20.0000', '25.0000'], $created->pluck('sale_price')->all());
        $identities = $created->map->only(['id', 'sku', 'barcode'])->all();

        Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->call('saveVariantEditor')->assertHasNoErrors();
        $this->assertSame(2, $product->variants()->count());
        $this->assertSame($identities, $product->variants()->orderBy('size_id')->get()->map->only(['id', 'sku', 'barcode'])->all());
    }

    public function test_edit_variant_matrix_preserves_existing_rows_and_adds_only_new_dimension_combinations(): void
    {
        Storage::fake('public');
        $actor = $this->admin();
        $product = Product::factory()->create(['status' => 'active', 'is_active' => true]);
        $colors = Color::factory()->count(2)->create(['is_active' => true]);
        $sizes = Size::factory()->count(3)->create(['is_active' => true]);
        $existing = collect([
            [$colors[0], $sizes[0]],
            [$colors[0], $sizes[1]],
            [$colors[1], $sizes[0]],
        ])->map(fn (array $combination, int $index): ProductVariant => ProductVariant::factory()->create([
            'product_id' => $product->id,
            'color_id' => $combination[0]->id,
            'size_id' => $combination[1]->id,
            'sale_price' => number_format(10 + $index, 4, '.', ''),
            'cost_price' => number_format(5 + $index, 4, '.', ''),
        ]));
        $identities = $existing->map->only(['id', 'sku', 'barcode', 'color_id', 'size_id'])->all();
        $stock = $this->stockBalance($existing[0], '5.0000', '1.0000', '4.0000');
        $image = app(ProductImageManager::class)->saveForColor($actor, $product, [
            'color_id' => $colors[0]->id,
            'upload' => $this->upload(),
        ]);

        $component = Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class]);
        $this->assertCount(3, $component->get('variantEditorData.variants'));
        $this->assertNotContains(
            [$colors[1]->id, $sizes[1]->id],
            collect($component->get('variantEditorData.variants'))->map(fn (array $row): array => [$row['color_id'], $row['size_id']])->all(),
        );
        $component->set('variantEditorData.size_ids', $sizes->modelKeys());
        $rows = $component->get('variantEditorData.variants');
        $this->assertCount(5, $rows);
        $this->assertNotContains(
            [$colors[1]->id, $sizes[1]->id],
            collect($rows)->map(fn (array $row): array => [$row['color_id'], $row['size_id']])->all(),
        );

        $firstRowKey = collect($rows)->search(fn (array $row): bool => (int) $row['variant_id'] === (int) $existing[0]->id);
        $component->set('variantEditorData.variants.'.$firstRowKey.'.sale_price', '17.0000')
            ->set('variantEditorData.variants.'.$firstRowKey.'.cost_price', '8.0000')
            ->set('variantEditorData.variants.'.$firstRowKey.'.is_active', false)
            ->call('saveVariantEditor')
            ->assertHasNoErrors();

        $this->assertSame($identities, $product->variants()->whereKey($existing->modelKeys())->orderBy('id')->get()->map->only(['id', 'sku', 'barcode', 'color_id', 'size_id'])->all());
        $this->assertSame('17.0000', $existing[0]->fresh()->sale_price);
        $this->assertSame('8.0000', $existing[0]->fresh()->cost_price);
        $this->assertFalse($existing[0]->fresh()->is_active);
        $this->assertSame('4.0000', $stock->fresh()->quantity_available);
        $this->assertSame(5, $product->variants()->whereNull('unallocated_product_id')->count());
        $this->assertDatabaseMissing('product_variants', ['product_id' => $product->id, 'color_id' => $colors[1]->id, 'size_id' => $sizes[1]->id]);
        $newSharedImageVariant = $product->variants()->where('color_id', $colors[0]->id)->where('size_id', $sizes[2]->id)->sole();
        $this->assertDatabaseHas('product_images', ['product_variant_id' => $newSharedImageVariant->id, 'path' => $image->path]);
    }

    public function test_removing_unused_colors_and_sizes_deletes_their_variants_on_save(): void
    {
        $this->admin();
        $product = Product::factory()->create(['status' => 'active', 'is_active' => true]);
        $colors = Color::factory()->count(2)->create(['is_active' => true]);
        $sizes = Size::factory()->count(2)->create(['is_active' => true]);
        $variants = collect([
            [$colors[0], $sizes[0]],
            [$colors[0], $sizes[1]],
            [$colors[1], $sizes[0]],
        ])->map(fn (array $combination): ProductVariant => ProductVariant::factory()->create([
            'product_id' => $product->id,
            'color_id' => $combination[0]->id,
            'size_id' => $combination[1]->id,
        ]));

        Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->set('variantEditorData.color_ids', [$colors[0]->id])
            ->set('variantEditorData.size_ids', [$sizes[0]->id])
            ->call('saveVariantEditor')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('product_variants', ['id' => $variants[0]->id]);
        $this->assertDatabaseMissing('product_variants', ['id' => $variants[1]->id]);
        $this->assertDatabaseMissing('product_variants', ['id' => $variants[2]->id]);
    }

    public function test_removing_a_color_is_blocked_when_its_variant_has_a_stock_balance(): void
    {
        $this->admin();
        $product = Product::factory()->create(['status' => 'active', 'is_active' => true]);
        $colors = Color::factory()->count(2)->create(['is_active' => true]);
        $size = Size::factory()->create(['is_active' => true]);
        $variants = $colors->map(fn (Color $color): ProductVariant => ProductVariant::factory()->create([
            'product_id' => $product->id,
            'color_id' => $color->id,
            'size_id' => $size->id,
        ]));
        $this->stockBalance($variants[1], '5.0000', '0.0000', '5.0000');

        Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->set('variantEditorData.color_ids', [$colors[0]->id])
            ->call('saveVariantEditor')
            ->assertHasErrors(['variantEditorData.color_ids']);

        $this->assertDatabaseHas('product_variants', ['id' => $variants[0]->id]);
        $this->assertDatabaseHas('product_variants', ['id' => $variants[1]->id]);
    }

    public function test_inline_price_mutations_require_variant_and_price_permissions_and_roll_back_product_changes(): void
    {
        [$actor] = $this->scoped(['products.view', 'products.update', 'products.variants.update']);
        $product = Product::factory()->create(['name' => 'Original']);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'size_id' => null, 'color_id' => null, 'cost_price' => '987.4321']);
        $component = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);
        $this->assertNull($component->get('data.simple_variant.cost_price'));
        Livewire::test(ViewProduct::class, ['record' => $product->getRouteKey()])->assertDontSee('987.4321');
        $this->reject(fn () => app(ProductCatalogManager::class)->save($actor, Product::class, ['name' => 'Forged', 'simple_variant' => ['sale_price' => '999.0000']], $product), HttpException::class);
        $this->assertSame('Original', $product->fresh()->name);
        $this->assertSame('987.4321', $variant->fresh()->cost_price);
    }

    public function test_category_form_saves_existing_costing_relationship_and_notes(): void
    {
        $this->admin();
        $this->dependencyMigrations(['Inventory', 'InventoryCosting']);
        Module::where('code', 'inventory_costing')->update(['is_active' => true]);
        Livewire::test(CreateCategory::class)->fillForm([
            'name' => 'Costed category', 'inventory_costing' => ['costing_method' => 'fifo', 'note' => 'FIFO category'],
        ])->call('create')->assertHasNoFormErrors();
        $category = Category::where('name', 'Costed category')->firstOrFail();
        $this->assertSame('fifo', $category->inventoryValuationSetting->costing_method);
        Livewire::test(EditCategory::class, ['record' => $category->getRouteKey()])->assertFormSet(['inventory_costing.costing_method' => 'fifo'])->fillForm(['inventory_costing.note' => 'Updated note'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Updated note', $category->inventoryValuationSetting()->firstOrFail()->note);
        $this->assertSame(1, $category->inventoryValuationSetting()->count());
    }

    public function test_category_costing_is_locked_after_stock_references_but_notes_remain_editable(): void
    {
        $actor = $this->admin();
        $this->dependencyMigrations(['Inventory', 'InventoryCosting']);
        Module::where('code', 'inventory_costing')->update(['is_active' => true]);
        $category = Category::factory()->create();
        $manager = app(CategoryCostingManager::class);
        $manager->save($actor, $category, ['costing_method' => 'avco']);
        $variant = ProductVariant::factory()->create(['product_id' => Product::factory()->create(['category_id' => $category->id])->id]);
        $location = Location::create(['name' => 'Costing warehouse', 'type' => 'warehouse', 'is_active' => true]);
        StockBalance::create(['variant_id' => $variant->id, 'location_id' => $location->id, 'quantity_on_hand' => 0, 'quantity_available' => 0]);
        $this->reject(fn () => $manager->save($actor, $category, ['costing_method' => 'fifo']));
        $this->assertSame('avco', $category->inventoryValuationSetting()->firstOrFail()->costing_method);
        $manager->save($actor, $category, ['costing_method' => 'avco', 'note' => 'Reviewed']);
        $this->assertSame('Reviewed', $category->inventoryValuationSetting()->firstOrFail()->note);
    }

    public function test_costing_mutations_enforce_permissions_module_activation_and_location_membership(): void
    {
        $this->dependencyMigrations(['Inventory', 'InventoryCosting']);
        Module::where('code', 'inventory_costing')->update(['is_active' => true]);
        [$actor, $location, $role] = $this->scoped(['products.categories.view', 'products.categories.update', 'products.categories.view_costing']);
        $category = Category::factory()->create();
        $manager = app(CategoryCostingManager::class);
        $this->reject(fn () => $manager->save($actor, $category, ['costing_method' => 'fifo']), HttpException::class);
        $role->givePermissionTo('products.categories.update_costing');
        $actor->unsetRelation('roles')->unsetRelation('permissions');
        $manager->save($actor, $category, ['costing_method' => 'fifo']);
        Module::where('code', 'inventory_costing')->update(['is_active' => false]);
        $this->reject(fn () => $manager->save($actor, $category, ['costing_method' => 'avco']), HttpException::class);
        Module::where('code', 'inventory_costing')->update(['is_active' => true]);
        setPermissionsTeamId(Location::create(['name' => 'Other branch', 'type' => 'branch', 'is_active' => true])->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');
        $this->reject(fn () => $manager->save($actor, $category, ['costing_method' => 'avco']), HttpException::class);
        $this->assertSame('fifo', $category->inventoryValuationSetting()->firstOrFail()->costing_method);
    }

    public function test_product_tabs_use_arabic_labels_and_keep_costing_configuration_on_categories(): void
    {
        $this->admin();
        app()->setLocale('ar');
        Livewire::test(CreateProduct::class)->assertSee(__('Product Information'))->assertDontSee('البيع والأسعار')->assertSee('الوصف')->assertDontSee('Inventory costing')->assertDontSee('تقييم وتكلفة المخزون');
    }

    public function test_category_products_relation_only_lists_products_assigned_to_that_category(): void
    {
        $this->admin();
        $category = Category::factory()->create();
        $assigned = Product::factory()->create(['category_id' => $category->id]);
        $other = Product::factory()->create(['category_id' => Category::factory()->create()->id]);
        Livewire::test(ProductsRelationManager::class, [
            'ownerRecord' => $category,
            'pageClass' => EditCategory::class,
        ])->assertCanSeeTableRecords([$assigned])->assertCanNotSeeTableRecords([$other]);
    }

    public function test_rich_description_is_sanitized_without_losing_supported_formatting(): void
    {
        $product = app(ProductCatalogManager::class)->save($this->admin(), Product::class, ['name' => 'Safe content', 'description' => '<p><strong>Safe</strong></p><script>alert(1)</script><a href="javascript:alert(2)">Link</a>']);
        $this->assertStringContainsString('<strong>Safe</strong>', $product->description);
        $this->assertStringNotContainsString('<script', $product->description);
        $this->assertStringNotContainsString('javascript:', $product->description);
    }

    public function test_new_products_are_draft_and_activation_requires_a_variant(): void
    {
        $actor = $this->admin();
        $manager = app(ProductCatalogManager::class);
        $product = $manager->save($actor, Product::class, ['name' => ' Shirt ']);
        $this->assertSame('Shirt', $product->name);
        $this->assertSame(ProductStatus::Draft, $product->status);
        $this->assertFalse($product->is_active);
        $this->reject(fn () => $manager->save($actor, Product::class, ['name' => 'Wrong', 'status' => 'active', 'is_active' => true]));
        $this->reject(fn () => $manager->save($actor, Product::class, ['name' => 'Shirt', 'status' => 'active', 'is_active' => true], $product));
        app(ProductVariantManager::class)->save($actor, $product, ['sku' => 'SIMPLE']);
        $product = $manager->save($actor, Product::class, ['name' => 'Shirt', 'status' => 'active', 'is_active' => true], $product);
        $this->assertTrue($product->is_active);
        $this->reject(fn () => app(ProductVariantManager::class)->save($actor, $product, ['sku' => 'SIMPLE', 'is_active' => false], $product->variants->first()));
        $manager->save($actor, Product::class, ['name' => 'Shirt', 'status' => 'archived', 'is_active' => true], $product);
        $this->assertFalse($product->fresh()->is_active);
    }

    public function test_product_form_saves_selected_status_on_creation_and_editing(): void
    {
        $actor = $this->admin();
        foreach (['draft' => ProductStatus::Draft, 'active' => ProductStatus::Active] as $status => $expected) {
            Livewire::test(CreateProduct::class)->assertFormFieldIsEnabled('status')
                ->fillForm(['name' => 'Status '.$status, 'status' => $status])
                ->call('create')->assertHasNoFormErrors();
            $product = Product::where('name', 'Status '.$status)->firstOrFail();
            $this->assertSame($expected, $product->status);
            $this->assertFalse($product->is_active);
        }
        $product = Product::where('name', 'Status draft')->firstOrFail();
        ProductVariant::factory()->create(['product_id' => $product->id]);
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->assertFormFieldIsEnabled('status')
            ->fillForm(['status' => 'active', 'is_active' => true])->call('save')->assertHasNoFormErrors();
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);
        $this->assertTrue($product->fresh()->is_active);
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['status' => 'active'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);
        app(ProductLifecycleManager::class)->archiveProduct($actor, $product);
        $this->assertSame(ProductStatus::Archived, $product->fresh()->status);
        $this->assertFalse($product->fresh()->is_active);
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertFormFieldIsDisabled('status');
    }

    public static function dimensions(): array
    {
        return ['both null' => [false, false], 'size only' => [true, false], 'color only' => [false, true], 'both' => [true, true]];
    }

    #[DataProvider('dimensions')]
    public function test_duplicate_variant_combinations_are_rejected_including_nulls(bool $size, bool $color): void
    {
        $actor = $this->admin();
        $product = Product::factory()->create();
        $data = ['size_id' => $size ? Size::factory()->create()->id : null, 'color_id' => $color ? Color::factory()->create()->id : null];
        $manager = app(ProductVariantManager::class);
        $manager->save($actor, $product, ['sku' => 'FIRST', ...$data]);
        $this->reject(fn () => $manager->save($actor, $product, ['sku' => 'SECOND', ...$data]));
        $this->assertSame(1, $product->variants()->count());
    }

    public function test_variable_variants_are_distinct_and_cannot_mix_with_a_base_variant(): void
    {
        $actor = $this->admin();
        $product = Product::factory()->create();
        $manager = app(ProductVariantManager::class);
        $size = Size::factory()->create();
        $other = Size::factory()->create();
        $manager->save($actor, $product, ['sku' => 'A', 'size_id' => $size->id]);
        $manager->save($actor, $product, ['sku' => 'B', 'size_id' => $other->id]);
        $this->reject(fn () => $manager->save($actor, $product, ['sku' => 'BASE']));
        $this->assertSame(2, $product->variants()->count());
    }

    public function test_identifiers_and_prices_are_validated_without_destroying_barcode_zeroes(): void
    {
        $actor = $this->admin();
        $product = Product::factory()->create();
        $manager = app(ProductVariantManager::class);
        $variant = $manager->save($actor, $product, ['sku' => '  SKU-1  ', 'barcode' => '001234', 'sale_price' => '12.3456', 'cost_price' => '5.1234']);
        $this->assertSame('SKU-1', $variant->sku);
        $this->assertSame('001234', $variant->barcode);
        $this->assertSame('12.3456', $variant->sale_price);
        $manager->save($actor, $product, ['sku' => 'SKU-1', 'barcode' => ''], $variant);
        $this->assertNull($variant->fresh()->barcode);
        foreach (['-1', '1.12345', '100000000000000'] as $price) {
            $this->reject(fn () => $manager->save($actor, $product, ['sku' => 'SKU-1', 'sale_price' => $price], $variant));
        }
        $other = Product::factory()->create();
        $this->reject(fn () => $manager->save($actor, $other, ['sku' => 'SKU-1']));
        $manager->save($actor, $product, ['sku' => 'SKU-1', 'barcode' => '001234'], $variant);
        $this->reject(fn () => $manager->save($actor, $other, ['sku' => 'OTHER', 'barcode' => '001234']));
    }

    public function test_variant_model_generates_unique_identifiers_on_creation_and_preserves_them_on_update(): void
    {
        $first = ProductVariant::factory()->create(['sku' => null, 'barcode' => null]);
        $second = ProductVariant::factory()->create(['sku' => null, 'barcode' => null]);
        $this->assertNotSame($first->sku, $second->sku);
        $this->assertNotSame($first->barcode, $second->barcode);
        foreach ([$first, $second] as $variant) {
            $this->assertMatchesRegularExpression('/^[A-Z0-9]+(?:-[A-Z0-9]+)*$/', $variant->sku);
            $this->assertMatchesRegularExpression('/^20[0-9]{11}$/', $variant->barcode);
            $sum = 0;
            for ($index = 0; $index < 13; $index++) {
                $sum += (int) $variant->barcode[$index] * ($index % 2 === 0 ? 1 : 3);
            }
            $this->assertSame(0, $sum % 10);
        }
        $sku = $first->sku;
        $barcode = $first->barcode;
        $first->update(['sale_price' => '19.5000']);
        $this->assertSame($sku, $first->fresh()->sku);
        $this->assertSame($barcode, $first->fresh()->barcode);
    }

    public function test_prices_and_reference_cost_require_separate_permissions_in_services_and_policies(): void
    {
        [$actor] = $this->scoped(['products.view', 'products.variants.create', 'products.variants.update']);
        $product = Product::factory()->create();
        $manager = app(ProductVariantManager::class);
        $variant = $manager->save($actor, $product, ['sku' => 'ALLOWED']);
        $this->reject(fn () => $manager->save($actor, $product, ['sku' => 'ALLOWED', 'sale_price' => '2'], $variant), HttpException::class);
        $this->reject(fn () => $manager->save($actor, $product, ['sku' => 'ALLOWED', 'cost_price' => '2'], $variant), HttpException::class);
        $this->assertFalse($actor->can('viewReferenceCost', $variant));
        $this->assertFalse($actor->can('updateSalePrice', $variant));
        $actor->givePermissionTo(['products.update_prices', 'products.update_reference_cost']);
        $manager->save($actor, $product, ['sku' => 'ALLOWED', 'sale_price' => '2.5000'], $variant);
        $this->reject(fn () => $manager->save($actor, $product, ['sku' => 'ALLOWED', 'cost_price' => '2'], $variant), HttpException::class);
        $actor->givePermissionTo('products.view_reference_cost');
        $manager->save($actor, $product, ['sku' => 'ALLOWED', 'cost_price' => '1.2500'], $variant);
        $this->assertSame('1.2500', $variant->fresh()->cost_price);
    }

    public function test_products_only_user_can_enter_panel_and_permissions_do_not_cross_locations(): void
    {
        [$actor, $first] = $this->scoped(['products.view', 'products.create']);
        $this->assertTrue($actor->canAccessPanel(Filament::getPanel('admin')));
        $second = Location::create(['name' => 'Second', 'type' => 'branch', 'is_active' => true]);
        $actor->locations()->attach($second);
        app(LocationContext::class)->setFor($actor, $second->id);
        $this->reject(fn () => app(ProductCatalogManager::class)->save($actor, Product::class, ['name' => 'Wrong branch']), HttpException::class);
        $this->assertFalse($actor->can('create', Product::class));
        app(LocationContext::class)->setFor($actor, $first->id);
        $this->assertTrue($actor->can('create', Product::class));
        $first->update(['is_active' => false]);
        $this->reject(fn () => app(ProductCatalogManager::class)->save($actor, Product::class, ['name' => 'Inactive branch']), HttpException::class);
    }

    public function test_inactive_module_denies_super_admin_services_policies_and_urls(): void
    {
        $actor = $this->admin();
        $product = Product::factory()->create();
        Module::where('code', 'products')->update(['is_active' => false]);
        $this->assertFalse($actor->can('view', $product));
        $this->reject(fn () => app(ProductCatalogManager::class)->save($actor, Product::class, ['name' => 'Denied']), HttpException::class);
        $this->get(ProductResource::getUrl('edit', ['record' => $product]))->assertForbidden();
    }

    public function test_category_cycles_inactive_lookups_and_referenced_lookup_deletion_are_blocked(): void
    {
        $actor = $this->admin();
        $manager = app(ProductCatalogManager::class);
        $parent = Category::factory()->create();
        $child = Category::factory()->create(['parent_id' => $parent->id]);
        $this->reject(fn () => $manager->save($actor, Category::class, ['name' => $parent->name, 'code' => $parent->code, 'parent_id' => $child->id], $parent));
        $this->reject(fn () => $manager->delete($actor, $parent));
        $brand = Brand::factory()->create(['is_active' => false]);
        $this->reject(fn () => $manager->save($actor, Product::class, ['name' => 'Wrong', 'brand_id' => $brand->id]));
        $product = Product::factory()->create(['brand_id' => $brand->id]);
        $manager->save($actor, Product::class, ['name' => 'Preserved', 'brand_id' => $brand->id], $product);
        $this->reject(fn () => $manager->delete($actor, $brand));
        $size = Size::factory()->create();
        ProductVariant::factory()->create(['size_id' => $size->id]);
        $this->reject(fn () => $manager->delete($actor, $size));
        $this->reject(fn () => $manager->save($actor, Color::class, ['name' => 'Bad', 'hex_code' => '#ZZZZZZ']));
    }

    public static function referenceTables(): array
    {
        return array_combine(ProductReferenceChecker::VARIANT_TABLES, array_map(fn (string $table): array => [$table], ProductReferenceChecker::VARIANT_TABLES));
    }

    #[DataProvider('referenceTables')]
    public function test_each_business_reference_blocks_identity_changes_and_deletion(string $table): void
    {
        $actor = $this->admin();
        $variant = ProductVariant::factory()->create(['barcode' => '001']);
        $models = [
            'inventory_cost_states' => InventoryCostState::class,
            'inventory_standard_costs' => InventoryStandardCost::class,
            'fifo_layers' => FifoLayer::class,
            'purchase_order_items' => PurchaseOrderItem::class,
            'vendor_bill_items' => VendorBillItem::class,
            'sales_order_items' => SalesOrderItem::class,
            'sales_invoice_items' => SalesInvoiceItem::class,
            'sales_return_items' => SalesReturnItem::class,
            'stock_transfer_items' => StockTransferItem::class,
            'inventory_size_allocation_items' => SizeAllocationItem::class,
        ];
        if ($table === 'stock_balances') {
            $location = Location::create(['name' => 'Reference branch', 'type' => 'branch', 'is_active' => true]);
            StockBalance::create(['variant_id' => $variant->id, 'location_id' => $location->id]);
        } elseif ($table === 'stock_movements') {
            $location = Location::create(['name' => 'Reference branch', 'type' => 'branch', 'is_active' => true]);
            StockMovement::create(['variant_id' => $variant->id, 'location_id' => $location->id, 'type' => 'purchase', 'quantity' => '1.0000']);
        } elseif ($table === 'sales_return_items') {
            Module::whereIn('code', ['sales', 'inventory', 'inventory_costing'])->update(['is_active' => true]);
            $product = $variant->product;
            $product->forceFill(['status' => 'active', 'is_active' => true])->save();
            $location = Location::create(['name' => 'Reference branch', 'type' => 'branch', 'is_active' => true]);
            StockBalance::create([
                'variant_id' => $variant->id,
                'location_id' => $location->id,
                'quantity_on_hand' => '10.0000',
                'quantity_available' => '10.0000',
            ]);
            $order = app(SalesOrderService::class)->create($actor, [
                'location_id' => $location->id,
                'items' => [[
                    'product_id' => $product->id,
                    'variant_id' => $variant->id,
                    'quantity' => '10.0000',
                    'unit_price' => '5.0000',
                    'discount_amount' => '0',
                    'tax_amount' => '0',
                ]],
            ], (string) Str::uuid7());
            $order = app(SalesOrderConfirmationService::class)->confirm($actor, $order);
            $delivery = SalesDelivery::factory()->create(['sales_order_id' => $order->id]);
            $deliveryItem = SalesDeliveryItem::factory()->create([
                'sales_order_id' => $order->id,
                'sales_order_item_id' => $order->items()->firstOrFail()->id,
                'sales_delivery_id' => $delivery->id,
            ]);
            SalesReturnItem::factory()->create(['sales_delivery_item_id' => $deliveryItem->id]);
        } else {
            if ($table === 'inventory_size_allocation_items') {
                $variant->update(['size_id' => Size::factory()->create()->id]);
            }
            $models[$table]::factory()->create(['variant_id' => $variant->id]);
        }
        $manager = app(ProductVariantManager::class);
        $this->reject(fn () => $manager->save($actor, $variant->product, ['sku' => 'RENAMED'], $variant));
        $this->reject(fn () => $manager->save($actor, $variant->product, ['sku' => $variant->sku, 'barcode' => '002'], $variant));
        $this->reject(fn () => $manager->save($actor, $variant->product, ['sku' => $variant->sku, 'barcode' => '1'], $variant));
        $this->reject(fn () => $manager->save($actor, $variant->product, ['sku' => $variant->sku, 'size_id' => Size::factory()->create()->id], $variant));
        $this->reject(fn () => $manager->delete($actor, $variant->product, $variant));
        $manager->save($actor, $variant->product, ['sku' => $variant->sku, 'sale_price' => '9.0000'], $variant);
        $this->assertSame('9.0000', $variant->fresh()->sale_price);
        $this->assertDatabaseHas($table, ['variant_id' => $variant->id]);
    }

    public function test_unused_variants_and_products_can_be_deleted_regardless_of_status(): void
    {
        $actor = $this->admin();
        $variant = ProductVariant::factory()->create();
        $product = $variant->product;
        $this->reject(fn () => app(ProductCatalogManager::class)->delete($actor, $product));
        app(ProductVariantManager::class)->delete($actor, $product, $variant);
        app(ProductCatalogManager::class)->delete($actor, $product);
        $this->assertDatabaseMissing('products', ['id' => $product->id]);
        $other = Product::factory()->create(['status' => 'active', 'is_active' => false]);
        app(ProductCatalogManager::class)->delete($actor, $other);
        $this->assertDatabaseMissing('products', ['id' => $other->id]);
    }

    public function test_product_and_variant_lifecycle_preserves_stock_and_independent_states(): void
    {
        $actor = $this->admin();
        $product = Product::factory()->create(['status' => 'active', 'is_active' => true]);
        $archivedVariant = ProductVariant::factory()->create(['product_id' => $product->id, 'size_id' => Size::factory()->create()->id, 'is_active' => false]);
        $first = ProductVariant::factory()->create(['product_id' => $product->id, 'size_id' => Size::factory()->create()->id, 'is_active' => true]);
        $second = ProductVariant::factory()->create(['product_id' => $product->id, 'size_id' => Size::factory()->create()->id, 'is_active' => true]);
        $balance = $this->stockBalance($first, '5.0000', '2.0000', '3.0000');
        $costState = InventoryCostState::factory()->create([
            'variant_id' => $first->id,
            'avg_cost' => '25.000000',
            'on_hand_qty' => '5.0000',
            'total_value' => '125.0000',
        ]);
        $lifecycle = app(ProductLifecycleManager::class);

        $lifecycle->archiveVariant($actor, $first);
        $this->assertFalse($first->fresh()->is_active);
        $this->assertTrue($second->fresh()->is_active);
        $this->assertSame('5.0000', $balance->fresh()->quantity_on_hand);
        $this->assertSame('2.0000', $balance->fresh()->quantity_reserved);
        $this->assertSame('125.0000', $costState->fresh()->total_value);

        $lifecycle->reactivateVariant($actor, $first);
        $this->assertTrue($first->fresh()->is_active);
        $this->assertSame('5.0000', $balance->fresh()->quantity_on_hand);
        $this->assertSame('125.0000', $costState->fresh()->total_value);

        $lifecycle->archiveVariant($actor, $first);
        $lifecycle->archiveVariant($actor, $second);
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);
        $this->assertFalse($product->fresh()->is_active);

        $lifecycle->archiveProduct($actor, $product);
        $this->assertSame(ProductStatus::Archived, $product->fresh()->status);
        $lifecycle->reactivateProduct($actor, $product);
        $this->assertSame(ProductStatus::Active, $product->fresh()->status);
        $this->assertFalse($first->fresh()->is_active);
        $this->assertFalse($second->fresh()->is_active);
        $this->assertFalse($archivedVariant->fresh()->is_active);

        $lifecycle->reactivateVariant($actor, $first);
        $this->assertTrue($product->fresh()->is_active);
        $this->assertSame('5.0000', $balance->fresh()->quantity_on_hand);
        $this->assertSame('125.0000', $costState->fresh()->total_value);
    }

    public function test_structural_unallocated_variant_cannot_be_archived_individually_or_deleted(): void
    {
        $actor = $this->admin();
        $product = Product::factory()->create(['status' => 'active', 'is_active' => true]);
        $structural = app(UnallocatedVariantService::class)->ensure($actor, $product);
        $balance = $this->stockBalance($structural, '5.0000', '0.0000', '5.0000');
        $lifecycle = app(ProductLifecycleManager::class);

        $this->reject(fn () => $lifecycle->archiveVariant($actor, $structural));
        $this->assertFalse($lifecycle->canDeleteVariant($structural));
        $lifecycle->archiveProduct($actor, $product);

        $this->assertSame(ProductStatus::Archived, $product->fresh()->status);
        $this->assertTrue($structural->fresh()->is_active);
        $this->assertTrue($structural->fresh()->isUnallocated());
        $this->assertSame('5.0000', $balance->fresh()->quantity_on_hand);
    }

    public function test_archive_action_shows_stock_warning_and_bulk_lifecycle_actions_notify(): void
    {
        $actor = $this->admin();
        $product = Product::factory()->create(['status' => 'active', 'is_active' => true]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
        $this->stockBalance($variant, '5.0000', '0.0000', '5.0000');
        $page = Livewire::test(ListProducts::class);

        $page->mountAction(TestAction::make('archive')->table($product))
            ->assertMountedActionModalSee(__('product_lifecycle.stock_label'))
            ->assertMountedActionModalSee('5')
            ->callMountedAction()
            ->assertNotified(__('product_lifecycle.product_archived'));
        $this->assertSame(ProductStatus::Archived, $product->fresh()->status);

        $bulkProduct = Product::factory()->create(['status' => 'active', 'is_active' => true]);
        $bulkPage = Livewire::test(ListProducts::class)->selectTableRecords([$bulkProduct->id])
            ->callAction(TestAction::make('archiveSelected')->table()->bulk())
            ->assertNotified(__('product_lifecycle.bulk.result', ['successful' => 1, 'blocked' => 0]));
        $this->assertSame(ProductStatus::Archived, $bulkProduct->fresh()->status);

        $bulkPage->set('activeTab', 'archived')->selectTableRecords([$bulkProduct->id])
            ->callAction(TestAction::make('reactivateSelected')->table()->bulk())
            ->assertNotified(__('product_lifecycle.bulk.result', ['successful' => 1, 'blocked' => 0]));
        $this->assertSame(ProductStatus::Active, $bulkProduct->fresh()->status);
        $this->assertSame('المخزون', trans('product_lifecycle.stock_label', [], 'ar'));

        $eligibleActive = Product::factory()->create(['status' => 'active', 'is_active' => true]);
        $blockedDraft = Product::factory()->create(['status' => 'draft', 'is_active' => false]);
        $blockedVariant = ProductVariant::factory()->create(['product_id' => $blockedDraft->id]);
        $this->stockBalance($blockedVariant, '2.0000', '0.0000', '2.0000');
        Livewire::test(ListProducts::class)->set('activeTab', 'all')->selectTableRecords([$eligibleActive->id, $blockedDraft->id])
            ->callAction(TestAction::make('deleteSelected')->table()->bulk())
            ->assertNotified(__('product_lifecycle.bulk.result', ['successful' => 1, 'blocked' => 1]));
        $this->assertDatabaseMissing('products', ['id' => $eligibleActive->id]);
        $this->assertDatabaseHas('products', ['id' => $blockedDraft->id]);
    }

    public function test_permanent_deletion_accepts_unused_records_in_every_lifecycle_state(): void
    {
        $actor = $this->admin();
        $lifecycle = app(ProductLifecycleManager::class);
        foreach ([['draft', false], ['active', true], ['archived', false]] as [$status, $isActive]) {
            $unused = Product::factory()->create(['status' => $status, 'is_active' => $isActive]);
            ProductVariant::factory()->create(['product_id' => $unused->id, 'is_active' => $isActive]);
            $this->assertTrue($lifecycle->deleteProduct($actor, $unused));
        }

        foreach ([['active', true], ['archived', false]] as [$status, $isActive]) {
            $product = Product::factory()->create(['status' => $status, 'is_active' => $isActive]);
            $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'is_active' => $isActive]);
            $this->assertTrue($lifecycle->deleteVariant($actor, $variant));
        }

        $used = Product::factory()->create(['status' => 'draft', 'is_active' => false]);
        $variant = ProductVariant::factory()->create(['product_id' => $used->id]);
        $this->stockBalance($variant, '5.0000', '0.0000', '5.0000');
        $this->reject(fn () => $lifecycle->deleteProduct($actor, $used));
        $this->assertDatabaseHas('products', ['id' => $used->id]);
    }

    public function test_historical_stock_movement_blocks_deletion_after_current_stock_is_gone(): void
    {
        $actor = $this->admin();
        $product = Product::factory()->create(['status' => 'archived', 'is_active' => false]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'is_active' => false]);
        $location = Location::create(['name' => 'Historical stock branch', 'type' => 'branch', 'is_active' => true]);
        StockMovement::create([
            'variant_id' => $variant->id,
            'location_id' => $location->id,
            'type' => 'adjustment',
            'quantity' => '1.0000',
        ]);

        $lifecycle = app(ProductLifecycleManager::class);
        $this->assertDatabaseMissing('stock_balances', ['variant_id' => $variant->id]);
        $this->reject(fn () => $lifecycle->deleteVariant($actor, $variant));
        $this->reject(fn () => $lifecycle->deleteProduct($actor, $product));
        $this->assertStringContainsString(
            __('product_lifecycle.blockers.historical_references', ['alternative' => '']),
            implode(' ', $lifecycle->productDeletionBlockers($product)),
        );
    }

    public function test_product_and_variant_delete_actions_remain_visible_and_explain_blockers(): void
    {
        $this->admin();
        $usedProduct = Product::factory()->create(['status' => 'draft', 'is_active' => false]);
        $usedVariant = ProductVariant::factory()->create(['product_id' => $usedProduct->id]);
        $this->stockBalance($usedVariant, '5.0000', '0.0000', '5.0000');

        Livewire::test(ListProducts::class)->set('activeTab', 'all')
            ->assertActionVisible(TestAction::make('permanentDelete')->table($usedProduct))
            ->callAction(TestAction::make('permanentDelete')->table($usedProduct))
            ->assertNotified(__('product_lifecycle.delete_blocked'));
        $this->assertStringContainsString(
            __('product_lifecycle.blockers.historical_references', ['alternative' => ' '.__('product_lifecycle.archive_alternative')]),
            implode(' ', app(ProductLifecycleManager::class)->productDeletionBlockers($usedProduct)),
        );
        $this->assertDatabaseHas('products', ['id' => $usedProduct->id]);

        $referencedProduct = Product::factory()->create(['status' => 'draft', 'is_active' => false]);
        $referencedVariant = ProductVariant::factory()->create(['product_id' => $referencedProduct->id, 'is_active' => false]);
        $this->stockBalance($referencedVariant, '1.0000', '0.0000', '1.0000');
        $this->assertTrue(auth()->user()->can('delete', $referencedVariant));
        Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $referencedProduct, 'pageClass' => EditProduct::class])
            ->assertActionVisible(TestAction::make('permanentDelete')->table($referencedVariant))
            ->callAction(TestAction::make('permanentDelete')->table($referencedVariant))
            ->assertNotified(__('product_lifecycle.delete_blocked'));
        $this->assertStringContainsString(
            __('product_lifecycle.blockers.historical_references', ['alternative' => '']),
            implode(' ', app(ProductLifecycleManager::class)->variantDeletionBlockers($referencedVariant)),
        );
        $this->assertDatabaseHas('product_variants', ['id' => $referencedVariant->id]);

        $activeProduct = Product::factory()->create(['status' => 'active', 'is_active' => true]);
        $activeVariant = ProductVariant::factory()->create(['product_id' => $activeProduct->id, 'is_active' => true]);
        $activeProductImage = ProductImage::factory()->create(['product_id' => $activeProduct->id]);
        $activeVariantImage = ProductImage::factory()->create([
            'product_id' => $activeProduct->id,
            'product_variant_id' => $activeVariant->id,
        ]);
        Livewire::test(ListProducts::class)
            ->assertActionVisible(TestAction::make('permanentDelete')->table($activeProduct))
            ->callAction(TestAction::make('permanentDelete')->table($activeProduct))
            ->assertNotified(__('product_lifecycle.deleted'));
        $this->assertDatabaseMissing('products', ['id' => $activeProduct->id]);
        $this->assertDatabaseMissing('product_variants', ['id' => $activeVariant->id]);
        $this->assertDatabaseMissing('product_images', ['id' => $activeProductImage->id]);
        $this->assertDatabaseMissing('product_images', ['id' => $activeVariantImage->id]);
        $this->assertDatabaseHas('product_image_cleanup_tasks', ['disk' => $activeProductImage->disk, 'path' => $activeProductImage->path]);
        $this->assertDatabaseHas('product_image_cleanup_tasks', ['disk' => $activeVariantImage->disk, 'path' => $activeVariantImage->path]);

        $archivedProduct = Product::factory()->create(['status' => 'archived', 'is_active' => false]);
        $archivedVariant = ProductVariant::factory()->create(['product_id' => $archivedProduct->id, 'is_active' => false]);
        Livewire::test(ListProducts::class)->set('activeTab', 'all')
            ->assertActionVisible(TestAction::make('permanentDelete')->table($archivedProduct))
            ->callAction(TestAction::make('permanentDelete')->table($archivedProduct))
            ->assertNotified(__('product_lifecycle.deleted'));
        $this->assertDatabaseMissing('products', ['id' => $archivedProduct->id]);
        $this->assertDatabaseMissing('product_variants', ['id' => $archivedVariant->id]);

        foreach ([true, false] as $isActive) {
            $variantProduct = Product::factory()->create([
                'status' => $isActive ? 'active' : 'archived',
                'is_active' => $isActive,
            ]);
            $unusedVariant = ProductVariant::factory()->create([
                'product_id' => $variantProduct->id,
                'is_active' => $isActive,
            ]);
            Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $variantProduct, 'pageClass' => EditProduct::class])
                ->assertActionVisible(TestAction::make('permanentDelete')->table($unusedVariant))
                ->callAction(TestAction::make('permanentDelete')->table($unusedVariant))
                ->assertNotified(__('product_lifecycle.deleted'));
            $this->assertDatabaseMissing('product_variants', ['id' => $unusedVariant->id]);
        }

        $structuralProduct = Product::factory()->create(['status' => 'draft', 'is_active' => false]);
        $structuralVariant = app(UnallocatedVariantService::class)->ensure(auth()->user(), $structuralProduct);
        Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $structuralProduct, 'pageClass' => EditProduct::class])
            ->assertActionVisible(TestAction::make('permanentDelete')->table($structuralVariant))
            ->callAction(TestAction::make('permanentDelete')->table($structuralVariant))
            ->assertNotified(__('product_lifecycle.delete_blocked'));
        $this->assertDatabaseHas('product_variants', ['id' => $structuralVariant->id]);
    }

    public function test_product_and_variant_delete_actions_are_hidden_without_delete_permission(): void
    {
        $this->scoped(['products.view']);
        $product = Product::factory()->create(['status' => 'archived', 'is_active' => false]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);

        Livewire::test(ListProducts::class)->set('activeTab', 'all')
            ->assertActionHidden(TestAction::make('permanentDelete')->table($product));
        Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->assertActionHidden(TestAction::make('permanentDelete')->table($variant));
    }

    public function test_variant_owner_cannot_be_forged(): void
    {
        $actor = $this->admin();
        $variant = ProductVariant::factory()->create();
        $other = Product::factory()->create();
        $this->reject(fn () => app(ProductVariantManager::class)->save($actor, $variant->product, ['sku' => 'HACK', 'product_id' => $other->id], $variant), HttpException::class);
        $this->reject(fn () => app(ProductVariantManager::class)->delete($actor, $other, $variant), ModelNotFoundException::class);
    }

    public function test_image_ownership_primary_scopes_upload_validation_and_cleanup(): void
    {
        Storage::fake('public');
        $actor = $this->admin();
        $variant = ProductVariant::factory()->create();
        $product = $variant->product;
        $manager = app(ProductImageManager::class);
        $first = $manager->save($actor, $product, ['upload' => $this->upload(), 'is_primary' => true]);
        $second = $manager->save($actor, $product, ['upload' => $this->upload(), 'is_primary' => true]);
        $specific = $manager->save($actor, $product, ['upload' => $this->upload(), 'product_variant_id' => $variant->id, 'is_primary' => true]);
        $this->assertFalse($first->fresh()->is_primary);
        $this->assertTrue($second->is_primary);
        $this->assertTrue($specific->is_primary);
        Storage::disk('public')->assertExists($second->path);
        $foreign = ProductVariant::factory()->create();
        $legacy = ProductImage::factory()->create(['product_id' => $product->id, 'product_variant_id' => $foreign->id]);
        $this->reject(fn () => $manager->save($actor, $product, ['is_primary' => true], $legacy));
        $this->reject(fn () => $manager->save($actor, $product, ['upload' => $this->upload(), 'product_variant_id' => $foreign->id]));
        $this->reject(fn () => $manager->save($actor, $product, ['upload' => UploadedFile::fake()->create('bad.php', 2, 'text/plain')]));
        $this->reject(fn () => $manager->save($actor, $product, ['path' => 'other/private.png'], $first), HttpException::class);
        $old = $second->path;
        $second = $manager->save($actor, $product, ['upload' => $this->upload()], $second);
        $manager->delete($actor, $product, $second);
        Storage::disk('public')->assertExists($old);
        Storage::disk('public')->assertExists($second->path);
        $this->travel(25)->hours();
        $this->artisan('products:cleanup-images')->assertSuccessful();
        Storage::disk('public')->assertMissing($old);
        Storage::disk('public')->assertMissing($second->path);
        $this->assertDatabaseCount('product_image_cleanup_tasks', 0);
    }

    public function test_cleanup_preserves_shared_files_and_records_retryable_failures(): void
    {
        Storage::fake('public');
        $actor = $this->admin();
        $product = Product::factory()->create();
        Storage::disk('public')->put('products/shared.png', 'shared');
        $first = ProductImage::factory()->create(['product_id' => $product->id, 'path' => 'products/shared.png']);
        ProductImage::factory()->create(['product_id' => $product->id, 'path' => $first->path]);
        app(ProductImageManager::class)->delete($actor, $product, $first);
        $this->artisan('products:cleanup-images')->assertSuccessful();
        Storage::disk('public')->assertExists('products/shared.png');
        $legacy = ProductImage::factory()->create(['product_id' => $product->id, 'path' => 'legacy/image.png']);
        app(ProductImageManager::class)->delete($actor, $product, $legacy);
        $this->travel(25)->hours();
        $this->artisan('products:cleanup-images')->assertFailed();
        $this->assertDatabaseHas('product_image_cleanup_tasks', ['path' => 'legacy/image.png']);
        $this->assertGreaterThanOrEqual(1, DB::table('product_image_cleanup_tasks')->where('path', 'legacy/image.png')->value('attempts'));
        $this->artisan('products:cleanup-images', ['--limit' => '0'])->assertFailed();
    }

    public function test_assignments_require_available_modules_permissions_and_valid_definitions(): void
    {
        $actor = $this->admin();
        $product = Product::factory()->create();
        $manager = app(ProductAssignmentManager::class);
        $this->assertFalse($manager->available('taxes'));
        $this->reject(fn () => $manager->sync($actor, $product, 'taxes', []), HttpException::class);
        $this->dependencyMigrations(['Taxes', 'Discounts']);
        Module::whereIn('code', ['taxes', 'discounts'])->update(['is_active' => true]);
        $tax = Tax::factory()->create();
        $discount = Discount::factory()->create();
        $manager->sync($actor, $product, 'taxes', [$tax->id]);
        $manager->sync($actor, $product, 'discounts', [$discount->id]);
        $this->assertTrue($product->taxes()->whereKey($tax)->exists());
        $tax->update(['is_active' => false]);
        $manager->sync($actor, $product, 'taxes', [$tax->id]);
        $bad = Discount::factory()->create(['scope' => 'order']);
        $this->reject(fn () => $manager->sync($actor, $product, 'discounts', [$bad->id]));
        [$scoped] = $this->scoped(['products.view']);
        $this->reject(fn () => $manager->sync($scoped, $product, 'taxes', []), HttpException::class);
        Module::where('code', 'taxes')->update(['is_active' => false]);
        $this->assertFalse($manager->available('taxes'));
    }

    public function test_filament_pages_and_relation_managers_use_the_services(): void
    {
        $this->admin();
        Livewire::test(CreateProduct::class)->fillForm(['name' => 'From Filament'])->call('create')->assertHasNoFormErrors();
        $product = Product::where('name', 'From Filament')->firstOrFail();
        $this->assertSame(ProductStatus::Draft, $product->status);
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->assertSuccessful();
        $variants = Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class]);
        $variants->set('variantEditorData.sale_price', '5.0000')
            ->call('saveVariantEditor')->assertHasNoErrors();
        $variant = $product->variants()->firstOrFail();
        $this->assertNotEmpty($variant->sku);
        $this->assertNotEmpty($variant->barcode);
        $variants->assertFormFieldDoesNotExist('variantEditorData.variants.0.sku')
            ->assertFormFieldDoesNotExist('variantEditorData.variants.0.barcode');
        foreach (['brands', 'categories', 'sizes', 'colors', 'products'] as $resource) {
            $this->get(route('filament.admin.resources.'.$resource.'.index'))->assertOk();
        }
    }

    public function test_reference_cost_is_absent_from_unauthorized_livewire_form_state(): void
    {
        [$actor] = $this->scoped(['products.view', 'products.variants.update']);
        $variant = ProductVariant::factory()->create(['cost_price' => '987.6543']);
        $component = Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $variant->product, 'pageClass' => EditProduct::class]);
        $this->assertStringNotContainsString('987.6543', $component->html());
        $this->assertArrayNotHasKey('cost_price', $component->get('variantEditorData.variants.0'));
        $this->assertFalse($actor->can('viewReferenceCost', $variant));
    }

    public function test_open_livewire_page_denies_mutation_after_module_deactivation(): void
    {
        $this->admin();
        $product = Product::factory()->create();
        $component = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);
        $component->fillForm(['name' => 'Hacked']);
        Module::where('code', 'products')->update(['is_active' => false]);
        $component->call('save')->assertForbidden();
        $this->assertNotSame('Hacked', $product->fresh()->name);
    }

    public function test_image_mutations_require_permissions_and_reject_foreign_owners(): void
    {
        Storage::fake('public');
        [$actor] = $this->scoped(['products.view']);
        $product = Product::factory()->create();
        $image = ProductImage::factory()->create(['product_id' => $product->id]);
        $manager = app(ProductImageManager::class);
        $this->reject(fn () => $manager->save($actor, $product, ['upload' => $this->upload()]), HttpException::class);
        $this->reject(fn () => $manager->save($actor, $product, ['is_primary' => true], $image), HttpException::class);
        $this->reject(fn () => $manager->delete($actor, $product, $image), HttpException::class);
        $admin = $this->admin();
        $other = Product::factory()->create();
        $this->reject(fn () => $manager->delete($admin, $other, $image), ModelNotFoundException::class);
        $this->assertDatabaseHas('product_images', ['id' => $image->id, 'product_id' => $product->id]);
    }

    public function test_cleanup_retries_storage_failures_and_abandoned_uploads(): void
    {
        Storage::fake('public');
        $filesystem = Storage::getFacadeRoot();
        $path = 'products/pending.png';
        Storage::disk('public')->put($path, 'image');
        $id = DB::table('product_image_cleanup_tasks')->insertGetId(['disk' => 'public', 'path' => $path, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->with($path)->andReturn(true);
        $disk->shouldReceive('delete')->with($path)->andReturn(false);
        Storage::shouldReceive('disk')->with('public')->andReturn($disk);
        $this->assertFalse(app(ProductImageManager::class)->cleanup($id));
        $this->assertDatabaseHas('product_image_cleanup_tasks', ['id' => $id, 'attempts' => 1]);
        Storage::swap($filesystem);
        $this->assertTrue(app(ProductImageManager::class)->cleanup($id));
        Storage::disk('public')->assertMissing($path);
        $future = DB::table('product_image_cleanup_tasks')->insertGetId(['disk' => 'public', 'path' => 'products/in-progress.png', 'ready_at' => now()->addHour(), 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
        Storage::disk('public')->put('products/in-progress.png', 'in progress');
        $this->artisan('products:cleanup-images')->assertSuccessful();
        Storage::disk('public')->assertExists('products/in-progress.png');
        $this->travel(2)->hours();
        $this->artisan('products:cleanup-images')->assertSuccessful();
        Storage::disk('public')->assertMissing('products/in-progress.png');
        $this->assertDatabaseMissing('product_image_cleanup_tasks', ['id' => $future]);
    }

    public function test_real_inventory_and_costing_relationships_preserve_accounting_cost(): void
    {
        $this->dependencyMigrations(['Inventory', 'InventoryCosting']);
        $actor = $this->admin();
        $category = Category::factory()->create();
        $variant = ProductVariant::factory()->create(['product_id' => Product::factory()->create(['category_id' => $category->id])->id]);
        $location = Location::create(['name' => 'Warehouse', 'type' => 'warehouse', 'is_active' => true]);
        $balance = StockBalance::create(['variant_id' => $variant->id, 'location_id' => $location->id, 'quantity_on_hand' => '3.0000', 'quantity_available' => '3.0000']);
        $state = InventoryCostState::factory()->create(['variant_id' => $variant->id, 'avg_cost' => '7.123456']);
        $standard = InventoryStandardCost::factory()->create(['variant_id' => $variant->id, 'standard_cost' => '8.123456']);
        $this->assertTrue($variant->stockBalances->first()->is($balance));
        app(ProductVariantManager::class)->save($actor, $variant->product, ['sku' => $variant->sku, 'cost_price' => '2.0000'], $variant);
        $this->assertSame('7.123456', $state->fresh()->avg_cost);
        $this->assertSame('8.123456', $standard->fresh()->standard_cost);
        $this->reject(fn () => app(ProductCatalogManager::class)->save($actor, Product::class, ['name' => $variant->product->name, 'category_id' => null], $variant->product));
        InventoryValuationSetting::factory()->create(['category_id' => $category->id]);
        $this->reject(fn () => app(ProductCatalogManager::class)->delete($actor, $category));
    }

    public function test_filament_image_upload_primary_action_and_replacement(): void
    {
        Storage::fake('public');
        $this->admin();
        $product = Product::factory()->create();
        $component = Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class]);
        $component->callAction(TestAction::make('addGeneralImages')->table(), ['upload' => [$this->upload()], 'alt_text' => 'Front', 'sort_order' => 1, 'is_primary' => false])->assertHasNoFormErrors();
        $image = $product->images()->firstOrFail();
        Storage::disk('public')->assertExists($image->path);
        $old = $image->path;
        $component->callAction(TestAction::make('edit')->table($image), ['upload' => $this->upload(), 'alt_text' => 'Updated', 'sort_order' => 2, 'is_primary' => true])->assertHasNoFormErrors();
        $this->assertNotSame($old, $image->fresh()->path);
        Storage::disk('public')->assertExists($old);
        $this->travel(25)->hours();
        $this->artisan('products:cleanup-images')->assertSuccessful();
        Storage::disk('public')->assertMissing($old);
    }

    public function test_color_image_is_shared_with_every_existing_and_new_size(): void
    {
        Storage::fake('public');
        $actor = $this->admin();
        $product = Product::factory()->create();
        $color = Color::factory()->create();
        $sizes = Size::factory()->count(3)->create();
        $variants = $sizes->take(2)->map(fn (Size $size): ProductVariant => ProductVariant::factory()->create([
            'product_id' => $product->id,
            'color_id' => $color->id,
            'size_id' => $size->id,
        ]));

        Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->callAction(TestAction::make('editColorImages')->table(), [
                'upload' => [$this->upload()],
                'color_id' => $color->id,
                'alt_text' => 'Blue product',
            ])->assertHasNoFormErrors();
        $image = $product->images()->firstOrFail();

        $this->assertCount(2, $product->images()->where('path', $image->path)->get());
        $this->assertEqualsCanonicalizing($variants->pluck('id')->all(), $product->images()->pluck('product_variant_id')->all());

        $newVariant = app(ProductVariantManager::class)->save($actor, $product, [
            'color_id' => $color->id,
            'size_id' => $sizes->last()->id,
        ]);

        $this->assertDatabaseHas('product_images', [
            'product_id' => $product->id,
            'product_variant_id' => $newVariant->id,
            'path' => $image->path,
            'alt_text' => 'Blue product',
            'is_color_shared' => true,
        ]);
        $this->assertCount(1, Storage::disk('public')->allFiles('products/'.$product->id));
    }

    public function test_new_size_inherits_shared_color_images_but_not_size_customizations(): void
    {
        Storage::fake('public');
        $actor = $this->admin();
        $product = Product::factory()->create();
        $color = Color::factory()->create();
        $sizes = Size::factory()->count(3)->create();
        $variants = $sizes->take(1)->map(fn (Size $size): ProductVariant => ProductVariant::factory()->create([
            'product_id' => $product->id,
            'color_id' => $color->id,
            'size_id' => $size->id,
        ]));
        $manager = app(ProductImageManager::class);
        $shared = $manager->saveForColor($actor, $product, ['color_id' => $color->id, 'upload' => $this->upload()]);
        $custom = $manager->save($actor, $product, ['product_variant_id' => $variants->first()->id, 'upload' => $this->upload()]);

        $newVariant = app(ProductVariantManager::class)->save($actor, $product, [
            'color_id' => $color->id,
            'size_id' => $sizes->last()->id,
        ]);

        $this->assertDatabaseHas('product_images', ['product_variant_id' => $newVariant->id, 'path' => $shared->path]);
        $this->assertDatabaseMissing('product_images', ['product_variant_id' => $newVariant->id, 'path' => $custom->path]);
        $this->assertSame(2, count(Storage::disk('public')->allFiles('products/'.$product->id)));
    }

    public function test_replacing_color_images_preserves_variant_customizations_without_copying_files(): void
    {
        Storage::fake('public');
        $actor = $this->admin();
        $product = Product::factory()->create();
        $color = Color::factory()->create();
        $variants = Size::factory()->count(2)->create()->map(fn (Size $size): ProductVariant => ProductVariant::factory()->create([
            'product_id' => $product->id,
            'color_id' => $color->id,
            'size_id' => $size->id,
        ]));
        $manager = app(ProductImageManager::class);
        $shared = $manager->saveForColor($actor, $product, ['color_id' => $color->id, 'upload' => $this->upload()]);
        $custom = $manager->save($actor, $product, ['product_variant_id' => $variants->first()->id, 'upload' => $this->upload()]);

        $replacement = $manager->replaceColorImages($actor, $product, [
            'color_id' => $color->id,
            'upload' => [$this->upload()],
        ])->sole();

        $this->assertDatabaseMissing('product_images', ['id' => $shared->id]);
        $this->assertDatabaseHas('product_images', ['id' => $custom->id, 'product_variant_id' => $variants->first()->id]);
        $this->assertSame(2, $product->images()->where('path', $replacement->path)->count());
        $this->assertTrue($product->images()->where('path', $replacement->path)->get()->every(fn (ProductImage $image): bool => $image->is_color_shared));
        $this->assertSame(3, count(Storage::disk('public')->allFiles('products/'.$product->id)));

        $explicitReplacement = $manager->replaceColorImages($actor, $product, [
            'color_id' => $color->id,
            'upload' => [$this->upload()],
            'replace_variant_images' => true,
        ])->sole();
        $this->assertDatabaseMissing('product_images', ['id' => $custom->id]);
        $this->assertSame(2, $product->images()->where('path', $explicitReplacement->path)->count());
    }

    public function test_product_table_thumbnail_uses_general_then_variant_fallbacks(): void
    {
        $this->admin();
        Storage::fake('public');
        $product = Product::factory()->create();
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
        $variantImage = ProductImage::factory()->create(['product_id' => $product->id, 'product_variant_id' => $variant->id, 'path' => 'products/variant.png']);
        Storage::disk('public')->put($variantImage->path, 'variant');

        Livewire::test(ListProducts::class)->assertTableColumnStateSet('thumbnail', $variantImage->path, $product);

        $general = ProductImage::factory()->create(['product_id' => $product->id, 'path' => 'products/general.png', 'is_primary' => false]);
        Storage::disk('public')->put($general->path, 'general');
        Livewire::test(ListProducts::class)->assertTableColumnStateSet('thumbnail', $general->path, $product);

        $primary = ProductImage::factory()->create(['product_id' => $product->id, 'path' => 'products/primary.png', 'is_primary' => true]);
        Storage::disk('public')->put($primary->path, 'primary');
        Livewire::test(ListProducts::class)->assertTableColumnStateSet('thumbnail', $primary->path, $product);

        Storage::disk('public')->delete($primary->path);
        Livewire::test(ListProducts::class)->assertTableColumnStateSet('thumbnail', $general->path, $product);
    }

    public function test_variant_media_uses_same_color_custom_shared_and_general_images_in_priority_order(): void
    {
        Storage::fake('public');
        $actor = $this->admin();
        $media = app(CommercialMedia::class);
        $product = Product::factory()->create();
        $colors = Color::factory()->count(3)->create();
        $sizes = Size::factory()->count(3)->create();
        $variants = $sizes->map(fn (Size $size, int $index): ProductVariant => ProductVariant::factory()->create([
            'product_id' => $product->id,
            'color_id' => $colors[$index === 2 ? 1 : 0]->id,
            'size_id' => $size->id,
        ]));
        $unmatchedColorVariant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'color_id' => $colors[2]->id,
        ]);
        $manager = app(ProductImageManager::class);
        $shared = $manager->saveForColor($actor, $product, ['color_id' => $colors[0]->id, 'upload' => $this->upload()]);
        $custom = $manager->save($actor, $product, ['product_variant_id' => $variants[0]->id, 'upload' => $this->upload()]);
        $manager->save($actor, $product, ['product_variant_id' => $variants[2]->id, 'upload' => $this->upload()]);
        $variants->each(fn (ProductVariant $variant) => $variant->load(['images', 'product.images.variant']));

        $this->assertSame($media->publicUrl($custom->path, 'products/'), $media->variantUrl($variants[0]));
        $this->assertSame($media->publicUrl($shared->path, 'products/'), $media->variantUrl($variants[1]));
        $unmatchedColorVariant->load(['images', 'product.images.variant']);
        $this->assertSame(asset('images/product-placeholder.svg'), $media->variantUrl($unmatchedColorVariant));

        $physicalFileCount = count(Storage::disk('public')->allFiles('products/'.$product->id));
        $cover = $manager->setProductCover($actor, $product, $custom);
        $this->assertNull($cover->product_variant_id);
        $this->assertTrue($cover->is_primary);
        $this->assertSame($custom->path, $cover->path);
        $this->assertSame($physicalFileCount, count(Storage::disk('public')->allFiles('products/'.$product->id)));

        $generalProduct = Product::factory()->create();
        $generalVariant = ProductVariant::factory()->create(['product_id' => $generalProduct->id]);
        $firstGeneral = $manager->save($actor, $generalProduct, ['upload' => $this->upload(), 'sort_order' => 1]);
        $primaryGeneral = $manager->save($actor, $generalProduct, ['upload' => $this->upload(), 'sort_order' => 2, 'is_primary' => true]);
        $generalVariant->load(['images', 'product.images.variant']);
        $this->assertSame($media->publicUrl($primaryGeneral->path, 'products/'), $media->variantUrl($generalVariant));
        Storage::disk('public')->delete($primaryGeneral->path);
        $generalProduct->unsetRelation('images');
        $generalVariant->unsetRelation('product')->load(['images', 'product.images.variant']);
        $this->assertSame($media->publicUrl($firstGeneral->path, 'products/'), $media->variantUrl($generalVariant));
    }

    public function test_filament_assignment_actions_and_dependency_deactivation(): void
    {
        $this->admin();
        $this->dependencyMigrations(['Taxes', 'Discounts']);
        Module::whereIn('code', ['taxes', 'discounts'])->update(['is_active' => true]);
        $product = Product::factory()->create();
        $tax = Tax::factory()->create();
        $component = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);
        $component->callAction('assign_taxes', ['ids' => [$tax->id]])->assertHasNoFormErrors();
        $this->assertSame([$tax->id], $product->taxes()->pluck('taxes.id')->all());
        Module::where('code', 'taxes')->update(['is_active' => false]);
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->assertActionHidden('assign_taxes');
    }

    public function test_product_selects_create_complete_tax_and_discount_definitions_and_save_assignments(): void
    {
        $this->admin();
        $this->dependencyMigrations(['Taxes', 'Discounts']);
        Module::whereIn('code', ['taxes', 'discounts'])->update(['is_active' => true]);
        $existingTax = Tax::factory()->create();
        $existingDiscount = Discount::factory()->create();
        $page = Livewire::test(CreateProduct::class);
        $page->callAction(TestAction::make('createOption')->schemaComponent('tax_ids'), [
            'name' => 'VAT definition', 'code' => 'VAT-UI', 'type' => 'percentage', 'rate' => '14.0000',
            'price_inclusion' => 'included', 'usage' => 'both', 'is_active' => true,
            'effective_from' => now()->subDay()->toDateString(), 'effective_to' => now()->addYear()->toDateString(),
        ])->assertHasNoFormErrors();
        $tax = Tax::where('code', 'VAT-UI')->firstOrFail();
        $this->assertSame('14.0000', $tax->rate);
        $this->assertSame('included', $tax->price_inclusion);
        $this->assertSame('both', $tax->usage);
        $this->assertSame(now()->subDay()->toDateString(), $tax->effective_from->toDateString());
        $this->assertSame(now()->addYear()->toDateString(), $tax->effective_to->toDateString());
        $page->assertFormSet(['tax_ids' => [$tax->id]]);

        $page->callAction(TestAction::make('createOption')->schemaComponent('discount_ids'), [
            'name' => 'Discount definition', 'code' => 'DISCOUNT-UI', 'type' => 'fixed', 'value' => '25.5000',
            'scope' => 'product', 'is_active' => true, 'is_stackable' => true,
            'starts_at' => now()->subDay()->startOfDay()->toDateTimeString(), 'ends_at' => now()->addYear()->startOfDay()->toDateTimeString(),
        ])->assertHasNoFormErrors();
        $discount = Discount::where('code', 'DISCOUNT-UI')->firstOrFail();
        $this->assertSame('25.5000', $discount->value);
        $this->assertSame('fixed', $discount->type);
        $this->assertSame('product', $discount->scope);
        $this->assertTrue($discount->is_stackable);
        $this->assertSame(now()->subDay()->startOfDay()->toDateTimeString(), $discount->starts_at->toDateTimeString());
        $this->assertSame(now()->addYear()->startOfDay()->toDateTimeString(), $discount->ends_at->toDateTimeString());
        $page->assertFormSet(['discount_ids' => [$discount->id]]);

        $page->fillForm(['name' => 'Assigned product', 'tax_ids' => [$tax->id, $existingTax->id], 'discount_ids' => [$discount->id, $existingDiscount->id]])->call('create')->assertHasNoFormErrors();
        $product = Product::where('name', 'Assigned product')->firstOrFail();
        $this->assertEqualsCanonicalizing([$tax->id, $existingTax->id], $product->taxes()->pluck('taxes.id')->all());
        $this->assertEqualsCanonicalizing([$discount->id, $existingDiscount->id], $product->discounts()->pluck('discounts.id')->all());
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->assertFormSet([
            'tax_ids' => [$existingTax->id, $tax->id], 'discount_ids' => [$existingDiscount->id, $discount->id],
        ])->fillForm(['tax_ids' => [], 'discount_ids' => [$discount->id]])->call('save')->assertHasNoFormErrors();
        $this->assertSame(0, $product->taxes()->count());
        $this->assertSame([$discount->id], $product->discounts()->pluck('discounts.id')->all());
    }

    public function test_inline_definition_creation_validates_codes_dates_and_values(): void
    {
        $this->admin();
        $this->dependencyMigrations(['Taxes', 'Discounts']);
        Module::whereIn('code', ['taxes', 'discounts'])->update(['is_active' => true]);
        Tax::factory()->create(['code' => 'TAKEN']);
        Livewire::test(CreateProduct::class)->callAction(TestAction::make('createOption')->schemaComponent('tax_ids'), [
            'name' => 'Invalid tax', 'code' => 'TAKEN', 'rate' => '-1',
            'effective_from' => '2026-10-10', 'effective_to' => '2026-10-09',
        ])->assertHasFormErrors(['code' => 'unique', 'rate' => 'min', 'effective_to' => 'after_or_equal']);
        Livewire::test(CreateProduct::class)->callAction(TestAction::make('createOption')->schemaComponent('discount_ids'), [
            'name' => 'Invalid discount', 'value' => '-1', 'starts_at' => '2026-10-10 00:00:00', 'ends_at' => '2026-10-09 00:00:00',
        ])->assertHasFormErrors(['value' => 'min', 'ends_at' => 'after_or_equal']);
        $this->assertDatabaseMissing('taxes', ['name' => 'Invalid tax']);
        $this->assertDatabaseMissing('discounts', ['name' => 'Invalid discount']);

        Livewire::test(CreateProduct::class)->callAction(TestAction::make('createOption')->schemaComponent('discount_ids'), [
            'name' => 'Discount with end only', 'value' => '5.0000', 'ends_at' => now()->addDay()->toDateTimeString(),
        ])->assertHasNoFormErrors();
        $discount = Discount::where('name', 'Discount with end only')->firstOrFail();
        $this->assertNull($discount->code);
        $this->assertNull($discount->starts_at);
    }

    public function test_product_assignment_selects_enforce_permissions_and_module_availability(): void
    {
        $this->dependencyMigrations(['Taxes', 'Discounts']);
        Module::whereIn('code', ['taxes', 'discounts'])->update(['is_active' => true]);
        [$actor] = $this->scoped(['products.view', 'products.create', 'products.update']);
        Livewire::test(CreateProduct::class)->assertFormFieldIsHidden('tax_ids')->assertFormFieldIsHidden('discount_ids');
        $this->reject(fn () => app(ProductAssignmentManager::class)->createDefinition($actor, 'taxes', []), HttpException::class);
        $this->reject(fn () => app(ProductAssignmentManager::class)->createDefinition($actor, 'discounts', []), HttpException::class);
        $product = Product::factory()->create(['name' => 'Original assignment product']);
        $this->reject(fn () => app(ProductCatalogManager::class)->save($actor, Product::class, ['name' => 'Forged assignment', 'tax_ids' => []], $product), HttpException::class);
        $this->assertSame('Original assignment product', $product->fresh()->name);

        $admin = $this->admin();
        Module::whereIn('code', ['taxes', 'discounts'])->update(['is_active' => false]);
        Livewire::test(CreateProduct::class)->assertFormFieldIsHidden('tax_ids')->assertFormFieldIsHidden('discount_ids');
        $this->reject(fn () => app(ProductAssignmentManager::class)->createDefinition($admin, 'taxes', []), HttpException::class);
    }

    public function test_revoked_permissions_and_inactive_accounts_cannot_mutate_open_forms(): void
    {
        [$actor, $location, $role] = $this->scoped(['products.view', 'products.update']);
        $product = Product::factory()->create();
        $component = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->fillForm(['name' => 'Forbidden']);
        $role->revokePermissionTo('products.update');
        $actor->unsetRelation('roles')->unsetRelation('permissions');
        $component->call('save')->assertForbidden();
        $this->assertNotSame('Forbidden', $product->fresh()->name);
        $actor->is_active = false;
        $actor->save();
        $this->assertFalse(app(ProductsAccess::class)->allows($actor, 'products.view'));
    }

    public function test_all_lookup_resources_create_and_edit_through_validated_services(): void
    {
        $this->admin();
        foreach (['Brand' => 'Brands', 'Category' => 'Categories', 'Size' => 'Sizes', 'Color' => 'Colors'] as $model => $plural) {
            $namespace = 'App\\Modules\\Products\\Filament\\Resources\\'.$plural.'\\Pages\\';
            $data = ['name' => $model, 'is_active' => true];
            if (in_array($model, ['Size', 'Color'], true)) {
                $data['sort_order'] = 1;
            }
            if ($model === 'Color') {
                $data['hex_code'] = '#123456';
            }
            Livewire::test($namespace.'Create'.$model)->fillForm($data)->call('create')->assertHasNoFormErrors();
            $class = 'App\\Modules\\Products\\Models\\'.$model;
            $record = $class::where('name', $model)->firstOrFail();
            $data['name'] .= ' updated';
            Livewire::test($namespace.'Edit'.$model, ['record' => $record->getRouteKey()])->fillForm($data)->call('save')->assertHasNoFormErrors();
            $this->assertSame($data['name'], $record->fresh()->name);
        }
    }

    public function test_business_validation_errors_appear_on_filament_fields(): void
    {
        $this->admin();
        $product = Product::factory()->create();
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->fillForm(['name' => 'Activate', 'status' => 'active', 'is_active' => true])->call('save')->assertHasFormErrors(['is_active']);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'sku' => 'EXISTING']);
        $component = Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class]);
        $rows = $component->get('variantEditorData.variants');
        $rows[] = ['color_id' => $variant->color_id, 'size_id' => $variant->size_id, 'sale_price' => '0.0000', 'is_active' => true];
        $component->set('variantEditorData.variants', $rows)->call('saveVariantEditor')->assertHasErrors();
        $this->assertSame(1, $product->variants()->count());
    }

    public function test_category_model_generates_unique_codes_on_creation_and_preserves_existing_codes(): void
    {
        $actor = $this->admin();
        Livewire::test(CreateCategory::class)
            ->assertFormFieldDoesNotExist('code')
            ->fillForm(['name' => 'Automatic category', 'is_active' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = Category::where('name', 'Automatic category')->firstOrFail();
        $originalCode = $category->code;
        $this->assertMatchesRegularExpression('/^CAT-[0-9A-Z]{26}$/', $originalCode);
        $other = Category::create(['name' => 'Another category', 'is_active' => true]);
        $this->assertNotSame($originalCode, $other->code);

        Livewire::test(EditCategory::class, ['record' => $category->getRouteKey()])
            ->assertFormFieldDoesNotExist('code')
            ->fillForm(['name' => 'Renamed category'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame($originalCode, $category->fresh()->code);
        $this->reject(fn () => app(ProductCatalogManager::class)->save($actor, Category::class, ['name' => 'Forged', 'code' => 'REPLACEMENT'], $category));
        $this->assertSame($originalCode, $category->fresh()->code);

        $legacy = Category::create(['name' => 'Imported category', 'code' => 'LEGACY-CATEGORY']);
        $legacy->update(['name' => 'Updated imported category']);
        $this->assertSame('LEGACY-CATEGORY', $legacy->fresh()->code);

        $this->expectException(QueryException::class);
        Category::create(['name' => 'Duplicate category', 'code' => $originalCode]);
    }
}

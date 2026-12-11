<?php

namespace Tests\Feature;

use App\Modules\AccessManagement\Database\Seeders\AccessManagementSeeder;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\Module;
use App\Modules\AccessManagement\Models\Role;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\LocationContext;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\POS\Models\PosDevice;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Models\PosTransaction;
use App\Modules\POS\Services\PosTerminalCatalog;
use App\Modules\Products\Filament\Resources\Products\Pages\CreateProduct;
use App\Modules\Products\Filament\Resources\Products\Pages\EditProduct;
use App\Modules\Products\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Models\Size;
use App\Modules\Products\Services\ProductCreationManager;
use App\Modules\Products\Services\ProductVariantManager;
use App\Modules\Products\Services\SellingPriceResolver;
use App\Modules\Sales\Services\SalesOrderService;
use DOMDocument;
use DOMXPath;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\UsesIsolatedDatabase;
use Tests\TestCase;

class ProductPricingUxTest extends TestCase
{
    use UsesIsolatedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessManagementSeeder::class);
        Module::whereIn('code', ['products', 'sales', 'inventory', 'pos'])->update(['is_active' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $actor = $this->provisionTestSuperAdmin();
        $actor->forceFill(['must_change_password' => false])->save();
        $this->actingAs($actor);
        app(LocationContext::class)->setFor($actor, null);
    }

    private function variant(bool $unified = true): ProductVariant
    {
        return ProductVariant::factory()->create([
            'product_id' => Product::factory()->create(['has_fixed_selling_price' => $unified, 'sale_price' => '99.1234'])->id,
            'sale_price' => '12.3456', 'size_id' => Size::factory()->create()->id,
        ]);
    }

    private function relation(Product $product, ?array $context = null): mixed
    {
        return Livewire::test(VariantsRelationManager::class, [
            'ownerRecord' => $product, 'pageClass' => EditProduct::class, 'pricingContext' => $context,
        ]);
    }

    private function updateVariantEditorRow(ProductVariant $variant, array $changes, ?array $context = null): mixed
    {
        $manager = $this->relation($variant->product, $context);
        $rows = $manager->get('variantEditorData.variants');
        $key = collect($rows)->search(fn (array $row): bool => (int) ($row['variant_id'] ?? 0) === (int) $variant->id);

        if ($key === false) {
            throw new \LogicException('The variant was not loaded into the edit matrix.');
        }

        foreach ($changes as $field => $value) {
            $manager->set('variantEditorData.variants.'.$key.'.'.$field, $value);
        }

        return $manager->call('saveVariantEditor');
    }

    private function assertUnifiedDisplay(mixed $page, string $price): void
    {
        $document = new DOMDocument;
        $previousErrors = view()->shared('errors');
        view()->share('errors', (new ViewErrorBag)->put('default', $page->instance()->getErrorBag()));
        try {
            @$document->loadHTML($page->instance() instanceof VariantsRelationManager
                ? $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->toHtml()
                : $page->html());
        } finally {
            view()->share('errors', $previousErrors);
        }
        $inputs = (new DOMXPath($document))->query('//input[@data-unified-selling-price]');
        $this->assertGreaterThan(0, $inputs->length);
        foreach ($inputs as $input) {
            $this->assertSame($price, $input->getAttribute('value'));
            $this->assertTrue($input->hasAttribute('disabled'));
            $this->assertTrue($input->hasAttribute('readonly'));
            $this->assertFalse($input->hasAttribute('wire:model'));
        }
    }

    public function test_controls_are_unique_inside_product_information_on_create_and_edit(): void
    {
        $product = $this->variant()->product;
        foreach ([Livewire::test(CreateProduct::class), Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])] as $page) {
            foreach (['has_fixed_selling_price', 'sale_price'] as $name) {
                $page->assertFormFieldExists($name, function ($field): bool {
                    $parent = $field->getContainer()->getParentComponent();
                    while ($parent !== null && ! $parent instanceof Tab) {
                        $parent = $parent->getContainer()->getParentComponent();
                    }

                    return $parent?->getLabel() === __('Product Information');
                });
            }
            $document = new DOMDocument;
            @$document->loadHTML($page->html());
            foreach ((new DOMXPath($document))->query('//*[@role="tab"]') as $tab) {
                $this->assertNotSame(__('Selling prices'), trim($tab->textContent));
            }
            $this->assertSame(1, substr_count($page->html(), 'id="form.has_fixed_selling_price"'));
        }
    }

    public function test_product_create_variant_builder_omits_shared_controls_and_toggles_custom_price_column(): void
    {
        $color = Color::factory()->create(['is_active' => true]);
        $page = Livewire::test(CreateProduct::class);

        foreach (['variant_sale_price', 'variant_cost_price', 'variant_is_active'] as $field) {
            $page->assertFormFieldDoesNotExist($field);
        }
        $page->assertDontSee(__('product_lifecycle.apply_to_all'))
            ->assertDontSee(__('product_lifecycle.custom_sale_price'));

        $page->set('data.color_ids', [$color->id])
            ->assertSet('data.variant_count', 1);

        $page->set('data.has_fixed_selling_price', true)
            ->assertSee(__('product_lifecycle.custom_sale_price'));
    }

    public function test_variant_matrix_exposes_compact_color_bulk_pricing_groups_on_create_and_edit(): void
    {
        $color = Color::factory()->create(['name' => 'Navy', 'hex_code' => '#123456', 'is_active' => true]);
        $sizes = Size::factory()->count(2)->create(['is_active' => true]);
        $create = Livewire::test(CreateProduct::class)
            ->set('data.color_ids', [$color->id])
            ->set('data.size_ids', $sizes->modelKeys());

        $create->assertSee(__('product_lifecycle.bulk_variant_pricing'))
            ->assertSee('Navy')
            ->assertSee(__('product_lifecycle.bulk_apply_color'));

        $product = Product::factory()->create(['has_fixed_selling_price' => false]);
        $product->variants()->createMany($sizes->map(fn (Size $size): array => [
            'size_id' => $size->id,
            'color_id' => $color->id,
            'sku' => 'SKU-'.$size->id,
            'sale_price' => '10.0000',
            'is_active' => true,
        ])->all());
        $this->relation($product)->assertSee(__('product_lifecycle.bulk_variant_pricing'))
            ->assertSee('Navy')
            ->assertSee(__('product_lifecycle.bulk_apply_color'));
    }

    public function test_product_and_variant_price_inputs_strip_only_trailing_decimal_zeros(): void
    {
        $variant = $this->variant();
        $variant->forceFill(['sale_price' => '2000.5000', 'cost_price' => '1200.0000', 'has_custom_sale_price' => true])->save();
        $variant->product->update(['sale_price' => '3000.5000']);

        Livewire::test(EditProduct::class, ['record' => $variant->product->getRouteKey()])
            ->assertSet('data.sale_price', '3000.5');
        $manager = $this->relation($variant->product);
        $this->assertStringContainsString('value="2000.5"', $manager->html());
        $this->assertStringNotContainsString('value="2000.5000"', $manager->html());
        $this->assertStringContainsString('value="1200"', $manager->html());
        $this->assertStringNotContainsString('value="1200.0000"', $manager->html());
        $manager->call('saveVariantEditor')->assertHasNoErrors();

        $this->assertSame('2000.5000', $variant->fresh()->sale_price);
        $this->assertSame('1200.0000', $variant->fresh()->cost_price);
    }

    public function test_variant_header_retains_inventory_actions_without_a_variant_create_modal(): void
    {
        $manager = $this->relation($this->variant()->product);
        $headerActions = $manager->instance()->getTable()->getHeaderActions();

        $this->assertCount(1, $headerActions);
        $this->assertInstanceOf(ActionGroup::class, $headerActions[0]);
        $this->assertSame(__('Actions'), $headerActions[0]->getLabel());
        $this->assertCount(2, $headerActions[0]->getActions());
    }

    public function test_create_preview_reacts_to_shared_price_and_preserves_individual_prices_between_modes(): void
    {
        $page = Livewire::test(CreateProduct::class)->fillForm([
            'name' => 'Reactive pricing', 'has_fixed_selling_price' => false,
            'variants' => [['sale_price' => '12.3456']],
        ]);
        $key = array_key_first($page->get('data.variants'));
        $page->assertFormFieldIsHidden('sale_price')->assertFormFieldIsEnabled('variants.'.$key.'.sale_price');
        $page->set('data.sale_price', '99.1234')->set('data.has_fixed_selling_price', true)
            ->assertFormFieldIsVisible('sale_price')->assertFormFieldIsDisabled('variants.'.$key.'.sale_price');
        $this->assertUnifiedDisplay($page, '99.1234');
        $page->set('data.sale_price', '80.4321');
        $this->assertUnifiedDisplay($page, '80.4321');
        $page->assertSet('data.variants.'.$key.'.sale_price', '12.3456');
        $page->set('data.has_fixed_selling_price', false)->assertFormFieldIsEnabled('variants.'.$key.'.sale_price')
            ->assertFormFieldIsHidden('sale_price')->assertSet('data.variants.'.$key.'.sale_price', '12.3456')
            ->call('create')->assertHasNoFormErrors();
        $variant = Product::where('name', 'Reactive pricing')->sole()->variants()->sole();
        $this->assertSame('12.3456', app(SellingPriceResolver::class)->resolve($variant));
    }

    public function test_unified_create_persists_server_price_without_disabled_field_dehydration(): void
    {
        Livewire::test(CreateProduct::class)->fillForm([
            'name' => 'Unified creation', 'has_fixed_selling_price' => true, 'sale_price' => '54.3210',
            'variants' => [['sale_price' => '1.0000']],
        ])->call('create')->assertHasNoFormErrors();
        $variant = Product::where('name', 'Unified creation')->sole()->variants()->sole();
        $this->assertSame('54.3210', $variant->sale_price);
        $this->assertSame('54.3210', app(SellingPriceResolver::class)->resolve($variant));
    }

    public function test_edit_mode_changes_preserve_saved_individual_and_shared_prices(): void
    {
        $variant = $this->variant();
        $page = Livewire::test(EditProduct::class, ['record' => $variant->product->getRouteKey()])
            ->assertSet('data.has_fixed_selling_price', true)->assertSet('data.sale_price', '99.1234')
            ->set('data.sale_price', '75.4321')->call('save')->assertHasNoFormErrors();
        $this->assertSame('75.4321', app(SellingPriceResolver::class)->resolve($variant->fresh()));
        $this->assertSame('12.3456', $variant->fresh()->sale_price);
        $page->set('data.has_fixed_selling_price', false)->assertFormFieldIsHidden('sale_price')->call('save')->assertHasNoFormErrors();
        $this->assertSame('12.3456', app(SellingPriceResolver::class)->resolve($variant->fresh()));
        $this->assertSame('75.4321', $variant->product->fresh()->sale_price);
    }

    public function test_edit_passes_unsaved_reactive_pricing_context_to_variants(): void
    {
        $variant = $this->variant(false);
        $manager = $this->relation($variant->product, ['unified' => true, 'shared' => '88.7654']);
        $this->assertUnifiedDisplay($manager, '88.7654');
        $this->assertSame('12.3456', collect($manager->get('variantEditorData.variants'))->first()['sale_price']);
        $this->assertSame('12.3456', $variant->fresh()->sale_price);
    }

    public function test_unified_variant_create_and_edit_forms_display_shared_price_and_preserve_stored_price(): void
    {
        $variant = $this->variant();
        $manager = $this->relation($variant->product);
        $this->assertUnifiedDisplay($manager, '99.1234');
        $manager->set('variantEditorData.variants.0.sale_price', '1')
            ->call('saveVariantEditor')->assertHasNoErrors();
        $this->assertSame('12.3456', $variant->fresh()->sale_price);
        $size = Size::factory()->create();
        $manager = $this->relation($variant->product);
        $manager->set('variantEditorData.size_ids', [$variant->size_id, $size->id]);
        $rows = $manager->get('variantEditorData.variants');
        $newKey = collect($rows)->search(fn (array $row): bool => blank($row['variant_id'] ?? null) && (int) $row['size_id'] === (int) $size->id);
        $this->assertNotFalse($newKey);
        $manager->assertSeeHtml('value="99.1234"')->call('saveVariantEditor')->assertHasNoErrors();
        $created = $variant->product->variants()->whereKeyNot($variant->id)->sole();
        $this->assertSame('99.1234', $created->sale_price);
    }

    public function test_edit_variant_page_uses_the_inline_matrix_for_unified_and_individual_prices(): void
    {
        $variant = $this->variant();
        $page = $this->relation($variant->product);
        $page->assertSeeHtml('fox-variant-matrix');
        $page->assertDontSee(__('Shared selling price'))
            ->assertDontSee(__('product_lifecycle.shared_reference_cost'))
            ->assertDontSee(__('product_lifecycle.shared_active_status'))
            ->assertDontSee(__('product_lifecycle.apply_to_all'))
            ->assertDontSee(__('product_lifecycle.profitability_preview_source'))
            ->assertDontSee(__('product_lifecycle.remove_variant'))
            ->assertSee(__('product_lifecycle.reference_cost'))
            ->assertSee(__('product_lifecycle.active_status'));
        $this->assertStringContainsString(__('product_lifecycle.variant_actions'), $page->html());
        $this->assertUnifiedDisplay($page, '99.1234');

        $unifiedPricingDisabled = $this->variant(false);
        $individualPage = $this->relation($unifiedPricingDisabled->product);
        $individualPage->assertSeeHtml('fox-variant-matrix')->assertSee('12.3456');

        $newSize = Size::factory()->create();
        $page->set('variantEditorData.size_ids', [$variant->size_id, $newSize->id])
            ->assertSee(__('product_lifecycle.remove_variant'));
    }

    public function test_variant_matrix_updates_only_changed_prices_and_preserves_shared_price_overrides(): void
    {
        $product = Product::factory()->create(['has_fixed_selling_price' => true, 'sale_price' => '99.1234']);
        $variants = collect([
            ['sale_price' => '12.3456', 'has_custom_sale_price' => false],
            ['sale_price' => '23.4567', 'has_custom_sale_price' => false],
            ['sale_price' => '34.5678', 'has_custom_sale_price' => true],
        ])->map(fn (array $data): ProductVariant => ProductVariant::factory()->create([
            ...$data,
            'product_id' => $product->id,
            'size_id' => Size::factory()->create()->id,
        ]));
        [$first, $second, $unselected] = $variants->all();

        $this->updateVariantEditorRow($first, ['has_custom_sale_price' => true, 'sale_price' => '45.6789'])->assertHasNoErrors();
        $this->updateVariantEditorRow($second, ['has_custom_sale_price' => true, 'sale_price' => '45.6789'])->assertHasNoErrors();

        foreach ([$first, $second] as $variant) {
            $variant->refresh();
            $this->assertSame('45.6789', $variant->sale_price);
            $this->assertTrue($variant->has_custom_sale_price);
            $this->assertSame('45.6789', app(SellingPriceResolver::class)->resolve($variant));
        }
        $this->assertSame('34.5678', $unselected->fresh()->sale_price);
        $this->assertTrue($unselected->fresh()->has_custom_sale_price);

        $this->updateVariantEditorRow($first, ['has_custom_sale_price' => false])->assertHasNoErrors();
        $first->refresh();
        $this->assertSame('45.6789', $first->sale_price);
        $this->assertFalse($first->has_custom_sale_price);
        $this->assertSame('99.1234', app(SellingPriceResolver::class)->resolve($first));

        $second->refresh();
        $this->assertSame('45.6789', $second->sale_price);
        $this->assertTrue($second->has_custom_sale_price);
        $this->assertSame('34.5678', $unselected->fresh()->sale_price);

        $product->update(['has_fixed_selling_price' => false]);
        $this->updateVariantEditorRow($first, ['sale_price' => '67.8901'])->assertHasNoErrors();
        $this->assertSame('67.8901', $first->fresh()->sale_price);
        $this->assertFalse($first->fresh()->has_custom_sale_price);
        $this->assertSame('34.5678', $unselected->fresh()->sale_price);
    }

    public function test_selecting_a_color_selects_all_active_sizes_and_creates_the_kept_variants_at_once(): void
    {
        Size::query()->update(['is_active' => false]);
        $sizes = Size::factory()->count(3)->sequence(
            ['name' => 'Small', 'sort_order' => 1],
            ['name' => 'Medium', 'sort_order' => 2],
            ['name' => 'Large', 'sort_order' => 3],
        )->create(['is_active' => true]);
        $color = Color::factory()->create(['is_active' => true]);
        $product = Product::factory()->create(['has_fixed_selling_price' => true, 'sale_price' => '49.1234']);

        $manager = $this->relation($product)->set('variantEditorData.color_ids', [$color->id])
            ->set('variantEditorData.size_ids', $sizes->take(2)->modelKeys());
        $manager->call('saveVariantEditor')->assertHasNoErrors();

        $variants = $product->variants()->orderBy('size_id')->get();
        $this->assertCount(2, $variants);
        $this->assertEqualsCanonicalizing($sizes->take(2)->pluck('id')->all(), $variants->pluck('size_id')->all());
        $this->assertTrue($variants->every(fn (ProductVariant $variant): bool => $variant->color_id === $color->id
            && $variant->sale_price === '49.1234'
            && filled($variant->sku)
            && filled($variant->barcode)));
    }

    public function test_variant_form_creates_and_selects_inline_color_and_size_without_losing_unsaved_data(): void
    {
        $product = Product::factory()->create(['has_fixed_selling_price' => false]);

        $manager = $this->relation($product);
        $manager->callAction(TestAction::make('createColor')->schemaComponent('color_ids'), data: [
            'name' => 'Inline Navy', 'sort_order' => 4, 'hex_code' => '#123456', 'is_active' => true,
        ])->assertHasNoFormErrors();
        $color = Color::query()->where('name', 'Inline Navy')->sole();
        $manager->callAction(TestAction::make('createSize')->schemaComponent('size_ids'), data: [
            'name' => 'Inline XL', 'sort_order' => 5, 'is_active' => true,
        ])->assertHasNoFormErrors();
        $size = Size::query()->where('name', 'Inline XL')->sole();
        $this->assertEqualsCanonicalizing([$color->id], $manager->get('variantEditorData.color_ids'));
        $this->assertEqualsCanonicalizing([$size->id], $manager->get('variantEditorData.size_ids'));
        $newRowKey = collect($manager->get('variantEditorData.variants'))->search(fn (array $row): bool => blank($row['variant_id'] ?? null));
        $manager->set('variantEditorData.variants.'.$newRowKey.'.sale_price', '27.4321')
            ->call('saveVariantEditor')->assertHasNoErrors();
        $this->assertSame('27.4321', $product->variants()->sole()->sale_price);
    }

    public function test_individual_variant_forms_and_inline_editing_accept_four_decimal_prices(): void
    {
        $variant = $this->variant(false);
        $this->updateVariantEditorRow($variant, ['sale_price' => '22.6789'])->assertHasNoErrors();
        $this->assertSame('22.6789', $variant->fresh()->sale_price);
        $this->updateVariantEditorRow($variant, ['sale_price' => '25.4321'])->assertHasNoErrors();
        $this->assertSame('25.4321', $variant->fresh()->sale_price);
        $manager = $this->relation($variant->product);
        $newSize = Size::factory()->create();
        $manager->set('variantEditorData.size_ids', [$variant->size_id, $newSize->id]);
        $newRowKey = collect($manager->get('variantEditorData.variants'))->search(fn (array $row): bool => blank($row['variant_id'] ?? null));
        $manager->set('variantEditorData.variants.'.$newRowKey.'.sale_price', '30.9876')
            ->call('saveVariantEditor')->assertHasNoErrors();
        $this->assertSame('30.9876', $variant->product->variants()->whereKeyNot($variant->id)->sole()->sale_price);
    }

    public function test_missing_individual_price_uses_previous_shared_price_and_zero_is_preserved(): void
    {
        $page = Livewire::test(CreateProduct::class)->fillForm([
            'name' => 'Initialize prices', 'has_fixed_selling_price' => true, 'sale_price' => '44.1234',
            'variants' => [['sale_price' => null], ['sale_price' => '0.0000']],
        ])->set('data.has_fixed_selling_price', false);
        $this->assertSame(['44.1234', '0.0000'], array_column($page->get('data.variants'), 'sale_price'));
        $product = Product::factory()->create(['has_fixed_selling_price' => false, 'sale_price' => '44.1234']);
        $this->assertSame('44.1234', app(ProductVariantManager::class)->save(auth()->user(), $product, [])->sale_price);
    }

    public function test_services_reject_forged_individual_price_on_unified_create_and_edit(): void
    {
        $variant = $this->variant();
        foreach ([null, $variant] as $record) {
            try {
                app(ProductVariantManager::class)->save(auth()->user(), $variant->product, ['sale_price' => '1'], $record);
                $this->fail('Unified price override was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('sale_price', $exception->errors());
            }
        }
        try {
            app(ProductCreationManager::class)->create(auth()->user(), ['name' => 'Forged pricing',
                'has_fixed_selling_price' => true, 'sale_price' => '99', 'variants' => [['sale_price' => '1']]]);
            $this->fail('Unified create override was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('variants.0.sale_price', $exception->errors());
        }
        $this->assertDatabaseMissing('products', ['name' => 'Forged pricing']);
        $this->assertSame('12.3456', $variant->fresh()->sale_price);
    }

    public static function invalidPrices(): array
    {
        return [['-1'], ['1.12345'], ['100000000000000'], ['abc']];
    }

    #[DataProvider('invalidPrices')]
    public function test_validation_applies_to_shared_and_individual_inputs(string $price): void
    {
        Livewire::test(CreateProduct::class)->fillForm(['name' => 'Invalid shared', 'has_fixed_selling_price' => true, 'sale_price' => $price])
            ->call('create')->assertHasFormErrors(['sale_price']);
        $variant = $this->variant(false);
        $this->updateVariantEditorRow($variant, ['sale_price' => $price])->assertHasErrors();
        $this->assertSame('12.3456', $variant->fresh()->sale_price);
    }

    public function test_sales_and_pos_linked_orders_use_effective_price_and_keep_snapshots(): void
    {
        $variant = $this->variant();
        $variant->product->forceFill(['status' => 'active', 'is_active' => true])->save();
        $branch = Location::create(['name' => 'Pricing sales branch', 'type' => 'branch', 'is_active' => true]);
        StockBalance::create(['variant_id' => $variant->id, 'location_id' => $branch->id, 'quantity_on_hand' => '10', 'quantity_available' => '10']);
        $orders = app(SalesOrderService::class);
        $create = fn () => $orders->create(auth()->user(), ['location_id' => $branch->id, 'items' => [
            ['product_id' => $variant->product_id, 'variant_id' => $variant->id, 'quantity' => '1'],
        ]], (string) Str::uuid7());
        $order = $create();
        $device = PosDevice::factory()->create(['location_id' => $branch->id]);
        $session = PosSession::factory()->create(['pos_device_id' => $device->id, 'location_id' => $branch->id]);
        $transaction = PosTransaction::factory()->create(['pos_session_id' => $session->id, 'sales_order_id' => $order->id]);
        $before = $order->items()->first()->getAttributes();
        $this->assertSame('99.123400', $order->items()->first()->unit_price);
        Livewire::test(EditProduct::class, ['record' => $variant->product->getRouteKey()])
            ->set('data.has_fixed_selling_price', false)->call('save')->assertHasNoFormErrors();
        $this->assertSame('12.345600', $create()->items()->first()->unit_price);
        $this->assertSame('12.3456', app(SellingPriceResolver::class)->resolve($variant->fresh()));
        $this->assertSame($before, $transaction->fresh()->salesOrder->items()->first()->getAttributes());
    }

    public function test_custom_override_survives_unified_price_changes_and_pos_uses_the_effective_price(): void
    {
        $variant = $this->variant();
        $variant->product->forceFill(['status' => 'active', 'is_active' => true])->save();
        $branch = Location::create(['name' => 'Override POS branch', 'type' => 'branch', 'is_active' => true]);
        StockBalance::create(['variant_id' => $variant->id, 'location_id' => $branch->id, 'quantity_on_hand' => '10', 'quantity_available' => '10']);

        app(ProductVariantManager::class)->save(auth()->user(), $variant->product, [
            'has_custom_sale_price' => true,
            'sale_price' => '45.6789',
        ], $variant);
        $variant->product->update(['sale_price' => '120.0000']);

        $this->assertSame('45.6789', app(SellingPriceResolver::class)->resolve($variant->fresh()));
        $catalog = app(PosTerminalCatalog::class)->productPage(auth()->user(), $branch->id, [], 1);
        $catalogVariant = collect($catalog['items'])->firstWhere('id', $variant->product_id)['variants'][0];
        $this->assertSame('45.6789', $catalogVariant['price']);

        app(ProductVariantManager::class)->save(auth()->user(), $variant->product, [
            'has_custom_sale_price' => false,
        ], $variant->fresh());

        $this->assertSame('120.0000', app(SellingPriceResolver::class)->resolve($variant->fresh()));
        $this->assertSame('45.6789', $variant->fresh()->sale_price);
    }

    public function test_high_precision_shared_and_individual_prices_are_not_converted_to_floats(): void
    {
        $price = '99999999999999.1234';
        Livewire::test(CreateProduct::class)->fillForm(['name' => 'Precise shared',
            'has_fixed_selling_price' => true, 'sale_price' => $price, 'variants' => [[]]])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame($price, Product::where('name', 'Precise shared')->sole()->sale_price);
        $variant = $this->variant(false);
        $this->updateVariantEditorRow($variant, ['sale_price' => $price])->assertHasNoErrors();
        $this->assertSame($price, $variant->fresh()->sale_price);
    }

    public function test_price_permission_still_controls_form_fields_and_service_mutations(): void
    {
        $variant = $this->variant(false);
        $location = Location::create(['name' => 'Pricing permission branch', 'type' => 'branch', 'is_active' => true]);
        $user = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        $user->locations()->attach($location);
        app(LocationContext::class)->setFor($user, $location->id);
        $role = Role::create(['name' => 'pricing-reader', 'guard_name' => 'web', 'location_id' => $location->id]);
        $role->givePermissionTo(['products.view', 'products.update', 'products.variants.update']);
        $user->assignRole($role);
        $this->actingAs($user);
        Livewire::test(EditProduct::class, ['record' => $variant->product->getRouteKey()])
            ->assertFormFieldIsDisabled('has_fixed_selling_price');
        $this->updateVariantEditorRow($variant, ['sale_price' => '1'])->assertHasNoErrors();
        $this->assertSame('12.3456', $variant->fresh()->sale_price);
        $this->expectException(HttpException::class);
        app(ProductVariantManager::class)->save($user, $variant->product, ['sale_price' => '1'], $variant);
    }
}

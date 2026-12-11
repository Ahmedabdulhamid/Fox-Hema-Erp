<?php

namespace Tests\Unit;

use App\Filament\ProductGroupStateAdapter;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ProductGroupStateAdapterTest extends TestCase
{
    public function test_flat_lines_round_trip_without_losing_line_data(): void
    {
        $items = [
            ['id' => 10, 'product_id' => 4, 'variant_id' => 101, 'color_id' => 2, 'quantity' => '5', 'unit_price' => '10.0000', 'discount_id' => 7, 'tax_ids' => [3], 'notes' => 'Black XS'],
            ['id' => 11, 'product_id' => 4, 'variant_id' => 102, 'color_id' => 2, 'quantity' => '6', 'unit_price' => '11.0000', 'discount_id' => null, 'tax_ids' => [3], 'notes' => null],
            ['id' => 12, 'product_id' => 4, 'variant_id' => 103, 'color_id' => 5, 'quantity' => '7', 'unit_price' => '12.0000', 'discount_id' => 8, 'tax_ids' => [], 'notes' => 'Red 40'],
            ['id' => 20, 'product_id' => 9, 'variant_id' => 201, 'quantity' => '2', 'unit_price' => '30.0000', 'discount_id' => null, 'tax_ids' => [4], 'notes' => 'Second product'],
        ];

        $groups = ProductGroupStateAdapter::groupLines($items);

        $this->assertCount(2, $groups);
        $this->assertSame([101, 102, 103], $groups[0]['variant_ids']);
        $this->assertSame([2, 5], $groups[0]['color_ids']);
        $this->assertSame($items, ProductGroupStateAdapter::flattenGroups($groups));
    }

    public function test_purchase_modes_and_existing_ids_are_preserved(): void
    {
        $items = [
            ['id' => 1, 'product_id' => 10, 'variant_id' => 100, 'receiving_mode' => 'unknown', 'quantity' => '5', 'unit_price' => '20'],
            ['id' => 2, 'product_id' => 11, 'variant_id' => 110, 'receiving_mode' => 'standard', 'quantity' => '3', 'unit_price' => '30'],
            ['id' => 3, 'product_id' => 12, 'variant_id' => 120, 'receiving_mode' => 'known', 'quantity' => '4', 'unit_price' => '40'],
        ];

        $this->assertSame($items, ProductGroupStateAdapter::flattenGroups(ProductGroupStateAdapter::groupLines($items)));
        $this->assertSame(['unknown', 'standard', 'known'], array_column(ProductGroupStateAdapter::groupLines($items), 'receiving_mode'));
    }

    public function test_empty_groups_are_ignored_and_invalid_lines_are_rejected(): void
    {
        $this->assertSame([], ProductGroupStateAdapter::flattenGroups([[], ['product_id' => 1, 'variants' => []]]));
        $this->assertSame([], ProductGroupStateAdapter::groupLines([[]]));
        $this->expectException(InvalidArgumentException::class);
        ProductGroupStateAdapter::groupLines([['variant_id' => 10]]);
    }

    public function test_duplicate_new_variants_can_be_removed_without_collapsing_saved_lines(): void
    {
        $groups = [[
            'product_id' => 4,
            'variants' => [
                ['variant_id' => 101, 'quantity' => '1'],
                ['variant_id' => 101, 'quantity' => '2'],
                ['id' => 99, 'variant_id' => 101, 'quantity' => '3'],
            ],
        ]];

        $this->assertCount(3, ProductGroupStateAdapter::flattenGroups($groups));
        $this->assertCount(2, ProductGroupStateAdapter::flattenGroups($groups, true));
    }
}

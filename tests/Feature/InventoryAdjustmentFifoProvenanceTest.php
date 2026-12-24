<?php

namespace Tests\Feature;

use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\SizeAllocationItem;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\InventoryCosting\Models\FifoLayer;
use App\Modules\InventoryCosting\Models\InventoryCostEntry;
use App\Modules\InventoryCosting\Services\StockIssueValuationService;
use App\Modules\Purchasing\Models\PurchaseReceipt;
use App\Modules\Purchasing\Models\PurchaseReceiptItem;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InventoryAdjustmentFifoProvenanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $connection = new Connection(function (): never {
            throw new \LogicException('FIFO provenance checks cannot access a database.');
        });
        $resolver = new ConnectionResolver(['provenance' => $connection]);
        $resolver->setDefaultConnection('provenance');
        Model::setConnectionResolver($resolver);
    }

    public function test_posted_positive_adjustment_is_a_valid_fifo_receipt_source(): void
    {
        [$layer] = $this->adjustmentLayer();
        [$lineage, $source] = app(StockIssueValuationService::class)->receiptProvenance($layer);
        $this->assertSame(117, $lineage[0]['id']);
        $this->assertSame(24, $source['id']);
        $this->assertSame('inventory_adjustment', $source['type']);
    }

    public function test_consuming_an_adjustment_layer_does_not_change_immutable_receipt_evidence(): void
    {
        [$layer] = $this->adjustmentLayer();
        $service = app(StockIssueValuationService::class);
        $evidence = json_encode($service->receiptProvenance($layer), JSON_THROW_ON_ERROR);
        $layer->remaining_qty = '1.0000';
        $layer->remaining_value = '100.0000';
        $this->assertSame($evidence, json_encode($service->receiptProvenance($layer), JSON_THROW_ON_ERROR));
    }

    public function test_size_allocation_children_keep_the_original_adjustment_provenance(): void
    {
        [$root] = $this->adjustmentLayer();
        $child = new FifoLayer;
        $child->setRawAttributes($root->getAttributes(), true);
        $child->forceFill(['id' => 118, 'variant_id' => 44, 'source_layer_id' => $root->id]);
        $child->setRelation('sourceLayer', $root);
        $child->setRelation('stockMovement', new StockMovement(['reference_type' => SizeAllocationItem::class]));
        [$lineage, $source] = app(StockIssueValuationService::class)->receiptProvenance($child);
        $this->assertSame([118, 117], array_column($lineage, 'id'));
        $this->assertSame(24, $source['id']);
    }

    public function test_posting_timestamp_can_follow_layer_creation_across_a_second_boundary(): void
    {
        [$layer, $adjustment] = $this->adjustmentLayer();
        $adjustment->posted_at = '2026-12-23 17:41:03';
        $this->assertSame(24, app(StockIssueValuationService::class)->receiptProvenance($layer)[1]['id']);
    }

    #[TestWith(['adjustment', 'status', 'draft'])]
    #[TestWith(['adjustment', 'status', 'reversed'])]
    #[TestWith(['adjustment', 'stock_movement_id', 280])]
    #[TestWith(['adjustment', 'location_id', 3])]
    #[TestWith(['adjustment', 'variant_id', 44])]
    #[TestWith(['adjustment', 'physical_quantity', '13.0000'])]
    #[TestWith(['adjustment', 'posted_by', null])]
    #[TestWith(['adjustment', 'reversal_stock_movement_id', 300])]
    #[TestWith(['adjustment', 'posted_at', '2026-12-23 17:41:01'])]
    #[TestWith(['layer', 'received_at', '2026-12-22 17:41:02'])]
    #[TestWith(['layer', 'initial_value', '999.0000'])]
    #[TestWith(['entry', 'method', 'avco'])]
    #[TestWith(['entry', 'quantity', '3.0000'])]
    #[TestWith(['entry', 'unit_cost', '999.000000'])]
    #[TestWith(['movement', 'posting_payload_hash', 'invalid'])]
    public function test_inconsistent_adjustment_evidence_still_blocks_posting(string $target, string $attribute, mixed $value): void
    {
        [$layer, $adjustment, $movement, $entry] = $this->adjustmentLayer();
        $models = compact('layer', 'adjustment', 'movement', 'entry');
        $models[$target]->setAttribute($attribute, $value);
        $this->expectException(ValidationException::class);
        app(StockIssueValuationService::class)->receiptProvenance($layer);
    }

    public function test_missing_adjustment_document_still_blocks_posting(): void
    {
        [$layer, , $movement] = $this->adjustmentLayer();
        $movement->setRelation('reference', null);
        $this->expectException(ValidationException::class);
        app(StockIssueValuationService::class)->receiptProvenance($layer);
    }

    public function test_purchase_receipt_evidence_keeps_its_existing_format(): void
    {
        [$layer, , $movement] = $this->adjustmentLayer();
        $movement->reference_type = PurchaseReceiptItem::class;
        $receipt = (new PurchaseReceipt)->forceFill(['id' => 17, 'receipt_number' => 'GRN-17', 'status' => 'posted', 'posted_at' => $layer->received_at]);
        $item = new PurchaseReceiptItem;
        $item->setRelation('purchaseReceipt', $receipt);
        $movement->setRelation('purchaseReceiptItem', $item);
        $movement->inventoryCostEntry->entry_type = 'receipt';
        $this->assertSame(json_encode($receipt->only(['id', 'receipt_number', 'posted_at']), JSON_THROW_ON_ERROR),
            json_encode(app(StockIssueValuationService::class)->receiptProvenance($layer)[1], JSON_THROW_ON_ERROR));
    }

    /** @return array{FifoLayer, InventoryAdjustment, StockMovement, InventoryCostEntry} */
    private function adjustmentLayer(): array
    {
        $date = '2026-12-23 17:41:02';
        $adjustment = new InventoryAdjustment(['id' => 24, 'uuid' => 'adjustment-24', 'status' => 'posted',
            'variant_id' => 43, 'location_id' => 4, 'stock_movement_id' => 279, 'observed_on_hand' => '10.0000',
            'physical_quantity' => '12.0000', 'acquisition_unit_cost' => '100.000000', 'posted_at' => $date, 'posted_by' => 1]);
        $payload = ['variant_id' => 43, 'location_id' => 4, 'type' => 'adjustment', 'quantity' => '2.0000',
            'unit_cost' => null, 'reference_type' => InventoryAdjustment::class, 'reference_id' => 24,
            'idempotency_key' => 'inventory-adjustment:adjustment-24:post', 'created_by' => 1,
            'system_actor' => null, 'notes' => 'Stock count increase', 'reverses_movement_id' => null];
        $movement = new StockMovement;
        $movement->setRawAttributes($payload + ['id' => 279, 'created_at' => $date, 'valuation_unit_cost' => '100.000000',
            'posting_payload_hash' => hash('sha256', json_encode($payload + ['valuation_unit_cost' => '100.000000'], JSON_THROW_ON_ERROR))], true);
        $entry = new InventoryCostEntry(['stock_movement_id' => 279, 'method' => 'fifo', 'entry_type' => 'adjustment',
            'quantity' => '2.0000', 'unit_cost' => '100.000000', 'total_cost' => '200.0000']);
        $movement->setRelation('reference', $adjustment)->setRelation('inventoryCostEntry', $entry);
        $layer = new FifoLayer;
        $layer->forceFill(['id' => 117, 'uuid' => 'layer-117', 'variant_id' => 43, 'stock_movement_id' => 279,
            'quantity' => '2.0000', 'remaining_qty' => '2.0000', 'unit_cost' => '100.000000',
            'initial_value' => '200.0000', 'remaining_value' => '200.0000', 'received_at' => $date, 'available_at' => $date]);
        $layer->setRelation('stockMovement', $movement);

        return [$layer, $adjustment, $movement, $entry];
    }
}

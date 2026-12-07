<?php

namespace Tests\Feature;

use App\Modules\AccessManagement\Models\User;
use App\Modules\Purchasing\Filament\Resources\SupplierReturns\Pages\CreateSupplierReturn;
use App\Modules\Purchasing\Filament\Resources\SupplierReturns\SupplierReturnResource;
use App\Modules\Purchasing\Models\PurchaseReceipt;
use App\Modules\Purchasing\Services\SupplierReturnService;
use Brick\Math\BigDecimal;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SupplierReturnSubmissionSmokeTest extends TestCase
{
    use DatabaseTransactions;

    public function test_supplier_return_submission_notifies_and_redirects_to_details(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $receipt = PurchaseReceipt::query()->where('status', 'posted')->with('purchaseOrder:id,supplier_id')->findOrFail(3);
        $row = app(SupplierReturnService::class)->eligibleVariants((int) $receipt->purchaseOrder->supplier_id, (int) $receipt->location_id)
            ->first(fn (object $item): bool => BigDecimal::of($item->maximum ?? 0)->isPositive());

        $this->assertNotNull($row);

        $component = Livewire::actingAs(User::findOrFail(1))->test(CreateSupplierReturn::class)
            ->set('data', [
                'idempotency_key' => (string) Str::uuid7(),
                'supplier_id' => $receipt->purchaseOrder->supplier_id,
                'location_id' => $receipt->location_id,
                'product_ids' => [$row->product_id],
                'reason' => 'Focused submission verification',
                'items' => [[
                    'variant_id' => $row->variant_id,
                    'product_id' => $row->product_id,
                    'product' => $row->product_name,
                    'color' => $row->color_name,
                    'color_hex' => $row->color_hex,
                    'size' => $row->size_name,
                    'on_hand' => $row->on_hand,
                    'reserved' => $row->reserved,
                    'available' => $row->available,
                    'maximum' => $row->maximum,
                    'unit_value' => $row->unit_value,
                    'quantity' => 1,
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified(__('supplier_returns.posted'));

        $record = $component->get('record');
        $this->assertNotNull($record);
        $component->assertRedirect(SupplierReturnResource::getUrl('view', ['record' => $record]));
    }
}

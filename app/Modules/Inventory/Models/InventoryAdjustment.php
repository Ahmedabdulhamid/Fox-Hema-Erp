<?php

namespace App\Modules\Inventory\Models;

use App\Modules\AccessManagement\Models\DocumentNumber;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\User;
use App\Modules\Products\Models\ProductVariant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InventoryAdjustment extends Model
{
    protected $table = 'inventory_adjustment_drafts';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function getDisplayReferenceAttribute(): string
    {
        return $this->documentNumber?->number ?? __('inventory.adjustments.legacy_reference', ['id' => $this->id]);
    }

    public function documentNumber(): HasOne
    {
        return $this->hasOne(DocumentNumber::class, 'document_uuid', 'uuid')->where('document_type', 'ADJ');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'stock_movement_id');
    }

    public function reversalStockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'reversal_stock_movement_id');
    }

    protected function casts(): array
    {
        return [
            'observed_on_hand' => 'decimal:4',
            'observed_reserved' => 'decimal:4',
            'physical_quantity' => 'decimal:4',
            'acquisition_unit_cost' => 'decimal:6',
            'cancelled_at' => 'datetime',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }
}

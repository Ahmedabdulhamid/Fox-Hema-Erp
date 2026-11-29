<?php

namespace App\Modules\POS\Models;

use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\User;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\StockTransfer\Models\StockTransfer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class StockReplenishmentRequest extends Model
{
    protected $table = 'pos_stock_replenishment_requests';

    protected $fillable = [
        'location_id',
        'variant_id',
        'requested_by',
        'idempotency_key',
        'product_name',
        'variant_image_path',
        'product_image_path',
        'color',
        'size',
        'available_quantity',
        'requested_quantity',
        'notes',
        'requested_at',
        'approved_quantity',
        'approval_notes',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'fulfilled_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'available_quantity' => 'decimal:4',
            'requested_quantity' => 'decimal:4',
            'approved_quantity' => 'decimal:4',
            'requested_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime',
            'fulfilled_at' => 'immutable_datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function stockTransfers(): BelongsToMany
    {
        return $this->belongsToMany(StockTransfer::class, 'stock_replenishment_request_transfers', 'stock_replenishment_request_id')
            ->withPivot(['linked_by'])->withTimestamps();
    }
}

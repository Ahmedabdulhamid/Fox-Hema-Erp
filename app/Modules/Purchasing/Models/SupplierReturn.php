<?php

namespace App\Modules\Purchasing\Models;

use App\Models\Concerns\HasDocumentNumber;
use App\Models\Concerns\HasPublicUuid;
use App\Modules\AccessManagement\Models\Location;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierReturn extends Model
{
    use HasDocumentNumber, HasPublicUuid;

    public const DOCUMENT_TYPE = 'SRT';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['return_date' => 'date', 'total_amount' => 'decimal:4', 'credit_amount' => 'decimal:4'];
    }

    public function purchaseReceipt(): BelongsTo
    {
        return $this->belongsTo(PurchaseReceipt::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplierReturnItem::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function getStatusAttribute(): string
    {
        return 'posted';
    }
}

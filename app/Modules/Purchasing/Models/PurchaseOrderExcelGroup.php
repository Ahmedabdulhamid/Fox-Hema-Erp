<?php

namespace App\Modules\Purchasing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderExcelGroup extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['error' => 'array'];
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderExcelOperation::class, 'operation_id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }
}

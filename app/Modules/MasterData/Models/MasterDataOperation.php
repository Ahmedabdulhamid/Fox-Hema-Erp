<?php

namespace App\Modules\MasterData\Models;

use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

class MasterDataOperation extends Model
{
    use HasPublicUuid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'selected_ids' => 'array',
            'filter_state' => 'array',
            'errors' => 'array',
            'notification_sent' => 'boolean',
            'lease_until' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function rows()
    {
        return $this->hasMany(MasterDataOperationRow::class, 'operation_id');
    }

    public function chunks()
    {
        return $this->hasMany(MasterDataOperationChunk::class, 'operation_id');
    }
}

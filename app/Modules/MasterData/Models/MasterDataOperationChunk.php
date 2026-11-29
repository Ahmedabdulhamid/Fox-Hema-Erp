<?php

namespace App\Modules\MasterData\Models;

use Illuminate\Database\Eloquent\Model;

class MasterDataOperationChunk extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['completed_at' => 'datetime'];
    }
}

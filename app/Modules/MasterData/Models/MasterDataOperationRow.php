<?php

namespace App\Modules\MasterData\Models;

use Illuminate\Database\Eloquent\Model;

class MasterDataOperationRow extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}

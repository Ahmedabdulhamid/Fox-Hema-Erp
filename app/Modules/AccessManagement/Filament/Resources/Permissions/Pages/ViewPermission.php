<?php

namespace App\Modules\AccessManagement\Filament\Resources\Permissions\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\AccessManagement\Filament\Resources\Permissions\PermissionResource;

class ViewPermission extends ViewRecord
{
    protected static string $resource = PermissionResource::class;
}

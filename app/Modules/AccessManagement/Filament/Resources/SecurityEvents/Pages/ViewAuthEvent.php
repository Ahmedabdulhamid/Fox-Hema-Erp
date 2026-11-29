<?php

namespace App\Modules\AccessManagement\Filament\Resources\SecurityEvents\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\AccessManagement\Filament\Resources\SecurityEvents\AuthEventResource;

class ViewAuthEvent extends ViewRecord
{
    protected static string $resource = AuthEventResource::class;
}

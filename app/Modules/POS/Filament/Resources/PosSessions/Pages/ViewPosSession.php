<?php

namespace App\Modules\POS\Filament\Resources\PosSessions\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\POS\Filament\Resources\PosSessions\PosSessionResource;

class ViewPosSession extends ViewRecord
{
    protected static string $resource = PosSessionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PosSessionResource::cashMovementAction(),
            PosSessionResource::closeAction(),
            PosSessionResource::approveAction(),
        ];
    }
}

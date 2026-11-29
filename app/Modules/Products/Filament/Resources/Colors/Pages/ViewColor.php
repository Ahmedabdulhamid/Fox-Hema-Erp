<?php

namespace App\Modules\Products\Filament\Resources\Colors\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\Products\Filament\Resources\Colors\ColorResource;
use Filament\Actions\EditAction;

class ViewColor extends ViewRecord
{
    protected static string $resource = ColorResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}

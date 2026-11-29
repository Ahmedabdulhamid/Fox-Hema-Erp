<?php

namespace App\Modules\Products\Filament\Resources\Categories\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\Products\Filament\Resources\Categories\CategoryResource;
use Filament\Actions\EditAction;

class ViewCategory extends ViewRecord
{
    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}

<?php

namespace App\Modules\Products\Filament\Resources\Brands\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\Products\Filament\Resources\Brands\BrandResource;
use Filament\Actions\EditAction;

class ViewBrand extends ViewRecord
{
    protected static string $resource = BrandResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}

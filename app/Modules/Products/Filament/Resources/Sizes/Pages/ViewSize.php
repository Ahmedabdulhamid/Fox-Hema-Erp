<?php

namespace App\Modules\Products\Filament\Resources\Sizes\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\Products\Filament\Resources\Sizes\SizeResource;
use Filament\Actions\EditAction;

class ViewSize extends ViewRecord
{
    protected static string $resource = SizeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}

<?php

namespace App\Modules\Taxes\Filament\Resources\Taxes\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\Taxes\Filament\Resources\Taxes\TaxResource;
use Filament\Actions\EditAction;

class ViewTax extends ViewRecord
{
    protected static string $resource = TaxResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make()];
    }
}

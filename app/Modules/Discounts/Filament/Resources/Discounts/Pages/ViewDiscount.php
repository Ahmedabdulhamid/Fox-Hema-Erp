<?php

namespace App\Modules\Discounts\Filament\Resources\Discounts\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\Discounts\Filament\Resources\Discounts\DiscountResource;
use Filament\Actions\EditAction;

class ViewDiscount extends ViewRecord
{
    protected static string $resource = DiscountResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make()];
    }
}

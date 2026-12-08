<?php

namespace App\Modules\Products\Filament\Resources\Products\Pages;

use App\Filament\ActionMenu;
use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\Products\Filament\ProductLifecycleActions;
use App\Modules\Products\Filament\Resources\Products\ProductResource;
use Filament\Actions\EditAction;

class ViewProduct extends ViewRecord
{
    use ProductAssignments;

    protected static string $resource = ProductResource::class;

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return __('Product details');
    }

    protected function getHeaderActions(): array
    {
        return [
            ...$this->assignmentActions(),
            ActionMenu::forHeader([EditAction::make(), ...ProductLifecycleActions::productActions()]),
        ];
    }
}

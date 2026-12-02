<?php

namespace App\Modules\AccessManagement\Filament\Widgets;

use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\LocationContext;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Collection;

class LocationsOverview extends Widget
{
    protected string $view = 'access-management::filament.widgets.locations-overview';

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User && ($user->isGlobalSuperAdmin() || $user->can('locations.view'));
    }

    public function locations(): Collection
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return Location::query()->whereRaw('1 = 0')->get();
        }

        $query = Location::query()->withCount('users')->orderByDesc('is_active')->orderBy('name')->limit(6);
        $query = app(LocationContext::class)->scopeLocationQuery($query, $user, 'locations.view');

        return $query->get();
    }
}

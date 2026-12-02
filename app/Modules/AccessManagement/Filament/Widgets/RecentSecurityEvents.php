<?php

namespace App\Modules\AccessManagement\Filament\Widgets;

use App\Modules\AccessManagement\Models\AuthEvent;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\LocationContext;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Collection;

class RecentSecurityEvents extends Widget
{
    protected string $view = 'access-management::filament.widgets.recent-security-events';

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 2];

    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User && ($user->isGlobalSuperAdmin() || $user->can('auth_events.view'));
    }

    public function events(): Collection
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return AuthEvent::query()->whereRaw('1 = 0')->get();
        }

        $query = AuthEvent::query()->with(['actor', 'target', 'location'])->latest('occurred_at')->limit(6);
        if (! $user->isGlobalSuperAdmin()) {
            $query = app(LocationContext::class)->scopeLocationQuery($query, $user, 'auth_events.view');
        }

        return $query->get();
    }
}

<?php

namespace App\Modules\AccessManagement\Filament\Widgets;

use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\PanelAccessAuthorizer;
use App\Modules\AccessManagement\Services\RequestAuthorizationFacts;
use App\Modules\BackupRestore\Services\BackupAccess;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class DashboardHero extends Widget
{
    protected string $view = 'access-management::filament.widgets.dashboard-hero';

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public function currentLocationName(): string
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return __('role_templates.dashboard.no_location');
        }

        $locationId = getPermissionsTeamId();
        if ($locationId === null) {
            return $user->isGlobalSuperAdmin() || app(BackupAccess::class)->allowsPanel($user)
                ? __('role_templates.dashboard.global_scope')
                : __('role_templates.dashboard.no_location');
        }

        if (! $user->isGlobalSuperAdmin() && ! RequestAuthorizationFacts::actorHasLocation($user, (int) $locationId)) {
            return __('role_templates.dashboard.no_location');
        }

        return Location::query()->whereKey($locationId)->where('is_active', true)->value('name')
            ?? __('role_templates.dashboard.no_location');
    }

    /**
     * @return list<array{label: string, url: string}>
     */
    public function landingLinks(): array
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return [];
        }

        return app(PanelAccessAuthorizer::class)->landingLinks($user, Filament::getCurrentOrDefaultPanel());
    }
}

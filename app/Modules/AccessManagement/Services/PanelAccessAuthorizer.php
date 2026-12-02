<?php

namespace App\Modules\AccessManagement\Services;

use App\Modules\AccessManagement\Filament\Pages\Dashboard;
use App\Modules\AccessManagement\Models\User;
use App\Modules\BackupRestore\Services\BackupAccess;
use Closure;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use ReflectionMethod;
use UnitEnum;

class PanelAccessAuthorizer
{
    /**
     * @return list<array{label: string, url: string}>
     */
    public function landingLinks(User $actor, Panel $panel, int $limit = 6): array
    {
        if (! $this->hasValidLocationContext($actor)) {
            return [];
        }

        return $this->asActor($actor, function () use ($panel, $limit): array {
            $links = [];

            foreach ($panel->getResources() as $resource) {
                if (! is_subclass_of($resource, Resource::class)
                    || ! $resource::hasPage('index')
                    || ! $resource::shouldRegisterNavigation()
                    || ! $resource::canAccess()) {
                    continue;
                }

                $label = $this->label($resource::getNavigationLabel() ?? $resource::getPluralModelLabel());
                if ($label !== null) {
                    $links[] = ['label' => $label, 'url' => $resource::getUrl('index', panel: $panel->getId())];
                }

                if (count($links) >= $limit) {
                    return $links;
                }
            }

            foreach ($panel->getPages() as $page) {
                if ($page === Dashboard::class || ! is_subclass_of($page, Page::class) || ! $this->hasExplicitAccessCheck($page)
                    || ! $page::shouldRegisterNavigation() || ! $page::canAccess()) {
                    continue;
                }

                $label = $this->label($page::getNavigationLabel());
                if ($label !== null) {
                    $links[] = ['label' => $label, 'url' => $page::getUrl(panel: $panel->getId())];
                }

                if (count($links) >= $limit) {
                    return $links;
                }
            }

            return $links;
        }, []);
    }

    public function allows(User $actor, Panel $panel): bool
    {
        if (! $this->hasValidLocationContext($actor)) {
            return false;
        }

        return $this->asActor($actor, function () use ($panel): bool {
            foreach ($panel->getResources() as $resource) {
                if (is_subclass_of($resource, Resource::class) && $resource::canAccess()) {
                    return true;
                }
            }

            foreach ($panel->getPages() as $page) {
                if ($page !== Dashboard::class && is_subclass_of($page, Page::class)
                    && $this->hasExplicitAccessCheck($page) && $page::canAccess()) {
                    return true;
                }
            }

            return false;
        }, false);
    }

    private function hasValidLocationContext(User $actor): bool
    {
        if (! $actor->exists || $actor->trashed() || ! $actor->is_active) {
            return false;
        }

        if ($actor->isGlobalSuperAdmin() || app(BackupAccess::class)->allowsPanel($actor)) {
            return true;
        }

        $locationId = getPermissionsTeamId();

        return $locationId !== null
            && RequestAuthorizationFacts::locationIsActive((int) $locationId)
            && RequestAuthorizationFacts::actorHasLocation($actor, (int) $locationId);
    }

    private function hasExplicitAccessCheck(string $page): bool
    {
        if (! method_exists($page, 'canAccess')) {
            return false;
        }

        return (new ReflectionMethod($page, 'canAccess'))->getDeclaringClass()->getName() === $page;
    }

    private function asActor(User $actor, Closure $operation, mixed $fallback): mixed
    {
        $guard = Auth::guard('web');
        if (! $guard instanceof SessionGuard) {
            return $fallback;
        }

        $previousUser = $guard->user();
        $guard->setUser($actor);

        try {
            return $operation();
        } finally {
            if ($previousUser !== null) {
                $guard->setUser($previousUser);
            } else {
                $guard->forgetUser();
            }
        }
    }

    private function label(string|Htmlable|UnitEnum|null $label): ?string
    {
        if ($label instanceof Htmlable) {
            $label = strip_tags($label->toHtml());
        } elseif ($label instanceof UnitEnum) {
            $label = $label instanceof \BackedEnum ? (string) $label->value : $label->name;
        }

        return is_string($label) && trim($label) !== '' ? trim($label) : null;
    }
}

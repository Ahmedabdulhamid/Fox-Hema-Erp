<?php

namespace App\Modules\POS\Filament\Pages;

use App\Modules\AccessManagement\Filament\Pages\Dashboard;
use App\Modules\AccessManagement\Models\User;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Services\PosAccess;
use App\Modules\POS\Services\PosPermissions;
use App\Modules\POS\Services\StockExplorerService;
use App\Services\AppearanceSettings;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class PosStockExplorer extends Page
{
    protected string $view = 'pos.stock-explorer';

    protected static ?string $slug = 'pos-stock-explorer';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public int $locationId;

    /** @var array<string, mixed> */
    #[Locked]
    public array $branding = [];

    #[Url(as: 'q', history: true)]
    public string $query = '';

    #[Url(as: 'brand')]
    public ?int $brandId = null;

    #[Url(as: 'category')]
    public ?int $categoryId = null;

    #[Url(as: 'size')]
    public ?int $sizeId = null;

    #[Url(as: 'color')]
    public ?int $colorId = null;

    #[Url(as: 'location')]
    public ?int $selectedLocationId = null;

    #[Url(as: 'availability')]
    public string $availability = 'all';

    #[Url(as: 'page')]
    public int $resultPage = 1;

    public string $viewMode = 'grid';

    public bool $showDetails = false;

    #[Locked]
    public ?int $productId = null;

    public ?int $detailColorId = null;

    public ?string $refreshedAt = null;

    public static function canAccess(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User
            && app(PosAccess::class)->can($actor, PosPermissions::VIEW)
            && app(PosAccess::class)->can($actor, PosPermissions::STOCK_EXPLORER_VIEW)
            && app(PosAccess::class)->can($actor, PosPermissions::STOCK_EXPLORER_LOCATION_VIEW);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $locationId = getPermissionsTeamId();
        abort_unless($locationId !== null, 403);
        $this->locationId = (int) $locationId;

        $appearance = app(AppearanceSettings::class);
        $this->branding = [
            ...$appearance->get(),
            'logo_url' => $appearance->logoUrl(),
            'receipt_logo_url' => $appearance->receiptLogoUrl(),
            'business' => $appearance->group('business'),
            'receipt' => $appearance->group('receipt'),
            'pos' => $appearance->group('pos'),
        ];
        $this->refresh();
    }

    public function getTitle(): string
    {
        return __('pos.stock_explorer.title');
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['query', 'brandId', 'categoryId', 'sizeId', 'colorId', 'selectedLocationId', 'availability'], true)) {
            $this->resultPage = 1;
            unset($this->results);
        }
    }

    public function refresh(): void
    {
        app(StockExplorerService::class)->locations($this->actor(), $this->locationId);
        unset($this->locations, $this->filterOptions, $this->results, $this->details);
        $this->refreshedAt = now()->format('Y-m-d H:i');
    }

    public function clearFilters(): void
    {
        $this->query = '';
        $this->brandId = $this->categoryId = $this->sizeId = $this->colorId = $this->selectedLocationId = null;
        $this->availability = 'all';
        $this->resultPage = 1;
        unset($this->results);
    }

    public function selectLocation(?int $locationId): void
    {
        abort_unless($locationId === null || collect($this->locations)->contains('id', $locationId), 403);
        $this->selectedLocationId = $locationId;
    }

    public function openDetails(int $productId): void
    {
        app(StockExplorerService::class)->details($this->actor(), $this->locationId, $productId);
        $this->productId = $productId;
        $this->detailColorId = null;
        $this->showDetails = true;
        unset($this->details);
    }

    public function closeDetails(): void
    {
        $this->showDetails = false;
        $this->productId = null;
        $this->detailColorId = null;
        unset($this->details);
    }

    #[Computed]
    public function currentSession(): ?PosSession
    {
        return PosSession::query()->with(['location:id,name,address,phone', 'posDevice:id,device_code'])
            ->where('location_id', $this->locationId)->where('opened_by', auth()->id())
            ->where('status', 'open')->whereNull('closing_started_at')->whereNull('closed_at')->latest('id')->first();
    }

    #[Computed]
    public function branchName(): ?string
    {
        return $this->currentSession?->location?->name;
    }

    #[Computed]
    public function administrationUrl(): ?string
    {
        $actor = auth()->user();

        return $actor instanceof User && $actor->is_active && ! $actor->must_change_password
            && $actor->hasPanelPermissions() && Dashboard::canAccess() ? Dashboard::getUrl(panel: 'admin') : null;
    }

    /** @return list<array<string, mixed>> */
    #[Computed]
    public function locations(): array
    {
        return app(StockExplorerService::class)->locations($this->actor(), $this->locationId);
    }

    /** @return array<string, list<array{id: int, name: string}>> */
    #[Computed]
    public function filterOptions(): array
    {
        return app(StockExplorerService::class)->filterOptions($this->actor(), $this->locationId);
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function results(): array
    {
        return app(StockExplorerService::class)->search($this->actor(), $this->locationId, [
            'q' => $this->query, 'brand_id' => $this->brandId, 'category_id' => $this->categoryId,
            'size_id' => $this->sizeId, 'color_id' => $this->colorId, 'location_id' => $this->selectedLocationId,
            'available_only' => $this->availability === 'available', 'out_of_stock' => $this->availability === 'out',
        ], $this->resultPage);
    }

    /** @return array<string, mixed>|null */
    #[Computed]
    public function details(): ?array
    {
        return $this->productId === null ? null : app(StockExplorerService::class)->details($this->actor(), $this->locationId, $this->productId);
    }

    #[Computed]
    public function activeFilterCount(): int
    {
        return collect([$this->brandId, $this->categoryId, $this->sizeId, $this->colorId, $this->selectedLocationId])
            ->filter(fn (?int $value): bool => $value !== null)->count() + ($this->availability === 'all' ? 0 : 1);
    }

    private function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}

<?php

namespace App\Filament\Pages;

use App\Modules\AccessManagement\Models\User;
use App\Services\AppearanceSettings;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\WithFileUploads;

class GeneralSettings extends Page
{
    use WithFileUploads;

    protected string $view = 'filament.pages.general-settings';

    protected static ?string $slug = 'settings/general';

    /** @var array<string, mixed> */
    public array $settings = [];

    public mixed $logo = null;

    public mixed $darkLogo = null;

    public mixed $favicon = null;

    public mixed $receiptLogo = null;

    public mixed $loginBackground = null;

    public bool $removeLogo = false;

    public bool $removeDarkLogo = false;

    public bool $removeFavicon = false;

    public bool $removeReceiptLogo = false;

    public bool $removeLoginBackground = false;

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->settings = app(AppearanceSettings::class)->get();
    }

    public static function getNavigationGroup(): ?string
    {
        return __('appearance.navigation_group');
    }

    public static function getNavigationLabel(): string
    {
        return __('appearance.navigation_label');
    }

    public static function getNavigationSort(): ?int
    {
        return 990;
    }

    public function getTitle(): string
    {
        return __('appearance.title');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return app(AppearanceSettings::class)->canManage($user instanceof User ? $user : null);
    }

    public function save(): void
    {
        $actor = $this->actor();
        $this->settings = app(AppearanceSettings::class)->save($actor, $this->settings, [
            'logo' => $this->logo,
            'dark_logo' => $this->darkLogo,
            'favicon' => $this->favicon,
            'receipt_logo' => $this->receiptLogo,
            'login_background' => $this->loginBackground,
        ], [
            'logo_path' => $this->removeLogo,
            'dark_logo_path' => $this->removeDarkLogo,
            'favicon_path' => $this->removeFavicon,
            'receipt_logo_path' => $this->removeReceiptLogo,
            'login_background_path' => $this->removeLoginBackground,
        ]);
        $this->resetUploads();
        Notification::make()->success()->title(__('appearance.saved'))->send();
    }

    public function restoreDefaults(): void
    {
        $this->settings = app(AppearanceSettings::class)->restoreDefaults($this->actor());
        $this->resetUploads();
        Notification::make()->success()->title(__('appearance.restored'))->send();
    }

    public function resetSection(string $section): void
    {
        abort_unless(in_array($section, ['business', 'dashboard', 'pos', 'receipt', 'login'], true), 404);
        $this->settings = app(AppearanceSettings::class)->resetGroup($this->actor(), $section);
        Notification::make()->success()->title(__('appearance.section_restored'))->send();
    }

    public function resetBranding(): void
    {
        $this->settings = app(AppearanceSettings::class)->resetGroup($this->actor(), 'branding');
        $this->resetUploads();
        Notification::make()->success()->title(__('appearance.section_restored'))->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('restoreDefaults')
                ->label(__('appearance.restore_defaults'))
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading(__('appearance.restore_confirmation_title'))
                ->modalDescription(__('appearance.restore_confirmation_description'))
                ->action(function (): void {
                    $this->restoreDefaults();
                }),
        ];
    }

    protected function getViewData(): array
    {
        $service = app(AppearanceSettings::class);

        return [
            'presets' => AppearanceSettings::PRESETS,
            'media' => [
                'logo' => $service->logoUrl(),
                'dark_logo' => $service->logoUrl(true),
                'favicon' => $service->faviconUrl(),
                'receipt_logo' => $service->receiptLogoUrl(),
                'login_background' => $service->loginBackgroundUrl(),
            ],
        ];
    }

    private function actor(): User
    {
        abort_unless(static::canAccess(), 403);
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function resetUploads(): void
    {
        $this->reset(['logo', 'darkLogo', 'favicon', 'receiptLogo', 'loginBackground', 'removeLogo', 'removeDarkLogo', 'removeFavicon', 'removeReceiptLogo', 'removeLoginBackground']);
    }
}

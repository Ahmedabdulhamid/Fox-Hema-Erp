<?php

namespace App\Services;

use App\Models\ErpSetting;
use App\Modules\AccessManagement\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Predis\CommunicationException;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Response\ServerException;
use RedisException;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

class AppearanceSettings
{
    public const CACHE_KEY = 'erp.settings.appearance.v2';

    public const RECORD_KEY = 'appearance';

    public const PERMISSION = 'settings.manage';

    /** @var array<string, array<string, string>> */
    public const PRESETS = [
        'original' => ['primary_color' => '#13b8a6', 'sidebar_color' => '#132441', 'topbar_color' => '#ffffff', 'dashboard_color' => '#f4f7fb', 'surface_color' => '#ffffff'],
        'ocean' => ['primary_color' => '#0284c7', 'sidebar_color' => '#0c4a6e', 'topbar_color' => '#ffffff', 'dashboard_color' => '#f0f9ff', 'surface_color' => '#ffffff'],
        'royal' => ['primary_color' => '#6366f1', 'sidebar_color' => '#312e81', 'topbar_color' => '#ffffff', 'dashboard_color' => '#f5f3ff', 'surface_color' => '#ffffff'],
        'forest' => ['primary_color' => '#16a34a', 'sidebar_color' => '#14532d', 'topbar_color' => '#ffffff', 'dashboard_color' => '#f0fdf4', 'surface_color' => '#ffffff'],
        'graphite' => ['primary_color' => '#475569', 'sidebar_color' => '#1e293b', 'topbar_color' => '#ffffff', 'dashboard_color' => '#f1f5f9', 'surface_color' => '#ffffff'],
        'midnight' => ['primary_color' => '#8b5cf6', 'sidebar_color' => '#111827', 'topbar_color' => '#172033', 'dashboard_color' => '#0f172a', 'surface_color' => '#1e293b'],
    ];

    /** @return array<string, mixed> */
    public function defaults(): array
    {
        return app(SettingsRegistry::class)->defaults();
    }

    public function get(?string $key = null, mixed $default = null): mixed
    {
        try {
            $cachedSettings = Cache::rememberForever(self::CACHE_KEY, function (): array {
                try {
                    if (! Schema::hasTable('erp_settings')) {
                        return $this->defaults();
                    }

                    $stored = ErpSetting::query()->find(self::RECORD_KEY)?->value;

                    return $this->normalize(is_array($stored) ? $stored : []);
                } catch (Throwable) {
                    return $this->defaults();
                }
            });
        } catch (CommunicationException|StreamInitException|ServerException|RedisException $exception) {
            Log::warning('ERP appearance settings cache unavailable; using defaults.', [
                'exception' => $exception::class,
            ]);
            $cachedSettings = $this->defaults();
        }

        $settings = $this->normalize($cachedSettings);

        if ($key === null) {
            return $settings;
        }
        $storageKey = app(SettingsRegistry::class)->storageKey($key);

        return $storageKey === null ? $default : ($settings[$storageKey] ?? $default);
    }

    /** @return array<string, mixed> */
    public function group(string $group): array
    {
        $settings = $this->get();

        return collect(app(SettingsRegistry::class)->definitions())
            ->filter(fn (array $definition, string $key): bool => str_starts_with($key, $group.'.'))
            ->mapWithKeys(fn (array $definition, string $key): array => [str($key)->after('.')->toString() => $settings[$definition['storage']]])
            ->all();
    }

    /** @param array<string, mixed> $values */
    public function update(User $actor, array $values): array
    {
        $registry = app(SettingsRegistry::class);
        $unknown = array_values(array_filter(array_keys($values), fn (string $key): bool => $registry->storageKey($key) === null));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['settings' => __('appearance.unknown_settings', ['keys' => implode(', ', $unknown)])]);
        }
        $input = $this->get();
        foreach ($values as $key => $value) {
            $input[$registry->storageKey($key)] = $value;
        }

        return $this->save($actor, $input);
    }

    public function resetGroup(User $actor, string $group): array
    {
        $input = $this->get();
        $remove = [];
        foreach (app(SettingsRegistry::class)->definitions() as $key => $definition) {
            if (! str_starts_with($key, $group.'.')) {
                continue;
            }
            if ($definition['type'] === 'image_path') {
                $remove[$definition['storage']] = true;
            } else {
                $input[$definition['storage']] = $definition['default'];
            }
        }

        return $this->save($actor, $input, remove: $remove);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, UploadedFile|null>  $uploads
     * @param  array<string, bool>  $remove
     * @return array<string, mixed>
     */
    public function save(User $actor, array $input, array $uploads = [], array $remove = []): array
    {
        abort_unless($this->canManage($actor), 403);
        if (! Schema::hasTable('erp_settings')) {
            throw new RuntimeException('The ERP settings table has not been migrated.');
        }

        $validated = $this->validate($input, $uploads);
        $current = $this->get();
        $unknown = array_diff(array_keys($input), array_keys($this->defaults()));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['settings' => __('appearance.unknown_settings', ['keys' => implode(', ', $unknown)])]);
        }
        $editable = collect(app(SettingsRegistry::class)->definitions())
            ->reject(fn (array $definition): bool => $definition['type'] === 'image_path')
            ->mapWithKeys(fn (array $definition): array => [$definition['storage'] => true])->all();
        $next = $this->normalize([...$current, ...array_intersect_key($validated, $editable)]);
        $newPaths = [];
        $obsoletePaths = [];

        try {
            foreach ($this->mediaFields() as $field => [$uploadField, $directory]) {
                $upload = $uploads[$uploadField] ?? null;
                if ($upload instanceof UploadedFile) {
                    $path = $upload->storeAs($directory, Str::uuid().'.'.strtolower($upload->extension()), 'public');
                    if (! is_string($path)) {
                        throw new RuntimeException("Unable to store {$field}.");
                    }
                    $newPaths[] = $path;
                    if (is_string($current[$field] ?? null)) {
                        $obsoletePaths[] = $current[$field];
                    }
                    $next[$field] = $path;
                } elseif (($remove[$field] ?? false) === true) {
                    if (is_string($current[$field] ?? null)) {
                        $obsoletePaths[] = $current[$field];
                    }
                    $next[$field] = null;
                }
            }

            DB::transaction(function () use ($actor, $next): void {
                $record = ErpSetting::query()->lockForUpdate()->find(self::RECORD_KEY);
                ErpSetting::query()->updateOrCreate(
                    ['key' => self::RECORD_KEY],
                    ['value' => $next, 'version' => ($record?->version ?? 0) + 1, 'updated_by' => $actor->getKey()],
                );
            });
        } catch (Throwable $exception) {
            Storage::disk('public')->delete($newPaths);
            throw $exception;
        }

        Cache::forget(self::CACHE_KEY);
        $this->deleteCustomMedia($obsoletePaths);

        return $this->get();
    }

    /** @return array<string, mixed> */
    public function restoreDefaults(User $actor): array
    {
        return $this->save($actor, $this->defaults(), remove: array_fill_keys(array_keys($this->mediaFields()), true));
    }

    public function canManage(?User $actor): bool
    {
        if (! $actor instanceof User || ! $actor->is_active) {
            return false;
        }
        if ($actor->isGlobalSuperAdmin()) {
            return true;
        }

        $registrar = app(PermissionRegistrar::class);
        $originalScope = $registrar->getPermissionsTeamId();
        try {
            $registrar->setPermissionsTeamId(null);
            $actor->unsetRelation('roles')->unsetRelation('permissions');

            return $actor->can(self::PERMISSION);
        } finally {
            $registrar->setPermissionsTeamId($originalScope);
            $actor->unsetRelation('roles')->unsetRelation('permissions');
        }
    }

    public function logoUrl(bool $dark = false): string
    {
        $settings = $this->get();
        $path = $dark ? ($settings['dark_logo_path'] ?: $settings['logo_path']) : $settings['logo_path'];

        return $this->customUrl($this->optimizedMediaPath($path, 512, 512, 'webp') ?? $path)
            ?? asset('images/fox-hema-logo.svg');
    }

    public function faviconUrl(): string
    {
        $path = $this->get()['favicon_path'];

        return $this->customUrl($this->optimizedMediaPath($path, 64, 64, 'png') ?? $path)
            ?? asset('images/fox-hema-icon.svg');
    }

    public function receiptLogoUrl(): string
    {
        $path = $this->get()['receipt_logo_path'];

        return $this->customUrl($this->optimizedMediaPath($path, 512, 512, 'webp') ?? $path)
            ?? $this->logoUrl();
    }

    public function loginBackgroundUrl(): ?string
    {
        $path = $this->get()['login_background_path'];

        return $this->customUrl($this->optimizedMediaPath($path, 1920, 1080, 'webp') ?? $path);
    }

    /** @return array<string, string> */
    public function cssVariables(bool $dark = false): array
    {
        return $this->themeVariables($this->dashboardTheme($dark));
    }

    /** @return array<string, string> */
    public function posCssVariables(bool $dark = false): array
    {
        return $this->themeVariables($this->posTheme($dark));
    }

    /** @return array<string, string> */
    public function dashboardTheme(bool $dark = false): array
    {
        $settings = $this->get();
        $primary = $settings['primary_color'];
        $surface = $dark ? ($settings['dark_surface_color'] ?: $this->mix($settings['surface_color'], '#0e1b2f', 72)) : $settings['surface_color'];

        return [
            'primary' => $primary,
            'primary_hover' => $settings['primary_hover_color'] ?: $this->mix($primary, $dark ? '#ffffff' : '#000000', 16),
            'active' => $settings['active_color'] ?: $this->mix($primary, '#000000', 30),
            'primary_soft' => $this->mix($primary, $surface, $dark ? 82 : 88),
            'sidebar' => $dark ? $this->mix($settings['sidebar_color'], '#020617', 20) : $settings['sidebar_color'],
            'sidebar_text' => $settings['sidebar_text_color'] ?: '#e5ecf6',
            'sidebar_hover' => $settings['sidebar_hover_color'] ?: $this->mix($settings['sidebar_color'], '#ffffff', 10),
            'sidebar_active' => $settings['sidebar_active_color'] ?: ($settings['active_color'] ?: $this->mix($primary, '#000000', 30)),
            'topbar' => $dark ? $this->mix($settings['topbar_color'], '#0e1b2f', 72) : $settings['topbar_color'],
            'canvas' => $dark ? ($settings['dark_dashboard_color'] ?: $this->mix($settings['dashboard_color'], '#07111f', 78)) : $settings['dashboard_color'],
            'surface' => $surface,
            'border' => $settings['border_color'] ?: ($dark ? '#354962' : '#dce4ed'),
            'input_background' => $settings['input_background_color'] ?: $surface,
            'input_border' => $settings['input_border_color'] ?: ($dark ? '#71839b' : '#94a3b8'),
            'input_hover' => $settings['input_hover_color'] ?: ($dark ? '#a4b4cb' : '#64748b'),
            'input_focus' => $settings['input_focus_color'] ?: $primary,
            'input_ring' => $settings['input_ring_color'] ?: $this->mix($primary, $surface, 65),
            'button_text' => $settings['button_text_color'] ?: '#ffffff',
            'text' => $dark ? ($settings['dark_text_color'] ?: '#edf3fa') : ($settings['text_color'] ?: '#15243d'),
            'muted' => $settings['muted_text_color'] ?: ($dark ? '#a4b4cb' : '#65758d'),
        ];
    }

    /** @return array<string, string> */
    public function posTheme(bool $dark = false): array
    {
        $dashboard = $this->dashboardTheme($dark);
        if ($this->get('pos.inherit_theme', true)) {
            return $dashboard;
        }
        $settings = $this->get();
        $hasCustomPrimary = filled($settings['pos_primary_color']);
        $primary = $settings['pos_primary_color'] ?: $dashboard['primary'];
        $surface = $settings['pos_surface_color'] ?: $dashboard['surface'];
        $dashboard['primary'] = $primary;
        $dashboard['primary_hover'] = $settings['pos_primary_hover_color']
            ?: ($hasCustomPrimary ? $this->mix($primary, $dark ? '#ffffff' : '#000000', 16) : $dashboard['primary_hover']);
        $dashboard['active'] = $settings['pos_active_color']
            ?: ($hasCustomPrimary ? $this->mix($primary, '#000000', 30) : $dashboard['active']);
        $dashboard['input_focus'] = $settings['pos_input_focus_color']
            ?: ($hasCustomPrimary ? $primary : $dashboard['input_focus']);
        $dashboard['input_ring'] = $settings['pos_input_ring_color']
            ?: ($hasCustomPrimary ? $this->mix($primary, $surface, 65) : $dashboard['input_ring']);
        $dashboard['sidebar_active'] = $settings['pos_sidebar_active_color']
            ?: (($hasCustomPrimary || filled($settings['pos_active_color'])) ? $dashboard['active'] : $dashboard['sidebar_active']);
        $mapping = [
            'sidebar' => 'pos_sidebar_color', 'topbar' => 'pos_topbar_color', 'canvas' => 'pos_page_color', 'surface' => 'pos_surface_color',
            'border' => 'pos_border_color', 'input_background' => 'pos_input_background_color', 'input_border' => 'pos_input_border_color',
            'input_hover' => 'pos_input_hover_color',
            'text' => 'pos_text_color', 'muted' => 'pos_muted_text_color', 'sidebar_text' => 'pos_sidebar_text_color',
            'sidebar_hover' => 'pos_sidebar_hover_color', 'button_text' => 'pos_button_text_color',
        ];
        foreach ($mapping as $token => $field) {
            $dashboard[$token] = $settings[$field] ?: $dashboard[$token];
        }
        $dashboard['surface'] = $surface;
        $dashboard['primary_soft'] = $this->mix($dashboard['primary'], $dashboard['surface'], $dark ? 82 : 88);

        return $dashboard;
    }

    /** @param array<string, string> $theme @return array<string, string> */
    private function themeVariables(array $theme): array
    {
        return [
            '--fox-primary' => $theme['primary'], '--fox-primary-hover' => $theme['primary_hover'], '--fox-primary-dark' => $theme['primary_hover'],
            '--fox-primary-soft' => $theme['primary_soft'], '--fox-action' => $theme['active'], '--fox-active' => $theme['active'],
            '--fox-sidebar' => $theme['sidebar'], '--fox-sidebar-text' => $theme['sidebar_text'], '--fox-sidebar-hover' => $theme['sidebar_hover'],
            '--fox-sidebar-active' => $theme['sidebar_active'], '--fox-topbar' => $theme['topbar'], '--fox-canvas' => $theme['canvas'],
            '--fox-surface' => $theme['surface'], '--fox-border' => $theme['border'], '--fox-input-background' => $theme['input_background'],
            '--fox-input-border' => $theme['input_border'], '--fox-input-hover' => $theme['input_hover'], '--fox-input-focus' => $theme['input_focus'],
            '--fox-input-ring' => $theme['input_ring'], '--fox-button-text' => $theme['button_text'], '--fox-ink' => $theme['text'], '--fox-muted' => $theme['muted'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, UploadedFile|null>  $uploads
     */
    private function validate(array $input, array $uploads): array
    {
        $data = [...$input, ...array_filter($uploads)];
        foreach ($data as $key => $value) {
            if ($value === '') {
                $data[$key] = null;
            }
        }

        $rules = [
            ...app(SettingsRegistry::class)->rules(),
            'logo' => ['nullable', File::image()->types(['png', 'jpg', 'jpeg', 'webp'])->max('10mb')->dimensions(Rule::dimensions()->maxWidth(6000)->maxHeight(4000))],
            'dark_logo' => ['nullable', File::image()->types(['png', 'jpg', 'jpeg', 'webp'])->max('10mb')->dimensions(Rule::dimensions()->maxWidth(6000)->maxHeight(4000))],
            'receipt_logo' => ['nullable', File::image()->types(['png', 'jpg', 'jpeg', 'webp'])->max('10mb')->dimensions(Rule::dimensions()->maxWidth(6000)->maxHeight(4000))],
            'favicon' => ['nullable', File::types(['png', 'ico', 'jpg', 'jpeg', 'webp'])->max('10mb')],
            'login_background' => ['nullable', File::image()->types(['png', 'jpg', 'jpeg', 'webp'])->max('10mb')->dimensions(Rule::dimensions()->maxWidth(7680)->maxHeight(4320))],
        ];
        $messages = [];
        foreach (['logo', 'dark_logo', 'receipt_logo', 'login_background'] as $field) {
            $messages[$field.'.max'] = __('appearance.validation.max_file_size', ['size' => '10 MB']);
        }
        $messages['favicon.max'] = __('appearance.validation.max_file_size', ['size' => '10 MB']);
        $attributes = collect(array_keys($rules))
            ->mapWithKeys(fn (string $field): array => [$field => __('appearance.fields.'.$field)])
            ->all();

        return Validator::make($data, $rules, $messages, $attributes)->validateWithBag('settings');
    }

    /** @param array<string, mixed> $settings */
    private function normalize(array $settings): array
    {
        $registry = app(SettingsRegistry::class);
        $defaults = $registry->defaults();
        $normalized = array_intersect_key([...$defaults, ...$settings], $defaults);
        $validator = Validator::make($normalized, $registry->rules());
        if ($validator->fails()) {
            foreach ($validator->errors()->keys() as $field) {
                $normalized[$field] = $defaults[$field];
            }
        }
        foreach ($normalized as $field => $value) {
            $normalized[$field] = $registry->cast($field, $value);
        }

        return $normalized;
    }

    /** @return array<string, array{string, string}> */
    private function mediaFields(): array
    {
        return [
            'logo_path' => ['logo', 'branding/logos'],
            'dark_logo_path' => ['dark_logo', 'branding/logos'],
            'receipt_logo_path' => ['receipt_logo', 'branding/logos'],
            'favicon_path' => ['favicon', 'branding/favicons'],
            'login_background_path' => ['login_background', 'branding/login'],
        ];
    }

    private function customUrl(mixed $path): ?string
    {
        if (! is_string($path) || ! str_starts_with($path, 'branding/') || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        return Storage::disk('public')->url($path).'?v='.substr(hash('sha256', $path), 0, 12);
    }

    /** @param list<string> $paths */
    private function deleteCustomMedia(array $paths): void
    {
        $deletions = [];
        foreach (array_unique($paths) as $path) {
            if (! str_starts_with($path, 'branding/')) {
                continue;
            }

            $deletions[] = $path;
            $deletions[] = $this->optimizedMediaTargetPath($path, 64, 64, 'png');
            $deletions[] = $this->optimizedMediaTargetPath($path, 512, 512, 'webp');
            $deletions[] = $this->optimizedMediaTargetPath($path, 1920, 1080, 'webp');
        }

        Storage::disk('public')->delete($deletions);
    }

    private function optimizedMediaPath(mixed $path, int $maxWidth, int $maxHeight, string $format): ?string
    {
        if (! is_string($path)
            || ! str_starts_with($path, 'branding/')
            || ! function_exists('imagecreatefromstring')
            || ($format === 'webp' && ! function_exists('imagewebp'))) {
            return null;
        }

        $disk = Storage::disk('public');
        $targetPath = $this->optimizedMediaTargetPath($path, $maxWidth, $maxHeight, $format);
        if ($disk->exists($targetPath)) {
            return $targetPath;
        }
        if (! $disk->exists($path)) {
            return null;
        }

        $source = null;
        $target = null;
        $bufferLevel = ob_get_level();
        try {
            $source = @imagecreatefromstring($disk->get($path));
            if ($source === false) {
                return null;
            }

            $sourceWidth = imagesx($source);
            $sourceHeight = imagesy($source);
            $scale = min(1, $maxWidth / $sourceWidth, $maxHeight / $sourceHeight);
            $targetWidth = max(1, (int) round($sourceWidth * $scale));
            $targetHeight = max(1, (int) round($sourceHeight * $scale));
            $target = imagecreatetruecolor($targetWidth, $targetHeight);
            imagealphablending($target, false);
            imagesavealpha($target, true);
            $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
            imagefilledrectangle($target, 0, 0, $targetWidth, $targetHeight, $transparent);
            imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $sourceWidth, $sourceHeight);

            ob_start();
            $encoded = $format === 'webp'
                ? imagewebp($target, null, 82)
                : imagepng($target, null, 9);
            $contents = ob_get_clean();
            if (! $encoded || ! is_string($contents) || ! $disk->put($targetPath, $contents)) {
                return null;
            }

            return $targetPath;
        } catch (Throwable) {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }

            return null;
        } finally {
            if ($source instanceof \GdImage) {
                imagedestroy($source);
            }
            if ($target instanceof \GdImage) {
                imagedestroy($target);
            }
        }
    }

    private function optimizedMediaTargetPath(string $path, int $maxWidth, int $maxHeight, string $format): string
    {
        return 'branding/optimized/'.hash('sha256', $path)."-{$maxWidth}x{$maxHeight}.{$format}";
    }

    private function mix(string $color, string $target, int $targetPercent): string
    {
        $weight = max(0, min(100, $targetPercent)) / 100;
        $values = [];
        for ($offset = 1; $offset <= 5; $offset += 2) {
            $sourceChannel = hexdec(substr($color, $offset, 2));
            $targetChannel = hexdec(substr($target, $offset, 2));
            $values[] = (int) round($sourceChannel * (1 - $weight) + $targetChannel * $weight);
        }

        return sprintf('#%02x%02x%02x', ...$values);
    }
}

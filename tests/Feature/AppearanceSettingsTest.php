<?php

namespace Tests\Feature;

use App\Filament\Pages\GeneralSettings;
use App\Models\ErpSetting;
use App\Modules\AccessManagement\Models\User;
use App\Services\AppearanceSettings;
use App\Services\SettingsRegistry;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\UsesIsolatedDatabase;
use Tests\TestCase;

class AppearanceSettingsTest extends TestCase
{
    use UsesIsolatedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
    }

    public function test_settings_persist_with_typed_defaults_and_refresh_the_cache(): void
    {
        $actor = $this->administrator();
        $service = app(AppearanceSettings::class);
        Cache::put(AppearanceSettings::CACHE_KEY, $service->defaults());
        $input = [...$service->defaults(), 'application_name' => 'Hema Enterprise', 'primary_color' => '#2563eb'];

        $saved = $service->save($actor, $input);

        $this->assertSame('Hema Enterprise', $saved['application_name']);
        $this->assertSame('#2563eb', $saved['primary_color']);
        $this->assertSame($actor->id, ErpSetting::findOrFail(AppearanceSettings::RECORD_KEY)->updated_by);
        $this->assertSame('Hema Enterprise', Cache::get(AppearanceSettings::CACHE_KEY)['application_name']);
    }

    public function test_invalid_colors_are_rejected_without_persisting_changes(): void
    {
        $actor = $this->administrator();
        $service = app(AppearanceSettings::class);

        try {
            $service->save($actor, [...$service->defaults(), 'primary_color' => 'javascript:alert(1)']);
            $this->fail('Expected color validation to fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('primary_color', $exception->errors());
        }

        $this->assertDatabaseMissing('erp_settings', ['key' => AppearanceSettings::RECORD_KEY]);
    }

    public function test_registry_exposes_typed_groups_and_semantic_theme_tokens(): void
    {
        $registry = app(SettingsRegistry::class);
        $service = app(AppearanceSettings::class);

        $this->assertSame('business_name', $registry->storageKey('business.name'));
        $this->assertSame('receipt_paper_width', $registry->storageKey('receipt.paper_width'));
        $this->assertTrue($service->get('pos.inherit_theme'));
        $this->assertSame('80mm', $service->group('receipt')['paper_width']);
        $this->assertArrayHasKey('--fox-input-ring', $service->cssVariables());
        $this->assertArrayHasKey('--fox-sidebar-active', $service->posCssVariables());
        $this->assertSame($service->dashboardTheme(), $service->posTheme());
    }

    public function test_receipt_settings_preserve_explicit_false_values_and_drive_the_live_preview(): void
    {
        $service = app(AppearanceSettings::class);
        $actor = $this->administrator();
        $saved = $service->save($actor, [
            ...$service->defaults(),
            'receipt_show_logo' => false,
            'receipt_show_business_address' => false,
            'receipt_paper_width' => '58mm',
            'receipt_font_size' => 12,
        ]);

        $this->assertFalse($saved['receipt_show_logo']);
        $this->assertFalse($service->group('receipt')['show_logo']);
        $this->assertFalse($service->group('receipt')['show_business_address']);
        $this->assertSame('58mm', $service->group('receipt')['paper_width']);
        $this->assertSame(12, $service->group('receipt')['font_size']);

        $preview = File::get(resource_path('views/filament/pages/general-settings.blade.php'));
        $this->assertStringContainsString('settings.receipt_show_logo', $preview);
        $this->assertStringContainsString('settings.receipt_show_branch_phone', $preview);
        $this->assertStringContainsString('settings.receipt_show_quantity_total', $preview);
        $this->assertStringContainsString('settings.receipt_separator', $preview);
    }

    public function test_independent_pos_theme_derives_and_overrides_primary_interaction_tokens(): void
    {
        $service = app(AppearanceSettings::class);
        $settings = [
            ...$service->defaults(),
            'pos_inherit_theme' => false,
            'primary_color' => '#0d9488',
            'pos_primary_color' => '#7c3aed',
        ];
        $service->save($this->administrator(), $settings);

        $dashboardTheme = $service->dashboardTheme();
        $posTheme = $service->posTheme();

        $this->assertSame('#7c3aed', $posTheme['primary']);
        $this->assertNotSame($dashboardTheme['primary_hover'], $posTheme['primary_hover']);
        $this->assertNotSame($dashboardTheme['active'], $posTheme['active']);
        $this->assertNotSame($dashboardTheme['input_focus'], $posTheme['input_focus']);
        $this->assertNotSame($dashboardTheme['input_ring'], $posTheme['input_ring']);
        $this->assertSame($posTheme['active'], $posTheme['sidebar_active']);
        $this->assertSame($posTheme['primary'], $posTheme['input_focus']);

        $overrides = [
            ...$settings,
            'pos_primary_hover_color' => '#6d28d9',
            'pos_active_color' => '#5b21b6',
            'pos_input_focus_color' => '#8b5cf6',
            'pos_input_ring_color' => '#c4b5fd',
            'pos_sidebar_active_color' => '#4c1d95',
        ];
        $service->save($this->administrator(), $overrides);
        $posTheme = $service->posTheme();

        $this->assertSame('#6d28d9', $posTheme['primary_hover']);
        $this->assertSame('#5b21b6', $posTheme['active']);
        $this->assertSame('#8b5cf6', $posTheme['input_focus']);
        $this->assertSame('#c4b5fd', $posTheme['input_ring']);
        $this->assertSame('#4c1d95', $posTheme['sidebar_active']);
    }

    public function test_unknown_dynamic_setting_keys_are_rejected(): void
    {
        $this->expectException(ValidationException::class);

        app(AppearanceSettings::class)->update(User::factory()->make(['is_active' => true]), [
            'business.name' => 'Fox & Hema',
            'business.unregistered_key' => 'rejected',
        ]);
    }

    public function test_restoring_defaults_removes_only_custom_brand_media(): void
    {
        $actor = $this->administrator();
        $service = app(AppearanceSettings::class);
        Storage::disk('public')->put('unrelated/keep.png', 'keep');
        $upload = UploadedFile::fake()->createWithContent('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
        $saved = $service->save($actor, $service->defaults(), ['logo' => $upload]);
        $customPath = $saved['logo_path'];
        Storage::disk('public')->assertExists($customPath);

        $restored = $service->restoreDefaults($actor);

        $this->assertSame($service->defaults(), $restored);
        Storage::disk('public')->assertMissing($customPath);
        Storage::disk('public')->assertExists('unrelated/keep.png');
    }

    public function test_branding_uploads_accept_large_images_and_remain_persisted_and_renderable(): void
    {
        $actor = $this->administrator();
        $service = app(AppearanceSettings::class);
        $largePng = $this->pngOfSize(3 * 1024 * 1024);
        $faviconPng = $this->pngOfSize(3 * 1024 * 1024);

        $saved = $service->save($actor, $service->defaults(), [
            'logo' => UploadedFile::fake()->createWithContent('logo.png', $largePng),
            'dark_logo' => UploadedFile::fake()->createWithContent('dark-logo.png', $largePng),
            'receipt_logo' => UploadedFile::fake()->createWithContent('receipt-logo.png', $largePng),
            'favicon' => UploadedFile::fake()->createWithContent('favicon.png', $faviconPng),
            'login_background' => UploadedFile::fake()->createWithContent('login-background.png', $largePng),
        ]);

        foreach (['logo_path', 'dark_logo_path', 'receipt_logo_path', 'login_background_path'] as $pathField) {
            $this->assertNotEmpty($saved[$pathField]);
            Storage::disk('public')->assertExists($saved[$pathField]);
            $this->assertSame(strlen($largePng), Storage::disk('public')->size($saved[$pathField]));
        }

        $this->assertNotEmpty($saved['favicon_path']);
        Storage::disk('public')->assertExists($saved['favicon_path']);
        $this->assertSame(strlen($faviconPng), Storage::disk('public')->size($saved['favicon_path']));
        $this->assertStringContainsString($saved['logo_path'], $service->logoUrl());
        $this->assertStringContainsString($saved['dark_logo_path'], $service->logoUrl(true));
        $this->assertStringContainsString($saved['favicon_path'], $service->faviconUrl());
        $this->assertStringContainsString($saved['receipt_logo_path'], $service->receiptLogoUrl());
        $this->assertStringContainsString($saved['login_background_path'], $service->loginBackgroundUrl());
        $this->assertSame($saved['logo_path'], $service->get('logo_path'));

        $replacement = UploadedFile::fake()->createWithContent('replacement.png', $largePng);
        $updated = $service->save($actor, $service->get(), ['logo' => $replacement]);

        $this->assertNotSame($saved['logo_path'], $updated['logo_path']);
        Storage::disk('public')->assertMissing($saved['logo_path']);
        Storage::disk('public')->assertExists($updated['logo_path']);
    }

    public function test_branding_uploads_accept_high_resolution_logos_and_login_backgrounds(): void
    {
        $service = app(AppearanceSettings::class);
        $saved = $service->save($this->administrator(), $service->defaults(), [
            'logo' => UploadedFile::fake()->image('logo.png', 3000, 2000),
            'login_background' => UploadedFile::fake()->image('login-background.png', 4000, 2400),
        ]);

        Storage::disk('public')->assertExists($saved['logo_path']);
        Storage::disk('public')->assertExists($saved['login_background_path']);
    }

    public function test_branding_uploads_reject_oversized_and_unsupported_images(): void
    {
        $actor = $this->administrator();
        $service = app(AppearanceSettings::class);
        $unsupportedGif = base64_decode('R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=', true);
        $this->assertIsString($unsupportedGif);
        $cases = [
            ['logo', UploadedFile::fake()->createWithContent('logo.png', $this->pngOfSize((10 * 1024 * 1024) + 1)), '10 MB'],
            ['favicon', UploadedFile::fake()->createWithContent('favicon.png', $this->pngOfSize((10 * 1024 * 1024) + 1)), '10 MB'],
            ['logo', UploadedFile::fake()->createWithContent('logo.gif', $unsupportedGif), null],
        ];

        foreach ($cases as [$field, $upload, $maximum]) {
            try {
                $service->save($actor, $service->defaults(), [$field => $upload]);
                $this->fail("Expected {$field} upload validation to fail.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
                if ($maximum !== null) {
                    $this->assertSame(
                        __('appearance.validation.max_file_size', ['size' => $maximum]),
                        $exception->errors()[$field][0],
                    );
                }
            }
        }

        $this->assertDatabaseMissing('erp_settings', ['key' => AppearanceSettings::RECORD_KEY]);
    }

    public function test_only_explicitly_authorized_administrators_can_access_the_page(): void
    {
        $ordinaryUser = User::factory()->create(['is_active' => true]);
        $this->actingAs($ordinaryUser);
        $this->assertFalse(GeneralSettings::canAccess());
        $this->expectException(HttpException::class);
        app(AppearanceSettings::class)->save($ordinaryUser, app(AppearanceSettings::class)->defaults());
    }

    public function test_global_administrator_can_access_the_page(): void
    {
        $administrator = $this->provisionTestSuperAdmin();
        $administrator->forceFill(['is_active' => true])->save();
        $this->actingAs($administrator);
        $this->assertTrue(GeneralSettings::canAccess());
    }

    private function administrator(): User
    {
        $administrator = $this->provisionTestSuperAdmin();
        $administrator->forceFill(['is_active' => true])->save();

        return $administrator;
    }

    private function pngOfSize(int $sizeBytes): string
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', true);
        $this->assertIsString($png);

        return $png.str_repeat("\0", max(0, $sizeBytes - strlen($png)));
    }
}

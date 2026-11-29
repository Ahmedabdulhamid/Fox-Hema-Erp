<?php

namespace App\Services;

class SettingsRegistry
{
    /**
     * @return array<string, array{storage: string, type: string, default: mixed, rules: list<mixed>, nullable?: bool}>
     */
    public function definitions(): array
    {
        $string = fn (string $storage, mixed $default = null, int $max = 255): array => ['storage' => $storage, 'type' => 'string', 'default' => $default, 'rules' => ['nullable', 'string', 'max:'.$max], 'nullable' => true];
        $bool = fn (string $storage, bool $default): array => ['storage' => $storage, 'type' => 'boolean', 'default' => $default, 'rules' => ['required', 'boolean']];
        $integer = fn (string $storage, int $default, int $min, int $max): array => ['storage' => $storage, 'type' => 'integer', 'default' => $default, 'rules' => ['required', 'integer', 'min:'.$min, 'max:'.$max]];
        $color = fn (string $storage, ?string $default = null): array => ['storage' => $storage, 'type' => 'color', 'default' => $default, 'rules' => [$default === null ? 'nullable' : 'required', 'regex:/\A#[0-9A-Fa-f]{6}\z/'], 'nullable' => $default === null];
        $enum = fn (string $storage, string $default, array $allowed): array => ['storage' => $storage, 'type' => 'enum', 'default' => $default, 'rules' => ['required', 'in:'.implode(',', $allowed)]];

        return [
            'general.app_name' => ['storage' => 'application_name', 'type' => 'string', 'default' => 'Fox & Hema POS', 'rules' => ['required', 'string', 'max:80']],
            'business.name' => ['storage' => 'business_name', 'type' => 'string', 'default' => 'Fox & Hema', 'rules' => ['required', 'string', 'max:120']],
            'business.description' => $string('business_description', null, 1000),
            'business.phone' => $string('business_phone', null, 40),
            'business.secondary_phone' => $string('business_secondary_phone', null, 40),
            'business.whatsapp' => $string('business_whatsapp', null, 40),
            'business.email' => ['storage' => 'business_email', 'type' => 'email', 'default' => null, 'rules' => ['nullable', 'email:rfc', 'max:255'], 'nullable' => true],
            'business.website' => ['storage' => 'business_website', 'type' => 'url', 'default' => null, 'rules' => ['nullable', 'url:http,https', 'max:2048'], 'nullable' => true],
            'business.country' => $string('business_country', null, 120),
            'business.state' => $string('business_state', null, 120),
            'business.city' => $string('business_city', null, 120),
            'business.address' => $string('business_address', null, 1000),
            'business.postal_code' => $string('business_postal_code', null, 40),
            'business.tax_number' => $string('business_tax_number', null, 100),
            'business.commercial_number' => $string('business_commercial_number', null, 100),
            'business.facebook' => ['storage' => 'business_facebook', 'type' => 'url', 'default' => null, 'rules' => ['nullable', 'url:http,https', 'max:2048'], 'nullable' => true],
            'business.instagram' => ['storage' => 'business_instagram', 'type' => 'url', 'default' => null, 'rules' => ['nullable', 'url:http,https', 'max:2048'], 'nullable' => true],
            'business.tiktok' => ['storage' => 'business_tiktok', 'type' => 'url', 'default' => null, 'rules' => ['nullable', 'url:http,https', 'max:2048'], 'nullable' => true],
            'branding.logo' => ['storage' => 'logo_path', 'type' => 'image_path', 'default' => null, 'rules' => ['nullable', 'string'], 'nullable' => true],
            'branding.dark_logo' => ['storage' => 'dark_logo_path', 'type' => 'image_path', 'default' => null, 'rules' => ['nullable', 'string'], 'nullable' => true],
            'branding.favicon' => ['storage' => 'favicon_path', 'type' => 'image_path', 'default' => null, 'rules' => ['nullable', 'string'], 'nullable' => true],
            'branding.receipt_logo' => ['storage' => 'receipt_logo_path', 'type' => 'image_path', 'default' => null, 'rules' => ['nullable', 'string'], 'nullable' => true],
            'branding.logo_height' => $integer('logo_height', 48, 24, 96),
            'dashboard.preset' => $enum('preset', 'original', array_keys(AppearanceSettings::PRESETS)),
            'dashboard.primary_color' => $color('primary_color', '#13b8a6'),
            'dashboard.primary_hover_color' => $color('primary_hover_color'),
            'dashboard.active_color' => $color('active_color'),
            'dashboard.sidebar_color' => $color('sidebar_color', '#132441'),
            'dashboard.topbar_color' => $color('topbar_color', '#ffffff'),
            'dashboard.page_color' => $color('dashboard_color', '#f4f7fb'),
            'dashboard.surface_color' => $color('surface_color', '#ffffff'),
            'dashboard.border_color' => $color('border_color'),
            'dashboard.input_background_color' => $color('input_background_color'),
            'dashboard.input_border_color' => $color('input_border_color'),
            'dashboard.input_hover_color' => $color('input_hover_color'),
            'dashboard.input_focus_color' => $color('input_focus_color'),
            'dashboard.input_ring_color' => $color('input_ring_color'),
            'dashboard.sidebar_text_color' => $color('sidebar_text_color'),
            'dashboard.sidebar_hover_color' => $color('sidebar_hover_color'),
            'dashboard.sidebar_active_color' => $color('sidebar_active_color'),
            'dashboard.button_text_color' => $color('button_text_color'),
            'dashboard.text_color' => $color('text_color'),
            'dashboard.muted_text_color' => $color('muted_text_color'),
            'dashboard.dark_page_color' => $color('dark_dashboard_color'),
            'dashboard.dark_surface_color' => $color('dark_surface_color'),
            'dashboard.dark_text_color' => $color('dark_text_color'),
            'pos.inherit_theme' => $bool('pos_inherit_theme', true),
            'pos.primary_color' => $color('pos_primary_color'),
            'pos.primary_hover_color' => $color('pos_primary_hover_color'),
            'pos.active_color' => $color('pos_active_color'),
            'pos.sidebar_color' => $color('pos_sidebar_color'),
            'pos.topbar_color' => $color('pos_topbar_color'),
            'pos.page_color' => $color('pos_page_color'),
            'pos.surface_color' => $color('pos_surface_color'),
            'pos.border_color' => $color('pos_border_color'),
            'pos.input_background_color' => $color('pos_input_background_color'),
            'pos.input_border_color' => $color('pos_input_border_color'),
            'pos.input_hover_color' => $color('pos_input_hover_color'),
            'pos.input_focus_color' => $color('pos_input_focus_color'),
            'pos.input_ring_color' => $color('pos_input_ring_color'),
            'pos.text_color' => $color('pos_text_color'),
            'pos.muted_text_color' => $color('pos_muted_text_color'),
            'pos.sidebar_text_color' => $color('pos_sidebar_text_color'),
            'pos.sidebar_hover_color' => $color('pos_sidebar_hover_color'),
            'pos.sidebar_active_color' => $color('pos_sidebar_active_color'),
            'pos.button_text_color' => $color('pos_button_text_color'),
            'pos.product_card_size' => $enum('pos_product_card_size', 'standard', ['compact', 'standard', 'large']),
            'pos.show_product_images' => $bool('pos_show_product_images', true),
            'pos.product_image_size' => $enum('pos_product_image_size', 'standard', ['small', 'standard', 'large']),
            'pos.grid_density' => $enum('pos_grid_density', 'standard', ['compact', 'standard', 'spacious']),
            'pos.show_sku' => $bool('pos_show_sku', true),
            'pos.show_brand' => $bool('pos_show_brand', true),
            'pos.show_stock' => $bool('pos_show_stock', true),
            'pos.show_variant_details' => $bool('pos_show_variant_details', true),
            'pos.cart_density' => $enum('pos_cart_density', 'comfortable', ['compact', 'comfortable']),
            'receipt.paper_width' => $enum('receipt_paper_width', '80mm', ['58mm', '80mm']),
            'receipt.font_size' => $integer('receipt_font_size', 9, 8, 14),
            'receipt.logo_size' => $integer('receipt_logo_size', 35, 20, 50),
            'receipt.header_alignment' => $enum('receipt_header_alignment', 'center', ['start', 'center', 'end']),
            'receipt.footer_alignment' => $enum('receipt_footer_alignment', 'center', ['start', 'center', 'end']),
            'receipt.spacing' => $enum('receipt_spacing', 'standard', ['compact', 'standard']),
            'receipt.separator' => $enum('receipt_separator', 'dashed', ['none', 'solid', 'dashed']),
            'receipt.show_logo' => $bool('receipt_show_logo', true),
            'receipt.show_business_name' => $bool('receipt_show_business_name', true),
            'receipt.show_branch_name' => $bool('receipt_show_branch_name', true),
            'receipt.show_business_address' => $bool('receipt_show_business_address', false),
            'receipt.show_branch_address' => $bool('receipt_show_branch_address', true),
            'receipt.show_business_phone' => $bool('receipt_show_business_phone', false),
            'receipt.show_branch_phone' => $bool('receipt_show_branch_phone', true),
            'receipt.show_secondary_phone' => $bool('receipt_show_secondary_phone', false),
            'receipt.show_whatsapp' => $bool('receipt_show_whatsapp', false),
            'receipt.show_email' => $bool('receipt_show_email', false),
            'receipt.show_website' => $bool('receipt_show_website', false),
            'receipt.show_commercial_number' => $bool('receipt_show_commercial_number', false),
            'receipt.show_tax_number' => $bool('receipt_show_tax_number', false),
            'receipt.show_cashier' => $bool('receipt_show_cashier', true),
            'receipt.show_sku' => $bool('receipt_show_sku', true),
            'receipt.show_brand' => $bool('receipt_show_brand', true),
            'receipt.show_color' => $bool('receipt_show_color', true),
            'receipt.show_size' => $bool('receipt_show_size', true),
            'receipt.show_variant' => $bool('receipt_show_variant', true),
            'receipt.show_quantity_total' => $bool('receipt_show_quantity_total', true),
            'receipt.thank_you_ar' => $string('receipt_thank_you_ar', null, 500),
            'receipt.thank_you_en' => $string('receipt_thank_you_en', null, 500),
            'receipt.return_policy_ar' => $string('receipt_return_policy_ar', null, 1000),
            'receipt.return_policy_en' => $string('receipt_return_policy_en', null, 1000),
            'receipt.footer_text_ar' => $string('receipt_footer_text_ar', null, 1000),
            'receipt.footer_text_en' => $string('receipt_footer_text_en', null, 1000),
            'login.background_color' => $color('login_background_color', '#132441'),
            'login.background_image' => ['storage' => 'login_background_path', 'type' => 'image_path', 'default' => null, 'rules' => ['nullable', 'string'], 'nullable' => true],
            'login.card_color' => $color('login_card_color'),
            'login.primary_color' => $color('login_primary_color'),
            'login.primary_hover_color' => $color('login_primary_hover_color'),
            'login.input_border_color' => $color('login_input_border_color'),
            'login.input_focus_color' => $color('login_input_focus_color'),
        ];
    }

    /** @return array<string, mixed> */
    public function defaults(): array
    {
        return collect($this->definitions())->mapWithKeys(fn (array $definition): array => [$definition['storage'] => $definition['default']])->all();
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return collect($this->definitions())->mapWithKeys(fn (array $definition): array => [$definition['storage'] => $definition['rules']])->all();
    }

    public function storageKey(string $key): ?string
    {
        return $this->definitions()[$key]['storage'] ?? null;
    }

    public function publicKey(string $storageKey): ?string
    {
        foreach ($this->definitions() as $key => $definition) {
            if ($definition['storage'] === $storageKey) {
                return $key;
            }
        }

        return null;
    }

    public function cast(string $storageKey, mixed $value): mixed
    {
        $key = $this->publicKey($storageKey);
        $definition = $key === null ? null : $this->definitions()[$key];
        if ($definition === null || $value === null) {
            return $value;
        }

        return match ($definition['type']) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOL),
            'integer' => (int) $value,
            'decimal' => (string) $value,
            'color' => strtolower((string) $value),
            'array' => (array) $value,
            default => (string) $value,
        };
    }
}

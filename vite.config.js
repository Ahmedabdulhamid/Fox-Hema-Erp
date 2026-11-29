import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/filament/admin/theme.css',
                'resources/css/filament/admin/pos-terminal.css',
                'resources/css/filament/admin/modules/catalog.css',
                'resources/css/filament/admin/modules/commerce.css',
                'resources/css/filament/admin/modules/inventory.css',
                'resources/css/filament/admin/modules/reporting.css',
                'resources/js/app.js',
                'resources/js/admin-ui.js',
                'resources/js/pos-offline.js',
                'resources/js/pos-shell.js',
            ],
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});

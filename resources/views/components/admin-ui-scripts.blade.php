@auth
    @unless (request()->routeIs('filament.admin.pages.pos-terminal'))
        @vite('resources/js/admin-ui.js')
    @endunless
@endauth

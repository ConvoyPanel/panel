<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Manage virtual servers, infrastructure, networking, and backups with Convoy.">

    <title>{{ config('app.name', 'Convoy') }}</title>

    <link rel="icon" href="{{ asset('favicon.svg') }}?v=2" sizes="any" type="image/svg+xml">

    {{-- The theme before the first paint, or a dark panel opens as a white page.
         ThemeProvider takes over from here. --}}
    <style>
        html.dark { color-scheme: dark; background-color: #1b1c20; }
    </style>
    <script>
        (function () {
            var theme = null;
            try { theme = localStorage.getItem('theme'); } catch (e) {}
            var dark = theme === 'dark'
                || (theme !== 'light' && matchMedia('(prefers-color-scheme: dark)').matches);
            document.documentElement.classList.add(dark ? 'dark' : 'light');
        })();
    </script>

    {{-- The page is drawn with these three, which are only asked for once the
         stylesheet is in. Without a head start text shows in another font first. --}}
    @unless(Vite::isRunningHot())
        @foreach([400, 500, 600] as $weight)
            <link rel="preload" as="font" type="font/woff2" crossorigin href="{{ Vite::asset("node_modules/@fontsource/geist-sans/files/geist-sans-latin-{$weight}-normal.woff2") }}">
        @endforeach
    @endunless

    @if(!empty($siteConfiguration))
        <script>
            window.SiteConfiguration = {!! json_encode($siteConfiguration) !!};
        </script>
    @endif

    <!-- Scripts -->
    @viteReactRefresh
    @vite('resources/scripts/app.tsx')
</head>
<body class="font-sans antialiased">
<div id="root"></div>
</body>
</html>

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="description" content="Manage virtual servers, infrastructure, networking, and backups with Convoy.">

    <title>{{ config('app.name', 'Convoy') }}</title>

    {{-- For a link shared in a chat. --}}
    <meta property="og:title" content="{{ config('app.name', 'Convoy') }}">
    <meta property="og:type" content="website">
    <meta property="og:image" content="{{ asset('og.png') }}">

    <link rel="icon" href="{{ asset('favicon.svg') }}?v=2" sizes="any" type="image/svg+xml">

    {{-- For the home screen of a phone. --}}
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <meta name="theme-color" content="#ffffff">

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
            if (dark) document.querySelector('meta[name=theme-color]').content = '#1b1c20';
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
<noscript>{{ __('Convoy needs JavaScript. Turn it on, or allow it for this page, and reload.') }}</noscript>
<div id="root"></div>
</body>
</html>

{{-- The panel's look without the panel: these pages are for when it can't run, so they load
     nothing. The colors are app.css's. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') · {{ config('app.name', 'Convoy') }}</title>
    <link rel="icon" href="/favicon.svg?v=2" sizes="any" type="image/svg+xml">
    <style>
        :root { color-scheme: light dark; --background: #fff; --foreground: #1b1c20; --muted: #60646c; --card: #f6f6f7; --border: #e4e4e7 }
        @media (prefers-color-scheme: dark) {
            :root { --background: #1b1c20; --foreground: #f4f4f5; --muted: #bcc0c7; --card: #2c2e34; --border: #3b3d44 }
        }
        * { box-sizing: border-box; margin: 0 }
        body {
            min-height: 100vh; display: grid; place-items: center; padding: 24px;
            background: var(--background); color: var(--foreground);
            font: 15px/1.5 Inter, ui-sans-serif, system-ui, sans-serif;
        }
        main { width: 100%; max-width: 440px }
        h1 { font-size: 20px; line-height: 1.3; font-weight: 600; text-wrap: balance }
        p { margin-top: 8px; color: var(--muted); text-wrap: pretty }
        section { margin-top: 24px; padding: 16px; border: 1px solid var(--border); border-radius: 12px; background: var(--card) }
        section p:first-child { margin-top: 0 }
        code { font: 13px/1.6 ui-monospace, SFMono-Regular, Menlo, monospace }
        pre { margin-top: 8px; overflow-x: auto; color: var(--foreground) }
        a {
            display: inline-flex; align-items: center; height: 36px; margin-top: 24px; padding: 0 14px;
            border-radius: 8px; background: var(--foreground); color: var(--background);
            font-weight: 500; text-decoration: none
        }
    </style>
</head>
<body>
<main>
    <h1>@yield('title')</h1>
    <p>@yield('message')</p>
    @yield('operator')
    <a href="">{{ __('Try again') }}</a>
</main>
</body>
</html>

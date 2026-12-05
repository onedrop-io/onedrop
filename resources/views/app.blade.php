<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'dark') == 'dark']) data-theme="{{ ($appearance ?? 'dark') == 'light' ? ($themeLight ?? 'onedrop-light') : ($themeDark ?? 'onedrop-dark') }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        @if (app()->runningUnitTests() && config('testing.timer_scale'))
            {{-- A browser test's shorter timers (resources/js/lib/timer-scale.ts). --}}
            <meta name="onedrop-timer-scale" content="{{ config('testing.timer_scale') }}">
        @endif

        {{-- Inline script to detect system dark mode preference and apply it, with that mode's theme (SET-002), immediately --}}
        <script>
            (function() {
                const appearance = @js($appearance ?? 'dark');

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    document.documentElement.classList.toggle('dark', prefersDark);
                    document.documentElement.dataset.theme = prefersDark ? @js($themeDark ?? 'onedrop-dark') : @js($themeLight ?? 'onedrop-light');
                }
            })();
        </script>

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: var(--background, oklch(1 0 0));
            }

            html.dark {
                background-color: var(--background, oklch(0.145 0 0));
            }
        </style>

        @if ($logo = app(\App\Sandbox\Branding::class)->logoUrl())
            {{-- An admin's own logo (ADMIN-001). --}}
            <link rel="icon" href="{{ $logo }}">
        @else
            <link rel="icon" href="/favicon.ico" sizes="any">
            <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        @endif
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        {{-- Link previews for Slack, Facebook, X, etc. Crawlers don't run JS, so these must be server-rendered. A page can pass its own $meta (e.g. a share page, SHARE-001). --}}
        @php
            $defaultDescription = 'OneDrop is vibe coding for production: describe an app and watch it get built as real, tested code. Bring your own ChatGPT plan or AI key, then deploy it anywhere.';
            $metaTitle = $meta['title'] ?? 'OneDrop: vibe-code apps for production';
            $metaDescription = $meta['description'] ?? $defaultDescription;
            $metaImage = $meta['image'] ?? asset('images/og.png');
            $metaImageAlt = $meta['image_alt'] ?? 'OneDrop: Vibe-code apps for production. Bring your own subscription. Deploy anywhere.';
        @endphp
        <meta name="description" content="{{ $metaDescription }}">
        <meta property="og:type" content="website">
        <meta property="og:site_name" content="OneDrop">
        <meta property="og:title" content="{{ $metaTitle }}">
        <meta property="og:description" content="{{ $metaDescription }}">
        <meta property="og:url" content="{{ url()->current() }}">
        <meta property="og:image" content="{{ $metaImage }}">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
        <meta property="og:image:alt" content="{{ $metaImageAlt }}">
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:title" content="{{ $metaTitle }}">
        <meta name="twitter:description" content="{{ $metaDescription }}">
        <meta name="twitter:image" content="{{ $metaImage }}">

        @fonts

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ config('app.name', 'OneDrop') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>

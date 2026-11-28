<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title inertia>{{ config('app.name', 'AlphaPanel') }}</title>
    <link rel="manifest" href="/manifest.json">
    <link rel="icon" type="image/svg+xml" href="/img/AlphaPanel-logo.svg?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/img/favicon-32x32.png?v=2">
    <link rel="icon" type="image/png" sizes="16x16" href="/img/favicon-16x16.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="/img/apple-icon-180x180.png?v=2">
    <meta name="theme-color" content="#0c0c0e">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="stylesheet" href="{{asset('fontawesome/css/all.css')}}">
    <link rel="stylesheet" href="{{asset('lineicons/free-regular-font/lineicons-free.css')}}">
    <link rel="stylesheet" href="{{asset('font-mfizz/font-mfizz.css')}}">
    <script nonce="{{ Vite::cspNonce() }}">
        (function () {
            try {
                var root = document.documentElement;
                var dark = localStorage.getItem('theme') !== 'light';
                root.classList.toggle('dark', dark);
                // Home-screen web app: dark runs the header under the status bar (white text);
                // light keeps the opaque system bar, since the translucent style has no dark text.
                if (!dark) document.querySelector('meta[name="apple-mobile-web-app-status-bar-style"]').content = 'default';
                root.classList.toggle('density-comfortable', localStorage.getItem('density') === 'comfortable');
            } catch (e) {}
        })();
    </script>
    @routes(nonce: Vite::cspNonce())
    @vite(['resources/css/app.css', 'resources/js/app.ts'])
    @inertiaHead
</head>
<body class="font-sans antialiased overflow-x-hidden bg-bg text-fg">
    @inertia
</body>
</html>

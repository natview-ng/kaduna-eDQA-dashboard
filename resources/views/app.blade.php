<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- D-82: with the X-Robots-Tag header (NoIndex), unless edqa.public.indexable allows this page. --}}
        @unless (\App\Http\Middleware\NoIndex::indexable(request()))
            <meta name="robots" content="noindex, nofollow">
        @endunless

        {{-- The Kaduna State Primary Health Care Board emblem. --}}
        <link rel="icon" href="/favicon.ico" sizes="16x16 32x32 48x48">
        <link rel="icon" href="/icon-192.png" type="image/png" sizes="192x192">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        {{-- Every script and style tag below carries the request's CSP nonce (SecurityHeaders). --}}
        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ config('app.name') }}</title>
        </x-inertia::head>
    </head>
    <body>
        <x-inertia::app />
    </body>
</html>

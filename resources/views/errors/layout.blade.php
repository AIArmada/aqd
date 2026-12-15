<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="application-name" content="{{ config('app.name') }}">
    <meta name="robots" content="noindex">
    <title>@yield('title') · {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-zinc-50 text-zinc-900 antialiased dark:bg-zinc-950 dark:text-zinc-100">
    <a href="#main-content" class="sr-only focus:not-sr-only focus:absolute focus:top-2 focus:left-2 focus:z-50 focus:rounded focus:bg-emerald-700 focus:px-3 focus:py-2 focus:text-white">{{ __('app.home') }}</a>
    <main id="main-content" tabindex="-1" class="mx-auto flex min-h-screen w-full max-w-xl flex-col items-start justify-center gap-4 px-6 py-16">
        <p class="text-sm font-semibold tracking-wide text-emerald-700 uppercase dark:text-emerald-300">{{ config('app.name') }}</p>
        <h1 class="text-3xl font-bold">@yield('heading')</h1>
        <p class="text-base text-zinc-700 dark:text-zinc-300">@yield('body')</p>
        <p>
            <a href="{{ url('/') }}" class="font-semibold text-emerald-800 underline decoration-2 underline-offset-4 hover:text-emerald-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700 dark:text-emerald-300">{{ __('app.home') }}</a>
        </p>
    </main>
</body>
</html>

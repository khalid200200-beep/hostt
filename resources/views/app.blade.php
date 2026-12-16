<!DOCTYPE html>
@php
    $activeLocale = auth()->user()?->locale ?? session('locale', 'ar');
    $dir = $activeLocale === 'ar' ? 'rtl' : 'ltr';
@endphp
<html lang="{{ $activeLocale }}" dir="{{ $dir }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="description" content="DeployPilot — منصة النشر المدارة والآمنة لمبرمجي الذكاء الاصطناعي عبر تلقينة الوكيل أو رفع ZIP المؤمن.">
    <title inertia>{{ config('app.name', 'DeployPilot') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
    @inertiaHead
</head>
<body class="min-h-screen bg-slate-50 text-slate-900 antialiased selection:bg-teal-600 selection:text-white">
    @inertia
</body>
</html>

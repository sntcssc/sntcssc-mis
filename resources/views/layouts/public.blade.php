@php
    $appDarkMode = (string) \App\Models\Setting::get('appearance.dark_mode', 'light');
    $cookieTheme = request()->cookie('theme');
    $isDarkInitial = $cookieTheme === 'dark' || ($cookieTheme === null && $appDarkMode === 'dark');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['h-full', 'dark' => $isDarkInitial])>
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-full bg-background text-foreground antialiased selection:bg-primary selection:text-primary-foreground flex flex-col justify-between">
        <x-site-mode-banner/>
        @isset($slot)
            {{ $slot }}
        @else
            @yield('content')
        @endisset

        @livewireScripts
    </body>
</html>

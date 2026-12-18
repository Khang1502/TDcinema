<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
    @include('shared.notification-assets')
    @include('shared.validation-assets')
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
    @include('shared.page-assets')
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ $pageTitle === 'TD Cinema' ? $pageTitle : $pageTitle.' | TD Cinema' }}</title>

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @stack('styles')
        @include('frontend.partials.header-assets')
    </head>
    <body class="font-sans antialiased">
        <div class="min-h-screen bg-gray-100">
            @include('layouts.navigation')

            <!-- Page Heading -->
            @isset($header)
                <header class="bg-white shadow">
                    <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
                        {{ $header }}
                    </div>
                </header>
            @endisset

            <!-- Page Content -->
            <main>
                {{ $slot }}
            </main>
        </div>
        @include('frontend.partials.footer')
        @stack('scripts')
        <script src="{{ asset('assets/js/numeric-inputs.js') }}?v={{ filemtime(public_path('assets/js/numeric-inputs.js')) }}" defer></script>
        <script src="{{ asset('assets/js/text-name-inputs.js') }}?v={{ filemtime(public_path('assets/js/text-name-inputs.js')) }}" defer></script>
        <script src="{{ asset('assets/js/form-validation.js') }}?v={{ filemtime(public_path('assets/js/form-validation.js')) }}" defer></script>
    @include('shared.notifications')
</body>
</html>

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
    @include('shared.notification-assets')
    @include('shared.validation-assets')
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
    @include('shared.page-assets')
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'Laravel') }}</title>

        <!-- Scripts -->

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans text-gray-900 antialiased">
        <div class="min-h-screen flex flex-col sm:justify-center items-center pt-6 sm:pt-0 bg-gray-100">
            <div>
                <a href="/">
                    <x-application-logo class="w-20 h-20 fill-current text-gray-500" />
                </a>
            </div>

            <div class="w-full sm:max-w-md mt-6 px-6 py-4 bg-white shadow-md overflow-hidden sm:rounded-lg">
                {{ $slot }}
            </div>
        </div>
    <script src="{{ asset('assets/js/numeric-inputs.js') }}?v={{ filemtime(public_path('assets/js/numeric-inputs.js')) }}" defer></script>
    <script src="{{ asset('assets/js/text-name-inputs.js') }}?v={{ filemtime(public_path('assets/js/text-name-inputs.js')) }}" defer></script>
    <script src="{{ asset('assets/js/form-validation.js') }}?v={{ filemtime(public_path('assets/js/form-validation.js')) }}" defer></script>
    @include('shared.notifications')
</body>
</html>

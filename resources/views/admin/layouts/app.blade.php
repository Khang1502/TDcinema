<!DOCTYPE html>
<html lang="vi">
<head>
    @php $adminBrand = \App\Models\HeaderSetting::current(); @endphp
    @include('shared.notification-assets')
    @include('shared.validation-assets')
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    @include('shared.page-assets')
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Bảng điều khiển') · TD Cinema Admin</title>
    <link rel="icon" href="{{ $adminBrand->logoUrl() }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <link rel="stylesheet" href="{{ asset('assets/css/admin/base.css') }}?v={{ filemtime(public_path('assets/css/admin/base.css')) }}">
    <link rel="stylesheet" href="{{ asset('assets/css/admin/staff-requests.css') }}?v={{ filemtime(public_path('assets/css/admin/staff-requests.css')) }}">
    <link rel="stylesheet" href="{{ asset('assets/css/admin/images.css') }}?v={{ filemtime(public_path('assets/css/admin/images.css')) }}">
    <link rel="stylesheet" href="{{ asset('assets/css/pagination.css') }}?v={{ filemtime(public_path('assets/css/pagination.css')) }}">
    @stack('styles')
</head>
<body class="admin-body">
    @php $staffRequestInbox = app(\App\Support\StaffRequestInbox::class); $staffRequestSummary = $staffRequestInbox->summary(auth()->user()); @endphp
    <div class="admin-shell">
        @include('admin.components.sidebar')
        <script src="{{ asset('assets/js/admin/navigation.js') }}?v={{ filemtime(public_path('assets/js/admin/navigation.js')) }}"></script>
        <button class="admin-backdrop" type="button" aria-label="Đóng menu" data-sidebar-close></button>
        <div class="admin-main">
            @include('admin.components.header')
            <main class="admin-content">
                @yield('content')
            </main>
        </div>
    </div>
    <script src="{{ asset('assets/js/admin/images.js') }}?v={{ filemtime(public_path('assets/js/admin/images.js')) }}" defer></script>
    <script src="{{ asset('assets/js/numeric-inputs.js') }}?v={{ filemtime(public_path('assets/js/numeric-inputs.js')) }}" defer></script>
    <script src="{{ asset('assets/js/text-name-inputs.js') }}?v={{ filemtime(public_path('assets/js/text-name-inputs.js')) }}" defer></script>
    <script src="{{ asset('assets/js/form-validation.js') }}?v={{ filemtime(public_path('assets/js/form-validation.js')) }}" defer></script>
    @if($staffRequestInbox->canView(auth()->user()))<script src="{{ asset('assets/js/admin/staff-requests.js') }}?v={{ filemtime(public_path('assets/js/admin/staff-requests.js')) }}" defer></script>@endif
    @stack('scripts')
@include('shared.notifications')
</body>
</html>

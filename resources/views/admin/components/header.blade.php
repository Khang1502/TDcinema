<header class="admin-topbar">
    @php $adminBrand = $adminBrand ?? \App\Models\HeaderSetting::current(); @endphp
    @php $staffRequestInbox = $staffRequestInbox ?? app(\App\Support\StaffRequestInbox::class); $staffRequestSummary = $staffRequestSummary ?? $staffRequestInbox->summary(auth()->user()); @endphp
    <div class="admin-topbar__left">
        <a class="admin-mobile-brand" href="{{ route('admin.dashboard') }}" aria-label="Bảng điều khiển {{ $adminBrand->brand_name }}"><img src="{{ $adminBrand->logoUrl() }}" width="38" height="38" alt="Logo {{ $adminBrand->brand_name }}"></a>
        <button class="mobile-menu-button" type="button" data-sidebar-open aria-label="Mở menu">@include('admin.partials.icon', ['name'=>'menu', 'size'=>18])</button>
        <div>
            <p class="admin-breadcrumb"><span>TD Cinema</span><b>/</b>@yield('title', 'Bảng điều khiển')</p>
            <h1>@yield('title', 'Bảng điều khiển')</h1>
        </div>
    </div>
    <div class="admin-topbar__right">
        @if($staffRequestInbox->canView(auth()->user()))
            <details class="staff-request-menu" data-staff-request-menu data-summary-url="{{ route('admin.staff-requests.summary') }}" data-latest-id="{{ $staffRequestSummary['items']->first()?->id ?? 0 }}">
                <summary class="staff-request-trigger {{ $staffRequestSummary['count'] ? 'has-requests' : '' }}" aria-label="Yêu cầu: {{ $staffRequestSummary['count'] }} cần xử lý">
                    @include('admin.partials.icon', ['name' => 'bell', 'size' => 19])
                    <span>Yêu cầu</span>
                    <b data-staff-request-count>{{ $staffRequestSummary['count'] }}</b>
                </summary>
                <div class="staff-request-popover">
                    <div class="staff-request-popover__head"><strong>Yêu cầu</strong><a href="{{ route('admin.staff-requests.index') }}">Xem tất cả</a></div>
                    <div class="staff-request-popover__items" data-staff-request-list>@include('admin.components.staff-request-items', ['items' => $staffRequestSummary['items']])</div>
                </div>
            </details>
        @endif
        <span class="admin-role-badge">{{ auth()->user()->adminRoleLabel() }}</span>
        <div class="admin-date"><span class="admin-date__dot"></span><span>{{ now()->format('d/m/Y') }}</span></div>
        <a href="{{ route('home') }}" class="admin-view-site" aria-label="Về trang khách">Về trang khách <span aria-hidden="true">@include('admin.partials.icon', ['name'=>'arrow-right', 'size'=>18])</span></a>
        <a href="{{ route('admin.website.index') }}" class="admin-view-site" aria-label="Quản lý website">@include('admin.partials.icon', ['name'=>'globe', 'size'=>18]) Quản lý website</a>
    </div>
</header>

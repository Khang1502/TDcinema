<x-app-layout page-title="Tổng quan tài khoản">
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/frontend/profile.css') }}?v={{ filemtime(public_path('assets/css/frontend/profile.css')) }}">
    @endpush
    <div class="profile-page">
        <div class="profile-container">
            <div class="profile-grid">
                @include('profile.partials.account-sidebar', ['active' => 'dashboard'])
                <main class="card main-card account-content">
                    <div class="account-heading"><div><span>TRUNG TÂM TÀI KHOẢN</span><h1>Chào {{ auth()->user()->name }}</h1><p>Vé, Stars và quà của bạn ở cùng một nơi.</p></div></div>
                    <div class="account-dashboard-stats">
                        <a href="{{ route('customer.tickets') }}"><span>Vé đã mua</span><strong>{{ number_format($ticketCount, 0, ',', '.') }}</strong><small>Xem lịch sử vé →</small></a>
                        <a href="{{ route('customer.membership') }}"><span>Stars khả dụng</span><strong>{{ number_format(auth()->user()->points ?? 0, 0, ',', '.') }}</strong><small>Xem quyền lợi →</small></a>
                        <a href="{{ route('customer.gifts') }}"><span>Quà thành viên khả dụng</span><strong>{{ number_format($giftCount, 0, ',', '.') }}</strong><small>Xem quà của bạn →</small></a>
                    </div>
                    <section class="account-dashboard-next" aria-labelledby="next-ticket-title">
                        <div><h2 id="next-ticket-title">Vé sắp chiếu gần nhất</h2><a href="{{ route('customer.notifications') }}">Xem thông báo →</a></div>
                        @if($nextTicket)
                            <strong>{{ $nextTicket->showtime?->movie?->title ?? 'Phim' }}</strong>
                            <p>{{ $nextTicket->showtime?->start_time?->format('H:i · d/m/Y') }} · {{ $nextTicket->showtime?->room?->cinema?->name ?? 'TD Cinema' }} · Ghế {{ $nextTicket->seat?->seat_row }}{{ $nextTicket->seat?->seat_number }}</p>
                            <a class="account-action" href="{{ route('customer.tickets') }}">Xem chi tiết vé</a>
                        @else
                            <p>Bạn chưa có vé sắp chiếu.</p><a class="account-action" href="{{ route('movies.index') }}">Tìm phim đang chiếu</a>
                        @endif
                    </section>
                </main>
            </div>
        </div>
    </div>
</x-app-layout>

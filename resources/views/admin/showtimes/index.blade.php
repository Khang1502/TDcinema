@extends('admin.layouts.app')
@php
    $showCinemaFilter = false;
@endphp
@section('title', 'Quản lý suất chiếu')

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/admin/showtimes.css') }}?v={{ filemtime(public_path('assets/css/admin/showtimes.css')) }}"><link rel="stylesheet" href="{{ asset('assets/css/admin/showtime-search.css') }}?v={{ filemtime(public_path('assets/css/admin/showtime-search.css')) }}">
@endpush

@section('content')
<div class="st-wrap space-y-6">
    <div class="flex items-start justify-between">
        <div>
            <h1 class="text-2xl font-bold text-white">Quản lý suất chiếu</h1>
            <p class="text-sm text-slate-400 mt-1">Theo dõi suất chiếu theo phim, rạp và thời gian.</p>
        </div>
        <a href="{{ route('admin.showtimes.create') }}" class="btn-primary">@include('admin.partials.icon',['name'=>'plus','size'=>16]) Thêm suất chiếu mới</a>
    </div>

    @if($openRefundCount > 0)
        <section class="st-card space-y-4 border border-sky-500/40" aria-labelledby="showtime-refunds-title">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 id="showtime-refunds-title" class="text-lg font-bold text-sky-200">Yêu cầu hoàn vé do hủy suất đang chờ xử lý</h2>
                    <p class="text-sm text-slate-300 mt-1">Duyệt yêu cầu và xác nhận tiền đã chi là hai bước riêng. Xem từng vé để xử lý.</p>
                </div>
                <span class="rounded-full border border-sky-500/50 px-3 py-1 text-sm font-semibold text-sky-200">{{ $openRefundCount }} yêu cầu</span>
            </div>
            <div class="grid gap-3 md:grid-cols-2">
                @foreach($cancellationRefunds as $refund)
                    <a href="{{ route('admin.tickets.show', $refund->ticket_id) }}" class="block rounded-xl border border-slate-700 bg-slate-900/70 p-4 text-slate-100 hover:border-sky-400 focus-visible:outline focus-visible:outline-2 focus-visible:outline-sky-400">
                        <strong class="block text-sm">Vé #{{ $refund->ticket_id }} · {{ $refund->status === 'pending' ? 'Chờ duyệt' : 'Đã duyệt, chờ xác nhận chi' }}</strong>
                        <span class="mt-1 block text-sm text-slate-300">{{ $refund->ticket?->showtime?->movie?->title ?? 'Suất chiếu' }} · Ghế {{ $refund->ticket?->seat?->seat_row }}{{ $refund->ticket?->seat?->seat_number }}</span>
                        <span class="mt-2 block font-semibold text-sky-200">{{ number_format($refund->amount, 0, ',', '.') }} đ</span>
                        <span class="mt-3 block text-sm font-semibold text-sky-300">Xem chi tiết vé →</span>
                    </a>
                @endforeach
            </div>
            @if($cancellationRefunds->hasPages())<nav aria-label="Trang yêu cầu hoàn do hủy suất" class="text-sm text-slate-200">{{ $cancellationRefunds->links() }}</nav>@endif
        </section>
    @endif

    @if($openIssueCount > 0)
        <section class="st-card space-y-4 border border-amber-500/40" aria-labelledby="showtime-cancellation-issues-title">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 id="showtime-cancellation-issues-title" class="text-lg font-bold text-amber-200">Ngoại lệ hủy suất cần đối soát</h2>
                    <p class="text-sm text-slate-300 mt-1">{{ $openIssueCount }} việc chưa xử lý. Chỉ xác nhận hoàn tiền sau khi phân bổ khoản thu và kiểm tra chứng từ.</p>
                </div>
                <span class="rounded-full border border-amber-500/50 px-3 py-1 text-sm font-semibold text-amber-200">{{ $openIssueCount }} cần xử lý</span>
            </div>
            <div class="grid gap-3 md:grid-cols-2">
                @foreach($cancellationIssues as $issue)
                    <div class="rounded-xl border border-slate-700 bg-slate-900/70 p-4 text-slate-100">
                        <a href="{{ route('admin.tickets.show', $issue->ticket_id) }}" class="block rounded-lg hover:text-sky-200 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-400">
                            <strong class="block text-sm">{{ $issue->kind === 'food_refund' ? 'Bắp nước cần quyết định hoàn' : 'Vé cần phân bổ tiền hoàn' }} · Vé #{{ $issue->ticket_id }}</strong>
                            <span class="mt-1 block text-sm text-slate-300">{{ $issue->showtime?->movie?->title ?? 'Suất chiếu' }} · {{ $issue->ticket?->seat?->seat_row }}{{ $issue->ticket?->seat?->seat_number }}</span>
                            <span class="mt-2 block text-sm text-amber-100">{{ $issue->detail }}</span>
                            <span class="mt-3 inline-block text-sm font-semibold text-sky-300">Xem chi tiết vé →</span>
                        </a>
                        @if($issue->kind === 'food_refund' && in_array(auth()->user()?->role, ['admin', 'manager'], true))
                            <details class="mt-4 border-t border-slate-700 pt-3">
                                <summary class="cursor-pointer text-sm font-semibold text-amber-200 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-400">Ghi quyết định thủ công</summary>
                                <form method="POST" action="{{ route('admin.showtime-cancellation-issues.resolve', $issue) }}" class="mt-3 grid gap-3 text-sm">
                                    @csrf
                                    <p class="text-slate-300">Chỉ đóng khi đã đối chiếu và xác nhận không phát sinh khoản hoàn, hoặc ngoại lệ bị trùng. Nếu còn phải trả tiền, giữ việc này ở hàng chờ.</p>
                                    <label class="grid gap-1">Quyết định
                                        <select name="decision" required class="min-h-[44px] rounded-lg border border-slate-600 bg-slate-950 px-3 text-slate-100">
                                            <option value="no_refund_due">Không phát sinh hoàn</option>
                                            <option value="duplicate">Ngoại lệ trùng</option>
                                        </select>
                                    </label>
                                    <label class="grid gap-1">Lý do và kết quả đối chiếu
                                        <textarea name="resolution_note" required minlength="20" maxlength="450" rows="3" class="rounded-lg border border-slate-600 bg-slate-950 p-3 text-slate-100"></textarea>
                                    </label>
                                    <label class="grid gap-1">Mã chứng từ đối chiếu
                                        <input name="resolution_reference" required minlength="3" maxlength="120" class="min-h-[44px] rounded-lg border border-slate-600 bg-slate-950 px-3 text-slate-100">
                                    </label>
                                    <button type="submit" class="min-h-[44px] rounded-lg border border-amber-400/60 px-4 font-semibold text-amber-100 hover:bg-amber-400/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-400">Lưu quyết định</button>
                                </form>
                            </details>
                        @endif
                    </div>
                @endforeach
            </div>
            @if($cancellationIssues->hasPages())
                <nav aria-label="Trang ngoại lệ hủy suất" class="text-sm text-slate-200">{{ $cancellationIssues->links() }}</nav>
            @endif
        </section>
    @endif

    @if($resolvedIssues->count())
        <section class="st-card space-y-4" aria-labelledby="showtime-resolved-issues-title">
            <div>
                <h2 id="showtime-resolved-issues-title" class="text-lg font-bold text-slate-100">Ngoại lệ đã đối soát</h2>
                <p class="mt-1 text-sm text-slate-300">Giữ lại người xử lý, lý do và chứng từ. Quyết định thủ công không tự ghi nhận đã hoàn tiền.</p>
            </div>
            <div class="grid gap-3 md:grid-cols-2">
                @foreach($resolvedIssues as $resolved)
                    <div class="rounded-xl border border-slate-700 bg-slate-900/70 p-4 text-sm text-slate-200">
                        <strong class="block text-slate-100">{{ $resolved->showtime?->movie?->title ?? 'Suất chiếu' }} · Vé #{{ $resolved->ticket_id }}</strong>
                        <span class="mt-2 block">{{ $resolved->resolution_note ?: 'Đã ghi nhận hoàn tiền theo chứng từ.' }}</span>
                        <span class="mt-2 block">Chứng từ: <b>{{ $resolved->resolution_reference ?: 'Xem yêu cầu hoàn liên quan' }}</b></span>
                        <span class="mt-1 block text-slate-400">{{ $resolved->resolver?->name ?? 'Hệ thống' }} · {{ $resolved->resolved_at?->format('d/m/Y H:i') }}</span>
                    </div>
                @endforeach
            </div>
            @if($resolvedIssues->hasPages())<nav aria-label="Trang ngoại lệ đã đối soát" class="text-sm text-slate-200">{{ $resolvedIssues->links() }}</nav>@endif
        </section>
    @endif

    <div class="st-card space-y-3">
        <form method="POST" action="{{ route('admin.showtimes.refresh-schedule') }}" class="schedule-refresh-form">@csrf
            <div><strong>Đồng bộ theo trạng thái phim</strong><p>Bổ sung lịch cho phim đang chiếu; gỡ lịch sắp chiếu, giữ nguyên vé đã đặt.</p></div>
            <label>Số ngày<select name="days"><option value="7">7 ngày</option><option value="14">14 ngày</option><option value="30">30 ngày</option></select></label><button type="submit" class="btn-primary">Bổ sung lịch chiếu</button>
        </form>
    </div>
    @include('admin.showtimes._search')

    <div class="st-card space-y-3">
        <div class="sf-table-scroll rounded-xl border border-slate-800">
            <table class="st-table">
                <thead>
                    <tr>
                        <th>Phim</th>
                        <th>Rạp chiếu</th>
                        <th>Phòng</th>
                        <th>Ngày chiếu</th>
                        <th>Bắt đầu</th>
                        <th>Kết thúc</th>
                        <th>Giá vé</th>
                        <th style="text-align:right;">Vé xác nhận</th>
                        <th class="admin-actions-cell" style="text-align:right;">Hành động</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($showtimes as $showtime)
                        <tr>
                            <td>{{ $showtime->movie->title ?? '-' }}<small class="sf-result-state {{ $showtime->status }}">{{ $showtime->status === 'cancelled' ? 'Đã hủy' : 'Đang hoạt động' }}</small></td>
                            <td>{{ $showtime->room->cinema->name ?? '-' }}</td>
                            <td>{{ $showtime->room->name ?? '-' }}</td>
                            <td class="whitespace-nowrap">{{ \Carbon\Carbon::parse($showtime->start_time)->format('d/m/Y') }}</td>
                            <td>{{ \Carbon\Carbon::parse($showtime->start_time)->format('H:i') }}</td>
                            <td>{{ \Carbon\Carbon::parse($showtime->end_time)->format('H:i') }}</td>
                            <td>{{ number_format($showtime->base_price ?? 0, 0, ',', '.') }} đ</td>
                            <td style="text-align:right;">{{ number_format($showtime->confirmed_tickets_count) }}</td>
                            <td class="admin-actions-cell" style="text-align:right;">
                                <div class="admin-actions admin-actions--end">
                                    <a href="{{ route('admin.showtimes.create', [
                                        'movie_id' => $showtime->movie_id,
                                        'room_id' => $showtime->room_id,
                                        'date' => \Carbon\Carbon::parse($showtime->start_time)->toDateString(),
                                        'start_time' => \Carbon\Carbon::parse($showtime->start_time)->format('Y-m-d\TH:i'),
                                        'end_time' => \Carbon\Carbon::parse($showtime->end_time)->format('Y-m-d\TH:i'),
                                    ]) }}" class="admin-action admin-action--icon" title="Nhân bản suất này" aria-label="Nhân bản suất này">@include('admin.partials.icon',['name'=>'copy','size'=>18])</a>
                                    <a href="{{ route('admin.showtimes.edit', $showtime) }}" class="admin-action admin-action--icon admin-action--edit" title="Sửa" aria-label="Sửa">@include('admin.partials.icon', ['name'=>'pencil', 'size'=>18])</a>
                                    <form action="{{ route('admin.showtimes.destroy', $showtime) }}" method="POST">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" data-confirm-submit="Xóa suất chiếu này?" class="admin-action admin-action--icon admin-action--danger" title="Xóa" aria-label="Xóa">@include('admin.partials.icon', ['name'=>'trash-2', 'size'=>18])</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="text-center text-slate-400 py-6">Không có suất phù hợp. Thử đổi ngày hoặc chọn “Tất cả ngày” để xem thêm lịch.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($showtimes->hasPages())
            <div class="flex items-center justify-between text-sm text-slate-300">
                <span>Hiển thị {{ $showtimes->firstItem() }}–{{ $showtimes->lastItem() }} / {{ $showtimes->total() }} suất</span>
                {{ $showtimes->onEachSide(1)->links() }}
            </div>
        @endif
    </div>
</div>
@endsection

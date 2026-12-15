@extends('admin.layouts.app')
@section('title', 'Bán bắp nước tại quầy')
@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/admin/quantity-stepper.css') }}?v={{ filemtime(public_path('assets/css/admin/quantity-stepper.css')) }}">
@endpush
@section('content')
<div class="counter-food-page mx-auto px-4 text-slate-100 space-y-5">
    <div class="flex justify-between items-center gap-3"><div><p class="text-sm text-slate-400">Bắp nước · bán tại quầy không cần vé hoặc tài khoản khách</p><h1 class="text-3xl font-bold">Bán bắp nước tại quầy</h1></div><a class="text-blue-300" href="{{ route('admin.food-orders.index', ['view' => 'all']) }}">← Quay về Quản lý bắp nước</a></div>
    <div class="rounded-xl border border-sky-700 bg-sky-950/60 px-4 py-3 text-sky-100" role="status">
        @if($activeShift)Ca #{{ $activeShift->id }} đang mở tại {{ $activeShift->cinema?->name }}.
        @elseif($hasShiftAtPreviousCinema)Ca tại rạp trước chưa được đóng. Liên hệ quản trị viên để đóng ca cũ trước khi bán hàng tại rạp hiện tại.
        @else Chưa mở ca thu ngân. <a class="font-semibold underline" href="{{ route('admin.cashier-shifts.index') }}">Mở ca để bắt đầu bán hàng</a>. @endif
    </div>
    @if($errors->any())<div class="rounded-lg border border-red-700 bg-red-950/60 p-4 text-red-200" role="alert">{{ $errors->first() }}</div>@endif
    <form method="POST" action="{{ route('admin.food-orders.store') }}" class="space-y-5" id="food-sale-form">
        @csrf
        <input type="hidden" name="sale_token" value="{{ $saleToken }}">
        <p class="text-sm text-slate-400">Chọn tối đa {{ config('booking_limits.quantity_per_food_item') }} phần cho mỗi loại, giống trang đặt vé online.</p>
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-4">
            @forelse($products as $product)
                @php
                    $stockLimit = $foodStockLimits[$product->id] ?? 0;
                    $saleStatus = $product->saleStatus($stockLimit);
                    $canSell = $saleStatus === 'available';
                @endphp
                <div @class(['rounded-xl border bg-[#111a2f] p-4 space-y-3', 'border-slate-700' => $canSell, 'border-rose-500/60 bg-rose-950/20' => $saleStatus === 'out_of_stock', 'border-amber-500/60 bg-amber-950/20' => $saleStatus === 'unavailable'])>
                    <div class="flex gap-3 items-center">
                        @if($product->imageUrl())<img src="{{ $product->imageUrl() }}" alt="" @class(['h-16 w-16 rounded-lg object-cover', 'opacity-45 grayscale' => !$canSell])>@endif
                        <div><h2 class="font-semibold">{{ $product->name }}</h2><p class="text-sm text-slate-400">{{ number_format($product->price, 0, ',', '.') }}đ / phần</p></div>
                    </div>
                    <p @class(['text-sm font-semibold', 'text-emerald-300' => $canSell, 'text-rose-300' => $saleStatus === 'out_of_stock', 'text-amber-300' => $saleStatus === 'unavailable']) role="status">
                        @if($canSell) Còn hàng
                        @elseif($saleStatus === 'out_of_stock') Sản phẩm này đã hết hàng{{ $product->status === 'available' ? ' tại rạp đang trực' : '' }}.
                        @else Sản phẩm này đã tạm ngưng bán. @endif
                    </p>
                    @if($product->is_hidden)<p class="rounded-lg bg-amber-900/50 px-3 py-2 text-sm font-bold text-amber-200">Đang ẩn khỏi trang bán</p>@endif
                    <label class="block text-sm" for="qty-{{ $product->id }}">Số lượng</label>
                    <div class="quantity-stepper" data-quantity-stepper>
                        <button type="button" data-quantity-adjust="-1" aria-label="Giảm số lượng {{ $product->name }}">−</button>
                        <input id="qty-{{ $product->id }}" type="number" inputmode="numeric" min="0" max="{{ $canSell ? $stockLimit : 0 }}" @disabled(!$canSell) value="{{ $canSell ? min($stockLimit, (int) old('items.'.$product->id, 0)) : 0 }}" name="items[{{ $product->id }}]" data-price="{{ $product->price }}">
                        <button type="button" data-quantity-adjust="1" aria-label="Tăng số lượng {{ $product->name }}">+</button>
                    </div>
                    @if(auth()->user()->hasAdminPermission('foods.manage'))
                        <div class="flex gap-2 items-end border-t border-slate-700 pt-3">
                            <div class="flex-1"><label class="block text-xs text-slate-300 mb-1" for="food-status-{{ $product->id }}">Trạng thái bán</label>
                                <select id="food-status-{{ $product->id }}" name="status" form="food-status-form-{{ $product->id }}" class="w-full rounded-lg border border-slate-500 bg-slate-950 px-2 py-2 text-sm">
                                    @include('admin.foods._status-options', ['selectedStatus' => $product->status])
                                </select>
                            </div>
                            <button type="submit" form="food-status-form-{{ $product->id }}" class="rounded-lg border border-sky-600 px-3 py-2 text-sm font-semibold text-sky-200">Lưu</button>
                        </div>
                        @if($product->status === 'unavailable')
                            <button type="submit" form="food-visibility-form-{{ $product->id }}" class="w-full rounded-lg border border-amber-500 px-3 py-2 text-sm font-semibold text-amber-200">{{ $product->is_hidden ? 'Hiện sản phẩm' : 'Ẩn sản phẩm' }}</button>
                        @endif
                    @endif
                </div>
            @empty
                <p class="text-slate-400">Chưa có sản phẩm đang bán.</p>
            @endforelse
        </div>
        <div class="sticky bottom-3 rounded-xl border border-slate-600 bg-slate-900 p-4 flex flex-wrap justify-between items-center gap-3 shadow-xl">
            <div><p class="text-sm text-slate-400">Tổng tạm tính</p><strong class="text-2xl" id="food-total">0đ</strong><p class="text-xs text-slate-400">Giá được xác minh lại khi thu tiền.</p></div>
            <div class="grid gap-2 min-w-[220px]">
                <label class="text-sm font-semibold" for="food-cash-received">Tiền khách đưa (đ)</label>
                <input id="food-cash-received" name="cash_received" type="number" inputmode="numeric" min="0" max="999999999" step="1" required value="{{ old('cash_received') }}" class="rounded-lg border border-slate-500 bg-slate-950 px-3 py-2 text-white">
                <span class="text-sm text-emerald-300" id="food-cash-change" aria-live="polite">Tiền thối: 0đ</span>
                <span class="text-sm text-rose-300" id="food-cash-short" aria-live="polite" hidden>Tiền còn thiếu: 0đ</span>
                @error('cash_received')<span class="text-sm text-rose-300">{{ $message }}</span>@enderror
            </div>
            <button type="submit" id="food-submit" @disabled(!$activeShift) class="rounded-lg bg-blue-600 px-5 py-3 font-semibold hover:bg-blue-500 disabled:opacity-50">Xác nhận đã thu tiền mặt</button>
        </div>
    </form>
    @if(auth()->user()->hasAdminPermission('foods.manage'))
        @foreach($products as $product)
            <form id="food-status-form-{{ $product->id }}" method="POST" action="{{ route('admin.foods.status', $product) }}">@csrf @method('PATCH')</form>
            @if($product->status === 'unavailable')<form id="food-visibility-form-{{ $product->id }}" method="POST" action="{{ route('admin.foods.visibility', $product) }}">@csrf @method('PATCH')</form>@endif
        @endforeach
    @endif
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('food-sale-form');
    const cashInput = document.getElementById('food-cash-received');
    let total = 0;
    const money = value => new Intl.NumberFormat('vi-VN').format(value) + 'đ';
    const update = () => {
        total = [...form.querySelectorAll('[data-price]')].reduce((sum, input) => sum + Number(input.value || 0) * Number(input.dataset.price), 0);
        document.getElementById('food-total').textContent = money(total);
        const received = Math.max(0, Number(cashInput.value) || 0);
        document.getElementById('food-cash-change').textContent = 'Tiền thối: ' + money(Math.max(0, received - total));
        const short = Math.max(0, total - received);
        document.getElementById('food-cash-short').textContent = 'Tiền còn thiếu: ' + money(short);
        document.getElementById('food-cash-short').hidden = short === 0;
    };
    form.addEventListener('input', update);
    form.addEventListener('submit', event => {
        if (![...form.querySelectorAll('[data-price]')].some(input => Number(input.value) > 0)) { event.preventDefault(); alert('Vui lòng chọn sản phẩm.'); return; }
        if (Number(cashInput.value) < total) { event.preventDefault(); cashInput.focus(); return; }
        document.getElementById('food-submit').disabled = true;
    });
    update();
});
</script>
@endsection
@push('scripts')
    <script src="{{ asset('assets/js/admin/quantity-stepper.js') }}?v={{ filemtime(public_path('assets/js/admin/quantity-stepper.js')) }}" defer></script>
@endpush

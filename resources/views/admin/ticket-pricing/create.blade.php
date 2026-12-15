@extends('admin.layouts.app')
@section('title', 'Thêm quy tắc giá')
@include('admin.partials.directory-assets')
@push('styles')<link rel="stylesheet" href="{{ asset('assets/css/admin/ticket-pricing.css') }}?v={{ filemtime(public_path('assets/css/admin/ticket-pricing.css')) }}">@endpush
@section('content')
<div class="ad-page pricing-page">
    <header class="ad-heading"><div><span class="ad-kicker">TD CINEMA · GIÁ VÉ</span><h1>Thêm quy tắc giá</h1><p>Thiết lập giá cho suất chiếu mới. Quy tắc mặc định tạm dừng để bạn kiểm tra trước khi bật.</p></div><a class="ad-button" href="{{ route('admin.ticket-pricing.index') }}">← Quay về bảng giá vé</a></header>
    @if($errors->any())<div class="pricing-message pricing-message--error" role="alert"><strong>Vui lòng kiểm tra lại thông tin.</strong>@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    <section class="ad-panel pricing-create"><div class="pricing-section-head"><div><span class="ad-kicker">THIẾT LẬP GIÁ</span><h2>Quy tắc mới</h2><p>Để trống điều kiện nếu áp dụng cho mọi suất. Phụ thu lễ nên có ưu tiên cao hơn phụ thu cuối tuần.</p></div></div><form method="POST" action="{{ route('admin.ticket-pricing.store') }}">@csrf @include('admin.ticket-pricing._form')</form></section>
</div>
@endsection

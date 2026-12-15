@extends('admin.layouts.app')
@section('title', 'Chỉnh sửa quy tắc giá')
@include('admin.partials.directory-assets')
@push('styles')<link rel="stylesheet" href="{{ asset('assets/css/admin/ticket-pricing.css') }}?v={{ filemtime(public_path('assets/css/admin/ticket-pricing.css')) }}">@endpush
@section('content')
<div class="ad-page pricing-page">
    <header class="ad-heading"><div><span class="ad-kicker">TD CINEMA · GIÁ VÉ</span><h1>Chỉnh sửa quy tắc giá</h1><p>{{ $rule->name }} · Thay đổi chỉ áp dụng cho lần tính giá mới. Vé đã bán giữ giá đã lưu.</p></div><a class="ad-button" href="{{ route('admin.ticket-pricing.index') }}">← Quay về bảng giá vé</a></header>
    @if($errors->any())<div class="pricing-message pricing-message--error" role="alert"><strong>Vui lòng kiểm tra lại thông tin.</strong>@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    <section class="ad-panel pricing-create"><div class="pricing-section-head"><div><span class="ad-kicker">QUY TẮC #{{ $rule->id }}</span><h2>{{ $rule->name }}</h2><p>Kiểm tra phạm vi rạp, phòng và thời gian hiệu lực trước khi lưu.</p></div></div><form method="POST" action="{{ route('admin.ticket-pricing.update', $rule) }}">@csrf @method('PUT') @include('admin.ticket-pricing._form')</form></section>
</div>
@endsection

@extends('admin.layouts.app')
@section('title', 'Chỉnh phương thức thanh toán')
@include('admin.payment-methods._assets')
@section('content')
<div class="ad-page payment-page">
    <header class="ad-heading"><div><span class="ad-kicker">TD CINEMA · {{ strtoupper($method->code) }}</span><h1>Chỉnh sửa {{ $method->name }}</h1><p>Nội dung được dùng tại bước thanh toán và khi tra cứu giao dịch.</p></div><a class="ad-button" href="{{ route('admin.payment-methods.index') }}">@include('admin.partials.icon', ['name'=>'arrow-left', 'size'=>17]) Danh sách phương thức</a></header>
    @if($errors->any())<div class="pay-errors" data-inline-notification role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    <div class="pm-editor-grid">
        <form class="ad-panel pm-editor" method="POST" action="{{ route('admin.payment-methods.update', $method) }}" enctype="multipart/form-data">
            @csrf @method('PUT')
            <div class="pay-card-heading"><h2>@include('admin.partials.icon', ['name'=>'pencil', 'size'=>19]) Nội dung hiển thị</h2></div>
            <label class="pay-field"><span>Tên phương thức <b>*</b></span><input type="text" name="name" value="{{ old('name', $method->name) }}" maxlength="100" required autocomplete="off">@error('name')<small class="pm-field-error">{{ $message }}</small>@enderror</label>
            <label class="pay-field"><span>Mô tả ngắn</span><textarea name="description" rows="3" maxlength="500" placeholder="Các loại thẻ hoặc cách thanh toán được hỗ trợ…">{{ old('description', $method->description) }}</textarea><small>Hiển thị dưới tên phương thức ở trang thanh toán.</small></label>
            <label class="pay-field"><span>Hướng dẫn thanh toán</span><textarea name="instructions" rows="5" maxlength="2000" placeholder="Nhập hướng dẫn hoặc lưu ý dành cho khách hàng…">{{ old('instructions', $method->instructions) }}</textarea><small>Có thể xuống dòng để chia các bước hướng dẫn.</small></label>
            @if($method->code === 'bank_transfer')
                @php($selectedBankBin = old('bank_bin', $method->bank_bin))
                <div class="pm-bank-settings">
                    <div class="pay-card-heading"><h2>@include('admin.partials.icon', ['name'=>'wallet', 'size'=>19]) Tài khoản nhận chuyển khoản</h2></div>
                    <p>Thông tin này dùng để tạo VietQR tại quầy. Mã QR sẽ tự thêm đúng số tiền cần thu sau ưu đãi. Hãy đối chiếu số tài khoản và tên chủ tài khoản với ngân hàng trước khi bật; VietQR không xác minh tài khoản từ các ô nhập này.</p>
                    <div class="pm-editor-row">
                        <label class="pay-field"><span>Mã BIN ngân hàng <b>*</b></span><select name="bank_bin" required><option value="">Chọn ngân hàng nhận tiền</option>@if($selectedBankBin && !\App\Support\VietQrBankDirectory::supports($selectedBankBin))<option value="{{ $selectedBankBin }}" selected disabled>BIN {{ $selectedBankBin }} không được VietQR hỗ trợ</option>@endif @foreach(\App\Support\VietQrBankDirectory::all() as $bin => $bankName)<option value="{{ $bin }}" @selected((string) $selectedBankBin === (string) $bin)>{{ $bankName }} · {{ $bin }}</option>@endforeach</select><small>Chọn từ danh sách ngân hàng VietQR hỗ trợ.</small>@error('bank_bin')<small class="pm-field-error">{{ $message }}</small>@enderror</label>
                        <label class="pay-field"><span>Số tài khoản nhận tiền <b>*</b></span><input type="text" name="bank_account" value="{{ old('bank_account', $method->bank_account) }}" maxlength="19" autocomplete="off" placeholder="Số tài khoản ngân hàng"><small>6–19 chữ hoặc số, không có khoảng trắng.</small>@error('bank_account')<small class="pm-field-error">{{ $message }}</small>@enderror</label>
                    </div>
                    <label class="pay-field"><span>Tên chủ tài khoản <b>*</b></span><input type="text" name="bank_account_name" value="{{ old('bank_account_name', $method->bank_account_name) }}" maxlength="50" autocomplete="off" placeholder="Tên hiển thị của tài khoản nhận tiền">@error('bank_account_name')<small class="pm-field-error">{{ $message }}</small>@enderror</label>
                </div>
            @endif
            <label class="pay-field"><span>Ảnh phương thức</span><input type="file" name="logo" accept="image/png,image/jpeg,image/webp"><small>PNG, JPG hoặc WebP, tối đa 2 MB. Để trống để giữ ảnh hiện tại.</small>@error('logo')<small class="pm-field-error">{{ $message }}</small>@enderror</label>
            <div class="pm-editor-row"><label class="pay-field"><span>Nhãn nổi bật</span><input type="text" name="badge" value="{{ old('badge', $method->badge) }}" maxlength="40" placeholder="Ví dụ: Nhanh chóng"><small>Để trống nếu không cần nhãn.</small></label><label class="pay-field"><span>Thứ tự hiển thị <b>*</b></span><input type="number" name="sort_order" value="{{ old('sort_order', $method->sort_order) }}" min="0" max="9999" required><small>Số nhỏ hiển thị trước.</small></label></div>
            <label class="pm-enabled"><input type="hidden" name="is_enabled" value="0"><input type="checkbox" name="is_enabled" value="1" @checked(old('is_enabled', $method->is_enabled))><span><strong>Cho phép sử dụng phương thức này</strong><small>{{ $method->is_online ? 'Khách có thể chọn tại bước thanh toán trực tuyến.' : ($method->code === 'bank_transfer' ? 'Nhân viên có thể hiển thị VietQR và thu chuyển khoản tại quầy.' : 'Nhân viên có thể tạo vé và thu tiền mặt tại quầy.') }}</small></span></label>
            <footer class="pm-save-actions"><a class="ad-button" href="{{ route('admin.payment-methods.index') }}">Hủy</a><button class="ad-button primary" type="submit">@include('admin.partials.icon', ['name'=>'save', 'size'=>17]) Lưu thay đổi</button></footer>
        </form>
        <aside class="ad-panel pm-context">
            <span class="pm-brand" data-method="{{ $method->code }}" aria-hidden="true">@if($method->logoUrl())<img src="{{ $method->logoUrl() }}" alt="" width="120" height="72">@else{{ $method->monogram() }}@endif</span><h2>{{ $method->name }}</h2>
            <dl class="pay-summary-list"><div><dt>Mã phương thức</dt><dd><code>{{ $method->code }}</code></dd></div><div><dt>Phạm vi áp dụng</dt><dd>{{ $method->is_online ? 'Thanh toán trực tuyến' : 'Tạo vé tại quầy' }}</dd></div><div><dt>Luồng xử lý hiện tại</dt><dd>{{ $method->code === 'bank_transfer' ? 'VietQR · thu ngân xác nhận tiền về' : (!$method->is_online ? 'Thu tiền tại quầy' : ($method->isDemo() ? 'Thanh toán mô phỏng' : 'Cổng MoMo')) }}</dd></div></dl>
            <p>{{ $method->is_online ? 'Tên, mô tả, hướng dẫn và nhãn được cập nhật ở trang thanh toán sau khi lưu.' : 'Phương thức tại quầy không xuất hiện trong danh sách thanh toán trực tuyến.' }}</p>
            @if($method->is_online)<p>{{ $method->isDemo() ? 'Chế độ mô phỏng không trừ tiền của khách. Nội dung hiển thị không thay đổi luồng xử lý giao dịch.' : 'Kết nối MoMo sử dụng cấu hình tích hợp của hệ thống. Nội dung hiển thị không thay đổi thông tin kết nối.' }}</p>@endif
            <p>Lịch sử giao dịch được giữ khi đổi tên hoặc tạm dừng. Mã phương thức được giữ cố định để liên kết dữ liệu.</p>
        </aside>
    </div>
</div>
@endsection

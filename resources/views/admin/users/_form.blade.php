@php
    $isEdit = isset($user);
    $adminOnly = $adminOnly ?? request()->boolean('admin_only');
    $availableRoles = ['admin'=>'Super admin','manager'=>'Manager admin','staff'=>'Basic admin'];
    if (!$adminOnly) $availableRoles['customer'] = 'Khách hàng';
@endphp
<div class="space-y-4">
    <div>
        <label class="block text-sm text-slate-300 mb-1">Họ tên</label>
        <input type="text" name="name" value="{{ old('name', $user->name ?? '') }}" class="users-input" required>
    </div>
    <div class="grid md:grid-cols-2 gap-4">
        <div>
            <label class="block text-sm text-slate-300 mb-1">Email</label>
            <input type="email" name="email" value="{{ old('email', $user->email ?? '') }}" class="users-input" required>
        </div>
        <div>
            <label class="block text-sm text-slate-300 mb-1">Số điện thoại</label>
            <input type="tel" name="phone" value="{{ old('phone', $user->phone ?? '') }}" inputmode="numeric" pattern="0[35789][0-9]{8}" minlength="10" maxlength="10" autocomplete="tel" class="users-input">
        </div>
    </div>
    <div class="grid md:grid-cols-2 gap-4">
        <div>
            <label class="block text-sm text-slate-300 mb-1">Ngày sinh</label>
            <input type="date" name="birthday" max="{{ today()->toDateString() }}" value="{{ old('birthday', isset($user) && $user->birthday ? $user->birthday->format('Y-m-d') : '') }}" class="users-input">
        </div>
        <div>
            <label class="block text-sm text-slate-300 mb-1">Địa chỉ</label>
            <input type="text" name="address" value="{{ old('address', $user->address ?? '') }}" class="users-input">
        </div>
    </div>
<div class="grid md:grid-cols-3 gap-4">
        <div>
            <label class="block text-sm text-slate-300 mb-1">Vai trò</label>
            <select name="role" class="users-select" required id="roleField">
                @foreach ($availableRoles as $key=>$label)
                    <option value="{{ $key }}" {{ old('role', $user->role ?? ($adminOnly ? 'staff' : 'customer')) === $key ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-sm text-slate-300 mb-1">Trạng thái</label>
            <select name="status" class="users-select" required>
                <option value="active" {{ old('status', $user->status ?? 'active') === 'active' ? 'selected' : '' }}>Hoạt động</option>
                <option value="blocked" {{ old('status', $user->status ?? 'active') === 'blocked' ? 'selected' : '' }}>Bị khóa</option>
            </select>
        </div>
        <div>
            <label for="user-password" class="block text-sm text-slate-300 mb-1">Mật khẩu {{ $isEdit ? '(để trống nếu giữ nguyên)' : '' }}</label>
            <div class="users-password-field">
                <input id="user-password" type="password" name="password" class="users-input" autocomplete="new-password" {{ $isEdit ? '' : 'required' }}>
                <button type="button" class="users-password-toggle" data-password-toggle="user-password" aria-controls="user-password" aria-label="Hiện mật khẩu" aria-pressed="false" title="Hiện mật khẩu">@include('admin.partials.icon',['name'=>'eye','size'=>18])</button>
            </div>
            <label for="user-password-confirmation" class="block text-sm text-slate-300 mb-1 mt-3">Nhập lại mật khẩu</label>
            <div class="users-password-field">
                <input id="user-password-confirmation" type="password" name="password_confirmation" class="users-input" autocomplete="new-password" {{ $isEdit ? '' : 'required' }}>
                <button type="button" class="users-password-toggle" data-password-toggle="user-password-confirmation" aria-controls="user-password-confirmation" aria-label="Hiện mật khẩu nhập lại" aria-pressed="false" title="Hiện mật khẩu nhập lại">@include('admin.partials.icon',['name'=>'eye','size'=>18])</button>
            </div>
        </div>
    </div>
    <div id="cinemaWrapper">
        <label class="block text-sm text-slate-300 mb-1">Rạp phụ trách (Basic/Manager admin)</label>
        <select name="cinema_id" class="users-select" id="userCinemaField">
            <option value="">— Chọn rạp —</option>
            @foreach($cinemas as $cinema)
                <option value="{{ $cinema->id }}" {{ (string)old('cinema_id', $user->cinema_id ?? '') === (string)$cinema->id ? 'selected' : '' }} @disabled($cinema->status !== 'active')>
                    {{ $cinema->name }}{{ $cinema->status !== 'active' ? ' · Ngừng hoạt động' : '' }}
                </option>
            @endforeach
        </select>
    </div>
</div>
@if(request('from') === 'permissions' || request()->boolean('admin_only'))
    <input type="hidden" name="return_to" value="permissions">
@endif

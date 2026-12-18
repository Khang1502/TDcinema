<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use App\Support\BankTransferQr;
use App\Support\VietQrBankDirectory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PaymentMethodController extends Controller
{
    public function index()
    {
        return view('admin.payment-methods.index', ['methods'=>PaymentMethod::orderBy('sort_order')->orderBy('id')->get()]);
    }

    public function create()
    {
        return view('admin.payment-methods.create', [
            'nextOrder' => (int) PaymentMethod::max('sort_order') + 10,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[a-z][a-z0-9_]{2,39}$/', Rule::unique('payment_methods', 'code')],
            'name' => ['required', 'string', 'max:100', new \App\Rules\StartsWithLetterOrNumber()],
            'description' => ['nullable', 'string', 'max:500'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'badge' => ['nullable', 'string', 'max:40'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:9999'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ]);

        $logo = $data['logo'] ?? null;
        unset($data['logo']);
        $data['is_online'] = true;
        $data['is_enabled'] = false;
        if ($logo) $data['logo_path'] = $logo->store('payment-methods', 'public');

        PaymentMethod::create($data);

        return redirect()->route('admin.payment-methods.index')->with('success', 'Đã thêm phương thức '.$data['name'].' ở trạng thái tạm dừng.');
    }

    public function edit(PaymentMethod $paymentMethod)
    {
        $this->authorizeBankSettings($paymentMethod);
        return view('admin.payment-methods.edit', ['method'=>$paymentMethod]);
    }

    public function updateCounterTransfer(Request $request)
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = $request->validate([
            'bank_bin' => ['required', 'digits:6', Rule::in(array_keys(VietQrBankDirectory::all()))],
            'bank_account' => ['required', 'regex:/^[A-Za-z0-9]{6,19}$/'],
            'bank_account_name' => ['required', 'string', 'max:50', new \App\Rules\StartsWithLetterOrNumber()],
            'is_enabled' => ['required', 'boolean'],
            'sale_token' => ['required', 'uuid'],
        ], ['bank_bin.in' => 'Chọn ngân hàng có trong danh sách VietQR.']);

        $method = PaymentMethod::where('code', 'bank_transfer')->firstOrFail();
        $method->update(collect($data)->only(['bank_bin', 'bank_account', 'bank_account_name', 'is_enabled'])->all());

        return response()->json([
            'enabled' => $method->transferReady(),
            'bank_bin' => $method->bank_bin,
            'bank_account' => $method->bank_account,
            'bank_account_name' => $method->bank_account_name,
            'qr_template' => $method->transferReady() ? BankTransferQr::imageUrl($method, 1, $data['sale_token']) : null,
            'message' => 'Đã lưu thông tin chuyển khoản tại quầy.',
        ]);
    }

    public function update(Request $request, PaymentMethod $paymentMethod)
    {
        $this->authorizeBankSettings($paymentMethod);
        $data = $request->validate([
            'name'=>['required', 'string', 'max:100', new \App\Rules\StartsWithLetterOrNumber()],
            'description'=>['nullable', 'string', 'max:500'],
            'instructions'=>['nullable', 'string', 'max:2000'],
            'badge'=>['nullable', 'string', 'max:40'],
            'sort_order'=>['required', 'integer', 'min:0', 'max:9999'],
            'is_enabled'=>['required', 'boolean'],
            'logo'=>['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            ...($paymentMethod->code === 'bank_transfer' ? [
                'bank_bin' => [Rule::requiredIf($request->boolean('is_enabled')), 'nullable', 'digits:6', Rule::in(array_keys(VietQrBankDirectory::all()))],
                'bank_account' => [Rule::requiredIf($request->boolean('is_enabled')), 'nullable', 'regex:/^[A-Za-z0-9]{6,19}$/'],
                'bank_account_name' => [Rule::requiredIf($request->boolean('is_enabled')), 'nullable', 'string', 'max:50', new \App\Rules\StartsWithLetterOrNumber()],
            ] : []),
        ], ['bank_bin.in' => 'Chọn ngân hàng có trong danh sách VietQR.']);
        $logo = $data['logo'] ?? null;
        unset($data['logo']);
        if ($logo) $data['logo_path'] = $logo->store('payment-methods', 'public');
        $previousLogo = $paymentMethod->logo_path;
        $paymentMethod->update($data);
        if ($logo && $previousLogo) Storage::disk('public')->delete($previousLogo);

        return redirect()->route('admin.payment-methods.index')->with('success', 'Đã cập nhật phương thức '.$paymentMethod->name.'.');
    }

    public function visibility(Request $request, PaymentMethod $paymentMethod)
    {
        $this->authorizeBankSettings($paymentMethod);
        $data = $request->validate(['is_enabled'=>['required', 'boolean']]);
        if ($paymentMethod->code === 'bank_transfer' && $data['is_enabled'] && ! $paymentMethod->transferReadyForConfiguration()) {
            throw ValidationException::withMessages(['bank_account' => 'Hãy cấu hình ngân hàng, số tài khoản và tên chủ tài khoản trước khi bật chuyển khoản.']);
        }
        $paymentMethod->update($data);

        return redirect()->route('admin.payment-methods.index')->with('success', ($paymentMethod->is_enabled ? 'Đã bật ' : 'Đã tạm dừng ').$paymentMethod->name.'.');
    }

    private function authorizeBankSettings(PaymentMethod $method): void
    {
        if ($method->code === 'bank_transfer') {
            abort_unless(request()->user()->role === 'admin', 403);
        }
    }
}

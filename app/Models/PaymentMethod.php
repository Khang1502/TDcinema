<?php

namespace App\Models;

use App\Support\VietQrBankDirectory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class PaymentMethod extends Model
{
    public const DEFAULTS = [
        'onepay' => ['name'=>'OnePay', 'description'=>'Thẻ Visa, MasterCard, JCB, ATM và QR ngân hàng.', 'is_online'=>true, 'is_enabled'=>true],
        'shopeepay' => ['name'=>'ShopeePay', 'description'=>'Thanh toán bằng ví điện tử ShopeePay.', 'is_online'=>true, 'is_enabled'=>true],
        'momo' => ['name'=>'MoMo', 'description'=>'Thanh toán bằng ví điện tử MoMo.', 'is_online'=>true, 'is_enabled'=>true],
        'zalopay' => ['name'=>'ZaloPay', 'description'=>'Thanh toán bằng ví điện tử ZaloPay.', 'is_online'=>true, 'is_enabled'=>true],
        'payoo' => ['name'=>'Payoo', 'description'=>'Thanh toán qua thẻ và QR ngân hàng.', 'is_online'=>true, 'is_enabled'=>true],
        'fundiin' => ['name'=>'Fundiin', 'description'=>'Lựa chọn trả sau Fundiin.', 'is_online'=>true, 'is_enabled'=>true],
        'vnpay' => ['name'=>'VNPay', 'description'=>'Thanh toán qua VNPay và QR ngân hàng.', 'is_online'=>true, 'is_enabled'=>false],
        'cash' => ['name'=>'Tiền mặt', 'description'=>'Thanh toán khi nhân viên tạo vé tại quầy.', 'is_online'=>false, 'is_enabled'=>true],
        'bank_transfer' => ['name'=>'Chuyển khoản', 'description'=>'Quét VietQR tại quầy và chuyển đúng số tiền cần thanh toán.', 'is_online'=>false, 'is_enabled'=>false],
    ];

    protected $fillable = ['code', 'name', 'description', 'instructions', 'badge', 'sort_order', 'is_online', 'is_enabled', 'logo_path',
        'bank_bin', 'bank_account', 'bank_account_name'];

    private const DEFAULT_LOGOS = [
        'onepay' => 'onepay.svg', 'shopeepay' => 'shopeepay.svg',
        'momo' => 'momo.svg', 'zalopay' => 'zalopay.png',
        'payoo' => 'payoo.svg', 'fundiin' => 'fundiin.png',
        'vnpay' => 'vnpay.svg', 'cash' => 'cash.svg',
    ];

    protected function casts(): array
    {
        return ['is_online'=>'boolean', 'is_enabled'=>'boolean', 'sort_order'=>'integer'];
    }

    public function scopeAvailableOnline(Builder $query): Builder
    {
        if (! static::demoAvailable() && ! static::realVnpayAvailable()) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('is_online', true)->where('is_enabled', true);
        if (! static::demoAvailable()) {
            $query->where('code', 'vnpay');
        }

        return $query
            ->orderBy('sort_order')->orderBy('id');
    }

    public static function demoAvailable(): bool
    {
        return app()->environment(['local', 'testing']) && (bool) config('payments.demo_enabled');
    }

    public static function realVnpayAvailable(): bool
    {
        $merchant = (string) config('payments.vnpay.merchant_code');
        $secret = (string) config('payments.vnpay.hash_secret');
        $paymentUrl = (string) config('payments.vnpay.payment_url');
        $appUrl = (string) config('app.url');
        $paymentHost = strtolower((string) parse_url($paymentUrl, PHP_URL_HOST));
        $sandboxHost = $paymentHost === 'sandbox.vnpayment.vn'
            || str_ends_with($paymentHost, '.sandbox.vnpayment.vn');

        return (bool) config('payments.vnpay.checkout_enabled', false)
            && (bool) preg_match('/\A[A-Za-z0-9]{8}\z/', $merchant)
            && trim($secret) !== ''
            && filter_var($paymentUrl, FILTER_VALIDATE_URL)
            && strtolower((string) parse_url($paymentUrl, PHP_URL_SCHEME)) === 'https'
            && ! (! in_array(config('app.env'), ['local', 'testing', 'staging'], true) && $sandboxHost)
            && filter_var($appUrl, FILTER_VALIDATE_URL)
            && strtolower((string) parse_url($appUrl, PHP_URL_SCHEME)) === 'https';
    }

    public static function labels(): array
    {
        return static::orderBy('sort_order')->orderBy('id')->pluck('name', 'code')->all()
            + ['complimentary' => 'Đơn 0 đ (ưu đãi)'];
    }

    public static function onlineCodes(): array
    {
        return static::availableOnline()->pluck('code')->all();
    }

    public static function onlineEnabled(string $code): bool
    {
        return static::availableOnline()->where('code', $code)->exists();
    }

    public function isDemo(): bool
    {
        return $this->is_online && ! ($this->code === 'vnpay' && static::realVnpayAvailable());
    }

    public function transferReady(): bool
    {
        return $this->is_enabled && $this->transferReadyForConfiguration();
    }

    public function transferReadyForConfiguration(): bool
    {
        return $this->code === 'bank_transfer'
            && preg_match('/^[0-9]{6}$/', (string) $this->bank_bin)
            && VietQrBankDirectory::supports($this->bank_bin)
            && preg_match('/^[A-Za-z0-9]{6,19}$/', (string) $this->bank_account)
            && trim((string) $this->bank_account_name) !== '';
    }

    public function monogram(): string
    {
        return ['onepay'=>'1P', 'shopeepay'=>'SP', 'momo'=>'M', 'zalopay'=>'ZP', 'payoo'=>'PO', 'fundiin'=>'F', 'vnpay'=>'VNP', 'cash'=>'TM', 'bank_transfer'=>'CK'][$this->code]
            ?? mb_strtoupper(mb_substr(trim($this->name), 0, 2));
    }

    public function logoUrl(): ?string
    {
        if ($this->logo_path) {
            return Storage::disk('public')->url($this->logo_path);
        }

        $filename = self::DEFAULT_LOGOS[$this->code] ?? null;

        return $filename ? asset('assets/images/payment-methods/'.$filename) : null;
    }
}

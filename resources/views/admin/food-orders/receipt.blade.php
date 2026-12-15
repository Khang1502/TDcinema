<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Phiếu nhận bắp nước {{ $foodOrder->receiptCode() }} · TD Cinema</title>
    <style>
        :root{font-family:Arial,Helvetica,sans-serif;color:#16243a;background:#eef2f7;font-size:14px}
        *{box-sizing:border-box}
        body{margin:0;padding:24px 12px}
        .receipt{width:min(100%,410px);margin:0 auto;padding:26px 24px;background:#fff;border:1px solid #dbe3ee;border-radius:16px;box-shadow:0 16px 42px #192a4730}
        .brand{margin:0;color:#ee553e;font-size:13px;font-weight:800;letter-spacing:.14em;text-align:center}
        h1{margin:10px 0 5px;font-size:23px;line-height:1.25;text-align:center}
        .subhead{margin:0;color:#51647c;line-height:1.5;text-align:center}
        .status{display:block;width:max-content;max-width:100%;margin:17px auto;padding:7px 12px;border-radius:100px;background:#e8f7ed;color:#14643b;font-size:12px;font-weight:700;text-align:center}
        .pickup{margin:18px 0;padding:18px 12px;border:2px solid #ee553e;border-radius:14px;text-align:center;break-inside:avoid}
        .pickup p{margin:0;color:#ad3e2d;font-size:11px;font-weight:800;letter-spacing:.12em}
        .pickup img{display:block;width:224px;height:224px;max-width:100%;margin:12px auto;background:#fff}
        .pickup strong{display:block;font-size:22px;letter-spacing:.06em;overflow-wrap:anywhere}
        .pickup small{display:block;margin-top:9px;color:#51647c;line-height:1.5}
        .section{margin-top:20px;padding-top:17px;border-top:1px dashed #a8b8ca}
        h2{margin:0 0 12px;font-size:13px;text-transform:uppercase;letter-spacing:.08em}
        .items{margin:0;padding:0;list-style:none}
        .items li{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:4px 12px;padding:10px 0;border-bottom:1px solid #e6ecf3;break-inside:avoid}
        .items li:last-child{border-bottom:0}
        .items strong{overflow-wrap:anywhere}
        .items small{grid-column:1;color:#51647c}
        .items b{grid-column:2;grid-row:1 / span 2;align-self:center;white-space:nowrap}
        dl{display:grid;gap:9px;margin:0}
        dl div{display:flex;justify-content:space-between;gap:12px}
        dt{color:#51647c}
        dd{margin:0;font-weight:700;text-align:right;overflow-wrap:anywhere}
        .total{margin-top:12px;padding-top:12px;border-top:2px solid #16243a;font-size:18px}
        .total dt{color:#16243a;font-weight:800}
        .footer{margin:22px 0 0;color:#51647c;font-size:12px;line-height:1.5;text-align:center}
        .actions{display:flex;gap:10px;width:min(100%,410px);margin:14px auto 0}
        .actions a,.actions button{display:flex;align-items:center;justify-content:center;flex:1;min-height:44px;padding:9px 12px;border:1px solid #bfccdb;border-radius:9px;background:#fff;color:#16243a;font:700 13px Arial,sans-serif;text-align:center;text-decoration:none;cursor:pointer}
        .actions button{border-color:#ee553e;background:#ee553e;color:#fff}
        .actions :is(a,button):focus-visible{outline:3px solid #2678c8;outline-offset:2px}
        @page{size:80mm 297mm;margin:4mm}
        @media print{
            :root{background:#fff;color:#000;font-size:12px}
            body{padding:0}
            .receipt{width:72mm;margin:0;padding:0;border:0;border-radius:0;box-shadow:none}
            .actions{display:none!important}
            .pickup{border-color:#000}
            .pickup p,.brand{color:#000}
            .status{border:1px solid #000;background:#fff;color:#000}
            .items li,.section{break-inside:avoid}
        }
    </style>
</head>
<body>
@php
    $formatMoney = static function (int $cents): string {
        $whole = number_format(intdiv($cents, 100), 0, ',', '.');
        $fraction = $cents % 100;
        return $whole.($fraction ? ','.rtrim(str_pad((string) $fraction, 2, '0', STR_PAD_LEFT), '0') : '').' đ';
    };
    $paidCents = \App\Support\MoneyAmount::toCents((string) $foodOrder->paidPayment->amount);
    $cashCents = $foodOrder->order?->cash_received === null ? null : \App\Support\MoneyAmount::toCents((string) $foodOrder->order->cash_received);
    $changeCents = $foodOrder->order?->cash_change === null ? null : \App\Support\MoneyAmount::toCents((string) $foodOrder->order->cash_change);
@endphp
    <main class="receipt">
        <p class="brand">TD CINEMA</p>
        <h1>Phiếu nhận bắp nước</h1>
        <p class="subhead">{{ $foodOrder->order?->cinema?->name ?? 'Rạp TD Cinema' }}<br>{{ $foodOrder->created_at?->format('H:i · d/m/Y') }}</p>
        <span class="status">{{ $foodOrder->fulfilled_at ? 'Đã nhận đủ' : 'Chờ nhận bắp nước' }}</span>

        <section class="pickup" aria-label="Mã nhận bắp nước">
            <p>MÃ NHẬN BẮP NƯỚC</p>
            <img src="{{ $pickupQrUrl }}" alt="QR nhận bắp nước {{ $foodOrder->receiptCode() }}" width="224" height="224">
            <strong>{{ $foodOrder->receiptCode() }}</strong>
            <small>Đưa mã này cho nhân viên quầy bắp nước khi nhận đồ.</small>
        </section>

        <section class="section" aria-labelledby="receipt-items-title">
            <h2 id="receipt-items-title">Sản phẩm</h2>
            <ul class="items">
                @foreach($foodOrder->items as $item)
                    @php $unitCents = \App\Support\MoneyAmount::toCents((string) $item->price); @endphp
                    <li>
                        <strong>{{ $item->product_name }}</strong>
                        <small>{{ $item->quantity }} × {{ $formatMoney($unitCents) }} · Đã giao {{ $item->fulfilled_quantity }}/{{ $item->quantity }}</small>
                        <b>{{ $formatMoney($unitCents * (int) $item->quantity) }}</b>
                    </li>
                @endforeach
            </ul>
        </section>

        <section class="section" aria-labelledby="receipt-payment-title">
            <h2 id="receipt-payment-title">Thanh toán</h2>
            <dl>
                <div><dt>Tạm tính</dt><dd>{{ $formatMoney($subtotalCents) }}</dd></div>
                @if($invoice && \App\Support\MoneyAmount::toCents((string) ($invoice->membership_discount ?? 0)) > 0)
                    <div><dt>Ưu đãi thành viên</dt><dd>−{{ $formatMoney(\App\Support\MoneyAmount::toCents((string) $invoice->membership_discount)) }}</dd></div>
                @endif
                @if($invoice && (int) $invoice->promotion_discount_amount > 0)
                    <div><dt>Mã {{ $invoice->promotion?->code ?? 'khuyến mãi' }}</dt><dd>−{{ $formatMoney((int) $invoice->promotion_discount_amount * 100) }}</dd></div>
                @endif
                <div class="total"><dt>Đã thanh toán</dt><dd>{{ $formatMoney($paidCents) }}</dd></div>
                <div><dt>Phương thức</dt><dd>{{ $paymentLabel }}</dd></div>
                @if($cashCents !== null)
                    <div><dt>Tiền khách đưa</dt><dd>{{ $formatMoney($cashCents) }}</dd></div>
                    <div><dt>Tiền thối</dt><dd>{{ $formatMoney($changeCents ?? 0) }}</dd></div>
                @endif
            </dl>
        </section>
        <p class="footer">{{ $foodOrder->user?->name ?? 'Khách vãng lai' }} · Nhân viên: {{ $foodOrder->seller?->name ?? '—' }}<br>Cảm ơn quý khách đã chọn TD Cinema.</p>
    </main>
    <div class="actions">
        <a href="{{ route('admin.food-orders.show', $foodOrder) }}">Quay về chi tiết</a>
        <button type="button" data-receipt-print onclick="window.print()">In phiếu</button>
    </div>
</body>
</html>

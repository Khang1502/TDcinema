<?php

return [
    // Demo checkout never issues tickets in production.
    'demo_enabled' => in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)
        && env('PAYMENT_DEMO_ENABLED', false),
    // VNPay remains unavailable in checkout until merchant sandbox and reconciliation pass.
    'vnpay' => [
        'checkout_enabled' => (bool) env('VNPAY_CHECKOUT_ENABLED', false),
        'merchant_code' => env('VNPAY_TMN_CODE'),
        'hash_secret' => env('VNPAY_HASH_SECRET'),
        'payment_url' => env('VNPAY_PAYMENT_URL', 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html'),
        'query_url' => env('VNPAY_QUERY_URL', 'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction'),
        'query_ip' => env('VNPAY_QUERY_IP'),
        'reconcile_enabled' => (bool) env('VNPAY_RECONCILE_ENABLED', false),
    ],
];

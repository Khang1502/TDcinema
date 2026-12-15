<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\PaymentAttempt;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VnPayReturnController extends Controller
{
    /** Provider browser redirects are informational; only the verified IPN finalizes an order. */
    public function __invoke(Request $request): View
    {
        $reference = $request->query('vnp_TxnRef');
        abort_unless(is_string($reference) && preg_match('/\A[A-Za-z0-9]{1,32}\z/', $reference), 404);

        $attempt = PaymentAttempt::with(['showtime.movie', 'order'])
            ->where('reference', $reference)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        return view('frontend.booking.vnpay-return', compact('attempt'));
    }
}

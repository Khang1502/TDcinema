<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\CustomerRegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request, CustomerRegistrationService $registration): RedirectResponse
    {
        $data = $request->validateWithBag('registration', $registration->rules(), $registration->messages());
        $user = $registration->create($data);

        Auth::login($user);

        return redirect(route('home'))->with('success', 'Đăng ký tài khoản thành công. Chào mừng bạn đến với TD Cinema.');
    }
}

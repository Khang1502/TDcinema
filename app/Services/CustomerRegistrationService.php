<?php

namespace App\Services;

use App\Models\MembershipLevel;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;

class CustomerRegistrationService
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', new \App\Rules\StartsWithLetterOrNumber()],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:150', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]+$/', 'unique:users,phone'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ];
    }

    public function messages(): array
    {
        return ['phone.unique' => 'Số điện thoại này đã được đăng ký. Vui lòng sử dụng số khác.'];
    }

    public function create(array $data): User
    {
        $defaultMembershipId = MembershipLevel::active()->where('min_points', 0)->value('id');
        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => 'customer',
            'status' => 'active',
            'membership_level_id' => $defaultMembershipId,
            'is_active' => true,
            'phone' => $data['phone'] ?? null,
        ]);

        event(new Registered($user));

        return $user;
    }
}

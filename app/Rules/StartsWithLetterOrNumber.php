<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class StartsWithLetterOrNumber implements ValidationRule
{
    public function __construct(private readonly bool $commaSeparated = false)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $parts = $this->commaSeparated ? explode(',', $value) : [$value];
        foreach ($parts as $index => $part) {
            if (! preg_match('/\A[\p{L}\p{N}]/u', $index === 0 ? $part : ltrim($part))) {
                $fail('Mỗi tên phải bắt đầu bằng chữ hoặc số, không dùng khoảng trắng hay ký tự đặc biệt ở đầu.');

                return;
            }
        }
    }
}

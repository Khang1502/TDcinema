<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MembershipSetting extends Model
{
    protected $fillable = ['name', 'title', 'subtitle', 'earn_unit', 'is_enabled', 'terms',
        'point_lifecycle_enabled', 'pending_days', 'validity_days', 'point_lifecycle_activated_at',
        'redemption_enabled', 'redeem_value_vnd'];

    protected $attributes = ['name' => 'TD Stars', 'title' => 'Mỗi lần xem phim, thêm một đặc quyền.', 'earn_unit' => 1000, 'is_enabled' => true,
        'redemption_enabled' => true, 'redeem_value_vnd' => 100];

    protected function casts(): array
    {
        return ['earn_unit' => 'integer', 'is_enabled' => 'boolean', 'redemption_enabled' => 'boolean',
            'redeem_value_vnd' => 'integer',
            'point_lifecycle_enabled' => 'boolean', 'pending_days' => 'integer',
            'validity_days' => 'integer', 'point_lifecycle_activated_at' => 'datetime'];
    }

    public static function current(): self
    {
        return static::find(1) ?? new static;
    }
}

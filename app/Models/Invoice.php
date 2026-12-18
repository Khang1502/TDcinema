<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Invoice extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'user_id',
        'ticket_id',
        'promotion_id',
        'total_amount',
        'invoice_code',
        'membership_level_name', 'membership_discount', 'promotion_discount_amount', 'promotion_stacked',
        'points_earned', 'tier_points_earned', 'membership_earn_unit',
        'points_redeemed', 'redemption_discount_amount',
    ];

    protected $casts = ['promotion_stacked' => 'boolean'];

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function promotion()
    {
        return $this->belongsTo(Promotion::class);
    }
}

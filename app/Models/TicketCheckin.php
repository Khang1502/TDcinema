<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketCheckin extends Model
{
    protected $fillable = ['ticket_id', 'order_id', 'checked_in_by', 'selection_type', 'checked_in_at'];

    protected $casts = ['checked_in_at' => 'datetime'];

    public function actor()
    {
        return $this->belongsTo(User::class, 'checked_in_by')->withTrashed();
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}

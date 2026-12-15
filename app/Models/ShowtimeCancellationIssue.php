<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShowtimeCancellationIssue extends Model
{
    protected $fillable = ['showtime_id', 'ticket_id', 'kind', 'status', 'detail',
        'resolved_at', 'resolved_by', 'resolution_reference', 'resolution_note'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function showtime() { return $this->belongsTo(Showtime::class); }
    public function ticket() { return $this->belongsTo(Ticket::class); }
    public function resolver() { return $this->belongsTo(User::class, 'resolved_by')->withTrashed(); }
}

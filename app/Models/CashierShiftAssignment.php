<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CashierShiftAssignment extends Model
{
    protected $fillable = ['cinema_id', 'staff_id', 'assigned_by', 'shift_date', 'start_time', 'end_time'];

    protected function casts(): array
    {
        return ['shift_date' => 'date'];
    }

    public function cinema()
    {
        return $this->belongsTo(Cinema::class);
    }

    public function staff()
    {
        return $this->belongsTo(User::class, 'staff_id')->withTrashed();
    }

    public function assigner()
    {
        return $this->belongsTo(User::class, 'assigned_by')->withTrashed();
    }

    public function cashierShifts()
    {
        return $this->hasMany(CashierShift::class, 'shift_assignment_id');
    }
}

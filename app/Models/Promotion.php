<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use App\Support\ImageAsset;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Promotion extends Model
{
    use HasFactory;

    protected $attributes = ['stack_with_membership' => false, 'priority' => 0];

    protected $fillable = [
        'name',
        'code',
        'type',
        'value',
        'start_date',
        'end_date',
        'usage_limit',
        'status',
        'thumbnail',
        'show_on_home',
        'sort_order',
        'is_member_gift', 'min_member_points', 'description',
        'minimum_order_amount', 'maximum_discount_amount', 'cinema_id',
        'budget_limit_amount', 'budget_spent_amount',
        'stack_with_membership', 'priority',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'value' => 'integer',
        'usage_limit' => 'integer',
        'show_on_home' => 'boolean',
        'sort_order' => 'integer',
        'is_member_gift' => 'boolean', 'min_member_points' => 'integer',
        'minimum_order_amount' => 'integer', 'maximum_discount_amount' => 'integer', 'cinema_id' => 'integer',
        'budget_limit_amount' => 'integer', 'budget_spent_amount' => 'integer',
        'stack_with_membership' => 'boolean', 'priority' => 'integer',
    ];

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('status', 'active')
            ->whereDate('start_date', '<=', today())->whereDate('end_date', '>=', today())
            ->where(fn (Builder $query) => $query->whereNull('usage_limit')->orWhere('usage_limit', '>', 0))
            ->when(Schema::hasColumns('promotions', ['budget_limit_amount', 'budget_spent_amount']),
                fn (Builder $query) => $query->where(fn (Builder $budget) => $budget->whereNull('budget_limit_amount')
                    ->orWhereColumn('budget_spent_amount', '<', 'budget_limit_amount')));
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('status', 'active')->whereDate('start_date', '>', today())
            ->where(fn (Builder $query) => $query->whereNull('usage_limit')->orWhere('usage_limit', '>', 0))
            ->when(Schema::hasColumns('promotions', ['budget_limit_amount', 'budget_spent_amount']),
                fn (Builder $query) => $query->where(fn (Builder $budget) => $budget->whereNull('budget_limit_amount')
                    ->orWhereColumn('budget_spent_amount', '<', 'budget_limit_amount')));
    }

    public function scopeEligibleFor(Builder $query, ?User $user): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('is_member_gift', false)
            ->when($user && $user->role === 'customer', fn (Builder $q) => $q->orWhere('min_member_points', '<=', $user->tierScore())));
    }

    public function discountFor(float $total): int
    {
        $total = max(0, $total);
        if ($total < ($this->minimum_order_amount ?? 0)) return 0;
        return $this->discountOnAmount($total);
    }

    public function discountForOrder(float $total, int $memberDiscount = 0): int
    {
        if ($total < ($this->minimum_order_amount ?? 0)) return 0;
        return $this->discountOnAmount(max(0, $total - ($this->stack_with_membership ? $memberDiscount : 0)));
    }

    private function discountOnAmount(float $amount): int
    {
        $discount = $this->type === 'percent' ? $amount * min(100, max(0, $this->value)) / 100 : max(0, $this->value);
        if ($this->maximum_discount_amount !== null) $discount = min($discount, $this->maximum_discount_amount);
        return (int) round(min($amount, $discount));
    }

    public function appliesTo(float $total, ?int $cinemaId, int $memberDiscount = 0): bool
    {
        return $total >= ($this->minimum_order_amount ?? 0)
            && $this->discountForOrder($total, $memberDiscount) > 0
            && ($this->cinema_id === null || $this->cinema_id === $cinemaId)
            && ($this->budget_limit_amount === null
                || $this->budget_spent_amount + $this->discountForOrder($total, $memberDiscount) <= $this->budget_limit_amount);
    }

    public function getDiscountLabelAttribute(): string
    {
        return $this->type === 'percent' ? $this->value.'%' : number_format($this->value, 0, ',', '.').' đ';
    }

    public function getDisplayStatusAttribute(): string
    {
        if ($this->status !== 'active' || $this->end_date->lt(today())) return 'expired';
        if ($this->usage_limit !== null && $this->usage_limit <= 0) return 'exhausted';
        if ($this->budget_limit_amount !== null && $this->budget_spent_amount >= $this->budget_limit_amount) return 'exhausted';

        return $this->start_date->gt(today()) ? 'upcoming' : 'active';
    }

    public function imageUrl(): ?string
    {
        return ImageAsset::exists($this->thumbnail) ? ImageAsset::url($this->thumbnail) : null;
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    public function cinema(): BelongsTo
    {
        return $this->belongsTo(Cinema::class);
    }
}

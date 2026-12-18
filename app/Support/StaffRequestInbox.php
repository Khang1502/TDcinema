<?php

namespace App\Support;

use App\Models\RefundRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;

class StaffRequestInbox
{
    public function canView(User $user): bool
    {
        return in_array($user->role, ['admin', 'manager'], true)
            && ($user->role === 'admin' || $user->cinema_id !== null)
            && ($user->hasAdminPermission('tickets.manage') || $user->hasAdminPermission('food-sales.manage'));
    }

    public function summary(User $user): array
    {
        if (! $this->canView($user) || ! Schema::hasTable('refund_requests')) {
            return ['count' => 0, 'items' => collect()];
        }

        $query = $this->query($user);

        return [
            'count' => (clone $query)->count(),
            'items' => $query->with(['requester', 'cinema'])->latest('id')->limit(5)->get(),
        ];
    }

    public function page(User $user): LengthAwarePaginator
    {
        abort_unless($this->canView($user), 403);
        if (! Schema::hasTable('refund_requests')) {
            return new LengthAwarePaginator([], 0, 20);
        }

        return $this->query($user)->with(['requester', 'cinema'])
            ->latest('id')->paginate(20);
    }

    public function url(RefundRequest $request): string
    {
        return $request->food_order_id
            ? route('admin.food-orders.show', $request->food_order_id)
            : route('admin.tickets.show', $request->ticket_id);
    }

    private function query(User $user): Builder
    {
        $tickets = $user->hasAdminPermission('tickets.manage');
        $food = $user->hasAdminPermission('food-sales.manage');

        return RefundRequest::query()
            ->whereIn('status', ['pending', 'approved'])
            ->whereHas('requester', fn (Builder $query) => $query->withTrashed()
                ->whereIn('role', ['staff', 'manager', 'admin']))
            ->when($user->role === 'manager', fn (Builder $query) => $query->where('cinema_id', $user->cinema_id))
            ->where(function (Builder $query) use ($tickets, $food) {
                if ($tickets) $query->orWhere(fn (Builder $type) => $type->whereNotNull('ticket_id')->whereNull('food_order_id'));
                if ($food) $query->orWhere(fn (Builder $type) => $type->whereNotNull('food_order_id')->whereNull('ticket_id'));
            });
    }
}

<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user) {
            // Refresh role and status as well: a session may outlive an admin change.
            $current = User::withTrashed()->find($user->getKey());
            if ($current && $current->status === 'active' && (bool) $current->is_active && ! $current->trashed()) {
                $user->setRawAttributes($current->getAttributes(), true);
                $user->unsetRelations();
                return $next($request);
            }
        }

        if ($user) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort(Response::HTTP_FORBIDDEN, 'Tài khoản đã bị khóa hoặc ngừng hoạt động.');
        }

        return $next($request);
    }
}

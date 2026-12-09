<?php

namespace App\Http\Middleware;

use App\Events\UserOnlineStatusChanged;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class UpdateLastLoginMiddleware
{
    private const ACTIVE_THRESHOLD_MINUTES = 5;

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        if ($user instanceof User && $user->exists) {
            $lastActive = $user->last_active_at;
            $shouldUpdate = !$lastActive
                || $lastActive->diffInMinutes(now()) >= self::ACTIVE_THRESHOLD_MINUTES;

            if ($shouldUpdate) {
                $wasOnline = $lastActive && $lastActive->diffInMinutes(now()) < 15;
                $user->update(['last_active_at' => now()]);
                if ($wasOnline === false) {
                    try {
                        event(new UserOnlineStatusChanged(
                            $user->id,
                            $user->full_name,
                            $user->avatar_url,
                            true
                        ));
                    } catch (Throwable $e) {
                        Log::warning('UserOnlineStatusChanged broadcast failed', [
                            'user_id' => $user->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        return $next($request);
    }
}

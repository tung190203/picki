<?php

namespace App\Http\Middleware;

use App\Helpers\ResponseHelper;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Chặn refresh token (type=refresh) gọi các endpoint API thông thường và /api/admin.
 * Refresh token chỉ được phép dùng tại endpoint /api/auth/refresh-token.
 */
class RejectRefreshTokenMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/auth/refresh-token') || $request->is('api/refresh-token')) {
            return $next($request);
        }

        try {
            $token = JWTAuth::setRequest($request)->getToken();
            if (!$token) {
                return $next($request);
            }

            $payload = JWTAuth::setToken($token)->getPayload();
            if ($payload->get('type') === 'refresh') {
                return ResponseHelper::error(
                    'Refresh token không được phép dùng để truy cập API. Vui lòng dùng access token.',
                    401,
                    ['status_code' => 'REFRESH_TOKEN_NOT_ALLOWED']
                );
            }
        } catch (Throwable $e) {
            // Token malformed/expired/blacklisted will be handled by auth middleware when required
        }

        return $next($request);
    }
}

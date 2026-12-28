<?php

namespace App\Http\Middleware;

use App\Models\ApiIdempotencyKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Chống bấm trùng (Idempotency-Key):
 * Nếu client gửi header `Idempotency-Key` (tối đa 64 ký tự), server lưu kết quả
 * trong 24 giờ theo (user_id, idempotency_key) và trả lại đúng response cũ khi gửi trùng.
 */
class IdempotencyMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) ($request->header('Idempotency-Key') ?: $request->input('idempotency_key', '')));
        if ($key === '' || !Schema::hasTable('api_idempotency_keys')) {
            return $next($request);
        }

        $key = substr($key, 0, 64);
        $userId = (int) (Auth::id() ?? 0);

        $existing = ApiIdempotencyKey::where('user_id', $userId)
            ->where('idempotency_key', $key)
            ->where('method', $request->method())
            ->where('path', substr($request->path(), 0, 255))
            ->where('expires_at', '>', now())
            ->first();

        if ($existing) {
            return response($existing->response_body, $existing->status_code)
                ->header('Content-Type', 'application/json')
                ->header('X-Idempotent-Replay', 'true');
        }

        /** @var Response $response */
        $response = $next($request);

        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 500) {
            try {
                ApiIdempotencyKey::updateOrCreate(
                    ['user_id' => $userId, 'idempotency_key' => $key],
                    [
                        'method' => $request->method(),
                        'path' => substr($request->path(), 0, 255),
                        'status_code' => $status,
                        'response_body' => (string) $response->getContent(),
                        'expires_at' => now()->addHours(24),
                    ]
                );
            } catch (Throwable) {
                // Race condition: key was just inserted concurrently
            }
        }

        return $response;
    }
}

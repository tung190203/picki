<?php

namespace App\Http\Controllers;

use App\Events\SuperAdmin\UserRegistered;
use App\Helpers\ResponseHelper;
use App\Http\Resources\UserResource;
use App\Jobs\SendPushJob;
use App\Mail\ResetPasswordMail;
use App\Models\DeviceToken;
use App\Models\User;
use App\Models\UserBiometric;
use App\Models\UserSport;
use App\Models\UserSportScore;
use App\Notifications\VerifyEmailNotification;
use App\Services\BadgeService;
use App\Services\Club\ClubService;
use Exception;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Google_Client;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Throwable;
use Tymon\JWTAuth\Exceptions\JWTException;
use Tymon\JWTAuth\Facades\JWTAuth;

class AuthController extends Controller
{
    public function __construct(protected ClubService $clubService) {}

    public function login(Request $request)
    {
        $request->validate([
            'login' => 'required|string',
            'password' => 'nullable|string',
            'token' => 'sometimes|string',
            'platform' => 'sometimes|in:ios,android',
        ]);

        [$loginField, $identifier] = $this->normalizeLogin($request->login);
        $credentials = [$loginField => $identifier, 'password' => $request->password];
        $exits = User::where($loginField, $identifier)->first();
        if (!$exits) {
            return ResponseHelper::error('Người dùng không tồn tại', 404, [
                'status_code' => 'USER_NOT_FOUND',
            ]);
        }
        if ($exits->is_banned) {
            return ResponseHelper::error('Tài khoản của bạn đã bị khóa: ' . ($exits->ban_reason ?? 'Vui lòng liên hệ hỗ trợ'), 403, [
                'status_code' => 'USER_BANNED',
                'ban_reason' => $exits->ban_reason,
            ]);
        }
        if ($exits->is_merged) {
            return ResponseHelper::error('Tài khoản của bạn đã được gộp vào tài khoản khác', 403, [
                'status_code' => 'USER_MERGED',
                'merged_into_user_id' => $exits->merged_into_user_id,
            ]);
        }
        if (!$exits->email_verified_at) {
            $this->sendOtpNotification($exits, $loginField, $identifier);

            return ResponseHelper::error('Vui lòng xác minh email trước khi đăng nhập', 403, [
                'status_code' => 'OTP_PENDING',
            ]);
        }

        if (!$exits->password) {
            $this->sendOtpNotification($exits, $loginField, $identifier);

            return ResponseHelper::error('Bạn chưa hoàn tất đăng ký mật khẩu', 403, [
                'status_code' => 'PASSWORD_PENDING',
            ]);
        }

        try {
            if (!$token = JWTAuth::attempt($credentials)) {
                return ResponseHelper::error('Sai thông tin đăng nhập', 401, [
                    'status_code' => 'INVALID_CREDENTIALS',
                ]);
            }
        } catch (JWTException $e) {
            return ResponseHelper::error('Không thể tạo token', 500, [
                'status_code' => 'TOKEN_ERROR',
            ]);
        }

        $user = $exits;

        $accessToken = JWTAuth::claims(['type' => 'access'])->fromUser($user);
        $refreshToken = JWTAuth::claims(['type' => 'refresh', 'exp' => now()->addDays(30)->timestamp])->fromUser($user);
        $user->last_login = now();
        $user->last_active_at = now();
        $user->save();

        if ($request->token && $request->platform) {
            $this->handleDeviceLogin($user, $request->token, $request->platform);
        }

        return ResponseHelper::success($this->responseWithToken($accessToken, $refreshToken, $user), 'Đăng nhập thành công');
    }

    public function register(Request $request)
    {
        $request->validate(['login' => 'required|string']);

        [$loginField, $identifier] = $this->normalizeLogin($request->login);
        $existingUser = User::where($loginField, $identifier)->first();

        if ($existingUser) {
            if (!$existingUser->email_verified_at) {
                $this->sendOtpNotification($existingUser, $loginField, $identifier);

                return ResponseHelper::error('Vui lòng xác minh email trước khi đăng nhập', 403, [
                    'status_code' => 'OTP_PENDING',
                ]);
            }
            if (!$existingUser->password) {
                $this->sendOtpNotification($existingUser, $loginField, $identifier);

                return ResponseHelper::error('Bạn chưa hoàn tất đăng ký mật khẩu', 403, [
                    'status_code' => 'PASSWORD_PENDING',
                ]);
            }

            return ResponseHelper::error('Email hoặc số điện thoại đã được sử dụng.', 400, ['status_code' => 'REGISTERED']);
        }

        $user = User::create([
            $loginField => $identifier,
            'avatar_url' => null,
            'full_name' => 'PickiUser' . Str::random(5),
        ]);

        // Notify super admins about new user registration (must not block OTP)
        try {
            UserRegistered::dispatch($user);
        } catch (Throwable $e) {
            Log::warning("UserRegistered broadcast failed for user {$user->id}: " . $e->getMessage());
        }

        $this->sendOtpNotification($user, $loginField, $identifier);

        return ResponseHelper::success(['status_code' => 'OTP_PENDING'], 'Đăng ký thành công. Vui lòng xác minh tài khoản.');
    }

    public function verifyOtp(Request $request)
    {
        $request->validate(['login' => 'required|string', 'otp' => 'required|digits:6']);

        [$type, $identifier] = $this->normalizeLogin($request->login);
        $record = DB::table('verification_codes')->where('type', $type)->where('identifier', $identifier)->first();

        if (!$record) {
            return ResponseHelper::error('Không tìm thấy mã xác minh.', 404, ['status_code' => 'OTP_NOT_FOUND']);
        }
        if ($record->otp !== $request->otp) {
            return ResponseHelper::error('Mã OTP không đúng.', 400, ['status_code' => 'OTP_INVALID']);
        }
        if (now()->greaterThan($record->expires_at)) {
            return ResponseHelper::error('Mã OTP đã hết hạn.', 400, ['status_code' => 'OTP_EXPIRED']);
        }

        $user = User::where($type, $identifier)->first();
        if (!$user) {
            return ResponseHelper::error('Người dùng không tồn tại.', 404, ['status_code' => 'USER_NOT_FOUND']);
        }

        $user->email_verified_at = now();
        $user->save();
        DB::table('verification_codes')->where('type', $type)->where('identifier', $identifier)->delete();

        // Ghi nhớ đã xác minh OTP trong 10 phút để cho phép gọi /auth/fill-password (dùng 1 lần)
        Cache::put("otp_verified:fill_password:{$type}:{$identifier}", true, now()->addMinutes(10));

        $status = $user->password ? 'VERIFIED' : 'PASSWORD_PENDING';

        return ResponseHelper::success(['status_code' => $status], 'Xác minh thành công');
    }

    public function resendOtp(Request $request)
    {
        $request->validate(['login' => 'required|string']);
        [$type, $identifier] = $this->normalizeLogin($request->login);
        $user = User::where($type, $identifier)->first();

        if (!$user) {
            return ResponseHelper::error('Không tìm thấy người dùng.', 404, ['status_code' => 'USER_NOT_FOUND']);
        }

        $this->sendOtpNotification($user, $type, $identifier);

        return ResponseHelper::success(['status_code' => 'OTP_PENDING'], 'Mã OTP mới đã được gửi.');
    }

    public function fillPassword(Request $request)
    {
        $validated = $request->validate([
            'login' => 'required|string',
            'password' => 'required|min:6|confirmed',
            'full_name' => ['nullable', 'string', 'min:2', 'max:255', 'not_regex:/^picki([\s_-]*u?s*e*r*|\d+|$)/i'],
        ], [
            'full_name.not_regex' => 'Vui lòng nhập họ và tên thực tế của bạn (không sử dụng tên mặc định dạng PickiUser).',
        ]);
        [$type, $identifier] = $this->normalizeLogin($request->login);
        $user = User::where($type, $identifier)->first();

        if (!$user) {
            return ResponseHelper::error('Không tìm thấy người dùng.', 404, ['status_code' => 'USER_NOT_FOUND']);
        }
        if ($user->password) {
            return ResponseHelper::error('Người dùng đã có mật khẩu.', 400, ['status_code' => 'PASSWORD_EXISTS']);
        }

        $verifiedKey = "otp_verified:fill_password:{$type}:{$identifier}";
        if (!Cache::pull($verifiedKey)) {
            return ResponseHelper::error(
                'Vui lòng xác minh mã OTP trước khi tạo mật khẩu.',
                403,
                ['status_code' => 'OTP_VERIFICATION_REQUIRED']
            );
        }

        $user->password = $request->password;
        if (!empty($validated['full_name'])) {
            $user->full_name = trim($validated['full_name']);
        }
        $user->save();

        // Đảm bảo user đăng ký xong luôn có môn Pickleball (sport_id = 1) và điểm trình sàn 1.0
        try {
            $userSport = UserSport::firstOrCreate(
                ['user_id' => $user->id, 'sport_id' => 1],
                ['tier' => null]
            );

            $vnduprScore = UserSportScore::where('user_sport_id', $userSport->id)
                ->where('score_type', 'vndupr_score')
                ->first();

            if (!$vnduprScore) {
                UserSportScore::create([
                    'user_sport_id' => $userSport->id,
                    'score_type' => 'vndupr_score',
                    'score_value' => 1.0,
                ]);
            } elseif ($vnduprScore->score_value < 1.0) {
                $vnduprScore->update(['score_value' => 1.0]);
            }
        } catch (Throwable $e) {
            Log::error("fillPassword - Failed to ensure default score for user {$user->id}: " . $e->getMessage());
        }

        return ResponseHelper::success(['status_code' => 'COMPLETED'], 'Hoàn tất đăng ký');
    }

    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => 'required|email']);
        $email = mb_strtolower(trim($request->email));
        $user = User::where('email', $email)->first();

        if (!$user) {
            return ResponseHelper::error('Email không tồn tại', 404, ['status_code' => 'USER_NOT_FOUND']);
        }

        try {
            Mail::to($user->email)->send(new ResetPasswordMail($email));
        } catch (Throwable $e) {
            Log::error("forgotPassword - Failed to send reset OTP to {$email}: " . $e->getMessage());

            return ResponseHelper::error('Không thể gửi email đặt lại mật khẩu.', 500, ['status_code' => 'EMAIL_SEND_FAILED']);
        }

        return ResponseHelper::success(['status_code' => 'OTP_PENDING'], 'Đã gửi email đặt lại mật khẩu.');
    }

    public function verifyOtpPassword(Request $request)
    {
        $request->validate(['email' => 'required|email', 'otp' => 'required|digits:6']);
        $email = mb_strtolower(trim($request->email));
        $record = DB::table('verification_codes')->where('type', 'email')->where('identifier', $email)->first();

        if (!$record) {
            return ResponseHelper::error('Không tìm thấy mã xác minh.', 404, ['status_code' => 'OTP_NOT_FOUND']);
        }
        if ($record->otp !== $request->otp) {
            return ResponseHelper::error('Mã OTP không đúng.', 400, ['status_code' => 'OTP_INVALID']);
        }
        if (now()->greaterThan($record->expires_at)) {
            return ResponseHelper::error('Mã OTP đã hết hạn.', 400, ['status_code' => 'OTP_EXPIRED']);
        }

        DB::table('verification_codes')->where('type', 'email')->where('identifier', $email)->delete();

        // Ghi nhớ email đã xác minh OTP trong 10 phút để cho phép gọi /auth/reset-password (dùng 1 lần)
        Cache::put("otp_verified:reset_password:{$email}", true, now()->addMinutes(10));

        return ResponseHelper::success(['status_code' => 'VERIFIED'], 'Xác minh OTP thành công. Bạn có thể đặt lại mật khẩu.');
    }

    public function resendOtpPassword(Request $request)
    {
        $request->validate(['email' => 'required|email|exists:users,email']);
        $email = mb_strtolower(trim($request->email));
        $user = User::where('email', $email)->first();
        if (!$user) {
            return ResponseHelper::error('Không tìm thấy người dùng.', 404, ['status_code' => 'USER_NOT_FOUND']);
        }

        try {
            Mail::to($user->email)->send(new ResetPasswordMail($email));
        } catch (Throwable $e) {
            Log::error("resendOtpPassword - Failed to send reset OTP to {$email}: " . $e->getMessage());

            return ResponseHelper::error('Không thể gửi email đặt lại mật khẩu.', 500, ['status_code' => 'EMAIL_SEND_FAILED']);
        }

        return ResponseHelper::success(['status_code' => 'OTP_PENDING'], 'Mã OTP mới đã được gửi đến email của bạn.');
    }

    private function normalizeLogin(string $login): array
    {
        $trimmed = trim($login);
        $type = filter_var($trimmed, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';
        $identifier = $type === 'email' ? mb_strtolower($trimmed) : $trimmed;

        return [$type, $identifier];
    }

    private function sendOtpNotification(User $user, string $type, string $identifier): void
    {
        try {
            $user->notify(new VerifyEmailNotification($type, $identifier));
        } catch (Throwable $e) {
            Log::error("sendOtpNotification failed for {$type}:{$identifier} (user {$user->id}): " . $e->getMessage());
        }
    }

    public function resetPassword(Request $request)
    {
        $request->validate(['email' => 'required|email', 'password' => 'required|min:6|confirmed']);
        $email = mb_strtolower(trim($request->email));
        $user = User::where('email', $email)->first();
        if (!$user) {
            return ResponseHelper::error('Người dùng không tồn tại.', 404, ['status_code' => 'USER_NOT_FOUND']);
        }

        $verifiedKey = "otp_verified:reset_password:{$email}";
        if (!Cache::pull($verifiedKey)) {
            return ResponseHelper::error(
                'Vui lòng xác minh mã OTP trước khi đặt lại mật khẩu.',
                403,
                ['status_code' => 'OTP_VERIFICATION_REQUIRED']
            );
        }

        $user->password = $request->password;
        $user->save();

        return ResponseHelper::success(['status_code' => 'COMPLETED'], 'Mật khẩu đã được đặt lại thành công');
    }

    public function logout(Request $request)
    {
        try {
            $token = JWTAuth::setRequest($request)->getToken();
            if ($token) {
                JWTAuth::setToken($token)->invalidate(true);
            }
        } catch (Throwable $e) {
            // Token already expired or invalidated
        }

        $refreshToken = $request->input('refresh_token');
        if (is_string($refreshToken) && $refreshToken !== '') {
            try {
                JWTAuth::setToken($refreshToken)->invalidate(true);
            } catch (Throwable $e) {
                // Refresh token already expired or invalidated
            }
        }

        return ResponseHelper::success(null, 'Đăng xuất thành công');
    }

    public function refresh(Request $request)
    {
        $refreshToken = $request->bearerToken();
        if (!$refreshToken) {
            return ResponseHelper::error('Token không được cung cấp', 401, ['status_code' => 'TOKEN_MISSING']);
        }

        try {
            $payload = JWTAuth::setToken($refreshToken)->getPayload();
            if ($payload->get('type') !== 'refresh') {
                return ResponseHelper::error('Sai loại token', 401, ['status_code' => 'INVALID_TOKEN']);
            }

            $user = User::find($payload->get('sub'));
            if (!$user) {
                return ResponseHelper::error('Người dùng không tồn tại', 404, ['status_code' => 'USER_NOT_FOUND']);
            }
            if ($user->is_banned) {
                return ResponseHelper::error('Tài khoản của bạn đã bị khóa: ' . ($user->ban_reason ?? 'Vui lòng liên hệ hỗ trợ'), 403, [
                    'status_code' => 'USER_BANNED',
                    'ban_reason' => $user->ban_reason,
                ]);
            }

            if ($user->is_merged) {
                return ResponseHelper::error('Tài khoản của bạn đã được gộp vào tài khoản khác', 403, [
                    'status_code' => 'USER_MERGED',
                    'merged_into_user_id' => $user->merged_into_user_id,
                ]);
            }
            if ($user->is_merged) {
                return ResponseHelper::error('Tài khoản của bạn đã được gộp vào tài khoản khác', 403, [
                    'status_code' => 'USER_MERGED',
                    'merged_into_user_id' => $user->merged_into_user_id,
                ]);
            }

            $user->update(['last_login' => now(), 'last_active_at' => now()]);

            $newAccessToken = JWTAuth::claims(['type' => 'access'])->fromUser($user);

            return ResponseHelper::success([
                'access_token' => $newAccessToken,
                'token_type' => 'Bearer',
                'expires_in' => 3600,
                'status_code' => 'REFRESHED',
            ], 'Làm mới access token thành công');
        } catch (Exception $e) {
            return ResponseHelper::error('Refresh token không hợp lệ hoặc đã hết hạn', 401, ['status_code' => 'INVALID_TOKEN']);
        }
    }

    public function redirectToGoogle(Request $request)
    {
        $redirect = $request->query('redirect');
        $state = $redirect ? base64_encode(json_encode(['redirect' => $redirect])) : null;

        $driver = Socialite::driver('google')->stateless();
        if ($state) {
            $driver->with(['state' => $state]);
        }

        return $driver->redirect();
    }

    public function handleGoogleCallback(Request $request)
    {
        try {
            $state = $request->input('state');
            $redirectUrl = null;
            if ($state) {
                $decodedState = json_decode(base64_decode($state), true);
                $redirectUrl = $decodedState['redirect'] ?? null;
            }

            $googleUser = Socialite::driver('google')->stateless()->user();
            $user = User::where('email', $googleUser->getEmail())
                ->orWhere('google_id', $googleUser->getId())
                ->first();

            if ($user) {
                if (!$user->google_id) {
                    $user->google_id = $googleUser->getId();
                }
                if (!$user->avatar_url) {
                    $avatarContent = file_get_contents($googleUser->getAvatar());
                    $avatarName = 'avatars/' . uniqid() . '.jpg';
                    Storage::disk('public')->put($avatarName, $avatarContent);
                    $user->avatar_url = asset('storage/' . $avatarName);
                }

                if (!$user->email_verified_at) {
                    $user->email_verified_at = now();
                }

                $user->save();
            } else {
                $avatarContent = file_get_contents($googleUser->getAvatar());
                $avatarName = 'avatars/' . uniqid() . '.jpg';
                Storage::disk('public')->put($avatarName, $avatarContent);

                $user = User::create([
                    'email' => $googleUser->getEmail(),
                    'full_name' => $googleUser->getName(),
                    'google_id' => $googleUser->getId(),
                    'avatar_url' => asset('storage/' . $avatarName),
                    'password' => Hash::make(Str::random(16)),
                    'email_verified_at' => now(),
                ]);
            }
            if ($user->is_banned) {
                return ResponseHelper::error('Tài khoản của bạn đã bị khóa: ' . ($user->ban_reason ?? 'Vui lòng liên hệ hỗ trợ'), 403, [
                    'status_code' => 'USER_BANNED',
                    'ban_reason' => $user->ban_reason,
                ]);
            }

            if ($user->is_merged) {
                return ResponseHelper::error('Tài khoản của bạn đã được gộp vào tài khoản khác', 403, [
                    'status_code' => 'USER_MERGED',
                    'merged_into_user_id' => $user->merged_into_user_id,
                ]);
            }
            Auth::login($user);
            $accessToken = JWTAuth::claims(['type' => 'access'])->fromUser($user);
            $refreshToken = JWTAuth::claims(['type' => 'refresh', 'exp' => now()->addDays(30)->timestamp])->fromUser($user);
            $user->last_login = now();
            $user->last_active_at = now();
            $user->save();

            if ($request->header('User-Agent') && strpos($request->header('User-Agent'), 'MobileApp') !== false) {
                return ResponseHelper::success(array_merge($this->responseWithToken($accessToken, $refreshToken, $user), ['status_code' => 'VERIFIED']), 'Đăng nhập bằng Google thành công');
            } else {
                $queryParams = [
                    'access_token' => $accessToken,
                    'refresh_token' => $refreshToken,
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                ];
                if ($redirectUrl) {
                    $queryParams['redirect'] = $redirectUrl;
                }

                return redirect(config('app.redirect_success_url') . '/login-success?' . http_build_query($queryParams));
            }
        } catch (Exception $e) {
            return ResponseHelper::error('Không thể đăng nhập bằng Google', 500, ['status_code' => 'OAUTH_FAILED']);
        }
    }

    public function loginWithGoogle(Request $request)
    {
        $request->validate([
            'id_token' => 'required|string',
            'token' => 'sometimes|string',
            'platform' => 'sometimes|in:ios,android',
        ]);

        $idToken = $request->input('id_token');
        $validClients = [
            'android' => config('services.google.android_client_id'),
            'ios' => config('services.google.ios_client_id'),
            'web' => config('services.google.client_id'),
        ];

        $client = new Google_Client;
        $payload = $client->verifyIdToken($idToken);

        if (!$payload) {
            return ResponseHelper::error('Token Google không hợp lệ', 401, ['status_code' => 'INVALID_TOKEN']);
        }

        $aud = $payload['aud'] ?? null;
        $platform = collect($validClients)->search($aud);
        if ($platform === false) {
            return ResponseHelper::error('Client ID không hợp lệ', 401, ['status_code' => 'INVALID_CLIENT']);
        }

        $user = User::where('email', $payload['email'])
            ->orWhere('google_id', $payload['sub'])
            ->first();

        if ($user) {
            if (!$user->google_id) {
                $user->google_id = $payload['sub'];
            }

            if (!$user->avatar_url) {
                $user->avatar_url = $payload['picture'] ?? null;
            }

            if (!$user->email_verified_at) {
                $user->email_verified_at = now();
            }

            $user->save();
        } else {
            $user = User::create([
                'email' => $payload['email'],
                'full_name' => $payload['name'] ?? null,
                'google_id' => $payload['sub'],
                'avatar_url' => $payload['picture'] ?? null,
                'password' => Hash::make(Str::random(16)),
                'email_verified_at' => now(),
            ]);
        }
        if ($user->is_banned) {
            return ResponseHelper::error('Tài khoản của bạn đã bị khóa: ' . ($user->ban_reason ?? 'Vui lòng liên hệ hỗ trợ'), 403, [
                'status_code' => 'USER_BANNED',
                'ban_reason' => $user->ban_reason,
            ]);
        }
        if ($user->is_merged) {
            return ResponseHelper::error('Tài khoản của bạn đã được gộp vào tài khoản khác', 403, [
                'status_code' => 'USER_MERGED',
                'merged_into_user_id' => $user->merged_into_user_id,
            ]);
        }
        $accessToken = JWTAuth::claims(['type' => 'access'])->fromUser($user);
        $refreshToken = JWTAuth::claims(['type' => 'refresh', 'exp' => now()->addDays(30)->timestamp])->fromUser($user);
        $user->last_login = now();
        $user->last_active_at = now();
        $user->save();

        if ($request->token && $request->platform) {
            $this->handleDeviceLogin($user, $request->token, $request->platform);
        }

        $response = $this->responseWithToken($accessToken, $refreshToken, $user);
        $response['platform'] = $platform;
        $response['status_code'] = 'VERIFIED';

        return ResponseHelper::success($response, 'Đăng nhập bằng Google thành công');
    }

    public function redirectToFacebook()
    {
        return Socialite::driver('facebook')->stateless()->redirect();
    }

    public function loginWithFacebook(Request $request)
    {
        $request->validate([
            'access_token' => 'required|string',
            'token' => 'sometimes|string',
            'platform' => 'sometimes|in:ios,android',
        ]);
        $accessToken = $request->input('access_token');

        try {
            // Xác thực token Facebook thuộc đúng App ID của Picki qua debug_token (bắt buộc cấu hình)
            $fbAppId = config('services.facebook.client_id') ?: env('FACEBOOK_CLIENT_ID');
            $fbAppSecret = config('services.facebook.client_secret') ?: env('FACEBOOK_CLIENT_SECRET');
            if (!$fbAppId || !$fbAppSecret) {
                return ResponseHelper::error('Đăng nhập Facebook chưa được cấu hình đầy đủ trên máy chủ', 503, ['status_code' => 'OAUTH_NOT_CONFIGURED']);
            }

            $debugRes = Http::get('https://graph.facebook.com/debug_token', [
                'input_token' => $accessToken,
                'access_token' => "{$fbAppId}|{$fbAppSecret}",
            ])->json();

            $debugData = $debugRes['data'] ?? null;
            if (
                !$debugData
                || empty($debugData['is_valid'])
                || (string) ($debugData['app_id'] ?? '') !== (string) $fbAppId
            ) {
                return ResponseHelper::error('Token Facebook không hợp lệ hoặc không thuộc ứng dụng Picki', 401, ['status_code' => 'INVALID_TOKEN']);
            }

            $fbResponse = Http::get('https://graph.facebook.com/me', [
                'fields' => 'id,name,email,picture',
                'access_token' => $accessToken,
            ])->json();

            if (!isset($fbResponse['id'])) {
                return ResponseHelper::error('Token Facebook không hợp lệ', 401, ['status_code' => 'INVALID_TOKEN']);
            }

            if (empty($fbResponse['email'])) {
                return ResponseHelper::error('Facebook account không có email', 400, ['status_code' => 'NO_EMAIL']);
            }
            $user = User::where('email', $fbResponse['email'])
                ->orWhere('facebook_id', $fbResponse['id'])
                ->first();

            if ($user) {
                if (!$user->facebook_id) {
                    $user->facebook_id = $fbResponse['id'];
                }

                $avatarUrl = $fbResponse['picture']['data']['url'] ?? null;
                if ($avatarUrl && !$user->avatar_url) {
                    $avatarContent = file_get_contents($avatarUrl);
                    $avatarName = 'avatars/' . uniqid() . '.jpg';
                    Storage::disk('public')->put($avatarName, $avatarContent);
                    $user->avatar_url = asset('storage/' . $avatarName);
                }

                if (!$user->email_verified_at) {
                    $user->email_verified_at = now();
                }

                $user->save();
            } else {
                $avatarUrl = $fbResponse['picture']['data']['url'] ?? null;
                $avatarName = null;
                if ($avatarUrl) {
                    $avatarContent = file_get_contents($avatarUrl);
                    $avatarName = 'avatars/' . uniqid() . '.jpg';
                    Storage::disk('public')->put($avatarName, $avatarContent);
                }

                $user = User::create([
                    'email' => $fbResponse['email'],
                    'full_name' => $fbResponse['name'] ?? null,
                    'facebook_id' => $fbResponse['id'],
                    'avatar_url' => $avatarName ? asset('storage/' . $avatarName) : null,
                    'password' => Hash::make(Str::random(16)),
                    'email_verified_at' => now(),
                ]);
            }

            if ($user->is_banned) {
                return ResponseHelper::error('Tài khoản của bạn đã bị khóa: ' . ($user->ban_reason ?? 'Vui lòng liên hệ hỗ trợ'), 403, [
                    'status_code' => 'USER_BANNED',
                    'ban_reason' => $user->ban_reason,
                ]);
            }

            if ($user->is_merged) {
                return ResponseHelper::error('Tài khoản của bạn đã được gộp vào tài khoản khác', 403, [
                    'status_code' => 'USER_MERGED',
                    'merged_into_user_id' => $user->merged_into_user_id,
                ]);
            }

            if ($user->is_merged) {
                return ResponseHelper::error('Tài khoản của bạn đã được gộp vào tài khoản khác', 403, [
                    'status_code' => 'USER_MERGED',
                    'merged_into_user_id' => $user->merged_into_user_id,
                ]);
            }

            // JWT Token
            $accessTokenJWT = JWTAuth::claims(['type' => 'access'])->fromUser($user);
            $refreshTokenJWT = JWTAuth::claims(['type' => 'refresh', 'exp' => now()->addDays(30)->timestamp])->fromUser($user);

            // Cập nhật last_login
            $user->last_login = now();
            $user->last_active_at = now();
            $user->save();
            if ($request->token && $request->platform) {
                $this->handleDeviceLogin($user, $request->token, $request->platform);
            }
            // Response
            $response = $this->responseWithToken($accessTokenJWT, $refreshTokenJWT, $user);
            $response['platform'] = 'mobile';
            $response['status_code'] = 'VERIFIED';

            return ResponseHelper::success($response, 'Đăng nhập bằng Facebook thành công');
        } catch (Exception $e) {
            return ResponseHelper::error('Không thể đăng nhập bằng Facebook', 500, ['status_code' => 'OAUTH_FAILED']);
        }
    }

    public function handleFacebookCallback(Request $request)
    {
        try {
            $fbUser = Socialite::driver('facebook')->stateless()->user();
            $user = User::where('email', $fbUser->getEmail())
                ->orWhere('facebook_id', $fbUser->getId())
                ->first();

            if ($user) {
                if (!$user->facebook_id) {
                    $user->facebook_id = $fbUser->getId();
                }

                if (!$user->avatar_url) {
                    $avatarContent = file_get_contents($fbUser->getAvatar());
                    $avatarName = 'avatars/' . uniqid() . '.jpg';
                    Storage::disk('public')->put($avatarName, $avatarContent);
                    $user->avatar_url = asset('storage/' . $avatarName);
                }

                if (!$user->email_verified_at) {
                    $user->email_verified_at = now();
                }

                $user->save();
            } else {
                $avatarContent = file_get_contents($fbUser->getAvatar());
                $avatarName = 'avatars/' . uniqid() . '.jpg';
                Storage::disk('public')->put($avatarName, $avatarContent);

                $user = User::create([
                    'email' => $fbUser->getEmail(),
                    'full_name' => $fbUser->getName(),
                    'facebook_id' => $fbUser->getId(),
                    'avatar_url' => asset('storage/' . $avatarName),
                    'password' => Hash::make(Str::random(16)),
                    'email_verified_at' => now(),
                ]);
            }
            if ($user->is_banned) {
                return ResponseHelper::error('Tài khoản của bạn đã bị khóa: ' . ($user->ban_reason ?? 'Vui lòng liên hệ hỗ trợ'), 403, [
                    'status_code' => 'USER_BANNED',
                    'ban_reason' => $user->ban_reason,
                ]);
            }

            if ($user->is_merged) {
                return ResponseHelper::error('Tài khoản của bạn đã được gộp vào tài khoản khác', 403, [
                    'status_code' => 'USER_MERGED',
                    'merged_into_user_id' => $user->merged_into_user_id,
                ]);
            }
            Auth::login($user);
            $accessToken = JWTAuth::claims(['type' => 'access'])->fromUser($user);
            $refreshToken = JWTAuth::claims(['type' => 'refresh', 'exp' => now()->addDays(30)->timestamp])->fromUser($user);
            $user->last_login = now();
            $user->last_active_at = now();
            $user->save();

            if ($request->header('User-Agent') && strpos($request->header('User-Agent'), 'MobileApp') !== false) {
                return ResponseHelper::success(array_merge($this->responseWithToken($accessToken, $refreshToken, $user), ['status_code' => 'VERIFIED']), 'Đăng nhập bằng Facebook thành công');
            } else {
                return redirect(config('app.redirect_success_url') . '/login-success?' . http_build_query([
                    'access_token' => $accessToken,
                    'refresh_token' => $refreshToken,
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                ]));
            }
        } catch (Exception $e) {
            return ResponseHelper::error('Không thể đăng nhập bằng Facebook', 500, ['status_code' => 'OAUTH_FAILED']);
        }
    }

    public function redirectToApple()
    {
        return Socialite::driver('sign-in-with-apple')->scopes(['name', 'email'])->stateless()->redirect();
    }

    public function handleAppleCallback(Request $request)
    {
        try {
            $appleUser = Socialite::driver('sign-in-with-apple')->stateless()->user();

            $name = $appleUser->user['name'] ?? ('PickiUser' . substr($appleUser->getId(), -6));
            $email = $appleUser->getEmail();
            $user = User::where('email', $email)
                ->orWhere('apple_id', $appleUser->getId())
                ->first();

            if ($user) {
                if (!$user->apple_id) {
                    $user->apple_id = $appleUser->getId();
                }

                if (!$user->email_verified_at) {
                    $user->email_verified_at = now();
                }

                $user->save();
            } else {
                $user = User::create([
                    'email' => $email,
                    'full_name' => $name,
                    'apple_id' => $appleUser->getId(),
                    'password' => Hash::make(Str::random(16)),
                    'email_verified_at' => now(),
                ]);
            }
            if ($user->is_banned) {
                return ResponseHelper::error('Tài khoản của bạn đã bị khóa: ' . ($user->ban_reason ?? 'Vui lòng liên hệ hỗ trợ'), 403, [
                    'status_code' => 'USER_BANNED',
                    'ban_reason' => $user->ban_reason,
                ]);
            }

            if ($user->is_merged) {
                return ResponseHelper::error('Tài khoản của bạn đã được gộp vào tài khoản khác', 403, [
                    'status_code' => 'USER_MERGED',
                    'merged_into_user_id' => $user->merged_into_user_id,
                ]);
            }
            Auth::login($user);
            $accessToken = JWTAuth::claims(['type' => 'access'])->fromUser($user);
            $refreshToken = JWTAuth::claims(['type' => 'refresh', 'exp' => now()->addDays(30)->timestamp])->fromUser($user);
            $user->last_login = now();
            $user->last_active_at = now();
            $user->save();

            if ($request->header('User-Agent') && strpos($request->header('User-Agent'), 'MobileApp') !== false) {
                return ResponseHelper::success(array_merge($this->responseWithToken($accessToken, $refreshToken, $user), ['status_code' => 'VERIFIED']), 'Đăng nhập bằng Apple thành công');
            } else {
                return redirect(config('app.redirect_success_url') . '/login-success?' . http_build_query([
                    'access_token' => $accessToken,
                    'refresh_token' => $refreshToken,
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                ]));
            }
        } catch (Exception $e) {
            return ResponseHelper::error('Không thể đăng nhập bằng Apple', 500, ['status_code' => 'OAUTH_FAILED']);
        }
    }

    public function loginWithApple(Request $request)
    {
        $request->validate([
            'id_token' => 'required|string',
            'token' => 'sometimes|string',
            'platform' => 'sometimes|in:ios,android',
        ]);
        $idToken = $request->input('id_token');

        try {
            $jwks = Http::get('https://appleid.apple.com/auth/keys')->json();
        } catch (Exception $e) {
            return ResponseHelper::error('Không thể kết nối Apple để xác thực', 500, ['status_code' => 'APPLE_JWKS_FAILED']);
        }

        try {
            $keys = JWK::parseKeySet($jwks);
        } catch (Exception $e) {
            return ResponseHelper::error('Không thể xử lý Apple key', 500, ['status_code' => 'APPLE_KEY_PARSE_FAILED']);
        }

        $payload = null;
        foreach ($keys as $keyIndex => $key) {
            try {
                $payload = JWT::decode($idToken, $key);
                break;
            } catch (Throwable $e) {
            }
        }
        if (!$payload) {
            return ResponseHelper::error('Token Apple không hợp lệ', 401, ['status_code' => 'INVALID_TOKEN']);
        }

        try {
            $data = json_decode(json_encode($payload), true);

            // Kiểm tra iss, exp và aud (Bundle ID của App / Services ID của Web Picki)
            if (($data['iss'] ?? null) !== 'https://appleid.apple.com') {
                return ResponseHelper::error('Token Apple không đúng nhà phát hành (iss)', 401, ['status_code' => 'INVALID_TOKEN']);
            }
            if (empty($data['exp']) || (int) $data['exp'] < time()) {
                return ResponseHelper::error('Token Apple đã hết hạn', 401, ['status_code' => 'TOKEN_EXPIRED']);
            }

            $allowedAudiences = array_values(array_filter(array_unique([
                config('services.apple.client_id'),
                config('services.apple.bundle_id'),
                config('services.apple.services_id'),
                config('services.sign_in_with_apple.client_id'),
                env('APPLE_CLIENT_ID'),
                env('APPLE_BUNDLE_ID'),
                env('APPLE_SERVICES_ID'),
            ])));
            if (empty($allowedAudiences)) {
                return ResponseHelper::error('Đăng nhập Apple chưa được cấu hình đầy đủ trên máy chủ', 503, ['status_code' => 'OAUTH_NOT_CONFIGURED']);
            }
            if (!in_array((string) ($data['aud'] ?? ''), $allowedAudiences, true)) {
                return ResponseHelper::error('Token Apple không thuộc ứng dụng Picki (aud)', 401, ['status_code' => 'INVALID_TOKEN']);
            }

            $appleId = $data['sub'];
            $email = $data['email'] ?? null;
            $name = $request->input('name');
            if (!$email) {
                $email = $appleId . '@privaterelay.appleid.com';
            }
            if (!$name) {
                $name = 'PickiUser' . substr($appleId, -6);
            }
            $user = User::where('apple_id', $appleId)
                ->orWhere('email', $email)
                ->first();

            if ($user) {
                if (!$user->apple_id) {
                    $user->apple_id = $appleId;
                }

                if (!$user->email_verified_at) {
                    $user->email_verified_at = now();
                }

                $user->save();
            } else {
                $user = User::create([
                    'email' => $email,
                    'full_name' => $name,
                    'apple_id' => $appleId,
                    'password' => Hash::make(Str::random(16)),
                    'email_verified_at' => now(),
                ]);
            }

            if ($user->is_banned) {
                return ResponseHelper::error('Tài khoản của bạn đã bị khóa: ' . ($user->ban_reason ?? 'Vui lòng liên hệ hỗ trợ'), 403, [
                    'status_code' => 'USER_BANNED',
                    'ban_reason' => $user->ban_reason,
                ]);
            }

            if ($user->is_merged) {
                return ResponseHelper::error('Tài khoản của bạn đã được gộp vào tài khoản khác', 403, [
                    'status_code' => 'USER_MERGED',
                    'merged_into_user_id' => $user->merged_into_user_id,
                ]);
            }

            Auth::login($user);

            $accessToken = JWTAuth::claims(['type' => 'access'])->fromUser($user);
            $refreshToken = JWTAuth::claims(['type' => 'refresh', 'exp' => now()->addDays(30)->timestamp])->fromUser($user);
            $user->last_login = now();
            $user->last_active_at = now();
            $user->save();

            if ($request->token && $request->platform) {
                $this->handleDeviceLogin($user, $request->token, $request->platform);
            }

            $response = $this->responseWithToken($accessToken, $refreshToken, $user);
            $response['status_code'] = 'VERIFIED';

            return ResponseHelper::success($response, 'Đăng nhập bằng Apple thành công');
        } catch (Exception $e) {
            return ResponseHelper::error('Không thể đăng nhập bằng Apple', 500, ['status_code' => 'OAUTH_FAILED']);
        }
    }

    public function me(Request $request)
    {
        $user = User::withMeRelations(1)->find($request->user()->id);
        if ($user->is_banned) {
            return ResponseHelper::error('Tài khoản của bạn đã bị khóa: ' . ($user->ban_reason ?? 'Vui lòng liên hệ hỗ trợ'), 403, [
                'status_code' => 'USER_BANNED',
                'ban_reason' => $user->ban_reason,
            ]);
        }
        if ($user->is_merged) {
            return ResponseHelper::error('Tài khoản của bạn đã được gộp vào tài khoản khác', 403, [
                'status_code' => 'USER_MERGED',
                'merged_into_user_id' => $user->merged_into_user_id,
            ]);
        }

        // Tính rank 1 lần duy nhất, truyền cho mọi nơi cần để tránh duplicate CTE query
        $ranks = User::getBatchVNRanks([$user->id], 1);
        $user->vn_rank = $ranks[$user->id] ?? null;
        $user->weekly_change = User::getBatchWeeklyChanges([$user->id], 1, $ranks)[$user->id] ?? null;
        $user->rank_percentile = User::getRankPercentile($user->id, 1);

        // Load social counts (friends, followers, following)
        $user->followers_count = $user->followers()->count();
        $user->following_count = $user->followings()->count();
        $user->friends_count = $user->getFriendsCount();

        // Load sport stats với ranks đã có (pass vào để API consistent dù có cần hay không)
        User::loadSportStatsOnUsers(collect([$user]), 1, true, $ranks);

        // Preload badges: set vào request attributes để UserResource đọc không cần fallback query
        $badgeService = app(BadgeService::class);
        $request->attributes->set('batch_badges', [
            $user->id => $badgeService->getUserBadges($user->id),
        ]);

        // Preload hasAdvancedMiniTournament để tránh query JOIN 3 bảng trong UserResource
        $user->has_advanced_mini_tournament = $user->hasAdvancedMiniTournament();

        $clubs = $user->clubs;
        if ($clubs->isNotEmpty()) {
            $this->clubService->attachUnreadNotificationCount($clubs, $user->id);
            $this->clubService->attachMembershipStatus($clubs, $user->id);
            $this->clubService->attachSkillLevel($clubs);
        }

        return ResponseHelper::success(new UserResource($user), 'Lay thong tin nguoi dung thanh cong', 200);
    }

    private function responseWithToken(string $accessToken, string $refreshToken, object $user): array
    {
        // Load relations trực tiếp trên $user object (không tạo query mới)
        // Dùng FULL_RELATIONS để giữ nguyên dữ liệu, nhưng skip members trong clubs
        // thông qua attachSkillLevel sau
        $user->load([
            'referee',
            'follows',
            'playTimes' => fn ($q) => $q->latest('id')->limit(50),
            'sports',
            'sports.sport',
            'sports.scores',
            'clubs' => fn ($q) => $q->withCount([
                'members as active_members_count' => fn ($qq) => $qq
                    ->where('membership_status', 'joined')
                    ->where('status', 'active'),
            ])->withCount('guestProfiles'),
        ]);

        // Tính rank 1 lần duy nhất
        $ranks = User::getBatchVNRanks([$user->id], 1);
        $user->vn_rank = $ranks[$user->id] ?? null;
        $user->weekly_change = User::getBatchWeeklyChanges([$user->id], 1, $ranks)[$user->id] ?? null;

        User::loadSportStatsOnUsers(collect([$user]), 1, true, $ranks);

        // Preload badges vào request attributes cho UserResource
        $badgeService = app(BadgeService::class);
        app('request')->attributes->set('batch_badges', [
            $user->id => $badgeService->getUserBadges($user->id),
        ]);

        // Preload hasAdvancedMiniTournament
        $user->has_advanced_mini_tournament = $user->hasAdvancedMiniTournament();

        $clubs = $user->clubs;
        if ($clubs->isNotEmpty()) {
            $this->clubService->attachSkillLevel($clubs);
        }

        $resource = new UserResource($user);

        return [
            'token' => [
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken,
                'token_type' => 'Bearer',
                'expires_in' => 3600,
            ],
            'user' => $resource,
        ];
    }

    private function handleDeviceLogin(User $user, string $currentToken, string $platform)
    {
        $oldDevices = DeviceToken::where('user_id', $user->id)
            ->where('token', '!=', $currentToken)
            ->where('is_enabled', true)
            ->exists();

        if ($oldDevices) {
            SendPushJob::dispatch(
                $user->id,
                'Đăng nhập thiết bị mới',
                'Tài khoản của bạn vừa được đăng nhập trên một thiết bị khác',
                [
                    'type' => 'NEW_DEVICE_LOGIN',
                    'platform' => $platform,
                    'time' => now()->toDateTimeString(),
                ]
            );
        }

        DeviceToken::updateOrCreate(
            [
                'token' => $currentToken,
                'user_id' => $user->id,
            ],
            [
                'platform' => $platform,
                'last_seen_at' => now(),
                'is_enabled' => true,
            ]
        );
    }

    public function getBiometricChallenge(Request $request)
    {
        $challenge = bin2hex(random_bytes(32));
        Cache::put("biometric_challenge:{$challenge}", [
            'created_at' => now()->timestamp,
        ], now()->addMinutes(5));

        return ResponseHelper::success([
            'challenge' => $challenge,
            'expires_in' => 300,
        ], 'Biometric challenge generated');
    }

    private function normalizeBiometricPublicKey(string $rawKey): ?string
    {
        $trimmed = trim($rawKey);
        if ($trimmed === '') {
            return null;
        }
        if (str_contains($trimmed, 'BEGIN PUBLIC KEY') || str_contains($trimmed, 'BEGIN RSA PUBLIC KEY') || str_contains($trimmed, 'BEGIN EC PUBLIC KEY')) {
            return $trimmed;
        }
        $cleanBase64 = preg_replace('/\s+/', '', $trimmed);
        if ($cleanBase64 === '' || base64_decode($cleanBase64, true) === false) {
            return null;
        }

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split($cleanBase64, 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    public function registerBiometric(Request $request)
    {
        $request->validate([
            'credential_id' => 'required|string|max:255',
            'public_key' => 'required|string',
            'device_name' => 'nullable|string',
            'platform' => 'nullable|in:ios,android,web',
        ]);

        $pemKey = $this->normalizeBiometricPublicKey((string) $request->public_key);
        $pubResource = $pemKey ? @openssl_pkey_get_public($pemKey) : false;
        if ($pubResource === false) {
            return ResponseHelper::error('Khóa công khai (public_key) không hợp lệ.', 422, [
                'status_code' => 'INVALID_PUBLIC_KEY',
            ]);
        }

        $user = $request->user();
        $platform = $request->platform ?: 'web';
        $deviceName = $request->device_name ?: ($platform === 'ios' ? 'Apple Device (Face ID / Touch ID)' : ($platform === 'android' ? 'Android Device (Vân tay)' : 'Web Browser Device'));

        // Ensure 1 unique registered biometric entry per user per platform (web, ios, android)
        $biometric = UserBiometric::updateOrCreate(
            [
                'user_id' => $user->id,
                'platform' => $platform,
            ],
            [
                'credential_id' => $request->credential_id,
                'public_key' => $pemKey,
                'device_name' => $deviceName,
                'last_used_at' => now(),
            ]
        );

        return ResponseHelper::success([
            'biometric' => $biometric,
        ], 'Đã đăng ký Face ID / Vân tay thành công cho thiết bị này.');
    }

    public function loginWithBiometric(Request $request)
    {
        $request->validate([
            'credential_id' => 'required|string',
            'challenge' => 'required|string',
            'signature' => 'required|string',
            'token' => 'sometimes|string',
            'platform' => 'nullable|in:ios,android,web',
        ]);

        $challenge = (string) $request->input('challenge');
        $challengeData = Cache::pull("biometric_challenge:{$challenge}");
        if (!$challengeData) {
            return ResponseHelper::error('Challenge không hợp lệ hoặc đã hết hạn / đã được sử dụng.', 401, [
                'status_code' => 'INVALID_CHALLENGE',
            ]);
        }

        $biometric = UserBiometric::where('credential_id', $request->credential_id)->first();
        if (!$biometric) {
            return ResponseHelper::error('Thiết bị này chưa được kích hoạt Face ID / Vân tay. Vui lòng sử dụng mật khẩu để đăng nhập và kích hoạt Face ID / Vân tay.', 404, [
                'status_code' => 'BIOMETRIC_NOT_REGISTERED',
            ]);
        }

        $pemKey = $this->normalizeBiometricPublicKey((string) $biometric->public_key);
        $pubResource = $pemKey ? @openssl_pkey_get_public($pemKey) : false;
        $rawSig = base64_decode((string) $request->input('signature'), true);

        if ($pubResource === false || $rawSig === false || @openssl_verify($challenge, $rawSig, $pubResource, OPENSSL_ALGO_SHA256) !== 1) {
            return ResponseHelper::error('Chữ ký sinh trắc học không hợp lệ.', 401, [
                'status_code' => 'INVALID_SIGNATURE',
            ]);
        }

        $user = $biometric->user;
        if (!$user) {
            return ResponseHelper::error('Người dùng không tồn tại.', 404, ['status_code' => 'USER_NOT_FOUND']);
        }
        if ($user->is_banned) {
            return ResponseHelper::error('Tài khoản của bạn đã bị khóa: ' . ($user->ban_reason ?? 'Vui lòng liên hệ hỗ trợ'), 403, [
                'status_code' => 'USER_BANNED',
            ]);
        }
        if ($user->is_merged) {
            return ResponseHelper::error('Tài khoản đã được gộp.', 403, ['status_code' => 'USER_MERGED']);
        }

        $biometric->counter = $biometric->counter + 1;
        $biometric->last_used_at = now();
        $biometric->save();

        $accessToken = JWTAuth::claims(['type' => 'access'])->fromUser($user);
        $refreshToken = JWTAuth::claims(['type' => 'refresh', 'exp' => now()->addDays(30)->timestamp])->fromUser($user);

        $user->last_login = now();
        $user->last_active_at = now();
        $user->save();

        if ($request->token && $request->platform) {
            $this->handleDeviceLogin($user, $request->token, $request->platform);
        }

        return ResponseHelper::success($this->responseWithToken($accessToken, $refreshToken, $user), 'Đăng nhập thành công bằng Face ID / Vân tay');
    }

    public function listBiometrics(Request $request)
    {
        $user = $request->user();
        $items = $user->biometrics()->select('id', 'credential_id', 'device_name', 'platform', 'last_used_at', 'created_at')->get();

        return ResponseHelper::success(['biometrics' => $items], 'Danh sách thiết bị Face ID / Vân tay');
    }

    public function deleteBiometric(Request $request, $id)
    {
        $user = $request->user();
        $deleted = $user->biometrics()->where('id', $id)->delete();
        if (!$deleted) {
            return ResponseHelper::error('Không tìm thấy thiết bị.', 404);
        }

        return ResponseHelper::success([], 'Đã xoá thiết bị khỏi tài khoản.');
    }

    public function updateSettings(Request $request)
    {
        $request->validate([
            'theme_mode' => 'nullable|in:light,dark,system',
            'favorite_features' => 'nullable|array',
            'settings' => 'nullable|array',
            'leaderboard_scope' => 'nullable|in:all,club,friend,allClubs',
        ]);

        $user = $request->user();

        if ($request->has('theme_mode')) {
            $user->theme_mode = $request->theme_mode;
        }

        $userSettings = $user->settings ?? [];

        if ($request->has('favorite_features')) {
            $userSettings['favorite_features'] = $request->favorite_features;
        }

        if ($request->has('settings')) {
            $userSettings = array_merge($userSettings, $request->settings);
        }

        $user->settings = $userSettings;
        $user->save();

        return ResponseHelper::success(new UserResource($user), 'Đã cập nhật cài đặt người dùng thành công.');
    }
}

<?php

use App\Http\Controllers\Admin\AdminBadgeController;
use App\Http\Controllers\Admin\AdminBadgeTypeController;
use App\Http\Controllers\Admin\AdminBannerController;
use App\Http\Controllers\Admin\AdminClubManagementController;
use App\Http\Controllers\Admin\AdminCompetitionLocationManagementController;
use App\Http\Controllers\Admin\AdminMiniTournamentController;
use App\Http\Controllers\Admin\AdminNotificationController;
use App\Http\Controllers\Admin\AdminPushNotificationController;
use App\Http\Controllers\Admin\AdminPushNotificationLookupController;
use App\Http\Controllers\Admin\AdminSponsorController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\BroadcastController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DisputeController;
use App\Http\Controllers\Admin\NotificationTemplateController;
use App\Http\Controllers\Admin\ScoreVerificationManagementController;
use App\Http\Controllers\Admin\SearchController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\TournamentManagementController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\Admin\UserMergeController;
use App\Http\Controllers\Api\BadgeController;
use App\Http\Controllers\Api\TiebreakerController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BannerController;
use App\Http\Controllers\Chat\ChatRecentSearchController;
use App\Http\Controllers\Chat\ChatReportController;
use App\Http\Controllers\Chat\ChatShortcutController;
use App\Http\Controllers\Chat\ConversationController;
use App\Http\Controllers\Chat\InboxController;
use App\Http\Controllers\Chat\UserBlockController;
use App\Http\Controllers\ChatbotController;
use App\Http\Controllers\Club\ClubActivityController;
use App\Http\Controllers\Club\ClubActivityParticipantController;
use App\Http\Controllers\Club\ClubDashboardController;
use App\Http\Controllers\Club\ClubExpenseController;
use App\Http\Controllers\Club\ClubFundCollectionController;
use App\Http\Controllers\Club\ClubFundContributionController;
use App\Http\Controllers\Club\ClubGuestController;
use App\Http\Controllers\Club\ClubGuestProfileController;
use App\Http\Controllers\Club\ClubHomeCourtController;
use App\Http\Controllers\Club\ClubJoinRequestController;
use App\Http\Controllers\Club\ClubMemberController;
use App\Http\Controllers\Club\ClubMiniTournamentController;
use App\Http\Controllers\Club\ClubMonthlyFeeController;
use App\Http\Controllers\Club\ClubMonthlyFeePaymentController;
use App\Http\Controllers\Club\ClubNotificationController;
use App\Http\Controllers\Club\ClubNotificationRecipientController;
use App\Http\Controllers\Club\ClubReportController;
use App\Http\Controllers\Club\ClubTournamentController;
use App\Http\Controllers\Club\ClubWalletController;
use App\Http\Controllers\Club\ClubWalletTransactionController;
use App\Http\Controllers\ClubChatController;
use App\Http\Controllers\ClubController;
use App\Http\Controllers\CompetitionLocationController;
use App\Http\Controllers\CompetitionLocationYardController;
use App\Http\Controllers\DeviceTokenController;
use App\Http\Controllers\DispatchController;
use App\Http\Controllers\DispatchTvController;
use App\Http\Controllers\FacilityController;
use App\Http\Controllers\FollowController;
use App\Http\Controllers\FreeMatchController;
use App\Http\Controllers\GuestController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LeaderboardController;
use App\Http\Controllers\LivescorePickerController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\MapProviderConfigController;
use App\Http\Controllers\MatchesController;
use App\Http\Controllers\MatchScoreController;
use App\Http\Controllers\MatchSuggestionController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\MiniMatchController;
use App\Http\Controllers\MiniParticipantController;
use App\Http\Controllers\MiniTournamentController;
use App\Http\Controllers\MiniTournamentNotificationController;
use App\Http\Controllers\MiniTournamentPaymentController;
use App\Http\Controllers\MiniTournamentSearchController;
use App\Http\Controllers\MiniTournamentStaffController;
use App\Http\Controllers\MiniTournamentTemplateController;
use App\Http\Controllers\MiniTournamentV2\MiniMatchV2Controller;
use App\Http\Controllers\MiniTournamentV2\MiniParticipantCandidateController;
use App\Http\Controllers\MiniTournamentV2\MiniParticipantV2Controller;
use App\Http\Controllers\MiniTournamentV2\MiniTournamentLedgerController;
use App\Http\Controllers\MiniTournamentV2\MiniTournamentLifecycleController;
use App\Http\Controllers\MlpMatchController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ParticipantController;
use App\Http\Controllers\PartnerController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\PublicLiveScoreController;
use App\Http\Controllers\QuickMatchController;
use App\Http\Controllers\RefereeController;
use App\Http\Controllers\ScoreVerificationController;
use App\Http\Controllers\SearchV2Controller;
use App\Http\Controllers\SendMessageController;
use App\Http\Controllers\SponsorController;
use App\Http\Controllers\SportController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TournamentController;
use App\Http\Controllers\TournamentCourtController;
use App\Http\Controllers\TournamentGuestController;
use App\Http\Controllers\TournamentPaymentController;
use App\Http\Controllers\TournamentSearchController;
use App\Http\Controllers\TournamentStaffController;
use App\Http\Controllers\TournamentTemplateController;
use App\Http\Controllers\TournamentTypeController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserMatchStatsController;
use App\Http\Controllers\VerificationController;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;

/*
------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::post('/broadcasting/auth', function () {
    return Broadcast::auth(request());
})->middleware('auth:api');

// Public map provider config (no auth needed - map tiles key is public)
Route::get('/map/public-config', [MapProviderConfigController::class, 'config']);

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware(['turnstile', 'throttle:auth-strict']);
    Route::post('/register', [AuthController::class, 'register'])->middleware(['turnstile', 'throttle:auth-strict']);
    Route::post('/resend-otp', [AuthController::class, 'resendOtp'])->middleware('throttle:auth-strict');
    Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:auth-strict');
    Route::post('/refresh-token', [AuthController::class, 'refresh']);
    Route::post('/fill-password', [AuthController::class, 'fillPassword']);
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth-strict');
    Route::post('/verify-otp-password', [AuthController::class, 'verifyOtpPassword'])->middleware('throttle:auth-strict');
    Route::post('/resend-otp-password', [AuthController::class, 'resendOtpPassword'])->middleware('throttle:auth-strict');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-strict');

    Route::get('/google/redirect', [AuthController::class, 'redirectToGoogle']);
    Route::get('/google/callback', [AuthController::class, 'handleGoogleCallback']);
    Route::get('/facebook/redirect', [AuthController::class, 'redirectToFacebook']);
    Route::get('/facebook/callback', [AuthController::class, 'handleFacebookCallback']);
    Route::get('/apple/redirect', [AuthController::class, 'redirectToApple']);
    Route::post('/apple/callback', [AuthController::class, 'handleAppleCallback']);

    // Mobile login with Google
    Route::post('/google', [AuthController::class, 'loginWithGoogle']);
    Route::post('/facebook', [AuthController::class, 'loginWithFacebook']);
    Route::post('/apple', [AuthController::class, 'loginWithApple']);

    // Biometrics Auth
    Route::post('/biometric/challenge', [AuthController::class, 'getBiometricChallenge']);
    Route::post('/biometric/login', [AuthController::class, 'loginWithBiometric']);
});

Route::get('/verify-email', [VerificationController::class, 'verify']);
Route::post('/resend-email', [VerificationController::class, 'resend']);

// Public route - không cần accessToken
Route::get('/tournament-detail/{id}/bracket', [TournamentController::class, 'getBracket']);

// Tournament Public Routes - Landing Page (không cần đăng nhập)
Route::prefix('tournaments')->group(function () {
    Route::match(['get', 'post'], '/search', [TournamentSearchController::class, 'search']);
    Route::get('/index', [TournamentController::class, 'index']);
    Route::get('/{id}', [TournamentController::class, 'show']);
    Route::get('/{id}/bracket', [TournamentController::class, 'getBracket']);
    Route::get('/{tournamentId}/leaderboard', [LeaderboardController::class, 'index']);
});

// Public Live Score Routes - không cần đăng nhập
Route::prefix('live-score')->group(function () {
    // {type} = 'tournament' | 'mini'
    Route::get('/{type}/{matchId}', [PublicLiveScoreController::class, 'show']);
});

// Public TV Display (Màn điều phối giải — không cần đăng nhập, chỉ đọc)
Route::get('/public/tv/{slug}', [DispatchTvController::class, 'publicShow']);

// Màn chọn trận Livescore — cần đăng nhập (đây là màn BTC dùng).
Route::middleware('auth:api')->prefix('livescore')->group(function () {
    Route::get('/tournaments', [LivescorePickerController::class, 'index']);
    Route::get('/tournaments/{id}/matches', [LivescorePickerController::class, 'matches']);
});

// Search V2 API - Unified search endpoint
Route::prefix('search')->group(function () {
    Route::get('/', [SearchV2Controller::class, 'search']);
    Route::get('/quick', [SearchV2Controller::class, 'quick']);
});

// Search V2 - giữ nguyên endpoint cũ, chỉ sửa logic bên trong
Route::match(['get', 'post'], '/matches/search', [SearchV2Controller::class, 'search'])
    ->defaults('tab', 'mini-tournament');
Route::match(['get', 'post'], '/clubs/search', [SearchV2Controller::class, 'search'])
    ->defaults('tab', 'club');
Route::match(['get', 'post'], '/players/search', [SearchV2Controller::class, 'search'])
    ->defaults('tab', 'user');
Route::match(['get', 'post'], '/courts/search', [SearchV2Controller::class, 'search'])
    ->defaults('tab', 'court');

// Chatbot AI Routes (Hỗ trợ cả khách vãng lai và thành viên)
Route::prefix('chatbot')->group(function () {
    Route::post('/message', [ChatbotController::class, 'sendMessage']);
    Route::get('/prompts', [ChatbotController::class, 'getPrompts']);
});

// Clubs API: không throttle để mobile gọi nhiều không bị lỗi 429
Route::middleware(['auth:api', 'update.last_login'])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/auth/biometric/register', [AuthController::class, 'registerBiometric']);
    Route::get('/auth/biometric/list', [AuthController::class, 'listBiometrics']);
    Route::delete('/auth/biometric/{id}', [AuthController::class, 'deleteBiometric']);

    // Chat CLB (phải nằm trong group có auth:api)
    Route::prefix('clubs/{clubId}/chat')->group(function () {
        Route::get('/conversation', ClubChatController::class . '@conversation');
        Route::get('/messages', ClubChatController::class . '@index');
        Route::post('/messages', ClubChatController::class . '@store');
        Route::post('/upload', ClubChatController::class . '@upload');
        Route::post('/read', ClubChatController::class . '@markRead');
        Route::get('/reads', ClubChatController::class . '@reads');
    });
});

Route::prefix('clubs')->middleware(['performance'])->group(function () {
    Route::get('/', [ClubController::class, 'index']);
    Route::post('/', [ClubController::class, 'store']);
    Route::get('/my-clubs', [ClubController::class, 'myClubs']);
    Route::get('/my-joined-clubs', [ClubController::class, 'myJoinedClubs']);
    Route::get('/my-invitations', [ClubJoinRequestController::class, 'myInvitations']);
    Route::get('/search-location', [ClubController::class, 'searchLocation']);
    Route::get('/location-detail', [ClubController::class, 'detailGooglePlace']);
    Route::get('/members/candidates', [ClubMemberController::class, 'getCandidates']);
    Route::get('/{clubId}', [ClubController::class, 'show']);
    Route::put('/{clubId}', [ClubController::class, 'update']);
    Route::delete('/{clubId}', [ClubController::class, 'destroy']);
    Route::post('/{clubId}/restore', [ClubController::class, 'restore']);
    Route::post('/{clubId}/leave', [ClubController::class, 'leave']);

    Route::prefix('{clubId}')->group(function () {
        Route::get('/profile', [ClubController::class, 'getProfile']);
        Route::get('/content', [ClubActivityController::class, 'index']);
        Route::get('/fund', [ClubController::class, 'getFund']);
        Route::put('/fund', [ClubController::class, 'updateFund']);
        Route::get('/fund/overview', [ClubWalletController::class, 'getFundOverview']);
        Route::get('/fund/qr-code', [ClubWalletController::class, 'getFundQrCode']);
        Route::get('/dashboard', [ClubDashboardController::class, 'index']);
        Route::get('/leaderboard', [ClubController::class, 'getLeaderboard']);
        Route::post('/report', [ClubReportController::class, 'store']);
        Route::get('/reports', [ClubReportController::class, 'index']);

        Route::prefix('members')->group(function () {
            Route::get('/', [ClubMemberController::class, 'index']);
            Route::post('/', [ClubMemberController::class, 'store']);
            Route::get('/statistics', [ClubMemberController::class, 'statistics']);
            Route::get('/{memberId}', [ClubMemberController::class, 'show']);
            Route::get('/{memberId}/achievements', [ClubMemberController::class, 'achievements']);
            Route::put('/{memberId}', [ClubMemberController::class, 'update']);
            Route::delete('/{memberId}', [ClubMemberController::class, 'destroy']);
        });

        Route::prefix('guests/profiles')->group(function () {
            Route::get('/', [ClubGuestProfileController::class, 'index']);
            Route::post('/', [ClubGuestProfileController::class, 'store']);
            Route::put('/{id}', [ClubGuestProfileController::class, 'update']);
            Route::delete('/{id}', [ClubGuestProfileController::class, 'destroy']);
        });

        Route::prefix('guests')->group(function () {
            Route::get('/', [ClubGuestController::class, 'index']);
            Route::post('/invite', [ClubGuestController::class, 'invite']);
            Route::delete('/{userId}', [ClubGuestController::class, 'destroy']);
        });

        Route::prefix('invitations')->group(function () {
            Route::post('/accept', [ClubJoinRequestController::class, 'acceptInvitation']);
            Route::post('/reject', [ClubJoinRequestController::class, 'rejectInvitation']);
        });
        Route::prefix('join-requests')->group(function () {
            Route::get('/', [ClubJoinRequestController::class, 'index']);
            Route::post('/', [ClubJoinRequestController::class, 'store']);
            Route::post('/reject', [ClubJoinRequestController::class, 'reject']);
            Route::delete('/', [ClubJoinRequestController::class, 'destroyMyRequest']);
            Route::get('/{requestId}', [ClubJoinRequestController::class, 'show']);
            Route::post('/{requestId}/approve', [ClubJoinRequestController::class, 'approve']);
            Route::post('/{requestId}/reject', [ClubJoinRequestController::class, 'reject']);
        });

        Route::prefix('wallets')->group(function () {
            Route::get('/', [ClubWalletController::class, 'index']);
            Route::post('/', [ClubWalletController::class, 'store']);
            Route::get('/{walletId}', [ClubWalletController::class, 'show']);
            Route::put('/{walletId}', [ClubWalletController::class, 'update']);
            Route::delete('/{walletId}', [ClubWalletController::class, 'destroy']);
            Route::get('/{walletId}/balance', [ClubWalletController::class, 'getBalance']);
            Route::get('/{walletId}/transactions', [ClubWalletController::class, 'getTransactions']);
        });

        Route::prefix('wallet-transactions')->group(function () {
            Route::get('/', [ClubWalletTransactionController::class, 'index']);
            Route::get('/my-transactions', [ClubWalletTransactionController::class, 'myTransactions']);
            Route::post('/', [ClubWalletTransactionController::class, 'store']);
            Route::get('/{transactionId}', [ClubWalletTransactionController::class, 'show']);
            Route::put('/{transactionId}', [ClubWalletTransactionController::class, 'update']);
            Route::post('/{transactionId}/confirm', [ClubWalletTransactionController::class, 'confirm']);
            Route::post('/{transactionId}/reject', [ClubWalletTransactionController::class, 'reject']);
        });

        Route::prefix('activities')->group(function () {
            Route::post('/', [ClubActivityController::class, 'store']);
            Route::get('/{activityId}', [ClubActivityController::class, 'show']);
            Route::match(['put', 'post'], '/{activityId}', [ClubActivityController::class, 'update']);
            Route::delete('/{activityId}', [ClubActivityController::class, 'destroy']);
            Route::post('/{activityId}/complete', [ClubActivityController::class, 'complete']);
            Route::post('/{activityId}/cancel', [ClubActivityController::class, 'cancel']);
            Route::post('/{activityId}/recurrence-series/cancel', [ClubActivityController::class, 'cancelRecurrenceSeries']);
            Route::post('/{activityId}/check-in', [ClubActivityParticipantController::class, 'checkIn']);
            Route::get('/{activityId}/check-ins', [ClubActivityParticipantController::class, 'checkInList']);

            Route::prefix('{activityId}/participants')->group(function () {
                Route::get('/', [ClubActivityParticipantController::class, 'index']);
                Route::post('/', [ClubActivityParticipantController::class, 'store']);
                Route::post('/invite', [ClubActivityParticipantController::class, 'invite']);
                Route::put('/{participantId}', [ClubActivityParticipantController::class, 'update']);
                Route::delete('/{participantId}', [ClubActivityParticipantController::class, 'destroy']);
                Route::post('/{participantId}/approve', [ClubActivityParticipantController::class, 'approve']);
                Route::post('/{participantId}/reject', [ClubActivityParticipantController::class, 'reject']);
                Route::post('/{participantId}/accept-invite', [ClubActivityParticipantController::class, 'acceptInvite']);
                Route::post('/{participantId}/decline-invite', [ClubActivityParticipantController::class, 'declineInvite']);
                Route::post('/{participantId}/cancel', [ClubActivityParticipantController::class, 'cancel']);
                Route::post('/{participantId}/withdraw', [ClubActivityParticipantController::class, 'withdraw']);
                Route::post('/self/check-in', [ClubActivityParticipantController::class, 'selfCheckIn']);
                Route::post('/self/absent', [ClubActivityParticipantController::class, 'selfMarkAbsent']);
                Route::post('/{participantId}/mark-check-in', [ClubActivityController::class, 'markCheckIn']);
            });
        });

        Route::prefix('notifications')->group(function () {
            Route::get('/types', [ClubNotificationController::class, 'getNotificationTypes']);
            Route::get('/', [ClubNotificationController::class, 'index']);
            Route::post('/', [ClubNotificationController::class, 'store']);
            Route::post('/mark-read-all', [ClubNotificationController::class, 'markAllAsRead']);
            Route::get('/{notificationId}', [ClubNotificationController::class, 'show']);
            Route::put('/{notificationId}', [ClubNotificationController::class, 'update']);
            Route::delete('/{notificationId}', [ClubNotificationController::class, 'destroy']);
            Route::post('/{notificationId}/send', [ClubNotificationController::class, 'send']);
            Route::post('/{notificationId}/pin', [ClubNotificationController::class, 'togglePin']);
            Route::post('/{notificationId}/mark-read', [ClubNotificationController::class, 'markAsRead']);

            Route::prefix('{notificationId}/recipients')->group(function () {
                Route::get('/', [ClubNotificationRecipientController::class, 'index']);
                Route::post('/', [ClubNotificationRecipientController::class, 'store']);
                Route::get('/read', [ClubNotificationRecipientController::class, 'getRead']);
                Route::get('/unread', [ClubNotificationRecipientController::class, 'getUnread']);
            });
        });

        Route::prefix('fund-collections')->group(function () {
            Route::get('/', [ClubFundCollectionController::class, 'index']);
            Route::post('/', [ClubFundCollectionController::class, 'store']);
            Route::get('/my-collections', [ClubFundCollectionController::class, 'getMyCollections']);
            Route::get('/qr-codes', [ClubFundCollectionController::class, 'listQrCodes']);
            Route::post('/qr-codes', [ClubFundCollectionController::class, 'createQrCode']);
            Route::delete('/qr-codes/main', [ClubFundCollectionController::class, 'destroyMainQrCode']);
            Route::delete('/qr-codes/{qrCodeId}', [ClubFundCollectionController::class, 'destroyQrCode']);
            Route::get('/{collectionId}', [ClubFundCollectionController::class, 'show']);
            Route::put('/{collectionId}', [ClubFundCollectionController::class, 'update']);
            Route::delete('/{collectionId}', [ClubFundCollectionController::class, 'destroy']);
            Route::get('/{collectionId}/qr-code', [ClubFundCollectionController::class, 'getQrCode']);
            Route::post('/{collectionId}/remind/{userId}', [ClubFundCollectionController::class, 'remind']);

            Route::prefix('{collectionId}/contributions')->group(function () {
                Route::get('/', [ClubFundContributionController::class, 'index']);
                Route::post('/receipt', [ClubFundContributionController::class, 'store']);
                Route::post('/mark-paid', [ClubFundContributionController::class, 'markMemberPaid']);
                Route::get('/{contributionId}', [ClubFundContributionController::class, 'show']);
                Route::post('/{contributionId}/confirm', [ClubFundContributionController::class, 'confirm']);
                Route::post('/{contributionId}/reject', [ClubFundContributionController::class, 'reject']);
            });
        });

        Route::prefix('expenses')->group(function () {
            Route::get('/', [ClubExpenseController::class, 'index']);
            Route::post('/', [ClubExpenseController::class, 'store']);
            Route::get('/statistics', [ClubExpenseController::class, 'getStatistics']);
            Route::get('/{expenseId}', [ClubExpenseController::class, 'show']);
            Route::put('/{expenseId}', [ClubExpenseController::class, 'update']);
            Route::delete('/{expenseId}', [ClubExpenseController::class, 'destroy']);
        });

        Route::prefix('monthly-fees')->group(function () {
            Route::get('/', [ClubMonthlyFeeController::class, 'index']);
            Route::post('/', [ClubMonthlyFeeController::class, 'store']);
            Route::get('/{feeId}', [ClubMonthlyFeeController::class, 'show']);
            Route::put('/{feeId}', [ClubMonthlyFeeController::class, 'update']);
            Route::delete('/{feeId}', [ClubMonthlyFeeController::class, 'destroy']);
        });

        Route::prefix('monthly-fee-payments')->group(function () {
            Route::get('/', [ClubMonthlyFeePaymentController::class, 'index']);
            Route::post('/', [ClubMonthlyFeePaymentController::class, 'store']);
            Route::get('/statistics', [ClubMonthlyFeePaymentController::class, 'getStatistics']);
            Route::get('/{paymentId}', [ClubMonthlyFeePaymentController::class, 'show']);
            Route::get('/member/{memberId}', [ClubMonthlyFeePaymentController::class, 'getMemberPayments']);
        });

        // Sân nhà (club_competition_locations) — public GET, canManage cho CRUD
        Route::prefix('home-courts')->group(function () {
            Route::get('/', [ClubHomeCourtController::class, 'index']);
            Route::post('/', [ClubHomeCourtController::class, 'store']);
            Route::match(['put', 'patch'], '/{homeCourtId}', [ClubHomeCourtController::class, 'update']);
            Route::delete('/{homeCourtId}', [ClubHomeCourtController::class, 'destroy']);
        });

        Route::post('/mini-tournaments', [ClubMiniTournamentController::class, 'store']);
        Route::match(['put', 'patch'], '/mini-tournaments/{miniTournamentId}', [ClubMiniTournamentController::class, 'update']);

        Route::prefix('tournaments')->group(function () {
            Route::get('/', [ClubTournamentController::class, 'index']);
            Route::post('/', [ClubTournamentController::class, 'store']);
            Route::get('/{tournamentId}', [ClubTournamentController::class, 'show']);
            Route::match(['put', 'patch'], '/{tournamentId}', [ClubTournamentController::class, 'update']);
            Route::delete('/{tournamentId}', [ClubTournamentController::class, 'destroy']);
            Route::post('/{tournamentId}/participants/{participantId}/check-in', [ClubTournamentController::class, 'markCheckIn']);
            Route::post('/{tournamentId}/participants/{participantId}/absent', [ClubTournamentController::class, 'markAbsent']);
        });
    });
});

// Admin routes - requires super_admin middleware
Route::prefix('admin')->middleware(['auth:api', 'super_admin'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::get('/dashboard/lists', [DashboardController::class, 'lists']);

    Route::prefix('score-verifications')->group(function () {
        Route::get('/', [ScoreVerificationManagementController::class, 'index']);
        Route::get('/{verification}', [ScoreVerificationManagementController::class, 'show'])->where('verification', '[0-9]+');
        Route::post('/{verification}/approve', [ScoreVerificationManagementController::class, 'approve'])->where('verification', '[0-9]+');
        Route::post('/{verification}/reject', [ScoreVerificationManagementController::class, 'reject'])->where('verification', '[0-9]+');
        Route::post('/{verification}/update-picki-score', [ScoreVerificationManagementController::class, 'updatePickiScore'])->where('verification', '[0-9]+');
    });

    Route::get('/users', [UserManagementController::class, 'index']);
    Route::post('/users', [UserManagementController::class, 'store']);
    Route::get('/users/{id}', [UserManagementController::class, 'show']);
    Route::post('/users/{id}/ban', [UserManagementController::class, 'ban']);
    Route::post('/users/{id}/unban', [UserManagementController::class, 'unban']);
    Route::post('/users/{id}/reset-rating', [UserManagementController::class, 'resetRating']);
    Route::post('/users/{id}/verify', [UserManagementController::class, 'verify']);
    Route::post('/users/{id}/set-anchor', [UserManagementController::class, 'setAnchor']);
    Route::post('/users/{id}/set-picki', [UserManagementController::class, 'setPicki']);
    Route::post('/users/{id}/revoke-picki', [UserManagementController::class, 'revokePicki']);
    Route::post('/users/{id}/badges', [AdminBadgeController::class, 'assignToUser']);
    Route::delete('/users/{id}/badges/{code}', [AdminBadgeController::class, 'revokeFromUser']);

    Route::apiResource('badges', AdminBadgeController::class);
    Route::apiResource('badge-types', AdminBadgeTypeController::class);

    Route::get('/clubs', [AdminClubManagementController::class, 'index']);
    Route::get('/clubs/{clubId}', [AdminClubManagementController::class, 'show']);
    Route::post('/clubs/{clubId}/ban', [AdminClubManagementController::class, 'toggleBan']);
    Route::post('/clubs/{clubId}/recruitment-status', [AdminClubManagementController::class, 'toggleRecruitmentStatus']);

    Route::get('/competition-locations', [AdminCompetitionLocationManagementController::class, 'index']);
    Route::post('/competition-locations', [AdminCompetitionLocationManagementController::class, 'store']);
    Route::get('/competition-locations/{locationId}', [AdminCompetitionLocationManagementController::class, 'show']);
    Route::match(['put', 'post'], '/competition-locations/{locationId}', [AdminCompetitionLocationManagementController::class, 'update']);
    Route::delete('/competition-locations/{locationId}', [AdminCompetitionLocationManagementController::class, 'destroy']);
    Route::post('/competition-locations/{locationId}/ban', [AdminCompetitionLocationManagementController::class, 'toggleBan']);

    Route::get('/tournaments', [TournamentManagementController::class, 'index']);
    Route::post('/tournaments/{id}/approve', [TournamentManagementController::class, 'approve']);
    Route::post('/tournaments/{id}/feature', [TournamentManagementController::class, 'feature']);
    Route::post('/tournaments/{id}/unfeature', [TournamentManagementController::class, 'unfeature']);
    Route::delete('/tournaments/{id}', [TournamentManagementController::class, 'destroy']);

    Route::get('/mini-tournaments', [AdminMiniTournamentController::class, 'index']);
    Route::post('/mini-tournaments/{id}/approve', [AdminMiniTournamentController::class, 'approve']);
    Route::post('/mini-tournaments/{id}/feature', [AdminMiniTournamentController::class, 'feature']);
    Route::post('/mini-tournaments/{id}/unfeature', [AdminMiniTournamentController::class, 'unfeature']);
    Route::delete('/mini-tournaments/{id}', [AdminMiniTournamentController::class, 'destroy']);

    Route::get('/settings', [SettingsController::class, 'index']);
    Route::put('/settings', [SettingsController::class, 'update']);
    Route::get('/settings/map-provider', [SettingsController::class, 'mapProvider']);

    Route::get('/broadcast', [BroadcastController::class, 'index']);
    Route::post('/broadcast', [BroadcastController::class, 'send']);

    Route::get('/disputes', [DisputeController::class, 'index']);
    Route::post('/disputes', [DisputeController::class, 'store']);
    Route::put('/disputes/{id}/resolve', [DisputeController::class, 'resolve']);

    Route::get('/search', [SearchController::class, 'index']);

    Route::get('/notifications', [AdminNotificationController::class, 'index']);

    Route::get('/logs', [AuditLogController::class, 'index']);

    Route::post('/user-merges/preview', [UserMergeController::class, 'preview']);
    Route::post('/user-merges/preview-final', [UserMergeController::class, 'previewFinal']);
    Route::post('/user-merges', [UserMergeController::class, 'store']);
    Route::get('/user-merges', [UserMergeController::class, 'index']);
    Route::get('/user-merges/{id}', [UserMergeController::class, 'show']);

    Route::prefix('push-notifications')->group(function () {
        Route::post('/estimate-recipients', [AdminPushNotificationController::class, 'estimateRecipients']);
        Route::post('/preview', [AdminPushNotificationController::class, 'preview']);
        Route::post('/test', [AdminPushNotificationController::class, 'sendTest']);
        Route::get('/', [AdminPushNotificationController::class, 'index']);
        Route::post('/', [AdminPushNotificationController::class, 'store']);
        Route::get('/{id}', [AdminPushNotificationController::class, 'show'])->where('id', '[0-9]+');

        Route::get('/lookup/clubs', [AdminPushNotificationLookupController::class, 'lookupClubs']);
        Route::get('/lookup/users', [AdminPushNotificationLookupController::class, 'lookupUsers']);
    });

    Route::prefix('notification-templates')->group(function () {
        Route::get('/', [NotificationTemplateController::class, 'index']);
        Route::post('/', [NotificationTemplateController::class, 'store']);
        Route::get('/{id}', [NotificationTemplateController::class, 'show'])->where('id', '[0-9]+');
        Route::post('/{id}', [NotificationTemplateController::class, 'update'])->where('id', '[0-9]+');
        Route::delete('/{id}', [NotificationTemplateController::class, 'destroy'])->where('id', '[0-9]+');
    });

    Route::prefix('banners')->group(function () {
        Route::get('/', [AdminBannerController::class, 'index']);
        Route::post('/', [AdminBannerController::class, 'store']);
        Route::post('/reorder', [AdminBannerController::class, 'reorder']);
        Route::get('/{banner}', [AdminBannerController::class, 'show']);
        Route::post('/{banner}', [AdminBannerController::class, 'update']);
        Route::put('/{banner}', [AdminBannerController::class, 'update']);
        Route::delete('/{banner}', [AdminBannerController::class, 'destroy']);
    });

    Route::prefix('sponsors')->group(function () {
        Route::get('/', [AdminSponsorController::class, 'index']);
        Route::post('/', [AdminSponsorController::class, 'store']);
        Route::post('/reorder', [AdminSponsorController::class, 'reorder']);
        Route::get('/{sponsor}', [AdminSponsorController::class, 'show']);
        Route::post('/{sponsor}', [AdminSponsorController::class, 'update']);
        Route::put('/{sponsor}', [AdminSponsorController::class, 'update']);
        Route::patch('/{sponsor}/toggle-status', [AdminSponsorController::class, 'toggleActive']);
        Route::delete('/{sponsor}', [AdminSponsorController::class, 'destroy']);
    });
});

Route::middleware(['auth:api', 'update.last_login'])->group(function () {
    // Test socket - chỉ cần auth, không cần super_admin
    // Removed insecure /admin/test-socket route
    Route::post('/device-token/sync', [DeviceTokenController::class, 'sync']);
    Route::post('/notifications/setting', [DeviceTokenController::class, 'update']);
    Route::delete('/device-token/delete', [DeviceTokenController::class, 'destroy']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/partners', [PartnerController::class, 'topPartners']);
    Route::get('/opponents', [PartnerController::class, 'topOpponents']);
    Route::prefix('promotion')->group(function () {
        Route::get('/recipients', [PromotionController::class, 'recipients']);
        Route::post('/send', [PromotionController::class, 'send']);
    });
    Route::prefix('user')->group(function () {
        Route::put('/badges/featured', [BadgeController::class, 'setFeatured']);
        Route::put('/badges/avatar', [BadgeController::class, 'setAvatar']);
        Route::put('/badges/primary', [BadgeController::class, 'setAvatar']);
        Route::match(['get', 'post'], '/index', [UserController::class, 'index']);
        Route::get('/{id}', [UserController::class, 'show']);
        Route::get('/{id}/clubs', [UserController::class, 'getUserClubs']);
        Route::get('/{id}/badges', [BadgeController::class, 'getUserBadges']);
        Route::post('/update', [UserController::class, 'update']);
        Route::delete('/delete/{id}', [UserController::class, 'destroy']);
        Route::get('/matches/dataset', [UserMatchStatsController::class, 'dataset']);
        Route::get('/matches/list', [UserMatchStatsController::class, 'matchesBySportId']);
        Route::post('/change-email', [UserController::class, 'changeEmail']);
        Route::post('/verify-change-email', [UserController::class, 'verifyChangeEmail']);
        Route::post('/resend-change-email-otp', [UserController::class, 'resendChangeEmailOtp']);
        Route::match(['get', 'post'], '/tournaments/list', [UserController::class, 'tournamentsList']);
        Route::match(['get', 'post'], '/mini-tournaments/list', [UserController::class, 'miniTournamentsList']);
    });
    Route::prefix('tournaments')->group(function () {
        // GET routes đã chuyển ra nhóm public ở trên
        Route::post('/store', [TournamentController::class, 'store']);
        Route::post('/update/{id}', [TournamentController::class, 'update']);
        Route::post('/delete', [TournamentController::class, 'destroy']);

        // ✅ Bracket background (cho modal sơ đồ thi đấu BracketMixedPreview)
        Route::get('/{id}/bracket-background', [TournamentController::class, 'getBracketBackground']);
        Route::post('/{id}/bracket-background', [TournamentController::class, 'updateBracketBackground']);

        // Participant check-in / absent (organizer / club staff)
        Route::post('/{id}/participants/{participantId}/mark-check-in', [TournamentController::class, 'markParticipantCheckIn']);
        Route::post('/{id}/participants/{participantId}/mark-absent', [TournamentController::class, 'markParticipantAbsent']);
        Route::post('/{id}/participants/mark-check-in-all', [TournamentController::class, 'markCheckInAll']);
        Route::post('/{id}/participants/mark-absent-all', [TournamentController::class, 'markAbsentAll']);
        Route::post('/{id}/participants/delete-all', [TournamentController::class, 'deleteAll']);

        // Self-service (user tự check-in / báo vắng)
        Route::post('/{id}/self/check-in', [TournamentController::class, 'selfCheckIn']);
        Route::post('/{id}/self/absent', [TournamentController::class, 'selfMarkAbsent']);

        // Staff / trọng tài: check-in / vắng (tournament_staff.id trong URL)
        Route::post('/{id}/tournament-staff/{staffId}/mark-check-in', [TournamentStaffController::class, 'markStaffCheckIn']);
        Route::post('/{id}/tournament-staff/{staffId}/mark-absent', [TournamentStaffController::class, 'markStaffAbsent']);
        Route::post('/{id}/tournament-staff/mark-check-in-all', [TournamentStaffController::class, 'markCheckInAll']);

        // Guest Routes
        Route::get('/{id}/guests', [TournamentGuestController::class, 'index']);
        Route::post('/{id}/guests', [TournamentGuestController::class, 'store']);
        Route::get('/{id}/guaranteed-guests', [TournamentGuestController::class, 'guaranteedGuests']);
        Route::get('/{id}/guarantor-candidates', [TournamentGuestController::class, 'guarantorCandidates']);
        Route::get('/{id}/guarantor-guests/{userId}', [TournamentGuestController::class, 'guarantorGuests']);
        Route::post('/{id}/guests/confirm/{participantId}', [TournamentGuestController::class, 'confirmGuest']);
        Route::post('/{id}/guests/{participantId}/guarantor-check-in', [TournamentGuestController::class, 'guarantorCheckIn']);
        Route::post('/{id}/guests/{participantId}/mark-check-in', [TournamentGuestController::class, 'markGuestCheckIn']);

        // Tournament Payment Routes
        Route::get('/{id}/payments', [TournamentPaymentController::class, 'index']);
        Route::post('/{id}/payments', [TournamentPaymentController::class, 'store']);
        Route::post('/{id}/pay', [TournamentPaymentController::class, 'store']);
        Route::get('/{id}/my-payment', [TournamentPaymentController::class, 'myPayment']);
        Route::post('/{id}/payments/{pid}/confirm', [TournamentPaymentController::class, 'confirm']);
        Route::post('/{id}/payments/{pid}/reject', [TournamentPaymentController::class, 'reject']);
        Route::post('/{id}/payments/{participant_id}/mark-paid', [TournamentPaymentController::class, 'markPaid']);
        Route::post('/{id}/payments/mark-paid-all', [TournamentPaymentController::class, 'markPaidAll']);
        Route::post('/{id}/payments/remind/{participant_id}', [TournamentPaymentController::class, 'remind']);
        Route::post('/{id}/payments/remind-all', [TournamentPaymentController::class, 'remindAll']);
        Route::get('/{id}/fund-collection', [TournamentPaymentController::class, 'fundCollection']);
        Route::post('/{id}/lock-fee', [TournamentController::class, 'lockFee']);
        Route::post('/{id}/participants/{participantId}/admin-confirm', [ParticipantController::class, 'adminConfirm']);
        Route::post('/{id}/participants/admin-confirm-all', [ParticipantController::class, 'adminConfirmAll']);
        Route::post('/{id}/participants/{participantId}/modify-score', [ParticipantController::class, 'modifyScore']);
    });

    Route::prefix('tournament-staff')->group(function () {
        Route::post('/add/{tournamentId}', [TournamentStaffController::class, 'addStaff']);
        Route::post('/add-referee/{tournamentId}', [TournamentStaffController::class, 'addReferee']);
        Route::delete('/{tournamentId}', [TournamentStaffController::class, 'removeStaff']);
    });

    Route::prefix('mini-tournament-staff')->group(function () {
        Route::post('/add/{tournamentId}', [MiniTournamentStaffController::class, 'addStaff']);
        Route::delete('/{tournamentId}/{staffId}', [MiniTournamentStaffController::class, 'removeStaff']);
        Route::patch('/update/{tournamentId}', [MiniTournamentStaffController::class, 'updateRole']);
    });

    Route::prefix('tournament-types')->group(function () {
        Route::post('/store', [TournamentTypeController::class, 'store']);
        Route::match(['put', 'patch'], '/{tournamentType}', [TournamentTypeController::class, 'update']);
        Route::get('/{tournamentType}', [TournamentTypeController::class, 'show']);
        Route::delete('/{tournamentType}', [TournamentTypeController::class, 'destroy']);
        Route::get('/{tournamentType}/bracket', [TournamentTypeController::class, 'getBracket']);
        Route::get('/{tournamentId}/rank', [TournamentTypeController::class, 'getRank']);
        Route::get('/{tournamentType}/advancement-status', [TournamentTypeController::class, 'getAdvancementStatus']);
        Route::post('/{tournamentType}/regenerate-matches', [TournamentTypeController::class, 'regenerateMatches']);
        Route::get('/{tournamentType}/groups-with-teams', [TournamentTypeController::class, 'getGroupsWithTeams']);
        Route::post('/{tournamentType}/assign-teams-and-generate', [TournamentTypeController::class, 'assignTeamsAndGenerate']);
        Route::post('/{tournamentType}/auto-generate-matches', [TournamentTypeController::class, 'autoGenerateMatches']);
        Route::get('/{tournamentType}/cross-group-comparison', [TournamentTypeController::class, 'getCrossGroupComparison']);
        Route::get('/{tournamentType}/cross-group-comparison/{team}/matches', [TournamentTypeController::class, 'getCrossGroupComparisonTeamMatches']);
        // ✅ Knockout rebuild flow (NEW) — tách riêng khỏi luồng pairing_mode hiện tại
        Route::get('/{tournamentType}/knockout-candidates', [TournamentTypeController::class, 'getKnockoutCandidates']);
        Route::post('/{tournamentType}/knockout-rebuild-pairing', [TournamentTypeController::class, 'rebuildKnockoutPairing']);
    });

    // ✅ Manual tiebreaker routes (bốc thăm / kéo-thả thủ công khi đội đồng hạng)
    Route::middleware(['auth:api'])->prefix('tournament-types/{tournamentType}/groups/{group}')->whereNumber('group')->group(function () {
        Route::get('/pending-ties', [TiebreakerController::class, 'pendingTies']);
        Route::post('/manual-tiebreaker', [TiebreakerController::class, 'store']);
        Route::delete('/manual-tiebreaker', [TiebreakerController::class, 'destroy']);
        Route::post('/manual-tiebreaker/cross', [TiebreakerController::class, 'storeCross']);
        Route::delete('/manual-tiebreaker/cross', [TiebreakerController::class, 'destroyCross']);
    });

    Route::prefix('matches')->group(function () {
        Route::match(['get', 'post'], '/index/{tournamentTypeId}', [MatchesController::class, 'index']);
        Route::get('/detail/{matchId}', [MatchesController::class, 'detail']);
        Route::post('/update/{matchId}', [MatchesController::class, 'update']);
        Route::post('/{match}/swap', [MatchesController::class, 'swapTeams']);
        // Xác nhận kết quả (QR Code)
        Route::get('/{matchId}/generate-qr', [MatchesController::class, 'generateQr']);
        Route::post('/confirm-result/{matchId}', [MatchesController::class, 'confirmResult']);
        Route::post('/{matchId}/advance-team-manual', [MatchesController::class, 'advanceTeamManual']);
        Route::get('/{matchId}/score/current', [MatchScoreController::class, 'current']);
        // ✅ Phase 3 — Rally Scoring: lưu/đọc stages
        Route::middleware(['auth:api'])->group(function () {
            Route::get('/{matchId}/stages', [MatchesController::class, 'getStages']);
            Route::post('/{matchId}/stages', [MatchesController::class, 'saveStages']);

            // ✅ Thể thức Đội MLP (4 game + DreamBreaker)
            Route::get('/{id}/mlp', [MlpMatchController::class, 'show']);
            Route::put('/{id}/games/{gameNo}/lineup', [MlpMatchController::class, 'saveLineup']);
            Route::post('/{id}/games/{gameNo}/events', [MlpMatchController::class, 'pushEvents']);
            Route::post('/{id}/mlp/save', [MlpMatchController::class, 'saveGames']);
            Route::post('/{id}/mlp/submit', [MlpMatchController::class, 'submit']);
            Route::post('/{id}/mlp/confirm', [MlpMatchController::class, 'confirm']);
        });
        Route::middleware(['auth:api'])->prefix('{matchId}/score')->group(function () {
            Route::post('/start', [MatchScoreController::class, 'start']);
            Route::post('/update', [MatchScoreController::class, 'update']);
        });
    });

    // Sân & trọng tài trong giải đấu + Trận ngoài giải
    Route::middleware(['auth:api'])->group(function () {
        Route::get('/tournaments/{id}/courts', [TournamentCourtController::class, 'index']);
        Route::post('/tournaments/{id}/courts', [TournamentCourtController::class, 'store']);
        Route::post('/tournaments/{id}/courts/copy', [TournamentCourtController::class, 'copy']);
        Route::get('/tournaments/{id}/matches', [TournamentCourtController::class, 'board']);
        Route::put('/tournaments/{id}/court-board', [TournamentCourtController::class, 'saveBoard']);
        Route::put('/tournaments/{id}/court-board/units', [TournamentCourtController::class, 'saveUnit']);
        Route::post('/tournaments/{id}/court-board/auto', [TournamentCourtController::class, 'auto']);

        Route::patch('/courts/{id}', [TournamentCourtController::class, 'update']);
        Route::delete('/courts/{id}', [TournamentCourtController::class, 'destroy']);

        Route::get('/referee/tournaments', [RefereeController::class, 'tournaments']);
        Route::get('/referee/matches', [RefereeController::class, 'matches']);

        Route::post('/matches/{id}/claim', [RefereeController::class, 'claim']);
        Route::post('/matches/{id}/move', [RefereeController::class, 'move']);
        Route::post('/matches/{id}/reassign', [RefereeController::class, 'reassign']);

        Route::get('/free-matches', [FreeMatchController::class, 'index']);
        Route::post('/free-matches', [FreeMatchController::class, 'store']);
        Route::patch('/free-matches/{id}', [FreeMatchController::class, 'update']);

        // Màn điều phối giải (BTC Desktop/Tablet/Mobile, Trọng tài & Cấu hình TV)
        Route::prefix('dispatch')->group(function () {
            Route::post('/validate-score', [DispatchController::class, 'validateScore']);
            Route::get('/sessions', [DispatchController::class, 'findSession']);
            Route::post('/sessions', [DispatchController::class, 'createSession']);
            Route::post('/sessions/{id}/simulate', [DispatchController::class, 'simulate']);
            Route::post('/sessions/{id}/apply', [DispatchController::class, 'applyScenario']);
            Route::get('/sessions/{id}/board', [DispatchController::class, 'board']);
            Route::get('/sessions/{id}/referee-court', [DispatchController::class, 'refereeCourt']);
            Route::get('/sessions/{id}/logs', [DispatchController::class, 'logs']);

            Route::post('/sessions/{id}/courts/{courtNo}/call-next', [DispatchController::class, 'callNext']);
            Route::post('/sessions/{id}/courts/{courtNo}/announce', [DispatchController::class, 'announce']);

            Route::post('/sessions/{id}/matches/{matchId}/move-up', [DispatchController::class, 'moveUp']);
            Route::post('/sessions/{id}/matches/{matchId}/transfer-court', [DispatchController::class, 'transferCourt']);
            Route::post('/sessions/{id}/matches/{matchId}/start', [DispatchController::class, 'startMatch']);
            Route::post('/sessions/{id}/matches/{matchId}/score', [DispatchController::class, 'updateScore']);
            Route::post('/sessions/{id}/matches/{matchId}/pause', [DispatchController::class, 'pauseMatch']);
            Route::post('/sessions/{id}/matches/{matchId}/resume', [DispatchController::class, 'resumeMatch']);
            Route::post('/sessions/{id}/matches/{matchId}/submit', [DispatchController::class, 'submitResult']);
            Route::post('/sessions/{id}/matches/{matchId}/reopen', [DispatchController::class, 'reopenMatch']);
            Route::post('/sessions/{id}/matches/{matchId}/confirm', [DispatchController::class, 'confirmMatch']);
            Route::post('/sessions/{id}/confirm-all', [DispatchController::class, 'confirmAll']);

            Route::get('/sessions/{id}/tv-screens', [DispatchTvController::class, 'index']);
            Route::post('/sessions/{id}/tv-screens', [DispatchTvController::class, 'store']);
            Route::patch('/tv-screens/{screenId}', [DispatchTvController::class, 'update']);
            Route::delete('/tv-screens/{screenId}', [DispatchTvController::class, 'destroy']);
        });
    });

    Route::prefix('participants')->group(function () {
        Route::match(['get', 'post'], '/index/{tournamentId}', [ParticipantController::class, 'index']);
        Route::post('/join/{tournamentId}', [ParticipantController::class, 'join']);
        Route::post('/confirm/{participantId}', [ParticipantController::class, 'confirm']);
        Route::post('/accept/{participantId}', [ParticipantController::class, 'acceptInvite']);
        Route::post('/decline/{participantId}', [ParticipantController::class, 'declineInvite']);
        Route::post('/invite-user/{tournamentId}', [ParticipantController::class, 'inviteUsers']);
        Route::post('/delete/{participantId}', [ParticipantController::class, 'delete']);
        Route::match(['get', 'post'], '/list-invite/{tournamentId}', [ParticipantController::class, 'listInvite']);
        Route::match(['get', 'post'], '/list-member/{tournamentId}', [ParticipantController::class, 'getParticipantsNonTeam']);
    });

    Route::prefix('teams')->group(function () {
        Route::match(['get', 'post'], '/index/{tournamentId}', [TeamController::class, 'listTeams']);
        Route::post('/create/{tournamentId}', [TeamController::class, 'createTeam']);
        Route::post('/update/{teamId}', [TeamController::class, 'updateTeam']);
        Route::post('/add-member/{teamId}', [TeamController::class, 'addMember']);
        Route::post('/remove-member/{teamId}', [TeamController::class, 'removeMember']);
        Route::post('/auto-assign/{tournamentId}', [TeamController::class, 'autoAssignTeams']);
        Route::delete('/delete/{teamId}', [TeamController::class, 'deleteTeam']);
    });

    Route::prefix('clubs')->middleware(['throttle:clubs', 'performance'])->group(function () {
        Route::get('/', [ClubController::class, 'index']);
        Route::post('/', [ClubController::class, 'store']);
        Route::get('/my-clubs', [ClubController::class, 'myClubs']);
        Route::get('/my-invitations', [ClubJoinRequestController::class, 'myInvitations']);
        Route::get('/search-location', [ClubController::class, 'searchLocation']);
        Route::get('/location-detail', [ClubController::class, 'detailGooglePlace']);
        Route::get('/members/candidates', [ClubMemberController::class, 'getCandidates']);
        Route::get('/{clubId}', [ClubController::class, 'show']);
        Route::put('/{clubId}', [ClubController::class, 'update']);
        Route::delete('/{clubId}', [ClubController::class, 'destroy']);
        Route::post('/{clubId}/restore', [ClubController::class, 'restore']);
        Route::post('/{clubId}/leave', [ClubController::class, 'leave']);

        Route::prefix('{clubId}')->group(function () {
            Route::get('/profile', [ClubController::class, 'getProfile']);
            Route::get('/content', [ClubActivityController::class, 'index']);
            Route::get('/fund', [ClubController::class, 'getFund']);
            Route::put('/fund', [ClubController::class, 'updateFund']);
            Route::get('/fund/overview', [ClubWalletController::class, 'getFundOverview']);
            Route::get('/fund/qr-code', [ClubWalletController::class, 'getFundQrCode']);
            Route::get('/dashboard', [ClubDashboardController::class, 'index']);
            Route::get('/leaderboard', [ClubController::class, 'getLeaderboard']);
            Route::post('/report', [ClubReportController::class, 'store']);
            Route::get('/reports', [ClubReportController::class, 'index']);

            Route::prefix('members')->group(function () {
                Route::get('/', [ClubMemberController::class, 'index']);
                Route::post('/', [ClubMemberController::class, 'store']);
                Route::get('/statistics', [ClubMemberController::class, 'statistics']);
                Route::get('/{memberId}', [ClubMemberController::class, 'show']);
                Route::get('/{memberId}/achievements', [ClubMemberController::class, 'achievements']);
                Route::put('/{memberId}', [ClubMemberController::class, 'update']);
                Route::delete('/{memberId}', [ClubMemberController::class, 'destroy']);
            });

            Route::prefix('invitations')->group(function () {
                Route::post('/accept', [ClubJoinRequestController::class, 'acceptInvitation']);
                Route::post('/reject', [ClubJoinRequestController::class, 'rejectInvitation']);
            });
            Route::prefix('join-requests')->group(function () {
                Route::get('/', [ClubJoinRequestController::class, 'index']);
                Route::post('/', [ClubJoinRequestController::class, 'store']);
                Route::post('/reject', [ClubJoinRequestController::class, 'reject']);
                Route::delete('/', [ClubJoinRequestController::class, 'destroyMyRequest']);
                Route::get('/{requestId}', [ClubJoinRequestController::class, 'show']);
                Route::post('/{requestId}/approve', [ClubJoinRequestController::class, 'approve']);
                Route::post('/{requestId}/reject', [ClubJoinRequestController::class, 'reject']);
            });

            Route::prefix('wallets')->group(function () {
                Route::get('/', [ClubWalletController::class, 'index']);
                Route::post('/', [ClubWalletController::class, 'store']);
                Route::get('/{walletId}', [ClubWalletController::class, 'show']);
                Route::put('/{walletId}', [ClubWalletController::class, 'update']);
                Route::delete('/{walletId}', [ClubWalletController::class, 'destroy']);
                Route::get('/{walletId}/balance', [ClubWalletController::class, 'getBalance']);
                Route::get('/{walletId}/transactions', [ClubWalletController::class, 'getTransactions']);
            });

            Route::prefix('wallet-transactions')->group(function () {
                Route::get('/', [ClubWalletTransactionController::class, 'index']);
                Route::get('/my-transactions', [ClubWalletTransactionController::class, 'myTransactions']);
                Route::post('/', [ClubWalletTransactionController::class, 'store']);
                Route::get('/{transactionId}', [ClubWalletTransactionController::class, 'show']);
                Route::put('/{transactionId}', [ClubWalletTransactionController::class, 'update']);
                Route::post('/{transactionId}/confirm', [ClubWalletTransactionController::class, 'confirm']);
                Route::post('/{transactionId}/reject', [ClubWalletTransactionController::class, 'reject']);
            });

            Route::prefix('activities')->group(function () {
                Route::post('/', [ClubActivityController::class, 'store']);
                Route::get('/{activityId}', [ClubActivityController::class, 'show']);
                Route::match(['put', 'post'], '/{activityId}', [ClubActivityController::class, 'update']);
                Route::delete('/{activityId}', [ClubActivityController::class, 'destroy']);
                Route::post('/{activityId}/complete', [ClubActivityController::class, 'complete']);
                Route::post('/{activityId}/cancel', [ClubActivityController::class, 'cancel']);
                Route::post('/{activityId}/recurrence-series/cancel', [ClubActivityController::class, 'cancelRecurrenceSeries']);
                Route::post('/{activityId}/check-in', [ClubActivityParticipantController::class, 'checkIn']);
                Route::get('/{activityId}/check-ins', [ClubActivityParticipantController::class, 'checkInList']);

                Route::prefix('{activityId}/participants')->group(function () {
                    Route::get('/', [ClubActivityParticipantController::class, 'index']);
                    Route::post('/', [ClubActivityParticipantController::class, 'store']);
                    Route::post('/invite', [ClubActivityParticipantController::class, 'invite']);
                    Route::put('/{participantId}', [ClubActivityParticipantController::class, 'update']);
                    Route::delete('/{participantId}', [ClubActivityParticipantController::class, 'destroy']);
                    Route::post('/{participantId}/approve', [ClubActivityParticipantController::class, 'approve']);
                    Route::post('/{participantId}/reject', [ClubActivityParticipantController::class, 'reject']);
                    Route::post('/{participantId}/accept-invite', [ClubActivityParticipantController::class, 'acceptInvite']);
                    Route::post('/{participantId}/decline-invite', [ClubActivityParticipantController::class, 'declineInvite']);
                    Route::post('/{participantId}/cancel', [ClubActivityParticipantController::class, 'cancel']);
                    Route::post('/{participantId}/withdraw', [ClubActivityParticipantController::class, 'withdraw']);
                });
            });

            Route::prefix('notifications')->group(function () {
                Route::get('/types', [ClubNotificationController::class, 'getNotificationTypes']);
                Route::get('/', [ClubNotificationController::class, 'index']);
                Route::post('/', [ClubNotificationController::class, 'store']);
                Route::post('/mark-read-all', [ClubNotificationController::class, 'markAllAsRead']);
                Route::get('/{notificationId}', [ClubNotificationController::class, 'show']);
                Route::put('/{notificationId}', [ClubNotificationController::class, 'update']);
                Route::delete('/{notificationId}', [ClubNotificationController::class, 'destroy']);
                Route::post('/{notificationId}/send', [ClubNotificationController::class, 'send']);
                Route::post('/{notificationId}/pin', [ClubNotificationController::class, 'togglePin']);
                Route::post('/{notificationId}/mark-read', [ClubNotificationController::class, 'markAsRead']);

                Route::prefix('{notificationId}/recipients')->group(function () {
                    Route::get('/', [ClubNotificationRecipientController::class, 'index']);
                    Route::post('/', [ClubNotificationRecipientController::class, 'store']);
                    Route::get('/read', [ClubNotificationRecipientController::class, 'getRead']);
                    Route::get('/unread', [ClubNotificationRecipientController::class, 'getUnread']);
                });
            });

            Route::prefix('fund-collections')->group(function () {
                Route::get('/', [ClubFundCollectionController::class, 'index']);
                Route::post('/', [ClubFundCollectionController::class, 'store']);
                Route::get('/my-collections', [ClubFundCollectionController::class, 'getMyCollections']);
                Route::get('/qr-codes', [ClubFundCollectionController::class, 'listQrCodes']);
                Route::post('/qr-codes', [ClubFundCollectionController::class, 'createQrCode']);
                Route::delete('/qr-codes/main', [ClubFundCollectionController::class, 'destroyMainQrCode']);
                Route::delete('/qr-codes/{qrCodeId}', [ClubFundCollectionController::class, 'destroyQrCode']);
                Route::get('/{collectionId}', [ClubFundCollectionController::class, 'show']);
                Route::put('/{collectionId}', [ClubFundCollectionController::class, 'update']);
                Route::delete('/{collectionId}', [ClubFundCollectionController::class, 'destroy']);
                Route::get('/{collectionId}/qr-code', [ClubFundCollectionController::class, 'getQrCode']);
                Route::post('/{collectionId}/remind/{userId}', [ClubFundCollectionController::class, 'remind']);

                Route::prefix('{collectionId}/contributions')->group(function () {
                    Route::get('/', [ClubFundContributionController::class, 'index']);
                    Route::post('/receipt', [ClubFundContributionController::class, 'store']);
                    Route::post('/mark-paid', [ClubFundContributionController::class, 'markMemberPaid']);
                    Route::get('/{contributionId}', [ClubFundContributionController::class, 'show']);
                    Route::post('/{contributionId}/confirm', [ClubFundContributionController::class, 'confirm']);
                    Route::post('/{contributionId}/reject', [ClubFundContributionController::class, 'reject']);
                });
            });

            Route::prefix('expenses')->group(function () {
                Route::get('/', [ClubExpenseController::class, 'index']);
                Route::post('/', [ClubExpenseController::class, 'store']);
                Route::get('/statistics', [ClubExpenseController::class, 'getStatistics']);
                Route::get('/{expenseId}', [ClubExpenseController::class, 'show']);
                Route::put('/{expenseId}', [ClubExpenseController::class, 'update']);
                Route::delete('/{expenseId}', [ClubExpenseController::class, 'destroy']);
            });

            Route::prefix('monthly-fees')->group(function () {
                Route::get('/', [ClubMonthlyFeeController::class, 'index']);
                Route::post('/', [ClubMonthlyFeeController::class, 'store']);
                Route::get('/{feeId}', [ClubMonthlyFeeController::class, 'show']);
                Route::put('/{feeId}', [ClubMonthlyFeeController::class, 'update']);
                Route::delete('/{feeId}', [ClubMonthlyFeeController::class, 'destroy']);
            });

            Route::prefix('monthly-fee-payments')->group(function () {
                Route::get('/', [ClubMonthlyFeePaymentController::class, 'index']);
                Route::post('/', [ClubMonthlyFeePaymentController::class, 'store']);
                Route::get('/statistics', [ClubMonthlyFeePaymentController::class, 'getStatistics']);
                Route::get('/{paymentId}', [ClubMonthlyFeePaymentController::class, 'show']);
                Route::get('/member/{memberId}', [ClubMonthlyFeePaymentController::class, 'getMemberPayments']);
            });

            // Sân nhà (club_competition_locations) — public GET, canManage cho CRUD
            Route::prefix('home-courts')->group(function () {
                Route::get('/', [ClubHomeCourtController::class, 'index']);
                Route::post('/', [ClubHomeCourtController::class, 'store']);
                Route::match(['put', 'patch'], '/{homeCourtId}', [ClubHomeCourtController::class, 'update']);
                Route::delete('/{homeCourtId}', [ClubHomeCourtController::class, 'destroy']);
            });

            Route::post('/mini-tournaments', [ClubMiniTournamentController::class, 'store']);
            Route::match(['put', 'patch'], '/mini-tournaments/{miniTournamentId}', [ClubMiniTournamentController::class, 'update']);

            Route::prefix('tournaments')->group(function () {
                Route::get('/', [ClubTournamentController::class, 'index']);
                Route::post('/', [ClubTournamentController::class, 'store']);
                Route::get('/{tournamentId}', [ClubTournamentController::class, 'show']);
                Route::match(['put', 'patch'], '/{tournamentId}', [ClubTournamentController::class, 'update']);
                Route::delete('/{tournamentId}', [ClubTournamentController::class, 'destroy']);
                Route::post('/{tournamentId}/participants/{participantId}/check-in', [ClubTournamentController::class, 'markCheckIn']);
                Route::post('/{tournamentId}/participants/{participantId}/absent', [ClubTournamentController::class, 'markAbsent']);
            });
        });
    });

    Route::match(['get', 'post'], '/home', [HomeController::class, 'index']);
    Route::get('/leaderboard', [LeaderboardController::class, 'getLeaderboard']);
    Route::match(['get', 'post'], '/locations', [LocationController::class, 'index']);
    // search geocoding
    Route::get('/search-location', [UserController::class, 'searchLocation']);
    Route::get('/location-detail', [UserController::class, 'detailGooglePlace']);
    // Mini Tournament Routes
    Route::prefix('mini-tournaments')->group(function (): void {
        Route::match(['get', 'post'], '/search', [MiniTournamentSearchController::class, 'search']);
        Route::match(['get', 'post'], '/index', [MiniTournamentController::class, 'index']);
        Route::post('/store', [MiniTournamentController::class, 'store']);
        // Các route có nhiều segment phải khai báo trước GET /{id} để tránh match nhầm / 405 Method Not Allowed
        Route::post('/{tournamentId}/recurrence-series/cancel', [MiniTournamentController::class, 'cancelRecurrenceSeries']);
        Route::post('/{miniTournamentId}/participants/{participantId}/mark-check-in', [MiniTournamentController::class, 'markParticipantCheckIn']);
        Route::post('/{miniTournamentId}/participants/{participantId}/mark-absent', [MiniTournamentController::class, 'markParticipantAbsent']);
        Route::post('/{miniTournamentId}/participants/mark-check-in-all', [MiniTournamentController::class, 'markCheckInAll']);
        Route::post('/{miniTournamentId}/participants/mark-absent-all', [MiniTournamentController::class, 'markAbsentAll']);
        Route::post('/{miniTournamentId}/participants/{participantId}/admin-confirm', [MiniParticipantController::class, 'adminConfirm']);
        Route::post('/{miniTournamentId}/participants/{participantId}/modify-avatar', [MiniParticipantController::class, 'modifyAvatar']);

        // Round Robin session endpoints (gộp lưu nhóm + sinh lịch)
        Route::put('/{id}/start-session', [MiniTournamentController::class, 'startSession']);
        Route::get('/{id}/schedule', [MiniTournamentController::class, 'getSchedule']);
        Route::get('/{id}/leaderboard', [MiniTournamentController::class, 'getLeaderboard']);
        Route::post('/{id}/mark-absent-player', [MiniTournamentController::class, 'markAbsentPlayer']);

        Route::get('/{id}', [MiniTournamentController::class, 'show'])->whereNumber('id');
        Route::post('/update/{id}', [MiniTournamentController::class, 'update']);
        Route::post('/delete/{id}', [MiniTournamentController::class, 'destroy']);

        // Mini Tournament Payment Routes
        Route::get('/{id}/payments', [MiniTournamentPaymentController::class, 'index']);
        Route::post('/{id}/pay', [MiniTournamentPaymentController::class, 'pay']);
        Route::match(['get', 'post'], '/{id}/my-payment', [MiniTournamentPaymentController::class, 'myPayment']);
        Route::post('/{id}/payments/{participant_id}/mark-paid', [MiniTournamentPaymentController::class, 'markPaid']);
        Route::post('/{id}/payments/mark-paid-all', [MiniTournamentPaymentController::class, 'markPaidAll']);
        Route::post('/{id}/payments/confirm/{participant_id}', [MiniTournamentPaymentController::class, 'confirm']);
        Route::post('/{id}/payments/reject/{participant_id}', [MiniTournamentPaymentController::class, 'reject']);
        Route::post('/{id}/payments/remind/{participant_id}', [MiniTournamentPaymentController::class, 'remind']);
        Route::post('/{id}/payments/remind-all', [MiniTournamentPaymentController::class, 'remindAll']);

        // Guest Routes
        Route::get('/{id}/guests', [GuestController::class, 'index']);
        Route::post('/{id}/guests', [GuestController::class, 'store']);
        Route::get('/{id}/guaranteed-guests', [GuestController::class, 'guaranteedGuests']);
        Route::get('/{id}/guarantor-candidates', [GuestController::class, 'guarantorCandidates']);
        Route::get('/{id}/guarantor-guests/{userId}', [GuestController::class, 'guarantorGuests']);
        Route::post('/{id}/guests/confirm/{participantId}', [GuestController::class, 'confirmGuest']);
        Route::post('/{id}/guests/{participantId}/guarantor-check-in', [GuestController::class, 'guarantorCheckIn']);
        Route::post('/{id}/guests/{participantId}/mark-check-in', [GuestController::class, 'markGuestCheckIn']);
        Route::post('/{id}/guests/{participantId}/mark-absent', [GuestController::class, 'markGuestAbsent']);

        // Mini Tournament V2 — Đợt 1 (Tách 4 phần lưu riêng: Kèo, Người chơi, Sổ tiền/Hoàn tiền, Trận)
        Route::middleware('idempotent')->group(function (): void {
            // Nhóm A: Vòng đời, Chuỗi, Giao việc, Tách info/fee/branding
            Route::patch('/{id}/info', [MiniTournamentLifecycleController::class, 'updateInfo'])->whereNumber('id');
            Route::match(['patch', 'post'], '/{id}/fee', [MiniTournamentLifecycleController::class, 'updateFee'])->whereNumber('id');
            Route::match(['patch', 'post'], '/{id}/branding', [MiniTournamentLifecycleController::class, 'updateBranding'])->whereNumber('id');
            Route::post('/{id}/publish', [MiniTournamentLifecycleController::class, 'publish'])->whereNumber('id');
            Route::post('/{id}/unpublish', [MiniTournamentLifecycleController::class, 'unpublish'])->whereNumber('id');
            Route::post('/{id}/start', [MiniTournamentLifecycleController::class, 'startSessionV2'])->whereNumber('id');
            Route::post('/{id}/close-session', [MiniTournamentLifecycleController::class, 'closeSession'])->whereNumber('id');
            Route::post('/{id}/close', [MiniTournamentLifecycleController::class, 'closeSession'])->whereNumber('id');
            Route::post('/{id}/reopen-session', [MiniTournamentLifecycleController::class, 'reopenSession'])->whereNumber('id');
            Route::post('/{id}/reopen', [MiniTournamentLifecycleController::class, 'reopenSession'])->whereNumber('id');
            Route::post('/{id}/cancel', [MiniTournamentLifecycleController::class, 'cancel'])->whereNumber('id');
            Route::match(['put', 'patch'], '/{id}/duties', [MiniTournamentLifecycleController::class, 'updateUserDuties'])->whereNumber('id');
            Route::patch('/{id}/delegation', [MiniTournamentLifecycleController::class, 'updateDelegation'])->whereNumber('id');
            Route::patch('/{id}/settings', [MiniTournamentLifecycleController::class, 'updateSettings'])->whereNumber('id');

            // Nhóm B: Người chơi, Dự bị, Có mặt, Rời kèo, Batch Guests & Hoàn tác
            Route::post('/{id}/leave', [MiniParticipantV2Controller::class, 'leave'])->whereNumber('id');
            Route::post('/{id}/withdraw', [MiniParticipantV2Controller::class, 'withdraw'])->whereNumber('id');
            Route::post('/{id}/guests/batch', [MiniParticipantV2Controller::class, 'batchAddGuests'])->whereNumber('id');
            Route::post('/{id}/participants/batch-action', [MiniParticipantV2Controller::class, 'batchAction'])->whereNumber('id');
            Route::post('/{id}/participants/undo', [MiniParticipantV2Controller::class, 'undo'])->whereNumber('id');
            Route::post('/{id}/participants/{pid}/promote', [MiniParticipantV2Controller::class, 'promote'])->whereNumber(['id', 'pid']);
            Route::post('/{id}/participants/{pid}/admit', [MiniParticipantV2Controller::class, 'promote'])->whereNumber(['id', 'pid']);
            Route::patch('/{id}/participants/{pid}/attendance', [MiniParticipantV2Controller::class, 'updateAttendance'])->whereNumber(['id', 'pid']);
            Route::patch('/{id}/participants/{pid}/event-profile', [MiniParticipantV2Controller::class, 'updateEventProfile'])->whereNumber(['id', 'pid']);
            Route::delete('/{id}/participants/{pid}', [MiniParticipantV2Controller::class, 'remove'])->whereNumber(['id', 'pid']);

            // Nhóm C: Sổ tiền & Khoản hoàn độc lập (giữ nút Từ chối ảnh CK)
            Route::post('/{id}/ledger/record-payment', [MiniTournamentLedgerController::class, 'recordPayment'])->whereNumber('id');
            Route::post('/{id}/ledger/undo', [MiniTournamentLedgerController::class, 'undo'])->whereNumber('id');
            Route::post('/{id}/ledger/exempt', [MiniTournamentLedgerController::class, 'exempt'])->whereNumber('id');
            Route::post('/{id}/ledger/revert-payment/{paymentId}', [MiniTournamentLedgerController::class, 'revertPayment'])->whereNumber(['id', 'paymentId']);
            Route::post('/{id}/ledger/approve-transfer/{paymentId}', [MiniTournamentLedgerController::class, 'approveTransfer'])->whereNumber(['id', 'paymentId']);
            Route::post('/{id}/ledger/reject-transfer/{paymentId}', [MiniTournamentLedgerController::class, 'rejectTransfer'])->whereNumber(['id', 'paymentId']);
            Route::post('/{id}/ledger/approve-all-transfers', [MiniTournamentLedgerController::class, 'approveAllTransfers'])->whereNumber('id');
            Route::post('/{id}/ledger/recalculate-split', [MiniTournamentLedgerController::class, 'recalculateSplit'])->whereNumber('id');
            Route::post('/{id}/payments/reprice', [MiniTournamentLedgerController::class, 'recalculateSplit'])->whereNumber('id');
            Route::post('/{id}/ledger/settle-balance/{paymentId}', [MiniTournamentLedgerController::class, 'settleBalance'])->whereNumber(['id', 'paymentId']);
            Route::post('/{id}/ledger/remind', [MiniTournamentLedgerController::class, 'remind'])->whereNumber('id');
            Route::post('/{id}/ledger/share-to-chat', [MiniTournamentLedgerController::class, 'shareToChat'])->whereNumber('id');
            Route::post('/{id}/payments/share-to-chat', [MiniTournamentLedgerController::class, 'shareToChat'])->whereNumber('id');
            Route::post('/{id}/refunds', [MiniTournamentLedgerController::class, 'createRefund'])->whereNumber('id');
            Route::patch('/{id}/refunds/{refundId}', [MiniTournamentLedgerController::class, 'resolveRefund'])->whereNumber(['id', 'refundId']);
            Route::post('/{id}/refunds/{refundId}/resolve', [MiniTournamentLedgerController::class, 'resolveRefund'])->whereNumber(['id', 'refundId']);

            // Nhóm D: Màn 5 (xem trước lịch), Màn 7 (save-v2 dùng participant_id), huỷ hàng loạt, hoàn tác
            Route::post('/{id}/matches/save-v2', [MiniMatchV2Controller::class, 'saveMatch'])->whereNumber('id');
            Route::post('/{id}/matches/batch-cancel', [MiniMatchV2Controller::class, 'batchCancel'])->whereNumber('id');
            Route::post('/{id}/matches/undo', [MiniMatchV2Controller::class, 'undo'])->whereNumber('id');
            Route::post('/{id}/reschedule-remaining', [MiniMatchV2Controller::class, 'rescheduleRemaining'])->whereNumber('id');
        });

        Route::post('/{id}/schedule/preview', [MiniMatchV2Controller::class, 'schedulePreview'])->whereNumber('id');
        Route::get('/{id}/series', [MiniTournamentLifecycleController::class, 'series'])->whereNumber('id');
        Route::get('/{id}/audit-logs', [MiniTournamentLifecycleController::class, 'auditLogs'])->whereNumber('id');
        Route::get('/{id}/ledger', [MiniTournamentLedgerController::class, 'ledger'])->whereNumber('id');
    });
    // Tournament Templates
    Route::prefix('tournament-templates')->group(function (): void {
        Route::get('/', [TournamentTemplateController::class, 'index']);
        Route::post('/', [TournamentTemplateController::class, 'store']);
        Route::post('/{id}', [TournamentTemplateController::class, 'update']);
        Route::delete('/{id}', [TournamentTemplateController::class, 'destroy']);
    });
    // Mini Tournament Templates
    Route::prefix('mini-tournament-templates')->group(function (): void {
        Route::get('/', [MiniTournamentTemplateController::class, 'index']);
        Route::post('/', [MiniTournamentTemplateController::class, 'store']);
        Route::post('/{id}', [MiniTournamentTemplateController::class, 'update']);
        Route::delete('/{id}', [MiniTournamentTemplateController::class, 'destroy']);
    });
    // Mini Participant Routes
    Route::prefix('mini-participants')->group(function (): void {
        Route::post('/candidates/{miniTournamentId}', [MiniParticipantCandidateController::class, 'candidates'])->whereNumber('miniTournamentId');
        Route::match(['get', 'post'], '/index/{miniTournamentId}', [MiniParticipantController::class, 'index']);
        Route::post('/join/{miniTournamentId}', [MiniParticipantController::class, 'join']);
        Route::post('/confirm/{participantId}', [MiniParticipantController::class, 'confirm']);
        Route::post('accept/{participantId}', [MiniParticipantController::class, 'acceptInvite']);
        Route::post('decline/{participantId}', [MiniParticipantController::class, 'declineInvite']);
        Route::post('/invite/{miniTournamentId}', [MiniParticipantController::class, 'invite']);
        Route::post('/invite-friends/{miniTournamentId}', [MiniParticipantController::class, 'inviteFriends']);
        Route::post('/delete/{participantId}', [MiniParticipantController::class, 'delete']);
        Route::post('/delete-all', [MiniParticipantController::class, 'deleteAll']);
        Route::post('/confirm-all', [MiniParticipantController::class, 'confirmAll']);
        Route::post('/delete-staff/{staffId}', [MiniParticipantController::class, 'deleteStaff']);
        Route::post('/self/check-in/{miniTournamentId}', [MiniParticipantController::class, 'selfCheckIn']);
        Route::post('/self/absent/{miniTournamentId}', [MiniParticipantController::class, 'selfMarkAbsent']);
        Route::post('/{miniTournamentId}/participants/{participantId}/admin-confirm', [MiniParticipantController::class, 'adminConfirm']);
    });
    // Mini Match Routes
    Route::prefix('mini-matches')->group(function (): void {
        Route::match(['get', 'post'], '/index/{miniTournamentId}', [MiniMatchController::class, 'index']);
        Route::get('/{matchId}', [MiniMatchController::class, 'show']);
        Route::post('/save/{miniTournamentId}', [MiniMatchController::class, 'save']);
        Route::post('/store/{miniTournamentId}', [MiniMatchController::class, 'store']);
        Route::post('/update/{matchId}', [MiniMatchController::class, 'update']);
        Route::post('/add-set/{matchId}', [MiniMatchController::class, 'addSetResult']);
        Route::delete('/delete-set/{matchId}/{setNumber}', [MiniMatchController::class, 'deleteSetResult']);
        Route::match(['delete', 'post'], '/delete', [MiniMatchController::class, 'destroy']);
        // Xác nhận kết quả (QR Code)
        Route::get('/{matchId}/generate-qr', [MiniMatchController::class, 'generateQr']);
        Route::post('/confirm-result/{matchId}', [MiniMatchController::class, 'confirmResult']);
        // Trình lọc trận đấu
        Route::match(['get', 'post'], '/list-match', [MiniMatchController::class, 'listMiniMatch']);

        // Mini Match V2 — Đợt 1 (Chấm điểm linh hoạt, match_version, báo sai điểm, đổi người)
        Route::middleware('idempotent')->group(function (): void {
            Route::post('/{matchId}/score', [MiniMatchV2Controller::class, 'score'])->whereNumber('matchId');
            Route::post('/{matchId}/report-score', [MiniMatchV2Controller::class, 'reportScore'])->whereNumber('matchId');
            Route::post('/{matchId}/dispute', [MiniMatchV2Controller::class, 'reportScore'])->whereNumber('matchId');
            Route::post('/{matchId}/swap-player', [MiniMatchV2Controller::class, 'swapPlayer'])->whereNumber('matchId');
        });
    });

    Route::prefix('send-message')->group(function () {
        Route::prefix('mini-tournament')->group(function () {
            Route::post('/{tournamentId}', [SendMessageController::class, 'storeMessageMiniTour']);
            Route::match(['get', 'post'], '/index/{tournamentId}', [SendMessageController::class, 'getMessagesMiniTour']);
        });
        Route::prefix('tournament')->group(function () {
            Route::post('/{tournamentId}', [SendMessageController::class, 'storeMessageTour']);
            Route::match(['get', 'post'], '/index/{tournamentId}', [SendMessageController::class, 'getMessagesTour']);
        });
    });

    Route::prefix('mini-tournaments')->group(function () {
        Route::post('/{miniTournamentId}/participants/{participantId}/modify-score', [MiniParticipantController::class, 'modifyScore']);
        Route::post('/{miniTournamentId}/participants/{participantId}/modify-gender', [MiniParticipantController::class, 'modifyGender']);

        // Player pairs for fixed pairing
        Route::get('/{miniTournamentId}/player-pairs', [MiniTournamentController::class, 'getPlayerPairs']);
        Route::post('/{miniTournamentId}/player-pairs', [MiniTournamentController::class, 'createPlayerPair']);
        Route::delete('/{miniTournamentId}/player-pairs/{pairId}', [MiniTournamentController::class, 'deletePlayerPair']);

        // Lấy danh sách sân (court_number) đã được gán cho các trận đấu trong mini tournament
        Route::match(['get', 'post'], '/{miniTournamentId}/mini-matches/assigned-courts', [MiniMatchController::class, 'getAssignedCourts']);
    });

    Route::prefix('match-suggestions')->group(function () {
        Route::post('/mini-tournaments/{miniTournamentId}/generate', [MatchSuggestionController::class, 'generate']);
        Route::post('/mini-tournaments/{miniTournamentId}/regenerate', [MatchSuggestionController::class, 'regenerate']);
    });

    Route::prefix('messages')->group(function () {
        Route::match(['get', 'post'], '/conversation/{userId}', [MessageController::class, 'getConversation']);
        Route::post('/store', [MessageController::class, 'store']);
        Route::post('/mark-as-read/{senderId}', [MessageController::class, 'markConversationAsRead']);
    });

    // Unified Chat, Conversations, Blocks, Reports
    Route::prefix('chat')->group(function () {
        Route::prefix('conversations')->group(function () {
            Route::post('/dm', [ConversationController::class, 'startDm']);
            Route::post('/group', [ConversationController::class, 'getGroupConversation']);
            Route::get('/{id}', [ConversationController::class, 'show']);
            Route::get('/{id}/messages', [ConversationController::class, 'getMessages']);
            Route::post('/{id}/messages', [ConversationController::class, 'sendMessage']);
            Route::post('/{id}/read', [ConversationController::class, 'markAsRead']);
            Route::match(['post', 'put', 'patch'], '/{id}/mute', [ConversationController::class, 'toggleMute']);
        });

        Route::prefix('users')->group(function () {
            Route::get('/search', [ChatRecentSearchController::class, 'searchUsers']);
            Route::get('/blocks', [UserBlockController::class, 'index']);
            Route::post('/{id}/block', [UserBlockController::class, 'block']);
            Route::delete('/{id}/unblock', [UserBlockController::class, 'unblock']);
        });

        Route::prefix('recent-searches')->group(function () {
            Route::get('/', [ChatRecentSearchController::class, 'index']);
            Route::post('/', [ChatRecentSearchController::class, 'store']);
            Route::delete('/', [ChatRecentSearchController::class, 'clear']);
            Route::delete('/{targetUserId}', [ChatRecentSearchController::class, 'destroy'])->whereNumber('targetUserId');
        });

        Route::prefix('shortcuts')->group(function () {
            Route::get('/matches', [ChatShortcutController::class, 'matches']);
            Route::get('/tournaments', [ChatShortcutController::class, 'tournaments']);
            Route::get('/players', [ChatShortcutController::class, 'players']);
            Route::get('/clubs', [ChatShortcutController::class, 'clubs']);
        });

        Route::post('/reports', [ChatReportController::class, 'store']);
    });

    // Unified Inbox (All, Messages, Alerts, Strangers, Unread-count, Read-all)
    Route::prefix('inbox')->group(function () {
        Route::get('/', [InboxController::class, 'index']);
        Route::get('/strangers', [InboxController::class, 'strangers']);
        Route::get('/unread-count', [InboxController::class, 'unreadCount']);
        Route::post('/read-all', [InboxController::class, 'markAllAsRead']);
    });

    Route::prefix('competition-locations')->group(function () {
        Route::match(['get', 'post'], '/index', [CompetitionLocationController::class, 'index']);
        Route::get('/{id}/events', [CompetitionLocationController::class, 'events']);
        Route::get('/{id}/home-clubs', [CompetitionLocationController::class, 'homeClubs']);
        Route::post('/{id}/toggle-save', [CompetitionLocationController::class, 'toggleSave']);
    });

    Route::prefix('follows')->group(function () {
        Route::match(['get', 'post'], '/index', [FollowController::class, 'index']);
        Route::post('/store', [FollowController::class, 'store']);
        Route::match(['delete', 'post'], '/delete', [FollowController::class, 'destroy']);
        Route::match(['get', 'post'], '/list-friends', [FollowController::class, 'getFriends']);
    });

    Route::prefix('sports')->group(function () {
        Route::match(['get', 'post'], '/index', [SportController::class, 'index']);
        Route::post('/update/{id}', [SportController::class, 'update']);
    });
    Route::prefix('facilities')->group(function () {
        Route::get('/index', [FacilityController::class, 'index']);
    });

    Route::prefix('competition-location-yards')->group(function () {
        Route::get('/index', [CompetitionLocationYardController::class, 'index']);
    });
    // user_notification: thông báo riêng từng thành viên (Laravel notifications)
    Route::prefix('user-notifications')->group(function () {
        Route::match(['get', 'post'], '/index', [NotificationController::class, 'index']);
        Route::match(['get', 'post'], '/list', [NotificationController::class, 'index']);
        Route::post('/mark-as-read', [NotificationController::class, 'markAsRead']);
        Route::post('/delete', [NotificationController::class, 'delete']);
    });
    // Alias: api/notifications/* (để client gọi api/notifications/index hoặc api/notifications/list thay vì api/user-notifications/index)
    Route::prefix('notifications')->group(function () {
        Route::match(['get', 'post'], '/index', [NotificationController::class, 'index']);
        Route::match(['get', 'post'], '/list', [NotificationController::class, 'index']);
        Route::post('/mark-as-read', [NotificationController::class, 'markAsRead']);
        Route::post('/delete', [NotificationController::class, 'delete']);
    });
    Route::prefix('mini-tournament-notifications')->group(function () {
        Route::post('/subscribe/{miniTournamentId}', [MiniTournamentNotificationController::class, 'subscribe']);
        Route::post('/unsubscribe/{miniTournamentId}', [MiniTournamentNotificationController::class, 'unsubscribe']);
    });

    Route::prefix('map')->group(function () {
        Route::match(['get', 'post'], '/match', [MapController::class, 'getMatch']);
    });

    Route::prefix('banners')->group(function () {
        Route::post('/store', [BannerController::class, 'store']);
    });

    Route::prefix('sponsors')->group(function () {
        Route::get('/', [SponsorController::class, 'index']);
    });

    // Quick Match Routes
    Route::prefix('quick-matches')->group(function () {
        Route::post('/', [QuickMatchController::class, 'store']);
        Route::get('/{id}', [QuickMatchController::class, 'show']);
        Route::put('/{id}/score', [QuickMatchController::class, 'updateScore']);
        Route::post('/confirm/{qr_code}', [QuickMatchController::class, 'confirmViaQr']);
    });
    // QR scan — no auth required (app scans this endpoint to preview before confirming)
    Route::get('/quick-matches/qr/{qr_code}', [QuickMatchController::class, 'scanQr']);

    // Score Verification Routes
    Route::prefix('score-verifications')->group(function () {
        Route::post('/', [ScoreVerificationController::class, 'store']);
    });

    // User Settings Route
    Route::post('/user/settings', [AuthController::class, 'updateSettings']);
});

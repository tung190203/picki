<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Models\DispatchSession;
use App\Models\Tournament;
use App\Models\User;
use App\Services\Dispatch\DispatchActionService;
use App\Services\Dispatch\DispatchBoardService;
use App\Services\Dispatch\DispatchScoreValidator;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

class DispatchController extends Controller
{
    public function __construct(
        private DispatchBoardService $boardService,
        private DispatchActionService $actionService,
        private DispatchScoreValidator $scoreValidator,
    ) {}

    public function findSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tournament_id' => 'required|integer|exists:tournaments,id',
        ]);

        try {
            $session = $this->actionService->findSessionByTournament(
                (int) $validated['tournament_id'],
                $request->user()
            );
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($session, $session ? 'Tìm thấy phiên điều phối' : 'Chưa có phiên điều phối cho giải này');
    }

    public function createSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tournament_ids' => 'required|array|min:1',
            'tournament_ids.*' => 'required|integer|exists:tournaments,id',
            'name' => 'nullable|string|max:255',
            'force_new' => 'sometimes|boolean',
        ]);

        try {
            $session = $this->actionService->createSession(
                $validated['tournament_ids'],
                $request->user(),
                $validated['name'] ?? null,
                (bool) ($validated['force_new'] ?? false)
            );
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        $statusCode = $session->wasRecentlyCreated ? 201 : 200;
        $msg = $session->wasRecentlyCreated ? 'Tạo phiên điều phối thành công' : 'Mở lại phiên điều phối hiện có';

        return ResponseHelper::success($session, $msg, $statusCode);
    }

    public function simulate(Request $request, int $id): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        if (!$this->canAccessBtc($session, $request->user())) {
            return ResponseHelper::error('Chỉ BTC mới được truy cập màn điều phối.', 403);
        }

        $validated = $request->validate([
            'court_count' => 'sometimes|integer|min:1|max:99',
            'match_duration_minutes' => 'sometimes|integer|min:5|max:60',
            'start_time' => 'nullable|date',
        ]);

        $data = $this->boardService->simulateForSession(
            $session,
            (int) ($validated['court_count'] ?? $session->court_count),
            (int) ($validated['match_duration_minutes'] ?? $session->match_duration_minutes),
            isset($validated['start_time']) ? Carbon::parse($validated['start_time']) : null
        );

        return ResponseHelper::success($data);
    }

    public function applyScenario(Request $request, int $id): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);

        $validated = $request->validate([
            'scenario' => ['required', 'string', Rule::in(array_keys(DispatchSession::SCENARIO_LABELS))],
            'court_count' => 'sometimes|integer|min:1|max:99',
            'match_duration_minutes' => 'sometimes|integer|min:5|max:60',
            'court_configs' => 'sometimes|array',
            'court_configs.*.court_no' => 'required_with:court_configs|integer|min:1|max:99',
            'court_configs.*.name' => 'nullable|string|max:100',
            'court_configs.*.referee_user_id' => 'nullable|integer|exists:users,id',
        ]);

        try {
            $updated = $this->actionService->applyScenario($session, $validated, $request->user());
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($this->boardService->getBoardSnapshot($updated), 'Áp dụng kịch bản thành công');
    }

    public function board(Request $request, int $id): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        if (!$this->canAccessBtc($session, $request->user())) {
            return ResponseHelper::error('Chỉ BTC mới được mở màn điều phối.', 403);
        }

        $filterTournamentId = $request->filled('tournament_id') ? (int) $request->query('tournament_id') : null;

        return ResponseHelper::success($this->boardService->getBoardSnapshot($session, $filterTournamentId));
    }

    public function refereeCourt(Request $request, int $id): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        $courtNoOverride = null;
        if ($request->filled('court_no') && $this->canAccessBtc($session, $request->user())) {
            $courtNoOverride = (int) $request->query('court_no');
        }

        return ResponseHelper::success(
            $this->boardService->getRefereeCourtView($session, $request->user(), $courtNoOverride)
        );
    }

    public function logs(Request $request, int $id): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        if (!$this->canAccessBtc($session, $request->user())) {
            return ResponseHelper::error('Chỉ BTC mới được xem nhật ký điều phối.', 403);
        }

        $limit = max(1, min(200, (int) $request->query('limit', 50)));
        $logs = $session->logs()->limit($limit)->get()->map(fn ($l) => [
            'id' => $l->id,
            'time' => $l->created_at?->format('H:i'),
            'created_at' => $l->created_at?->toISOString(),
            'actor_name' => $l->actor_name,
            'event_type' => $l->event_type,
            'message' => $l->message,
            'court_no' => $l->court_no,
            'match_id' => $l->match_id,
        ])->values();

        return ResponseHelper::success($logs);
    }

    public function callNext(Request $request, int $id, int $courtNo): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        try {
            $data = $this->actionService->callNextMatch($session, $courtNo, $request->user());
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, "Đã gọi trận lên Sân {$courtNo}");
    }

    public function announce(Request $request, int $id, int $courtNo): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        try {
            $data = $this->actionService->announceCourt($session, $courtNo, $request->user());
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã ghi nhận phát loa');
    }

    public function moveUp(Request $request, int $id, int $matchId): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        try {
            $data = $this->actionService->moveMatchUp($session, $matchId, $request->user());
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã đưa trận lên đánh trước');
    }

    public function transferCourt(Request $request, int $id, int $matchId): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        $validated = $request->validate([
            'dest_court_no' => 'required|integer|min:1|max:99',
        ]);

        try {
            $data = $this->actionService->transferMatchToCourt($session, $matchId, (int) $validated['dest_court_no'], $request->user());
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã chuyển sân thành công');
    }

    public function startMatch(Request $request, int $id, int $matchId): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        try {
            $data = $this->actionService->startMatchByReferee($session, $matchId, $request->user());
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã bắt đầu trận đấu');
    }

    public function updateScore(Request $request, int $id, int $matchId): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        $validated = $request->validate([
            'score_a' => 'required|integer|min:0|max:99',
            'score_b' => 'required|integer|min:0|max:99',
        ]);

        try {
            $data = $this->actionService->updateLiveScore(
                $session,
                $matchId,
                (int) $validated['score_a'],
                (int) $validated['score_b'],
                $request->user()
            );
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Cập nhật điểm thành công');
    }

    public function pauseMatch(Request $request, int $id, int $matchId): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        try {
            $data = $this->actionService->pauseMatch($session, $matchId, $request->user());
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã tạm dừng trận đấu và lưu điểm');
    }

    public function resumeMatch(Request $request, int $id, int $matchId): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        try {
            $data = $this->actionService->resumeMatch($session, $matchId, $request->user());
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã tiếp tục trận đấu');
    }

    public function submitResult(Request $request, int $id, int $matchId): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        $validated = $request->validate([
            'score_a' => 'required|integer|min:0|max:99',
            'score_b' => 'required|integer|min:0|max:99',
            'note' => 'nullable|string|max:500',
        ]);

        try {
            $data = $this->actionService->submitResultByReferee(
                $session,
                $matchId,
                (int) $validated['score_a'],
                (int) $validated['score_b'],
                $validated['note'] ?? null,
                $request->user()
            );
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã gửi kết quả cho BTC');
    }

    public function reopenMatch(Request $request, int $id, int $matchId): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        try {
            $data = $this->actionService->reopenSubmittedMatch($session, $matchId, $request->user());
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã mở lại trận để sửa điểm');
    }

    public function confirmMatch(Request $request, int $id, int $matchId): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        $validated = $request->validate([
            'score_a' => 'nullable|integer|min:0|max:99',
            'score_b' => 'nullable|integer|min:0|max:99',
            'note' => 'nullable|string|max:500',
        ]);

        try {
            $data = $this->actionService->confirmMatchByBtc(
                $session,
                $matchId,
                isset($validated['score_a']) ? (int) $validated['score_a'] : null,
                isset($validated['score_b']) ? (int) $validated['score_b'] : null,
                $validated['note'] ?? null,
                $request->user()
            );
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'BTC đã chốt kết quả trận đấu');
    }

    public function confirmAll(Request $request, int $id): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);
        try {
            $data = $this->actionService->confirmAllPending($session, $request->user());
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã chốt tất cả trận chờ chốt');
    }

    public function validateScore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'score_a' => 'required|integer|min:0|max:99',
            'score_b' => 'required|integer|min:0|max:99',
            'target_points' => 'sometimes|integer|in:11,15,21',
            'win_by' => 'sometimes|integer|in:1,2',
            'team_a' => 'nullable|string|max:120',
            'team_b' => 'nullable|string|max:120',
        ]);

        $res = $this->scoreValidator->validate(
            (int) $validated['score_a'],
            (int) $validated['score_b'],
            (int) ($validated['target_points'] ?? 11),
            (int) ($validated['win_by'] ?? 2),
            $validated['team_a'] ?? 'Đội A',
            $validated['team_b'] ?? 'Đội B',
        );

        return ResponseHelper::success($res);
    }

    protected function canAccessBtc(DispatchSession $session, User $user): bool
    {
        if (User::isAppAdmin($user->id)) {
            return true;
        }
        $tournaments = Tournament::with('staff')->whereIn('id', $session->tournament_ids ?? [])->get();
        foreach ($tournaments as $t) {
            if ($t->hasOrganizerOrStaff($user->id)) {
                return true;
            }
        }

        return false;
    }

    protected function mapError(RuntimeException $e): JsonResponse
    {
        $msg = $e->getMessage();
        if (str_starts_with($msg, 'CONCURRENT_CONFIRMED:')) {
            $byName = substr($msg, strlen('CONCURRENT_CONFIRMED:'));

            return ResponseHelper::error("Trận này vừa được {$byName} cập nhật.", 409, ['error_code' => 'ALREADY_CONFIRMED']);
        }

        return match ($msg) {
            'FORBIDDEN' => ResponseHelper::error('Bạn không có quyền thực hiện thao tác này.', 403),
            'COURT_BUSY' => ResponseHelper::error('Sân hiện đang có trận thi đấu.', 409, ['error_code' => 'COURT_BUSY']),
            'NO_READY_MATCH' => ResponseHelper::error('Không có trận nào sẵn sàng trong hàng đợi sân này.', 409, ['error_code' => 'NO_READY_MATCH']),
            'ALREADY_FIRST' => ResponseHelper::error('Trận đấu đã đứng đầu hàng đợi.', 409),
            'MATCH_NOT_IN_QUEUE' => ResponseHelper::error('Không tìm thấy trận trong hàng đợi.', 404),
            'MATCH_PAUSED' => ResponseHelper::error('Trận đang tạm dừng, hãy bấm Đánh tiếp trước khi cập nhật điểm.', 409, ['error_code' => 'MATCH_PAUSED']),
            'ALREADY_CONFIRMED' => ResponseHelper::error('Trận đấu đã được BTC chốt kết quả.', 409, ['error_code' => 'ALREADY_CONFIRMED']),
            'NOT_PENDING_CONFIRMATION' => ResponseHelper::error('Trận đấu không ở trạng thái chờ chốt.', 409),
            'COURT_HAS_NEW_MATCH' => ResponseHelper::error('Sân đã có trận mới đang đánh, không thể sửa lại. Vui lòng báo BTC.', 409, ['error_code' => 'COURT_HAS_NEW_MATCH']),
            default => throw $e,
        };
    }
}

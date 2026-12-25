<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Models\Matches;
use App\Services\Mlp\MlpMatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class MlpMatchController extends Controller
{
    public function __construct(
        private MlpMatchService $mlpService,
    ) {}

    /**
     * GET /api/matches/{id}/mlp
     * Chi tiết trận cha MLP kèm 4 game (+ DB), đội hình 2 đội có giới tính & cảnh báo mềm, luật MLP.
     */
    public function show(int $id): JsonResponse
    {
        $match = Matches::with('tournamentType.tournament')->findOrFail($id);
        if (!$match->isMlp()) {
            return ResponseHelper::error('Trận đấu này không thuộc thể thức Đội MLP.', 422);
        }

        return ResponseHelper::success($this->mlpService->getMatchDetail($match));
    }

    /**
     * PUT /api/matches/{id}/games/{gameNo}/lineup
     * Lưu đội hình 2+2 cho 1 game con (hoặc thứ tự 4+4 cho DreamBreaker).
     */
    public function saveLineup(Request $request, int $id, int $gameNo): JsonResponse
    {
        $match = Matches::with('tournamentType.tournament')->findOrFail($id);
        if (!$match->hasScoringPermission($request->user()->id)) {
            return ResponseHelper::error('Bạn không có quyền cập nhật đội hình trận này.', 403);
        }

        $validated = $request->validate([
            'home_player_ids' => 'nullable|array',
            'away_player_ids' => 'nullable|array',
        ]);

        try {
            $data = $this->mlpService->saveGameLineup(
                $match,
                $gameNo,
                $validated['home_player_ids'] ?? [],
                $validated['away_player_ids'] ?? [],
                $request->user()
            );
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã lưu đội hình game ' . $gameNo);
    }

    /**
     * POST /api/matches/{id}/games/{gameNo}/events
     * Đẩy lô sự kiện chấm điểm game con (idempotent theo seq).
     */
    public function pushEvents(Request $request, int $id, int $gameNo): JsonResponse
    {
        $match = Matches::with('tournamentType.tournament')->findOrFail($id);
        if (!$match->hasScoringPermission($request->user()->id)) {
            return ResponseHelper::error('Bạn không có quyền chấm điểm trận này.', 403);
        }

        $validated = $request->validate([
            'events' => 'required|array|min:1',
            'events.*.seq' => 'required|integer|min:1',
            'events.*.event_type' => 'required|string|max:30',
            'events.*.payload' => 'nullable|array',
            'events.*.ts' => 'nullable|integer',
        ]);

        try {
            $data = $this->mlpService->pushGameEvents($match, $gameNo, $validated['events'], $request->user());
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã đồng bộ sự kiện game ' . $gameNo);
    }

    /**
     * POST /api/matches/{id}/mlp/save
     * Lưu điểm các game con (nhập tay từ popup web/app).
     */
    public function saveGames(Request $request, int $id): JsonResponse
    {
        $match = Matches::with('tournamentType.tournament')->findOrFail($id);
        if (!$match->hasScoringPermission($request->user()->id)) {
            return ResponseHelper::error('Bạn không có quyền nhập điểm trận này.', 403);
        }

        $validated = $request->validate([
            'games' => 'sometimes|array',
            'games.*.game_no' => 'required|integer|min:1|max:6',
            'games.*.game_type' => 'nullable|string|in:women,men,mixed,dreambreaker',
            'games.*.home_player_ids' => 'nullable|array',
            'games.*.away_player_ids' => 'nullable|array',
            'games.*.score_a' => 'nullable|integer|min:0',
            'games.*.score_b' => 'nullable|integer|min:0',
            'games.*.status' => 'nullable|string|in:pending,playing,done,skipped',
            'court' => 'nullable|integer|min:1',
            'court_id' => 'nullable|integer|exists:tournament_courts,id',
            'referee_id' => 'nullable|integer|exists:users,id',
        ]);

        $meta = array_intersect_key($validated, array_flip(['court', 'court_id', 'referee_id']));

        try {
            $data = $this->mlpService->saveGames($match, $validated['games'] ?? [], $request->user(), submitForConfirm: false, meta: $meta);
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã lưu kết quả các game MLP');
    }

    /**
     * POST /api/matches/{id}/mlp/submit
     * Trọng tài gửi toàn bộ kết quả trận cha MLP -> Chờ BTC xác nhận.
     */
    public function submit(Request $request, int $id): JsonResponse
    {
        $match = Matches::with('tournamentType.tournament')->findOrFail($id);
        if (!$match->hasScoringPermission($request->user()->id)) {
            return ResponseHelper::error('Bạn không có quyền gửi kết quả trận này.', 403);
        }

        $validated = $request->validate([
            'games' => 'sometimes|array',
            'court' => 'nullable|integer|min:1',
            'court_id' => 'nullable|integer|exists:tournament_courts,id',
            'referee_id' => 'nullable|integer|exists:users,id',
        ]);

        $meta = array_intersect_key($validated, array_flip(['court', 'court_id', 'referee_id']));

        try {
            $data = $this->mlpService->saveGames($match, $validated['games'] ?? [], $request->user(), submitForConfirm: true, meta: $meta);
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'Đã gửi kết quả trận MLP chờ BTC xác nhận');
    }

    /**
     * POST /api/matches/{id}/mlp/confirm
     * BTC xác nhận (hoặc sửa rồi xác nhận) trận cha MLP -> khóa toàn bộ game con.
     */
    public function confirm(Request $request, int $id): JsonResponse
    {
        $match = Matches::with('tournamentType.tournament')->findOrFail($id);
        $tournament = $match->tournamentType?->tournament;
        $user = $request->user();

        if (!$tournament || (!$tournament->hasOrganizerOrStaff($user->id) && !$user->is_super_admin)) {
            return ResponseHelper::error('Chỉ BTC mới được xác nhận kết quả trận MLP.', 403);
        }

        $validated = $request->validate([
            'games' => 'sometimes|array',
            'court' => 'nullable|integer|min:1',
            'court_id' => 'nullable|integer|exists:tournament_courts,id',
            'referee_id' => 'nullable|integer|exists:users,id',
        ]);

        $meta = array_intersect_key($validated, array_flip(['court', 'court_id', 'referee_id']));

        try {
            $data = $this->mlpService->confirmMatch($match, $validated['games'] ?? null, $user, meta: $meta);
        } catch (RuntimeException $e) {
            return $this->mapError($e);
        }

        return ResponseHelper::success($data, 'BTC đã xác nhận kết quả trận MLP');
    }

    private function mapError(RuntimeException $e): JsonResponse
    {
        return match ($e->getMessage()) {
            'MATCH_LOCKED' => ResponseHelper::error('Trận MLP đã được BTC xác nhận và khóa.', 409, ['error_code' => 'MATCH_LOCKED']),
            'ALREADY_CONFIRMED' => ResponseHelper::error('Trận MLP này đã được xác nhận trước đó.', 409, ['error_code' => 'ALREADY_CONFIRMED']),
            default => throw $e,
        };
    }
}

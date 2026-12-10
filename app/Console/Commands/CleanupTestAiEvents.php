<?php

namespace App\Console\Commands;

use App\Http\Controllers\Club\ClubActivityController;
use App\Models\Chat\Conversation;
use App\Models\Club\ClubGuest;
use App\Models\MiniTournament;
use App\Models\Tournament;
use App\Models\User;
use App\Models\UserAchievement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Xoá sạch các kèo (mini_tournaments) và giải (tournaments) do AI test tạo ra
 * (mặc định match theo prefix `[TEST AI]`) và khôi phục toàn bộ trạng thái cho
 * user thật & CLB như trước khi join:
 *
 * - Gỡ cup/star trong `user_achievements` (BXH CLB)
 * - Hoàn lại điểm VNDUPR (`user_sport_scores`) theo đúng delta từ `vndupr_history` bị xoá
 * - Tính lại `user_sport.total_matches` cho các user thật bị ảnh hưởng
 * - Dọn `club_guests` (giảm `play_count` hoặc xoá nếu không còn kèo/giải thật nào ở CLB)
 * - Xoá đoạn chat nhóm (`conversations`, `conversation_participants`, `chat_messages`) & thông báo liên quan
 * - Xoá cứng toàn bộ bảng con của giải & kèo (matches, results, teams, participants, payments, ...)
 * - Tuỳ chọn `--delete-guest-users`: xoá cứng tài khoản guest (`is_guest=1`) chỉ tồn tại trong các sự kiện test này
 *
 * Mặc định chạy ở chế độ DRY-RUN (chỉ xem trước). Phải truyền `--force` mới ghi vào DB.
 */
class CleanupTestAiEvents extends Command
{
    protected $signature = 'cleanup:test-ai-events
                            {--prefix=[TEST AI] : Tiền tố name của giải/kèo cần xoá (mặc định: [TEST AI])}
                            {--contains= : Tìm theo chuỗi bất kỳ nằm trong name (ưu tiên thay cho --prefix nếu truyền)}
                            {--tournament-ids= : Chỉ định trực tiếp danh sách tournament IDs (cách nhau bởi dấu phẩy)}
                            {--mini-ids= : Chỉ định trực tiếp danh sách mini_tournament IDs (cách nhau bởi dấu phẩy)}
                            {--delete-guest-users : Xoá cứng luôn các user guest (is_guest=1) chỉ thuộc các kèo/giải test này}
                            {--force : Thực thi xoá thật vào DB (không truyền = chỉ DRY-RUN)}';

    protected $description = 'Xoá kèo/giải test AI theo title và rollback hoàn toàn cup CLB, VNDUPR, total_matches, chat cho user thật';

    public function handle(): int
    {
        $isForce = (bool) $this->option('force');
        $deleteGuestUsers = (bool) $this->option('delete-guest-users');

        if (!$isForce) {
            $this->warn('=== [DRY-RUN] CHẾ ĐỘ XEM TRƯỚC — KHÔNG THAY ĐỔI DATABASE ===');
            $this->line('Thêm --force khi bạn đã kiểm tra kỹ danh sách bên dưới.');
            $this->newLine();
        } else {
            $this->error('=== [FORCE] ĐANG THỰC THI XOÁ & ROLLBACK DỮ LIỆU ===');
            $this->newLine();
        }

        // 1. Tìm tất cả giải & kèo khớp điều kiện (kể cả đã soft-delete để dọn sạch cup/history mồ côi)
        $tournaments = $this->findTargetTournaments();
        $miniTournaments = $this->findTargetMiniTournaments();

        if ($tournaments->isEmpty() && $miniTournaments->isEmpty()) {
            $this->info('Không tìm thấy giải đấu hoặc kèo đấu nào khớp điều kiện.');

            return Command::SUCCESS;
        }

        $tournamentIds = $tournaments->pluck('id')->map(fn ($id) => (int) $id)->all();
        $miniIds = $miniTournaments->pluck('id')->map(fn ($id) => (int) $id)->all();

        // 2. Gom toàn bộ ID bảng con & đối tượng bị ảnh hưởng
        $scope = $this->collectAffectedScope($tournaments, $miniTournaments, $tournamentIds, $miniIds);

        // 3. Hiển thị báo cáo chi tiết trước khi thực thi
        $this->renderPreview($tournaments, $miniTournaments, $scope, $deleteGuestUsers);

        if (!$isForce) {
            $this->newLine();
            $this->warn('[DRY-RUN] Chưa có thay đổi nào được ghi vào DB.');
            $this->line('Chạy lại với --force (và thêm --delete-guest-users nếu muốn xoá luôn tài khoản guest mồ côi).');

            return Command::SUCCESS;
        }

        // 4. Thực thi toàn bộ rollback + xoá trong 1 transaction nguyên tử
        $stats = DB::transaction(function () use ($tournamentIds, $miniIds, $scope, $deleteGuestUsers) {
            return $this->executeCleanup($tournamentIds, $miniIds, $scope, $deleteGuestUsers);
        });

        // 5. Xoá cache sau khi commit
        $this->clearCaches($tournamentIds, $scope['club_ids']);

        $this->newLine();
        $this->info('=== HOÀN TẤT ROLLBACK & XOÁ DỮ LIỆU TEST ===');
        $this->table(
            ['Hạng mục', 'Số lượng đã xử lý'],
            [
                ['Giải đấu (tournaments) đã xoá', $stats['tournaments_deleted']],
                ['Kèo đấu (mini_tournaments) đã xoá', $stats['mini_tournaments_deleted']],
                ['Cup/Star CLB (user_achievements) đã gỡ', $stats['achievements_deleted']],
                ['Lịch sử VNDUPR (vndupr_history) đã xoá', $stats['vndupr_history_deleted']],
                ['Lịch sử VNDUPR trận thật sau đó đã khớp lại', $stats['vndupr_history_rechained']],
                ['Điểm VNDUPR user thật đã hoàn lại', $stats['vndupr_scores_reverted']],
                ['user_sport.total_matches đã tính lại', $stats['total_matches_recalculated']],
                ['club_guests đã cập nhật / gỡ', $stats['club_guests_cleaned']],
                ['Phòng chat nhóm (conversations) đã xoá', $stats['conversations_deleted']],
                ['Thông báo (notifications) đã xoá', $stats['notifications_deleted']],
                ['Tài khoản Guest mồ côi đã xoá', $stats['guest_users_deleted']],
            ]
        );

        return Command::SUCCESS;
    }

    private function findTargetTournaments()
    {
        $explicitIds = $this->parseCsvIds($this->option('tournament-ids'));
        $explicitMiniIds = $this->parseCsvIds($this->option('mini-ids'));

        // Nếu user chỉ truyền --mini-ids mà không truyền --tournament-ids -> bỏ qua tournaments
        if (empty($explicitIds) && !empty($explicitMiniIds)) {
            return collect();
        }

        $query = Tournament::withTrashed()
            ->select(['id', 'name', 'club_id', 'sport_id', 'status', 'created_by', 'deleted_at']);

        if (!empty($explicitIds)) {
            $query->whereIn('id', $explicitIds);
        } else {
            $contains = $this->option('contains');
            $prefix = (string) $this->option('prefix');
            if ($contains !== null && $contains !== '') {
                $query->where('name', 'LIKE', '%' . $contains . '%');
            } else {
                $query->where('name', 'LIKE', $prefix . '%');
            }
        }

        return $query->orderBy('id')->get();
    }

    private function findTargetMiniTournaments()
    {
        $explicitMiniIds = $this->parseCsvIds($this->option('mini-ids'));
        $explicitTourIds = $this->parseCsvIds($this->option('tournament-ids'));

        if (empty($explicitMiniIds) && !empty($explicitTourIds)) {
            return collect();
        }

        $query = MiniTournament::withTrashed()
            ->select(['id', 'name', 'club_id', 'sport_id', 'status', 'created_by', 'deleted_at']);

        if (!empty($explicitMiniIds)) {
            $query->whereIn('id', $explicitMiniIds);
        } else {
            $contains = $this->option('contains');
            $prefix = (string) $this->option('prefix');
            if ($contains !== null && $contains !== '') {
                $query->where('name', 'LIKE', '%' . $contains . '%');
            } else {
                $query->where('name', 'LIKE', $prefix . '%');
            }
        }

        return $query->orderBy('id')->get();
    }

    private function collectAffectedScope($tournaments, $miniTournaments, array $tournamentIds, array $miniIds): array
    {
        $tournamentTypeIds = !empty($tournamentIds)
            ? DB::table('tournament_types')->whereIn('tournament_id', $tournamentIds)->pluck('id')->all()
            : [];

        $matchIds = !empty($tournamentTypeIds)
            ? DB::table('matches')->whereIn('tournament_type_id', $tournamentTypeIds)->pluck('id')->all()
            : [];

        $matchStageIds = (!empty($matchIds) && Schema::hasTable('match_stages'))
            ? DB::table('match_stages')->whereIn('match_id', $matchIds)->pluck('id')->all()
            : [];

        $teamIds = !empty($tournamentIds)
            ? DB::table('teams')->whereIn('tournament_id', $tournamentIds)->pluck('id')->all()
            : [];

        $groupIds = !empty($tournamentTypeIds)
            ? DB::table('groups')->whereIn('tournament_type_id', $tournamentTypeIds)->pluck('id')->all()
            : [];

        $miniMatchIds = !empty($miniIds)
            ? DB::table('mini_matches')->whereIn('mini_tournament_id', $miniIds)->pluck('id')->all()
            : [];

        $miniTeamIds = !empty($miniIds)
            ? DB::table('mini_teams')->whereIn('mini_tournament_id', $miniIds)->pluck('id')->all()
            : [];

        // Map match_id -> sport_id & mini_match_id -> sport_id để hoàn VNDUPR đúng bộ môn
        $tourSportMap = $tournaments->pluck('sport_id', 'id')->all();
        $miniSportMap = $miniTournaments->pluck('sport_id', 'id')->all();

        $typeToTourMap = !empty($tournamentTypeIds)
            ? DB::table('tournament_types')->whereIn('id', $tournamentTypeIds)->pluck('tournament_id', 'id')->all()
            : [];

        $matchToSportMap = [];
        if (!empty($matchIds)) {
            $matchRows = DB::table('matches')->whereIn('id', $matchIds)->get(['id', 'tournament_type_id']);
            foreach ($matchRows as $mr) {
                $tId = $typeToTourMap[$mr->tournament_type_id] ?? null;
                $matchToSportMap[$mr->id] = (int) ($tourSportMap[$tId] ?? 1);
            }
        }

        $stageToSportMap = [];
        if (!empty($matchStageIds)) {
            $stageRows = DB::table('match_stages')->whereIn('id', $matchStageIds)->get(['id', 'match_id']);
            foreach ($stageRows as $sr) {
                $stageToSportMap[$sr->id] = $matchToSportMap[$sr->match_id] ?? 1;
            }
        }

        $miniMatchToSportMap = [];
        if (!empty($miniMatchIds)) {
            $mmRows = DB::table('mini_matches')->whereIn('id', $miniMatchIds)->get(['id', 'mini_tournament_id']);
            foreach ($mmRows as $mmr) {
                $miniMatchToSportMap[$mmr->id] = (int) ($miniSportMap[$mmr->mini_tournament_id] ?? 1);
            }
        }

        // Tìm tất cả vndupr_history thuộc các trận test
        $vnduprRows = collect();
        if (!empty($matchIds) || !empty($matchStageIds) || !empty($miniMatchIds)) {
            $vnduprQuery = DB::table('vndupr_history');
            $vnduprQuery->where(function ($q) use ($matchIds, $matchStageIds, $miniMatchIds) {
                $first = true;
                if (!empty($matchIds)) {
                    $q->whereIn('match_id', $matchIds);
                    $first = false;
                }
                if (!empty($matchStageIds)) {
                    $first ? $q->whereIn('match_stage_id', $matchStageIds) : $q->orWhereIn('match_stage_id', $matchStageIds);
                    $first = false;
                }
                if (!empty($miniMatchIds)) {
                    $first ? $q->whereIn('mini_match_id', $miniMatchIds) : $q->orWhereIn('mini_match_id', $miniMatchIds);
                }
            });
            $vnduprRows = $vnduprQuery->get();
        }

        // Tính tổng delta VNDUPR theo (user_id, sport_id) và lưu chi tiết từng dòng bị xoá
        // để dịch lại (re-chain) các dòng vndupr_history thật đánh SAU trận test cho khớp liên tục.
        $vnduprDeltaByUserSport = [];
        $deletedVnduprEntriesByUserSport = [];
        foreach ($vnduprRows as $row) {
            $sportId = 1;
            if ($row->match_id && isset($matchToSportMap[$row->match_id])) {
                $sportId = $matchToSportMap[$row->match_id];
            } elseif ($row->match_stage_id && isset($stageToSportMap[$row->match_stage_id])) {
                $sportId = $stageToSportMap[$row->match_stage_id];
            } elseif ($row->mini_match_id && isset($miniMatchToSportMap[$row->mini_match_id])) {
                $sportId = $miniMatchToSportMap[$row->mini_match_id];
            }

            $key = $row->user_id . ':' . $sportId;
            $delta = (float) $row->score_after - (float) $row->score_before;
            $vnduprDeltaByUserSport[$key] = ($vnduprDeltaByUserSport[$key] ?? 0.0) + $delta;
            if (abs($delta) >= 0.0001) {
                $deletedVnduprEntriesByUserSport[$key][] = [
                    'id' => (int) $row->id,
                    'delta' => $delta,
                ];
            }
        }

        // Tìm tất cả user_achievements (cup/star CLB) thuộc các giải/kèo test
        $achievements = UserAchievement::query()
            ->where(function ($q) use ($tournamentIds, $miniIds) {
                if (!empty($tournamentIds)) {
                    $q->orWhere(fn ($sub) => $sub
                        ->where('event_type', UserAchievement::TYPE_TOURNAMENT)
                        ->whereIn('event_id', $tournamentIds)
                    );
                }
                if (!empty($miniIds)) {
                    $q->orWhere(fn ($sub) => $sub
                        ->where('event_type', UserAchievement::TYPE_MINI_TOURNAMENT)
                        ->whereIn('event_id', $miniIds)
                    );
                }
            })
            ->get();

        // Gom tất cả user_id có liên quan (cả thật lẫn guest)
        $allUserIds = collect()
            ->merge($tournaments->pluck('created_by'))
            ->merge($miniTournaments->pluck('created_by'))
            ->merge(!empty($tournamentIds) ? DB::table('participants')->whereIn('tournament_id', $tournamentIds)->pluck('user_id') : [])
            ->merge(!empty($tournamentIds) ? DB::table('tournament_staff')->whereIn('tournament_id', $tournamentIds)->pluck('user_id') : [])
            ->merge(!empty($miniIds) ? DB::table('mini_participants')->whereIn('mini_tournament_id', $miniIds)->pluck('user_id') : [])
            ->merge(!empty($miniIds) ? DB::table('mini_tournament_staff')->whereIn('mini_tournament_id', $miniIds)->pluck('user_id') : [])
            ->merge($vnduprRows->pluck('user_id'))
            ->merge($achievements->pluck('user_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $usersById = !empty($allUserIds)
            ? User::withTrashed()->whereIn('id', $allUserIds)->get(['id', 'full_name', 'email', 'is_guest'])->keyBy('id')
            : collect();

        $realUserIds = $usersById->filter(fn ($u) => !$u->is_guest)->keys()->map(fn ($id) => (int) $id)->values()->all();
        $guestUserIds = $usersById->filter(fn ($u) => (bool) $u->is_guest)->keys()->map(fn ($id) => (int) $id)->values()->all();

        // Gom club_ids bị ảnh hưởng
        $clubIds = collect()
            ->merge($tournaments->pluck('club_id'))
            ->merge($miniTournaments->pluck('club_id'))
            ->merge($achievements->pluck('club_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        // Gom sport_ids bị ảnh hưởng
        $sportIds = collect()
            ->merge($tournaments->pluck('sport_id'))
            ->merge($miniTournaments->pluck('sport_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        if (empty($sportIds)) {
            $sportIds = [1];
        }

        // Phòng chat nhóm liên quan
        $conversationIds = Conversation::query()
            ->where(function ($q) use ($tournamentIds, $miniIds) {
                if (!empty($tournamentIds)) {
                    $q->orWhere(fn ($sub) => $sub
                        ->where('type', Conversation::TYPE_TOURNAMENT)
                        ->whereIn('target_id', $tournamentIds)
                    );
                }
                if (!empty($miniIds)) {
                    $q->orWhere(fn ($sub) => $sub
                        ->where('type', Conversation::TYPE_MINI_TOURNAMENT)
                        ->whereIn('target_id', $miniIds)
                    );
                }
            })
            ->pluck('id')
            ->all();

        return [
            'tournament_type_ids' => $tournamentTypeIds,
            'match_ids' => $matchIds,
            'match_stage_ids' => $matchStageIds,
            'team_ids' => $teamIds,
            'group_ids' => $groupIds,
            'mini_match_ids' => $miniMatchIds,
            'mini_team_ids' => $miniTeamIds,
            'vndupr_history_ids' => $vnduprRows->pluck('id')->all(),
            'vndupr_delta_by_user_sport' => $vnduprDeltaByUserSport,
            'deleted_vndupr_entries_by_user_sport' => $deletedVnduprEntriesByUserSport,
            'achievements' => $achievements,
            'users_by_id' => $usersById,
            'real_user_ids' => $realUserIds,
            'guest_user_ids' => $guestUserIds,
            'club_ids' => $clubIds,
            'sport_ids' => $sportIds,
            'conversation_ids' => $conversationIds,
        ];
    }

    private function renderPreview($tournaments, $miniTournaments, array $scope, bool $deleteGuestUsers): void
    {
        if ($tournaments->isNotEmpty()) {
            $this->info("Giải đấu khớp điều kiện ({$tournaments->count()}):");
            $this->table(
                ['ID', 'Tên giải', 'Club ID', 'Status', 'Đã soft-delete?'],
                $tournaments->map(fn ($t) => [
                    $t->id,
                    mb_strimwidth((string) $t->name, 0, 55, '...'),
                    $t->club_id ?? '-',
                    $t->status,
                    $t->deleted_at ? 'Có' : 'Không',
                ])->all()
            );
        }

        if ($miniTournaments->isNotEmpty()) {
            $this->info("Kèo đấu khớp điều kiện ({$miniTournaments->count()}):");
            $this->table(
                ['ID', 'Tên kèo', 'Club ID', 'Status', 'Đã soft-delete?'],
                $miniTournaments->map(fn ($m) => [
                    $m->id,
                    mb_strimwidth((string) $m->name, 0, 55, '...'),
                    $m->club_id ?? '-',
                    $m->status,
                    $m->deleted_at ? 'Có' : 'Không',
                ])->all()
            );
        }

        $cupsCount = $scope['achievements']->where('is_cup', true)->count();
        $starsCount = $scope['achievements']->where('is_star', true)->count();

        $this->newLine();
        $this->info('Tổng quan dữ liệu sẽ được rollback / xoá:');
        $this->table(
            ['Hạng mục', 'Số lượng'],
            [
                ['Giải đấu (tournaments)', $tournaments->count()],
                ['Kèo đấu (mini_tournaments)', $miniTournaments->count()],
                ['Trận giải (matches)', count($scope['match_ids'])],
                ['Trận kèo (mini_matches)', count($scope['mini_match_ids'])],
                ['Thành tích CLB (user_achievements)', "{$scope['achievements']->count()} (Cups: {$cupsCount}, Stars: {$starsCount})"],
                ['Dòng lịch sử VNDUPR (vndupr_history)', count($scope['vndupr_history_ids'])],
                ['Phòng chat nhóm (conversations)', count($scope['conversation_ids'])],
                ['CLB bị ảnh hưởng', count($scope['club_ids']) . ' (' . implode(', ', $scope['club_ids']) . ')'],
                ['User THẬT sẽ được khôi phục nguyên trạng', count($scope['real_user_ids'])],
                ['User GUEST nằm trong sự kiện test', count($scope['guest_user_ids']) . ($deleteGuestUsers ? ' (sẽ xoá nếu mồ côi)' : ' (giữ nguyên, thêm --delete-guest-users để xoá)')],
            ]
        );

        if (!empty($scope['real_user_ids'])) {
            $this->newLine();
            $this->info('Chi tiết User THẬT sẽ được rollback:');
            $rows = [];
            foreach ($scope['real_user_ids'] as $uid) {
                $user = $scope['users_by_id']->get($uid);
                $userAchievements = $scope['achievements']->where('user_id', $uid);
                $deltas = [];
                foreach ($scope['vndupr_delta_by_user_sport'] as $key => $delta) {
                    [$u, $s] = explode(':', $key);
                    if ((int) $u === $uid && abs($delta) > 0.0001) {
                        $deltas[] = sprintf('sport#%d: %+.3f (sẽ trừ đi)', $s, $delta);
                    }
                }
                $rows[] = [
                    $uid,
                    $user?->full_name ?? '(unknown)',
                    $userAchievements->where('is_cup', true)->count(),
                    $userAchievements->where('is_star', true)->count(),
                    empty($deltas) ? '0' : implode('; ', $deltas),
                ];
            }
            $this->table(['User ID', 'Họ tên', 'Cup gỡ', 'Star gỡ', 'VNDUPR hoàn lại'], $rows);
        }
    }

    private function executeCleanup(array $tournamentIds, array $miniIds, array $scope, bool $deleteGuestUsers): array
    {
        $stats = [
            'tournaments_deleted' => 0,
            'mini_tournaments_deleted' => 0,
            'achievements_deleted' => 0,
            'vndupr_history_deleted' => 0,
            'vndupr_history_rechained' => 0,
            'vndupr_scores_reverted' => 0,
            'total_matches_recalculated' => 0,
            'club_guests_cleaned' => 0,
            'conversations_deleted' => 0,
            'notifications_deleted' => 0,
            'guest_users_deleted' => 0,
        ];

        // 1. Hoàn điểm VNDUPR & xoá vndupr_history của các trận test
        if (!empty($scope['vndupr_history_ids'])) {
            $stats['vndupr_history_deleted'] = DB::table('vndupr_history')
                ->whereIn('id', $scope['vndupr_history_ids'])
                ->delete();
        }

        foreach ($scope['vndupr_delta_by_user_sport'] as $key => $delta) {
            if (abs($delta) < 0.0001) {
                continue;
            }
            [$userId, $sportId] = array_map('intval', explode(':', $key));
            // Chỉ revert cho user thật (guest không cần hoặc sẽ xoá)
            if (!in_array($userId, $scope['real_user_ids'], true)) {
                continue;
            }

            $userSport = DB::table('user_sport')
                ->where('user_id', $userId)
                ->where('sport_id', $sportId)
                ->first();

            if (!$userSport) {
                continue;
            }

            $scoreRow = DB::table('user_sport_scores')
                ->where('user_sport_id', $userSport->id)
                ->where('score_type', 'vndupr_score')
                ->first();

            if ($scoreRow) {
                $reverted = max(0.0, round((float) $scoreRow->score_value - $delta, 3));
                DB::table('user_sport_scores')
                    ->where('id', $scoreRow->id)
                    ->update(['score_value' => $reverted, 'updated_at' => now()]);
                $stats['vndupr_scores_reverted']++;
            }

            // Dịch lại (re-chain) toàn bộ dòng vndupr_history thật đánh SAU các trận test của user này
            // để biểu đồ lịch sử điểm nối tiếp mượt mà, không bị nhảy cóc.
            $deletedEntries = $scope['deleted_vndupr_entries_by_user_sport'][$key] ?? [];
            if (!empty($deletedEntries)) {
                $minDeletedId = min(array_column($deletedEntries, 'id'));
                $subsequentRows = DB::table('vndupr_history')
                    ->where('user_id', $userId)
                    ->where('id', '>', $minDeletedId)
                    ->orderBy('id')
                    ->get();

                foreach ($subsequentRows as $subRow) {
                    $subSportId = $this->resolveSportIdForHistoryRow($subRow);
                    if ($subSportId !== $sportId) {
                        continue;
                    }

                    $shift = 0.0;
                    foreach ($deletedEntries as $delEntry) {
                        if ((int) $subRow->id > $delEntry['id']) {
                            $shift += $delEntry['delta'];
                        }
                    }

                    if (abs($shift) >= 0.0001) {
                        DB::table('vndupr_history')
                            ->where('id', $subRow->id)
                            ->update([
                                'score_before' => max(0.0, round((float) $subRow->score_before - $shift, 3)),
                                'score_after' => max(0.0, round((float) $subRow->score_after - $shift, 3)),
                                'updated_at' => now(),
                            ]);
                        $stats['vndupr_history_rechained']++;
                    }
                }
            }
        }

        // 2. Xoá cup & star CLB trong user_achievements
        $achievementIds = $scope['achievements']->pluck('id')->all();
        if (!empty($achievementIds)) {
            $stats['achievements_deleted'] = UserAchievement::whereIn('id', $achievementIds)->delete();
        }

        // 3. Xoá đoạn chat nhóm (conversations, conversation_participants, chat_messages)
        if (!empty($scope['conversation_ids'])) {
            if (Schema::hasTable('chat_messages')) {
                DB::table('chat_messages')->whereIn('conversation_id', $scope['conversation_ids'])->delete();
            }
            if (Schema::hasTable('conversation_participants')) {
                DB::table('conversation_participants')->whereIn('conversation_id', $scope['conversation_ids'])->delete();
            }
            $stats['conversations_deleted'] = DB::table('conversations')->whereIn('id', $scope['conversation_ids'])->delete();
        }

        // 4. Xoá Laravel notifications liên quan tới giải/kèo test
        if (Schema::hasTable('notifications') && (!empty($tournamentIds) || !empty($miniIds))) {
            $stats['notifications_deleted'] = $this->deleteRelatedNotifications($tournamentIds, $miniIds);
        }

        // 5. Xoá bảng con của Tournaments & xoá cứng Tournaments
        if (!empty($tournamentIds)) {
            $this->deleteWhereInIfExists('match_stage_members', 'match_stage_id', $scope['match_stage_ids']);
            $this->deleteWhereInIfExists('match_stages', 'match_id', $scope['match_ids']);
            $this->deleteWhereInIfExists('match_results', 'match_id', $scope['match_ids']);
            $this->deleteWhereInIfExists('matches', 'id', $scope['match_ids']);

            $this->deleteWhereInIfExists('pool_advancement_rules', 'tournament_type_id', $scope['tournament_type_ids']);
            $this->deleteWhereInIfExists('manual_tiebreaker_ranks', 'tournament_type_id', $scope['tournament_type_ids']);
            $this->deleteWhereInIfExists('team_rankings', 'tournament_type_id', $scope['tournament_type_ids']);
            $this->deleteWhereInIfExists('group_teams', 'group_id', $scope['group_ids']);
            $this->deleteWhereInIfExists('groups', 'tournament_type_id', $scope['tournament_type_ids']);

            $this->deleteWhereInIfExists('team_members', 'team_id', $scope['team_ids']);
            $this->deleteWhereInIfExists('teams', 'tournament_id', $tournamentIds);

            $this->deleteWhereInIfExists('tournament_types', 'tournament_id', $tournamentIds);
            $this->deleteWhereInIfExists('tournament_courts', 'tournament_id', $tournamentIds);
            $this->deleteWhereInIfExists('tournament_staff', 'tournament_id', $tournamentIds);
            $this->deleteWhereInIfExists('tournament_participant_payments', 'tournament_id', $tournamentIds);

            if (Schema::hasTable('tournament_fund_collections')) {
                $fundCollectionIds = DB::table('tournament_fund_collections')
                    ->whereIn('tournament_id', $tournamentIds)
                    ->pluck('id')
                    ->all();
                $this->deleteWhereInIfExists('tournament_fund_contributions', 'tournament_fund_collection_id', $fundCollectionIds);
                $this->deleteWhereInIfExists('tournament_fund_collections', 'tournament_id', $tournamentIds);
            }

            $this->deleteWhereInIfExists('tournament_messages', 'tournament_id', $tournamentIds);
            $this->deleteWhereInIfExists('participants', 'tournament_id', $tournamentIds);

            $stats['tournaments_deleted'] = DB::table('tournaments')->whereIn('id', $tournamentIds)->delete();
        }

        // 6. Xoá bảng con của MiniTournaments & xoá cứng MiniTournaments
        if (!empty($miniIds)) {
            $this->deleteWhereInIfExists('mini_match_results', 'mini_match_id', $scope['mini_match_ids']);
            $this->deleteWhereInIfExists('mini_matches', 'mini_tournament_id', $miniIds);

            $this->deleteWhereInIfExists('mini_team_members', 'mini_team_id', $scope['mini_team_ids']);
            $this->deleteWhereInIfExists('mini_teams', 'mini_tournament_id', $miniIds);

            $this->deleteWhereInIfExists('mini_tournament_staff', 'mini_tournament_id', $miniIds);
            $this->deleteWhereInIfExists('mini_participant_payments', 'mini_tournament_id', $miniIds);
            $this->deleteWhereInIfExists('mini_tournament_messages', 'mini_tournament_id', $miniIds);
            $this->deleteWhereInIfExists('mini_tournament_player_pairs', 'mini_tournament_id', $miniIds);
            $this->deleteWhereInIfExists('mini_tournament_sessions', 'mini_tournament_id', $miniIds);
            $this->deleteWhereInIfExists('mini_tournament_draft_reminders', 'mini_tournament_id', $miniIds);
            $this->deleteWhereInIfExists('mini_tournament_user_notifications', 'mini_tournament_id', $miniIds);
            $this->deleteWhereInIfExists('mini_recurring_schedules', 'mini_tournament_id', $miniIds);
            $this->deleteWhereInIfExists('club_expenses', 'mini_tournament_id', $miniIds);
            $this->deleteWhereInIfExists('club_activities', 'mini_tournament_id', $miniIds);
            $this->deleteWhereInIfExists('mini_participants', 'mini_tournament_id', $miniIds);

            $stats['mini_tournaments_deleted'] = DB::table('mini_tournaments')->whereIn('id', $miniIds)->delete();
        }

        // 7. Tính lại chính xác user_sport.total_matches cho các user thật bị ảnh hưởng
        foreach ($scope['real_user_ids'] as $userId) {
            foreach ($scope['sport_ids'] as $sportId) {
                $userSport = DB::table('user_sport')
                    ->where('user_id', $userId)
                    ->where('sport_id', $sportId)
                    ->first();

                if (!$userSport) {
                    continue;
                }

                $recomputed = $this->computeTotalMatches($userId, $sportId);
                DB::table('user_sport')
                    ->where('id', $userSport->id)
                    ->update(['total_matches' => $recomputed, 'updated_at' => now()]);
                $stats['total_matches_recalculated']++;
            }
        }

        // 8. Dọn club_guests bị ảnh hưởng (giảm play_count hoặc xoá nếu không còn sự kiện thật nào)
        if (!empty($scope['club_ids']) && Schema::hasTable('club_guests')) {
            $allAffectedUsers = array_unique(array_merge($scope['real_user_ids'], $scope['guest_user_ids']));
            if (!empty($allAffectedUsers)) {
                $clubGuestRows = ClubGuest::whereIn('club_id', $scope['club_ids'])
                    ->whereIn('user_id', $allAffectedUsers)
                    ->get();

                foreach ($clubGuestRows as $cg) {
                    $remaining = $this->countRemainingClubEventsForUser((int) $cg->club_id, (int) $cg->user_id);
                    $cgQuery = DB::table('club_guests')
                        ->where('club_id', (int) $cg->club_id)
                        ->where('user_id', (int) $cg->user_id);
                    if ($remaining === 0) {
                        $cgQuery->delete();
                    } else {
                        $cgQuery->update(['play_count' => $remaining, 'updated_at' => now()]);
                    }
                    $stats['club_guests_cleaned']++;
                }
            }
        }

        // 9. Tuỳ chọn: xoá cứng tài khoản Guest (is_guest=1) chỉ tồn tại trong các giải/kèo test này
        if ($deleteGuestUsers && !empty($scope['guest_user_ids'])) {
            foreach ($scope['guest_user_ids'] as $guestId) {
                if ($this->isGuestUserStillReferenced($guestId)) {
                    continue;
                }

                $userSportIds = DB::table('user_sport')->where('user_id', $guestId)->pluck('id')->all();
                $this->deleteWhereInIfExists('user_sport_scores', 'user_sport_id', $userSportIds);
                $this->deleteWhereInIfExists('user_sport', 'user_id', [$guestId]);
                $this->deleteWhereInIfExists('club_guests', 'user_id', [$guestId]);
                $this->deleteWhereInIfExists('device_tokens', 'user_id', [$guestId]);
                DB::table('users')->where('id', $guestId)->where('is_guest', true)->delete();
                $stats['guest_users_deleted']++;
            }
        }

        return $stats;
    }

    private function deleteWhereInIfExists(string $table, string $column, array $ids): int
    {
        if (empty($ids) || !Schema::hasTable($table)) {
            return 0;
        }

        $deleted = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $deleted += DB::table($table)->whereIn($column, $chunk)->delete();
        }

        return $deleted;
    }

    private function deleteRelatedNotifications(array $tournamentIds, array $miniIds): int
    {
        $deleted = 0;
        $query = DB::table('notifications')->where(function ($q) use ($tournamentIds, $miniIds) {
            foreach ($tournamentIds as $tid) {
                $q->orWhere('data', 'LIKE', '%"tournament_id":' . $tid . ',%')
                    ->orWhere('data', 'LIKE', '%"tournament_id":' . $tid . '}%');
            }
            foreach ($miniIds as $mid) {
                $q->orWhere('data', 'LIKE', '%"mini_tournament_id":' . $mid . ',%')
                    ->orWhere('data', 'LIKE', '%"mini_tournament_id":' . $mid . '}%');
            }
        });

        $deleted += $query->delete();

        return $deleted;
    }

    private function computeTotalMatches(int $userId, int $sportId): int
    {
        $tHome = (int) (DB::selectOne("
            SELECT COUNT(DISTINCT m.id) AS cnt
            FROM matches m
            JOIN tournament_types tt ON m.tournament_type_id = tt.id
            JOIN tournaments t ON tt.tournament_id = t.id
            JOIN team_members tm ON tm.team_id = m.home_team_id
            WHERE tm.user_id = ? AND t.sport_id = ? AND m.status = 'completed' AND m.is_bye = 0 AND t.deleted_at IS NULL
        ", [$userId, $sportId])?->cnt ?? 0);

        $tAway = (int) (DB::selectOne("
            SELECT COUNT(DISTINCT m.id) AS cnt
            FROM matches m
            JOIN tournament_types tt ON m.tournament_type_id = tt.id
            JOIN tournaments t ON tt.tournament_id = t.id
            JOIN team_members tm ON tm.team_id = m.away_team_id
            WHERE tm.user_id = ? AND t.sport_id = ? AND m.status = 'completed' AND m.is_bye = 0 AND t.deleted_at IS NULL
        ", [$userId, $sportId])?->cnt ?? 0);

        $mSide1 = (int) (DB::selectOne("
            SELECT COUNT(DISTINCT mm.id) AS cnt
            FROM mini_matches mm
            JOIN mini_tournaments mnt ON mm.mini_tournament_id = mnt.id
            JOIN mini_team_members mtm ON mtm.mini_team_id = mm.team1_id
            WHERE mtm.user_id = ? AND mnt.sport_id = ? AND mm.status = 'completed'
              AND mm.team1_id IS NOT NULL AND mm.team2_id IS NOT NULL AND mnt.deleted_at IS NULL
        ", [$userId, $sportId])?->cnt ?? 0);

        $mSide2 = (int) (DB::selectOne("
            SELECT COUNT(DISTINCT mm.id) AS cnt
            FROM mini_matches mm
            JOIN mini_tournaments mnt ON mm.mini_tournament_id = mnt.id
            JOIN mini_team_members mtm ON mtm.mini_team_id = mm.team2_id
            WHERE mtm.user_id = ? AND mnt.sport_id = ? AND mm.status = 'completed'
              AND mm.team1_id IS NOT NULL AND mm.team2_id IS NOT NULL AND mnt.deleted_at IS NULL
        ", [$userId, $sportId])?->cnt ?? 0);

        $mSolo = (int) (DB::selectOne("
            SELECT COUNT(DISTINCT mm.id) AS cnt
            FROM mini_matches mm
            JOIN mini_tournaments mnt ON mm.mini_tournament_id = mnt.id
            JOIN mini_participants mp ON mp.mini_tournament_id = mnt.id
            WHERE mp.user_id = ? AND (mm.participant1_id = mp.id OR mm.participant2_id = mp.id)
              AND mnt.sport_id = ? AND mm.status = 'completed'
              AND mm.team1_id IS NULL AND mm.team2_id IS NULL AND mnt.deleted_at IS NULL
        ", [$userId, $sportId])?->cnt ?? 0);

        $quickMatches = 0;
        if (Schema::hasTable('match_histories') && Schema::hasTable('quick_matches')) {
            $quickMatches = (int) (DB::selectOne("
                SELECT COUNT(DISTINCT mh.quick_match_id) AS cnt
                FROM match_histories mh
                JOIN quick_matches qm ON mh.quick_match_id = qm.id
                WHERE mh.user_id = ? AND qm.status = 'completed'
            ", [$userId])?->cnt ?? 0);
        }

        return $tHome + $tAway + $mSide1 + $mSide2 + $mSolo + $quickMatches;
    }

    private function countRemainingClubEventsForUser(int $clubId, int $userId): int
    {
        $tourCount = DB::table('participants as p')
            ->join('tournaments as t', 't.id', '=', 'p.tournament_id')
            ->where('t.club_id', $clubId)
            ->whereNull('t.deleted_at')
            ->where('p.user_id', $userId)
            ->distinct('t.id')
            ->count('t.id');

        $miniCount = DB::table('mini_participants as mp')
            ->join('mini_tournaments as mt', 'mt.id', '=', 'mp.mini_tournament_id')
            ->where('mt.club_id', $clubId)
            ->whereNull('mt.deleted_at')
            ->where('mp.user_id', $userId)
            ->distinct('mt.id')
            ->count('mt.id');

        return $tourCount + $miniCount;
    }

    private function isGuestUserStillReferenced(int $userId): bool
    {
        return DB::table('participants')->where('user_id', $userId)->exists()
            || DB::table('mini_participants')->where('user_id', $userId)->exists()
            || DB::table('team_members')->where('user_id', $userId)->exists()
            || DB::table('mini_team_members')->where('user_id', $userId)->exists()
            || DB::table('tournament_staff')->where('user_id', $userId)->exists()
            || DB::table('mini_tournament_staff')->where('user_id', $userId)->exists()
            || DB::table('user_achievements')->where('user_id', $userId)->exists()
            || (Schema::hasTable('club_members') && DB::table('club_members')->where('user_id', $userId)->exists());
    }

    private function clearCaches(array $tournamentIds, array $clubIds): void
    {
        foreach ($tournamentIds as $tid) {
            Cache::forget('tournament:ranks:' . $tid);
        }
        foreach ($clubIds as $cid) {
            ClubActivityController::forgetClubContentCache($cid);
        }
    }

    private function resolveSportIdForHistoryRow(object $row): int
    {
        if (!empty($row->match_id)) {
            $sportId = DB::table('matches as m')
                ->join('tournament_types as tt', 'tt.id', '=', 'm.tournament_type_id')
                ->join('tournaments as t', 't.id', '=', 'tt.tournament_id')
                ->where('m.id', $row->match_id)
                ->value('t.sport_id');
            if ($sportId) {
                return (int) $sportId;
            }
        }

        if (!empty($row->match_stage_id) && Schema::hasTable('match_stages')) {
            $sportId = DB::table('match_stages as ms')
                ->join('matches as m', 'm.id', '=', 'ms.match_id')
                ->join('tournament_types as tt', 'tt.id', '=', 'm.tournament_type_id')
                ->join('tournaments as t', 't.id', '=', 'tt.tournament_id')
                ->where('ms.id', $row->match_stage_id)
                ->value('t.sport_id');
            if ($sportId) {
                return (int) $sportId;
            }
        }

        if (!empty($row->mini_match_id)) {
            $sportId = DB::table('mini_matches as mm')
                ->join('mini_tournaments as mt', 'mt.id', '=', 'mm.mini_tournament_id')
                ->where('mm.id', $row->mini_match_id)
                ->value('mt.sport_id');
            if ($sportId) {
                return (int) $sportId;
            }
        }

        return 1;
    }

    private function parseCsvIds(?string $raw): array
    {
        if (!$raw) {
            return [];
        }

        return array_values(array_filter(array_map('intval', explode(',', $raw)), fn ($id) => $id > 0));
    }
}

<?php

namespace App\Services\Dispatch;

use App\Events\DispatchSessionUpdated;
use App\Models\DispatchSession;
use App\Models\DispatchTvScreen;
use App\Models\Matches;
use App\Models\Tournament;
use App\Models\TournamentType;
use App\Models\User;
use App\Services\TournamentType\GroupStandingRanker;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Quản lý 1-3 Màn TV cho khu thi đấu & Public TV API (không cần đăng nhập) — SPEC Mục 8.
 */
class DispatchTvService
{
    public function __construct(
        private DispatchBoardService $boardService,
    ) {}

    public function addScreen(DispatchSession $session, User $actor): DispatchTvScreen
    {
        $this->assertBtc($session, $actor);

        $existing = $session->tvScreens()->orderBy('screen_no')->get();
        if ($existing->count() >= DispatchTvScreen::MAX_SCREENS) {
            throw ValidationException::withMessages([
                'screen' => ['Một giải chỉ hỗ trợ tối đa 3 màn hình TV.'],
            ]);
        }

        // Tìm screen_no trống nhỏ nhất trong 1..3
        $usedNos = $existing->pluck('screen_no')->all();
        $nextNo = 1;
        for ($i = 1; $i <= DispatchTvScreen::MAX_SCREENS; $i++) {
            if (!in_array($i, $usedNos, true)) {
                $nextNo = $i;
                break;
            }
        }

        // Mặc định: Màn 2 = Bảng xếp hạng, Màn 3 = Lịch sắp tới (SPEC Mục 8)
        $defaultMode = match ($nextNo) {
            2 => DispatchTvScreen::MODE_STANDINGS_ALL,
            3 => DispatchTvScreen::MODE_UPCOMING_SCHEDULE,
            default => DispatchTvScreen::MODE_COURTS_ALL,
        };

        $screen = DispatchTvScreen::create([
            'dispatch_session_id' => $session->id,
            'screen_no' => $nextNo,
            'slug' => "{$session->code}-{$nextNo}",
            'display_mode' => $defaultMode,
        ]);

        broadcast(new DispatchSessionUpdated($session->id, $session->code, 'tv_screens_updated', [
            'screen_no' => $screen->screen_no,
            'slug' => $screen->slug,
        ]))->toOthers();

        return $screen;
    }

    public function updateScreen(DispatchTvScreen $screen, array $payload, User $actor): DispatchTvScreen
    {
        $session = $screen->session;
        $this->assertBtc($session, $actor);

        $screen->update([
            'display_mode' => $payload['display_mode'] ?? $screen->display_mode,
            'category_tournament_id' => array_key_exists('category_tournament_id', $payload)
                ? $payload['category_tournament_id']
                : $screen->category_tournament_id,
        ]);

        // Đổi nội dung là TV đang mở liên kết đó đổi theo ngay (SPEC Mục 8)
        broadcast(new DispatchSessionUpdated($session->id, $session->code, 'tv_config_changed', [
            'screen_no' => $screen->screen_no,
            'slug' => $screen->slug,
            'display_mode' => $screen->display_mode,
            'category_tournament_id' => $screen->category_tournament_id,
        ]));

        return $screen->fresh();
    }

    public function deleteScreen(DispatchTvScreen $screen, User $actor): void
    {
        $session = $screen->session;
        $this->assertBtc($session, $actor);

        if ((int) $screen->screen_no === 1) {
            throw ValidationException::withMessages([
                'screen' => ['Không thể xóa Màn 1.'],
            ]);
        }

        $slug = $screen->slug;
        $screen->delete();

        broadcast(new DispatchSessionUpdated($session->id, $session->code, 'tv_screens_updated', [
            'deleted_slug' => $slug,
        ]))->toOthers();
    }

    /**
     * Public API: GET /api/public/tv/{slug} (không cần đăng nhập, chỉ đọc — SPEC Mục 8).
     *
     * @return array<string, mixed>
     */
    public function getPublicTvPayload(string $slug): array
    {
        /** @var DispatchTvScreen $screen */
        $screen = DispatchTvScreen::with('session')->where('slug', $slug)->firstOrFail();
        $session = $screen->session;
        $board = $this->boardService->getBoardSnapshot($session);
        $ctx = $this->boardService->loadSessionContext($session);

        // Lọc sân theo display_mode (courts_first_half / courts_second_half)
        $courts = $board['courts'];
        $totalCourts = count($courts);
        if ($screen->display_mode === DispatchTvScreen::MODE_COURTS_FIRST_HALF && $totalCourts > 4) {
            $half = (int) ceil($totalCourts / 2);
            $courts = array_slice($courts, 0, $half);
        } elseif ($screen->display_mode === DispatchTvScreen::MODE_COURTS_SECOND_HALF && $totalCourts > 4) {
            $half = (int) ceil($totalCourts / 2);
            $courts = array_slice($courts, $half);
        }

        // Gợi ý bố cục theo số sân (SPEC Mục 8)
        $visibleCount = count($courts);
        $layout = match (true) {
            $visibleCount <= 4 => ['columns' => max(1, $visibleCount), 'paginate' => false, 'per_page' => 4, 'page_interval_seconds' => null],
            $visibleCount <= 6 => ['columns' => 3, 'paginate' => false, 'per_page' => 6, 'page_interval_seconds' => null],
            $visibleCount <= 8 => ['columns' => 4, 'paginate' => false, 'per_page' => 8, 'page_interval_seconds' => null],
            default => ['columns' => 4, 'paginate' => true, 'per_page' => 8, 'page_interval_seconds' => 15],
        };

        // Lịch sắp tới (tối đa 18 dòng, sắp theo giờ dự kiến — SPEC Mục 8)
        $upcoming = [];
        foreach ($board['courts'] as $c) {
            foreach ($c['queue'] as $item) {
                $upcoming[] = $item;
            }
        }
        usort($upcoming, fn ($a, $b) => strcmp((string) ($a['estimated_start_time'] ?? '99:99'), (string) ($b['estimated_start_time'] ?? '99:99')));
        $upcoming = array_slice($upcoming, 0, 18);
        foreach ($upcoming as $idx => &$u) {
            $u['tv_status'] = $idx < 2 ? 'preparing' : ($idx < 4 ? 'next' : 'waiting');
        }
        unset($u);

        // Ô "Chuẩn bị · khởi động": trận kế tiếp trên mỗi sân
        $onDeck = [];
        foreach ($courts as $c) {
            if (!empty($c['next_ready_match'])) {
                $onDeck[] = [
                    'court_no' => $c['court_no'],
                    'code' => $c['next_ready_match']['code'],
                    'team_a' => $c['next_ready_match']['team_a'],
                    'team_b' => $c['next_ready_match']['team_b'],
                ];
            }
        }

        // Dòng kết quả vừa chốt chạy chân màn (CHỈ kết quả đã chốt — SPEC Mục 2 & 8)
        $confirmedTicker = $ctx['matches']
            ->where('status', Matches::STATUS_COMPLETED)
            ->sortByDesc('confirmed_at')
            ->take(20)
            ->values()
            ->map(function (Matches $m) {
                [$a, $b] = $this->boardService->extractScore($m);

                return [
                    'match_id' => $m->id,
                    'code' => $m->getAttribute('_dispatch_full_code'),
                    'category_name' => $m->getAttribute('_dispatch_cat_name'),
                    'team_a' => $this->boardService->formatTeamName($m->homeTeam, 'Đội A'),
                    'team_b' => $this->boardService->formatTeamName($m->awayTeam, 'Đội B'),
                    'score_a' => $a,
                    'score_b' => $b,
                    'winner_id' => $m->winner_id,
                ];
            });

        // BXH từng hạng mục (chỉ tính trận Đã chốt — SPEC Mục 8)
        $standingsByCategory = $this->buildStandingsByCategory($ctx['tournaments'], $screen);

        // Sơ đồ loại trực tiếp từng hạng mục (TK -> BK -> CK)
        $bracketsByCategory = $this->buildBracketsByCategory($ctx['tournaments'], $ctx['matches']);

        $baseUrl = rtrim((string) config('app.frontend_url', 'https://picki.vn'), '/');
        $firstTournamentId = $session->tournament_ids[0] ?? null;

        return [
            'screen' => [
                'screen_no' => $screen->screen_no,
                'slug' => $screen->slug,
                'display_mode' => $screen->display_mode,
                'category_tournament_id' => $screen->category_tournament_id,
                'rotate_interval_seconds' => $screen->display_mode === DispatchTvScreen::MODE_STANDINGS_SINGLE ? null : 20,
            ],
            'header' => [
                'session_name' => $session->name,
                'session_code' => $session->code,
                'server_time' => now()->format('H:i:s'),
                'estimated_finish_at' => $board['metrics']['estimated_finish_at'],
                'categories' => $board['categories'],
                'qr_url' => $firstTournamentId ? "{$baseUrl}/tournaments/{$firstTournamentId}" : $baseUrl,
            ],
            'call_banner' => $session->last_call_banner,
            'on_deck' => $onDeck,
            'court_layout' => $layout,
            'courts' => $courts,
            'upcoming_schedule' => $upcoming,
            'standings' => $standingsByCategory,
            'brackets' => $bracketsByCategory,
            'confirmed_ticker' => $confirmedTicker,
        ];
    }

    protected function buildStandingsByCategory($tournaments, DispatchTvScreen $screen): array
    {
        $rankingRules = [
            TournamentType::RANKING_WIN_DRAW_LOSE_POINTS,
            TournamentType::RANKING_POINTS_WON,
            TournamentType::RANKING_HEAD_TO_HEAD,
        ];

        $out = [];
        foreach ($tournaments as $t) {
            if ($screen->display_mode === DispatchTvScreen::MODE_STANDINGS_SINGLE
                && $screen->category_tournament_id
                && (int) $t->id !== (int) $screen->category_tournament_id) {
                continue;
            }

            $groupsData = [];
            foreach ($t->tournamentTypes as $tt) {
                foreach ($tt->groups as $group) {
                    $ranked = GroupStandingRanker::rank($group, $rankingRules);
                    $groupsData[] = [
                        'group_id' => $group->id,
                        'group_name' => $group->name,
                        'rankings' => $ranked->map(fn ($r) => [
                            'rank' => $r['rank'],
                            'team_id' => $r['team_id'],
                            'team_name' => $r['team_name'],
                            'played' => $r['played'],
                            'wins' => $r['wins'],
                            'losses' => $r['losses'],
                            'point_diff' => $r['point_diff'],
                            'advancing' => $r['rank'] <= 2,
                        ])->values(),
                    ];
                }
            }

            $out[] = [
                'tournament_id' => $t->id,
                'name' => $t->name,
                'groups' => $groupsData,
            ];
        }

        return $out;
    }

    protected function buildBracketsByCategory($tournaments, $allMatches): array
    {
        $out = [];
        foreach ($tournaments as $t) {
            $koMatches = $allMatches
                ->filter(fn (Matches $m) => (int) $m->getAttribute('_dispatch_t_id') === (int) $t->id && $m->group_id === null)
                ->groupBy(fn (Matches $m) => (int) $m->getAttribute('_dispatch_stage_rank'))
                ->sortKeys();

            $rounds = [];
            foreach ($koMatches as $stageRank => $list) {
                $rounds[] = [
                    'stage_rank' => $stageRank,
                    'label' => match ($stageRank) {
                        1 => 'Tứ kết',
                        2 => 'Bán kết',
                        default => 'Chung kết',
                    },
                    'matches' => $list->values()->map(function (Matches $m) {
                        [$a, $b] = $this->boardService->extractScore($m);

                        return [
                            'match_id' => $m->id,
                            'code' => $m->getAttribute('_dispatch_full_code'),
                            'status' => $this->boardService->resolveDispatchStatus($m),
                            'team_a' => $this->boardService->formatTeamName($m->homeTeam, 'Chờ vòng trước'),
                            'team_b' => $this->boardService->formatTeamName($m->awayTeam, 'Chờ vòng trước'),
                            'score_a' => $a,
                            'score_b' => $b,
                            'winner_id' => $m->winner_id,
                            'home_team_id' => $m->home_team_id,
                            'away_team_id' => $m->away_team_id,
                        ];
                    }),
                ];
            }

            $out[] = [
                'tournament_id' => $t->id,
                'name' => $t->name,
                'rounds' => $rounds,
            ];
        }

        return $out;
    }

    protected function assertBtc(DispatchSession $session, User $user): void
    {
        if (User::isAppAdmin($user->id)) {
            return;
        }
        $tournaments = Tournament::with('staff')->whereIn('id', $session->tournament_ids ?? [])->get();
        foreach ($tournaments as $t) {
            if ($t->hasOrganizerOrStaff($user->id)) {
                return;
            }
        }
        throw new RuntimeException('FORBIDDEN', 403);
    }
}

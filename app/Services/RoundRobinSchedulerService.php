<?php

namespace App\Services;

use App\Models\MiniMatch;
use App\Models\MiniParticipant;
use App\Models\MiniTeam;
use App\Models\MiniTournament;
use App\Services\Tournament\ByeResolver;
use App\Services\Tournament\Scheduler\MixedGenderScheduler;
use App\Services\Tournament\Scheduler\PartnerRotationScheduler;
use App\Services\Tournament\Scheduler\RankPairingScheduler;
use InvalidArgumentException;

/**
 * Round Robin Scheduler Service.
 *
 * All scheduling logic is delegated to focused scheduler classes:
 * - PartnerRotationScheduler  (partner_rotation format)
 * - MixedGenderScheduler      (mixed_gender format)
 * - RankPairingScheduler      (rank_pairing format)
 *
 * This class maintains backward-compatible public method signatures
 * and provides leaderboard calculation.
 */
class RoundRobinSchedulerService
{
    const MATCH_TYPE_SINGLE = 'single';

    const MATCH_TYPE_DOUBLE = 'double';

    /**
     * Generate partner_rotation schedule (minimum 4 players, doubles only).
     *
     * Spec: "Mỗi người ghép cặp với tất cả người còn lại đúng 1 lần"
     *
     * @param  array  $playerIds  Array of MiniParticipant IDs
     * @param  string  $matchType  'single' or 'double'
     * @return array{rounds: array, summary: array, teams: array}
     */
    public function generatePartnerRotationSchedule(array $playerIds, string $matchType = self::MATCH_TYPE_SINGLE): array
    {
        if ($matchType === self::MATCH_TYPE_SINGLE) {
            throw new InvalidArgumentException('Round Robin chỉ hỗ trợ kèo đánh đôi.');
        }

        $result = (new PartnerRotationScheduler)->generate($playerIds);

        return [
            'rounds' => $result['rounds'],
            'summary' => $result['summary'],
            'teams' => [],
        ];
    }

    /**
     * Generate mixed_gender schedule (minimum 1 male + 1 female, doubles only).
     *
     * Spec: "Mỗi nam ghép với mỗi nữ đúng 1 lần"
     *
     * @param  array  $maleIds  Array of MiniParticipant IDs (male)
     * @param  array  $femaleIds  Array of MiniParticipant IDs (female)
     * @param  string  $matchType  'single' or 'double'
     * @param  bool  $shuffle  @unused Shuffle handled by controller; kept for API compatibility
     * @return array{rounds: array, summary: array, teams: array}
     */
    public function generateMixedGenderSchedule(
        array $maleIds,
        array $femaleIds,
        string $matchType = self::MATCH_TYPE_SINGLE,
        bool $shuffle = true
    ): array {
        if ($matchType === self::MATCH_TYPE_SINGLE) {
            throw new InvalidArgumentException('Round Robin chỉ hỗ trợ kèo đánh đôi.');
        }

        // Shuffle is handled by the controller before calling this method
        $result = (new MixedGenderScheduler)->generate($maleIds, $femaleIds);

        return [
            'rounds' => $result['rounds'],
            'summary' => $result['summary'],
            'teams' => [],
        ];
    }

    /**
     * Generate rank_pairing schedule (minimum 1 A + 1 B, doubles only).
     *
     * Spec: "Mỗi A ghép với mỗi B đúng 1 lần"
     *
     * @param  array  $aIds  Array of MiniParticipant IDs (group A)
     * @param  array  $bIds  Array of MiniParticipant IDs (group B)
     * @param  string  $matchType  'single' or 'double'
     * @param  bool  $shuffle  @unused Shuffle handled by controller; kept for API compatibility
     * @return array{rounds: array, summary: array, teams: array}
     */
    public function generateRankPairingSchedule(
        array $aIds,
        array $bIds,
        string $matchType = self::MATCH_TYPE_SINGLE,
        bool $shuffle = true
    ): array {
        if ($matchType === self::MATCH_TYPE_SINGLE) {
            throw new InvalidArgumentException('Round Robin chỉ hỗ trợ kèo đánh đôi.');
        }

        // Shuffle is handled by the controller before calling this method
        $result = (new RankPairingScheduler)->generate($aIds, $bIds);

        return [
            'rounds' => $result['rounds'],
            'summary' => $result['summary'],
            'teams' => [],
        ];
    }

    /**
     * Calculate leaderboard for a mini tournament.
     * For rank_pairing format, returns separate A and B leaderboards.
     *
     * @return array{leaderboard: array, group_a_leaderboard: array|null, group_b_leaderboard: array|null}
     */
    public function calculateLeaderboard(int $miniTournamentId): array
    {
        $miniTournament = MiniTournament::with('participants')
            ->find($miniTournamentId);
        if (!$miniTournament) {
            return ['leaderboard' => []];
        }

        $isRankPairing = $miniTournament->match_format === MiniTournament::MATCH_FORMAT_RANK_PAIRING;
        $isStandard = $miniTournament->match_format === MiniTournament::MATCH_FORMAT_STANDARD;

        // Filter participants who actually participated in the tournament:
        // 1. is_confirmed = true (confirmed registration / admin confirmed)
        // 2. is_absent = false (not marked as absent)
        // Không ràng buộc payment_status = CONFIRMED để người chơi đã xác nhận tham gia vẫn hiện trên BXH kèo.
        $participantQuery = MiniParticipant::with('user:id,full_name')
            ->where('mini_tournament_id', $miniTournamentId)
            ->where('is_confirmed', true)
            ->where('is_absent', false);

        $participants = $participantQuery->get()->keyBy('id');

        // Map user_id -> participant_id và guest_name -> participant_id (cho khách không có user_id)
        $userToParticipant = $participants
            ->filter(fn ($p) => $p->user_id !== null)
            ->map(fn ($p) => $p->user_id)
            ->flip()
            ->toArray();

        $guestNameToParticipant = [];
        foreach ($participants as $p) {
            if ($p->is_guest && $p->user_id === null && !empty($p->guest_name)) {
                $guestNameToParticipant[mb_strtolower(trim($p->guest_name))] = $p->id;
            }
        }

        // Standard format: matches are created manually without round_number
        // Non-standard formats: round_number is set by scheduler (including bye matches)
        $matches = MiniMatch::where('mini_tournament_id', $miniTournamentId)
            ->where('status', MiniMatch::STATUS_COMPLETED)
            ->when(!$isStandard, fn ($q) => $q->whereNotNull('round_number'))
            ->with([
                'team1.members.user',
                'team2.members.user',
                'results',
            ])
            ->get();

        $stats = [];
        foreach ($participants as $p) {
            $stats[$p->id] = [
                'participant_id' => $p->id,
                'user_id' => $p->user_id,
                'name' => $p->user?->full_name ?? ($p->guest_name ?? 'Khách'),
                'player_group' => $p->player_group,
                'wins' => 0,
                'losses' => 0,
                'draws' => 0,
                'total_matches' => 0,
                'total_point_diff' => 0,
            ];
        }

        foreach ($matches as $match) {
            if (ByeResolver::isBye($match)) {
                $byeStats = ByeResolver::getByeStats($match);
                $pids = ByeResolver::getByeParticipantIds($match, $miniTournament);
                foreach ($pids as $pid) {
                    if (isset($stats[$pid])) {
                        $stats[$pid]['total_matches'] += $byeStats['total_matches'];
                        $stats[$pid]['wins'] += $byeStats['wins'];
                        $stats[$pid]['total_point_diff'] += $byeStats['point_diff'];
                    }
                }

                continue;
            }

            // Normal match: compute scores from mini_match_results
            $s1_sets = 0;
            $s2_sets = 0;
            $t1_score = 0;
            $t2_score = 0;
            foreach ($match->results as $result) {
                if ((int) $result->won_set === 1) {
                    if ((int) $result->team_id === (int) $match->team1_id) {
                        $s1_sets++;
                    } else {
                        $s2_sets++;
                    }
                }
                // Sum actual scores
                if ((int) $result->team_id === (int) $match->team1_id) {
                    $t1_score += (int) $result->score;
                } else {
                    $t2_score += (int) $result->score;
                }
            }

            if ($match->results->isEmpty()) {
                continue;
            }

            // Build participant_id lists from team members (hỗ trợ cả user_id lẫn khách không có user_id)
            $p1List = [];
            $p2List = [];
            foreach ($match->team1->members as $m) {
                $pid = null;
                if ($m->user_id && isset($userToParticipant[$m->user_id])) {
                    $pid = $userToParticipant[$m->user_id];
                } elseif ($m->is_guest && !empty($m->guest_name)) {
                    $key = mb_strtolower(trim($m->guest_name));
                    $pid = $guestNameToParticipant[$key] ?? null;
                }
                if ($pid !== null && isset($stats[$pid])) {
                    $p1List[] = $pid;
                }
            }
            foreach ($match->team2->members as $m) {
                $pid = null;
                if ($m->user_id && isset($userToParticipant[$m->user_id])) {
                    $pid = $userToParticipant[$m->user_id];
                } elseif ($m->is_guest && !empty($m->guest_name)) {
                    $key = mb_strtolower(trim($m->guest_name));
                    $pid = $guestNameToParticipant[$key] ?? null;
                }
                if ($pid !== null && isset($stats[$pid])) {
                    $p2List[] = $pid;
                }
            }

            if (empty($p1List) || empty($p2List)) {
                continue;
            }

            // Point diff = score thực tế team này - team kia
            $pointDiff = $t1_score - $t2_score;
            foreach ($p1List as $pid) {
                $stats[$pid]['total_matches']++;
                $stats[$pid]['total_point_diff'] += $pointDiff;
            }
            foreach ($p2List as $pid) {
                $stats[$pid]['total_matches']++;
                $stats[$pid]['total_point_diff'] -= $pointDiff;
            }

            // Wins/losses dựa trên số set thắng; nếu bằng set (hoặc dữ liệu cũ thiếu won_set) thì fallback team_win_id / tổng điểm
            $team1Won = false;
            $team2Won = false;
            if ($s1_sets > $s2_sets) {
                $team1Won = true;
            } elseif ($s2_sets > $s1_sets) {
                $team2Won = true;
            } elseif ($match->team_win_id !== null) {
                $team1Won = (int) $match->team_win_id === (int) $match->team1_id;
                $team2Won = (int) $match->team_win_id === (int) $match->team2_id;
            } elseif ($t1_score !== $t2_score) {
                $team1Won = $t1_score > $t2_score;
                $team2Won = $t2_score > $t1_score;
            }

            if ($team1Won) {
                foreach ($p1List as $pid) {
                    $stats[$pid]['wins']++;
                }
                foreach ($p2List as $pid) {
                    $stats[$pid]['losses']++;
                }
            } elseif ($team2Won) {
                foreach ($p2List as $pid) {
                    $stats[$pid]['wins']++;
                }
                foreach ($p1List as $pid) {
                    $stats[$pid]['losses']++;
                }
            } else {
                foreach ($p1List as $pid) {
                    $stats[$pid]['draws']++;
                }
                foreach ($p2List as $pid) {
                    $stats[$pid]['draws']++;
                }
            }
        }

        $enrichStats = function (array $items): array {
            return collect($items)->map(function ($s) {
                $s['win_rate'] = $s['total_matches'] > 0
                    ? round($s['wins'] / $s['total_matches'] * 100, 1)
                    : 0;
                $s['avg_point_diff'] = $s['total_matches'] > 0
                    ? round($s['total_point_diff'] / $s['total_matches'], 1)
                    : 0;

                return $s;
            })->sort(function ($a, $b) {
                if ($b['wins'] !== $a['wins']) {
                    return $b['wins'] - $a['wins'];
                }
                if (abs($b['win_rate'] - $a['win_rate']) > 0.01) {
                    return $b['win_rate'] <=> $a['win_rate'];
                }
                if (abs($b['avg_point_diff'] - $a['avg_point_diff']) > 0.01) {
                    return $b['avg_point_diff'] <=> $a['avg_point_diff'];
                }

                return $b['total_matches'] - $a['total_matches'];
            })->values()->map(function ($s, $idx) {
                $s['rank'] = $idx + 1;

                return $s;
            })->all();
        };

        $allLeaderboard = $enrichStats($stats);

        if ($isRankPairing) {
            $groupAStats = array_filter($stats, fn ($s) => $s['player_group'] === 'a');
            $groupBStats = array_filter($stats, fn ($s) => $s['player_group'] === 'b');

            return [
                'leaderboard' => $allLeaderboard,
                'group_a_leaderboard' => $enrichStats($groupAStats),
                'group_b_leaderboard' => $enrichStats($groupBStats),
            ];
        }

        return [
            'leaderboard' => $allLeaderboard,
        ];
    }

    /**
     * Resolve participant ID from a MiniTeam and the user→participant lookup map.
     *
     * For single format: the team's only member → participant via user_id.
     * For double format: all team members → participants via user_id.
     *
     * @param  array  $userToParticipant  [user_id => participant_id]
     */
    public function resolveParticipantId(?MiniTeam $team, array $userToParticipant): ?int
    {
        if (!$team || !$team->relationLoaded('members')) {
            return null;
        }
        foreach ($team->members as $member) {
            $userId = $member->user_id ?? ($member->user?->id ?? null);
            if ($userId !== null && isset($userToParticipant[$userId])) {
                return (int) $userToParticipant[$userId];
            }
        }

        return null;
    }
}

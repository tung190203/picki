<?php

namespace App\Badges\Rules;

use App\Events\TournamentCompleted;
use App\Models\Matches;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Services\BadgeService;
use App\Services\RatingVerificationService;
use App\Services\TournamentType\TournamentRankService;

class ChampionBadgeRule implements BadgeRuleInterface
{
    public const AUTO_VERIFY_MIN_TEAMS = 8;

    public function badgeCode(): string
    {
        return 'CHAMPION';
    }

    public function condition($event): bool
    {
        return $event instanceof TournamentCompleted;
    }

    public function handle($event): void
    {
        /** @var TournamentCompleted $event */
        $tournament = $event->tournament;

        // Chỉ xét giải đã công bố (không phải nháp / đã hủy)
        if (in_array((int) $tournament->status, [Tournament::DRAFT, Tournament::CANCELLED], true)) {
            return;
        }

        $tournamentType = $tournament->tournamentTypes->first();
        if (!$tournamentType) {
            return;
        }

        $tournamentTypeIds = $tournament->tournamentTypes->pluck('id');
        $matchesQuery = Matches::whereIn('tournament_type_id', $tournamentTypeIds);
        $totalMatches = (clone $matchesQuery)->count();

        // Giải phải có ít nhất 1 trận và MỌI trận đều đã có kết quả
        if ($totalMatches === 0) {
            return;
        }

        $unfinishedMatches = (clone $matchesQuery)
            ->where(function ($q) {
                $q->where('status', '!=', Matches::STATUS_COMPLETED)
                    ->whereNull('winner_team_id');
            })
            ->exists();

        if ($unfinishedMatches) {
            return;
        }

        /** @var TournamentRankService $rankService */
        $rankService = app(TournamentRankService::class);
        $labels = $rankService->rankLabelsByTeam((int) $tournamentType->id);

        $championTeamId = null;
        foreach ($labels as $teamId => $info) {
            if (!empty($info['is_champion'])) {
                $championTeamId = (int) $teamId;
                break;
            }
        }

        if (!$championTeamId) {
            return;
        }

        $winnerTeam = Team::with('members')->find($championTeamId);
        if (!$winnerTeam) {
            return;
        }

        // Luật mới (#16): Giải từ 8 đội trở lên và TOÀN BỘ đội đều là tài khoản thật (không có khách)
        // -> đội vô địch được tự động cấp VERIFIED luôn; giải nhỏ hơn chờ admin duyệt.
        $verificationService = app(RatingVerificationService::class);
        $allTeamIds = Team::where('tournament_id', $tournament->id)->pluck('id');
        $qualifiesForAutoVerify = $allTeamIds->count() >= self::AUTO_VERIFY_MIN_TEAMS;
        if ($qualifiesForAutoVerify) {
            foreach ($allTeamIds as $tid) {
                if ($verificationService->teamHasGuest((int) $tid)) {
                    $qualifiesForAutoVerify = false;
                    break;
                }
            }
        }

        /** @var BadgeService $badgeService */
        $badgeService = app(BadgeService::class);

        $creatorExists = User::withTrashed()->find($tournament->created_by);
        $createdBy = $creatorExists ? $tournament->created_by : null;

        foreach ($winnerTeam->members as $member) {
            if (!$member->id) {
                continue;
            }

            $user = User::withTrashed()->find($member->id);
            if (!$user || $user->is_guest) {
                continue;
            }

            $badgeService->awardBadge((int) $member->id, $this->badgeCode(), $createdBy);

            if ($qualifiesForAutoVerify && !$user->hasAnyBadge(['VERIFIED'])) {
                $badgeService->awardBadge((int) $member->id, 'VERIFIED', $createdBy);
            }
        }
    }
}

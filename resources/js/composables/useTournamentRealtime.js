import { watch, onBeforeUnmount, toValue } from 'vue';

/**
 * Đảm bảo window.Echo đã sẵn sàng cho public channel `tournament.{id}`
 * (kể cả trang public chưa đăng nhập như TournamentLandingPage).
 */
export function ensureTournamentEcho() {
    if (window.Echo) return window.Echo;
    if (typeof window.initEcho === 'function') {
        const token = localStorage.getItem('access_token');
        window.initEcho(token && token.trim() !== '' ? token : null);
    }
    return window.Echo || null;
}

/**
 * Patch trực tiếp `ranks` (BXH các bảng: điểm + hiệu số, và BXH chung cuộc)
 * từ payload gọn của sự kiện `.tournament.standings_updated` để UI cập nhật tức thì (0ms)
 * mà không cần chờ HTTP round-trip.
 *
 * Trả về `{ patched, nextRank, needsRefetch }`:
 * - Nếu payload bị `truncated` hoặc có đội/bảng mới chưa có metadata local -> `needsRefetch = true`.
 */
export function patchRankingsFromPayload(currentRank, payload) {
    if (!payload || payload.truncated) {
        return { patched: false, nextRank: currentRank, needsRefetch: true };
    }

    // Khi tên đội / avatar / danh sách đội vừa đổi -> refetch để lấy metadata mới nhất
    if (
        typeof payload.reason === 'string' &&
        (payload.reason.startsWith('team_') || payload.reason === 'teams_auto_assigned')
    ) {
        return { patched: false, nextRank: currentRank, needsRefetch: true };
    }

    if (!currentRank || typeof currentRank !== 'object' || Array.isArray(currentRank)) {
        return { patched: false, nextRank: currentRank, needsRefetch: true };
    }

    // Gom metadata đội hiện có (team_name, team_avatar, ...) để giữ nguyên khi sắp xếp lại.
    const teamMetaMap = new Map();
    const collectMeta = (list) => {
        if (!Array.isArray(list)) return;
        for (const item of list) {
            if (item && item.team_id != null) {
                teamMetaMap.set(Number(item.team_id), item);
            }
        }
    };

    collectMeta(currentRank.overall_rankings);
    collectMeta(currentRank.rankings);
    if (Array.isArray(currentRank.group_rankings)) {
        for (const g of currentRank.group_rankings) {
            collectMeta(g?.rankings);
        }
    }

    let needsRefetch = false;
    const nextRank = {
        ...currentRank,
        is_completed: payload.is_completed ?? currentRank.is_completed ?? false,
    };

    // 1. Patch group_rankings (BXH các bảng: điểm + hiệu số + thứ hạng)
    if (Array.isArray(payload.group_rankings) && payload.group_rankings.length > 0) {
        const existingGroups = Array.isArray(currentRank.group_rankings)
            ? new Map(currentRank.group_rankings.map((g) => [Number(g.group_id), g]))
            : new Map();

        const nextGroups = [];
        for (const incomingGroup of payload.group_rankings) {
            const existingGroup = existingGroups.get(Number(incomingGroup.group_id));
            if (!existingGroup) {
                needsRefetch = true;
                break;
            }

            const existingRows = new Map(
                (existingGroup.rankings || []).map((r) => [Number(r.team_id), r])
            );

            const nextRows = [];
            for (const incomingRow of incomingGroup.rankings || []) {
                const tid = Number(incomingRow.team_id);
                const base = existingRows.get(tid) || teamMetaMap.get(tid);
                if (!base) {
                    needsRefetch = true;
                    break;
                }
                nextRows.push({
                    ...base,
                    rank: incomingRow.rank,
                    rank_label: incomingRow.rank_label ?? base.rank_label,
                    played: incomingRow.played,
                    matches_played: incomingRow.played,
                    wins: incomingRow.wins,
                    losses: incomingRow.losses,
                    points: incomingRow.points,
                    point_diff: incomingRow.point_diff,
                });
            }

            if (needsRefetch) break;

            nextGroups.push({
                ...existingGroup,
                group_name: incomingGroup.group_name || existingGroup.group_name,
                rankings: nextRows,
            });
        }

        if (!needsRefetch) {
            nextRank.group_rankings = nextGroups;
        }
    }

    // 2. Patch overall_rankings & rankings (BXH chung cuộc / Round Robin / Elimination)
    if (!needsRefetch && Array.isArray(payload.overall_rankings) && payload.overall_rankings.length > 0) {
        const nextOverall = [];
        for (const incomingRow of payload.overall_rankings) {
            const tid = Number(incomingRow.team_id);
            const base = teamMetaMap.get(tid);
            if (!base) {
                needsRefetch = true;
                break;
            }
            nextOverall.push({
                ...base,
                overall_rank: incomingRow.overall_rank,
                rank: incomingRow.rank,
                rank_label: incomingRow.rank_label ?? base.rank_label,
                played: incomingRow.played,
                matches_played: incomingRow.played,
                wins: incomingRow.wins,
                losses: incomingRow.losses,
                points: incomingRow.points,
                point_diff: incomingRow.point_diff,
                _is_champion: incomingRow._is_champion,
            });
        }

        if (!needsRefetch) {
            nextRank.overall_rankings = nextOverall;
            nextRank.rankings = nextOverall;
        }
    }

    // Nếu trạng thái hoàn thành giải vừa đổi sang true, refetch 1 lần để đồng bộ đầy đủ field giải.
    if (payload.is_completed && !currentRank.is_completed) {
        needsRefetch = true;
    }

    return {
        patched: !needsRefetch,
        nextRank: needsRefetch ? currentRank : nextRank,
        needsRefetch,
    };
}

/**
 * Ghi đè trực tiếp 1 trận đấu (`incomingMatch` từ `.tournament.schedule_updated`)
 * vào cấu trúc bracket hiện tại trên FE (hỗ trợ cả Mixed, Elimination, Round Robin,
 * leftSide/rightSide, finalMatch, thirdPlaceMatch).
 *
 * Trả về `true` nếu tìm thấy và ghi đè thành công (không cần gọi lại API bracket).
 */
export function patchBracketMatchInPlace(bracketData, incomingMatch, triggerMatchId = null) {
    if (!bracketData || !incomingMatch) return false;

    const targetId = Number(incomingMatch.match_id ?? incomingMatch.id ?? 0);
    const triggerId = Number(triggerMatchId ?? 0);
    if (!targetId && !triggerId) return false;

    const isSameMatch = (m) => {
        if (!m || typeof m !== 'object') return false;
        const mid = Number(m.match_id ?? m.id ?? 0);
        if (targetId && mid === targetId) return true;
        if (triggerId && mid === triggerId) return true;
        if (Array.isArray(m.legs)) {
            return m.legs.some((l) => {
                const lid = Number(l?.id ?? 0);
                return (targetId && lid === targetId) || (triggerId && lid === triggerId);
            });
        }
        return false;
    };

    const mergeMatch = (existing) => ({
        ...existing,
        ...incomingMatch,
        // Giữ lại các field layout cục bộ của bracket nếu payload không gửi
        match_id: incomingMatch.match_id ?? existing.match_id ?? existing.id,
        next_match_id: existing.next_match_id ?? incomingMatch.next_match_id,
        next_position: existing.next_position ?? incomingMatch.next_position,
    });

    let patched = false;

    const patchMatchList = (list) => {
        if (!Array.isArray(list)) return;
        for (let i = 0; i < list.length; i++) {
            if (isSameMatch(list[i])) {
                list[i] = mergeMatch(list[i]);
                patched = true;
            }
        }
    };

    const patchRoundOrGroupList = (containers) => {
        if (!Array.isArray(containers)) return;
        for (const container of containers) {
            if (container && Array.isArray(container.matches)) {
                patchMatchList(container.matches);
            }
        }
    };

    // Trường hợp bracketData là mảng rounds (Round Robin / Elimination)
    if (Array.isArray(bracketData)) {
        patchRoundOrGroupList(bracketData);
        return patched;
    }

    // Các nhánh của Mixed / Elimination / Round Robin object
    patchRoundOrGroupList(bracketData.pool_stage);
    patchRoundOrGroupList(bracketData.poolStage);
    patchRoundOrGroupList(bracketData.knockout_stage);
    patchRoundOrGroupList(bracketData.leftSide);
    patchRoundOrGroupList(bracketData.rightSide);
    patchRoundOrGroupList(bracketData.rounds);
    patchMatchList(bracketData.matches);

    if (bracketData.finalMatch && isSameMatch(bracketData.finalMatch)) {
        bracketData.finalMatch = mergeMatch(bracketData.finalMatch);
        patched = true;
    }
    if (bracketData.thirdPlaceMatch && isSameMatch(bracketData.thirdPlaceMatch)) {
        bracketData.thirdPlaceMatch = mergeMatch(bracketData.thirdPlaceMatch);
        patched = true;
    }

    // Nhánh phụ (resurrection bracket nếu có)
    if (bracketData.sub_bracket) {
        if (patchBracketMatchInPlace(bracketData.sub_bracket, incomingMatch, triggerMatchId)) {
            patched = true;
        }
    }

    return patched;
}

/**
 * Subscribe kênh public `tournament.{id}` để nhận realtime:
 * - `.tournament.standings_updated` (BXH các bảng + BXH chung cuộc)
 * - `.tournament.schedule_updated` (lịch thi đấu / sơ đồ)
 * - `.tournament.score_updated` (tỉ số trực tiếp từ trọng tài / livescore)
 * - `.tournament.advanced` (đội đi tiếp vào vòng trong)
 *
 * Sử dụng `stopListening(event, handler)` khi unmount để không làm mất listener
 * của các component khác đang cùng mở trên cùng 1 kênh giải.
 */
export function useTournamentRealtime(tournamentIdSource, handlers = {}) {
    let activeChannel = null;
    let activeId = null;
    let boundListeners = [];
    let lastStandingsVersion = 0;
    let lastScheduleVersion = 0;

    const cleanup = () => {
        if (activeChannel && boundListeners.length > 0) {
            for (const [eventName, fn] of boundListeners) {
                try {
                    activeChannel.stopListening(eventName, fn);
                } catch {
                    // ignore cleanup errors if Echo already disconnected
                }
            }
        }
        boundListeners = [];
        activeChannel = null;
        activeId = null;
    };

    const subscribe = (rawId) => {
        const id = rawId ? Number(rawId) : null;
        if (!id || Number.isNaN(id)) {
            cleanup();
            return;
        }
        if (activeId === id && activeChannel) {
            return;
        }

        cleanup();

        const echo = ensureTournamentEcho();
        if (!echo) return;

        const channel = echo.channel(`tournament.${id}`);
        activeChannel = channel;
        activeId = id;

        if (typeof handlers.onStandingsUpdated === 'function') {
            const fn = (payload) => {
                const ver = Number(payload?.version || 0);
                if (ver > 0 && ver < lastStandingsVersion) return;
                if (ver > 0) lastStandingsVersion = ver;
                handlers.onStandingsUpdated(payload);
            };
            channel.listen('.tournament.standings_updated', fn);
            boundListeners.push(['.tournament.standings_updated', fn]);
        }

        if (typeof handlers.onScheduleUpdated === 'function') {
            const fn = (payload) => {
                const ver = Number(payload?.version || 0);
                if (ver > 0 && ver < lastScheduleVersion) return;
                if (ver > 0) lastScheduleVersion = ver;
                handlers.onScheduleUpdated(payload);
            };
            channel.listen('.tournament.schedule_updated', fn);
            boundListeners.push(['.tournament.schedule_updated', fn]);
        }

        if (typeof handlers.onScoreUpdated === 'function') {
            const fn = (payload) => {
                handlers.onScoreUpdated(payload);
            };
            channel.listen('.tournament.score_updated', fn);
            boundListeners.push(['.tournament.score_updated', fn]);
        }

        if (typeof handlers.onAdvanced === 'function') {
            const fn = (payload) => {
                handlers.onAdvanced(payload);
            };
            channel.listen('.tournament.advanced', fn);
            boundListeners.push(['.tournament.advanced', fn]);
        }
    };

    watch(
        () => toValue(tournamentIdSource),
        (newId) => {
            subscribe(newId);
        },
        { immediate: true }
    );

    onBeforeUnmount(() => {
        cleanup();
    });

    return {
        unsubscribe: cleanup,
    };
}

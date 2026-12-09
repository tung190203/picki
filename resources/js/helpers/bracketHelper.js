/**
 * Chia `knockout_stage` từ API thành các nhánh hiển thị:
 * `leftSide`, `rightSide`, `finalMatch`, `thirdPlaceMatch`.
 *
 * Giữ nguyên bố cục: với mỗi vòng (trừ vòng chung kết), nửa đầu trận vào `leftSide`,
 * nửa sau vào `rightSide`; trận tranh hạng 3 (`is_third_place`) luôn được tách riêng.
 */
export function splitKnockoutStage(knockoutStage = []) {
    const leftSide = [];
    const rightSide = [];
    let finalMatch = null;
    let thirdPlaceMatch = null;

    if (!Array.isArray(knockoutStage) || knockoutStage.length === 0) {
        return { leftSide, rightSide, finalMatch, thirdPlaceMatch };
    }

    const maxRound = Math.max(...knockoutStage.map((r) => r.round || 0), 0);

    knockoutStage.forEach((roundData) => {
        const round = roundData.round || 0;
        const roundName = roundData.round_name;
        const matches = roundData.matches || [];

        const isThird = (m) => m.is_third_place === true || m.is_third_place === 1;
        const thirdPlaceData = matches.find(isThird);

        if (round === maxRound) {
            if (!finalMatch) {
                finalMatch = matches.find((m) => !isThird(m)) || null;
            }
            if (!thirdPlaceMatch && thirdPlaceData) {
                thirdPlaceMatch = thirdPlaceData;
            }
            return;
        }

        if (thirdPlaceData && !thirdPlaceMatch) {
            thirdPlaceMatch = thirdPlaceData;
        }

        const nonThirdMatches = matches.filter((m) => !isThird(m));
        if (nonThirdMatches.length === 0) return;

        const mid = Math.ceil(nonThirdMatches.length / 2);
        const leftMatches = nonThirdMatches.slice(0, mid);
        const rightMatches = nonThirdMatches.slice(mid);

        if (leftMatches.length > 0) {
            leftSide.push({
                round,
                round_name: roundName,
                matches: leftMatches,
            });
        }
        if (rightMatches.length > 0) {
            rightSide.push({
                round,
                round_name: roundName,
                matches: rightMatches,
            });
        }
    });

    return { leftSide, rightSide, finalMatch, thirdPlaceMatch };
}

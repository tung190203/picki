<template>
    <div
        :class="[
            matchCardWrapperClass,
            {
                'opacity-50':
                    isDragging &&
                    draggedTeam?.matchId === match.match_id,
                'fill-available': fillAvailable,
                'w-64': !fillAvailable
            },

        ]"
        class="match-card rounded-lg mb-4 flex flex-col transition-all"
    >
        <div
            :class="matchHeaderContentClass"
            class="flex justify-between items-center text-xs font-medium px-4 py-2 rounded-tl-lg rounded-tr-lg min-h-[32px]"
        >
            <span v-if="courtLabel" class="uppercase">{{ courtLabel }}</span>
            <span v-else></span>
            <div class="flex items-center gap-2">
                <span
                    v-if="hasAnyLegInProgress"
                    class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full bg-red-600 text-white font-bold text-[11px]"
                >
                    <span class="w-2 h-2 rounded-full bg-white animate-pulse"></span>
                    Đang đấu
                </span>
                <span
                    v-else-if="formattedTime"
                    class="text-xs"
                    :class="match.status === 'completed' || hasAnyLegStarted ? 'text-white/90' : 'text-gray-500 dark:text-slate-300'"
                >
                    {{ formattedTime }}
                </span>
            </div>
        </div>

        <div
            class="flex flex-col gap-3 rounded-lg shadow-md border border-gray-200 dark:border-slate-600 bg-gray-100 dark:bg-slate-800 px-4 py-3 flex-1 justify-between"
        >
            <!-- HOME TEAM - DRAGGABLE -->
            <div
                v-tooltip="match.home_team.name"
                class="flex justify-between items-start px-2 -mx-2 rounded transition-all py-2 min-h-[48px]"
                :class="{
                    'bg-blue-100 dark:bg-blue-900/40 ring-2 ring-blue-400 dark:ring-blue-500':
                        isDropTarget(match.match_id, 'home'),
                    'cursor-move hover:bg-gray-200 dark:hover:bg-slate-700':
                        canDrag,
                    'cursor-pointer':
                        !canDrag,
                }"
                :draggable="enableDragDrop && canDrag"
                @dragstart="enableDragDrop ? handleDragStart($event, match, 'home') : null"
                @dragend="enableDragDrop ? handleDragEnd() : null"
                @dragover.prevent="enableDragDrop ? handleDragOver($event, match.match_id, 'home') : null"
                @dragleave="enableDragDrop ? handleDragLeave($event) : null"
                @drop.prevent.stop="enableDragDrop ? handleDrop($event, match.match_id, 'home') : null"
                @click="!isDragging ? $emit('match-click', match.match_id) : null"
            >
                <div
                    class="flex items-center gap-2 pointer-events-none flex-1 min-w-0"
                >
                    <img
                        :src="homeTeamAvatar"
                        class="w-8 h-8 rounded-full flex-shrink-0"
                        :alt="match.home_team.name"
                    />
                    <p
                        class="text-sm font-semibold text-gray-700 dark:text-slate-100 break-words leading-tight"
                    >
                        {{ match.home_team.name }}
                    </p>
                </div>
                <span
                    class="font-bold text-lg pointer-events-none flex-shrink-0 ml-2 self-start mt-0.5"
                    :class="[
                        {
                            'text-green-600 dark:text-green-400': isHomeWinner || rallyHomeWinner,
                        },
                        {
                            'text-red-600 dark:text-red-400': isHomeLoser || rallyAwayWinner,
                        },
                        {
                            'text-gray-700 dark:text-slate-100': !isHomeWinner && !isHomeLoser && !rallyHomeWinner && !rallyAwayWinner,
                        }
                    ]"
                >
                    <template v-if="hasRallyData && lastStage">
                        {{ lastStage.cumulative_score_a ?? '--' }}
                    </template>
                    <template v-else>
                        {{ displayScore.home }}
                    </template>
                </span>
            </div>

            <!-- AWAY TEAM - DRAGGABLE -->
            <div
                v-tooltip="match.away_team.name"
                class="flex justify-between items-start px-2 -mx-2 rounded transition-all py-2 min-h-[48px]"
                :class="{
                    'bg-blue-100 dark:bg-blue-900/40 ring-2 ring-blue-400 dark:ring-blue-500':
                        isDropTarget(match.match_id, 'away'),
                    'cursor-move hover:bg-gray-200 dark:hover:bg-slate-700':
                        canDrag,
                    'cursor-pointer':
                        !canDrag,
                }"
                :draggable="enableDragDrop && canDrag"
                @dragstart="enableDragDrop ? handleDragStart($event, match, 'away') : null"
                @dragend="enableDragDrop ? handleDragEnd() : null"
                @dragover.prevent="enableDragDrop ? handleDragOver($event, match.match_id, 'away') : null"
                @dragleave="enableDragDrop ? handleDragLeave($event) : null"
                @drop.prevent.stop="enableDragDrop ? handleDrop($event, match.match_id, 'away') : null"
                @click="!isDragging ? $emit('match-click', match.match_id) : null"
            >
                <div
                    class="flex items-center gap-2 pointer-events-none flex-1 min-w-0"
                >
                    <img
                        :src="awayTeamAvatar"
                        class="w-8 h-8 rounded-full flex-shrink-0"
                        :alt="match.away_team.name"
                    />
                    <p
                        class="text-sm font-semibold text-gray-700 dark:text-slate-100 break-words leading-tight"
                    >
                        {{ match.away_team.name }}
                    </p>
                </div>
                <span
                    class="font-bold text-lg pointer-events-none flex-shrink-0 ml-2 self-start mt-0.5"
                    :class="[
                        {
                            'text-green-600 dark:text-green-400': isAwayWinner || rallyAwayWinner,
                        },
                        {
                            'text-red-600 dark:text-red-400': isAwayLoser || rallyHomeWinner,
                        },
                        {
                            'text-gray-700 dark:text-slate-100': !isAwayWinner && !isAwayLoser && !rallyAwayWinner && !rallyHomeWinner,
                        }
                    ]"
                >
                    <template v-if="hasRallyData && lastStage">
                        {{ lastStage.cumulative_score_b ?? '--' }}
                    </template>
                    <template v-else>
                        {{ displayScore.away }}
                    </template>
                </span>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import { useMatchRallyDisplay } from '@/composables/useRallyScoringDisplay.js'

const props = defineProps({
    match: {
        type: Object,
        required: true,
    },
    isDragging: {
        type: Boolean,
        default: false,
    },
    draggedTeam: {
        type: Object,
        default: null,
    },
    dropTargetMatch: {
        type: [String, Number],
        default: null,
    },
    dropTargetPosition: {
        type: String,
        default: null,
    },
    enableDragDrop: {
        type: Boolean,
        default: true,
    },
    fillAvailable: {
      type: Boolean,
      default:false
    }
});

const emit = defineEmits(['match-click', 'drag-start', 'drag-end', 'drag-over', 'drag-leave', 'drop']);

// Rally Scoring display
const { rallyStages, hasRallyData, lastStage, lastCompletedStage, rallyHomeScore, rallyAwayScore, rallyHomeWinner, rallyAwayWinner } = useMatchRallyDisplay(computed(() => props.match))

const LIVE_ACTIVE_STATUSES = ['playing', 'timeout', 'between_sets', 'paused'];

const courtLabel = computed(() => {
    const leg0 = props.match.legs?.[0];
    const courtName = leg0?.court_name || props.match.court_name;
    if (courtName) return courtName;
    const court = leg0?.court ?? props.match.court;
    if (court !== null && court !== undefined && court !== '') {
        return `SÂN ${court}`;
    }
    return '';
});

const displayScore = computed(() => {
    if (
        props.match.display_score &&
        props.match.display_score.home !== undefined &&
        props.match.display_score.away !== undefined
    ) {
        return {
            home: props.match.display_score.home,
            away: props.match.display_score.away,
        };
    }

    const homeTeamId = props.match.home_team?.id;
    const awayTeamId = props.match.away_team?.id;

    const allSets = [];
    if (Array.isArray(props.match.legs) && props.match.legs.length > 0) {
        for (const leg of props.match.legs) {
            const setsObj = leg?.sets;
            if (setsObj && typeof setsObj === 'object') {
                const entries = Array.isArray(setsObj) ? setsObj : Object.values(setsObj);
                for (const setArr of entries) {
                    if (!Array.isArray(setArr) || setArr.length === 0) continue;
                    const homeEntry = setArr.find((s) => Number(s.team_id) === Number(homeTeamId));
                    const awayEntry = setArr.find((s) => Number(s.team_id) === Number(awayTeamId));
                    if (homeEntry || awayEntry) {
                        allSets.push({
                            home: Number(homeEntry?.score ?? 0),
                            away: Number(awayEntry?.score ?? 0),
                        });
                    }
                }
            }
        }
    } else if (Array.isArray(props.match.results) && props.match.results.length > 0) {
        const grouped = new Map();
        for (const r of props.match.results) {
            const setNum = r.set_number || 1;
            if (!grouped.has(setNum)) grouped.set(setNum, []);
            grouped.get(setNum).push(r);
        }
        for (const setArr of grouped.values()) {
            const homeEntry = setArr.find((s) => Number(s.team_id) === Number(homeTeamId));
            const awayEntry = setArr.find((s) => Number(s.team_id) === Number(awayTeamId));
            allSets.push({
                home: Number(homeEntry?.score ?? 0),
                away: Number(awayEntry?.score ?? 0),
            });
        }
    }

    if (allSets.length === 1) {
        return allSets[0];
    }
    if (allSets.length > 1) {
        let homeWins = 0;
        let awayWins = 0;
        for (const s of allSets) {
            if (s.home > s.away) homeWins++;
            else if (s.away > s.home) awayWins++;
        }
        return { home: homeWins, away: awayWins };
    }

    return {
        home: props.match.home_score ?? props.match.aggregate_score?.home ?? 0,
        away: props.match.away_score ?? props.match.aggregate_score?.away ?? 0,
    };
});

const hasAnyLegInProgress = computed(() => {
    if (props.match.status === 'in_progress') return true;
    if (LIVE_ACTIVE_STATUSES.includes(props.match.live_status)) return true;
    return (
        props.match.legs?.some(
            (leg) => leg.status === 'in_progress' || LIVE_ACTIVE_STATUSES.includes(leg.live_status)
        ) ?? false
    );
});

const hasAnyLegStarted = computed(() => {
    if (hasAnyLegInProgress.value) return true;
    if (!props.match?.legs) return false;

    // 1. Có leg đã hoàn thành hoặc đang đấu
    const hasActiveLeg = props.match.legs.some(leg =>
        ['in_progress', 'completed'].includes(leg.status)
    );
    if (hasActiveLeg) return true;

    // 2. Leg pending nhưng đã có điểm
    return props.match.legs.some(leg =>
        leg.status === 'pending' &&
        leg.sets &&
        Object.values(leg.sets).some(setArray =>
            setArray.some(teamScore => teamScore.score > 0)
        )
    );
});

const matchCardWrapperClass = computed(() => {
    if (props.match.status === 'completed') {
        return 'border border-green-500 shadow-md bg-green-500';
    } else if (hasAnyLegStarted.value || props.match.status === 'in_progress') {
        return 'border border-amber-500 dark:border-amber-400 shadow-md bg-amber-500';
    }
    // Pending: cần nền để nổi lên trên header cột bracket (slate-700/800), tránh trùng màu
    return 'border border-gray-200 dark:border-slate-500 bg-white dark:bg-slate-700';
});

const matchHeaderContentClass = computed(() => {
    if (props.match.status === 'completed') {
        return 'text-white bg-green-500';
    } else if (hasAnyLegStarted.value || props.match.status === 'in_progress') {
        return 'text-white bg-amber-500';
    }
    // Trạng thái pending: 3 tầng phân biệt rõ trong dark mode
    //   header card (slate-500) > wrapper card (slate-700) > body card (slate-800)
    return 'text-white bg-gray-200 dark:bg-slate-500 border-b border-gray-300 dark:border-slate-400';
});

const formattedTime = computed(() => {
    const scheduledAt = props.match.legs?.[0]?.scheduled_at || props.match.scheduled_at;
    if (!scheduledAt) return '';
    try {
        const date = new Date(scheduledAt);
        if (Number.isNaN(date.getTime())) return '';
        const hours = date.getHours().toString().padStart(2, '0');
        const minutes = date.getMinutes().toString().padStart(2, '0');
        return `${hours}:${minutes}`;
    } catch {
        return '';
    }
});

const isHomeWinner = computed(() => {
    if (props.match.status !== 'completed') return false;
    const homeScore = props.match.aggregate_score?.home ?? props.match.home_score ?? 0;
    const awayScore = props.match.aggregate_score?.away ?? props.match.away_score ?? 0;
    if (props.match.winner_team_id && props.match.home_team?.id) {
        return props.match.winner_team_id === props.match.home_team.id;
    }
    return homeScore > awayScore;
});

const isHomeLoser = computed(() => {
    if (props.match.status !== 'completed') return false;
    const homeScore = props.match.aggregate_score?.home ?? props.match.home_score ?? 0;
    const awayScore = props.match.aggregate_score?.away ?? props.match.away_score ?? 0;
    return homeScore < awayScore;
});

const isAwayWinner = computed(() => {
    if (props.match.status !== 'completed') return false;
    const homeScore = props.match.aggregate_score?.home ?? props.match.home_score ?? 0;
    const awayScore = props.match.aggregate_score?.away ?? props.match.away_score ?? 0;
    if (props.match.winner_team_id && props.match.away_team?.id) {
        return props.match.winner_team_id === props.match.away_team.id;
    }
    return awayScore > homeScore;
});

const isAwayLoser = computed(() => {
    if (props.match.status !== 'completed') return false;
    const homeScore = props.match.aggregate_score?.home ?? props.match.home_score ?? 0;
    const awayScore = props.match.aggregate_score?.away ?? props.match.away_score ?? 0;
    return awayScore < homeScore;
});

const canDrag = computed(() => {
    return props.match.legs?.every((leg) => leg.status === 'pending');
});

const isDropTarget = (matchId, position) => {
    return (
        props.dropTargetMatch === matchId &&
        props.dropTargetPosition === position
    );
};

const getTeamInitials = (name) => {
    if (!name) return '??';
    const parts = name.split(' ');
    if (parts.length > 1) {
        return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
    }
    return name.substring(0, 2).toUpperCase();
};

const homeTeamAvatar = computed(() => {
    return props.match.home_team.team_avatar ||
           `https://placehold.co/40x40/BBBFCC/3E414C?text=${getTeamInitials(props.match.home_team.name)}`;
});

const awayTeamAvatar = computed(() => {
    return props.match.away_team.team_avatar ||
           `https://placehold.co/40x40/BBBFCC/3E414C?text=${getTeamInitials(props.match.away_team.name)}`;
});

const handleDragStart = (event, match, position) => {
    if (!canDrag.value) {
        event.preventDefault();
        return;
    }
    emit('drag-start', { event, match, position });
};

const handleDragEnd = () => {
    emit('drag-end');
};

const handleDragOver = (event, matchId, position) => {
    emit('drag-over', { event, matchId, position });
};

const handleDragLeave = (event) => {
    emit('drag-leave', { event });
};

const handleDrop = (event, matchId, position) => {
    emit('drop', { event, matchId, position });
};
</script>


<style scoped>
  .fill-available {
    width: -webkit-fill-available;
  }
</style>
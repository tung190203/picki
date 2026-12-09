<template>
    <div class="p-4 max-w-8xl mx-auto">
        <div class="flex items-center gap-4 mb-4">
            <ArrowLeftIcon class="w-6 h-6 text-gray-500 dark:text-slate-400 hover:text-[#D72D36] cursor-pointer" @click="goBack" />
            <h1 class="text-lg font-semibold text-gray-800 dark:text-slate-100">Sơ đồ thi đấu</h1>
        </div>
        <template v-if="bracket && bracket.format == 1">
            <BracketMixed :bracket="bracket" :tournament="tournament" :rank="ranks" @refresh="loadBracketData" />
        </template>
        <template v-else-if="bracket && bracket.format == 2">
            <BracketElimination :bracket="bracket" :tournament="tournament" :rank="ranks" @refresh="loadBracketData" />
        </template>
        <template v-else>
            <BracketRounded :bracket="bracket" :tournament="tournament" :rank="ranks" @refresh="loadBracketData" />
        </template>
    </div>
</template>
<script setup>
import { ref, onMounted } from 'vue';
import { toast } from 'vue3-toastify';
import { ArrowLeftIcon } from '@heroicons/vue/24/solid';
import { useRoute, useRouter } from 'vue-router';
import * as TournamentService from '@/service/tournament.js'
import * as TournamentTypeService from '@/service/tournamentType.js'
import BracketElimination from '@/components/molecules/BracketElimination.vue';
import BracketMixed from '@/components/molecules/BracketMixed.vue';
import BracketRounded from '@/components/molecules/BracketRounded.vue';
import debounce from 'lodash.debounce';
import { useTournamentRealtime, patchRankingsFromPayload, patchBracketMatchInPlace } from '@/composables/useTournamentRealtime.js';

const route = useRoute();
const router = useRouter();
const id = route.params.id;
const tournament = ref([])
const bracket = ref([])
const ranks = ref([])

const detailTournament = async (tournamentId) => {
    try {
        const response = await TournamentService.getTournamentById(tournamentId)
        tournament.value = response
        if (tournament.value && tournament.value.tournament_types && tournament.value.tournament_types[0]) {
            await getBracket(tournament.value.tournament_types[0].id)
        }
    } catch (error) {
        toast.error(error.response?.data?.message || 'Lấy thông tin giải đấu thất bại');
    }
}

const getBracket = async (tournamentTypeId, silent = false) => {
    try {
        const response = await TournamentTypeService.getBracketByTournamentTypeId(tournamentTypeId)
        bracket.value = response
    } catch (error) {
        if (!silent) {
            toast.error(error.response?.data?.message || 'Lấy sơ đồ thi đấu thất bại');
        }
    }
}

const loadBracketData = async (silent = false) => {
    if (tournament.value && tournament.value.tournament_types && tournament.value.tournament_types[0]) {
        await getBracket(tournament.value.tournament_types[0].id, silent)
        await getRanks(silent)
    }
}

const getRanks = async (silent = false) => {
    try {
        const response = await TournamentTypeService.getRanks(id)
        ranks.value = response
        if (response?.is_completed && tournament.value) {
            tournament.value.is_completed = true
        }
    } catch (error) {
        if (!silent) {
            toast.error(error.response?.data?.message || 'Lấy bảng xếp hạng thất bại');
        }
    }
}

const debouncedRefreshBracket = debounce(() => {
    const typeId = tournament.value?.tournament_types?.[0]?.id
    if (typeId) {
        getBracket(typeId, true)
    }
}, 300)

const debouncedRefreshRanks = debounce(() => {
    getRanks(true)
}, 300)

useTournamentRealtime(() => tournament.value?.id || id, {
    onStandingsUpdated: (payload) => {
        if (payload?.is_completed && tournament.value) {
            tournament.value.is_completed = true
        }
        const { patched, nextRank, needsRefetch } = patchRankingsFromPayload(ranks.value, payload)
        if (patched) {
            ranks.value = nextRank
        }
        if (needsRefetch) {
            debouncedRefreshRanks()
        }
    },
    onScheduleUpdated: (payload) => {
        if ((payload?.is_confirmed && payload?.is_final) || payload?.is_tournament_completed) {
            if (tournament.value) {
                tournament.value.is_completed = true
            }
            debouncedRefreshRanks()
        }
        if (payload?.scope === 'match' && payload?.match) {
            const patched = patchBracketMatchInPlace(bracket.value, payload.match, payload.trigger_match_id)
            if (patched) {
                return
            }
        }
        debouncedRefreshBracket()
    },
    onAdvanced: () => debouncedRefreshBracket(),
    onScoreUpdated: () => debouncedRefreshBracket(),
})
onMounted(async () => {
    if (id) {
        await detailTournament(id)
        await getRanks()
    }
});

const goBack = () => {
  router.push({
    name: 'tournament-detail',
    params: { id: id },
    query: {
      tab: route.query.tab
    }
  })
}
</script>

<style scoped></style>

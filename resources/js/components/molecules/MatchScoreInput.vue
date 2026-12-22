<template>
    <div>
        <label class="block text-sm font-semibold text-gray-700 mb-3">{{ label }}</label>

        <!-- Live score display mode -->
        <div v-if="isLiveMatch && liveScore" class="space-y-3 mb-4">
            <div v-for="(set, idx) in liveScore.sets" :key="idx"
                class="grid grid-cols-[2fr_1fr_2fr] gap-4 items-center p-3 bg-blue-50 border border-blue-100 rounded-lg">
                <div class="text-center">
                    <div class="text-2xl font-bold text-[#5493E3]">{{ set.team1_score }}</div>
                    <div class="text-xs text-gray-500 mt-1">Team 1</div>
                </div>
                <div class="flex flex-col items-center gap-1">
                    <span class="text-sm font-semibold text-gray-600">Set {{ set.set_number }}</span>
                    <span v-if="set.team1_score > set.team2_score" class="text-[10px] font-bold text-green-600">W</span>
                    <span v-else-if="set.team2_score > set.team1_score" class="text-[10px] font-bold text-red-500">W</span>
                </div>
                <div class="text-center">
                    <div class="text-2xl font-bold text-red-500">{{ set.team2_score }}</div>
                    <div class="text-xs text-gray-500 mt-1">Team 2</div>
                </div>
            </div>

            <!-- Serving indicator -->
            <div v-if="liveScore.serving_team_id" class="flex items-center justify-center gap-2 text-xs text-gray-500">
                <span>Đang giao bóng:</span>
                <span class="font-semibold text-[#5493E3]">
                    {{ liveScore.serving_team_id == liveScore.team1?.id ? liveScore.team1?.name : liveScore.team2?.name }}
                </span>
                <span v-if="liveScore.live_status === 'playing'" class="flex items-center gap-1">
                    <span class="w-2 h-2 rounded-full bg-red-500 animate-pulse"></span>
                    Đang đấu
                </span>
                <span v-else class="text-gray-400">{{ liveScore.live_status }}</span>
            </div>

            <!-- Total score -->
            <div class="flex items-center justify-center gap-3 text-sm font-semibold text-gray-600 pt-1 border-t border-blue-100">
                <span>Tổng: <span class="text-[#5493E3]">{{ totalTeam1 }}</span> - <span class="text-red-500">{{ totalTeam2 }}</span></span>
            </div>
        </div>

        <!-- Manual score input mode -->
        <div v-for="(score, index) in localScores" :key="'manual-' + index" class="mb-4">
            <div class="grid grid-cols-[2fr_1fr_2fr] gap-4 items-center">
                <div class="border border-1 border-[#DCDEE6] rounded-lg p-3">
                    <button v-if="canEdit" @click="incrementScore(index, '1')"
                            class="w-full bg-[#EDEEF2] rounded px-3 py-2 text-gray-600 hover:bg-gray-300 transition-colors mb-2 flex items-center justify-center">
                        <PlusIcon class="w-5 h-5" />
                    </button>
                    <input
                        v-if="canEdit"
                        type="number"
                        min="0"
                        max="999"
                        inputmode="numeric"
                        :value="score.team1"
                        @input="setScore(index, '1', $event)"
                        @focus="$event.target.select()"
                        @blur="normalizeScoreInput(index, '1', $event)"
                        class="w-full text-center text-2xl font-bold mb-2 bg-transparent border border-transparent rounded focus:outline-none focus:border-blue-400 focus:ring-2 focus:ring-blue-200 [appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none"
                    />
                    <div v-else class="text-center text-2xl font-bold py-2">{{ score.team1 }}</div>
                    <button v-if="canEdit" @click="decrementScore(index, '1')"
                            class="w-full bg-[#EDEEF2] rounded px-3 py-2 text-gray-600 hover:bg-gray-300 transition-colors flex items-center justify-center">
                        <MinusIcon class="w-5 h-5" />
                    </button>
                </div>

                <div class="flex flex-col items-center gap-2">
                    <span class="text-sm font-semibold">Set {{ index + 1 }}</span>
                    <button v-if="localScores.length > 1 && canEdit" @click="removeSet(index)"
                            class="text-red-500 hover:text-red-700 transition-colors">
                        <XMarkIcon class="w-5 h-5" />
                    </button>
                </div>

                <div class="border border-1 border-[#DCDEE6] rounded-lg p-3">
                    <button v-if="canEdit" @click="incrementScore(index, '2')"
                            class="w-full bg-[#EDEEF2] rounded px-3 py-2 text-gray-600 hover:bg-gray-300 transition-colors mb-2 flex items-center justify-center">
                        <PlusIcon class="w-5 h-5" />
                    </button>
                    <input
                        v-if="canEdit"
                        type="number"
                        min="0"
                        max="999"
                        inputmode="numeric"
                        :value="score.team2"
                        @input="setScore(index, '2', $event)"
                        @focus="$event.target.select()"
                        @blur="normalizeScoreInput(index, '2', $event)"
                        class="w-full text-center text-2xl font-bold mb-2 bg-transparent border border-transparent rounded focus:outline-none focus:border-blue-400 focus:ring-2 focus:ring-blue-200 [appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none"
                    />
                    <div v-else class="text-center text-2xl font-bold py-2">{{ score.team2 }}</div>
                    <button v-if="canEdit" @click="decrementScore(index, '2')"
                            class="w-full bg-[#EDEEF2] rounded px-3 py-2 text-gray-600 hover:bg-gray-300 transition-colors flex items-center justify-center">
                        <MinusIcon class="w-5 h-5" />
                    </button>
                </div>
            </div>
        </div>

        <button v-if="canEdit" @click="addSet"
                class="w-full flex justify-center items-center gap-2 border p-3 rounded-lg text-[#838799] hover:bg-gray-100 transition-colors mb-4">
            <PlusIcon class="w-5 h-5" />
            <span class="text-sm font-semibold">Thêm hiệp</span>
        </button>

        <button v-if="canEdit" @click="$emit('open-referee')"
                class="w-full flex justify-center items-center gap-2 border-2 border-red-400 p-3 rounded-lg text-red-500 hover:bg-red-50 transition-colors font-semibold">
            <ClipboardIcon class="w-5 h-5" />
            <span class="text-sm">Nhập điểm trọng tài</span>
        </button>

        <button v-if="matchId != null && matchType" @click="$emit('open-live-score', { matchId, matchType })"
                class="w-full flex justify-center items-center gap-2 border-2 mt-4 border-blue-400 p-3 rounded-lg text-blue-500 hover:bg-blue-50 transition-colors font-semibold">
            <PlayIcon class="w-5 h-5" />
            <span class="text-sm">Xem điểm trực tiếp</span>
        </button>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { MinusIcon, PlusIcon, XMarkIcon, PlayIcon } from '@heroicons/vue/24/solid'
import { ClipboardIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
    modelValue: {
        type: Array,
        required: true,
        default: () => [{ team1: 0, team2: 0 }]
    },
    canEdit: {
        type: Boolean,
        default: true
    },
    label: {
        type: String,
        default: 'Kết quả'
    },
    matchId: {
        type: [Number, String],
        default: null
    },
    matchType: {
        type: String,
        default: null
    },
    liveScore: {
        type: Object,
        default: null
    },
    isLiveMatch: {
        type: Boolean,
        default: false
    }
})

const emit = defineEmits(['update:modelValue', 'open-referee', 'open-live-score'])

const localScores = computed({
    get: () => props.modelValue,
    set: (val) => emit('update:modelValue', val)
})

const totalTeam1 = computed(() => {
    if (!props.liveScore?.sets) return 0
    return props.liveScore.sets.reduce((sum, s) => sum + (s.team1_score || 0), 0)
})

const totalTeam2 = computed(() => {
    if (!props.liveScore?.sets) return 0
    return props.liveScore.sets.reduce((sum, s) => sum + (s.team2_score || 0), 0)
})

const SCORE_UI_MAX = 999

const setScore = (idx, team, event) => {
    const raw = event.target.value
    let parsed = parseInt(raw, 10)
    if (Number.isNaN(parsed) || parsed < 0) {
        parsed = 0
    } else if (parsed > SCORE_UI_MAX) {
        parsed = SCORE_UI_MAX
    }
    if (raw !== '' && String(parsed) !== raw) {
        event.target.value = String(parsed)
    }
    const newScores = [...localScores.value]
    newScores[idx] = { ...newScores[idx] }
    if (team === '1') newScores[idx].team1 = parsed
    if (team === '2') newScores[idx].team2 = parsed
    localScores.value = newScores
}

const normalizeScoreInput = (idx, team, event) => {
    const val = team === '1' ? (localScores.value[idx]?.team1 ?? 0) : (localScores.value[idx]?.team2 ?? 0)
    event.target.value = String(val)
}

const incrementScore = (idx, team) => {
    const newScores = [...localScores.value]
    newScores[idx] = { ...newScores[idx] }

    if (team === '1' && newScores[idx].team1 < SCORE_UI_MAX) newScores[idx].team1++
    if (team === '2' && newScores[idx].team2 < SCORE_UI_MAX) newScores[idx].team2++
    localScores.value = newScores
}

const decrementScore = (idx, team) => {
    const newScores = [...localScores.value]
    newScores[idx] = { ...newScores[idx] }

    if (team === '1' && newScores[idx].team1 > 0) newScores[idx].team1--
    if (team === '2' && newScores[idx].team2 > 0) newScores[idx].team2--
    localScores.value = newScores
}

const addSet = () => {
    const newScores = [...localScores.value]
    newScores.push({ team1: 0, team2: 0 })
    localScores.value = newScores
}

const removeSet = (idx) => {
    const newScores = [...localScores.value]
    if (newScores.length > 1) {
        newScores.splice(idx, 1)
        localScores.value = newScores
    }
}
</script>

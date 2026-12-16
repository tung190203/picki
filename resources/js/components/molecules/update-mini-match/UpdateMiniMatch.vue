<template src="./UpdateMiniMatch.html"></template>

<script>
import { ref, computed, watch } from 'vue'
import { MinusIcon, PlusIcon, XMarkIcon, CheckBadgeIcon } from '@heroicons/vue/24/solid'
import { ClipboardIcon, CalendarDaysIcon, MapPinIcon } from '@heroicons/vue/24/outline'
import { formatEventDate } from '@/composables/formatDatetime.js'
import QrcodeVue from 'qrcode.vue'
import { toast } from 'vue3-toastify'
import * as MiniMatchService from '@/service/miniMatch.js';
import UserCard from '@/components/molecules/UserCard.vue'
import RefereeScoringScreen from '@/components/molecules/referee-scoring/RefereeScoringScreen.vue'
import MatchScoreInput from '@/components/molecules/MatchScoreInput.vue'

export default {
    name: 'UpdateMiniMatch',
    components: {
        MinusIcon,
        PlusIcon,
        XMarkIcon,
        CheckBadgeIcon,
        ClipboardIcon,
        CalendarDaysIcon,
        MapPinIcon,
        QrcodeVue,
        UserCard,
        RefereeScoringScreen,
        MatchScoreInput
    },
    props: {
        modelValue: {
            type: Boolean,
            default: false
        },
        data: {
            type: Object,
            default: () => ({})
        },
        miniTournament: {
            type: Object,
            required: true,
            default: () => ({ player_per_team: 0 })
        },
        isCreator: {
            type: Boolean,
            default: false
        },
        isReferee: {
            type: Boolean,
            default: false
        },
    },

    emits: ['update:modelValue', 'updated'],

    setup(props, { emit }) {
        const scores = ref([])
        const isSaving = ref(false)
        const showRefereeScreen = ref(false)
        const team1Users = ref([])
        const team2Users = ref([])
        const courtNumber = ref(null)

        const isOpen = computed({
            get: () => props.modelValue,
            set: val => emit('update:modelValue', val)
        })

        const currentMiniMatch = computed(() => {
            return props.data
        })

        const canManageMatches = computed(() => {
            return props.isCreator || props.isReferee
        })

        const qrCodeUrl = computed(() => {
            if (!currentMiniMatch.value?.id) return ''
            return `${globalThis.location.origin}/mini-match/${currentMiniMatch.value.id}/verify`
        })

        const availableCourts = computed(() => {
            const maxCourts = props.miniTournament?.scheduled_court_count || 4
            return Array.from({ length: maxCourts }, (_, i) => i + 1)
        })

        const formatSetsForAPI = () => {
            return scores.value
                .filter(s => s.team1 > 0 || s.team2 > 0)
                .map((score, idx) => ({
                    set_number: idx + 1,
                    results: [
                        { team: 'team1', score: Number(score.team1) },
                        { team: 'team2', score: Number(score.team2) }
                    ]
                }))
        }

        const initializeScores = () => {
            if (currentMiniMatch.value?.results_by_sets) {
                const r = currentMiniMatch.value?.results_by_sets
                if (!r) return []

                const team1Id = props.data.team1?.id
                const team2Id = props.data.team2?.id
                const sets = []

                Object.keys(r).forEach((key) => {
                    const arr = r[key]
                    if (!Array.isArray(arr)) return

                    let team1Score = 0
                    let team2Score = 0

                    arr.forEach(item => {
                        if (item.team?.id === team1Id) team1Score = Number(item.score)
                        if (item.team?.id === team2Id) team2Score = Number(item.score)
                    })

                    sets.push({ team1: team1Score, team2: team2Score })
                })

                return sets;
            }
            return [{ team1: 0, team2: 0 }]
        }

        const resetFormState = () => {
            scores.value = initializeScores()
            team1Users.value = (props.data?.team1?.members || []).filter(Boolean)
            team2Users.value = (props.data?.team2?.members || []).filter(Boolean)
            courtNumber.value = props.data?.court_number || null
            showRefereeScreen.value = false
        }

        const saveMiniMatch = async () => {
            if (isSaving.value) return

            if (!canManageMatches.value) {
                toast.error('Bạn không có quyền sửa trận đấu')
                return
            }

            try {
                isSaving.value = true

                const sets = formatSetsForAPI()
                const payload = {
                    match_id: currentMiniMatch.value.id,
                    team1: team1Users.value.map(u => u.id),
                    team2: team2Users.value.map(u => u.id),
                    team1_name: props.data.team1?.name,
                    team2_name: props.data.team2?.name,
                    court_number: courtNumber.value,
                }

                if (sets.length > 0) {
                    payload.sets = sets
                }

                const tournamentId = props.data.mini_tournament_id || props.miniTournament?.id
                const res = await MiniMatchService.saveMiniMatch(tournamentId, payload)
                toast.success('Cập nhật kết quả thành công!')
                emit('updated', res)
                isOpen.value = false
                resetFormState()
            } catch (err) {
                toast.error(err.response?.data?.message || 'Lỗi khi cập nhật')
            } finally {
                isSaving.value = false
            }
        }

        const confirmMiniMatchResult = async () => {
            if (isSaving.value) return
            try {
                isSaving.value = true

                const sets = formatSetsForAPI()
                if (sets.length > 0) {
                    const payload = {
                        match_id: currentMiniMatch.value.id,
                        team1: team1Users.value.map(u => u.id),
                        team2: team2Users.value.map(u => u.id),
                        team1_name: props.data.team1?.name,
                        team2_name: props.data.team2?.name,
                        court_number: courtNumber.value,
                        sets: sets,
                    }
                    const tournamentId = props.data.mini_tournament_id || props.miniTournament?.id
                    await MiniMatchService.saveMiniMatch(tournamentId, payload)
                }

                const res = await MiniMatchService.confirmResults(currentMiniMatch.value.id)
                toast.success('Xác nhận kết quả thành công!')
                emit('updated', res)
                isOpen.value = false
                resetFormState()
            } catch (err) {
                toast.error(err.response?.data?.message || 'Lỗi xác nhận')
            } finally {
                isSaving.value = false
            }
        }

        const closeModal = () => {
            if (isSaving.value) return
            isOpen.value = false
            resetFormState()
        }

        const emptySlots = (team) => {
            const members = team === 'team1' ? team1Users.value.length : team2Users.value.length

            const slots = props.miniTournament.player_per_team - members
            return slots > 0 ? Array.from({ length: slots }, (_, i) => i + 1) : []
        }

        const openRefereeScreen = () => {
            showRefereeScreen.value = true
        }

        const onRefereeDone = (refereeScores) => {
            scores.value = (refereeScores || []).map(s => ({
                team1: Number(s.team1_score ?? s.team1 ?? 0),
                team2: Number(s.team2_score ?? s.team2 ?? 0)
            }))
            showRefereeScreen.value = false
        }

        const onRefereeBack = () => {
            showRefereeScreen.value = false
        }

        const team1ForReferee = computed(() => ({
            name: props.data.team1?.name || 'Team 1',
            members: team1Users.value.map(u => ({ user: u }))
        }))
        const team2ForReferee = computed(() => ({
            name: props.data.team2?.name || 'Team 2',
            members: team2Users.value.map(u => ({ user: u }))
        }))

        const removeMemberFromTeam = (team, userId) => {
            if (!canManageMatches.value) return
            if (team === 'team1') {
                team1Users.value = team1Users.value.filter(u => u.id !== userId)
                return
            }
            team2Users.value = team2Users.value.filter(u => u.id !== userId)
        }

        watch(
            () => props.data,
            () => {
                resetFormState()
            },
            { deep: true }
        )

        watch(
            () => isOpen.value,
            (val) => {
                if (val) resetFormState()
            }
        )

        return {
            MinusIcon,
            PlusIcon,
            XMarkIcon,
            CheckBadgeIcon,
            ClipboardIcon,
            CalendarDaysIcon,
            MapPinIcon,
            QrcodeVue,
            UserCard,
            formatEventDate,
            isOpen,
            isSaving,
            currentMiniMatch,
            scores,
            initializeScores,
            qrCodeUrl,
            saveMiniMatch,
            confirmMiniMatchResult,
            closeModal,
            emptySlots,
            showRefereeScreen,
            openRefereeScreen,
            onRefereeDone,
            onRefereeBack,
            team1ForReferee,
            team2ForReferee,
            team1Users,
            team2Users,
            removeMemberFromTeam,
            canManageMatches,
            courtNumber,
            availableCourts,
        }
    }
}
</script>

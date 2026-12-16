<template src="./CreateMiniMatch.html"></template>

<script>
import {ref, computed, watch} from 'vue'
import {MinusIcon, PlusIcon, XMarkIcon, CheckBadgeIcon} from '@heroicons/vue/24/solid'
import {ClipboardIcon, MapPinIcon} from '@heroicons/vue/24/outline'
import QrcodeVue from 'qrcode.vue'
import {toast} from 'vue3-toastify'
import * as MiniMatchService from '@/service/miniMatch.js';
import UserCard from '@/components/molecules/UserCard.vue'
import InviteUserParticipant from '@/components/molecules/InviteUserParticipant.vue'
import RefereeScoringScreen from '@/components/molecules/referee-scoring/RefereeScoringScreen.vue'
import MatchScoreInput from '@/components/molecules/MatchScoreInput.vue'
import {useRouter} from 'vue-router'
import { useUserStore } from '@/store/auth'

export default {
    name: 'CreateMiniMatch',
    components: {
        MinusIcon,
        PlusIcon,
        XMarkIcon,
        CheckBadgeIcon,
        ClipboardIcon,
        MapPinIcon,
        QrcodeVue,
        UserCard,
        InviteUserParticipant,
        RefereeScoringScreen,
        MatchScoreInput
    },
    props: {
        modelValue: Boolean,
        miniTournament: { type: Object, required: true },
        isCreator: Boolean,
        isReferee: Boolean,
        match: { type: Object, default: null },
        editMatch: { type: Object, default: null },
        matchCount: { type: Number, default: 0 },
        roundNumber: { type: Number, default: null }
    },

    emits: ['update:modelValue', 'created'],

    setup(props, {emit}) {
        const isSaving = ref(false)
        const miniMatchName = ref('')
        const text_team1 = ref('Team 1')
        const text_team2 = ref('Team 2')
        const team1Users = ref([])
        const team2Users = ref([])
        const showUserModal = ref(false)
        const selectingTeam = ref(null)
        const MATCH_TYPE_SINGLE = 2
        const router = useRouter()

        const scores = ref([{ team1: 0, team2: 0 }])
        const showRefereeScreen = ref(false)
        const currentMatchId = ref(null)
        const courtNumber = ref(null)

        const isOpen = computed({
            get: () => props.modelValue,
            set: val => emit('update:modelValue', val)
        })

        const closeModal = () => {
            if (!isSaving.value) isOpen.value = false
        }

        const isSingleMode = computed(() => {
            // Ưu tiên `format` từ API mini-tournaments/{id}
            const format = props.miniTournament?.format
            if (typeof format === 'string') return format === 'single'
            // fallback legacy nếu FE vẫn đang nhận match_type
            return props.miniTournament?.match_type === MATCH_TYPE_SINGLE
        })

        const playersPerTeam = computed(() => (isSingleMode.value ? 1 : 2))

        const userStore = useUserStore()

        const confirmedUsers = computed(() =>
            (props.miniTournament?.participants || props.miniTournament?.mini_participants || [])
                .filter(p => p.is_confirmed)
                .map(p => {
                    // p.user có 2 shape: UserListResource (full_name) cho user thật,
                    // array literal (name) cho guest — và {} rỗng nếu không có user.
                    const u = (p.user && typeof p.user === 'object') ? p.user : null
                    const userPayload = (u && (u.id || u.name || u.full_name))
                        ? {
                            ...u,
                            full_name: u.full_name || u.name || p.guest_name || 'Khách',
                            avatar_url: u.avatar_url || u.thumbnail || p.guest_avatar || '',
                        }
                        : {
                            full_name: p.guest_name || 'Khách',
                            avatar_url: p.guest_avatar || p.avatar_url || '',
                        }
                    return {
                        ...userPayload,
                        id: p.id, // MiniParticipant.id — key ổn định cho FE, BE dùng resolveTeamMembers để map
                        participant_id: p.id,
                        user_id: p.user_id,
                        is_guest: Boolean(p.is_guest),
                        gender_text: userPayload.gender_text
                            ?? (p.player_group === 'male' ? 'Nam'
                                : p.player_group === 'female' ? 'Nữ' : null),
                        // Guest: trình độ ước tính (1 số)
                        estimated_level: p.estimated_level ?? null,
                    }
                })
                .filter(Boolean)
        )

        const selectableUsers = computed(() => {
            const selectedIds = new Set([
                ...team1Users.value.map(u => u.id),
                ...team2Users.value.map(u => u.id),
            ])

            return confirmedUsers.value.filter(u => !selectedIds.has(u.id))
        })

        const emptySlots = (team) => {
            const totalSlots = playersPerTeam.value
            const members = team === 'team1'
                ? team1Users.value.length
                : team2Users.value.length
            const slots = totalSlots - members
            return slots > 0
                ? Array.from({ length: slots }, (_, i) => i + 1)
                : []
        }

        const openInviteModalDefault = (team) => {
            selectingTeam.value = team
            showUserModal.value = true
        }

        const selectUserToTeam = (user) => {
            if (selectingTeam.value === 'team1') {
                if (team1Users.value.length >= playersPerTeam.value) {
                    toast.error(`Mỗi đội chỉ được chọn ${playersPerTeam.value} người`)
                    return
                }
                team1Users.value.push(user)
            } else if (selectingTeam.value === 'team2') {
                if (team2Users.value.length >= playersPerTeam.value) {
                    toast.error(`Mỗi đội chỉ được chọn ${playersPerTeam.value} người`)
                    return
                }
                team2Users.value.push(user)
            }
            showUserModal.value = false
        }

        const defaultMatchName = computed(() => {
            const count = props.matchCount + 1
            const name = props.miniTournament?.name || ''
            if (props.roundNumber && isRRSessionFormat.value) {
                return `Trận ${count} vòng ${props.roundNumber}`
            }
            return `Trận ${count} kèo ${name}`
        })

        const resetForm = () => {
            miniMatchName.value = defaultMatchName.value
            team1Users.value = []
            team2Users.value = []
            text_team1.value = 'Team 1'
            text_team2.value = 'Team 2'
            scores.value = [{ team1: 0, team2: 0 }]
            currentMatchId.value = null
            showRefereeScreen.value = false
            courtNumber.value = null
        }

        const hasScores = computed(() => {
            return scores.value.some(s => s.team1 > 0 || s.team2 > 0)
        })

        const canManageMatches = computed(() => {
            if (props.isCreator || props.isReferee) return true
            const currentUserId = userStore.getUser?.id
            if (!currentUserId) return true
            const ownerId = props.miniTournament?.user_id || props.miniTournament?.user?.id || props.miniTournament?.created_by?.id || props.miniTournament?.created_by
            return !ownerId || Number(ownerId) === Number(currentUserId)
        })

        const extractMember = (m) => {
            return m?.user ?? m
        }

        const isRRSessionFormat = computed(() => {
            const fmt = props.miniTournament?.match_format
            return fmt && fmt !== 'standard'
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

        const buildPayload = () => {
            const payload = {
                name: miniMatchName.value,
                team1_name: text_team1.value,
                team2_name: text_team2.value,
                team1: team1Users.value.map(u => u.id),
                team2: team2Users.value.map(u => u.id),
                court_number: courtNumber.value,
            }

            if (currentMatchId.value) {
                payload.match_id = currentMatchId.value
            }

            const sets = formatSetsForAPI()
            if (sets.length > 0) {
                payload.sets = sets
            }

            if (props.roundNumber && isRRSessionFormat.value) {
                payload.round_number = props.roundNumber
            }

            return payload
        }

        const saveMiniMatch = async () => {
            if (isSaving.value) return

            if (!canManageMatches.value) {
                toast.error('Bạn không có quyền tạo/sửa trận đấu')
                return
            }

            if (team1Users.value.length < playersPerTeam.value || team2Users.value.length < playersPerTeam.value) {
                toast.error(`Mỗi đội phải có đủ ${playersPerTeam.value} người chơi`)
                return
            }

            isSaving.value = true

            try {
                const payload = buildPayload()
                const res = await MiniMatchService.saveMiniMatch(props.miniTournament.id, payload)
                toast.success(currentMatchId.value ? 'Cập nhật trận đấu thành công!' : 'Tạo trận đấu thành công!')

                if (!currentMatchId.value && res?.id) {
                    currentMatchId.value = res.id
                }

                emit('created', res)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Lưu trận đấu thất bại')
            } finally {
                isSaving.value = false
            }
        }

        const confirmMiniMatch = async () => {
            if (isSaving.value) return

            isSaving.value = true

            try {
                const payload = buildPayload()
                const res = await MiniMatchService.saveMiniMatch(props.miniTournament.id, payload)

                const matchId = currentMatchId.value || res?.id
                if (matchId) {
                    await MiniMatchService.confirmResults(matchId)
                    toast.success('Xác nhận kết quả thành công!')
                    isOpen.value = false
                    emit('created', res)
                    resetForm()
                }
            } catch (error) {
                toast.error(error.response?.data?.message || 'Xác nhận thất bại')
            } finally {
                isSaving.value = false
            }
        }

        const openRefereeScreen = () => {
            if (team1Users.value.length < playersPerTeam.value || team2Users.value.length < playersPerTeam.value) {
                toast.error(`Vui lòng chọn đủ ${playersPerTeam.value} người cho mỗi đội trước khi nhập điểm trọng tài`)
                return
            }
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

        const goToLiveScore = ({ matchId, matchType }) => {
            if (!matchId) return
            const typeMap = { tournament: 'tournament', 'mini-tournament': 'mini' }
            const type = typeMap[matchType] || matchType
            window.open(`/live-score/${type}/${matchId}`, '_blank')
        }

        const team1ForReferee = computed(() => ({
            name: text_team1.value,
            members: team1Users.value.map(u => ({ user: u }))
        }))

        const team2ForReferee = computed(() => ({
            name: text_team2.value,
            members: team2Users.value.map(u => ({ user: u }))
        }))

        watch(
            () => props.modelValue,
            (val) => {
                if (val && !props.editMatch && !props.match) {
                    resetForm()
                }
            }
        )

        watch(
            () => isSingleMode.value,
            (val) => {
                if (!val) return
                // Trận đơn: cắt đội về 1 người/đội để khớp format
                if (team1Users.value.length > 1) team1Users.value = team1Users.value.slice(0, 1)
                if (team2Users.value.length > 1) team2Users.value = team2Users.value.slice(0, 1)
            }
        )

        watch(
            () => props.match,
            (m) => {
                if (!m) return
                currentMatchId.value = m.id
                miniMatchName.value = m.name || ''
                text_team1.value = m.team1?.name || 'Team 1'
                text_team2.value = m.team2?.name || 'Team 2'
                team1Users.value = m.team1?.members?.map(extractMember) || []
                team2Users.value = m.team2?.members?.map(extractMember) || []
                courtNumber.value = m.court_number || null

                if (m.results_by_sets) {
                    const r = m.results_by_sets
                    const sets = []
                    const t1Id = m.team1?.id
                    const t2Id = m.team2?.id
                    Object.keys(r).forEach((key) => {
                        const arr = r[key]
                        if (!Array.isArray(arr)) return
                        let t1Score = 0, t2Score = 0
                        arr.forEach(item => {
                            if (item.team?.id === t1Id) t1Score = Number(item.score)
                            if (item.team?.id === t2Id) t2Score = Number(item.score)
                        })
                        sets.push({ team1: t1Score, team2: t2Score })
                    })
                    if (sets.length > 0) scores.value = sets
                }
            },
            { deep: true }
        )

        watch(
            () => props.editMatch,
            (match) => {
                if (!match) return
                currentMatchId.value = match.id
                miniMatchName.value = match.name || ''
                text_team1.value = match.team1?.name || 'Team 1'
                text_team2.value = match.team2?.name || 'Team 2'
                team1Users.value = match.team1?.members?.map(extractMember) || []
                team2Users.value = match.team2?.members?.map(extractMember) || []
                courtNumber.value = match.court_number || null

                if (match.results_by_sets) {
                    const r = match.results_by_sets
                    const sets = []
                    Object.keys(r).forEach((key) => {
                        const arr = r[key]
                        if (!Array.isArray(arr)) return
                        let t1Score = 0, t2Score = 0
                        arr.forEach(item => {
                            if (item.team?.id === match.team1?.id) t1Score = Number(item.score)
                            if (item.team?.id === match.team2?.id) t2Score = Number(item.score)
                        })
                        sets.push({ team1: t1Score, team2: t2Score })
                    })
                    if (sets.length > 0) scores.value = sets
                }
            },
            { deep: true }
        )

        return {
            isOpen,
            closeModal,
            props,
            emptySlots,
            isSaving,
            isSingleMode,
            openInviteModalDefault,
            confirmedUsers,
            selectUserToTeam,
            text_team1,
            text_team2,
            team1Users,
            team2Users,
            InviteUserParticipant,
            selectableUsers,
            showUserModal,
            saveMiniMatch,
            confirmMiniMatch,
            miniMatchName,
            scores,
            hasScores,
            showRefereeScreen,
            openRefereeScreen,
            onRefereeDone,
            onRefereeBack,
            goToLiveScore,
            team1ForReferee,
            team2ForReferee,
            currentMatchId,
            isRRSessionFormat,
            canManageMatches,
            courtNumber,
            availableCourts,
        }
    }
}
</script>

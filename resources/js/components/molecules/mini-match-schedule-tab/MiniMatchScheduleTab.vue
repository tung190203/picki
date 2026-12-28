<template src="./MiniMatchScheduleTab.html"></template>

<script>
import { ref, watch, computed } from 'vue'
import MiniMatchCard from '@/components/molecules/MiniMatchCard.vue';
import { TABS, SUB_TABS } from '@/data/mini/index.js';
import CreateMiniMatch from '@/components/molecules/create-mini-match/CreateMiniMatch.vue';
import UpdateMiniMatch from '@/components/molecules/update-mini-match/UpdateMiniMatch.vue';
import {toast} from "vue3-toastify";
import * as MiniMatchService from '@/service/miniMatch.js';
import * as SessionService from '@/service/miniTournamentSession.js';
import { updateMiniTournamentByClub } from '@/service/miniTournament.js';
import { ChevronLeftIcon, ChevronRightIcon } from "@heroicons/vue/24/solid/index.js";
import DeleteConfirmationModal from '@/components/molecules/DeleteConfirmationModal.vue'
import { SESSION_STATUS, MATCH_FORMAT } from '@/constants/index.js';
import MiniTournamentLeaderboard from '@/components/molecules/MiniTournamentLeaderboard.vue';
import SessionScheduleRound from '@/components/molecules/session-schedule-round/SessionScheduleRound.vue';
import MatchScoreInput from '@/components/molecules/MatchScoreInput.vue';
import MatchSuggestionModal from '@/components/molecules/match-suggestion/MatchSuggestionModal.vue';
import MiniTournamentQuickScoreModal from '@/components/pages/mini-tournament/partials/MiniTournamentQuickScoreModal.vue';
import { previewScheduleV2, rescheduleRemainingV2 } from '@/service/miniTournamentV2.js';

const SESSION_SUBTABS = [
    { id: 'format', label: 'Thể thức' },
    { id: 'group', label: 'Phân nhóm' },
    { id: 'schedule', label: 'Lịch thi đấu' },
    { id: 'leaderboard', label: 'BXH' },
];


export default {
    name: 'MiniTournamentDetail',
        components: {
            ChevronLeftIcon,
            ChevronRightIcon,
            MiniMatchCard,
            CreateMiniMatch,
            UpdateMiniMatch,
            DeleteConfirmationModal,
            MiniTournamentLeaderboard,
            SessionScheduleRound,
            MatchScoreInput,
            MatchSuggestionModal,
            MiniTournamentQuickScoreModal,
        },
    props: {
        isCreator: {
            type: Boolean,
            default: false
        },
        isReferee: {
            type: Boolean,
            default: false
        },
        data: {
            type: Object,
            required: true
        },
        sportId: {
            type: Number,
            required: false
        },
        clubId: {
            type: Number,
            required: false
        }
    },

    emits: ['select-format', 'refresh-data'],
    setup(props, { emit }) {
        const tabs = TABS
        const subtabs = SUB_TABS
        const activeTab = ref('matches')
        const subActiveTab = ref('match')
        const showCreateMiniMatchModal = ref(false)
        const showUpdateMiniMatchModal = ref(false)
        const miniMatches = ref([])
        const scheduledMyMiniMatches = ref([])
        const countMiniMatches = ref(0)
        const countMyMiniMatches = ref(0)
        const selectedMiniMatches = ref([])
        const showDeleteModal = ref(false)
        const detailData = ref({});

        // Session state (Round Robin)
        const sessionSchedule = ref([])
        const sessionLeaderboardData = ref({})
        const currentRound = ref(1)
        const isLoadingSchedule = ref(false)
        const isCreatingSchedule = ref(false)
        const playerGroups = ref({}) // participantId -> group
        const sessionSubTab = ref('format')
        const showFormatConfirm = ref(false)
        const schedulePreview = ref(null)
        const isReschedulingV2 = ref(false)

        const loadSchedulePreviewV2 = async (format) => {
            if (!props.data?.id) return
            try {
                schedulePreview.value = await previewScheduleV2(props.data.id, {
                    match_format: format || props.data?.match_format || 'partner_rotation',
                })
            } catch (e) {
                schedulePreview.value = null
            }
        }

        const handleRescheduleRemainingV2 = async () => {
            if (!props.data?.id) return
            if (!window.confirm('Xếp lại các trận chưa đấu theo danh sách có mặt hiện tại (giữ nguyên trận đã xác nhận)?')) return
            isReschedulingV2.value = true
            try {
                await rescheduleRemainingV2(props.data.id)
                toast.success('Đã xếp lại các trận chưa đấu')
                emit('refresh-data')
            } catch (err) {
                toast.error(err?.response?.data?.message || 'Xếp lại lịch thất bại')
            } finally {
                isReschedulingV2.value = false
            }
        }

        const onQuickScoreSavedV2 = () => {
            showSessionScoreModal.value = false
            selectedSessionMatch.value = null
            emit('refresh-data')
        }

        watch(
            () => [props.data?.id, props.data?.match_format, props.data?.participants?.length],
            ([id]) => {
                if (id && !props.data?.match_format) {
                    loadSchedulePreviewV2('partner_rotation')
                }
            },
            { immediate: true }
        )
        const selectedFormat = ref('')
        const isConfirmingFormat = ref(false)
        const isLoadingPartnerMatches = ref(false)
        const partnerMatches = ref([])
        const isStartingSession = ref(false)
        const showStandardFormatSelection = ref(false) // Toggle format selection in standard format
        const selectedCourtFilter = ref(null) // Court filter for standard format
        const assignedCourts = ref([]) // Courts that have been assigned to matches

        // Match Suggestion Modal State
        const showMatchSuggestionModal = ref(false)

        const selectedRoundData = computed(() => {
            const found = sessionSchedule.value.find(r => r.round_number === currentRound.value) || null
            console.log('[MiniMatchScheduleTab] selectedRoundData computed:', {
                currentRound: currentRound.value,
                scheduleLength: sessionSchedule.value.length,
                found: found
            })
            return found
        })

        // Kiểm tra có bất kỳ trận nào trong toàn bộ session schedule không
        const hasAnyMatchInSchedule = computed(() => {
            if (!Array.isArray(sessionSchedule.value)) return false
            return sessionSchedule.value.some(round => Array.isArray(round?.matches) && round.matches.length > 0)
        })

        // Mở modal tạo trận cho vòng hiện tại (dùng khi session ongoing nhưng rounds trống)
        const openCreateMatchForCurrentRound = () => {
            // Lấy round hiện tại để truyền roundNumber
            const round = selectedRoundData.value
            if (round?.round_number) {
                currentRound.value = round.round_number
            }
            showCreateMiniMatchModal.value = true
        }

        // Kiểm tra có trận nào đã có kết quả được lưu thực sự trong session
        // Khi đã có kết quả thật (không phải status mặc định) thì không nên cho đổi thể thức.
        // Tiêu chí: phải có score thực sự (> 0) trong results_by_sets hoặc score_1/score_2.
        // KHÔNG dựa vào match.status vì backend có thể set status mặc định khi tạo trận.
        const hasCompletedMatchInSession = computed(() => {
            if (!Array.isArray(sessionSchedule.value) || sessionSchedule.value.length === 0) return false
            return sessionSchedule.value.some(round => {
                if (!Array.isArray(round?.matches) || round.matches.length === 0) return false
                return round.matches.some(match => {
                    // Có results_by_sets với dữ liệu thực sự (ít nhất 1 score > 0)
                    if (match.results_by_sets && Object.keys(match.results_by_sets).length > 0) {
                        for (const set of Object.values(match.results_by_sets)) {
                            if (Array.isArray(set)) {
                                for (const r of set) {
                                    if (r?.score != null && Number(r.score) > 0) return true
                                }
                            }
                        }
                    }
                    // Có score_1 hoặc score_2 thực sự > 0
                    const s1 = match.score_1
                    const s2 = match.score_2
                    if ((s1 != null && Number(s1) > 0) || (s2 != null && Number(s2) > 0)) {
                        return true
                    }
                    return false
                })
            })
        })

        // Có thể đổi thể thức không?
        // - Chưa có format: luôn cho đổi (chọn lần đầu)
        // - Session FINISHED: KHÔNG cho đổi
        // - Session ONGOING: chỉ cho đổi khi chưa có trận nào có kết quả
        // - Session PENDING_GROUP/READY/null: luôn cho đổi
        const canChangeMatchFormat = computed(() => {
            if (!props.data?.match_format) return true
            if (effectiveSessionStatus.value === SESSION_STATUS.FINISHED) return false
            if (effectiveSessionStatus.value === SESSION_STATUS.ONGOING) {
                return !hasCompletedMatchInSession.value
            }
            return true
        })

        const selectedSessionMatch = ref(null)
        const sessionRRMatch = ref(null)
        const showRRMatchModal = ref(false)
        const showSessionScoreModal = ref(false)
        const sessionScores = ref([{ team1: 0, team2: 0 }])
        const isSavingSessionScore = ref(false)

        const onMatchClick = async (match) => {
            if (props.isCreator || props.isReferee) {
                sessionRRMatch.value = match
                showRRMatchModal.value = true
                return
            }
            selectedSessionMatch.value = match
            // Initialize scores from existing results
            if (match.results_by_sets && Object.keys(match.results_by_sets).length > 0) {
                const r = match.results_by_sets
                const team1Id = match.team1?.id
                const team2Id = match.team2?.id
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
                sessionScores.value = sets.length > 0 ? sets : [{ team1: 0, team2: 0 }]
            } else {
                sessionScores.value = [{ team1: 0, team2: 0 }]
            }
            showSessionScoreModal.value = true
        }

        const onSessionMatchUpdated = async () => {
            showSessionScoreModal.value = false
            selectedSessionMatch.value = null
            if (props.data?.id) {
                await loadSessionSchedule(props.data.id)
                await loadSessionLeaderboard(props.data.id)
            }
            emit('refresh-data')
        }

        const onSaveSessionMatchScore = async () => {
            if (!selectedSessionMatch.value || isSavingSessionScore.value) return
            isSavingSessionScore.value = true
            try {
                const match = selectedSessionMatch.value
                const sets = sessionScores.value
                    .filter(s => s.team1 > 0 || s.team2 > 0)
                    .map((score, idx) => ({
                        set_number: idx + 1,
                        results: [
                            { team: 'team1', score: Number(score.team1) },
                            { team: 'team2', score: Number(score.team2) }
                        ]
                    }))

                const payload = {
                    match_id: match.id,
                    team1: match.team1?.members?.map(m => m.id) || [],
                    team2: match.team2?.members?.map(m => m.id) || [],
                    sets: sets.length > 0 ? sets : [{ set_number: 1, results: [{ team: 'team1', score: 0 }, { team: 'team2', score: 0 }] }]
                }

                await MiniMatchService.saveMiniMatch(match.mini_tournament_id, payload)
                toast.success('Đã lưu kết quả!')
                showSessionScoreModal.value = false
                selectedSessionMatch.value = null
                await loadSessionSchedule(props.data.id)
                await loadSessionLeaderboard(props.data.id)
                emit('refresh-data')
            } catch (err) {
                toast.error(err.response?.data?.message || 'Lỗi khi lưu kết quả')
            } finally {
                isSavingSessionScore.value = false
            }
        }

        const confirmRemoval = () => {
            showDeleteModal.value = true;
        };

        const pagination = ref({
            current_page: 1,
            last_page: 1,
            per_page: 10,
            total: 0
        })

        const visiblePages = computed(() => {
            const total = pagination.value.last_page
            const current = pagination.value.current_page
            const delta = 2

            if (total <= 7) {
                return Array.from({ length: total }, (_, i) => i + 1)
            }

            const pages = []
            const left = Math.max(2, current - delta)
            const right = Math.min(total - 1, current + delta)

            pages.push(1)
            if (left > 2) pages.push('...')

            for (let i = left; i <= right; i++) {
                pages.push(i)
            }

            if (right < total - 1) pages.push('...')
            pages.push(total)

            return pages
        })

        const getMiniMatches = async (miniTournamentId, page = 1) => {
            if (!miniTournamentId) return
            try {
                const params = {
                    page,
                    court_number: selectedCourtFilter.value || undefined
                }
                const res = await MiniMatchService.getListMiniMatches(
                    miniTournamentId,
                    params
                )

                miniMatches.value = res.data?.matches || []
                pagination.value = res.data?.meta || { current_page: 1, last_page: 1, per_page: 10, total: 0 }
                countMiniMatches.value = res.data?.meta?.total ?? 0
                selectedMiniMatches.value = []
            } catch (error) {
                toast.error(error.response?.data?.message || 'Lấy trận thi đấu thất bại');
            }
        }

        const loadAssignedCourts = async (miniTournamentId) => {
            if (!miniTournamentId) return
            try {
                const courts = await MiniMatchService.getAssignedCourts(miniTournamentId)
                assignedCourts.value = courts || []
            } catch (error) {
                assignedCourts.value = []
            }
        }

        const getUserRatingBySport = (member, sportId) => {
            if (!sportId) return 0
            const user = member?.user ?? member
            if (!user?.sports || !Array.isArray(user.sports)) return 0
            const sport = user.sports.find(s => Number(s.sport_id) === Number(sportId))
            if (!sport?.scores) return 0

            let scoreValue = 0
            if (Array.isArray(sport.scores)) {
                const scoreRecord = sport.scores.find(sc => sc?.score_type === 'vndupr_score')
                scoreValue = scoreRecord?.score_value ?? 0
            } else if (typeof sport.scores === 'object') {
                scoreValue = sport.scores.vndupr_score ?? sport.scores.personal_score ?? 0
            }

            return Number(scoreValue || 0).toFixed(1)
        }

        const getMyMiniMatches = async (miniTournamentId, page = 1) => {
            if (!miniTournamentId) return
            try {
                const res = await MiniMatchService.getListMiniMatches(
                    miniTournamentId,
                    { page, filter: 'my_matches' }
                )
                scheduledMyMiniMatches.value = res.data?.matches || []
                pagination.value = res.data?.meta || { current_page: 1, last_page: 1, per_page: 10, total: 0 }
                countMyMiniMatches.value = res.data?.meta?.total ?? 0
                selectedMiniMatches.value = []
            } catch (error) {
                toast.error(error.response?.data?.message || 'Lấy trận thi đấu thất bại');
            }
        }

        const changePage = (page) => {
            if (!pagination.value) return
            if (page < 1 || page > pagination.value.last_page) return

            pagination.value.current_page = page

            if (subActiveTab.value === 'match') {
                getMiniMatches(props.data.id, page)
            }

            if (subActiveTab.value === 'your-match') {
                getMyMiniMatches(props.data.id, page)
            }
        }

        const totalDuration = computed(() => {
            if (!Array.isArray(miniMatches.value)) return 0

            return miniMatches.value.reduce((sum, match) => {
                if (!match.started_at || !match.finished_at) return sum

                const start = new Date(match.started_at)
                const end = new Date(match.finished_at)

                const diffHours = (end - start) / (1000 * 60 * 60)

                return sum + diffHours
            }, 0)
        })

        const formatDate = (dateString) => {
            if (!dateString) return 'Chưa xác định'
            const date = new Date(dateString)
            const year = date.getFullYear() % 100
            const day = date.getDate()
            const month = date.getMonth() + 1
            const hours = date.getHours().toString().padStart(2, '0')
            const minutes = date.getMinutes().toString().padStart(2, '0')
            return `${hours}:${minutes} - ${day}/${month}/${year}`
        }

        const buildSets = (match) => {
            const r = match?.results_by_sets
            if (!r) return []

            const team1Id = match.team1?.id
            const team2Id = match.team2?.id

            const sets = []

            Object.keys(r).forEach((key) => {
                const arr = r[key]

                if (!Array.isArray(arr)) return

                let team1Score = '0'
                let team2Score = '0'

                arr.forEach(item => {
                    if (item.team?.id === team1Id) {
                        team1Score = String(item.score)
                    }
                    if (item.team?.id === team2Id) {
                        team2Score = String(item.score)
                    }
                })

                sets.push({
                    team1: team1Score,
                    team2: team2Score
                })
            })

            return sets
        }

        const toggleSelectMiniMatch = (miniMatchId, value) => {
            if (value) {
                if (selectedMiniMatches.value.length >= countMiniMatches) return
                if (!selectedMiniMatches.value.includes(miniMatchId)) {
                    selectedMiniMatches.value.push(miniMatchId)
                }
            } else {
                selectedMiniMatches.value = selectedMiniMatches.value.filter(id => id !== miniMatchId)
            }
        }

        const totalTimeMiniMatches = (countMatches) => {
            return Number.isInteger((countMatches * 15) / 60)
                ? (countMatches * 15) / 60
                : ((countMatches * 15) / 60).toFixed(2)
        }

        const cancelSelectedMiniMatches = async () => {
            if (selectedMiniMatches.value.length === 0) return

            try {
                const data = {
                    ids: selectedMiniMatches.value,
                }

                await MiniMatchService.deleteMiniMatches(data)
                selectedMiniMatches.value = []

                if (!props.data?.id) return
                try {
                    await getMiniMatches(props.data.id)
                    await getMyMiniMatches(props.data.id)
                } catch (e) {
                    console.error(e)
                }
                toast.success('Đã huỷ kèo đấu thành công');
            } catch (error) {
                toast.error(error.response?.data?.message || 'Huỷ kèo đấu thất bại');
            }
        }

        const showMiniMatchDetail = async (id) => {
            try {
                const res = await MiniMatchService.detailMiniMatches(id);
                if(res) {
                    detailData.value = res
                    showUpdateMiniMatchModal.value = true;
                }
            } catch (error) {
                toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi thực hiện thao tác này');
            }
        }

        const onMiniMatchCreated = (newMatch) => {
            showUpdateMiniMatchModal.value = false
            showCreateMiniMatchModal.value = false

            if (!props.data?.id) return
            try {
                getMiniMatches(props.data.id)
                getMyMiniMatches(props.data.id)
            } catch (e) {
                console.error(e)
            }
        }

        watch(sessionSubTab, async () => {
            console.log('[MiniMatchScheduleTab] sessionSubTab changed to:', sessionSubTab.value)
            
            if (pagination.value) {
                pagination.value.current_page = 1
            }
            selectedMiniMatches.value = []

            if (!props.data?.id) return

            if (sessionSubTab.value === 'schedule') {
                console.log('[MiniMatchScheduleTab] Loading schedule for tournament:', props.data.id)
                await loadSessionSchedule(props.data.id)
            } else if (sessionSubTab.value === 'leaderboard') {
                console.log('[MiniMatchScheduleTab] Loading leaderboard for tournament:', props.data.id)
                await loadSessionLeaderboard(props.data.id)
            }
        })

        // Load leaderboard when switching to ranking tab in standard format
        watch(subActiveTab, (tab) => {
            if (!props.data?.id) return

            const isStandard = props.data?.match_format === MATCH_FORMAT.STANDARD
            if (isStandard) {
                if (tab === 'ranking') {
                    loadSessionLeaderboard(props.data.id)
                } else if (tab === 'format') {
                    // User clicked "Thể thức" tab - show format selection
                    showStandardFormatSelection.value = true
                } else {
                    showStandardFormatSelection.value = false
                }
            }
        })

        // Auto-activate round matches when switching to a new round
        watch(currentRound, () => {
            if (sessionSubTab.value === 'schedule') {
                onActivateRound()
            }
        })

        const loadSessionSchedule = async (id) => {
            try {
                isLoadingSchedule.value = true
                const res = await MiniMatchService.getListMiniMatches(id, {})
                console.log('[MiniMatchScheduleTab] loadSessionSchedule response:', res)

                if (res.data?.rounds && Array.isArray(res.data.rounds)) {
                    // Normalize: chấp nhận cả round_number và round làm key cho số vòng
                    const normalizedRounds = res.data.rounds.map((r, idx) => ({
                        ...r,
                        round_number: r.round_number ?? r.round ?? (idx + 1),
                    }))
                    sessionSchedule.value = normalizedRounds
                    console.log('[MiniMatchScheduleTab] Session schedule loaded:', sessionSchedule.value)

                    // Ưu tiên current_round từ backend nếu có
                    const backendCurrentRound = Number(res.data.current_round)
                    const activeRound = normalizedRounds.find(r => r.status === 'active')
                    const upcomingRound = normalizedRounds.find(r => r.status === 'upcoming')
                    const firstRound = normalizedRounds[0]?.round_number ?? 1
                    if (Number.isFinite(backendCurrentRound) && normalizedRounds.some(r => r.round_number === backendCurrentRound)) {
                        currentRound.value = backendCurrentRound
                    } else {
                        currentRound.value = activeRound
                            ? activeRound.round_number
                            : (upcomingRound ? upcomingRound.round_number : firstRound)
                    }
                } else {
                    console.log('[MiniMatchScheduleTab] No rounds data found in response')
                    sessionSchedule.value = []
                }
            } catch (e) {
                console.error('[MiniMatchScheduleTab] Error loading session schedule:', e)
                sessionSchedule.value = []
            } finally {
                isLoadingSchedule.value = false
            }
        }

        const loadSessionLeaderboard = async (id) => {
            try {
                const res = await SessionService.getLeaderboard(id)
                if (res.data) {
                    sessionLeaderboardData.value = res.data
                }
            } catch (_e) {
                // Silently ignore leaderboard load errors
            }
        }

        const loadPlayerGroups = (data) => {
            if (data.participants) {
                const groups = {}
                data.participants.forEach(p => {
                    if (p.player_group) {
                        groups[p.id] = p.player_group
                    }
                })
                playerGroups.value = groups
            }
        }

        // Watch data changes to detect session-related fields
        watch(() => props.data, async (newData) => {
            if (newData) {
                console.log('[MiniMatchScheduleTab] Data changed:', {
                    match_format: newData.match_format,
                    session_status: newData.session_status,
                    id: newData.id
                })
                
                if (newData.match_format && newData.match_format !== MATCH_FORMAT.STANDARD) {
                    await loadSessionSchedule(newData.id)
                    await loadSessionLeaderboard(newData.id)
                    
                    // Init session sub-tab based on status
                    if (newData.session_status === SESSION_STATUS.ONGOING) {
                        console.log('[MiniMatchScheduleTab] Session ONGOING, showing schedule tab')
                        sessionSubTab.value = 'schedule'
                    } else if (newData.session_status === SESSION_STATUS.FINISHED) {
                        console.log('[MiniMatchScheduleTab] Session FINISHED, showing leaderboard tab')
                        sessionSubTab.value = 'leaderboard'
                    } else {
                        console.log('[MiniMatchScheduleTab] Session PENDING/NEW, showing format tab')
                        // PENDING_GROUP hoặc chưa có session_status → hiển thị tab format
                        // Để người dùng có thể bắt đầu session hoặc phân nhóm
                        sessionSubTab.value = 'format'
                    }
                }
                if (newData.match_format === MATCH_FORMAT.MIXED_GENDER || newData.match_format === MATCH_FORMAT.RANK_PAIRING) {
                    loadPlayerGroups(newData)
                }
            }
        }, { immediate: true })

// Reset sub-tabs when match_format changes (e.g. after API update via confirmFormatSelection)
// Lưu ý: watch này KHÔNG nên ghi đè sessionSubTab khi session đang ONGOING/FINISHED
// (đã được watch ở trên xử lý đúng dựa trên session_status).
watch(() => props.data?.match_format, async (newFormat, oldFormat) => {
            if (!newFormat) {
                // No format selected yet — show format selection
                sessionSubTab.value = 'format'
                subActiveTab.value = 'match'
                showStandardFormatSelection.value = false
            } else if (newFormat === MATCH_FORMAT.STANDARD) {
                // Standard format selected
                // Always show match tab by default
                subActiveTab.value = 'match'
                showStandardFormatSelection.value = false
                // Load matches data when format changes to standard
                if (props.data?.id) {
                    try {
                        await getMiniMatches(props.data.id)
                        await getMyMiniMatches(props.data.id)
                    } catch (e) {
                        console.error('Error loading matches after format change:', e)
                    }
                }
            } else {
                // Session format selected
                // Nếu session đang chạy (ONGOING/FINISHED), KHÔNG ghi đè sessionSubTab đã set ở watch trên
                const sessionStatus = props.data?.session_status
                const isSessionActive = sessionStatus === SESSION_STATUS.ONGOING ||
                    sessionStatus === SESSION_STATUS.FINISHED
                // Chỉ set 'format' khi session chưa active (PENDING_GROUP / null).
                // Nếu session đã active thì watch ở trên đã set đúng tab rồi.
                // Khi oldFormat = undefined (lần đầu mount), vẫn set 'format' vì chưa có session thực sự chạy.
                const shouldSetFormatTab = !isSessionActive
                if (shouldSetFormatTab) {
                    sessionSubTab.value = 'format'
                }
                if (newFormat === MATCH_FORMAT.PARTNER_ROTATION) {
                    loadSessionSchedule(props.data.id)
                }
            }
        })

        // Load standard format matches when data is ready OR when sub-tab changes to match
        watch(
            () => ({ id: props.data?.id, tab: subActiveTab.value }),
            ({ id, tab }) => {
                if (!id) return

                const isSessionFormat = props.data?.match_format &&
                    props.data.match_format !== 'standard'
                if (isSessionFormat) return

                if (tab === 'match') {
                    getMiniMatches(id, 1)
                    loadAssignedCourts(id)
                } else if (tab === 'your-match') {
                    getMyMiniMatches(id, 1)
                }
            },
            { immediate: true }
        )

        const onCourtFilterChange = (courtNumber) => {
            selectedCourtFilter.value = courtNumber || null
            if (props.data?.id) {
                pagination.value.current_page = 1
                getMiniMatches(props.data.id, 1)
            }
        }

        const allParticipantsGrouped = computed(() => {
            const confirmed = confirmedParticipants.value
            if (!confirmed || confirmed.length === 0) return false
            return confirmed.every(p => playerGroups.value[p.id])
        })

        const onStartWithGroups = async () => {
            isStartingSession.value = true
            try {
                const res = await SessionService.startSession(props.data.id, 2, playerGroups.value)
                toast.success('Đã bắt đầu session!')
                sessionSchedule.value = res.data?.rounds || []
                await loadSessionLeaderboard(props.data.id)
                sessionSubTab.value = 'schedule'
                emit('refresh-data')
            } catch (e) {
                toast.error(e.response?.data?.message || 'Không thể bắt đầu session')
            } finally {
                isStartingSession.value = false
            }
        }

        const onStartPartnerRotation = async () => {
            isStartingSession.value = true
            try {
                const matchType = props.data.format === 'double' ? 'double' : 'single'
                const res = await SessionService.startSession(props.data.id, 2, {}, matchType)
                toast.success('Đã bắt đầu session!')
                sessionSchedule.value = res.data?.rounds || []
                await loadSessionLeaderboard(props.data.id)
                sessionSubTab.value = 'schedule'
                emit('refresh-data')
            } catch (e) {
                toast.error(e.response?.data?.message || 'Không thể bắt đầu session')
            } finally {
                isStartingSession.value = false
            }
        }

        // Session ends automatically when all matches complete (checkSessionCompletion).
        // The button only refreshes leaderboard and switches tab.
        const finishSession = async () => {
            try {
                await loadSessionLeaderboard(props.data.id)
                sessionSubTab.value = 'leaderboard'
            } catch (e) {
                toast.error(e.response?.data?.message || 'Không thể tải bảng xếp hạng')
            }
        }

        // Rounds activate automatically when the previous round completes (checkSessionCompletion).
        // Manual activation is no longer needed.
        const onActivateRound = async () => {
            // intentionally no-op
        }

        const onCreateSchedule = async () => {
            isCreatingSchedule.value = true
            try {
                const res = await SessionService.startSession(props.data.id, 2, playerGroups.value)
                toast.success('Đã tạo lịch thi đấu!')
                sessionSchedule.value = res.data?.rounds || []
                await loadSessionLeaderboard(props.data.id)
                emit('refresh-data')
            } catch (e) {
                toast.error(e.response?.data?.message || 'Không thể tạo lịch đấu')
            } finally {
                isCreatingSchedule.value = false
            }
        }

        const onSelectFormat = async (format) => {
            emit('select-format', format)
        }

        const openFormatConfirm = (format) => {
            if (format === MATCH_FORMAT.PARTNER_ROTATION) {
                if (props.data.format !== 'double') {
                    toast.error('Xoay vòng partner chỉ áp dụng cho kèo đấu đôi.')
                    return
                }
                const cnt = confirmedParticipantsCount.value
                if (cnt < 6 || cnt > 8) {
                    toast.error('Xoay vòng partner cần từ 6 đến 8 người đã xác nhận.')
                    return
                }
            }
            selectedFormat.value = format
            showFormatConfirm.value = true
        }

        const formatConfirmLabel = computed(() => {
            const labels = {
                standard: 'Tiêu chuẩn',
                partner_rotation: 'Xoay vòng partner',
                mixed_gender: 'Mix nam nữ',
                rank_pairing: 'Ghép hạng A/B',
            }
            return labels[selectedFormat.value] || selectedFormat.value
        })

        const confirmFormatSelection = async () => {
            if (!selectedFormat.value) {
                toast.error('Vui lòng chọn thể thức thi đấu.')
                return
            }
            isConfirmingFormat.value = true
            try {
                const previousFormat = props.data?.match_format

                // Reset state trước khi đổi format để tránh hiển thị data cũ
                sessionSchedule.value = []
                sessionLeaderboardData.value = {}
                currentRound.value = 1
                playerGroups.value = {}
                miniMatches.value = []
                scheduledMyMiniMatches.value = []
                selectedMiniMatches.value = []

                // Xóa matches của format cũ trước khi đổi sang format mới
                // Backend validation `canUpdateMatchFormat` chặn khi còn matches trong DB,
                // nên phải xóa TẤT CẢ matches cũ TRƯỚC khi update match_format.
                // Lưu ý: response structure khác nhau giữa standard (matches[]) và session (rounds[])
                if (previousFormat && props.data?.id && previousFormat !== selectedFormat.value) {
                    const allRes = await MiniMatchService.getListMiniMatches(props.data.id, { page: 1 })
                    let allMatches = []

                    // Standard format: trả { matches: [...] } (flat)
                    if (Array.isArray(allRes?.matches) && allRes.matches.length > 0) {
                        allMatches = allRes.matches
                    }
                    // Session format (mixed_gender/rank_pairing/partner_rotation): trả { rounds: [{ matches: [...] }] }
                    else if (Array.isArray(allRes?.rounds) && allRes.rounds.length > 0) {
                        for (const round of allRes.rounds) {
                            if (Array.isArray(round?.matches)) {
                                allMatches.push(...round.matches)
                            }
                        }
                    }

                    if (allMatches.length > 0) {
                        const idsToDelete = allMatches.map(m => m?.id).filter(Boolean)
                        if (idsToDelete.length > 0) {
                            // Gọi deleteMiniMatches - throw lỗi nếu backend reject
                            await MiniMatchService.deleteMiniMatches({ ids: idsToDelete })
                            console.log('[confirmFormatSelection] Deleted', idsToDelete.length, 'matches from previous format', previousFormat)
                        }
                    }
                }

                await updateMiniTournamentByClub(props.clubId, props.data.id, { match_format: selectedFormat.value })

                // Switch tab based on new format after successful update
                if (selectedFormat.value === MATCH_FORMAT.STANDARD) {
                    // Standard format - switch to match tab and load matches
                    subActiveTab.value = 'match'
                    sessionSubTab.value = 'format' // Reset session sub-tab
                    // Reset pagination and load matches
                    if (pagination.value) {
                        pagination.value.current_page = 1
                    }
                    await getMiniMatches(props.data.id)
                    await getMyMiniMatches(props.data.id)
                } else if (selectedFormat.value === MATCH_FORMAT.MIXED_GENDER || selectedFormat.value === MATCH_FORMAT.RANK_PAIRING) {
                    sessionSubTab.value = 'group'
                } else {
                    sessionSubTab.value = 'schedule'
                }

                emit('refresh-data')
                showFormatConfirm.value = false
                toast.success('Đã chốt thể thức thi đấu!')
            } catch (error) {
                console.error('[confirmFormatSelection] error:', error)
                toast.error(error.response?.data?.message || 'Không thể chốt thể thức.')
            } finally {
                isConfirmingFormat.value = false
            }
        }

        const isSessionFormat = computed(() => {
            return props.data?.match_format && props.data.match_format !== MATCH_FORMAT.STANDARD
        })

        const sessionStatus = computed(() => props.data?.session_status)

        const effectiveSessionStatus = computed(() => {
            if (sessionStatus.value) return sessionStatus.value
            // Nếu chưa set session_status nhưng đã có match_format → coi như PENDING_GROUP
            if (props.data?.match_format) return SESSION_STATUS.PENDING_GROUP
            return null
        })

        const sessionStatusLabel = computed(() => {
            const s = sessionStatus.value
            if (!s) return null
            const labels = {
                pending_group: 'Chờ phân nhóm',
                ready: 'Sẵn sàng bắt đầu',
                ongoing: 'Đang đấu',
                finished: 'Đã kết thúc',
            }
            return labels[s] || s
        })

        const confirmedParticipantsCount = computed(() => {
            const participants = props.data?.participants || []
            return participants.filter(p => p.is_confirmed && !p.is_absent).length
        })

        const sessionParticipantGroups = computed(() => {
            const participants = props.data?.participants || []
            const male = participants
                .filter(p => p.is_confirmed && !p.is_absent && p.player_group === 'male')
                .map(p => p.id)
            const female = participants
                .filter(p => p.is_confirmed && !p.is_absent && p.player_group === 'female')
                .map(p => p.id)
            const a = participants
                .filter(p => p.is_confirmed && !p.is_absent && p.player_group === 'a')
                .map(p => p.id)
            const b = participants
                .filter(p => p.is_confirmed && !p.is_absent && p.player_group === 'b')
                .map(p => p.id)
            return { male, female, a, b }
        })

        const confirmedParticipants = computed(() => {
            const participants = props.data?.participants || [];
            
            // Debug: log first participant structure
            if (participants.length > 0) {
                console.log('[MiniMatchScheduleTab] Sample participant:', JSON.stringify(participants[0], null, 2));
            }
            
            const result = participants.filter(p => {
                if (!p.is_confirmed) return false;
                if (p.is_absent) return false;
                
                // Nếu có entry_fee, check payment status
                if (props.data.entry_fee > 0) {
                    return p.payment_status === 'confirmed';
                }
                
                return true;
            });
            
            console.log('[MiniMatchScheduleTab] Total participants:', participants.length);
            console.log('[MiniMatchScheduleTab] Confirmed participants:', result.length);
            console.log('[MiniMatchScheduleTab] Entry fee:', props.data.entry_fee);
            
            return result;
        })

        const groupCounts = computed(() => {
            const male = confirmedParticipants.value.filter(p => playerGroups.value[p.id] === 'male').length
            const female = confirmedParticipants.value.filter(p => playerGroups.value[p.id] === 'female').length
            const a = confirmedParticipants.value.filter(p => playerGroups.value[p.id] === 'a').length
            const b = confirmedParticipants.value.filter(p => playerGroups.value[p.id] === 'b').length
            const total = male + female + a + b
            return { male, female, a, b, totalSelected: total }
        })

        const groupValidationError = computed(() => {
            if (props.data?.match_format === MATCH_FORMAT.MIXED_GENDER) {
                if (groupCounts.value.male > 0 && groupCounts.value.female > 0 && groupCounts.value.male < 3) {
                    return 'Cần ít nhất 3 nam đã phân nhóm để bắt đầu.'
                }
                if (groupCounts.value.female > 0 && groupCounts.value.male > 0 && groupCounts.value.female < 3) {
                    return 'Cần ít nhất 3 nữ đã phân nhóm để bắt đầu.'
                }
            }
            if (props.data?.match_format === MATCH_FORMAT.RANK_PAIRING) {
                if (groupCounts.value.a > 0 && groupCounts.value.b > 0 && groupCounts.value.a < 3) {
                    return 'Cần ít nhất 3 hạng A đã phân nhóm để bắt đầu.'
                }
                if (groupCounts.value.b > 0 && groupCounts.value.a > 0 && groupCounts.value.b < 3) {
                    return 'Cần ít nhất 3 hạng B đã phân nhóm để bắt đầu.'
                }
            }
            return null
        })

        const canSaveGroups = computed(() => {
            if (props.data?.match_format === MATCH_FORMAT.MIXED_GENDER) {
                return groupCounts.value.male >= 3 && groupCounts.value.female >= 3
            }
            if (props.data?.match_format === MATCH_FORMAT.RANK_PAIRING) {
                return groupCounts.value.a >= 3 && groupCounts.value.b >= 3
            }
            return false
        })

        const assignGroup = (participantId, group) => {
            if (playerGroups.value[participantId] === group) {
                // Toggle off
                playerGroups.value = { ...playerGroups.value, [participantId]: '' }
            } else {
                playerGroups.value = { ...playerGroups.value, [participantId]: group }
            }
        }

        // Match Suggestion Handler
        const onMatchSuggestionAccepted = async (data) => {
            console.log('[MiniMatchScheduleTab] Match suggestion accepted:', data);
            
            try {
                const match = data.suggestion.match;

                // The suggestion API returns team members under `members`, while
                // the save API expects a flat array of user IDs for each team.
                const getUserIds = (team) => (team?.members || [])
                    .map(member => member.user_id ?? member.user?.id)
                    .filter(Boolean);

                const team1 = getUserIds(match.team1);
                const team2 = getUserIds(match.team2);

                if (
                    !team1.length ||
                    !team2.length ||
                    team1.length !== match.team1?.members?.length ||
                    team2.length !== match.team2?.members?.length
                ) {
                    toast.error('Chưa thể tạo trận từ gợi ý có người chơi khách');
                    return;
                }

                const payload = {
                    team1,
                    team2,
                    team1_name: match.team1?.name,
                    team2_name: match.team2?.name,
                };
                
                console.log('[MiniMatchScheduleTab] Saving match:', payload);
                
                // Call save API
                await MiniMatchService.saveMiniMatch(props.data.id, payload);
                
                showMatchSuggestionModal.value = false;
                toast.success('Đã tạo trận đấu thành công!');
                
                // Refresh data
                emit('refresh-data');
            } catch (error) {
                console.error('Save match error:', error);
                // Show detailed error message
                const errorData = error.response?.data;
                if (errorData?.errors) {
                    // Laravel validation errors
                    const validationErrors = Object.values(errorData.errors).flat().join(', ');
                    toast.error(validationErrors || 'Lỗi xác thực dữ liệu');
                } else if (errorData?.message) {
                    toast.error(errorData.message);
                } else {
                    toast.error('Có lỗi xảy ra khi tạo trận');
                }
            }
        }

        return {
            MiniMatchCard,
            activeTab,
            subActiveTab,
            tabs,
            subtabs,
            showUpdateMiniMatchModal,
            showCreateMiniMatchModal,
            CreateMiniMatch,
            miniMatches,
            countMiniMatches,
            scheduledMyMiniMatches,
            countMyMiniMatches,
            totalDuration,
            buildSets,
            formatDate,
            selectedMiniMatches,
            toggleSelectMiniMatch,
            cancelSelectedMiniMatches,
            totalTimeMiniMatches,
            DeleteConfirmationModal,
            showDeleteModal,
            confirmRemoval,
            showMiniMatchDetail,
            detailData,
            props,
            onMiniMatchCreated,
            getUserRatingBySport,
            pagination,
            visiblePages,
            changePage,
            // Session (Round Robin)
            sessionSchedule,
            sessionLeaderboardData,
            currentRound,
            isLoadingSchedule,
            isCreatingSchedule,
            selectedRoundData,
            hasAnyMatchInSchedule,
            openCreateMatchForCurrentRound,
            hasCompletedMatchInSession,
            canChangeMatchFormat,
            playerGroups,
            isSessionFormat,
            sessionStatus,
            sessionStatusLabel,
            finishSession,
            onCreateSchedule,
            sessionSubTab,
            sessionSubtabs: SESSION_SUBTABS,
            onSelectFormat,
            MATCH_FORMAT,
            SESSION_STATUS,
            MiniTournamentLeaderboard,
            SessionScheduleRound,
            confirmedParticipantsCount,
            sessionParticipantGroups,
            showFormatConfirm,
            selectedFormat,
            isConfirmingFormat,
            isLoadingPartnerMatches,
            partnerMatches,
            openFormatConfirm,
            formatConfirmLabel,
            confirmFormatSelection,
            confirmedParticipants,
            groupCounts,
            effectiveSessionStatus,
            groupValidationError,
            allParticipantsGrouped,
            assignGroup,
            isStartingSession,
            onStartWithGroups,
            onStartPartnerRotation,
            selectedSessionMatch,
            sessionRRMatch,
            showRRMatchModal,
            showSessionScoreModal,
            onMatchClick,
            onSessionMatchUpdated,
            onActivateRound,
            sessionScores,
            isSavingSessionScore,
            onSaveSessionMatchScore,
            showStandardFormatSelection,
            selectedCourtFilter,
            assignedCourts,
            onCourtFilterChange,
            // Match Suggestion
            showMatchSuggestionModal,
            onMatchSuggestionAccepted,
            schedulePreview,
            isReschedulingV2,
            loadSchedulePreviewV2,
            handleRescheduleRemainingV2,
            onQuickScoreSavedV2,
        }
    }
}

</script>

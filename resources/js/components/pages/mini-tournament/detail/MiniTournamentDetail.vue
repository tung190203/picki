<template src="./MiniTournamentDetail.html"></template>

<script>
import {computed, onBeforeUnmount, onMounted, ref, watch} from 'vue'
import { ArrowTrendingUpIcon, ChevronRightIcon, LinkIcon, LockClosedIcon, LockOpenIcon, PaperAirplaneIcon, PhotoIcon, QrCodeIcon } from '@heroicons/vue/24/solid'
import {
    CalendarDaysIcon,
    MapPinIcon,
    CircleStackIcon,
    UserIcon,
    PencilIcon,
    XCircleIcon,
    UserGroupIcon as UserMultiple,
    UsersIcon,
    CreditCardIcon,
    ClipboardDocumentCheckIcon,
    FaceSmileIcon,
    MegaphoneIcon,
    CheckIcon,
    XMarkIcon
} from '@heroicons/vue/24/outline'
import UserCard from '@/components/molecules/UserCard.vue'
import InviteGroup from '@/components/molecules/InviteGroup.vue'
import * as MiniTournamnetService from '@/service/miniTournament.js'
import * as MiniParticipantService from '@/service/miniParticipant.js'
import * as ClubService from '@/service/club.js'
import { addGuest } from '@/service/guest.js'
import { useRoute, useRouter } from 'vue-router'
import ShareAction from '@/components/molecules/ShareAction.vue'
import ShareCardMini from '@/components/pages/mini-tournament/shared/ShareCardMini.vue'
import { formatEventDate } from '@/composables/formatDatetime.js'
import { useMiniTournamentPermission } from '@/composables/useMiniTournamentPermission.js'
import { TABS } from '@/data/mini/index.js'
import debounce from "lodash.debounce";
import {toast} from "vue3-toastify";
import {storeToRefs} from "pinia";
import { useUserStore } from '@/store/auth';
import * as MiniTournamentStaffService from '@/service/miniTournamentStaff.js';
import QRcodeModal from '@/components/molecules/QRcodeModal.vue';
import DeleteConfirmationModal from '@/components/molecules/DeleteConfirmationModal.vue';
import CancelRecurrenceModal from '@/components/molecules/CancelRecurrenceModal.vue';
import MiniMatchScheduleTab from '@/components/molecules/mini-match-schedule-tab/MiniMatchScheduleTab.vue'
import ChatFormMiniTournament from '@/components/organisms/ChatFormMiniTournament.vue'
import PromotionModal from '@/components/organisms/PromotionModal.vue'
import MiniTournamentPaymentModal from '@/components/pages/mini-tournament/partials/MiniTournamentPaymentModal.vue'
import MiniTournamentSubmitReceiptModal from '@/components/pages/mini-tournament/partials/MiniTournamentSubmitReceiptModal.vue'
import MiniTournamentLedgerModal from '@/components/pages/mini-tournament/partials/MiniTournamentLedgerModal.vue'
import MiniTournamentCandidatesModal from '@/components/pages/mini-tournament/partials/MiniTournamentCandidatesModal.vue'
import MiniTournamentCancelScopeModal from '@/components/pages/mini-tournament/partials/MiniTournamentCancelScopeModal.vue'
import {
    publishMiniV2,
    unpublishMiniV2,
    closeMiniSessionV2,
    reopenMiniSessionV2,
    updateMiniSettingsV2,
    admitParticipantV2,
    undoParticipantActionV2,
    leaveMiniV2,
    withdrawMiniV2,
} from '@/service/miniTournamentV2.js'
import AddGuestModal from '@/components/pages/mini-tournament/partials/AddGuestModal.vue'
import MemberActionModal from '@/components/molecules/MemberActionModal.vue'
import UploadAvatarModal from '@/components/molecules/UploadAvatarModal.vue'
import {
    markMiniParticipantCheckIn,
    markMiniParticipantAbsent,
    selfCheckInMini,
    selfMarkAbsentMini,
    adminConfirmMiniParticipant,
} from '@/service/miniParticipant.js'

export default {
    name: 'MiniTournamentDetail',
    components: {
        ArrowTrendingUpIcon,
        ChevronRightIcon,
        LinkIcon,
        LockClosedIcon,
        LockOpenIcon,
        PaperAirplaneIcon,
        PhotoIcon,
        QrCodeIcon,
        CalendarDaysIcon,
        MapPinIcon,
        CircleStackIcon,
        PencilIcon,
        XCircleIcon,
        UserMultiple,
        UserIcon,
        UsersIcon,
        CreditCardIcon,
        ClipboardDocumentCheckIcon,
        FaceSmileIcon,
        CheckIcon,
        XMarkIcon,
        MiniMatchScheduleTab,
        QRcodeModal,
        UserCard,
        InviteGroup,
        ShareAction,
        DeleteConfirmationModal,
        CancelRecurrenceModal,
        ChatFormMiniTournament,
        PromotionModal,
        MiniTournamentPaymentModal,
        MiniTournamentSubmitReceiptModal,
        MiniTournamentLedgerModal,
        MiniTournamentCandidatesModal,
        MiniTournamentCancelScopeModal,
        AddGuestModal,
        MegaphoneIcon,
        MemberActionModal,
        UploadAvatarModal,
        ShareCardMini,
    },

    setup() {
        const route = useRoute()
        const router = useRouter()
        const userStore = useUserStore()
        const { getUser } = storeToRefs(userStore)
        const id = route.params.id
        const mini = ref([])
        const activeTab = ref('detail')
        const subActiveTab = ref('ranking')
        const autoApprove = ref(false)
        const showInviteModal = ref(false)
        const showCreateMatchModal = ref(false)
        const tabs = TABS
        const searchQuery = ref('')
        const inviteType = ref('participant')
        const selectedStaffRole = ref(3) // RBAC v2: mặc định mời Trọng tài
        const activeScope = ref('all');
        const inviteGroupData = ref({ result: [] });
        const selectedClub = ref(null);
        const clubs = ref([])
        const showQRCodeModal = ref(false);
        const invitePage = ref(1);
        const isLoadingMoreInvite = ref(false);
        const hasMoreInvite = ref(true);
        const miniTournamentLink = window.location.href;
        const descriptionModel = ref('');
        const isEditingDescription = ref(false);
        const showDeleteModal = ref(false);
        const showCancelRecurrenceModal = ref(false);
        const isPromotionModalOpen = ref(false);
        const currentParticipant = ref(null)
        const isUserConfirmed = ref(false)
        const showDelineMiniParticipantModal = ref(false)
        const showPaymentModal = ref(false)
        const showSubmitPaymentModal = ref(false)
        const showAddGuestModal = ref(false)
        const showShareCardModal = ref(false)
        const showUploadAvatarModal = ref(false)
        const selectedMemberForAvatar = ref(null)

        // V2 UI state
        const showLedgerV2Modal = ref(false)
        const showCandidatesV2Modal = ref(false)
        const showCancelScopeV2Modal = ref(false)
        const v2Busy = ref(false)
        const undoState = ref(null)
        let undoTimer = null

        const triggerUndoBar = (token, label) => {
            if (!token) return
            undoState.value = { token, label }
            if (undoTimer) clearTimeout(undoTimer)
            undoTimer = setTimeout(() => { undoState.value = null }, 7000)
        }

        const lifecycleBadge = computed(() => {
            const st = mini.value?.lifecycle_status
            const map = {
                draft: { label: 'Nháp', cls: 'bg-gray-200 text-gray-700' },
                published: { label: 'Đã công bố', cls: 'bg-blue-100 text-blue-700' },
                playing: { label: 'Đang chơi', cls: 'bg-emerald-100 text-emerald-700' },
                closed: { label: 'Đã chốt buổi', cls: 'bg-slate-200 text-slate-800' },
                cancelled: { label: 'Đã huỷ', cls: 'bg-red-100 text-red-700' },
            }
            return map[st] || null
        })

        const waitlistParticipants = computed(() =>
            (mini.value?.participants || [])
                .filter((p) => p.slot_status === 'waitlist')
                .sort((a, b) => (a.waitlist_position || 999) - (b.waitlist_position || 999))
        )

        const runV2 = async (fn, successMsg) => {
            v2Busy.value = true
            try {
                const res = await fn()
                if (successMsg) toast.success(successMsg)
                await detailMiniTournament(id)
                return res
            } catch (err) {
                toast.error(err?.response?.data?.message || 'Thao tác thất bại')
            } finally {
                v2Busy.value = false
            }
        }

        const handlePublishV2 = () => runV2(() => publishMiniV2(id), 'Đã công bố kèo đấu')
        const handleUnpublishV2 = () => runV2(() => unpublishMiniV2(id), 'Đã chuyển kèo về nháp')
        const handleCloseSessionV2 = () => {
            if (!window.confirm('Chốt buổi sẽ bỏ các trận chưa đấu và gửi BXH vào Chat. Tiếp tục?')) return
            runV2(() => closeMiniSessionV2(id), 'Đã chốt buổi thành công')
        }
        const handleReopenSessionV2 = () => runV2(() => reopenMiniSessionV2(id), 'Đã mở lại buổi chơi')
        const handleToggleInviteAutoJoin = (val) =>
            runV2(() => updateMiniSettingsV2(id, { invite_auto_join: val }), val ? 'Đã bật: Mời là vào kèo luôn' : 'Đã tắt: Mời là vào kèo luôn')
        const handleAdmitWaitlist = (pid) =>
            runV2(() => admitParticipantV2(id, pid), 'Đã đưa người dự bị vào chính thức')
        const handleLeaveV2 = () => {
            if (!window.confirm('Bạn có chắc muốn rời kèo đấu này?')) return
            runV2(() => leaveMiniV2(id), 'Bạn đã rời kèo thành công')
        }
        const handleWithdrawV2 = () => runV2(() => withdrawMiniV2(id), 'Đã rút yêu cầu tham gia')
        const handleUndoParticipantV2 = async () => {
            if (!undoState.value?.token) return
            const token = undoState.value.token
            undoState.value = null
            await runV2(() => undoParticipantActionV2(id, token), 'Đã hoàn tác thành công')
        }

        // Realtime subscribe private-mini-tournament.{id}
        const debouncedRealtimeReload = debounce(() => {
            detailMiniTournament(id)
        }, 500)

        onMounted(() => {
            if (window.Echo && id) {
                try {
                    window.Echo.private(`mini-tournament.${id}`).listen('.mini_tournament.updated', () => {
                        debouncedRealtimeReload()
                    })
                } catch (e) {
                    // Echo channel unavailable
                }
            }
        })

        onBeforeUnmount(() => {
            if (undoTimer) clearTimeout(undoTimer)
            if (window.Echo && id) {
                try {
                    window.Echo.leave(`mini-tournament.${id}`)
                } catch (e) {
                    // ignore
                }
            }
        })

        const isDescriptionChanged = computed(() => {
            return descriptionModel.value !== mini.value.description;
        });

        const setupDescription = () => {
            descriptionModel.value = mini.value.description || '';
            isEditingDescription.value = true;
        };

        const handleInvite = async (user) => {
            if (inviteType.value === 'staff') {
                // Mời từ sidebar "Mời nhóm" - thêm vào ban tổ chức với role từ selectedStaffRole
                // Cả user thật và CLB guest (is_guest=true) đều truyền user_id.
                await inviteStaff(user.id, Number(selectedStaffRole.value) || 3)
            } else {
                // Mời từ tab người tham gia - gom tất cả user (cả thật lẫn CLB guest) vào user_ids rồi gọi 1 lần.
                await invite([user.id]);
            }
            await detailMiniTournament(id);
        }

        const copyLink = () => {
            showShareCardModal.value = true
        }

        const goToEditPage = () => {
            router.push({
                name: 'edit-mini-tournament',
                params: { id: mini.value.id }
            });
        };

        const getUserScore = (user) => {
            if (!user?.sports?.length || !mini.value?.sport?.id) {
                return '0'
            }

            const matchedSport = user.sports.find(s => s.sport_id === mini.value.sport.id)

            if (!matchedSport?.scores) {
                return '0'
            }

            const scores = matchedSport.scores
            if (scores.vndupr_score) {
                return parseFloat(scores.vndupr_score).toFixed(1)
            }

            if (scores.personal_score) {
                return parseFloat(scores.personal_score).toFixed(1)
            }

            return '0'
        }

        const detailMiniTournament = async (id) => {
            try {
                const response = await MiniTournamnetService.getMiniTournamentById(id)
                mini.value = response
                autoApprove.value = response.auto_approve

                if (response.description) {
                    isEditingDescription.value = true;
                }
                descriptionModel.value = response.description || '';
            } catch (error) {
                console.error('Error fetching mini tournament:', error)
            }
        }

        const updateMiniTournament = async (id, payload) => {
            try {
                const formData = new FormData()
                Object.entries(payload).forEach(([key, raw]) => {
                    if (raw === undefined || raw === null) return

                    // Recurring schedule: expand thành các field con như phía clubs
                    if (key === 'recurring_schedule' && typeof raw === 'object') {
                        const value = raw || {}
                        if (value.period) {
                            formData.append('recurring_schedule[period]', value.period)
                        }
                        if (Array.isArray(value.week_days) && value.week_days.length) {
                            value.week_days.forEach((day, index) => {
                                formData.append(`recurring_schedule[week_days][${index}]`, day)
                            })
                        }
                        if (value.recurring_date) {
                            formData.append('recurring_schedule[recurring_date]', value.recurring_date)
                        }
                        return
                    }

                    let value = raw
                    if (typeof value === 'boolean') {
                        value = value ? '1' : '0'
                    }
                    formData.append(key, value)
                })

                const updated = await MiniTournamnetService.updateMiniTournament(id, formData)
                mini.value = { ...mini.value, ...updated }
                toast.success('Cập nhật thông tin kèo đấu thành công!')
            } catch (error) {
                if (error.response?.status === 409 && error.response?.data?.error_code === 'CONFIRM_CLEAR_MATCHES') {
                    const count = error.response?.data?.data?.matches_to_delete ?? 0
                    const msg = error.response?.data?.message || `Đổi thể thức sẽ xoá ${count} trận đã xếp. Bạn có chắc muốn tiếp tục?`
                    if (window.confirm(msg)) {
                        await updateMiniTournament(id, { ...payload, confirm_clear_matches: true })
                    }
                    return
                }
                toast.error(error.response?.data?.message || 'Đã xảy ra lỗi khi cập nhật thông tin giải đấu.')
            }
        }

        const toggleAutoApprove = debounce(async () => {
            autoApprove.value = !autoApprove.value
            await updateAutoApprove(autoApprove.value)
        }, 300)

        const updateAutoApprove = async (value) => {
            try {
                const update = await baseSetColumnUpdateMiniTournament()
                update.auto_approve = value
                await updateMiniTournament(mini.value.id, update)
                autoApprove.value = value
            } catch (error) {
            }
        }

        // Backend RBAC v2 trả staff.organizer/staff/referee (số ít).
        const organizersList = computed(
            () => mini.value?.staff?.organizer ?? []
        )
        const refereesList = computed(
            () => mini.value?.staff?.referee ?? []
        )
        const btcList = computed(
            () => mini.value?.staff?.staff ?? []
        )

        const isCreator = computed(() => {
            return organizersList.value.some(
                staff => staff.user?.id === getUser.value.id
            )
        })

        const isReferee = computed(() => {
            return refereesList.value.some(
                staff => staff.user?.id === getUser.value.id
            )
        })

        // === RBAC v2: 3-role permission composable ===
        // - Admin ↔ organizer (role=1)
        // - BTC   ↔ staff (role=2)
        // - Trọng tài ↔ referee (role=3)
        // FE dùng các computed canX để ẩn/hiện nút thay vì hard-code.
        const {
            isAdmin,
            isBTC,
            canEditRules,
            canDelete,
            canManageParticipants,
            canCheckIn,
            canOperateMatches,
            canScore,
            canManageFinance,
            canAssignRoles,
            canAssignReferee,
        } = useMiniTournamentPermission(mini, computed(() => getUser.value?.id))

        // Tất cả người tham gia (confirmed, chưa checkin, chưa vắng) - base cho các section
        const allParticipants = computed(() => {
            if (!mini.value?.participants) return []
            return mini.value.participants.filter(p => p.is_confirmed && !p.checked_in_at && !p.is_absent && !p.is_declined)
        })

        // User ids already participating or with a pending invite — used to gray out invite button.
        const invitedUserIds = computed(() => {
            if (!mini.value?.participants) return []
            const ids = new Set()
            for (const p of mini.value.participants) {
                if (p.is_declined) continue
                const uid = p.user?.id ?? p.user_id
                if (uid != null) ids.add(Number(uid))
            }
            return Array.from(ids)
        })

        // Đã check-in (confirmed + checked_in + not absent)
        const checkedInParticipants = computed(() => {
            if (!mini.value?.participants) return []
            return mini.value.participants.filter(p => p.is_confirmed && p.checked_in_at && !p.is_absent && !p.is_declined)
        })

        // Đã báo vắng (is_absent = true)
        const absentParticipants = computed(() => {
            if (!mini.value?.participants) return []
            return mini.value.participants.filter(p => p.is_absent && !p.is_declined)
        })

        // Người tham gia: đã thanh toán (hoặc kèo không thu phí) - dùng cho hiển thị
        // Tránh overlap với unpaidParticipants: chỉ hiển thị user đã thanh toán
        const displayedParticipants = computed(() => {
            if (!mini.value?.participants) return []
            return mini.value.participants.filter(
                p => p.is_confirmed === true
                && p.payment_status === 'confirmed'
                && !p.checked_in_at
                && !p.is_absent
                && !p.is_declined
            )
        })

        // Chưa thanh toán: user đã xác nhận tham gia nhưng chưa thanh toán VÀ chưa check-in
        // Tránh overlap với displayedParticipants/checkedInParticipants: loại trừ đã check-in
        const unpaidParticipants = computed(() => {
            if (!mini.value?.participants) return []
            return mini.value.participants.filter(
                p => p.is_confirmed === true
                && p.payment_status !== 'confirmed'
                && !p.checked_in_at
                && !p.is_absent
                && !p.is_declined
            )
        })

        // Chờ xác nhận: người tự xin (is_invited=false) + người được mời (is_invited=true) chưa xác nhận, chưa declined
        const pendingParticipants = computed(() => {
            if (!mini.value?.participants) return []
            return mini.value.participants.filter(p => p.is_confirmed === false && p.is_invited === false && !p.is_declined)
        })

        const invitedParticipants = computed(() => {
            if (!mini.value?.participants) return []
            return mini.value.participants.filter(p => p.is_confirmed === false && p.is_invited === true && !p.is_declined)
        })

        // Gộp: chờ xác nhận = pending (tự xin) + invited (được mời)
        const waitingConfirmationParticipants = computed(() => {
            return [...pendingParticipants.value, ...invitedParticipants.value]
        })

        // Guest section đầy khi: allParticipants >= max_players
        const isGuestSectionFull = computed(() => {
            return allParticipants.value.length >= (mini.value?.max_players || 0)
        })

        // Tổng số người tham gia đã xác nhận (không bị từ chối và không báo vắng)
        const confirmedParticipantsCount = computed(() => {
            if (!Array.isArray(mini.value?.participants)) return 0
            return mini.value.participants.filter(
                p => p.is_confirmed === true && !p.is_declined && !p.is_absent
            ).length
        })

        // Kiểm tra kèo đã qua giờ bắt đầu chưa (dùng để ẩn nút Hủy bỏ)
        const isPastStartTime = computed(() => {
            if (!mini.value?.start_time) return false
            const start = new Date(mini.value.start_time)
            if (Number.isNaN(start.getTime())) return false
            return Date.now() >= start.getTime()
        })

        const isAutoSplitPaymentReady = computed(() => {
            if (!mini.value?.has_fee) return false
            if (!mini.value?.auto_split_fee) return true

            if (mini.value?.auto_payment_created) return true

            // Fallback cho dữ liệu cũ chưa có auto_payment_created:
            // auto-split chỉ coi là đã chia khoản thu khi xuất hiện trạng thái chờ/nộp tiền.
            return (mini.value?.participants || []).some((p) =>
                p.payment_status === 'pending' || p.payment_status === 'paid' || p.payment_status === 'waiting_confirm'
            )
        })

        const canShowPaymentButton = computed(() => {
            if (!mini.value?.has_fee) return false
            if (!mini.value?.auto_split_fee) return true
            return isAutoSplitPaymentReady.value
        })

        // Organizer: luôn thấy nút quản lý thanh toán sau khi trận đấu hoàn tất
        const canManagePayments = computed(() => {
            if (!mini.value?.has_fee) return false
            if (!isCreator.value) return false
            if (!mini.value?.auto_split_fee) return true
            return isAutoSplitPaymentReady.value
        })

        const isCurrentUserParticipant = computed(() => {
            return mini.value?.participants?.some(
                p => p.user?.id === getUser.value?.id
            )
        })

        const showMemberActionModal = ref(false)
        const selectedMember = ref(null)

        // Dialog xác nhận xóa tất cả
        const showDeleteAllConfirm = ref(false)
        const deleteAllTarget = ref([])
        const deleteAllCount = ref(0)
        const isDeletingAll = ref(false)

        const openDeleteAllConfirm = (participants) => {
            if (!participants || participants.length === 0) {
                toast.warning('Không có người chơi nào để xóa')
                return
            }
            deleteAllTarget.value = participants
            deleteAllCount.value = participants.length
            showDeleteAllConfirm.value = true
        }

        const closeDeleteAllConfirm = () => {
            if (isDeletingAll.value && deleteAllTarget.value.length > 0) return
            showDeleteAllConfirm.value = false
            deleteAllTarget.value = []
            deleteAllCount.value = 0
            isDeletingAll.value = false
        }

        const confirmDeleteAll = async () => {
            isDeletingAll.value = true
            const participantIds = deleteAllTarget.value.map(p => p.id)
            try {
                await MiniTournamnetService.deleteAllParticipants(participantIds)
                toast.success(`Đã xóa ${participantIds.length} người chơi`)
                showDeleteAllConfirm.value = false
                deleteAllTarget.value = []
                deleteAllCount.value = 0
                isDeletingAll.value = false
            } catch (error) {
                toast.error(error.response?.data?.message || 'Xóa thất bại')
                isDeletingAll.value = false
                return
            }
            try {
                await detailMiniTournament(id)
            } catch (e) {
                // bỏ qua lỗi refresh
            }
        }

        const openMemberActionModal = (param) => {
            if (param && typeof param === 'object') {
                if (param.target && param.currentTarget) return

                const isGuest = Boolean(param.is_guest || (!param.user?.id && !param.userId))
                const participantId = param.participant_id || param.id
                const realUserId = isGuest ? null : (param.user?.id || param.userId)

                selectedMember.value = {
                    ...param,
                    id: participantId,
                    participant_id: participantId,
                    name: param.user?.full_name || param.guest_name || param.name,
                    avatar: param.user?.avatar_url || param.guest_avatar || param.avatar,
                    rating: param.rating,
                    checked_in_at: param.checked_in_at || null,
                    is_absent: param.is_absent || false,
                    is_guest: isGuest,
                    current_staff_role: lookupCurrentStaffRole(realUserId),
                    user: realUserId ? { id: realUserId, full_name: param.user?.full_name || param.name, avatar_url: param.user?.avatar_url || param.avatar } : null
                }
            } else {
                selectedMember.value = { id: param, participant_id: param }
            }
            showMemberActionModal.value = true
        }

        // Tra cứu role hiện tại của user trong staff list (organizer/staff/referee)
        const lookupCurrentStaffRole = (userId) => {
            if (!userId || !mini.value?.staff) return null
            const all = [
                ...(mini.value.staff.organizer ?? []),
                ...(mini.value.staff.staff ?? []),
                ...(mini.value.staff.referee ?? []),
            ]
            const row = all.find((s) => s?.user?.id === userId)
            return row?.role ?? null
        }

        const handleMemberSetRole = async ({ member, role }) => {
            if (!member || !role) return
            const targetUserId = member.user?.id || member.userId
            if (!targetUserId) {
                toast.error('Không xác định được user cần gán vai trò.')
                return
            }
            try {
                if (member.current_staff_role) {
                    // Đã là staff → cập nhật role
                    await MiniTournamentStaffService.updateMiniTournamentStaffRole(id, targetUserId, role)
                    toast.success('Đã cập nhật vai trò thành công')
                } else {
                    // Chưa là staff → thêm mới
                    await MiniTournamentStaffService.addMiniTournamentStaff(id, targetUserId, role)
                    toast.success('Đã thêm vào ban tổ chức')
                }
                showMemberActionModal.value = false
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Cập nhật vai trò thất bại')
            }
        }

        const handleMemberViewProfile = (member) => {
            if (member?.is_guest || !member?.user?.id) {
                toast.info('CLB guest (khách vãng lai) không có hồ sơ cá nhân.')
                return
            }
            router.push(`/profile/${member.user?.id}`)
        }

        const handleMemberCheckIn = async (member) => {
            try {
                await markMiniParticipantCheckIn(id, member.id)
                toast.success('Đã đánh dấu check-in thành công!')
                if (member) member.checked_in_at = new Date().toISOString()
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Đã xảy ra lỗi khi đánh dấu check-in.')
            }
        }

        const handleMemberAbsent = async (member) => {
            try {
                await markMiniParticipantAbsent(id, member.id)
                toast.success('Đã đánh dấu vắng mặt thành công!')
                if (member) member.is_absent = true
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Đã xảy ra lỗi khi đánh dấu vắng mặt.')
            }
        }

        const handleMemberSelfCheckIn = async (member) => {
            try {
                await selfCheckInMini(id)
                toast.success('Check-in thành công!')
                if (member) member.checked_in_at = new Date().toISOString()
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Đã xảy ra lỗi khi check-in.')
            }
        }

        const handleMemberSelfAbsent = async (member) => {
            try {
                await selfMarkAbsentMini(id)
                toast.success('Đã báo vắng thành công!')
                if (member) member.is_absent = true
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Đã xảy ra lỗi khi báo vắng.')
            }
        }

        const handleMemberAdminConfirm = async (member) => {
            try {
                const participantId = member.participant_id ?? member.id
                await adminConfirmMiniParticipant(id, participantId)
                toast.success('Đã xác nhận VĐV thành công!')
                if (member) member.is_confirmed = true
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Đã xảy ra lỗi khi xác nhận VĐV.')
            }
        }

        const openUploadAvatarModal = (member) => {
            selectedMemberForAvatar.value = member
            showUploadAvatarModal.value = true
        }

        const handleUploadAvatarSuccess = async () => {
            await detailMiniTournament(id)
        }

        const openPromotionModal = () => {
            isPromotionModalOpen.value = true;
        };

        const handlePaymentSubmitSuccess = async () => {
            await detailMiniTournament(id);
        };

        const getPaymentStatusBadgeClass = (status) => {
            switch(status) {
                case 'confirmed':
                    return 'bg-green-100 text-green-700'
                case 'pending':
                    return 'bg-yellow-100 text-yellow-700'
                case 'cancelled':
                    return 'bg-red-100 text-red-700'
                default:
                    return 'bg-gray-100 text-gray-700'
            }
        }

        const getPaymentStatusLabel = (status) => {
            switch(status) {
                case 'confirmed':
                    return 'Đã xác nhận'
                case 'pending':
                    return 'Chờ thanh toán'
                case 'cancelled':
                    return 'Đã hủy'
                default:
                    return 'Không xác định'
            }
        }

        const openInviteModalDefault = async () => {
            inviteType.value = 'staff'
            activeScope.value = 'all'
            await getInviteGroupData()
            showInviteModal.value = true
        }

        const openInviteModalStaff = async (role = 3) => {
            inviteType.value = 'staff'
            selectedStaffRole.value = role
            activeScope.value = 'all'
            await getInviteGroupData()
            showInviteModal.value = true
        }

        const inviteComplete = async (result) => {
            if (result && result.invited_count > 0) {
                try {
                    await detailMiniTournament(id);
                } catch (error) {
                    // eslint-disable-next-line no-console
                    console.error('Error refreshing tournament after auto-invite:', error);
                }
            }
        }

        const openInviteModalWithFriends = async () => {
            inviteType.value = 'participant'
            activeScope.value = 'friends'
            await getInviteGroupData()
            showInviteModal.value = true
        }

        const openInviteModalArea = async () => {
            inviteType.value = 'participant'
            activeScope.value = 'all'
            await getInviteGroupData()
            showInviteModal.value = true
        }

        const getInviteGroupData = async ({ loadMore = false } = {}) => {
            if (activeScope.value === 'club' && !selectedClub.value) {
                inviteGroupData.value = { result: [] };
                return;
            }

            if (isLoadingMoreInvite.value) return;

            if (!loadMore) {
                invitePage.value = 1;
                hasMoreInvite.value = true;
            }
            if (!hasMoreInvite.value) return;

            isLoadingMoreInvite.value = true;

            const subTabMap = { all: 'all', club: 'same_club', friends: 'friends' };
            const subTab = subTabMap[activeScope.value] || 'all';

            try {
                const { result, meta } = await MiniParticipantService.searchUsersForInvite({
                    keyword: searchQuery.value || '',
                    subTab,
                    clubId: activeScope.value === 'club' ? selectedClub.value : null,
                    miniTournamentId: id,
                    page: invitePage.value,
                    perPage: 20,
                });

                if (loadMore) {
                    inviteGroupData.value = {
                        result: [...(inviteGroupData.value?.result || []), ...result],
                    };
                } else {
                    inviteGroupData.value = { result };
                }

                const lastPage = meta?.last_page ?? null;
                if (result.length < 20 || (lastPage && invitePage.value >= lastPage)) {
                    hasMoreInvite.value = false;
                } else {
                    invitePage.value++;
                }
            } catch (e) {
                if (!loadMore) {
                    inviteGroupData.value = { result: [] };
                }
            } finally {
                isLoadingMoreInvite.value = false;
            }
        };

        const getMyClubs = async () => {
            try {
                const response = await ClubService.myClubs();
                clubs.value = response || [];

                if (clubs.value.length === 0) {
                    selectedClub.value = null;
                } else {
                    selectedClub.value = clubs.value[0].id;
                }
            } catch (e) {
                clubs.value = [];
                selectedClub.value = null;
            }
        };

        const onSearchChange = debounce(async (query) => {
            searchQuery.value = query;
            await getInviteGroupData({ loadMore: false });
        }, 300);

        const onScopeChange = async (scope) => {
            activeScope.value = scope;
            await getInviteGroupData({ loadMore: false });
        };

        const onClubChange = async (clubId) => {
            selectedClub.value = clubId;
            await getInviteGroupData({ loadMore: false });
        };

        const loadMoreInviteUsers = async () => {
            await getInviteGroupData({ loadMore: true });
        };

        const invite = async (friendId, _legacy = null) => {
            const uIds = friendId == null ? [] : (Array.isArray(friendId) ? friendId : [friendId]);
            try {
                // RBAC v2: 1 user_ids chung (cả thật lẫn CLB guest is_guest=true), không còn virtual_ids.
                await MiniParticipantService.sendInvitation(id, uIds, false);
                toast.success('Đã gửi lời mời thành công!');
            } catch (error) {
                toast.error(error.response?.data?.message || 'Đã xảy ra lỗi khi gửi lời mời.');
            }
        };

        const inviteStaff = async (userId, role) => {
            try {
                // RBAC v2: role bắt buộc (1=Admin, 2=BTC, 3=Trọng tài)
                // Mặc định lấy từ selectedStaffRole; fallback 3 (Trọng tài).
                const roleNum = Number(role ?? selectedStaffRole.value) || 3
                // Cả user thật và CLB guest đều truyền user_id (User.is_guest=true).
                await MiniTournamentStaffService.addMiniTournamentStaff(id, userId, roleNum)
                toast.success('Thêm thành công')
            } catch (error) {
                toast.error(error.response?.data?.message || 'Đã xảy ra lỗi khi thêm.');
            }
        };

        const showQRCode = () => {
            showQRCodeModal.value = true;
        }

        const handleRemoveStaff = async (staffId, staffUserId, staffName, staffAvatar) => {
            // Xoá role trong kèo (không xoá user khỏi participant list).
            // staffId ở đây là MiniTournamentStaff.id (pivot row id) từ UserCard :id="item.id".
            if (!staffId) {
                toast.error('Không xác định được thành viên ban tổ chức cần xoá.')
                return
            }
            try {
                await MiniTournamentStaffService.removeMiniTournamentStaff(id, staffId)
                toast.success(`Đã xoá ${staffName || 'thành viên'} khỏi ban tổ chức`)
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Xoá vai trò thất bại')
            }
        }

        const handleRemoveUser = async (data) => {
            // Support both old format (id only) and new format (object)
            const miniParticipantId = typeof data === 'object' ? data?.id : data;
            try {
                await MiniParticipantService.deleteMiniParticipant(miniParticipantId);
                toast.success('Đã xóa người chơi khỏi kèo đấu');
                await detailMiniTournament(id);
            } catch (error) {
                toast.error(error.response?.data?.message || 'Xóa người chơi thất bại');
            }
        };

        const saveDescription = async () => {
            const update = await baseSetColumnUpdateMiniTournament()
            update.description = descriptionModel.value

            await updateMiniTournament(mini.value.id, update);
            mini.value.description = descriptionModel.value;
            isEditingDescription.value = false;
        };

        const baseSetColumnUpdateMiniTournament = async () => {
            return {
                sport_id: mini.value.sport?.id,
                name: mini.value.name,
                description: mini.value.description,
                start_time: mini.value.start_time,
                end_time: mini.value.end_time,
                duration: mini.value.duration,
                competition_location_id: mini.value.competition_location?.id,
                is_private: mini.value.is_private,
                has_fee: mini.value.has_fee,
                auto_split_fee: mini.value.auto_split_fee,
                fee_description: mini.value.fee_description,
                fee_amount: mini.value.fee_amount,
                max_players: mini.value.max_players,
                min_rating: mini.value.min_rating,
                max_rating: mini.value.max_rating,
                set_number: mini.value.set_number,
                base_points: mini.value.base_points,
                points_difference: mini.value.points_difference,
                max_points: mini.value.max_points,
                gender: mini.value.gender,
                apply_rule: mini.value.apply_rule,
                allow_cancellation: mini.value.allow_cancellation,
                cancellation_duration: mini.value.cancellation_duration,
                auto_approve: mini.value.auto_approve,
                allow_participant_add_friends: mini.value.allow_participant_add_friends,
                recurring_schedule: mini.value.recurring_schedule,
                status: mini.value.status,
            }
        };

        const confirmRemoval = () => {
            // Kiểm tra xem kèo có thuộc chuỗi lặp lại không
            const seriesId = mini.value.recurrence_series_id
            if (seriesId) {
                showCancelRecurrenceModal.value = true;
            } else {
                showDeleteModal.value = true;
            }
        };

        const removeMiniTournament = async () => {
            const id = mini.value.id
            try {
                await MiniTournamnetService.deleteMiniTournament(id)
                toast.success('Xoá kèo đấu thành công!')
                setTimeout(() => {
                    router.push('/')
                }, 1500)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Đã xảy ra lỗi khi xoá giải đấu.')
            }
        }

        const cancelRecurrenceSeries = async () => {
            const id = mini.value.id
            try {
                const res = await MiniTournamnetService.cancelRecurrenceSeries(id)
                const deletedCount = res?.deleted_count ?? 0
                const skipped = Array.isArray(res?.skipped) ? res.skipped : []
                if (skipped.length > 0) {
                    const reasons = skipped
                        .map((s) => `${s.name || '#' + s.id} (${s.reason})`)
                        .join('; ')
                    toast.warning(`Đã hủy ${deletedCount} buổi. Còn ${skipped.length} buổi không hủy được: ${reasons}`)
                } else {
                    toast.success('Đã hủy toàn bộ chuỗi kèo đấu lặp lại!')
                }
                setTimeout(() => {
                    router.push('/')
                }, 1500)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Đã xảy ra lỗi khi hủy chuỗi kèo đấu.')
            }
        }

        const openPaymentModal = () => {
            if (!mini.value?.id) return
            if (!mini.value.has_fee) {
                toast.error('Kèo này không thu phí tham gia.')
                return
            }
            if (mini.value.auto_split_fee && !isAutoSplitPaymentReady.value) {
                toast.info('Kèo chia phí tự động, chỉ thanh toán sau khi hệ thống chia khoản thu.')
                return
            }
            showPaymentModal.value = true
        }

        const openSubmitPaymentModal = () => {
            if (!mini.value?.id) return
            if (!mini.value.has_fee) {
                toast.error('Kèo này không thu phí tham gia.')
                return
            }
            if (mini.value.auto_split_fee && !isAutoSplitPaymentReady.value) {
                toast.info('Kèo chia phí tự động, chỉ thanh toán sau khi hệ thống chia khoản thu.')
                return
            }
            showSubmitPaymentModal.value = true
        }

        const openAddGuestModal = () => {
            if (!mini.value?.id) return
            showAddGuestModal.value = true
        }

        const handleAddGuestSuccess = async () => {
            await detailMiniTournament(id)
        }

        const handlePaymentButtonClick = () => {
            if (isCreator.value) {
                // Chủ kèo: mở modal quản lý thanh toán
                openPaymentModal()
            } else {
                // Member hoặc user bình thường: mở modal thanh toán
                openSubmitPaymentModal()
            }
        }


        const publicMiniTournament = async () => {
            const newStatus = mini.value.status === 1 ? 2 : 1;
            let res = null;

            try {
                const update = await baseSetColumnUpdateMiniTournament()
                update.status = newStatus

                res = await updateMiniTournament(mini.value.id, update);
                if (res && res.status) {
                    mini.value.status = res.status;
                } else {
                    mini.value.status = newStatus;
                }
            } catch (error) {
            }
        }

        const joinerMiniTournament = async () => {
            const miniTournamentId = mini.value.id;
            try {
                const res = await MiniParticipantService.joinMiniTournament(miniTournamentId);
                if (res) {
                    toast.success('Tham gia kèo đấu thành công, Bạn có thể cần chờ xác nhận trước khi được bổ nhiệm vào 1 đội')
                }
            } catch (error) {
                toast.error(error.response?.data?.message || 'Lỗi khi thực hiện yêu cầu này')
            }
        }

        const confirmMiniTournament = async () => {
            const miniParticipantId =
                mini.value?.participants?.find(
                    p => p.user.id === getUser.value.id
                )?.id ?? null;
            try {
                const res = await MiniParticipantService.acceptInviteMiniTournament(miniParticipantId)
                if (res) {
                    await detailMiniTournament(id)
                    isUserConfirmed.value = true
                    toast.success('Xác nhận tham gia kèo đấu thành công')
                }
            } catch (error) {
                toast.error(error.response?.data?.message || 'Lỗi khi thực hiện yêu cầu này')
            }
        }

        const confirmDelineMiniParticipant = () => {
            showDelineMiniParticipantModal.value = true;
        };

        const declineMiniTournament = async () => {
            const miniParticipantId =
                mini.value?.participants?.find(
                    p => p.user.id === getUser.value.id
                )?.id ?? null;
            try {
                const res = await MiniParticipantService.declineMiniTournament(miniParticipantId)
                if (res.status) {
                    await detailMiniTournament(id)
                    toast.success('Từ Chối tham gia kèo đấu thành công')
                }
            } catch (error) {
                toast.error(error.response?.data?.message || 'Lỗi khi thực hiện yêu cầu này')
            }
        }

        const handleApproveParticipant = async (participantId) => {
            try {
                await MiniParticipantService.confirmMiniParticipant(participantId)
                toast.success('Đã duyệt người chơi tham gia')
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Duyệt người chơi thất bại')
            }
        }

        const handleRejectParticipant = async (participantId) => {
            try {
                await MiniParticipantService.deleteMiniParticipant(participantId)
                toast.success('Đã từ chối người chơi')
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Từ chối người chơi thất bại')
            }
        }

        const handleCancelRequest = async (participantId) => {
            try {
                await MiniParticipantService.deleteMiniParticipant(participantId)
                toast.success('Đã hủy yêu cầu tham gia')
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Hủy yêu cầu thất bại')
            }
        }

        // Update meta tags when mini tournament data changes
        watch(mini, (m) => {
            if (!m) return
            const ogImage = m.poster || ''
            const shareUrl = `https://picki.vn/mini-tournament/${id}`

            document.title = 'PICKI'
            updateMeta('og:title', m.name)
            updateMeta('og:description', m.description || `Tham gia kèo đấu Pickleball ${m.name}`)
            updateMeta('og:type', 'website')
            updateMeta('og:url', shareUrl)
            updateMeta('og:image', ogImage)
            updateMeta('og:site_name', 'PICKI')
            updateMeta('twitter:card', 'summary_large_image')
            updateMeta('twitter:title', m.name)
            updateMeta('twitter:description', m.description || '')
            updateMeta('twitter:image', ogImage)
            updateCanonical(shareUrl)
        }, { immediate: true })

        function updateMeta(name, content) {
            let el = document.querySelector(`meta[property="${name}"], meta[name="${name}"]`)
            if (!el) {
                el = document.createElement('meta')
                el.setAttribute(name.startsWith('og:') ? 'property' : 'name', name)
                document.head.appendChild(el)
            }
            el.setAttribute('content', content)
        }

        function updateCanonical(url) {
            let el = document.querySelector('link[rel="canonical"]')
            if (!el) {
                el = document.createElement('link')
                el.setAttribute('rel', 'canonical')
                document.head.appendChild(el)
            }
            el.setAttribute('href', url)
        }

        // Bulk actions
        const handleCheckInAll = async (participants) => {
            if (!participants || participants.length === 0) {
                toast.warning('Không có người chơi nào để check-in')
                return
            }
            
            try {
                const participantIds = participants.map(p => p.id)
                await MiniTournamnetService.markCheckInAll(id, participantIds)
                toast.success(`Đã check-in ${participantIds.length} người chơi`)
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Check-in thất bại')
            }
        }

        const handleMarkPaidAll = async (participants) => {
            if (!participants || participants.length === 0) {
                toast.warning('Không có người chơi nào để thanh toán')
                return
            }
            
            try {
                const participantIds = participants.map(p => p.id)
                await MiniTournamnetService.markPaidAll(id, participantIds)
                toast.success(`Đã xác nhận thanh toán cho ${participantIds.length} người chơi`)
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Xác nhận thanh toán thất bại')
            }
        }

        const handleConfirmAll = async (participants) => {
            if (!participants || participants.length === 0) {
                toast.warning('Không có người chơi nào để duyệt')
                return
            }
            
            try {
                const participantIds = participants.map(p => p.id)
                await MiniTournamnetService.confirmAllParticipants(participantIds)
                toast.success(`Đã duyệt ${participantIds.length} người chơi`)
                await detailMiniTournament(id)
            } catch (error) {
                toast.error(error.response?.data?.message || 'Duyệt thất bại')
            }
        }

        const handleDeleteAll = (participants) => {
            openDeleteAllConfirm(participants)
        }

        onMounted(async () => {
            activeTab.value = route.query.tab || 'detail'
            if (id) {
                await detailMiniTournament(id)
            }
            if (mini.value && mini.value.participants) {
                currentParticipant.value = mini.value.participants.find(
                    p => Number(p.user?.id) === Number(getUser.value.id)
                )

                if (currentParticipant.value) {
                    isUserConfirmed.value = currentParticipant.value.is_confirmed === true
                }
            }
            await getMyClubs();
            await getInviteGroupData();
        })

        return {
            ArrowTrendingUpIcon,
            ChevronRightIcon,
            LinkIcon,
            LockClosedIcon,
            LockOpenIcon,
            PaperAirplaneIcon,
            PhotoIcon,
            QrCodeIcon,
            CalendarDaysIcon,
            MapPinIcon,
            CircleStackIcon,
            PencilIcon,
            XCircleIcon,
            UserMultiple,
            UserIcon,
            UsersIcon,
            CreditCardIcon,
            ClipboardDocumentCheckIcon,
            FaceSmileIcon,
            MegaphoneIcon,
            ChatFormMiniTournament,
            DeleteConfirmationModal,
            QRcodeModal,
            UserCard,
            InviteGroup,
            activeTab,
            ShareAction,
            tabs,
            formatEventDate,
            id,
            mini,
            autoApprove,
            subActiveTab,
            showInviteModal,
            showCreateMatchModal,
            toggleAutoApprove,
            isCreator,
            isReferee,
            // RBAC v2 permission
            isAdmin,
            isBTC,
            canEditRules,
            canDelete,
            canManageParticipants,
            canCheckIn,
            canOperateMatches,
            canScore,
            canManageFinance,
            canAssignRoles,
            canAssignReferee,
            // Backward-compat staff lists (đọc cả key cũ & mới)
            organizersList,
            refereesList,
            btcList,
            inviteGroupData,
            clubs,
            activeScope,
            selectedClub,
            searchQuery,
            onSearchChange,
            isLoadingMoreInvite,
            hasMoreInvite,
            loadMoreInviteUsers,
            showQRCodeModal,
            showShareCardModal,
            miniTournamentLink,
            descriptionModel,
            isEditingDescription,
            isDescriptionChanged,
            showDeleteModal,
            showCancelRecurrenceModal,
            isPromotionModalOpen,
            openPromotionModal,
            MiniMatchScheduleTab,
            isUserConfirmed,
            currentParticipant,
            handleInvite,
            getUserScore,
            getUser,
            copyLink,
            goToEditPage,
            openInviteModalDefault,
            openInviteModalStaff,
            onScopeChange,
            onClubChange,
            openInviteModalWithFriends,
            openInviteModalArea,
            inviteComplete,
            showQRCode,
            handleRemoveStaff,
            handleRemoveUser,
            setupDescription,
            saveDescription,
            confirmRemoval,
            removeMiniTournament,
            cancelRecurrenceSeries,
            publicMiniTournament,
            joinerMiniTournament,
            confirmMiniTournament,
            confirmDelineMiniParticipant,
            declineMiniTournament,
            showDelineMiniParticipantModal,
            showPaymentModal,
            openPaymentModal,
            showSubmitPaymentModal,
            openSubmitPaymentModal,
            showAddGuestModal,
            openAddGuestModal,
            handlePaymentButtonClick,
            toast,
            allParticipants,
            checkedInParticipants,
            absentParticipants,
            displayedParticipants,
            pendingParticipants,
            invitedParticipants,
            waitingConfirmationParticipants,
            unpaidParticipants,
            isGuestSectionFull,
            confirmedParticipantsCount,
            isPastStartTime,
            handlePaymentSubmitSuccess,
            handleAddGuestSuccess,
            getPaymentStatusBadgeClass,
            getPaymentStatusLabel,
            canShowPaymentButton,
            canManagePayments,
            handleApproveParticipant,
            handleRejectParticipant,
            handleCancelRequest,
            showMemberActionModal,
            selectedMember,
            openMemberActionModal,
            handleMemberViewProfile,
            handleMemberCheckIn,
            showDeleteAllConfirm,
            deleteAllCount,
            isDeletingAll,
            closeDeleteAllConfirm,
            confirmDeleteAll,
            handleMemberAbsent,
            handleMemberSelfCheckIn,
            handleMemberSelfAbsent,
            handleMemberAdminConfirm,
            handleMemberSetRole,
            isCurrentUserParticipant,
            showUploadAvatarModal,
            selectedMemberForAvatar,
            openUploadAvatarModal,
            handleUploadAvatarSuccess,
            handleCheckInAll,
            handleMarkPaidAll,
            handleConfirmAll,
            handleDeleteAll,
            tournamentMaxPlayers: computed(() => mini.value?.max_players ?? null),
            tournamentId: computed(() => mini.value?.id ?? null),
            detailMiniTournament,
            showLedgerV2Modal,
            showCandidatesV2Modal,
            showCancelScopeV2Modal,
            v2Busy,
            undoState,
            triggerUndoBar,
            lifecycleBadge,
            waitlistParticipants,
            handlePublishV2,
            handleUnpublishV2,
            handleCloseSessionV2,
            handleReopenSessionV2,
            handleToggleInviteAutoJoin,
            handleAdmitWaitlist,
            handleLeaveV2,
            handleWithdrawV2,
            handleUndoParticipantV2,
        }
    }
}


</script>

<style scoped>
.fade-enter-active,
.fade-leave-active {
    transition: opacity 0.25s ease;
}

.fade-enter-from,
.fade-leave-to {
    opacity: 0;
}

.overflow-y-auto::-webkit-scrollbar {
    width: 0;
}

.overflow-y-auto::-webkit-scrollbar-track {
    background: #f1f1f1;
    border-radius: 10px;
}

.overflow-y-auto::-webkit-scrollbar-thumb {
    background: #cbd5e1;
    border-radius: 10px;
}

.overflow-y-auto::-webkit-scrollbar-thumb:hover {
    background: #94a3b8;
}
</style>

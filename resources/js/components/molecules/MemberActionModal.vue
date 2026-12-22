<template>
    <Teleport to="body">
        <Transition name="modal">
            <div v-if="isOpen"
                class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 backdrop-blur-sm p-4"
                @click.self="closeModal">
                <div class="bg-white rounded-lg shadow-xl w-full max-w-sm max-h-[95vh] sm:max-h-[90vh] overflow-hidden animate-scaleIn flex flex-col">
                    <!-- Header -->
                    <header class="flex items-center justify-between p-4 border-b flex-shrink-0">
                        <h2 class="text-base sm:text-lg font-semibold text-gray-800">
                            Thông tin thành viên
                        </h2>
                        <button @click="closeModal" class="text-gray-400 hover:text-gray-600">
                            <XMarkIcon class="w-5 h-5 sm:w-6 sm:h-6" />
                        </button>
                    </header>

                    <!-- Member Info -->
                    <section class="p-4 sm:p-5 overflow-y-auto flex-1">
                        <div class="flex flex-col items-center text-center mb-5">
                            <div class="relative mb-3">
                                <img :src="memberAvatar" :alt="memberName"
                                    class="w-20 h-20 rounded-full object-cover bg-gray-100"
                                    @error="event => event.target.src = defaultAvatar" />
                                <!-- Status badge -->
                                <div v-if="memberStatus !== 'normal'"
                                    class="absolute -bottom-1 -right-1 w-6 h-6 rounded-full flex items-center justify-center border-2 border-white text-white text-[9px] font-bold"
                                    :class="statusBadgeClass">
                                    <CheckBadgeIcon v-if="memberStatus === 'checked_in'" class="w-4 h-4" />
                                    <XCircleIcon v-else-if="memberStatus === 'absent'" class="w-4 h-4" />
                                </div>
                            </div>
                            <h3 class="text-base font-bold text-gray-800 mb-0.5">{{ memberName }}</h3>
                            <p class="text-sm text-gray-500 mb-1">{{ memberRating }}</p>
                            <span class="text-xs px-3 py-1 rounded-full font-medium"
                                :class="statusTextClass">
                                {{ statusText }}
                            </span>
                        </div>

                        <!-- Action Buttons -->
                        <div class="space-y-2.5">
                            <button v-if="!isGuest" @click="handleViewProfile"
                                class="w-full py-2.5 px-4 rounded-lg border border-gray-300 text-gray-700 hover:bg-gray-50 transition flex items-center justify-center gap-2 font-medium text-sm">
                                <UserIcon class="w-5 h-5" />
                                Xem hồ sơ
                            </button>

                            <!-- Organizer actions: Confirm / Check-in / Báo vắng cho VĐV -->
                            <template v-if="isOrganizer && !props.isCompleted">
                                <button v-if="!props.member?.is_confirmed" @click="handleAdminConfirm"
                                    class="w-full py-2.5 px-4 rounded-lg bg-blue-600 text-white hover:bg-blue-700 transition flex items-center justify-center gap-2 font-medium text-sm">
                                    <CheckBadgeIcon class="w-5 h-5" />
                                    Xác nhận VĐV
                                </button>
                                <div v-else
                                    class="w-full py-2.5 px-4 rounded-lg bg-green-500 text-white flex items-center justify-center gap-2 font-medium text-sm cursor-default">
                                    <CheckBadgeIcon class="w-5 h-5" />
                                    Đã xác nhận
                                </div>
                                <button v-if="!props.member?.is_absent" @click="handleCheckIn" :disabled="props.member?.checked_in_at"
                                    class="w-full py-2.5 px-4 rounded-lg transition flex items-center justify-center gap-2 font-medium text-sm"
                                    :class="props.member?.checked_in_at ? 'bg-green-500 text-white cursor-default' : 'bg-[#D72D36] text-white hover:bg-red-700'">
                                    <CheckIcon v-if="!props.member?.checked_in_at" class="w-5 h-5" />
                                    <CheckBadgeIcon v-else class="w-5 h-5" />
                                    {{ props.member?.checked_in_at ? 'Đã check-in' : 'Check-in' }}
                                </button>
                                <button v-if="!props.member?.checked_in_at" @click="handleAbsent" :disabled="props.member?.is_absent"
                                    class="w-full py-2.5 px-4 rounded-lg transition flex items-center justify-center gap-2 font-medium text-sm"
                                    :class="props.member?.is_absent ? 'bg-red-500 text-white cursor-default' : 'bg-gray-400 text-white hover:bg-gray-500'">
                                    <XMarkIcon v-if="!props.member?.is_absent" class="w-5 h-5" />
                                    <XCircleIcon v-else class="w-5 h-5" />
                                    {{ props.member?.is_absent ? 'Đã báo vắng' : 'Báo vắng' }}
                                </button>
                            <button v-if="!props.member?.is_guest" @click="handleModifyAvatar"
                                    class="w-full py-2.5 px-4 rounded-lg border border-gray-300 text-gray-700 hover:bg-gray-50 transition flex items-center justify-center gap-2 font-medium text-sm">
                                <CameraIcon class="w-5 h-5" />
                                Chụp ảnh tạm thời
                            </button>

                            <button v-if="props.canRemove" @click="handleRemove"
                                class="w-full py-2.5 px-4 rounded-lg border border-red-300 text-red-600 hover:bg-red-50 transition flex items-center justify-center gap-2 font-medium text-sm">
                                <TrashIcon class="w-5 h-5" />
                                Xoá khỏi giải
                            </button>

                            <!-- Set role trong kèo (admin / btc / trọng tài) -->
                            <div v-if="!props.member?.is_guest && canSetRole" class="pt-3 mt-1 border-t border-gray-100">
                                <p class="text-xs uppercase tracking-wider font-semibold text-gray-500 mb-2">
                                    Vai trò trong kèo
                                </p>
                                <div class="grid grid-cols-3 gap-2 mb-2">
                                    <button v-for="opt in roleOptions" :key="opt.value"
                                        type="button"
                                        @click="selectedRole = opt.value"
                                        class="py-2 px-2 rounded-lg border text-xs font-semibold transition"
                                        :class="selectedRole === opt.value
                                            ? 'bg-[#D72D36] text-white border-[#D72D36]'
                                            : 'bg-white text-gray-700 border-gray-300 hover:border-[#D72D36] hover:text-[#D72D36]'">
                                        {{ opt.label }}
                                    </button>
                                </div>
                                <p v-if="!props.member?.current_staff_role" class="text-[11px] text-gray-500 italic mb-2">
                                    Thành viên này chưa có vai trò trong kèo. Chọn vai trò rồi bấm Thêm.
                                </p>
                                <button @click="handleSetRole" :disabled="isSettingRole || !selectedRole || selectedRole === props.member?.current_staff_role"
                                    class="w-full py-2.5 px-4 rounded-lg bg-indigo-600 text-white hover:bg-indigo-700 disabled:bg-gray-300 disabled:cursor-not-allowed transition flex items-center justify-center gap-2 font-medium text-sm">
                                    <ShieldCheckIcon class="w-5 h-5" />
                                    {{ props.member?.current_staff_role ? 'Cập nhật vai trò' : 'Thêm vào ban tổ chức' }}
                                </button>
                            </div>
                            </template>

                            <!-- Participant actions: Tự check-in / Tự báo vắng (chỉ khi chính mình) -->
                            <template v-if="isSelfParticipant && !props.isCompleted">
                                <button v-if="!props.member?.is_absent" @click="handleSelfCheckIn" :disabled="props.member?.checked_in_at"
                                    class="w-full py-2.5 px-4 rounded-lg transition flex items-center justify-center gap-2 font-medium text-sm"
                                    :class="props.member?.checked_in_at ? 'bg-green-500 text-white cursor-default' : 'bg-[#D72D36] text-white hover:bg-red-700'">
                                    <CheckIcon v-if="!props.member?.checked_in_at" class="w-5 h-5" />
                                    <CheckBadgeIcon v-else class="w-5 h-5" />
                                    {{ props.member?.checked_in_at ? 'Đã check-in' : 'Tự check-in' }}
                                </button>
                                <button v-if="!props.member?.checked_in_at" @click="handleSelfAbsent" :disabled="props.member?.is_absent"
                                    class="w-full py-2.5 px-4 rounded-lg transition flex items-center justify-center gap-2 font-medium text-sm"
                                    :class="props.member?.is_absent ? 'bg-red-500 text-white cursor-default' : 'bg-gray-400 text-white hover:bg-gray-500'">
                                    <XMarkIcon v-if="!props.member?.is_absent" class="w-5 h-5" />
                                    <XCircleIcon v-else class="w-5 h-5" />
                                    {{ props.member?.is_absent ? 'Đã báo vắng' : 'Tự báo vắng' }}
                                </button>
                            </template>
                        </div>
                    </section>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { toast } from 'vue3-toastify'
import {
    XMarkIcon, UserIcon, CheckIcon, CheckBadgeIcon, XCircleIcon, CameraIcon, ShieldCheckIcon, TrashIcon
} from '@heroicons/vue/24/outline'

const props = defineProps({
    modelValue: Boolean,
    member: { type: Object, default: null },
    currentUser: { type: Object, default: null },
    tournamentType: { type: String, default: 'tournament' },
    isCurrentUserOrganizer: { type: Boolean, default: false },
    isCurrentUserParticipant: { type: Boolean, default: false },
    isCompleted: { type: Boolean, default: false },
    canRemove: { type: Boolean, default: false },
    miniTournamentId: { type: [Number, String], default: null },
})

const emit = defineEmits(['update:modelValue', 'view-profile', 'check-in', 'absent', 'self-check-in', 'self-absent', 'admin-confirm', 'modify-avatar', 'set-role', 'remove'])

const isOpen = computed({
    get: () => props.modelValue,
    set: (v) => emit('update:modelValue', v)
})

const closeModal = () => (isOpen.value = false)

const defaultAvatar = '/images/default-avatar.png'

const memberName = computed(() => {
    if (!props.member) return ''
    if (props.member.is_guest) return props.member.guest_name || 'Khách'
    return props.member.user?.full_name || props.member.name || ''
})

const memberAvatar = computed(() => {
    if (!props.member) return defaultAvatar
    if (props.member.is_guest) return props.member.guest_avatar || defaultAvatar
    return props.member.user?.avatar_url || props.member.avatar || defaultAvatar
})

const memberRating = computed(() => {
    if (!props.member) return ''
    const sport = props.member.user?.sports?.find(s =>
        s.sport_name === 'Pickleball' || s.sport_id === 1
    )
    const score = sport?.scores?.vndupr_score || sport?.scores?.dupr_score
    return score ? `Rating: ${Number(score).toFixed(1)}` : ''
})

const memberStatus = computed(() => {
    if (!props.member) return 'normal'
    if (props.member.is_absent) return 'absent'
    if (props.member.checked_in_at) return 'checked_in'
    if (props.member.is_confirmed) return 'confirmed'
    if (props.member.is_pending_confirmation) return 'pending'
    return 'unchecked'
})

const statusText = computed(() => {
    const map = {
        checked_in: 'Đã check-in',
        absent: 'Đã báo vắng',
        confirmed: 'Đã xác nhận',
        pending: 'Chờ xác nhận',
        unchecked: 'Chưa check-in',
    }
    return map[memberStatus.value] || 'Chưa check-in'
})

const statusTextClass = computed(() => {
    const map = {
        checked_in: 'bg-green-100 text-green-700',
        absent: 'bg-red-100 text-red-700',
        confirmed: 'bg-blue-100 text-blue-700',
        pending: 'bg-yellow-100 text-yellow-700',
        unchecked: 'bg-gray-100 text-gray-500',
    }
    return map[memberStatus.value] || 'bg-gray-100 text-gray-500'
})

const statusBadgeClass = computed(() => {
    const map = {
        checked_in: 'bg-green-500',
        absent: 'bg-red-500',
    }
    return map[memberStatus.value] || ''
})

const isOrganizer = computed(() => props.isCurrentUserOrganizer)
const isSelfParticipant = computed(() => {
    if (!props.member || !props.currentUser) return false
    const memberUserId = props.member.user?.id
    return props.isCurrentUserParticipant && memberUserId === props.currentUser.id
})

const canCheckIn = computed(() => {
    if (!props.member) return false
    return !props.member.checked_in_at && !props.member.is_absent
})

const canMarkAbsent = computed(() => {
    if (!props.member) return false
    return !props.member.is_absent && !props.member.checked_in_at
})

const canSelfCheckIn = computed(() => {
    if (!props.member) return false
    return !props.member.checked_in_at && !props.member.is_absent
})

const canSelfMarkAbsent = computed(() => {
    if (!props.member) return false
    return !props.member.is_absent && !props.member.checked_in_at
})

const isGuest = computed(() => {
    if (!props.member) return false
    return props.member.is_guest || !props.member.user?.id
})

const handleViewProfile = () => {
    if (isGuest.value) {
        toast.info('CLB guest (khách vãng lai) không có hồ sơ cá nhân.')
        return
    }
    emit('view-profile', props.member)
    closeModal()
}

const handleCheckIn = () => {
    emit('check-in', props.member)
}

const handleAbsent = () => {
    emit('absent', props.member)
}

const handleSelfCheckIn = () => {
    emit('self-check-in', props.member)
}

const handleSelfAbsent = () => {
    emit('self-absent', props.member)
}

const handleAdminConfirm = () => {
    emit('admin-confirm', props.member)
}

const handleModifyAvatar = () => {
    emit('modify-avatar', props.member)
}

const handleRemove = () => {
    emit('remove', props.member)
}

// === Set role (admin / btc / trọng tài) ===

const roleOptions = [
    { value: 1, label: 'Admin' },
    { value: 2, label: 'BTC' },
    { value: 3, label: 'Trọng tài' },
]

const selectedRole = ref(null)
const isSettingRole = ref(false)

watch(
    () => [props.member?.id, props.member?.current_staff_role, props.modelValue],
    ([, role]) => {
        // Có role hiện tại → chọn sẵn role đó. Chưa có role → KHÔNG chọn sẵn (null),
        // buộc admin phải chủ động chọn trước khi bấm Thêm.
        selectedRole.value = role ?? null
    },
    { immediate: true }
)

const canSetRole = computed(() => props.isCurrentUserOrganizer)

const handleSetRole = async () => {
    if (!selectedRole.value) {
        toast.info('Vui lòng chọn vai trò trước.')
        return
    }
    isSettingRole.value = true
    try {
        emit('set-role', { member: props.member, role: selectedRole.value })
    } finally {
        isSettingRole.value = false
    }
}
</script>

<style scoped>
.modal-enter-active,
.modal-leave-active {
    transition: opacity 0.25s ease;
}

.modal-enter-from,
.modal-leave-to {
    opacity: 0;
}

@keyframes scaleIn {
    from {
        transform: scale(0.9);
        opacity: 0;
    }
    to {
        transform: scale(1);
        opacity: 1;
    }
}

.animate-scaleIn {
    animation: scaleIn 0.25s ease;
}
</style>

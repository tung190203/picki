<template>
  <div v-if="isOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" @click.self="emit('close')">
    <div class="bg-white rounded-xl shadow-2xl w-full max-w-2xl max-h-[88vh] flex flex-col overflow-hidden">
      <!-- Header -->
      <div class="flex items-center justify-between px-5 py-4 border-b border-gray-100">
        <div>
          <h3 class="text-lg font-bold text-gray-900">Tìm & Mời người sát theo kèo</h3>
          <p class="text-xs text-gray-500 mt-0.5">
            Tự động lọc theo sân, CLB và kiểm tra trùng giờ thi đấu
          </p>
        </div>
        <button @click="emit('close')" class="p-1.5 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-100">✕</button>
      </div>

      <!-- Search + Filters -->
      <div class="px-5 py-3 bg-gray-50 border-b border-gray-100 space-y-2.5">
        <input
          v-model="search"
          type="text"
          placeholder="Tìm theo tên hoặc số điện thoại..."
          class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm focus:border-red-500 focus:ring-red-500 bg-white"
        />
        <div class="flex flex-wrap items-center gap-3 text-xs text-gray-700">
          <label class="flex items-center gap-1.5 cursor-pointer">
            <input type="checkbox" v-model="filters.no_conflict" class="rounded text-red-600" />
            Không trùng kèo
          </label>
          <label class="flex items-center gap-1.5">
            Khoảng cách:
            <select v-model="filters.distance" class="rounded border border-gray-200 px-2 py-1 text-xs bg-white">
              <option :value="null">Tất cả</option>
              <option :value="5">Dưới 5 km</option>
              <option :value="10">Dưới 10 km</option>
              <option :value="20">Dưới 20 km</option>
            </select>
          </label>
          <label class="flex items-center gap-1.5">
            Giới tính:
            <select v-model="filters.gender" class="rounded border border-gray-200 px-2 py-1 text-xs bg-white">
              <option :value="null">Tất cả</option>
              <option :value="1">Nam</option>
              <option :value="2">Nữ</option>
            </select>
          </label>
          <span v-if="hiddenCount > 0" class="text-[11px] text-gray-400 ml-auto">
            Đang ẩn {{ hiddenCount }} người theo bộ lọc
          </span>
        </div>
      </div>

      <!-- Candidate Groups -->
      <div class="flex-1 overflow-y-auto p-5 space-y-5">
        <div v-if="loading" class="text-center py-10 text-sm text-gray-400">Đang tìm người phù hợp...</div>
        <div v-else-if="groups.length === 0" class="text-center py-10 text-sm text-gray-500">Không tìm thấy người chơi phù hợp.</div>

        <div v-for="group in groups" :key="group.key" class="space-y-2">
          <div class="flex items-center justify-between">
            <h4 class="text-xs font-bold uppercase tracking-wide text-gray-600">
              {{ group.title }} ({{ group.total }})
            </h4>
            <button
              v-if="group.key === 'previous_session' && selectableInGroup(group).length > 0"
              @click="selectWholeGroup(group)"
              class="text-xs font-semibold text-red-600 hover:underline"
            >
              Chọn cả {{ selectableInGroup(group).length }}
            </button>
          </div>

          <div class="space-y-1.5">
            <div
              v-for="item in group.items"
              :key="item.user.id"
              class="flex items-center justify-between gap-3 p-2.5 rounded-lg border border-gray-100 hover:bg-gray-50"
            >
              <label class="flex items-center gap-3 min-w-0 flex-1 cursor-pointer">
                <input
                  type="checkbox"
                  :value="item.user.id"
                  v-model="selectedIds"
                  :disabled="item.participation !== null"
                  class="rounded text-red-600 disabled:opacity-40"
                />
                <img
                  :src="item.user.avatar_url || '/images/default-avatar.png'"
                  class="w-9 h-9 rounded-full object-cover bg-gray-100 shrink-0"
                  alt=""
                />
                <div class="min-w-0">
                  <p class="text-sm font-semibold text-gray-900 truncate">
                    {{ item.user.full_name || item.user.name }}
                    <span v-if="item.is_acquaintance" class="ml-1 text-[10px] px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700">Quen</span>
                  </p>
                  <p class="text-xs text-gray-500 truncate">
                    <span v-if="item.distance_km !== null">{{ item.distance_km }} km</span>
                    <span v-if="item.played_sessions > 0"> • {{ item.played_sessions }} buổi cùng nhau</span>
                  </p>
                  <p v-if="item.conflict" class="text-[11px] text-amber-600 truncate">
                    ⚠ Trùng lịch: {{ item.conflict.name }}
                  </p>
                </div>
              </label>

              <span
                v-if="item.participation"
                class="text-[11px] font-medium px-2 py-0.5 rounded-full shrink-0"
                :class="participationBadgeClass(item.participation)"
              >
                {{ participationLabel(item.participation) }}
              </span>
            </div>
          </div>
        </div>
      </div>

      <!-- Footer -->
      <div class="px-5 py-3.5 border-t border-gray-100 flex items-center justify-between bg-white">
        <span class="text-xs text-gray-500">Đã chọn {{ selectedIds.length }} người</span>
        <div class="flex items-center gap-2">
          <button @click="emit('close')" class="px-4 py-2 text-xs font-semibold rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200">
            Đóng
          </button>
          <button
            @click="handleInvite"
            :disabled="selectedIds.length === 0 || submitting"
            class="px-4 py-2 text-xs font-semibold rounded-lg bg-red-600 text-white hover:bg-red-700 disabled:opacity-50"
          >
            {{ inviteButtonLabel }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue';
import debounce from 'lodash.debounce';
import { toast } from 'vue3-toastify';
import { getCandidatesV2 } from '@/service/miniTournamentV2.js';
import * as MiniParticipantService from '@/service/miniParticipant.js';

const props = defineProps({
  isOpen: { type: Boolean, default: false },
  miniTournamentId: { type: [Number, String], required: true },
  inviteAutoJoin: { type: Boolean, default: true },
});

const emit = defineEmits(['close', 'invited']);

const loading = ref(false);
const submitting = ref(false);
const search = ref('');
const hiddenCount = ref(0);
const groups = ref([]);
const selectedIds = ref([]);

const filters = reactive({
  no_conflict: true,
  distance: 5,
  gender: null,
});

const allItemsMap = computed(() => {
  const map = new Map();
  groups.value.forEach((g) => g.items.forEach((i) => map.set(i.user.id, i)));
  return map;
});

const allSelectedAreAcquaintances = computed(
  () =>
    selectedIds.value.length > 0 &&
    selectedIds.value.every((id) => allItemsMap.value.get(id)?.is_acquaintance)
);

const inviteButtonLabel = computed(() => {
  if (submitting.value) return 'Đang xử lý...';
  if (props.inviteAutoJoin && allSelectedAreAcquaintances.value) {
    return `Thêm ${selectedIds.value.length} người vào kèo`;
  }
  return `Mời ${selectedIds.value.length} người`;
});

const selectableInGroup = (group) => group.items.filter((i) => i.participation === null);

const selectWholeGroup = (group) => {
  const ids = selectableInGroup(group).map((i) => i.user.id);
  selectedIds.value = Array.from(new Set([...selectedIds.value, ...ids]));
};

const participationLabel = (p) => ({ joined: 'Đã tham gia', invited: 'Đã mời', pending: 'Chờ duyệt' }[p] || p);
const participationBadgeClass = (p) =>
  ({
    joined: 'bg-emerald-100 text-emerald-700',
    invited: 'bg-blue-100 text-blue-700',
    pending: 'bg-amber-100 text-amber-700',
  }[p] || 'bg-gray-100 text-gray-600');

const fetchCandidates = async () => {
  loading.value = true;
  try {
    const data = await getCandidatesV2(props.miniTournamentId, {
      search: search.value,
      filters: {
        no_conflict: filters.no_conflict,
        distance: filters.distance,
        gender: filters.gender,
      },
    });
    hiddenCount.value = data.hidden_count || 0;
    groups.value = data.groups || [];
  } catch (err) {
    toast.error(err?.response?.data?.message || 'Không tải được danh sách gợi ý');
  } finally {
    loading.value = false;
  }
};

const debouncedFetch = debounce(fetchCandidates, 300);

watch(
  () => props.isOpen,
  (open) => {
    if (open) {
      selectedIds.value = [];
      fetchCandidates();
    }
  },
  { immediate: true }
);

watch([search, () => filters.no_conflict, () => filters.distance, () => filters.gender], () => {
  if (props.isOpen) debouncedFetch();
});

const handleInvite = async () => {
  if (selectedIds.value.length === 0) return;
  submitting.value = true;
  try {
    const res = await MiniParticipantService.inviteUserToMiniTournament(props.miniTournamentId, {
      user_ids: selectedIds.value,
    });
    const d = res?.data || res || {};
    const joined = d.joined_user_ids?.length || 0;
    const waitlisted = d.waitlisted_user_ids?.length || 0;
    const invited = d.invited_user_ids?.length || 0;
    const parts = [];
    if (joined) parts.push(`${joined} vào kèo`);
    if (waitlisted) parts.push(`${waitlisted} vào dự bị`);
    if (invited) parts.push(`${invited} đã gửi lời mời`);
    toast.success(parts.length ? parts.join(' • ') : 'Đã gửi lời mời thành công');
    selectedIds.value = [];
    emit('invited');
    emit('close');
  } catch (err) {
    toast.error(err?.response?.data?.message || 'Mời người thất bại');
  } finally {
    submitting.value = false;
  }
};
</script>

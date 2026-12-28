<template>
  <div v-if="isOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" @click.self="emit('close')">
    <div class="bg-white rounded-xl shadow-2xl w-full max-w-lg overflow-hidden">
      <!-- Header -->
      <div class="flex items-center justify-between px-5 py-4 border-b border-gray-100">
        <div>
          <h3 class="text-base font-bold text-gray-900">Nhập & Xác nhận tỉ số (Màn 7)</h3>
          <p class="text-xs text-gray-500 mt-0.5">Nhận mọi tỉ số kể cả hoà • Phiên bản #{{ matchVersion }}</p>
        </div>
        <button @click="emit('close')" class="p-1.5 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-100">✕</button>
      </div>

      <div class="p-5 space-y-4 max-h-[75vh] overflow-y-auto">
        <!-- Team headers -->
        <div class="grid grid-cols-2 gap-3 text-center">
          <div class="p-2.5 rounded-lg bg-red-50 border border-red-100">
            <p class="text-[11px] font-semibold text-red-600 uppercase">Đội 1</p>
            <p class="text-sm font-bold text-gray-900 truncate mt-0.5">{{ team1Name }}</p>
          </div>
          <div class="p-2.5 rounded-lg bg-blue-50 border border-blue-100">
            <p class="text-[11px] font-semibold text-blue-600 uppercase">Đội 2</p>
            <p class="text-sm font-bold text-gray-900 truncate mt-0.5">{{ team2Name }}</p>
          </div>
        </div>

        <!-- Quick preset for 1st set -->
        <div class="space-y-1.5">
          <p class="text-xs font-medium text-gray-600">Chạm nhanh set hiện tại (mốc {{ basePoints }} điểm):</p>
          <div class="flex flex-wrap gap-1.5">
            <button
              v-for="loserScore in quickLoserScores"
              :key="'t1-' + loserScore"
              @click="applyQuickScore(1, loserScore)"
              class="px-2.5 py-1 text-xs font-semibold rounded bg-red-50 text-red-700 hover:bg-red-100"
            >
              {{ basePoints }}-{{ loserScore }}
            </button>
            <button
              @click="applyDrawScore"
              class="px-2.5 py-1 text-xs font-semibold rounded bg-gray-100 text-gray-700 hover:bg-gray-200"
            >
              Hoà {{ basePoints }}-{{ basePoints }}
            </button>
          </div>
        </div>

        <!-- Sets list (max 5) -->
        <div class="space-y-2.5">
          <div
            v-for="(s, idx) in sets"
            :key="idx"
            class="flex items-center justify-between gap-3 p-3 rounded-lg border border-gray-200"
          >
            <span class="text-xs font-semibold text-gray-600 w-12">Set {{ idx + 1 }}</span>
            <input
              v-model.number="s.team1_score"
              type="number"
              min="0"
              max="999"
              class="w-20 text-center text-lg font-bold rounded-lg border border-gray-300 py-1.5 focus:border-red-500 focus:ring-red-500"
            />
            <span class="text-gray-400 font-bold">:</span>
            <input
              v-model.number="s.team2_score"
              type="number"
              min="0"
              max="999"
              class="w-20 text-center text-lg font-bold rounded-lg border border-gray-300 py-1.5 focus:border-blue-500 focus:ring-blue-500"
            />
            <button
              v-if="sets.length > 1"
              @click="sets.splice(idx, 1)"
              class="text-xs text-red-500 hover:underline"
            >
              Xoá
            </button>
            <span v-else class="w-6"></span>
          </div>

          <button
            v-if="sets.length < 5"
            @click="sets.push({ set_number: sets.length + 1, team1_score: 0, team2_score: 0 })"
            class="text-xs font-semibold text-blue-600 hover:underline"
          >
            + Thêm set (tối đa 5)
          </button>
        </div>

        <!-- Disable scoring + Note -->
        <div class="space-y-2.5 pt-2 border-t border-gray-100">
          <label class="flex items-center gap-2 text-xs font-medium text-gray-700 cursor-pointer">
            <input type="checkbox" v-model="disableScoring" class="rounded text-red-600" />
            Không tính điểm trình (giao hữu)
          </label>
          <input
            v-model="note"
            type="text"
            placeholder="Ghi chú trận đấu (tuỳ chọn)..."
            class="w-full rounded-lg border border-gray-200 px-3 py-2 text-xs focus:border-red-500 focus:ring-red-500"
          />
        </div>

        <!-- 409 VERSION_CONFLICT box -->
        <div v-if="conflictData" class="p-3 rounded-lg bg-amber-50 border border-amber-300 space-y-2">
          <p class="text-xs font-semibold text-amber-900">
            ⚠ Trận đấu vừa được người khác cập nhật lên phiên bản #{{ conflictData.current_version }}.
          </p>
          <div class="flex items-center gap-2">
            <button
              @click="keepLatestVersion"
              class="px-3 py-1.5 text-xs font-semibold rounded bg-white border border-amber-300 text-amber-900 hover:bg-amber-100"
            >
              Giữ bản mới
            </button>
            <button
              @click="submitScore(pendingMode, true)"
              :disabled="submitting"
              class="px-3 py-1.5 text-xs font-semibold rounded bg-red-600 text-white hover:bg-red-700"
            >
              Ghi đè bằng điểm của tôi
            </button>
          </div>
        </div>
      </div>

      <!-- Footer -->
      <div class="px-5 py-3.5 border-t border-gray-100 flex flex-wrap items-center justify-between gap-2 bg-gray-50">
        <button
          v-if="match?.status === 'completed'"
          @click="handleDispute"
          :disabled="submitting"
          class="px-3 py-2 text-xs font-semibold rounded-lg bg-amber-100 text-amber-800 hover:bg-amber-200"
        >
          Báo sai điểm
        </button>
        <div class="flex items-center gap-2 ml-auto">
          <button
            @click="submitScore('draft', false)"
            :disabled="submitting"
            class="px-3.5 py-2 text-xs font-semibold rounded-lg bg-gray-200 text-gray-800 hover:bg-gray-300"
          >
            Lưu tạm
          </button>
          <button
            @click="submitScore('confirm', false)"
            :disabled="submitting"
            class="px-4 py-2 text-xs font-semibold rounded-lg bg-red-600 text-white hover:bg-red-700 disabled:opacity-50"
          >
            {{ submitting ? 'Đang lưu...' : 'Xác nhận tỉ số' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { toast } from 'vue3-toastify';
import { scoreMatchV2, disputeMatchScoreV2 } from '@/service/miniTournamentV2.js';

const props = defineProps({
  isOpen: { type: Boolean, default: false },
  match: { type: Object, default: null },
  basePoints: { type: Number, default: 11 },
});

const emit = defineEmits(['close', 'saved']);

const submitting = ref(false);
const sets = ref([{ set_number: 1, team1_score: 0, team2_score: 0 }]);
const matchVersion = ref(1);
const disableScoring = ref(false);
const note = ref('');
const conflictData = ref(null);
const pendingMode = ref('confirm');

const quickLoserScores = computed(() => [0, 3, 5, 7, 8, 9].filter((n) => n < props.basePoints));

const team1Name = computed(() => {
  if (!props.match) return 'Đội 1';
  if (props.match.team1?.members?.length) {
    return props.match.team1.members.map((m) => m.user?.full_name || m.guest_name || 'Khách').join(' & ');
  }
  return props.match.team1?.name || 'Đội 1';
});

const team2Name = computed(() => {
  if (!props.match) return 'Đội 2';
  if (props.match.team2?.members?.length) {
    return props.match.team2.members.map((m) => m.user?.full_name || m.guest_name || 'Khách').join(' & ');
  }
  return props.match.team2?.name || 'Đội 2';
});

const initFromMatch = (m) => {
  if (!m) return;
  conflictData.value = null;
  matchVersion.value = m.match_version || 1;
  disableScoring.value = Boolean(m.disable_scoring);
  note.value = m.note || '';

  const bySets = m.results_by_sets || {};
  const keys = Object.keys(bySets);
  if (keys.length > 0) {
    sets.value = keys.map((k, idx) => {
      const pair = bySets[k] || [];
      const t1 = pair.find((r) => Number(r.team_id) === Number(m.team1?.id))?.score ?? pair[0]?.score ?? 0;
      const t2 = pair.find((r) => Number(r.team_id) === Number(m.team2?.id))?.score ?? pair[1]?.score ?? 0;
      return { set_number: idx + 1, team1_score: Number(t1), team2_score: Number(t2) };
    });
  } else {
    sets.value = [{ set_number: 1, team1_score: 0, team2_score: 0 }];
  }
};

watch(
  () => [props.isOpen, props.match],
  ([open, m]) => {
    if (open && m) initFromMatch(m);
  },
  { immediate: true }
);

const applyQuickScore = (winnerTeam, loserScore) => {
  const s = sets.value[sets.value.length - 1];
  if (winnerTeam === 1) {
    s.team1_score = props.basePoints;
    s.team2_score = loserScore;
  } else {
    s.team1_score = loserScore;
    s.team2_score = props.basePoints;
  }
};

const applyDrawScore = () => {
  const s = sets.value[sets.value.length - 1];
  s.team1_score = props.basePoints;
  s.team2_score = props.basePoints;
};

const keepLatestVersion = () => {
  if (conflictData.value?.current_match) {
    initFromMatch(conflictData.value.current_match);
    toast.info('Đã cập nhật theo bản mới nhất');
  }
  conflictData.value = null;
};

const submitScore = async (mode, forceOverwrite = false) => {
  if (!props.match?.id) return;
  pendingMode.value = mode;
  submitting.value = true;
  try {
    const normalizedSets = sets.value.map((s, idx) => ({
      set_number: idx + 1,
      team1_score: Math.max(0, Number(s.team1_score || 0)),
      team2_score: Math.max(0, Number(s.team2_score || 0)),
    }));

    const res = await scoreMatchV2(props.match.id, {
      mode,
      match_version: matchVersion.value,
      force_overwrite: forceOverwrite,
      disable_scoring: disableScoring.value,
      note: note.value || null,
      sets: normalizedSets,
    });

    toast.success(mode === 'confirm' ? 'Đã xác nhận tỉ số' : 'Đã lưu tạm tỉ số');
    conflictData.value = null;
    emit('saved', res.data);
    emit('close');
  } catch (err) {
    if (err?.response?.status === 409 && err?.response?.data?.error_code === 'VERSION_CONFLICT') {
      conflictData.value = err.response.data.data;
    } else {
      toast.error(err?.response?.data?.message || 'Lưu tỉ số thất bại');
    }
  } finally {
    submitting.value = false;
  }
};

const handleDispute = async () => {
  const reason = window.prompt('Nhập lý do báo sai điểm (tuỳ chọn):', '');
  if (reason === null) return;
  submitting.value = true;
  try {
    await disputeMatchScoreV2(props.match.id, reason || null);
    toast.success('Đã gửi báo sai điểm cho chủ kèo');
    emit('saved');
    emit('close');
  } catch (err) {
    toast.error(err?.response?.data?.message || 'Không gửi được báo sai điểm');
  } finally {
    submitting.value = false;
  }
};
</script>

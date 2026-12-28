<template>
  <div class="space-y-3">
    <div v-if="loading" class="py-8 text-center text-sm text-gray-400">Đang tải trận MLP...</div>

    <template v-else-if="detail">
      <!-- Dải tóm tắt luật MLP (đồng bộ style RallyScoreInput) -->
      <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-[#9F1239] bg-[#FFF1F2] border border-[#FECDD3] rounded-lg px-3 py-2">
        <div class="flex items-center gap-1.5 font-semibold">
          <TrophyIcon class="w-4 h-4 shrink-0 text-[#D72D36]" />
          <span>MLP {{ regularGameCount }} game</span>
          <span class="font-normal text-[#BE123C]">
            · Đến {{ detail.mlp_rules.game_to }} (cách {{ detail.mlp_rules.win_by }})
            <template v-if="detail.mlp_rules.db_enabled"> · DreamBreaker {{ detail.mlp_rules.db_to }}</template>
          </span>
        </div>
        <span
          v-if="detail.match.locked"
          class="px-2 py-0.5 rounded-full bg-[#059669] text-white text-[10px] font-bold uppercase"
        >
          Đã chốt
        </span>
      </div>

      <!-- Bảng tổng tỉ số game trận cha -->
      <div class="rounded-xl border border-gray-200 bg-gray-50/70 px-3.5 py-2.5 flex items-center justify-between gap-2">
        <div class="flex-1 min-w-0">
          <div class="text-xs font-bold text-[#111827] truncate">{{ detail.home_team.name }}</div>
          <div class="flex flex-wrap items-center gap-1 mt-0.5 text-[11px] text-gray-500">
            <span>{{ detail.home_team.gender_summary }}</span>
            <span
              v-for="w in detail.home_team.gender_warnings"
              :key="w"
              class="px-1.5 py-0.2 rounded bg-amber-100 text-amber-800 text-[10px] font-semibold"
            >{{ w }}</span>
          </div>
        </div>

        <div class="px-3.5 py-1 rounded-lg bg-white border border-gray-200 text-center shrink-0 shadow-xs">
          <div class="text-xl font-black tabular-nums leading-tight text-[#111827]">
            <span :class="liveTally.home > liveTally.away ? 'text-[#059669]' : ''">{{ liveTally.home }}</span>
            <span class="mx-1 text-gray-300 font-light">–</span>
            <span :class="liveTally.away > liveTally.home ? 'text-[#059669]' : ''">{{ liveTally.away }}</span>
          </div>
          <div v-if="detail.match.decided_by === 'dreambreaker'" class="text-[9.5px] font-bold text-[#D72D36] uppercase tracking-wide">
            DreamBreaker
          </div>
        </div>

        <div class="flex-1 min-w-0 text-right">
          <div class="text-xs font-bold text-[#111827] truncate">{{ detail.away_team.name }}</div>
          <div class="flex flex-wrap items-center justify-end gap-1 mt-0.5 text-[11px] text-gray-500">
            <span>{{ detail.away_team.gender_summary }}</span>
            <span
              v-for="w in detail.away_team.gender_warnings"
              :key="w"
              class="px-1.5 py-0.2 rounded bg-amber-100 text-amber-800 text-[10px] font-semibold"
            >{{ w }}</span>
          </div>
        </div>
      </div>

      <!-- Danh sách thẻ từng Game (gọn kiểu RallyScoreInput) -->
      <div class="space-y-2.5">
        <div
          v-for="(g, gIdx) in editableGames"
          :key="g.game_no"
          class="rounded-xl border overflow-hidden transition-all"
          :class="g.status === 'skipped'
            ? 'border-gray-200 bg-gray-50 opacity-60'
            : (g.game_type === 'dreambreaker'
                ? 'border-[#FCA5A5] bg-white'
                : (isGameFinished(g) ? 'border-emerald-300 bg-white' : 'border-gray-200 bg-white'))"
        >
          <!-- Header game -->
          <div
            class="flex items-center justify-between px-3 py-1.5 border-b"
            :class="g.game_type === 'dreambreaker' ? 'bg-[#FFF5F5] border-[#FECACA]' : 'bg-gray-50/80 border-gray-100'"
          >
            <div class="flex items-center gap-2">
              <span
                class="text-xs font-bold"
                :class="g.game_type === 'dreambreaker' ? 'text-[#D72D36]' : 'text-[#111827]'"
              >
                {{ g.game_type === 'dreambreaker' ? 'DreamBreaker' : `Game ${g.game_no}` }}
              </span>
              <span
                class="px-2 py-0.5 rounded-full text-[10.5px] font-semibold"
                :class="gameTypeBadgeClass(g.game_type)"
              >
                {{ g.type_label }}
              </span>
            </div>

            <div class="flex items-center gap-1.5">
              <span v-if="g.status === 'skipped'" class="text-[10.5px] font-semibold text-gray-400">
                Không đánh
              </span>
              <span
                v-else-if="isGameFinished(g)"
                class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-600 text-white"
              >
                {{ g.score_a > g.score_b ? detail.home_team.name : detail.away_team.name }} thắng
              </span>
              <span v-else class="text-[10.5px] text-gray-400">
                Đến {{ g.game_type === 'dreambreaker' ? detail.mlp_rules.db_to : detail.mlp_rules.game_to }}
              </span>
            </div>
          </div>

          <!-- Body game -->
          <div v-if="g.status !== 'skipped'" class="p-3 space-y-2.5">
            <!-- 2 ô chọn VĐV mỗi đội (gọn như RallyScoreInput, bấm vào để chọn) -->
            <div v-if="g.game_type !== 'dreambreaker'" class="grid grid-cols-[1fr_auto_1fr] gap-2 items-center">
              <!-- Đội nhà (2 slot) -->
              <div class="space-y-1">
                <button
                  v-for="slotIdx in [0, 1]"
                  :key="`h-${slotIdx}`"
                  type="button"
                  :disabled="detail.match.locked"
                  @click="openPicker(gIdx, 'home', slotIdx)"
                  class="w-full h-8 px-2 rounded-lg border flex items-center gap-1.5 text-left transition"
                  :class="getPickedMember(g, 'home', slotIdx)
                    ? 'border-gray-200 bg-white hover:border-[#D72D36]'
                    : 'border-dashed border-gray-300 bg-gray-50/70 hover:border-gray-400 text-gray-400'"
                >
                  <template v-if="getPickedMember(g, 'home', slotIdx)">
                    <span
                      class="w-5 h-5 rounded-full flex items-center justify-center text-white text-[9px] font-bold shrink-0"
                      :class="getPickedMember(g, 'home', slotIdx).gender === 'female' ? 'bg-pink-500' : 'bg-blue-600'"
                    >
                      {{ initials(getPickedMember(g, 'home', slotIdx).name) }}
                    </span>
                    <span class="text-[11.5px] font-semibold text-gray-800 truncate flex-1">
                      {{ getPickedMember(g, 'home', slotIdx).name }}
                    </span>
                  </template>
                  <template v-else>
                    <PlusIcon class="w-3.5 h-3.5 shrink-0" />
                    <span class="text-[11px] truncate">Chọn VĐV {{ slotIdx + 1 }}</span>
                  </template>
                </button>
              </div>

              <span class="text-[10.5px] font-bold text-gray-300">VS</span>

              <!-- Đội khách (2 slot) -->
              <div class="space-y-1">
                <button
                  v-for="slotIdx in [0, 1]"
                  :key="`a-${slotIdx}`"
                  type="button"
                  :disabled="detail.match.locked"
                  @click="openPicker(gIdx, 'away', slotIdx)"
                  class="w-full h-8 px-2 rounded-lg border flex items-center justify-end gap-1.5 text-right transition"
                  :class="getPickedMember(g, 'away', slotIdx)
                    ? 'border-gray-200 bg-white hover:border-[#1D4ED8]'
                    : 'border-dashed border-gray-300 bg-gray-50/70 hover:border-gray-400 text-gray-400'"
                >
                  <template v-if="getPickedMember(g, 'away', slotIdx)">
                    <span class="text-[11.5px] font-semibold text-gray-800 truncate flex-1">
                      {{ getPickedMember(g, 'away', slotIdx).name }}
                    </span>
                    <span
                      class="w-5 h-5 rounded-full flex items-center justify-center text-white text-[9px] font-bold shrink-0"
                      :class="getPickedMember(g, 'away', slotIdx).gender === 'female' ? 'bg-pink-500' : 'bg-blue-600'"
                    >
                      {{ initials(getPickedMember(g, 'away', slotIdx).name) }}
                    </span>
                  </template>
                  <template v-else>
                    <span class="text-[11px] truncate">Chọn VĐV {{ slotIdx + 1 }}</span>
                    <PlusIcon class="w-3.5 h-3.5 shrink-0" />
                  </template>
                </button>
              </div>
            </div>

            <!-- Cảnh báo mềm nếu chọn sai giới tính -->
            <div v-if="liveLineupWarnings(g).length" class="flex flex-wrap gap-1.5">
              <span
                v-for="w in liveLineupWarnings(g)"
                :key="w"
                class="text-[10.5px] font-medium text-[#DC2626] bg-[#FEF2F2] border border-[#FECACA] rounded px-2 py-0.5"
              >
                {{ w }}
              </span>
            </div>

            <!-- Thanh nhập điểm kiểu Horizontal Stepper (giống RallyScoreInput) -->
            <div class="flex items-center justify-between px-2.5 py-1.5 bg-gray-50/90 border border-gray-100 rounded-lg">
              <!-- Điểm đội nhà -->
              <div class="flex items-center gap-1.5">
                <button
                  v-if="!detail.match.locked"
                  type="button"
                  @click="stepScore(g, 'score_a', -1)"
                  class="w-7 h-7 bg-white border border-gray-200 hover:bg-gray-100 active:scale-95 rounded-md flex items-center justify-center text-gray-600 transition"
                >
                  <MinusIcon class="w-3.5 h-3.5" />
                </button>
                <input
                  v-model.number="g.score_a"
                  type="number"
                  min="0"
                  :disabled="detail.match.locked"
                  class="w-12 h-8 text-center font-black text-base rounded-md border tabular-nums focus:outline-none focus:ring-2 focus:ring-[#D72D36]/30"
                  :class="isGameFinished(g) && g.score_a > g.score_b
                    ? 'border-emerald-400 bg-emerald-50 text-emerald-700'
                    : 'border-gray-300 bg-white text-[#111827]'"
                />
                <button
                  v-if="!detail.match.locked"
                  type="button"
                  @click="stepScore(g, 'score_a', 1)"
                  class="w-7 h-7 bg-white border border-gray-200 hover:bg-gray-100 active:scale-95 rounded-md flex items-center justify-center text-gray-600 transition"
                >
                  <PlusIcon class="w-3.5 h-3.5" />
                </button>
              </div>

              <span class="text-xs font-bold text-gray-300">—</span>

              <!-- Điểm đội khách -->
              <div class="flex items-center gap-1.5">
                <button
                  v-if="!detail.match.locked"
                  type="button"
                  @click="stepScore(g, 'score_b', -1)"
                  class="w-7 h-7 bg-white border border-gray-200 hover:bg-gray-100 active:scale-95 rounded-md flex items-center justify-center text-gray-600 transition"
                >
                  <MinusIcon class="w-3.5 h-3.5" />
                </button>
                <input
                  v-model.number="g.score_b"
                  type="number"
                  min="0"
                  :disabled="detail.match.locked"
                  class="w-12 h-8 text-center font-black text-base rounded-md border tabular-nums focus:outline-none focus:ring-2 focus:ring-[#D72D36]/30"
                  :class="isGameFinished(g) && g.score_b > g.score_a
                    ? 'border-emerald-400 bg-emerald-50 text-emerald-700'
                    : 'border-gray-300 bg-white text-[#111827]'"
                />
                <button
                  v-if="!detail.match.locked"
                  type="button"
                  @click="stepScore(g, 'score_b', 1)"
                  class="w-7 h-7 bg-white border border-gray-200 hover:bg-gray-100 active:scale-95 rounded-md flex items-center justify-center text-gray-600 transition"
                >
                  <PlusIcon class="w-3.5 h-3.5" />
                </button>
              </div>
            </div>
          </div>
        </div>
      </div>

      <p v-if="errorMsg" class="text-xs text-[#DC2626] bg-[#FEF2F2] border border-[#FECACA] rounded-lg px-3 py-2">
        {{ errorMsg }}
      </p>
    </template>

    <!-- POPUP CHỌN VĐV NHANH (gọn, mượt, không chiếm không gian danh sách game) -->
    <Transition name="picker-fade">
      <div
        v-if="picker"
        class="fixed inset-0 z-[70] bg-black/40 backdrop-blur-[1px] flex items-center justify-center p-4"
        @click.self="picker = null"
      >
        <div class="bg-white rounded-2xl w-full max-w-sm shadow-2xl border border-gray-200 overflow-hidden">
          <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
            <div>
              <h4 class="text-sm font-bold text-[#111827]">
                Chọn VĐV {{ picker.slotIdx + 1 }} · {{ picker.side === 'home' ? detail.home_team.name : detail.away_team.name }}
              </h4>
              <p class="text-[11px] text-gray-500">
                Game {{ editableGames[picker.gIdx]?.game_no }} · {{ editableGames[picker.gIdx]?.type_label }}
              </p>
            </div>
            <button type="button" @click="picker = null" class="p-1 rounded-lg hover:bg-gray-100 text-gray-400">
              <XMarkIcon class="w-4 h-4" />
            </button>
          </div>

          <div class="p-3 space-y-1.5 max-h-72 overflow-y-auto">
            <button
              v-for="m in pickerMembers"
              :key="m.id"
              type="button"
              @click="selectPickerMember(m.id)"
              class="w-full px-3 py-2 rounded-xl border flex items-center justify-between gap-2 transition"
              :class="isPickedInCurrentGame(m.id)
                ? 'border-[#D72D36] bg-[#FFF5F5]'
                : 'border-gray-200 bg-white hover:bg-gray-50'"
            >
              <div class="flex items-center gap-2.5 min-w-0">
                <span
                  class="w-7 h-7 rounded-full flex items-center justify-center text-white text-xs font-bold shrink-0"
                  :class="m.gender === 'female' ? 'bg-pink-500' : 'bg-blue-600'"
                >
                  {{ initials(m.name) }}
                </span>
                <span class="text-xs font-semibold text-[#111827] truncate">{{ m.name }}</span>
              </div>
              <span
                class="px-2 py-0.5 rounded-full text-[10px] font-semibold shrink-0"
                :class="m.gender === 'female' ? 'bg-pink-50 text-pink-700' : (m.gender === 'male' ? 'bg-blue-50 text-blue-700' : 'bg-gray-100 text-gray-500')"
              >
                {{ m.gender === 'female' ? 'Nữ' : (m.gender === 'male' ? 'Nam' : 'Khác') }}
              </span>
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { MinusIcon, PlusIcon, XMarkIcon, TrophyIcon } from '@heroicons/vue/24/outline';
import { getMlpMatchDetail, saveMlpMatchGames, confirmMlpMatch } from '@/service/mlp.js';

const props = defineProps({
  matchId: { type: Number, required: true },
  canConfirm: { type: Boolean, default: true },
  court: { type: [Number, String], default: null },
});

const emit = defineEmits(['saved', 'confirmed']);

const loading = ref(true);
const saving = ref(false);
const errorMsg = ref('');
const detail = ref(null);
const editableGames = ref([]);
const picker = ref(null);

const regularGameCount = computed(() => detail.value?.mlp_rules?.games?.length || 4);

const initials = (name) => {
  if (!name) return '?';
  const parts = String(name).trim().split(/\s+/);
  return parts.length >= 2
    ? (parts[0][0] + parts[parts.length - 1][0]).toUpperCase()
    : name.slice(0, 2).toUpperCase();
};

const gameTypeBadgeClass = (type) => {
  if (type === 'women') return 'bg-pink-100 text-pink-700';
  if (type === 'men') return 'bg-blue-100 text-blue-700';
  if (type === 'mixed') return 'bg-purple-100 text-purple-700';
  return 'bg-[#D72D36] text-white';
};

const isGameFinished = (g) => {
  if (!detail.value || g.status === 'skipped') return false;
  const target = g.game_type === 'dreambreaker' ? detail.value.mlp_rules.db_to : detail.value.mlp_rules.game_to;
  const winBy = g.game_type === 'dreambreaker' ? detail.value.mlp_rules.db_win_by : detail.value.mlp_rules.win_by;
  const a = Number(g.score_a || 0);
  const b = Number(g.score_b || 0);
  const hi = Math.max(a, b);
  const lo = Math.min(a, b);
  if (hi < target || hi - lo < winBy) return false;
  return a !== b;
};

const liveTally = computed(() => {
  let home = 0;
  let away = 0;
  for (const g of editableGames.value) {
    if (isGameFinished(g)) {
      if (Number(g.score_a) > Number(g.score_b)) home++;
      else away++;
    }
  }
  return { home, away };
});

const memberMap = (side) => {
  const list = side === 'home' ? detail.value?.home_team?.members || [] : detail.value?.away_team?.members || [];
  return Object.fromEntries(list.map((m) => [m.id, m]));
};

const getPickedMember = (game, side, slotIdx) => {
  const arr = side === 'home' ? game.home_player_ids : game.away_player_ids;
  const id = arr?.[slotIdx];
  if (!id) return null;
  return memberMap(side)[id] || null;
};

const liveLineupWarnings = (g) => {
  if (g.game_type === 'dreambreaker') return [];
  const warnings = [];
  for (const side of ['home', 'away']) {
    const label = side === 'home' ? detail.value.home_team.name : detail.value.away_team.name;
    const picked = [getPickedMember(g, side, 0), getPickedMember(g, side, 1)].filter(Boolean);
    if (!picked.length) continue;
    const genders = picked.map((m) => m.gender);
    if (g.game_type === 'women' && genders.includes('male')) warnings.push(`${label}: có nam trong Đôi nữ`);
    if (g.game_type === 'men' && genders.includes('female')) warnings.push(`${label}: có nữ trong Đôi nam`);
    if (g.game_type === 'mixed' && picked.length === 2 && (!genders.includes('male') || !genders.includes('female'))) {
      warnings.push(`${label}: Đôi nam nữ cần 1 nam + 1 nữ`);
    }
  }
  return warnings;
};

const pickerMembers = computed(() => {
  if (!picker.value || !detail.value) return [];
  return picker.value.side === 'home'
    ? detail.value.home_team.members || []
    : detail.value.away_team.members || [];
});

const openPicker = (gIdx, side, slotIdx) => {
  picker.value = { gIdx, side, slotIdx };
};

const isPickedInCurrentGame = (memberId) => {
  if (!picker.value) return false;
  const g = editableGames.value[picker.value.gIdx];
  const arr = picker.value.side === 'home' ? g.home_player_ids : g.away_player_ids;
  return arr.includes(memberId);
};

const selectPickerMember = (memberId) => {
  if (!picker.value) return;
  const { gIdx, side, slotIdx } = picker.value;
  const g = editableGames.value[gIdx];
  const key = side === 'home' ? 'home_player_ids' : 'away_player_ids';
  const next = [...(g[key] || [])];
  // Không trùng 2 slot cùng 1 người
  const otherIdx = slotIdx === 0 ? 1 : 0;
  if (next[otherIdx] === memberId) {
    next[otherIdx] = next[slotIdx] || null;
  }
  next[slotIdx] = memberId;
  g[key] = next.filter(Boolean);
  picker.value = null;
};

const stepScore = (g, field, delta) => {
  g[field] = Math.max(0, Number(g[field] || 0) + delta);
};

const hydrate = (res) => {
  detail.value = res;
  editableGames.value = (res.games || []).map((g) => ({
    ...g,
    home_player_ids: [...(g.home_player_ids || [])],
    away_player_ids: [...(g.away_player_ids || [])],
  }));
};

const loadDetail = async () => {
  if (!props.matchId) return;
  loading.value = true;
  errorMsg.value = '';
  try {
    hydrate(await getMlpMatchDetail(props.matchId));
  } catch (e) {
    errorMsg.value = e?.response?.data?.message || 'Không thể tải dữ liệu trận MLP';
  } finally {
    loading.value = false;
  }
};

const buildPayload = () => editableGames.value.map((g) => ({
  game_no: g.game_no,
  game_type: g.game_type,
  home_player_ids: g.home_player_ids,
  away_player_ids: g.away_player_ids,
  score_a: Number(g.score_a || 0),
  score_b: Number(g.score_b || 0),
}));

const buildMeta = () => {
  const meta = {};
  const courtNum = Number(props.court);
  if (Number.isFinite(courtNum) && courtNum >= 1) {
    meta.court = courtNum;
  }
  return meta;
};

const handleSave = async () => {
  saving.value = true;
  errorMsg.value = '';
  try {
    const res = await saveMlpMatchGames(props.matchId, buildPayload(), buildMeta());
    hydrate(res);
    emit('saved', res);
  } catch (e) {
    errorMsg.value = e?.response?.data?.message || 'Không thể lưu điểm MLP';
  } finally {
    saving.value = false;
  }
};

const handleConfirm = async () => {
  saving.value = true;
  errorMsg.value = '';
  try {
    const res = await confirmMlpMatch(props.matchId, buildPayload(), buildMeta());
    hydrate(res);
    emit('confirmed', res);
  } catch (e) {
    errorMsg.value = e?.response?.data?.message || 'Không thể xác nhận trận MLP';
  } finally {
    saving.value = false;
  }
};

const isLocked = computed(() => Boolean(detail.value?.match?.locked));

watch(() => props.matchId, loadDetail);
onMounted(loadDetail);

defineExpose({
  save: handleSave,
  confirm: handleConfirm,
  saving,
  isLocked,
});
</script>

<style scoped>
input[type="number"]::-webkit-inner-spin-button,
input[type="number"]::-webkit-outer-spin-button {
  -webkit-appearance: none;
  margin: 0;
}
input[type="number"] {
  -moz-appearance: textfield;
  appearance: textfield;
}

.picker-fade-enter-active,
.picker-fade-leave-active {
  transition: opacity 0.16s ease;
}
.picker-fade-enter-from,
.picker-fade-leave-to {
  opacity: 0;
}
</style>

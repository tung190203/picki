<template>
  <div class="border border-dashed border-[#FECACA] rounded-xl p-3.5 bg-[#FFF5F5]/60 space-y-3.5">
    <div class="flex items-center justify-between gap-2">
      <div>
        <p class="text-sm font-bold text-[#B3111B]">Luật thi đấu MLP</p>
        <p class="text-[11.5px] text-[#6B7280]">Hình thức: MLP · đặt lúc tạo giải</p>
      </div>
      <span class="px-2 py-0.5 rounded-full bg-[#FEE2E2] text-[#B91C1C] text-[11px] font-bold">
        {{ local.games.length }} game{{ local.db_enabled ? ' + DreamBreaker' : '' }}
      </span>
    </div>

    <!-- Số game & Loại từng game (1..5) -->
    <div class="space-y-2">
      <div class="flex items-center justify-between">
        <span class="text-xs font-semibold text-[#374151]">Các game trong 1 trận</span>
        <div class="flex items-center gap-1.5">
          <button
            type="button"
            @click="removeGame"
            :disabled="local.games.length <= 1"
            class="w-6 h-6 rounded border border-gray-300 bg-white text-xs font-bold disabled:opacity-40"
          >−</button>
          <span class="text-xs font-bold w-6 text-center">{{ local.games.length }}</span>
          <button
            type="button"
            @click="addGame"
            :disabled="local.games.length >= 5"
            class="w-6 h-6 rounded border border-gray-300 bg-white text-xs font-bold disabled:opacity-40"
          >+</button>
        </div>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
        <div
          v-for="(g, idx) in local.games"
          :key="idx"
          class="flex items-center justify-between gap-2 bg-white rounded-lg border border-gray-200 px-2.5 py-1.5"
        >
          <span class="text-xs font-bold text-[#374151] shrink-0">Game {{ idx + 1 }}</span>
          <select
            :value="g.type"
            @change="updateGameType(idx, $event.target.value)"
            class="text-xs font-medium text-[#111827] bg-transparent border-0 focus:ring-0 py-0.5 pr-6"
          >
            <option value="women">Đôi nữ</option>
            <option value="men">Đôi nam</option>
            <option value="mixed">Đôi nam nữ</option>
          </select>
        </div>
      </div>
      <p class="text-[11px] text-[#6B7280]">
        Đôi nữ = 2 nữ · Đôi nam = 2 nam · Đôi nam nữ = 1 nam + 1 nữ
      </p>
    </div>

    <!-- Điểm mỗi game, Cách biệt, Thắng 3 game -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
      <div class="bg-white rounded-lg border border-gray-200 p-2">
        <label class="block text-[11px] font-medium text-[#6B7280] mb-1">Điểm mỗi game</label>
        <select
          :value="local.game_to"
          @change="patch({ game_to: Number($event.target.value) })"
          class="w-full text-xs font-semibold text-[#111827] border-0 p-0 focus:ring-0"
        >
          <option :value="11">11 điểm</option>
          <option :value="15">15 điểm</option>
          <option :value="21">21 điểm</option>
        </select>
      </div>

      <div class="bg-white rounded-lg border border-gray-200 p-2">
        <label class="block text-[11px] font-medium text-[#6B7280] mb-1">Quy tắc thắng game</label>
        <select
          :value="local.win_by"
          @change="patch({ win_by: Number($event.target.value) })"
          class="w-full text-xs font-semibold text-[#111827] border-0 p-0 focus:ring-0"
        >
          <option :value="2">Cách biệt 2 điểm</option>
          <option :value="1">Cách biệt 1 điểm</option>
        </select>
      </div>

      <div class="bg-white rounded-lg border border-gray-200 p-2">
        <label class="block text-[11px] font-medium text-[#6B7280] mb-1">Khi 1 đội dẫn trước</label>
        <select
          :value="local.play_all ? 'all' : 'stop'"
          @change="patch({ play_all: $event.target.value === 'all' })"
          class="w-full text-xs font-semibold text-[#111827] border-0 p-0 focus:ring-0"
        >
          <option value="all">Vẫn đánh đủ {{ local.games.length }} game</option>
          <option value="stop">Dừng khi đã thắng trận</option>
        </select>
      </div>
    </div>

    <!-- DreamBreaker -->
    <div class="bg-white rounded-lg border border-gray-200 p-2.5 space-y-2.5">
      <div class="flex items-center justify-between">
        <div>
          <p class="text-xs font-bold text-[#111827]">DreamBreaker khi hòa</p>
          <p class="text-[11px] text-[#6B7280]">Đánh đơn rally, xoay 4 VĐV luân phiên, đóng băng ở điểm quyết định</p>
        </div>
        <label class="inline-flex items-center cursor-pointer">
          <input
            type="checkbox"
            class="sr-only peer"
            :checked="local.db_enabled"
            @change="patch({ db_enabled: $event.target.checked })"
          />
          <div class="w-9 h-5 bg-gray-200 rounded-full peer peer-checked:bg-[#D72D36] after:content-[''] after:block after:w-4 after:h-4 after:bg-white after:rounded-full after:mt-0.5 after:ml-0.5 after:transition-all peer-checked:after:translate-x-4"></div>
        </label>
      </div>

      <div v-if="local.db_enabled" class="grid grid-cols-3 gap-2 pt-1 border-t border-gray-100">
        <div>
          <label class="block text-[10.5px] text-[#6B7280] mb-0.5">Đánh đến</label>
          <select
            :value="local.db_to"
            @change="patch({ db_to: Number($event.target.value) })"
            class="w-full text-xs font-semibold border border-gray-200 rounded px-2 py-1"
          >
            <option :value="15">15</option>
            <option :value="21">21</option>
          </select>
        </div>
        <div>
          <label class="block text-[10.5px] text-[#6B7280] mb-0.5">Cách biệt</label>
          <select
            :value="local.db_win_by"
            @change="patch({ db_win_by: Number($event.target.value) })"
            class="w-full text-xs font-semibold border border-gray-200 rounded px-2 py-1"
          >
            <option :value="2">Cách 2</option>
            <option :value="1">Cách 1</option>
          </select>
        </div>
        <div>
          <label class="block text-[10.5px] text-[#6B7280] mb-0.5">Đổi người sau</label>
          <select
            :value="local.db_rotation"
            @change="patch({ db_rotation: Number($event.target.value) })"
            class="w-full text-xs font-semibold border border-gray-200 rounded px-2 py-1"
          >
            <option :value="4">4 pha</option>
            <option :value="2">2 pha</option>
          </select>
        </div>
      </div>

      <p v-else-if="local.games.length % 2 === 0" class="text-[11px] text-[#B45309] bg-[#FFFBEB] rounded px-2 py-1">
        Lưu ý: Số game chẵn và tắt DreamBreaker — trận có thể kết thúc hòa.
      </p>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';

const DEFAULT_MLP = {
  games: [
    { game_no: 1, type: 'women' },
    { game_no: 2, type: 'men' },
    { game_no: 3, type: 'mixed' },
    { game_no: 4, type: 'mixed' },
  ],
  game_to: 11,
  win_by: 2,
  play_all: true,
  db_enabled: true,
  db_to: 21,
  db_win_by: 2,
  db_rotation: 4,
};

const props = defineProps({
  modelValue: {
    type: Object,
    default: () => ({}),
  },
});

const emit = defineEmits(['update:modelValue']);

const local = computed(() => ({
  ...DEFAULT_MLP,
  ...(props.modelValue || {}),
  games: Array.isArray(props.modelValue?.games) && props.modelValue.games.length
    ? props.modelValue.games
    : DEFAULT_MLP.games,
}));

const patch = (partial) => {
  emit('update:modelValue', { ...local.value, ...partial });
};

const updateGameType = (idx, type) => {
  const next = local.value.games.map((g, i) => (i === idx ? { ...g, game_no: i + 1, type } : { ...g, game_no: i + 1 }));
  patch({ games: next });
};

const addGame = () => {
  if (local.value.games.length >= 5) return;
  const next = [...local.value.games, { game_no: local.value.games.length + 1, type: 'mixed' }];
  patch({ games: next });
};

const removeGame = () => {
  if (local.value.games.length <= 1) return;
  const next = local.value.games.slice(0, -1).map((g, i) => ({ ...g, game_no: i + 1 }));
  patch({ games: next });
};
</script>

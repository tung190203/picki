<template>
  <div class="min-h-screen bg-[#F7F8FA] dark:bg-[#0B0F19] text-[#1F2937] dark:text-slate-100 pb-16">
    <div class="max-w-[1120px] mx-auto px-4 sm:px-6 pt-6 sm:pt-8 space-y-8">

      <!-- Hero Header -->
      <div class="relative overflow-hidden rounded-2xl bg-gradient-to-r from-[#FFF5F5] via-white to-white dark:from-slate-900 dark:via-slate-900 dark:to-slate-900 border border-[#F3D5D7] dark:border-slate-800 p-6 sm:p-7 shadow-sm">
        <div class="pointer-events-none absolute -right-12 -top-12 w-52 h-52 rounded-full bg-[#D72D36]/10 dark:bg-[#D72D36]/15 blur-3xl"></div>

        <div class="relative flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
          <div class="space-y-2">
            <div class="flex items-center gap-2.5">
              <button
                type="button"
                @click="goBack"
                class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-white dark:bg-slate-800 border border-[#E5E7EB] dark:border-slate-700 text-[12px] font-semibold text-[#374151] dark:text-slate-200 hover:border-[#D72D36] hover:text-[#D72D36] dark:hover:text-rose-400 transition-colors"
                aria-label="Quay lại"
              >
                <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
                </svg>
                Quay lại
              </button>
              <div class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-[#D72D36]/10 text-[11px] font-bold tracking-wide uppercase text-[#D72D36] dark:text-rose-400">
                <span class="w-1.5 h-1.5 rounded-full bg-[#D72D36]"></span>
                Bộ công cụ Picki
              </div>
            </div>
            <h1 class="text-2xl sm:text-[26px] font-extrabold tracking-tight text-[#111827] dark:text-white">
              Công cụ vận hành giải đấu
            </h1>
            <p class="text-[13.5px] sm:text-sm text-[#6B7280] dark:text-slate-400 max-w-xl">
              Chấm điểm realtime, điều phối nhiều sân cùng lúc, chiếu Livescore lên màn hình lớn và bốc thăm chia bảng nhanh gọn.
            </p>
          </div>

          <div v-if="tournaments.length > 0" class="flex items-center gap-3 self-start sm:self-center">
            <div class="px-4 py-2.5 rounded-xl bg-white dark:bg-slate-800/80 border border-[#F3D5D7] dark:border-slate-700 shadow-xs">
              <p class="text-[11px] uppercase tracking-wider text-[#6B7280] dark:text-slate-400 font-semibold">Giải đang phụ trách</p>
              <p class="text-xl font-extrabold text-[#D72D36] dark:text-rose-400 mt-0.5">
                {{ tournaments.length }} <span class="text-xs font-medium text-[#6B7280] dark:text-slate-400">giải đấu</span>
              </p>
            </div>
          </div>
        </div>
      </div>

      <!-- Section 1: Vận hành & Chấm điểm -->
      <section class="space-y-3.5">
        <div class="flex items-center justify-between px-0.5">
          <div>
            <h2 class="text-[15px] font-bold text-[#1F2937] dark:text-white tracking-tight">
              Vận hành &amp; Chấm điểm
            </h2>
            <p class="text-[12.5px] text-[#6B7280] dark:text-slate-400">
              Dành cho Ban tổ chức, Trọng tài và màn hình hiển thị tại sân
            </p>
          </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <button
            v-for="tool in operationTools"
            :key="tool.key"
            type="button"
            @click="handleToolClick(tool)"
            class="group relative flex flex-col justify-between text-left rounded-2xl bg-white dark:bg-slate-900 border border-[#E5E7EB] dark:border-slate-800 p-5 shadow-sm hover:shadow-md hover:-translate-y-0.5 transition-all duration-200"
            :class="tool.hoverBorder"
          >
            <div class="flex items-start gap-4">
              <div
                class="w-12 h-12 rounded-xl flex items-center justify-center shrink-0 transition-transform duration-200 group-hover:scale-105"
                :class="tool.iconWrap"
              >
                <span class="w-6 h-6" v-html="tool.icon"></span>
              </div>

              <div class="flex-1 min-w-0">
                <div class="flex items-center gap-2 flex-wrap">
                  <h3 class="text-[16px] font-bold text-[#111827] dark:text-white">
                    {{ tool.label }}
                  </h3>
                  <span
                    v-if="tool.badge"
                    class="px-2 py-0.5 text-[10.5px] font-bold rounded-full leading-tight"
                    :class="tool.badgeClass"
                  >
                    {{ tool.badge }}
                  </span>
                </div>
                <p class="text-[13px] text-[#6B7280] dark:text-slate-400 mt-1 leading-relaxed">
                  {{ tool.desc }}
                </p>
              </div>
            </div>

            <div class="mt-4 pt-3.5 border-t border-[#F3F4F6] dark:border-slate-800 flex items-center justify-between">
              <span class="text-[12px] font-semibold" :class="tool.ctaColor">
                {{ tool.cta }}
              </span>
              <span
                class="w-7 h-7 rounded-full flex items-center justify-center bg-[#F3F4F6] dark:bg-slate-800 text-[#6B7280] dark:text-slate-400 group-hover:translate-x-0.5 transition-all"
                :class="tool.arrowHover"
              >
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                </svg>
              </span>
            </div>
          </button>
        </div>
      </section>

      <!-- Section 2: Bốc thăm & Chia bảng -->
      <section class="space-y-3.5">
        <div class="px-0.5">
          <h2 class="text-[15px] font-bold text-[#1F2937] dark:text-white tracking-tight">
            Bốc thăm &amp; Tổ chức
          </h2>
          <p class="text-[12.5px] text-[#6B7280] dark:text-slate-400">
            Vòng quay trực quan giúp ghép cặp và chia bảng minh bạch
          </p>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <button
            v-for="tool in drawTools"
            :key="tool.key"
            type="button"
            @click="handleToolClick(tool)"
            class="group flex items-center gap-4 text-left rounded-2xl bg-white dark:bg-slate-900 border border-[#E5E7EB] dark:border-slate-800 p-5 shadow-sm hover:shadow-md hover:-translate-y-0.5 transition-all duration-200"
            :class="tool.hoverBorder"
          >
            <div
              class="w-12 h-12 rounded-xl flex items-center justify-center shrink-0 transition-transform duration-200 group-hover:scale-105"
              :class="tool.iconWrap"
            >
              <span class="w-6 h-6" v-html="tool.icon"></span>
            </div>

            <div class="flex-1 min-w-0">
              <h3 class="text-[15.5px] font-bold text-[#111827] dark:text-white">
                {{ tool.label }}
              </h3>
              <p class="text-[13px] text-[#6B7280] dark:text-slate-400 mt-0.5">
                {{ tool.desc }}
              </p>
            </div>

            <span
              class="w-8 h-8 rounded-full flex items-center justify-center bg-[#F3F4F6] dark:bg-slate-800 text-[#6B7280] dark:text-slate-400 group-hover:translate-x-0.5 transition-all shrink-0"
              :class="tool.arrowHover"
            >
              <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
              </svg>
            </span>
          </button>
        </div>
      </section>
    </div>

    <!-- Modal chọn nhiều giải để điều phối -->
    <div
      v-if="showDispatchModal"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm p-4"
      @click.self="showDispatchModal = false"
    >
      <div class="w-full max-w-lg rounded-2xl bg-white dark:bg-slate-900 border border-[#E5E7EB] dark:border-slate-800 shadow-2xl overflow-hidden flex flex-col max-h-[85vh]">
        <div class="px-5 py-4 border-b border-[#EDEFF3] dark:border-slate-800 flex items-center justify-between">
          <div>
            <h3 class="text-[16px] font-bold text-[#111827] dark:text-white">Điều phối nhiều giải</h3>
            <p class="text-[12.5px] text-[#6B7280] dark:text-slate-400">
              Chọn các giải đấu muốn gom điều phối chung trên cùng bảng sân
            </p>
          </div>
          <button
            type="button"
            class="w-8 h-8 rounded-full flex items-center justify-center text-gray-500 hover:bg-gray-100 dark:hover:bg-slate-800"
            @click="showDispatchModal = false"
          >
            <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
            </svg>
          </button>
        </div>

        <div class="p-5 overflow-y-auto space-y-4 flex-1">
          <div v-if="loadingTournaments" class="py-10 text-center text-sm text-[#6B7280]">
            Đang tải danh sách giải đấu...
          </div>

          <div v-else-if="dispatchableTournaments.length === 0" class="py-10 text-center space-y-2">
            <p class="text-sm font-semibold text-[#111827] dark:text-white">
              Chưa có giải đấu nào bạn là Admin/BTC đang diễn ra
            </p>
            <p class="text-xs text-[#6B7280] dark:text-slate-400">
              Chỉ Admin hoặc BTC giải đấu mới có quyền mở bảng điều phối.
            </p>
          </div>

          <template v-else>
            <div v-for="group in groupedDispatchTournaments" :key="group.key" class="space-y-2">
              <p class="text-[11.5px] font-bold uppercase tracking-wider text-[#6B7280] dark:text-slate-400 flex items-center gap-1.5 px-1">
                <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M12 21s-6-5.686-6-10a6 6 0 1112 0c0 4.314-6 10-6 10z" />
                  <circle cx="12" cy="11" r="2" />
                </svg>
                {{ group.label }}
              </p>

              <div class="space-y-2">
                <label
                  v-for="t in group.items"
                  :key="t.id"
                  class="flex items-center gap-3 p-3 rounded-xl border cursor-pointer transition-all"
                  :class="selectedDispatchIds.includes(t.id)
                    ? 'border-[#D72D36] bg-[#D72D36]/5 dark:bg-[#D72D36]/10'
                    : 'border-[#E5E7EB] dark:border-slate-800 hover:bg-gray-50 dark:hover:bg-slate-800/50'"
                >
                  <input
                    type="checkbox"
                    :value="t.id"
                    v-model="selectedDispatchIds"
                    class="w-4 h-4 accent-[#D72D36] rounded shrink-0"
                  />
                  <img
                    v-if="t.poster_url"
                    :src="t.poster_url"
                    alt="poster"
                    class="w-10 h-10 rounded-lg object-cover shrink-0 border border-gray-200 dark:border-slate-700"
                  />
                  <div v-else class="w-10 h-10 rounded-lg bg-[#EAF1FE] text-[#1D5FD1] font-bold text-xs flex items-center justify-center shrink-0">
                    {{ (t.name || '').slice(0, 2).toUpperCase() }}
                  </div>
                  <div class="flex-1 min-w-0">
                    <p class="text-[14px] font-semibold text-[#111827] dark:text-white truncate">{{ t.name }}</p>
                    <p class="text-[12px] text-[#6B7280] dark:text-slate-400 truncate">
                      {{ formatRoles(t.roles) }}
                      <span v-if="t.dispatch_session_id" class="text-emerald-600 dark:text-emerald-400 font-semibold">
                        · Đang bật điều phối
                      </span>
                    </p>
                  </div>
                </label>
              </div>
            </div>
          </template>
        </div>

        <div class="px-5 py-3.5 border-t border-[#EDEFF3] dark:border-slate-800 bg-[#FAFAFB] dark:bg-slate-900/80 flex items-center justify-between gap-3">
          <span class="text-xs font-medium text-[#6B7280] dark:text-slate-400">
            Đã chọn <strong class="text-[#111827] dark:text-white">{{ selectedDispatchIds.length }}</strong> giải
          </span>
          <div class="flex items-center gap-2">
            <button
              type="button"
              class="px-4 py-2 rounded-xl text-sm font-semibold text-[#6B7280] hover:bg-gray-100 dark:hover:bg-slate-800"
              @click="showDispatchModal = false"
            >
              Đóng
            </button>
            <button
              type="button"
              :disabled="selectedDispatchIds.length === 0"
              class="px-4 py-2 rounded-xl text-sm font-bold text-white transition-colors"
              :class="selectedDispatchIds.length > 0
                ? 'bg-[#D72D36] hover:bg-[#b91c1c]'
                : 'bg-gray-300 dark:bg-slate-700 cursor-not-allowed'"
              @click="openDispatchBoard"
            >
              Mở điều phối
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { getRefereeTournaments } from '@/service/tournamentCourt.js';

const router = useRouter();
const tournaments = ref([]);
const loadingTournaments = ref(true);
const showDispatchModal = ref(false);
const selectedDispatchIds = ref([]);

const ICON_REFEREE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="7" r="4" /><path stroke-linecap="round" d="M5.5 21a6.5 6.5 0 0113 0" /></svg>';
const ICON_DISPATCH = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="7" height="7" rx="1.5" /><rect x="14" y="4" width="7" height="7" rx="1.5" /><rect x="3" y="13" width="7" height="7" rx="1.5" /><path stroke-linecap="round" stroke-linejoin="round" d="M14 16.5h7M17.5 13v7" /></svg>';
const ICON_LIVESCORE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="20" height="13" rx="2" /><path stroke-linecap="round" d="M8 21h8M12 17v4" /></svg>';
const ICON_SCORECARD = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h3m4 0h1M9 8h1m4 0h1M5 3h14a2 2 0 012 2v14a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2z" /></svg>';
const ICON_PAIRING = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9" /><path stroke-linecap="round" d="M12 3v18M3.6 9h16.8M3.6 15h16.8" /></svg>';
const ICON_DRAW = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7" rx="1" /><rect x="14" y="3" width="7" height="7" rx="1" /><rect x="3" y="14" width="7" height="7" rx="1" /><rect x="14" y="14" width="7" height="7" rx="1" /></svg>';

const ROLE_LABELS = {
  1: 'Admin',
  2: 'BTC',
  3: 'Trọng tài',
};

const formatRoles = (roles) =>
  (Array.isArray(roles) ? roles : [])
    .map((r) => ROLE_LABELS[Number(r)] ?? String(r))
    .join(' · ');

const dispatchableTournaments = computed(() =>
  tournaments.value.filter((t) => {
    const roles = Array.isArray(t.roles) ? t.roles.map(Number) : [];
    return roles.includes(1) || roles.includes(2);
  })
);

const groupedDispatchTournaments = computed(() => {
  const map = new Map();
  for (const t of dispatchableTournaments.value) {
    const key = t.competition_location_id ? `loc_${t.competition_location_id}` : 'loc_none';
    const label = t.location || 'Chưa gắn địa điểm sân';
    if (!map.has(key)) {
      map.set(key, { key, label, items: [] });
    }
    map.get(key).items.push(t);
  }
  return Array.from(map.values());
});

const operationTools = computed(() => [
  {
    key: 'referee',
    route: '/tools/referee',
    label: 'Trọng tài',
    desc: 'Xem hàng đợi trận theo sân, nhận bắt trận giải đấu hoặc tạo trận ngoài giải.',
    badge: tournaments.value.length > 0 ? `${tournaments.value.length} giải` : null,
    badgeClass: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300',
    icon: ICON_REFEREE,
    iconWrap: 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-600 dark:text-emerald-400',
    hoverBorder: 'hover:border-emerald-300 dark:hover:border-emerald-500/50',
    cta: 'Vào màn Trọng tài',
    ctaColor: 'text-emerald-600 dark:text-emerald-400',
    arrowHover: 'group-hover:bg-emerald-600 group-hover:text-white',
  },
  {
    key: 'dispatch',
    action: 'open-dispatch',
    label: 'Điều phối nhiều giải',
    desc: 'Gom nhiều giải đấu vào chung 1 bảng sân, tự động phát hiện trùng VĐV và gọi sân.',
    badge: dispatchableTournaments.value.length > 0 ? `${dispatchableTournaments.value.length} giải BTC` : 'MỚI',
    badgeClass: 'bg-rose-100 text-[#D72D36] dark:bg-rose-500/20 dark:text-rose-300',
    icon: ICON_DISPATCH,
    iconWrap: 'bg-rose-50 dark:bg-rose-500/15 text-[#D72D36] dark:text-rose-400',
    hoverBorder: 'hover:border-rose-300 dark:hover:border-rose-500/50',
    cta: 'Chọn giải để điều phối',
    ctaColor: 'text-[#D72D36] dark:text-rose-400',
    arrowHover: 'group-hover:bg-[#D72D36] group-hover:text-white',
  },
  {
    key: 'livescore',
    route: '/tools/livescore',
    label: 'Livescore TV',
    desc: 'Chiếu bảng tỉ số realtime lên TV hoặc màn hình LED tại khu vực sân thi đấu.',
    badge: 'TV',
    badgeClass: 'bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300',
    icon: ICON_LIVESCORE,
    iconWrap: 'bg-blue-50 dark:bg-blue-500/15 text-blue-600 dark:text-blue-400',
    hoverBorder: 'hover:border-blue-300 dark:hover:border-blue-500/50',
    cta: 'Mở màn hình Livescore',
    ctaColor: 'text-blue-600 dark:text-blue-400',
    arrowHover: 'group-hover:bg-blue-600 group-hover:text-white',
  },
  {
    key: 'scorecard',
    route: '/scorecard',
    label: 'Scorecard realtime',
    desc: 'Bảng chấm điểm nhanh từng set, hỗ trợ giao bóng, đổi sân và lưu lịch sử điểm.',
    icon: ICON_SCORECARD,
    iconWrap: 'bg-amber-50 dark:bg-amber-500/15 text-amber-600 dark:text-amber-400',
    hoverBorder: 'hover:border-amber-300 dark:hover:border-amber-500/50',
    cta: 'Mở bảng chấm điểm',
    ctaColor: 'text-amber-600 dark:text-amber-400',
    arrowHover: 'group-hover:bg-amber-500 group-hover:text-white',
  },
]);

const drawTools = [
  {
    key: 'pairing-wheel',
    route: '/tools/pairing-wheel',
    label: 'Vòng quay cặp đấu',
    desc: 'Ghép cặp VĐV hoặc bốc thăm cặp đấu ngẫu nhiên với hiệu ứng trực quan.',
    icon: ICON_PAIRING,
    iconWrap: 'bg-violet-50 dark:bg-violet-500/15 text-violet-600 dark:text-violet-400',
    hoverBorder: 'hover:border-violet-300 dark:hover:border-violet-500/50',
    arrowHover: 'group-hover:bg-violet-600 group-hover:text-white',
  },
  {
    key: 'group-draw-wheel',
    route: '/tools/group-draw-wheel',
    label: 'Bốc thăm bảng đấu',
    desc: 'Chia bảng đấu tự động, hỗ trợ quay hạt giống trước khi xếp bảng.',
    icon: ICON_DRAW,
    iconWrap: 'bg-teal-50 dark:bg-teal-500/15 text-teal-600 dark:text-teal-400',
    hoverBorder: 'hover:border-teal-300 dark:hover:border-teal-500/50',
    arrowHover: 'group-hover:bg-teal-600 group-hover:text-white',
  },
];

const goBack = () => {
  if (window.history.length > 1) router.back();
  else router.push('/');
};

const handleToolClick = (tool) => {
  if (tool.action === 'open-dispatch') {
    if (dispatchableTournaments.value.length === 1) {
      router.push({
        path: '/tools/dispatch',
        query: { tournament_ids: String(dispatchableTournaments.value[0].id) },
      });
      return;
    }
    selectedDispatchIds.value = dispatchableTournaments.value.map((t) => t.id);
    showDispatchModal.value = true;
    return;
  }
  if (tool.route) {
    router.push(tool.route);
  }
};

const openDispatchBoard = () => {
  if (selectedDispatchIds.value.length === 0) return;
  showDispatchModal.value = false;
  router.push({
    path: '/tools/dispatch',
    query: { tournament_ids: selectedDispatchIds.value.join(',') },
  });
};

onMounted(async () => {
  try {
    const list = await getRefereeTournaments();
    tournaments.value = Array.isArray(list) ? list : [];
  } catch {
    tournaments.value = [];
  } finally {
    loadingTournaments.value = false;
  }
});
</script>

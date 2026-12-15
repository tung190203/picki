<template>
  <div class="h-screen w-screen overflow-hidden bg-[#F4F6F9] text-[#271716] flex flex-col select-none font-body">
    <!-- Loading -->
    <div v-if="!tv" class="flex-1 flex flex-col items-center justify-center gap-3 text-[#6B7280]">
      <div class="w-10 h-10 rounded-full border-4 border-[#D72D36] border-t-transparent animate-spin"></div>
      <div class="text-xl font-semibold">Đang kết nối Màn hình TV...</div>
    </div>

    <template v-else>
      <!-- TOP BAR SÁNG CHUẨN PICKI -->
      <header class="shrink-0 bg-white border-b border-[#DCDEE6] px-6 py-3 flex items-center justify-between gap-6 shadow-sm">
        <div class="flex items-center gap-4 min-w-0">
          <div class="flex items-center gap-2.5 shrink-0 pr-4 border-r border-[#EDEFF3]">
            <LogoUrl class="w-10 h-10 shrink-0" />
            <LogoExplainUrl class="h-8 shrink-0" />
          </div>
          <div class="min-w-0">
            <div class="flex items-center gap-2.5">
              <h1 class="text-2xl font-extrabold text-[#271716] truncate">{{ tv.header.session_name }}</h1>
              <span class="px-2.5 py-0.5 rounded-md bg-[#F1F3F6] border border-[#DCDEE6] text-xs font-bold text-[#4B5563] shrink-0">
                Màn {{ tv.screen.screen_no }} · {{ modeLabel }}
              </span>
            </div>
            <!-- Tiến độ từng hạng mục -->
            <div class="flex flex-wrap items-center gap-4 mt-1">
              <div v-for="cat in tv.header.categories" :key="cat.tournament_id" class="flex items-center gap-2 text-xs">
                <span class="font-semibold text-[#4B5563]">{{ cat.name }}</span>
                <div class="w-24 h-2 rounded-full bg-[#E5E7EB] overflow-hidden">
                  <div
                    class="h-full bg-[#0B7A4B] rounded-full transition-all"
                    :style="{ width: `${cat.total_count ? Math.round((cat.confirmed_count / cat.total_count) * 100) : 0}%` }"
                  ></div>
                </div>
                <span class="font-mono font-bold text-[#0B7A4B]">{{ cat.confirmed_count }}/{{ cat.total_count }}</span>
              </div>
            </div>
          </div>
        </div>

        <div class="flex items-center gap-6 shrink-0">
          <div class="text-right">
            <div class="text-[11px] uppercase tracking-wider text-[#8C929B] font-bold">Dự kiến xong</div>
            <div class="text-2xl font-black text-[#B45309] font-mono">~{{ tv.header.estimated_finish_at }}</div>
          </div>
          <div class="h-10 w-px bg-[#DCDEE6]"></div>
          <div class="text-4xl font-mono font-black tracking-tight text-[#271716] tabular-nums">
            {{ clock }}
          </div>
        </div>
      </header>

      <!-- BANNER MỜI VÀO SÂN (Đỏ Picki nổi bật trên nền sáng) -->
      <div
        v-if="tv.call_banner"
        class="shrink-0 bg-gradient-to-r from-[#D72D36] to-[#B3111B] px-6 py-2.5 flex items-center gap-4 shadow-sm"
      >
        <div class="px-3.5 py-1 rounded-lg bg-white text-[#D72D36] font-black text-lg tracking-wide shrink-0 whitespace-nowrap shadow">
          SÂN {{ tv.call_banner.court_no }}
        </div>
        <div class="min-w-0 flex-1">
          <div class="text-[11px] uppercase tracking-wider font-bold text-red-100 whitespace-nowrap">
            MỜI VÀO SÂN · {{ tv.call_banner.code }}
          </div>
          <div class="text-lg font-black text-white truncate">
            {{ tv.call_banner.team_a }} <span class="font-normal opacity-80 mx-1.5">vs</span> {{ tv.call_banner.team_b }}
          </div>
        </div>
      </div>

      <!-- VÙNG NỘI DUNG CHÍNH -->
      <main class="flex-1 min-h-0 px-5 py-3.5 flex flex-col gap-3.5 overflow-hidden">
        <!-- CHẾ ĐỘ 1: ĐIỀU PHỐI SÂN -->
        <template v-if="isCourtMode">
          <!-- Tầng trên: Lưới ô sân -->
          <section class="shrink-0 flex flex-col gap-2">
            <div class="flex items-center justify-between">
              <div class="text-[11.5px] uppercase tracking-widest font-bold text-[#6B7280]">
                Trạng thái sân thi đấu
                <span v-if="totalPages > 1" class="ml-2 text-[#1D5FD1]">
                  · Trang {{ currentPage + 1 }}/{{ totalPages }}
                </span>
              </div>
              <div v-if="totalPages > 1" class="flex items-center gap-1.5">
                <span
                  v-for="p in totalPages"
                  :key="p"
                  class="h-2 rounded-full transition-all"
                  :class="(p - 1) === currentPage ? 'w-6 bg-[#D72D36]' : 'w-2 bg-[#CBD5E1]'"
                ></span>
              </div>
            </div>

            <div
              class="grid gap-3"
              :style="{ gridTemplateColumns: `repeat(${tv.court_layout.columns}, minmax(0, 1fr))` }"
            >
              <div
                v-for="c in pagedCourts"
                :key="c.court_no"
                class="rounded-xl border flex flex-col justify-between overflow-hidden shadow-sm"
                :class="c.status === 'playing'
                  ? 'bg-white border-[#A7F3D0]'
                  : (c.status === 'paused' ? 'bg-[#FFFDF5] border-[#FCD34D]' : 'bg-white border-[#FECACA]')"
              >
                <div
                  class="px-3 py-1.5 flex items-center justify-between border-b"
                  :class="c.status === 'playing'
                    ? 'bg-[#ECFDF5] border-[#BBF7D0]'
                    : (c.status === 'paused' ? 'bg-[#FEF3C7] border-[#FDE68A]' : 'bg-[#FFF5F5] border-[#FECACA]')"
                >
                  <div class="flex items-center gap-2 min-w-0">
                    <span class="text-sm font-black text-[#271716] whitespace-nowrap">{{ c.name }}</span>
                    <span v-if="c.active_match" class="text-[11px] font-bold px-1.5 py-0.5 rounded bg-white text-[#1D5FD1] border border-[#BFDBFE] truncate">
                      {{ c.active_match.code }}
                    </span>
                  </div>
                  <span
                    class="text-[10px] font-extrabold uppercase tracking-wide px-2 py-0.5 rounded-full shrink-0"
                    :class="c.status === 'playing'
                      ? 'bg-[#0B7A4B] text-white'
                      : (c.status === 'paused' ? 'bg-[#D97706] text-white' : 'bg-[#D72D36] text-white')"
                  >
                    {{ c.status === 'playing' ? 'Đang đánh' : (c.status === 'paused' ? 'Tạm dừng' : 'Đang gọi') }}
                  </span>
                </div>

                <div class="px-3 py-2 flex flex-col justify-center gap-1">
                  <template v-if="c.active_match">
                    <div class="flex items-center justify-between gap-2">
                      <span class="text-sm font-bold text-[#271716] truncate">{{ c.active_match.team_a }}</span>
                      <span class="text-2xl font-black tabular-nums text-[#0B7A4B] leading-none">{{ c.active_match.score_a }}</span>
                    </div>
                    <div class="h-px bg-[#EDEFF3]"></div>
                    <div class="flex items-center justify-between gap-2">
                      <span class="text-sm font-bold text-[#271716] truncate">{{ c.active_match.team_b }}</span>
                      <span class="text-2xl font-black tabular-nums text-[#0B7A4B] leading-none">{{ c.active_match.score_b }}</span>
                    </div>
                  </template>
                  <template v-else-if="c.next_ready_match">
                    <div class="text-[10.5px] font-bold uppercase text-[#D72D36]">Kế tiếp · {{ c.next_ready_match.code }}</div>
                    <div class="text-xs font-bold text-[#271716] truncate">{{ c.next_ready_match.team_a }}</div>
                    <div class="text-xs text-[#4B5563] truncate"><span class="text-[#8C929B]">gặp</span> {{ c.next_ready_match.team_b }}</div>
                  </template>
                  <div v-else class="text-center text-[#9CA3AF] text-xs py-2">Chờ xếp trận tiếp theo</div>
                </div>
              </div>
            </div>
          </section>

          <!-- Tầng dưới: Lịch sắp tới + BXH -->
          <section class="flex-1 min-h-0 grid grid-cols-12 gap-3.5">
            <!-- Lịch sắp tới (6/12) -->
            <div class="col-span-6 bg-white rounded-xl border border-[#DCDEE6] p-3.5 shadow-sm flex flex-col min-h-0">
              <div class="flex items-center justify-between pb-1.5 mb-1.5 border-b border-[#EDEFF3] shrink-0">
                <span class="text-xs font-extrabold uppercase tracking-wider text-[#1D5FD1]">Lịch sắp tới</span>
                <span class="text-[11px] text-[#8C929B]">Cập nhật theo tiến độ thực tế</span>
              </div>
              <div class="flex-1 min-h-0 overflow-y-auto divide-y divide-[#F1F3F6]">
                <div
                  v-for="m in tv.upcoming_schedule.slice(0, 7)"
                  :key="m.match_id"
                  class="py-1.5 flex items-center gap-2.5 text-sm"
                >
                  <span class="font-mono font-bold text-[#B45309] w-14 shrink-0">~{{ m.estimated_start_time }}</span>
                  <span class="px-1.5 py-0.5 rounded bg-[#F1F3F6] border border-[#DCDEE6] text-[11px] font-bold text-[#271716] w-14 text-center shrink-0">Sân {{ m.court_no }}</span>
                  <span class="font-bold text-[#1D5FD1] w-14 shrink-0 truncate">{{ m.code }}</span>
                  <span class="flex-1 font-semibold text-[#271716] truncate">{{ m.team_a }} – {{ m.team_b }}</span>
                </div>
                <div v-if="!tv.upcoming_schedule.length" class="py-6 text-center text-[#9CA3AF] text-xs">
                  Không còn trận chờ trong hàng đợi
                </div>
              </div>
            </div>

            <!-- BXH (6/12) -->
            <div class="col-span-6 bg-white rounded-xl border border-[#DCDEE6] p-3.5 shadow-sm flex flex-col min-h-0">
              <div class="flex items-center justify-between pb-1.5 mb-2 border-b border-[#EDEFF3] shrink-0">
                <span class="text-xs font-extrabold uppercase tracking-wider text-[#0B7A4B] truncate">
                  BXH · {{ activeStandingCategory?.name || 'Giải đấu' }}
                </span>
                <span v-if="tv.standings.length > 1" class="text-[11px] text-[#8C929B] shrink-0">Tự chuyển 20s</span>
              </div>
              <div
                v-if="activeStandingCategory"
                class="flex-1 min-h-0 overflow-y-auto grid gap-2"
                :class="activeStandingCategory.groups.length >= 4 ? 'grid-cols-2 xl:grid-cols-4' : 'grid-cols-2'"
              >
                <div
                  v-for="g in activeStandingCategory.groups.slice(0, 4)"
                  :key="g.group_id"
                  class="p-2 rounded-lg bg-[#F8FAFC] border border-[#E2E8F0] flex flex-col"
                >
                  <div class="text-[11px] font-bold text-[#4B5563] uppercase mb-1 pb-1 border-b border-[#E2E8F0]">{{ g.group_name }}</div>
                  <div class="space-y-0.5">
                    <div v-for="r in g.rankings.slice(0, 4)" :key="r.team_id" class="flex items-center justify-between text-[11.5px] leading-snug">
                      <span class="truncate pr-1" :class="r.advancing ? 'text-[#0B7A4B] font-bold' : 'text-[#3E414C]'">
                        {{ r.rank }}. {{ r.team_name }}
                      </span>
                      <span class="font-mono font-semibold text-[#4B5563] shrink-0">{{ r.wins }}W</span>
                    </div>
                    <div v-if="!g.rankings.length" class="text-[11px] text-[#9CA3AF] py-2">Chưa có trận chốt</div>
                  </div>
                </div>
              </div>
            </div>
          </section>
        </template>

        <!-- CHẾ ĐỘ 2: BẢNG XẾP HẠNG TOÀN MÀN -->
        <div v-else-if="tv.screen.display_mode === 'standings_all' || tv.screen.display_mode === 'standings_single'" class="flex-1 min-h-0 flex flex-col gap-4">
          <div class="flex items-center justify-between">
            <div class="flex items-center gap-2">
              <span
                v-for="(st, idx) in tv.standings"
                :key="st.tournament_id"
                class="px-4 py-1.5 rounded-xl text-base font-extrabold"
                :class="idx === (catRotateIdx % Math.max(1, tv.standings.length)) ? 'bg-[#D72D36] text-white shadow-sm' : 'bg-white border border-[#DCDEE6] text-[#6B7280]'"
              >
                {{ st.name }}
              </span>
            </div>
            <span class="text-sm text-[#6B7280] font-medium">Xếp hạng: Số trận thắng → Hiệu số → Đối đầu</span>
          </div>

          <div v-if="activeStandingCategory" class="flex-1 min-h-0 grid grid-cols-2 gap-4 overflow-hidden">
            <div v-for="g in activeStandingCategory.groups" :key="g.group_id" class="bg-white rounded-2xl border border-[#DCDEE6] p-4 shadow-sm flex flex-col">
              <div class="text-xl font-black text-[#271716] pb-2 mb-2 border-b border-[#EDEFF3]">{{ g.group_name }}</div>
              <table class="w-full text-base">
                <thead>
                  <tr class="text-xs uppercase text-[#8C929B] border-b border-[#EDEFF3]">
                    <th class="text-left py-1.5 w-10">#</th>
                    <th class="text-left py-1.5">Đội</th>
                    <th class="text-center py-1.5 w-16">Trận</th>
                    <th class="text-center py-1.5 w-16">Thắng</th>
                    <th class="text-right py-1.5 w-20">Hiệu số</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-[#F1F3F6]">
                  <tr v-for="r in g.rankings" :key="r.team_id" :class="r.advancing ? 'bg-[#ECFDF5]' : ''">
                    <td class="py-2 font-black" :class="r.advancing ? 'text-[#0B7A4B]' : 'text-[#8C929B]'">{{ r.rank }}</td>
                    <td class="py-2 font-bold text-[#271716]">{{ r.team_name }}</td>
                    <td class="py-2 text-center font-mono text-[#4B5563]">{{ r.played }}</td>
                    <td class="py-2 text-center font-mono font-bold text-[#0B7A4B]">{{ r.wins }}</td>
                    <td class="py-2 text-right font-mono font-bold text-[#271716]">{{ r.point_diff >= 0 ? `+${r.point_diff}` : r.point_diff }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- CHẾ ĐỘ 3: LỊCH SẮP TỚI TOÀN MÀN (18 DÒNG, 2 CỘT) -->
        <div v-else-if="tv.screen.display_mode === 'upcoming_schedule'" class="flex-1 min-h-0 grid grid-cols-2 gap-4 overflow-hidden">
          <div v-for="col in [0, 1]" :key="col" class="bg-white rounded-2xl border border-[#DCDEE6] p-4 shadow-sm flex flex-col divide-y divide-[#F1F3F6]">
            <div
              v-for="m in tv.upcoming_schedule.slice(col * 9, col * 9 + 9)"
              :key="m.match_id"
              class="py-2 flex items-center gap-3 text-base"
            >
              <span class="font-mono font-bold text-[#B45309] w-16 shrink-0">~{{ m.estimated_start_time }}</span>
              <span class="px-2 py-0.5 rounded bg-[#F1F3F6] border border-[#DCDEE6] text-xs font-bold text-[#271716] w-16 text-center shrink-0">Sân {{ m.court_no }}</span>
              <span class="font-bold text-[#1D5FD1] w-20 shrink-0">{{ m.code }}</span>
              <span class="flex-1 font-semibold text-[#271716] truncate">{{ m.team_a }} gặp {{ m.team_b }}</span>
              <span
                class="text-xs font-extrabold px-2.5 py-0.5 rounded-full shrink-0"
                :class="m.tv_status === 'preparing' ? 'bg-[#FEF3C7] text-[#B45309]' : (m.tv_status === 'next' ? 'bg-[#EAF1FE] text-[#1D5FD1]' : 'bg-[#F1F3F6] text-[#6B7280]')"
              >
                {{ m.tv_status === 'preparing' ? 'Chuẩn bị' : (m.tv_status === 'next' ? 'Kế tiếp' : 'Chờ') }}
              </span>
            </div>
          </div>
        </div>

        <!-- CHẾ ĐỘ 4: SƠ ĐỒ LOẠI TRỰC TIẾP -->
        <div v-else-if="tv.screen.display_mode === 'bracket'" class="flex-1 min-h-0 flex flex-col gap-4">
          <div class="text-2xl font-black text-[#271716]">Sơ đồ loại trực tiếp · {{ activeBracketCategory?.name }}</div>
          <div v-if="activeBracketCategory" class="flex-1 min-h-0 grid grid-cols-3 gap-6">
            <div v-for="round in activeBracketCategory.rounds" :key="round.stage_rank" class="flex flex-col gap-3">
              <div class="text-sm uppercase tracking-wider font-extrabold text-[#6B7280]">{{ round.label }}</div>
              <div
                v-for="m in round.matches"
                :key="m.match_id"
                class="p-3.5 rounded-2xl bg-white border shadow-sm space-y-2"
                :class="round.stage_rank >= 3 ? 'border-[#FCA5A5]' : 'border-[#DCDEE6]'"
              >
                <div class="text-xs font-bold text-[#1D5FD1]">{{ m.code }}</div>
                <div class="flex justify-between text-base" :class="m.winner_id && m.winner_id === m.home_team_id ? 'font-black text-[#0B7A4B]' : 'text-[#4B5563]'">
                  <span class="truncate pr-2">{{ m.team_a }}</span><span class="font-mono font-bold">{{ m.score_a }}</span>
                </div>
                <div class="h-px bg-[#EDEFF3]"></div>
                <div class="flex justify-between text-base" :class="m.winner_id && m.winner_id === m.away_team_id ? 'font-black text-[#0B7A4B]' : 'text-[#4B5563]'">
                  <span class="truncate pr-2">{{ m.team_b }}</span><span class="font-mono font-bold">{{ m.score_b }}</span>
                </div>
              </div>
            </div>
          </div>
        </div>
      </main>

      <!-- BOTTOM TICKER CHẠY NGANG KIỂU BẢN TIN THỜI SỰ -->
      <footer class="shrink-0 bg-white border-t border-[#DCDEE6] py-2.5 overflow-hidden flex items-center">
        <div v-if="tv.confirmed_ticker.length" class="tv-ticker-wrap w-full overflow-hidden">
          <div
            class="tv-ticker-track flex items-center whitespace-nowrap text-base"
            :style="{ animationDuration: `${tickerDuration}s` }"
          >
            <div v-for="copy in 2" :key="copy" class="flex items-center shrink-0">
              <div
                v-for="(res, idx) in tickerItems"
                :key="`${copy}-${res.match_id}-${idx}`"
                class="inline-flex items-center text-[#271716] px-5"
              >
                <span class="w-1.5 h-1.5 rounded-full bg-[#D72D36] mr-3 shrink-0"></span>
                <strong class="text-[#1D5FD1]">{{ res.code }}</strong>
                <span class="mx-1.5 font-medium">{{ res.team_a }}</span>
                <strong class="px-2 py-0.5 rounded bg-[#E7F6EE] text-[#0B7A4B] font-mono">{{ res.score_a }}–{{ res.score_b }}</strong>
                <span class="ml-1.5 font-medium">{{ res.team_b }}</span>
              </div>
            </div>
          </div>
        </div>
        <div v-else class="w-full px-6 text-[#8C929B] text-sm text-center">
          Kết quả các trận sau khi BTC xác nhận sẽ chạy liên tục tại đây.
        </div>
      </footer>
    </template>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { useRoute } from 'vue-router';
import { getPublicTvDisplay } from '@/service/dispatch.js';
import LogoUrl from '@/assets/images/logo.svg';
import LogoExplainUrl from '@/assets/images/logo-explain.svg';

const route = useRoute();
const tv = ref(null);
const clock = ref('');
const catRotateIdx = ref(0);
const pageIdx = ref(0);
let pollTimer = null;
let clockTimer = null;
let rotateTimer = null;
let pageTimer = null;

const isCourtMode = computed(() => ['courts_all', 'courts_first_half', 'courts_second_half'].includes(tv.value?.screen?.display_mode));

const modeLabel = computed(() => {
  const map = {
    courts_all: 'Điều phối sân',
    courts_first_half: 'Điều phối sân (nửa đầu)',
    courts_second_half: 'Điều phối sân (nửa sau)',
    standings_all: 'Bảng xếp hạng',
    standings_single: 'Bảng xếp hạng',
    bracket: 'Sơ đồ loại trực tiếp',
    upcoming_schedule: 'Lịch sắp tới',
  };
  return map[tv.value?.screen?.display_mode] || 'TV';
});

const totalPages = computed(() => {
  const list = tv.value?.courts || [];
  if (!tv.value?.court_layout?.paginate) return 1;
  const per = tv.value.court_layout.per_page || 8;
  return Math.max(1, Math.ceil(list.length / per));
});

const currentPage = computed(() => pageIdx.value % totalPages.value);

const pagedCourts = computed(() => {
  const list = tv.value?.courts || [];
  if (!tv.value?.court_layout?.paginate) return list;
  const per = tv.value.court_layout.per_page || 8;
  return list.slice(currentPage.value * per, (currentPage.value + 1) * per);
});

const activeStandingCategory = computed(() => {
  const list = tv.value?.standings || [];
  if (!list.length) return null;
  return list[catRotateIdx.value % list.length];
});

const activeBracketCategory = computed(() => {
  const list = tv.value?.brackets || [];
  if (!list.length) return null;
  return list[catRotateIdx.value % list.length];
});

const tickerItems = computed(() => {
  const list = tv.value?.confirmed_ticker || [];
  if (!list.length) return [];
  // Lặp đủ phần tử để dải chạy luôn phủ kín màn TV 16:9 không bị khoảng trống
  const repeats = Math.max(1, Math.ceil(6 / list.length));
  const result = [];
  for (let i = 0; i < repeats; i++) {
    result.push(...list);
  }
  return result;
});

const tickerDuration = computed(() => Math.max(22, tickerItems.value.length * 6));

const fetchTv = async () => {
  try {
    tv.value = await getPublicTvDisplay(route.params.slug);
  } catch (e) {
    // Giữ nội dung cuối cùng khi mất mạng
  }
};

onMounted(async () => {
  await fetchTv();
  clock.value = new Date().toTimeString().slice(0, 8);
  clockTimer = setInterval(() => {
    clock.value = new Date().toTimeString().slice(0, 8);
  }, 1000);
  pollTimer = setInterval(fetchTv, 3000);
  rotateTimer = setInterval(() => {
    catRotateIdx.value++;
  }, 20000);
  pageTimer = setInterval(() => {
    pageIdx.value++;
  }, 15000);
});

onBeforeUnmount(() => {
  [pollTimer, clockTimer, rotateTimer, pageTimer].forEach((t) => t && clearInterval(t));
});
</script>

<style scoped>
.tv-ticker-track {
  display: inline-flex;
  width: max-content;
  will-change: transform;
  animation-name: tv-marquee;
  animation-timing-function: linear;
  animation-iteration-count: infinite;
}

.tv-ticker-wrap:hover .tv-ticker-track {
  animation-play-state: paused;
}

@keyframes tv-marquee {
  0% {
    transform: translate3d(0, 0, 0);
  }
  100% {
    transform: translate3d(-50%, 0, 0);
  }
}
</style>

<template>
  <div class="min-h-screen bg-[#F5F6F8] text-[#1F2937] pb-12 font-body">
    <!-- Sticky Header gọn, tinh tế -->
    <header class="sticky top-0 z-30 bg-white/95 backdrop-blur border-b border-[#E5E7EB]">
      <div class="max-w-[1440px] mx-auto px-4 lg:px-6 h-16 flex items-center justify-between gap-4">
        <div class="flex items-center gap-3 min-w-0">
          <button
            type="button"
            class="w-9 h-9 rounded-full flex items-center justify-center text-[#4B5563] hover:bg-[#F3F4F6] transition shrink-0"
            @click="goBack"
            title="Quay lại"
          >
            <ChevronLeftIcon class="w-5 h-5" />
          </button>
          <div class="min-w-0">
            <div class="flex items-center gap-2.5">
              <h1 class="text-[16px] font-bold text-[#111827] truncate">
                {{ board ? board.session.name : 'Điều phối giải đấu' }}
              </h1>
              <span
                v-if="board?.session?.is_started"
                class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-[#ECFDF5] text-[#059669] shrink-0"
              >
                <span class="w-1.5 h-1.5 rounded-full bg-[#10B981] animate-pulse"></span>
                Đang diễn ra
              </span>
            </div>
            <p v-if="board" class="text-[12px] text-[#6B7280] truncate">
              {{ board.categories.length }} hạng mục · {{ board.session.court_count }} sân · {{ board.session.match_duration_minutes }}′/trận
            </p>
          </div>
        </div>

        <div v-if="board" class="flex items-center gap-2 shrink-0">
          <router-link
            v-if="primaryTournamentId"
            :to="`/tournament-detail/${primaryTournamentId}/bracket`"
            target="_blank"
            class="hidden sm:inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-[13px] font-medium text-[#374151] bg-white hover:bg-[#F9FAFB] border border-[#E5E7EB] transition"
          >
            <ArrowTopRightOnSquareIcon class="w-4 h-4 text-[#6B7280]" />
            <span>Sơ đồ &amp; Chấm điểm</span>
          </router-link>

          <button
            type="button"
            @click="showTvDrawer = true"
            class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-[13px] font-semibold text-[#1D4ED8] bg-[#EFF6FF] hover:bg-[#DBEAFE] transition"
          >
            <TvIcon class="w-4 h-4" />
            <span>Màn hình TV</span>
            <span class="px-1.5 py-px rounded-full bg-[#1D4ED8] text-white text-[11px]">{{ board.tv_screens.length }}</span>
          </button>

          <button
            type="button"
            @click="openScenarioModal"
            class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-[13px] font-semibold text-[#B45309] bg-[#FFFBEB] hover:bg-[#FEF3C7] border border-[#FDE68A] transition"
          >
            <AdjustmentsHorizontalIcon class="w-4 h-4" />
            <span class="hidden md:inline">{{ board.session.scenario_label || 'Kịch bản' }}</span>
            <span>· Đổi</span>
          </button>
        </div>
      </div>
    </header>

    <!-- Main Content -->
    <main class="max-w-[1440px] mx-auto px-4 lg:px-6 pt-5 space-y-5">
      <!-- Loading -->
      <div v-if="loading && !board" class="bg-white rounded-2xl border border-[#E5E7EB] p-20 text-center text-sm text-[#6B7280]">
        Đang tải dữ liệu điều phối giải...
      </div>

      <!-- Error -->
      <div v-else-if="errorMsg && !board" class="max-w-md mx-auto mt-12 bg-white rounded-2xl border border-[#E5E7EB] p-6 text-center shadow-sm">
        <div class="text-base font-bold text-[#DC2626] mb-1">Không mở được màn điều phối</div>
        <div class="text-sm text-[#6B7280] mb-4">{{ errorMsg }}</div>
        <button @click="initSession" class="px-4 py-2 rounded-lg bg-[#D72D36] hover:bg-[#b3111b] text-white text-sm font-semibold">
          Thử lại
        </button>
      </div>

      <template v-else-if="board">
        <!-- Floating Toast (góc dưới phải, không đẩy layout) -->
        <Transition name="toast">
          <div
            v-if="toast"
            class="fixed bottom-5 right-5 z-50 max-w-sm px-4 py-3 rounded-xl text-[13px] font-medium flex items-center gap-3 shadow-lg border"
            :class="toast.type === 'error'
              ? 'bg-[#FEF2F2] border-[#FECACA] text-[#B91C1C]'
              : 'bg-[#111827] border-[#1F2937] text-white'"
          >
            <CheckCircleIcon v-if="toast.type !== 'error'" class="w-4 h-4 text-emerald-400 shrink-0" />
            <ExclamationTriangleIcon v-else class="w-4 h-4 text-red-500 shrink-0" />
            <span class="flex-1">{{ toast.text }}</span>
            <button @click="toast = null" class="opacity-60 hover:opacity-100">
              <XMarkIcon class="w-4 h-4" />
            </button>
          </div>
        </Transition>

        <!-- 5 Ô CHỈ SỐ GỌN NHẸ -->
        <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
          <div class="bg-white rounded-xl border border-[#E5E7EB] px-4 py-3 flex items-center justify-between">
            <div>
              <div class="text-[11.5px] text-[#6B7280] font-medium">Đã chạy</div>
              <div class="text-[20px] font-bold text-[#111827] mt-0.5 tabular-nums">{{ board.metrics.elapsed_minutes }}′</div>
            </div>
            <ClockIcon class="w-5 h-5 text-[#9CA3AF]" />
          </div>

          <div class="bg-white rounded-xl border border-[#E5E7EB] px-4 py-3">
            <div class="flex items-center justify-between">
              <span class="text-[11.5px] text-[#6B7280] font-medium">Trận đã chốt</span>
              <span class="text-[11px] font-semibold text-[#059669]">
                {{ board.metrics.total_count ? Math.round((board.metrics.confirmed_count / board.metrics.total_count) * 100) : 0 }}%
              </span>
            </div>
            <div class="text-[20px] font-bold text-[#111827] mt-0.5 tabular-nums">
              {{ board.metrics.confirmed_count }}<span class="text-[13px] font-normal text-[#9CA3AF]"> / {{ board.metrics.total_count }}</span>
            </div>
          </div>

          <div class="bg-white rounded-xl border border-[#E5E7EB] px-4 py-3">
            <div class="text-[11.5px] text-[#6B7280] font-medium">Thời lượng TB / Kế hoạch</div>
            <div class="text-[20px] font-bold text-[#111827] mt-0.5 tabular-nums">
              {{ board.metrics.avg_actual_duration }}′ <span class="text-[13px] font-normal text-[#9CA3AF]">/ {{ board.metrics.planned_duration }}′</span>
            </div>
          </div>

          <div
            class="rounded-xl border px-4 py-3"
            :class="board.metrics.delay_minutes > 0 ? 'bg-[#FFFDF5] border-[#FCD34D]' : 'bg-white border-[#E5E7EB]'"
          >
            <div class="text-[11.5px] text-[#6B7280] font-medium">Dự kiến xong</div>
            <div class="text-[20px] font-bold text-[#111827] mt-0.5 flex items-center gap-2 tabular-nums">
              <span>{{ board.metrics.estimated_finish_at }}</span>
              <span v-if="board.metrics.delay_minutes > 0" class="text-[11px] font-semibold text-[#B45309] bg-[#FEF3C7] px-1.5 py-0.5 rounded">
                Trễ {{ board.metrics.delay_minutes }}′
              </span>
            </div>
          </div>

          <div class="bg-white rounded-xl border border-[#E5E7EB] px-4 py-3">
            <div class="text-[11.5px] text-[#6B7280] font-medium">Sân hoạt động</div>
            <div class="text-[20px] font-bold text-[#059669] mt-0.5 tabular-nums">
              {{ board.metrics.active_courts }}<span class="text-[13px] font-normal text-[#9CA3AF]"> / {{ board.metrics.total_courts }}</span>
            </div>
          </div>
        </div>

        <!-- CHIP LỌC HẠNG MỤC (chỉ hiện khi nhiều hạng mục) -->
        <div v-if="board.session.is_multi_category" class="flex flex-wrap items-center gap-2">
          <button
            @click="selectCategory(null)"
            class="px-3.5 py-1.5 rounded-full text-[12.5px] font-semibold transition border"
            :class="selectedCategoryId === null
              ? 'bg-[#111827] text-white border-[#111827]'
              : 'bg-white text-[#4B5563] border-[#E5E7EB] hover:bg-[#F9FAFB]'"
          >
            Tất cả ({{ board.metrics.confirmed_count }}/{{ board.metrics.total_count }})
          </button>
          <button
            v-for="cat in board.categories"
            :key="cat.tournament_id"
            @click="selectCategory(cat.tournament_id)"
            class="px-3.5 py-1.5 rounded-full text-[12.5px] font-semibold transition border"
            :class="selectedCategoryId === cat.tournament_id
              ? 'bg-[#D72D36] text-white border-[#D72D36]'
              : 'bg-white text-[#4B5563] border-[#E5E7EB] hover:bg-[#F9FAFB]'"
          >
            {{ cat.name }} · {{ cat.confirmed_count }}/{{ cat.total_count }}
          </button>
        </div>

        <!-- BỐ CỤC CHÍNH 2 CỘT (12-COL) -->
        <div v-if="board.session.is_started" class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
          <!-- CỘT TRÁI (8/12): Ô SÂN + LỊCH KÉO THẢ -->
          <div class="lg:col-span-8 space-y-5">
            <!-- TRÊN SÂN BÂY GIỜ (Card trắng tinh gọn, thanh accent mảnh trên đầu) -->
            <section class="space-y-3">
              <div class="flex items-center justify-between">
                <h2 class="text-[13px] font-bold uppercase tracking-wider text-[#4B5563]">Trên sân bây giờ</h2>
                <button
                  @click="refreshBoard"
                  class="inline-flex items-center gap-1.5 text-[12.5px] font-medium text-[#6B7280] hover:text-[#111827] transition"
                >
                  <ArrowPathIcon class="w-3.5 h-3.5" />
                  <span>Làm mới</span>
                </button>
              </div>

              <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3">
                <div
                  v-for="court in board.courts"
                  :key="court.court_no"
                  @dragover.prevent="dragOverCourtNo = court.court_no"
                  @dragleave="dragOverCourtNo === court.court_no && (dragOverCourtNo = null)"
                  @drop.prevent="onDropMatchToCourt(court.court_no)"
                  class="rounded-xl border shadow-sm hover:shadow transition overflow-hidden flex flex-col justify-between"
                  :class="dragOverCourtNo === court.court_no
                    ? 'bg-[#EFF6FF]/60 border-[#3B82F6] ring-2 ring-[#3B82F6]/30'
                    : 'bg-white border-[#E5E7EB]'"
                >
                  <div class="p-3.5 flex-1 flex flex-col justify-between gap-3">
                    <div class="space-y-2.5">
                      <div class="flex items-center justify-between gap-2">
                        <span class="font-bold text-[14px] text-[#111827]">{{ court.name }}</span>
                        <span
                          class="px-2 py-0.5 rounded-full text-[11px] font-semibold"
                          :class="court.status === 'playing'
                            ? 'bg-[#ECFDF5] text-[#059669]'
                            : (court.status === 'paused' ? 'bg-[#FEF3C7] text-[#B45309]' : 'bg-[#FEF2F2] text-[#DC2626]')"
                        >
                          {{ court.status === 'playing' ? 'Đang đánh' : (court.status === 'paused' ? 'Tạm dừng' : 'Trống') }}
                        </span>
                      </div>

                      <!-- Đang đánh / Tạm dừng -->
                      <template v-if="court.active_match">
                        <div class="flex items-center justify-between text-[11.5px]">
                          <span class="font-bold text-[#1D4ED8]">{{ court.active_match.code }}</span>
                          <span v-if="court.status === 'paused'" class="text-[#B45309] font-semibold">Tạm dừng {{ court.paused_minutes }}′</span>
                          <span v-else class="text-[#6B7280]">{{ court.elapsed_minutes }}′</span>
                        </div>

                        <div class="bg-[#F9FAFB] rounded-lg px-2.5 py-2 space-y-1.5">
                          <div class="flex items-center justify-between gap-2 text-[13px]">
                            <span class="font-medium text-[#111827] truncate">{{ court.active_match.team_a }}</span>
                            <span class="font-extrabold text-[17px] text-[#111827] tabular-nums">{{ court.active_match.score_a }}</span>
                          </div>
                          <div class="h-px bg-[#E5E7EB]"></div>
                          <div class="flex items-center justify-between gap-2 text-[13px]">
                            <span class="font-medium text-[#111827] truncate">{{ court.active_match.team_b }}</span>
                            <span class="font-extrabold text-[17px] text-[#111827] tabular-nums">{{ court.active_match.score_b }}</span>
                          </div>
                        </div>
                      </template>

                      <!-- Sân trống -->
                      <template v-else>
                        <div v-if="court.next_ready_match" class="bg-[#FEF2F2]/70 rounded-lg px-2.5 py-2 space-y-0.5">
                          <div class="text-[10.5px] font-bold text-[#DC2626] uppercase">Sẵn sàng · {{ court.next_ready_match.code }}</div>
                          <div class="text-[12.5px] font-medium text-[#111827] leading-snug line-clamp-2">
                            {{ court.next_ready_match.team_a }} – {{ court.next_ready_match.team_b }}
                          </div>
                        </div>
                        <div v-else class="text-[12px] text-[#9CA3AF] py-4 text-center">
                          Chưa có trận sẵn sàng
                        </div>
                      </template>

                      <div class="text-[11.5px] text-[#6B7280] flex items-center justify-between pt-1">
                        <span class="truncate">{{ court.referee ? `TT: ${court.referee.name}` : 'Chưa gán TT' }}</span>
                        <span v-if="court.referee" class="text-[#9CA3AF] shrink-0">{{ court.referee.matches_officiated }} trận</span>
                      </div>
                    </div>

                    <!-- Nút thao tác gọn -->
                    <div class="flex items-center gap-1.5 pt-1 border-t border-[#F3F4F6]">
                      <template v-if="court.status === 'empty'">
                        <button
                          v-if="court.next_ready_match"
                          @click="handleCallNext(court.court_no)"
                          :disabled="busy"
                          class="flex-1 py-2 px-2.5 rounded-lg bg-[#D72D36] hover:bg-[#b3111b] text-white text-[12px] font-semibold transition"
                        >
                          Gọi {{ court.next_ready_match.code }}
                        </button>
                        <button
                          v-if="court.next_ready_match"
                          @click="handleAnnounce(court)"
                          title="Hiển thị đầy đủ tên đội để đọc loa"
                          class="p-2 rounded-lg text-[#4B5563] bg-[#F3F4F6] hover:bg-[#E5E7EB] transition"
                        >
                          <MegaphoneIcon class="w-4 h-4" />
                        </button>
                        <button
                          v-else-if="availableReadyMatchesForCourt(court.court_no).length"
                          @click="pickMatchModalCourtNo = court.court_no"
                          :disabled="busy"
                          class="flex-1 py-2 px-2.5 rounded-lg bg-[#EFF6FF] hover:bg-[#DBEAFE] text-[#1D4ED8] text-[12px] font-semibold transition"
                        >
                          Chọn trận sẵn sàng ({{ availableReadyMatchesForCourt(court.court_no).length }})
                        </button>
                        <span v-else class="w-full text-center py-1.5 text-[11.5px] text-[#9CA3AF]">
                          Các đội khác đang bận / chờ vòng
                        </span>
                      </template>

                      <template v-else-if="court.status === 'paused'">
                        <button
                          @click="handleResume(court.active_match.match_id)"
                          class="flex-1 py-2 rounded-lg bg-[#F59E0B] hover:bg-[#D97706] text-white text-[12px] font-semibold transition"
                        >
                          Đánh tiếp
                        </button>
                        <button
                          @click="openScoreModal(court.active_match, court.court_no)"
                          class="py-2 px-2.5 rounded-lg bg-[#F3F4F6] hover:bg-[#E5E7EB] text-[12px] font-semibold text-[#374151]"
                        >
                          Nhập KQ
                        </button>
                      </template>

                      <template v-else>
                        <button
                          @click="openScoreModal(court.active_match, court.court_no)"
                          class="flex-1 py-2 rounded-lg bg-[#ECFDF5] hover:bg-[#D1FAE5] text-[#059669] text-[12px] font-bold transition"
                        >
                          Nhập &amp; chốt kết quả
                        </button>
                      </template>
                    </div>
                  </div>
                </div>
              </div>
            </section>

            <!-- LỊCH THEO SÂN (KÉO THẢ TRỰC TIẾP + NÚT NHANH HOVER) -->
            <section class="bg-white rounded-2xl border border-[#E5E7EB] shadow-sm overflow-hidden">
              <div class="px-4 py-3 border-b border-[#F3F4F6] flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                  <h2 class="text-[13px] font-bold uppercase tracking-wider text-[#374151]">Lịch theo sân &amp; Hàng đợi</h2>
                  <span class="text-[11.5px] text-[#9CA3AF] hidden sm:inline">· Kéo thả thẻ trận sang sân khác hoặc bấm ↑ để đưa lên trước</span>
                </div>
              </div>

              <div class="divide-y divide-[#F3F4F6] overflow-x-auto">
                <div
                  v-for="court in board.courts"
                  :key="court.court_no"
                  @dragover.prevent="dragOverCourtNo = court.court_no"
                  @dragleave="dragOverCourtNo === court.court_no && (dragOverCourtNo = null)"
                  @drop.prevent="onDropMatchToCourt(court.court_no)"
                  class="flex items-stretch min-w-[640px] transition-colors"
                  :class="dragOverCourtNo === court.court_no ? 'bg-[#EFF6FF]' : 'hover:bg-[#FAFAFB]'"
                >
                  <!-- Cột nhãn sân -->
                  <div class="w-[126px] shrink-0 px-3.5 py-3 bg-[#F9FAFB] border-r border-[#F3F4F6] flex flex-col justify-center">
                    <div class="font-bold text-[13px] text-[#111827]">{{ court.name }}</div>
                    <div class="text-[11.5px] text-[#6B7280] truncate">{{ court.referee?.name || 'Chưa gán TT' }}</div>
                    <div class="text-[11px] text-[#9CA3AF] mt-0.5 tabular-nums">~{{ court.estimated_finish_time }}</div>
                  </div>

                  <!-- Hàng khối trận -->
                  <div class="flex-1 px-3 pt-3 pb-2.5 pr-3 flex items-center gap-2 overflow-x-auto">
                    <!-- Trận đang đánh -->
                    <div
                      v-if="court.active_match"
                      class="px-3 py-2 rounded-lg border shrink-0 min-w-[144px]"
                      :class="court.status === 'paused'
                        ? 'bg-[#FFFBEB] border-[#FCD34D] text-[#92400E]'
                        : 'bg-[#ECFDF5] border-[#A7F3D0] text-[#065F46]'"
                    >
                      <div class="text-[11px] font-bold flex items-center justify-between gap-2">
                        <span>{{ court.active_match.code }}</span>
                        <span>{{ court.status === 'paused' ? 'Tạm dừng' : 'Đang đánh' }}</span>
                      </div>
                      <div class="text-[11.5px] font-medium truncate max-w-[155px] mt-0.5">
                        {{ court.active_match.team_a }} – {{ court.active_match.team_b }}
                      </div>
                    </div>

                    <!-- Các trận đang chờ (draggable + hover quick actions) -->
                    <div
                      v-for="m in court.queue"
                      :key="m.match_id"
                      draggable="true"
                      @dragstart="onDragStartMatch($event, m)"
                      @dragend="onDragEndMatch"
                      class="group relative px-3 py-2 rounded-lg border border-[#E5E7EB] bg-white hover:border-[#93C5FD] hover:shadow-sm shrink-0 min-w-[155px] max-w-[185px] cursor-grab active:cursor-grabbing transition"
                    >
                      <div class="flex items-center justify-between gap-2 text-[11.5px]">
                        <span class="font-bold text-[#111827]">{{ m.code }}</span>
                        <span class="text-[11px] font-mono text-[#6B7280]">~{{ m.estimated_start_time }}</span>
                      </div>
                      <div class="text-[11.5px] text-[#4B5563] truncate mt-0.5">
                        {{ m.team_a }} – {{ m.team_b }}
                      </div>
                      <div v-if="!m.ready" class="text-[10.5px] text-[#B45309] truncate mt-0.5">
                        {{ m.not_ready_reason }}
                      </div>

                      <!-- Nút nhanh khi hover -->
                      <div class="absolute -top-2 -right-2 hidden group-hover:flex items-center gap-1">
                        <button
                          v-if="m.queue_position > 1"
                          @click.stop="handleMoveUp(m.match_id)"
                          title="Đưa lên đánh trước"
                          class="w-6 h-6 rounded-full bg-[#1D4ED8] hover:bg-[#1E40AF] text-white shadow flex items-center justify-center"
                        >
                          <ArrowUpIcon class="w-3.5 h-3.5" />
                        </button>
                      </div>
                    </div>

                    <span v-if="!court.active_match && !court.queue.length" class="text-[12px] text-[#9CA3AF] italic">
                      {{ dragOverCourtNo === court.court_no ? 'Thả trận vào đây' : 'Sân trống hàng đợi' }}
                    </span>
                  </div>
                </div>
              </div>
            </section>
          </div>

          <!-- CỘT PHẢI (4/12): GỌN 2 KHỐI (CHỜ CHỐT + TAB KHỐI LƯỢNG/NHẬT KÝ) -->
          <div class="lg:col-span-4 space-y-4">
            <!-- CHỜ BTC CHỐT -->
            <div class="bg-white rounded-2xl border border-[#E5E7EB] shadow-sm overflow-hidden">
              <div class="px-4 py-3 border-b border-[#F3F4F6] flex items-center justify-between">
                <div class="flex items-center gap-2">
                  <span class="font-bold text-[13.5px] text-[#111827]">Chờ BTC chốt</span>
                  <span
                    class="px-2 py-0.5 rounded-full text-[11px] font-bold"
                    :class="board.pending_confirmations.length ? 'bg-[#FEF2F2] text-[#DC2626]' : 'bg-[#F3F4F6] text-[#6B7280]'"
                  >
                    {{ board.pending_confirmations.length }}
                  </span>
                </div>
                <button
                  v-if="board.pending_confirmations.length >= 2"
                  @click="handleConfirmAll"
                  :disabled="busy"
                  class="px-2.5 py-1 rounded-lg bg-[#D72D36] hover:bg-[#b3111b] text-white text-[12px] font-semibold transition"
                >
                  Chốt tất cả
                </button>
              </div>

              <div class="p-3.5">
                <div v-if="!board.pending_confirmations.length" class="text-[12.5px] text-[#9CA3AF] text-center py-5">
                  Không còn trận nào chờ chốt
                </div>
                <div v-else class="space-y-2.5">
                  <div
                    v-for="item in board.pending_confirmations"
                    :key="item.match_id"
                    class="p-3 rounded-xl bg-[#FAFAFB] border border-[#E5E7EB] space-y-2"
                  >
                    <div class="flex items-center justify-between text-[11.5px]">
                      <span class="font-bold text-[#1D4ED8]">{{ item.code }}</span>
                      <span class="text-[#6B7280]">TT {{ item.submitted_by?.full_name }} · {{ item.waiting_minutes }}′ trước</span>
                    </div>
                    <div class="text-[13.5px] font-semibold text-[#111827]">
                      {{ item.team_a }}
                      <span class="px-1.5 py-0.5 mx-1 rounded bg-[#FEF2F2] text-[#DC2626] font-extrabold">{{ item.score_a }}–{{ item.score_b }}</span>
                      {{ item.team_b }}
                    </div>
                    <div v-if="item.note" class="text-[12px] text-[#B45309]">Ghi chú: {{ item.note }}</div>
                    <button
                      @click="handleConfirmOne(item.match_id)"
                      :disabled="busy"
                      class="w-full py-1.5 rounded-lg bg-[#D72D36] hover:bg-[#b3111b] text-white text-[12.5px] font-semibold transition"
                    >
                      Chốt kết quả
                    </button>
                  </div>
                </div>
              </div>
            </div>

            <!-- TAB GỘP: KHỐI LƯỢNG & NHẬT KÝ (giữ 2 cột cân đối chiều cao) -->
            <div class="bg-white rounded-2xl border border-[#E5E7EB] p-4 shadow-sm space-y-3">
              <div class="flex items-center gap-1 p-1 rounded-xl bg-[#F3F4F6]">
                <button
                  @click="sideTab = 'teams'"
                  class="flex-1 py-1.5 rounded-lg text-[12px] font-semibold transition"
                  :class="sideTab === 'teams' ? 'bg-white text-[#111827] shadow-sm' : 'text-[#6B7280] hover:text-[#111827]'"
                >
                  Đội
                </button>
                <button
                  @click="sideTab = 'referees'"
                  class="flex-1 py-1.5 rounded-lg text-[12px] font-semibold transition"
                  :class="sideTab === 'referees' ? 'bg-white text-[#111827] shadow-sm' : 'text-[#6B7280] hover:text-[#111827]'"
                >
                  Trọng tài
                </button>
                <button
                  @click="sideTab = 'logs'"
                  class="flex-1 py-1.5 rounded-lg text-[12px] font-semibold transition"
                  :class="sideTab === 'logs' ? 'bg-white text-[#111827] shadow-sm' : 'text-[#6B7280] hover:text-[#111827]'"
                >
                  Nhật ký
                </button>
              </div>

              <div v-if="sideTab === 'teams'" class="divide-y divide-[#F3F4F6] text-[12.5px]">
                <div v-for="t in board.workload.teams" :key="t.team_id" class="flex items-center justify-between py-2">
                  <span class="font-medium text-[#111827] truncate pr-2">{{ t.team_name }}</span>
                  <span
                    class="shrink-0 font-semibold"
                    :class="t.on_court ? 'text-[#059669]' : (t.warning ? 'text-[#B45309]' : 'text-[#6B7280]')"
                  >
                    {{ t.on_court ? `Sân ${t.on_court}` : `nghỉ ${t.rest_minutes}′` }}
                  </span>
                </div>
                <div v-if="!board.workload.teams.length" class="text-[#9CA3AF] text-center py-4">Chưa có dữ liệu</div>
              </div>

              <div v-else-if="sideTab === 'referees'" class="divide-y divide-[#F3F4F6] text-[12.5px]">
                <div v-for="r in board.workload.referees" :key="r.user_id" class="flex items-center justify-between py-2">
                  <span class="font-medium text-[#111827]">{{ r.name }} · Sân {{ r.court_no }}</span>
                  <span :class="r.warning ? 'text-[#B45309] font-bold' : 'text-[#6B7280]'">
                    {{ r.matches_officiated }} trận · {{ r.continuous_minutes }}′
                  </span>
                </div>
                <div v-if="!board.workload.referees.length" class="text-[#9CA3AF] text-center py-4">Chưa gán trọng tài</div>
              </div>

              <div v-else class="divide-y divide-[#F3F4F6] text-[12.5px]">
                <div v-for="log in board.logs" :key="log.id" class="py-2 flex gap-2.5">
                  <span class="text-[#9CA3AF] font-mono shrink-0">{{ log.time }}</span>
                  <span class="text-[#374151]">{{ log.message }}</span>
                </div>
                <div v-if="!board.logs.length" class="text-[#9CA3AF] text-center py-4">Chưa có sự kiện nào</div>
              </div>
            </div>
          </div>
        </div>
      </template>
    </main>

    <!-- ========== MODAL 1: THIẾT LẬP / ĐỔI KỊCH BẢN ========== -->
    <Transition name="modal">
      <div
        v-if="showScenarioModal && board"
        class="fixed inset-0 z-50 bg-black/45 backdrop-blur-[1px] flex items-center justify-center p-4"
        @click.self="board.session.is_started && (showScenarioModal = false)"
      >
        <div class="modal-panel w-full max-w-4xl max-h-[90vh] bg-white rounded-2xl shadow-2xl border border-[#E5E7EB] flex flex-col overflow-hidden">
        <div class="px-6 py-4 border-b border-[#F3F4F6] flex items-center justify-between">
          <div>
            <h2 class="text-[17px] font-bold text-[#111827]">
              {{ board.session.is_started ? 'Đổi kịch bản điều phối' : 'Thiết lập kịch bản điều phối' }}
            </h2>
            <p class="text-[12.5px] text-[#6B7280]">
              {{ board.session.is_started ? 'Chỉ xếp lại các trận đang chờ. Trận đang đánh / tạm dừng / chờ chốt giữ nguyên.' : 'Chọn số sân, thời lượng mỗi trận và phương án xếp tối ưu.' }}
            </p>
          </div>
          <button v-if="board.session.is_started" @click="showScenarioModal = false" class="p-1.5 rounded-full hover:bg-[#F3F4F6] text-[#6B7280]">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <div class="p-6 overflow-y-auto space-y-5">
          <!-- Controls số sân & thời lượng -->
          <div class="grid grid-cols-1 md:grid-cols-2 gap-4 p-4 rounded-xl bg-[#F9FAFB] border border-[#F3F4F6]">
            <div class="space-y-2">
              <div class="flex items-center justify-between">
                <span class="text-[13px] font-bold text-[#111827]">Số sân sử dụng</span>
                <span class="text-[11px] text-[#9CA3AF]">Không giới hạn (1–99)</span>
              </div>
              <div class="flex flex-wrap items-center gap-1.5">
                <button @click="changeSimCourt(-1)" class="w-8 h-8 rounded-lg bg-white border border-[#E5E7EB] hover:bg-[#F3F4F6] font-bold">−</button>
                <input
                  v-model.number="simCourtCount"
                  @change="onManualCourtInput"
                  type="number"
                  min="1"
                  max="99"
                  class="w-14 h-8 rounded-lg bg-white border border-[#E5E7EB] text-center font-bold text-[14px]"
                />
                <button @click="changeSimCourt(1)" class="w-8 h-8 rounded-lg bg-white border border-[#E5E7EB] hover:bg-[#F3F4F6] font-bold">+</button>
                <div class="flex gap-1 ml-1">
                  <button
                    v-for="preset in [2, 4, 6, 8, 12]"
                    :key="preset"
                    @click="setSimCourt(preset)"
                    class="px-2 py-1 rounded-md text-[12px] font-semibold border transition"
                    :class="simCourtCount === preset ? 'bg-[#111827] text-white border-[#111827]' : 'bg-white text-[#4B5563] border-[#E5E7EB]'"
                  >
                    {{ preset }}
                  </button>
                </div>
              </div>
            </div>

            <div class="space-y-2">
              <div class="flex items-center justify-between">
                <span class="text-[13px] font-bold text-[#111827]">Thời lượng mỗi trận</span>
                <span class="text-[11px] text-[#9CA3AF]">5–60 phút</span>
              </div>
              <div class="flex flex-wrap items-center gap-1.5">
                <button
                  v-for="dur in [10, 12, 15, 18, 20, 25, 30]"
                  :key="dur"
                  @click="changeSimDuration(dur)"
                  class="px-2.5 py-1 rounded-lg text-[12px] font-semibold border transition"
                  :class="simDuration === dur ? 'bg-[#D72D36] text-white border-[#D72D36]' : 'bg-white text-[#4B5563] border-[#E5E7EB]'"
                >
                  {{ dur }}′
                </button>
                <input
                  v-model.number="simDuration"
                  @change="onManualDurationInput"
                  type="number"
                  min="5"
                  max="60"
                  class="w-14 h-8 rounded-lg bg-white border border-[#E5E7EB] text-center text-[12.5px] font-bold ml-1"
                />
              </div>
            </div>
          </div>

          <div v-if="simResult" class="space-y-4">
            <div class="px-4 py-2.5 rounded-xl bg-[#ECFDF5] border border-[#A7F3D0] text-[13px] text-[#065F46] font-medium flex items-center gap-2">
              <span class="px-2 py-0.5 rounded-full bg-[#059669] text-white text-[11px] font-bold shrink-0">Gợi ý</span>
              <span>{{ simResult.recommendation_reason }}</span>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
              <div
                v-for="sc in simResult.scenarios"
                :key="sc.scenario"
                @click="selectedScenario = sc.scenario"
                class="p-4 rounded-xl border-2 cursor-pointer transition space-y-3"
                :class="selectedScenario === sc.scenario ? 'bg-[#FFF9F9] border-[#D72D36]' : 'bg-white border-[#E5E7EB] hover:border-[#D1D5DB]'"
              >
                <div class="flex items-center justify-between gap-2">
                  <span class="font-bold text-[14.5px] text-[#111827]">{{ sc.label }}</span>
                  <span v-if="sc.recommended" class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-[#059669] text-white">Gợi ý tốt nhất</span>
                </div>
                <p class="text-[12px] text-[#6B7280]">{{ sc.description }}</p>

                <!-- Biểu đồ timeline -->
                <div class="p-2.5 rounded-lg bg-[#F9FAFB] space-y-1.5">
                  <div class="flex justify-between text-[11px] text-[#9CA3AF] font-mono">
                    <span>{{ simResult.start_time }}</span>
                    <span class="font-bold text-[#111827]">{{ sc.finish_time }} ({{ sc.finish_diff_label }})</span>
                  </div>
                  <div v-for="(cat, catIdx) in board.categories" :key="cat.tournament_id" class="flex items-center gap-2">
                    <span class="w-16 text-[11px] font-medium text-[#4B5563] truncate">{{ cat.name }}</span>
                    <div class="flex-1 h-2.5 rounded-full bg-[#E5E7EB] relative overflow-hidden">
                      <div
                        v-for="(seg, sIdx) in (sc.category_timelines?.[catIdx] || [])"
                        :key="sIdx"
                        class="absolute top-0 bottom-0 rounded-full"
                        :class="timelineBarColor(catIdx)"
                        :style="timelineSegmentStyle(seg, maxSimFinishMinutes)"
                      ></div>
                    </div>
                  </div>
                </div>

                <div class="grid grid-cols-3 gap-2 pt-2 border-t border-[#F3F4F6] text-[12px]">
                  <div>
                    <div class="text-[#9CA3AF] text-[11px]">Xong</div>
                    <div class="font-bold text-[#111827]">{{ sc.finish_time }}</div>
                  </div>
                  <div>
                    <div class="text-[#9CA3AF] text-[11px]">Chờ TB / max</div>
                    <div class="font-bold" :class="sc.wait_color === 'green' ? 'text-[#059669]' : (sc.wait_color === 'yellow' ? 'text-[#B45309]' : 'text-[#DC2626]')">
                      {{ sc.avg_wait_minutes }}′ / {{ sc.max_wait_minutes }}′
                    </div>
                  </div>
                  <div>
                    <div class="text-[#9CA3AF] text-[11px]">Sân chạy</div>
                    <div class="font-bold text-[#111827]">{{ sc.court_utilization_pct }}%</div>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="px-6 py-3.5 bg-[#F9FAFB] border-t border-[#F3F4F6] flex items-center justify-end gap-2">
          <button
            v-if="board.session.is_started"
            @click="showScenarioModal = false"
            class="px-4 py-2 rounded-lg bg-white border border-[#E5E7EB] text-[13px] font-semibold text-[#374151]"
          >
            Hủy
          </button>
          <button
            @click="handleApplyScenario"
            :disabled="busy"
            class="px-5 py-2 rounded-lg bg-[#D72D36] hover:bg-[#b3111b] text-white text-[13px] font-bold disabled:opacity-50"
          >
            Áp dụng "{{ selectedScenarioLabel }}" ({{ simCourtCount }} sân · {{ simDuration }}′)
          </button>
        </div>
      </div>
      </div>
    </Transition>

    <!-- ========== DRAWER 2: CẤU HÌNH MÀN HÌNH TV ========== -->
    <Transition name="drawer">
      <div
        v-if="showTvDrawer && board"
        class="fixed inset-0 z-50 bg-black/40 flex justify-end"
        @click.self="showTvDrawer = false"
      >
        <div class="drawer-panel w-full max-w-lg bg-white h-full shadow-2xl flex flex-col">
        <div class="px-5 py-4 border-b border-[#E5E7EB] flex items-center justify-between">
          <div>
            <h2 class="text-[16px] font-bold text-[#111827]">Màn hình TV ({{ board.tv_screens.length }}/3)</h2>
            <p class="text-[12px] text-[#6B7280]">Mở link trên TV khu thi đấu (không cần đăng nhập).</p>
          </div>
          <button @click="showTvDrawer = false" class="p-1.5 rounded-full hover:bg-[#F3F4F6] text-[#6B7280]">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <div class="p-5 flex-1 overflow-y-auto space-y-3">
          <div v-for="tv in board.tv_screens" :key="tv.id" class="p-4 rounded-xl bg-[#F9FAFB] border border-[#E5E7EB] space-y-3">
            <div class="flex items-center justify-between">
              <span class="font-bold text-[14px] text-[#111827]">Màn {{ tv.screen_no }}</span>
              <button v-if="tv.screen_no > 1" @click="handleDeleteTv(tv.id)" class="text-[12px] font-semibold text-[#DC2626] hover:underline">
                Bỏ màn
              </button>
            </div>
            <select
              :value="tv.display_mode"
              @change="handleUpdateTv(tv, $event.target.value)"
              class="w-full px-3 py-2 rounded-lg bg-white border border-[#E5E7EB] text-[13px]"
            >
              <option value="courts_all">Điều phối sân – tất cả sân</option>
              <option v-if="board.session.court_count > 4" value="courts_first_half">Điều phối sân – nửa đầu</option>
              <option v-if="board.session.court_count > 4" value="courts_second_half">Điều phối sân – nửa sau</option>
              <option value="standings_all">Bảng xếp hạng – các hạng mục</option>
              <option value="bracket">Sơ đồ loại trực tiếp</option>
              <option value="upcoming_schedule">Lịch sắp tới – toàn màn</option>
            </select>
            <div class="flex items-center gap-2">
              <code class="flex-1 text-[12px] text-[#1D4ED8] bg-white border border-[#E5E7EB] px-2.5 py-1.5 rounded-lg truncate">/tv/{{ tv.slug }}</code>
              <button @click="copyTvLink(tv.slug)" class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-white hover:bg-[#F3F4F6] border border-[#E5E7EB] text-[12px] font-semibold">
                <DocumentDuplicateIcon class="w-3.5 h-3.5" />
                <span>Copy</span>
              </button>
              <router-link
                :to="{ name: 'public-dispatch-tv', params: { slug: tv.slug } }"
                target="_blank"
                class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg bg-[#1D4ED8] hover:bg-[#1E40AF] text-white text-[12px] font-semibold"
              >
                <span>Mở</span>
                <ArrowTopRightOnSquareIcon class="w-3.5 h-3.5" />
              </router-link>
            </div>
          </div>

          <button
            v-if="board.tv_screens.length < 3"
            @click="handleAddTv"
            class="w-full py-2.5 rounded-xl border-2 border-dashed border-[#CBD5E1] hover:border-[#1D4ED8] text-[#1D4ED8] text-[13px] font-semibold transition"
          >
            + Thêm Màn {{ board.tv_screens.length + 1 }}
          </button>
        </div>
      </div>
      </div>
    </Transition>

    <!-- ========== MODAL 3: NHẬP & CHỐT KẾT QUẢ BTC ========== -->
    <Transition name="modal">
      <div
        v-if="editingMatch"
        class="fixed inset-0 z-50 bg-black/45 flex items-center justify-center p-4"
        @click.self="editingMatch = null"
      >
        <div class="modal-panel w-full max-w-md bg-white rounded-2xl shadow-2xl border border-[#E5E7EB] overflow-hidden">
        <div class="px-5 py-3.5 border-b border-[#F3F4F6] flex items-center justify-between">
          <div class="font-bold text-[15px] text-[#111827]">
            Nhập &amp; chốt {{ editingMatch.code }} · Sân {{ editingMatch.court_no }}
          </div>
          <button @click="editingMatch = null" class="p-1 rounded-full hover:bg-[#F3F4F6] text-[#6B7280]">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <div class="p-5 space-y-4">
          <div class="space-y-3">
            <div class="flex items-center justify-between gap-3">
              <span class="text-[14px] font-semibold text-[#111827] truncate">{{ editingMatch.team_a }}</span>
              <div class="flex items-center gap-1.5 shrink-0">
                <button @click="editScoreA = Math.max(0, editScoreA - 1)" class="w-9 h-9 rounded-lg bg-[#F3F4F6] hover:bg-[#E5E7EB] font-bold">−</button>
                <input v-model.number="editScoreA" @keyup.enter="editValidation.valid && handleBtcConfirmDirect()" type="number" min="0" class="w-16 h-9 rounded-lg border border-[#D1D5DB] text-center text-[18px] font-bold" />
                <button @click="editScoreA++" class="w-9 h-9 rounded-lg bg-[#F3F4F6] hover:bg-[#E5E7EB] font-bold">+</button>
              </div>
            </div>
            <div class="flex items-center justify-between gap-3">
              <span class="text-[14px] font-semibold text-[#111827] truncate">{{ editingMatch.team_b }}</span>
              <div class="flex items-center gap-1.5 shrink-0">
                <button @click="editScoreB = Math.max(0, editScoreB - 1)" class="w-9 h-9 rounded-lg bg-[#F3F4F6] hover:bg-[#E5E7EB] font-bold">−</button>
                <input v-model.number="editScoreB" @keyup.enter="editValidation.valid && handleBtcConfirmDirect()" type="number" min="0" class="w-16 h-9 rounded-lg border border-[#D1D5DB] text-center text-[18px] font-bold" />
                <button @click="editScoreB++" class="w-9 h-9 rounded-lg bg-[#F3F4F6] hover:bg-[#E5E7EB] font-bold">+</button>
              </div>
            </div>

            <input
              v-model="editNote"
              type="text"
              placeholder="Ghi chú (VD: Đội 7 vắng, xử 11-0)"
              class="w-full px-3 py-2 rounded-lg bg-[#F9FAFB] border border-[#E5E7EB] text-[13px] focus:outline-none focus:border-[#D72D36]"
            />
          </div>

          <div class="flex items-center gap-1.5 text-[13px] font-semibold" :class="editValidation.valid ? 'text-[#059669]' : 'text-[#B45309]'">
            <CheckCircleIcon v-if="editValidation.valid" class="w-4 h-4 shrink-0" />
            <ExclamationTriangleIcon v-else class="w-4 h-4 shrink-0" />
            <span>{{ editValidation.valid ? editValidation.text : editValidation.error }}</span>
          </div>

          <div class="flex gap-2 pt-1">
            <button @click="editingMatch = null" class="px-4 py-2.5 rounded-xl bg-[#F3F4F6] hover:bg-[#E5E7EB] text-[13px] font-semibold text-[#374151]">
              Hủy
            </button>
            <button
              @click="handleBtcConfirmDirect"
              :disabled="!editValidation.valid || busy"
              class="flex-1 py-2.5 rounded-xl bg-[#D72D36] hover:bg-[#b3111b] disabled:opacity-40 text-white text-[13.5px] font-bold"
            >
              Chốt kết quả
            </button>
          </div>
        </div>
      </div>
      </div>
    </Transition>

    <!-- ========== MODAL 4: HIỂN THỊ ĐẦY ĐỦ TÊN ĐỘI ĐỂ BTC ĐỌC LOA ========== -->
    <Transition name="modal">
      <div
        v-if="announceModal"
        class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4"
        @click.self="announceModal = null"
      >
        <div class="modal-panel w-full max-w-xl bg-white rounded-2xl shadow-2xl overflow-hidden">
        <div class="px-5 py-4 bg-[#D72D36] text-white flex items-center justify-between">
          <div class="flex items-center gap-2.5">
            <MegaphoneIcon class="w-5 h-5" />
            <span class="font-bold text-[16px]">Gọi đội vào Sân {{ announceModal.court_no }}</span>
            <span class="px-2 py-0.5 rounded bg-white/20 text-[12px] font-bold">{{ announceModal.code }}</span>
          </div>
          <button @click="announceModal = null" class="p-1 rounded-full hover:bg-white/20">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <div class="p-6 space-y-4">
          <div class="text-center text-[12.5px] font-semibold text-[#6B7280] uppercase tracking-wide">
            {{ announceModal.category_name }}
          </div>
          <div class="p-4 rounded-xl bg-[#F9FAFB] border border-[#E5E7EB] text-center">
            <div class="text-[11px] uppercase font-bold text-[#9CA3AF] mb-1">Đội 1</div>
            <div class="text-[22px] font-extrabold text-[#111827]">{{ announceModal.team_a }}</div>
          </div>
          <div class="text-center text-[12px] font-bold text-[#D72D36] uppercase">GẶP</div>
          <div class="p-4 rounded-xl bg-[#F9FAFB] border border-[#E5E7EB] text-center">
            <div class="text-[11px] uppercase font-bold text-[#9CA3AF] mb-1">Đội 2</div>
            <div class="text-[22px] font-extrabold text-[#111827]">{{ announceModal.team_b }}</div>
          </div>
          <div class="p-3.5 rounded-xl bg-[#FFFBEB] border border-[#FDE68A] text-[13px] text-[#78350F]">
            <div class="text-[11px] uppercase font-bold text-[#B45309] mb-1">Câu đọc mẫu</div>
            <div>“{{ announceModal.speech_text }}”</div>
          </div>
          <div class="flex justify-end gap-2">
            <button @click="copyAnnounceText" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-[#F3F4F6] hover:bg-[#E5E7EB] text-[13px] font-semibold">
              <DocumentDuplicateIcon class="w-4 h-4" />
              <span>Sao chép</span>
            </button>
            <button @click="announceModal = null" class="px-5 py-2 rounded-lg bg-[#D72D36] hover:bg-[#b3111b] text-white text-[13px] font-bold">
              Đóng
            </button>
          </div>
        </div>
      </div>
      </div>
    </Transition>

    <!-- MODAL CHỌN TRẬN SẴN SÀNG TỪ SÂN KHÁC ĐỂ ĐƯA LÊN SÂN TRỐNG -->
    <Transition name="modal">
      <div
        v-if="pickMatchModalCourtNo !== null"
        class="fixed inset-0 z-50 bg-black/45 backdrop-blur-[2px] flex items-center justify-center p-4"
        @click.self="pickMatchModalCourtNo = null"
      >
        <div class="modal-panel bg-white rounded-2xl w-full max-w-xl max-h-[82vh] flex flex-col overflow-hidden shadow-2xl border border-[#E5E7EB]">
          <div class="px-5 py-4 border-b border-[#F3F4F6] flex items-center justify-between">
            <div>
              <h3 class="text-[16px] font-bold text-[#111827]">Đưa trận sẵn sàng lên Sân {{ pickMatchModalCourtNo }}</h3>
              <p class="text-[12px] text-[#6B7280] mt-0.5">Các trận dưới đây có cả 2 đội đang rảnh, sẵn sàng thi đấu ngay</p>
            </div>
            <button @click="pickMatchModalCourtNo = null" class="p-1.5 rounded-lg hover:bg-[#F3F4F6] text-[#6B7280]">
              <XMarkIcon class="w-5 h-5" />
            </button>
          </div>

          <div class="flex-1 overflow-y-auto p-4 space-y-2.5">
            <div
              v-for="m in availableReadyMatchesForCourt(pickMatchModalCourtNo)"
              :key="m.match_id"
              class="p-3.5 rounded-xl border border-[#E5E7EB] hover:border-[#93C5FD] bg-[#FAFAFB] flex flex-col sm:flex-row sm:items-center justify-between gap-3 transition"
            >
              <div class="min-w-0">
                <div class="flex items-center gap-2 text-[12px]">
                  <span class="font-bold text-[#1D4ED8]">{{ m.code }}</span>
                  <span class="px-2 py-0.5 rounded bg-white border border-[#E5E7EB] text-[11px] font-medium text-[#6B7280]">
                    Đang chờ ở Sân {{ m.court_no }}
                  </span>
                </div>
                <div class="text-[13px] font-semibold text-[#111827] mt-1">
                  {{ m.team_a }} <span class="font-normal text-[#9CA3AF]">gặp</span> {{ m.team_b }}
                </div>
              </div>
              <div class="flex items-center gap-1.5 shrink-0">
                <button
                  @click="handlePullAndCallMatch(m, pickMatchModalCourtNo, false)"
                  :disabled="busy"
                  class="px-3 py-1.5 rounded-lg bg-white border border-[#E5E7EB] hover:bg-[#F3F4F6] text-[#374151] text-[12px] font-semibold transition"
                >
                  Chuyển vào hàng
                </button>
                <button
                  @click="handlePullAndCallMatch(m, pickMatchModalCourtNo, true)"
                  :disabled="busy"
                  class="px-3.5 py-1.5 rounded-lg bg-[#D72D36] hover:bg-[#b3111b] text-white text-[12px] font-semibold transition"
                >
                  Gọi lên Sân {{ pickMatchModalCourtNo }}
                </button>
              </div>
            </div>

            <div v-if="!availableReadyMatchesForCourt(pickMatchModalCourtNo).length" class="py-10 text-center text-[13px] text-[#9CA3AF]">
              Hiện không còn trận nào sẵn sàng ở các sân khác.
            </div>
          </div>
        </div>
      </div>
    </Transition>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ChevronLeftIcon,
  MegaphoneIcon,
  ArrowPathIcon,
  XMarkIcon,
  ArrowUpIcon,
  TvIcon,
  AdjustmentsHorizontalIcon,
  ArrowTopRightOnSquareIcon,
  DocumentDuplicateIcon,
  CheckCircleIcon,
  ExclamationTriangleIcon,
  ClockIcon,
} from '@heroicons/vue/24/outline';
import {
  createDispatchSession,
  simulateDispatchScenario,
  applyDispatchScenario,
  getDispatchBoard,
  callNextMatchOnCourt,
  announceCourtMatch,
  moveDispatchMatchUp,
  transferDispatchMatchCourt,
  resumeDispatchMatch,
  confirmDispatchMatch,
  confirmAllDispatchPending,
  addDispatchTvScreen,
  updateDispatchTvScreen,
  deleteDispatchTvScreen,
} from '@/service/dispatch.js';

const route = useRoute();
const router = useRouter();
const loading = ref(true);
const busy = ref(false);
const errorMsg = ref('');
const toast = ref(null);
const board = ref(null);
const sessionId = ref(null);
const selectedCategoryId = ref(null);
const sideTab = ref('teams');

const showTvDrawer = ref(false);
const showScenarioModal = ref(false);
const simCourtCount = ref(4);
const simDuration = ref(15);
const simResult = ref(null);
const selectedScenario = ref('group_per_court');

const editingMatch = ref(null);
const editScoreA = ref(0);
const editScoreB = ref(0);
const editNote = ref('');
const announceModal = ref(null);
const pickMatchModalCourtNo = ref(null);

const draggingMatch = ref(null);
const dragOverCourtNo = ref(null);
let pollTimer = null;

const goBack = () => {
  if (route.params.id) router.push({ name: 'tournament-detail', params: { id: route.params.id } });
  else router.back();
};

const notify = (text, type = 'success') => {
  toast.value = { text, type };
  setTimeout(() => {
    if (toast.value?.text === text) toast.value = null;
  }, 3500);
};

const selectedScenarioLabel = computed(() => {
  const found = simResult.value?.scenarios?.find((s) => s.scenario === selectedScenario.value);
  return found?.label || selectedScenario.value;
});

const primaryTournamentId = computed(() => {
  if (route.params.id) return Number(route.params.id);
  return board.value?.categories?.[0]?.tournament_id || null;
});

const maxSimFinishMinutes = computed(() => {
  const list = simResult.value?.scenarios || [];
  if (!list.length) return 60;
  return Math.max(1, ...list.map((s) => Number(s.finish_minutes || 0)));
});

const timelineBarColor = (idx) => {
  const palette = ['bg-[#1D4ED8]', 'bg-[#EA580C]', 'bg-[#7C3AED]', 'bg-[#059669]', 'bg-[#D72D36]'];
  return palette[idx % palette.length];
};

const timelineSegmentStyle = (seg, totalMin) => {
  const left = Math.min(100, (Number(seg.start || 0) / totalMin) * 100);
  const width = Math.max(2, ((Number(seg.end || 0) - Number(seg.start || 0)) / totalMin) * 100);
  return { left: `${left}%`, width: `${Math.min(100 - left, width)}%` };
};

const editValidation = computed(() => {
  if (!editingMatch.value) return { valid: false, error: '' };
  const a = Number(editScoreA.value || 0);
  const b = Number(editScoreB.value || 0);
  const target = editingMatch.value.points_to_win || 11;
  const winBy = editingMatch.value.win_by || 2;
  if (a === b) return { valid: false, error: 'Hai đội không thể bằng điểm' };
  const hi = Math.max(a, b);
  const lo = Math.min(a, b);
  if (hi < target) return { valid: false, error: `Chưa đủ ${target} điểm` };
  if (hi - lo < winBy) return { valid: false, error: `Chưa cách ${winBy} điểm` };
  if (winBy >= 2 && hi > target && hi - lo !== winBy) return { valid: false, error: `Quá ${target} thì thắng đúng cách ${winBy}` };
  const winner = a > b ? editingMatch.value.team_a : editingMatch.value.team_b;
  const loser = a > b ? editingMatch.value.team_b : editingMatch.value.team_a;
  return { valid: true, text: `${winner} thắng ${loser} ${hi}-${lo}` };
});

const getTournamentIdsFromRoute = () => {
  if (route.params.id) return [Number(route.params.id)];
  if (route.query.tournament_ids) {
    return String(route.query.tournament_ids).split(',').map((v) => Number(v.trim())).filter(Boolean);
  }
  return [];
};

const refreshBoard = async () => {
  if (!sessionId.value) return;
  try {
    board.value = await getDispatchBoard(sessionId.value, selectedCategoryId.value);
  } catch (e) {
    // ignore transient poll errors
  }
};

const runSimulation = async () => {
  if (!sessionId.value) return;
  simResult.value = await simulateDispatchScenario(sessionId.value, {
    court_count: simCourtCount.value,
    match_duration_minutes: simDuration.value,
  });
  selectedScenario.value = simResult.value.recommended_scenario;
};

const initSession = async () => {
  loading.value = true;
  errorMsg.value = '';
  try {
    if (route.query.session_id) {
      sessionId.value = Number(route.query.session_id);
    } else {
      const tIds = getTournamentIdsFromRoute();
      if (!tIds.length) {
        errorMsg.value = 'Thiếu tournament_id. Hãy mở từ trang chi tiết giải đấu.';
        return;
      }
      const cacheKey = `dispatch_session_${tIds.join('_')}`;
      const cached = sessionStorage.getItem(cacheKey);
      if (cached) {
        sessionId.value = Number(cached);
      } else {
        const created = await createDispatchSession(tIds);
        sessionId.value = created.id;
        sessionStorage.setItem(cacheKey, String(created.id));
      }
    }

    await refreshBoard();
    simCourtCount.value = board.value.session.court_count;
    simDuration.value = board.value.session.match_duration_minutes;

    if (!board.value.session.is_started) {
      showScenarioModal.value = true;
      await runSimulation();
    }
  } catch (e) {
    errorMsg.value = e?.response?.data?.message || e.message || 'Lỗi tải dữ liệu';
  } finally {
    loading.value = false;
  }
};

const openScenarioModal = async () => {
  showScenarioModal.value = true;
  simCourtCount.value = board.value.session.court_count;
  simDuration.value = board.value.session.match_duration_minutes;
  await runSimulation();
};

const changeSimCourt = async (delta) => {
  const next = Math.max(1, Math.min(99, Number(simCourtCount.value || 1) + delta));
  if (next === simCourtCount.value) return;
  simCourtCount.value = next;
  await runSimulation();
};

const setSimCourt = async (count) => {
  simCourtCount.value = Math.max(1, Math.min(99, count));
  await runSimulation();
};

const onManualCourtInput = async () => {
  simCourtCount.value = Math.max(1, Math.min(99, Number(simCourtCount.value || 1)));
  await runSimulation();
};

const changeSimDuration = async (dur) => {
  simDuration.value = Math.max(5, Math.min(60, dur));
  await runSimulation();
};

const onManualDurationInput = async () => {
  simDuration.value = Math.max(5, Math.min(60, Number(simDuration.value || 15)));
  await runSimulation();
};

const handleApplyScenario = async () => {
  busy.value = true;
  try {
    board.value = await applyDispatchScenario(sessionId.value, {
      scenario: selectedScenario.value,
      court_count: simCourtCount.value,
      match_duration_minutes: simDuration.value,
    });
    showScenarioModal.value = false;
    notify('Đã áp dụng kịch bản điều phối');
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể áp dụng kịch bản', 'error');
  } finally {
    busy.value = false;
  }
};

const selectCategory = async (tId) => {
  selectedCategoryId.value = tId;
  await refreshBoard();
};

const handleCallNext = async (courtNo) => {
  busy.value = true;
  try {
    const res = await callNextMatchOnCourt(sessionId.value, courtNo);
    notify(`Đã gọi ${res.code} lên Sân ${courtNo}`);
    await refreshBoard();
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể gọi trận', 'error');
  } finally {
    busy.value = false;
  }
};

const handleAnnounce = async (court) => {
  const next = court.next_ready_match;
  if (!next) return;
  try {
    const res = await announceCourtMatch(sessionId.value, court.court_no);
    announceModal.value = {
      court_no: court.court_no,
      code: next.code,
      category_name: next.category_name,
      team_a: next.team_a,
      team_b: next.team_b,
      speech_text: res.speech_text,
    };
    await refreshBoard();
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể lấy thông tin gọi đội', 'error');
  }
};

const copyAnnounceText = () => {
  if (!announceModal.value?.speech_text) return;
  navigator.clipboard?.writeText(announceModal.value.speech_text);
  notify('Đã sao chép câu đọc gọi đội');
};

// Drag & drop chuyển sân trực tiếp
const onDragStartMatch = (evt, match) => {
  draggingMatch.value = match;
  evt.dataTransfer.effectAllowed = 'move';
  evt.dataTransfer.setData('text/plain', String(match.match_id));
};

const onDragEndMatch = () => {
  draggingMatch.value = null;
  dragOverCourtNo.value = null;
};

const availableReadyMatchesForCourt = (targetCourtNo) => {
  if (!board.value?.courts) return [];
  const list = [];
  for (const c of board.value.courts) {
    if (c.court_no === targetCourtNo) continue;
    for (const m of c.queue || []) {
      if (m.ready) {
        list.push({ ...m, court_no: c.court_no });
      }
    }
  }
  return list;
};

const handlePullAndCallMatch = async (match, destCourtNo, callImmediately = true) => {
  busy.value = true;
  try {
    await transferDispatchMatchCourt(sessionId.value, match.match_id, destCourtNo);
    if (callImmediately) {
      const res = await callNextMatchOnCourt(sessionId.value, destCourtNo);
      notify(`Đã chuyển & gọi ${res.code} lên Sân ${destCourtNo}`);
    } else {
      notify(`Đã chuyển ${match.code} sang đầu hàng Sân ${destCourtNo}`);
    }
    pickMatchModalCourtNo.value = null;
    await refreshBoard();
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể đưa trận lên sân', 'error');
  } finally {
    busy.value = false;
  }
};

const onDropMatchToCourt = async (destCourtNo) => {
  const m = draggingMatch.value;
  dragOverCourtNo.value = null;
  draggingMatch.value = null;
  if (!m || m.court_no === destCourtNo) return;
  busy.value = true;
  try {
    await transferDispatchMatchCourt(sessionId.value, m.match_id, destCourtNo);
    await refreshBoard();
    notify(`Đã chuyển ${m.code} sang đầu hàng Sân ${destCourtNo}`);
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể chuyển sân', 'error');
  } finally {
    busy.value = false;
  }
};

const handleMoveUp = async (matchId) => {
  busy.value = true;
  try {
    await moveDispatchMatchUp(sessionId.value, matchId);
    await refreshBoard();
    notify('Đã đưa trận lên đánh trước');
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể đưa lên trước', 'error');
  } finally {
    busy.value = false;
  }
};

const handleResume = async (matchId) => {
  busy.value = true;
  try {
    await resumeDispatchMatch(sessionId.value, matchId);
    await refreshBoard();
    notify('Trận đấu đã tiếp tục');
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể đánh tiếp', 'error');
  } finally {
    busy.value = false;
  }
};

const openScoreModal = (match, courtNo) => {
  editingMatch.value = { ...match, court_no: courtNo };
  editScoreA.value = match.score_a ?? 0;
  editScoreB.value = match.score_b ?? 0;
  editNote.value = match.note || '';
};

const handleBtcConfirmDirect = async () => {
  if (!editingMatch.value) return;
  busy.value = true;
  try {
    await confirmDispatchMatch(sessionId.value, editingMatch.value.match_id, {
      score_a: editScoreA.value,
      score_b: editScoreB.value,
      note: editNote.value || null,
    });
    editingMatch.value = null;
    await refreshBoard();
    notify('BTC đã chốt kết quả trận đấu');
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể chốt kết quả', 'error');
  } finally {
    busy.value = false;
  }
};

const handleConfirmOne = async (matchId) => {
  busy.value = true;
  try {
    await confirmDispatchMatch(sessionId.value, matchId);
    await refreshBoard();
    notify('Đã chốt kết quả trận đấu');
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể chốt', 'error');
  } finally {
    busy.value = false;
  }
};

const handleConfirmAll = async () => {
  busy.value = true;
  try {
    const res = await confirmAllDispatchPending(sessionId.value);
    await refreshBoard();
    notify(`Đã chốt ${res.confirmed_count} trận chờ chốt`);
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể chốt tất cả', 'error');
  } finally {
    busy.value = false;
  }
};

const handleAddTv = async () => {
  try {
    await addDispatchTvScreen(sessionId.value);
    await refreshBoard();
    notify('Đã thêm màn hình TV');
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể thêm TV', 'error');
  }
};

const handleUpdateTv = async (tv, displayMode) => {
  try {
    await updateDispatchTvScreen(tv.id, { display_mode: displayMode });
    await refreshBoard();
    notify(`Đã đổi nội dung Màn ${tv.screen_no}`);
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể cập nhật TV', 'error');
  }
};

const handleDeleteTv = async (screenId) => {
  try {
    await deleteDispatchTvScreen(screenId);
    await refreshBoard();
    notify('Đã bỏ màn hình TV');
  } catch (e) {
    notify(e?.response?.data?.message || 'Không thể xóa màn TV', 'error');
  }
};

const copyTvLink = (slug) => {
  const url = `${window.location.origin}/tv/${slug}`;
  navigator.clipboard?.writeText(url);
  notify(`Đã sao chép: ${url}`);
};

const onKeyDown = (e) => {
  if (e.key === 'Escape') {
    if (pickMatchModalCourtNo.value !== null) pickMatchModalCourtNo.value = null;
    else if (announceModal.value) announceModal.value = null;
    else if (editingMatch.value) editingMatch.value = null;
    else if (showTvDrawer.value) showTvDrawer.value = false;
    else if (showScenarioModal.value && board.value?.session?.is_started) showScenarioModal.value = false;
  }
};

onMounted(async () => {
  window.addEventListener('keydown', onKeyDown);
  await initSession();
  pollTimer = setInterval(refreshBoard, 4000);
});

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeyDown);
  if (pollTimer) clearInterval(pollTimer);
});
</script>

<style scoped>
/* Modal fade + pop scale mượt */
.modal-enter-active,
.modal-leave-active {
  transition: opacity 0.2s ease;
}
.modal-enter-active .modal-panel,
.modal-leave-active .modal-panel {
  transition: transform 0.24s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.2s ease;
}
.modal-enter-from,
.modal-leave-to {
  opacity: 0;
}
.modal-enter-from .modal-panel,
.modal-leave-to .modal-panel {
  opacity: 0;
  transform: translateY(10px) scale(0.96);
}

/* Slide-over Drawer mượt từ cạnh phải */
.drawer-enter-active,
.drawer-leave-active {
  transition: opacity 0.24s ease;
}
.drawer-enter-active .drawer-panel,
.drawer-leave-active .drawer-panel {
  transition: transform 0.28s cubic-bezier(0.16, 1, 0.3, 1);
}
.drawer-enter-from,
.drawer-leave-to {
  opacity: 0;
}
.drawer-enter-from .drawer-panel,
.drawer-leave-to .drawer-panel {
  transform: translateX(100%);
}

/* Floating Toast mượt từ dưới lên */
.toast-enter-active,
.toast-leave-active {
  transition: all 0.22s cubic-bezier(0.16, 1, 0.3, 1);
}
.toast-enter-from,
.toast-leave-to {
  opacity: 0;
  transform: translateY(12px) scale(0.96);
}
</style>

<template>
  <div v-if="isOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" @click.self="emit('close')">
    <div class="bg-white rounded-xl shadow-2xl w-full max-w-3xl max-h-[90vh] flex flex-col overflow-hidden">
      <!-- Header -->
      <div class="flex items-center justify-between px-5 py-4 border-b border-gray-100">
        <div>
          <h3 class="text-lg font-bold text-gray-900">Sổ tiền & Hoàn tiền</h3>
          <p class="text-xs text-gray-500 mt-0.5">
            Mức thu hiện tại: <span class="font-semibold text-gray-800">{{ formatMoney(summary.fee_per_person) }}</span>
            <span v-if="summary.auto_split_fee" class="ml-1 text-blue-600">(Chia tự động)</span>
          </p>
        </div>
        <div class="flex items-center gap-2">
          <button
            @click="handleShareToChat"
            :disabled="submitting"
            class="px-3 py-1.5 text-xs font-semibold rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200 transition"
          >
            Gửi vào Chat
          </button>
          <button @click="emit('close')" class="p-1.5 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-100">
            ✕
          </button>
        </div>
      </div>

      <!-- Summary cards -->
      <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 px-5 py-3 bg-gray-50 border-b border-gray-100">
        <div class="bg-white rounded-lg p-3 border border-gray-100">
          <p class="text-[11px] text-gray-500 uppercase font-medium">Tổng đang giữ</p>
          <p class="text-base font-bold text-emerald-700 mt-0.5">{{ formatMoney(summary.total_held) }}</p>
          <p class="text-[11px] text-gray-500 mt-0.5">TM: {{ formatMoney(summary.cash_total) }} • CK: {{ formatMoney(summary.transfer_total) }}</p>
        </div>
        <div class="bg-white rounded-lg p-3 border border-gray-100">
          <p class="text-[11px] text-gray-500 uppercase font-medium">Còn thiếu</p>
          <p class="text-base font-bold text-red-600 mt-0.5">{{ formatMoney(summary.missing_total) }}</p>
          <p class="text-[11px] text-gray-500 mt-0.5">{{ summary.missing_count || 0 }} người chưa xong</p>
        </div>
        <div class="bg-white rounded-lg p-3 border border-gray-100">
          <p class="text-[11px] text-gray-500 uppercase font-medium">Chờ duyệt CK</p>
          <p class="text-base font-bold text-amber-600 mt-0.5">{{ pendingReview.length }}</p>
          <button
            v-if="pendingReview.length > 0"
            @click="handleApproveAll"
            :disabled="submitting"
            class="text-[11px] text-blue-600 font-semibold hover:underline mt-0.5"
          >
            Duyệt tất cả
          </button>
        </div>
        <div class="bg-white rounded-lg p-3 border border-gray-100">
          <p class="text-[11px] text-gray-500 uppercase font-medium">Cần hoàn</p>
          <p class="text-base font-bold text-purple-700 mt-0.5">{{ formatMoney(summary.pending_refund_total) }}</p>
          <p class="text-[11px] text-gray-500 mt-0.5">{{ pendingRefundCount }} khoản chờ xử lý</p>
        </div>
      </div>

      <!-- Auto-split suggestion banner -->
      <div
        v-if="summary.split_suggestion"
        class="mx-5 mt-3 p-3 rounded-lg bg-blue-50 border border-blue-200 flex items-center justify-between gap-3"
      >
        <p class="text-xs text-blue-900">
          Số người đã thay đổi ({{ summary.split_suggestion.participant_count }} người). Mức chia mới đề xuất:
          <strong>{{ formatMoney(summary.split_suggestion.suggested_per_person) }}</strong> (hiện tại {{ formatMoney(summary.split_suggestion.current_per_person) }}).
        </p>
        <button
          @click="handleReprice"
          :disabled="submitting"
          class="px-3 py-1.5 text-xs font-semibold rounded-lg bg-blue-600 text-white hover:bg-blue-700 shrink-0"
        >
          Chia lại tiền
        </button>
      </div>

      <!-- Sub-tabs -->
      <div class="flex items-center gap-2 px-5 pt-3 border-b border-gray-100 overflow-x-auto">
        <button
          v-for="t in subTabs"
          :key="t.key"
          @click="activeSubTab = t.key"
          class="px-3 py-2 text-xs font-semibold border-b-2 transition whitespace-nowrap"
          :class="activeSubTab === t.key ? 'border-red-600 text-red-600' : 'border-transparent text-gray-600 hover:text-gray-900'"
        >
          {{ t.label }} ({{ t.count }})
        </button>
      </div>

      <!-- Content -->
      <div class="flex-1 overflow-y-auto p-5 space-y-3">
        <div v-if="loading" class="text-center py-10 text-sm text-gray-400">Đang tải sổ tiền...</div>

        <!-- Tab 1: Chưa trả -->
        <template v-else-if="activeSubTab === 'unpaid'">
          <div v-if="unpaid.length > 0" class="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-gray-100">
            <label class="flex items-center gap-2 text-xs text-gray-700 cursor-pointer">
              <input type="checkbox" :checked="allUnpaidSelected" @change="toggleAllUnpaid" class="rounded text-red-600" />
              Chọn tất cả ({{ selectedUnpaidIds.length }}/{{ unpaid.length }})
            </label>
            <div v-if="selectedUnpaidIds.length > 0" class="flex flex-wrap items-center gap-2">
              <button @click="handleRecordPayment('cash')" :disabled="submitting" class="px-2.5 py-1.5 text-xs font-semibold rounded bg-emerald-600 text-white hover:bg-emerald-700">
                Thu tiền mặt ({{ selectedUnpaidIds.length }})
              </button>
              <button @click="handleRecordPayment('transfer')" :disabled="submitting" class="px-2.5 py-1.5 text-xs font-semibold rounded bg-blue-600 text-white hover:bg-blue-700">
                Đã CK ({{ selectedUnpaidIds.length }})
              </button>
              <button @click="handleExempt" :disabled="submitting" class="px-2.5 py-1.5 text-xs font-semibold rounded bg-gray-200 text-gray-800 hover:bg-gray-300">
                Miễn phí
              </button>
              <button @click="handleRemind" :disabled="submitting" class="px-2.5 py-1.5 text-xs font-semibold rounded bg-amber-500 text-white hover:bg-amber-600">
                Nhắc tiền
              </button>
            </div>
          </div>

          <div v-if="unpaid.length === 0" class="text-center py-8 text-sm text-gray-500">Không còn ai chưa đóng tiền 🎉</div>

          <div v-for="item in unpaid" :key="item.participant_id" class="flex items-center justify-between gap-3 p-3 rounded-lg border border-gray-100 hover:bg-gray-50">
            <div class="flex items-center gap-3 min-w-0">
              <input type="checkbox" :value="item.participant_id" v-model="selectedUnpaidIds" class="rounded text-red-600" />
              <div class="min-w-0">
                <p class="text-sm font-semibold text-gray-900 truncate">
                  {{ item.name }}
                  <span v-if="item.is_guest" class="ml-1 px-1.5 py-0.5 text-[10px] rounded bg-purple-100 text-purple-700">Khách</span>
                </p>
                <p class="text-xs text-gray-500">Cần thu: {{ formatMoney(item.amount_due) }}</p>
              </div>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
              <button @click="quickRecord(item.participant_id, 'cash')" :disabled="submitting" class="px-2.5 py-1 text-xs font-medium rounded bg-emerald-50 text-emerald-700 hover:bg-emerald-100">
                Tiền mặt
              </button>
              <button @click="quickRecord(item.participant_id, 'transfer')" :disabled="submitting" class="px-2.5 py-1 text-xs font-medium rounded bg-blue-50 text-blue-700 hover:bg-blue-100">
                CK
              </button>
              <button @click="quickRemind(item.participant_id)" :disabled="submitting" class="px-2.5 py-1 text-xs font-medium rounded bg-amber-50 text-amber-700 hover:bg-amber-100">
                Nhắc
              </button>
            </div>
          </div>
        </template>

        <!-- Tab 2: Chờ duyệt chuyển khoản -->
        <template v-else-if="activeSubTab === 'pending_review'">
          <div v-if="pendingReview.length === 0" class="text-center py-8 text-sm text-gray-500">Không có ảnh chuyển khoản chờ duyệt.</div>

          <div v-for="item in pendingReview" :key="item.participant_id" class="flex items-center justify-between gap-3 p-3 rounded-lg border border-amber-100 bg-amber-50/30">
            <div class="min-w-0">
              <p class="text-sm font-semibold text-gray-900 truncate">{{ item.name }}</p>
              <p class="text-xs text-gray-600">Số tiền: {{ formatMoney(item.amount_due) }}</p>
              <a v-if="item.receipt_image" :href="item.receipt_image" target="_blank" class="text-xs text-blue-600 hover:underline mt-0.5 inline-block">
                Xem ảnh chuyển khoản ↗
              </a>
            </div>
            <div class="flex items-center gap-2 shrink-0">
              <button
                @click="handleApproveTransfer(item.payment_id)"
                :disabled="submitting"
                class="px-3 py-1.5 text-xs font-semibold rounded-lg bg-emerald-600 text-white hover:bg-emerald-700"
              >
                Duyệt
              </button>
              <button
                @click="handleRejectTransfer(item.payment_id)"
                :disabled="submitting"
                class="px-3 py-1.5 text-xs font-semibold rounded-lg bg-red-50 text-red-600 hover:bg-red-100 border border-red-200"
              >
                Từ chối
              </button>
            </div>
          </div>
        </template>

        <!-- Tab 3: Đã trả -->
        <template v-else-if="activeSubTab === 'paid'">
          <div v-if="paid.length === 0" class="text-center py-8 text-sm text-gray-500">Chưa có ai hoàn tất thanh toán.</div>

          <div v-for="item in paid" :key="item.participant_id" class="flex items-center justify-between gap-3 p-3 rounded-lg border border-gray-100">
            <div class="min-w-0">
              <p class="text-sm font-semibold text-gray-900 truncate">
                {{ item.name }}
                <span class="ml-1.5 px-1.5 py-0.5 text-[10px] font-medium rounded" :class="methodBadgeClass(item.payment_method)">
                  {{ methodLabel(item.payment_method) }}
                </span>
              </p>
              <p class="text-xs text-gray-500">
                Đã thu: {{ formatMoney(item.amount_paid) }}
                <span v-if="item.paid_by_name" class="text-blue-600"> • {{ item.paid_by_name }} trả hộ</span>
                <span v-if="item.balance_diff > 0" class="text-emerald-600 font-medium"> • Dư {{ formatMoney(item.balance_diff) }}</span>
                <span v-else-if="item.balance_diff < 0 && item.payment_method !== 'exempt'" class="text-red-600 font-medium"> • Thiếu {{ formatMoney(Math.abs(item.balance_diff)) }}</span>
              </p>
            </div>
            <button
              v-if="item.payment_id"
              @click="handleRevert(item.payment_id)"
              :disabled="submitting"
              class="px-2.5 py-1 text-xs font-medium rounded text-gray-600 hover:bg-gray-100 border border-gray-200 shrink-0"
            >
              Bỏ ghi nhận
            </button>
          </div>
        </template>

        <!-- Tab 4: Khoản hoàn -->
        <template v-else-if="activeSubTab === 'refunds'">
          <div v-if="refunds.length === 0" class="text-center py-8 text-sm text-gray-500">Chưa có khoản hoàn nào.</div>

          <div v-for="refItem in refunds" :key="refItem.id" class="flex items-center justify-between gap-3 p-3 rounded-lg border border-gray-100">
            <div class="min-w-0">
              <p class="text-sm font-semibold text-gray-900 truncate">
                {{ refItem.participant_name }}
                <span class="ml-1.5 px-1.5 py-0.5 text-[10px] font-medium rounded" :class="refundStatusClass(refItem.status)">
                  {{ refundStatusLabel(refItem.status) }}
                </span>
              </p>
              <p class="text-xs text-gray-500">
                Số tiền: <strong class="text-gray-800">{{ formatMoney(refItem.amount) }}</strong> • Lý do: {{ refundReasonLabel(refItem.reason) }}
              </p>
              <p v-if="refItem.note" class="text-xs text-gray-400 mt-0.5">Ghi chú: {{ refItem.note }}</p>
            </div>
            <div v-if="refItem.status === 'pending'" class="flex items-center gap-2 shrink-0">
              <button
                @click="handleResolveRefund(refItem.id, 'refunded')"
                :disabled="submitting"
                class="px-3 py-1.5 text-xs font-semibold rounded-lg bg-emerald-600 text-white hover:bg-emerald-700"
              >
                Đã hoàn
              </button>
              <button
                @click="handleResolveRefund(refItem.id, 'kept')"
                :disabled="submitting"
                class="px-3 py-1.5 text-xs font-semibold rounded-lg bg-gray-200 text-gray-800 hover:bg-gray-300"
              >
                Giữ lại
              </button>
            </div>
          </div>
        </template>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { toast } from 'vue3-toastify';
import {
  getLedgerV2,
  recordPaymentV2,
  exemptPaymentV2,
  revertPaymentV2,
  approveTransferV2,
  rejectTransferV2,
  approveAllTransfersV2,
  repriceSplitV2,
  remindPaymentsV2,
  shareLedgerToChatV2,
  resolveRefundV2,
} from '@/service/miniTournamentV2.js';

const props = defineProps({
  isOpen: { type: Boolean, default: false },
  miniTournamentId: { type: [Number, String], required: true },
});

const emit = defineEmits(['close', 'updated']);

const loading = ref(false);
const submitting = ref(false);
const activeSubTab = ref('unpaid');
const summary = ref({});
const unpaid = ref([]);
const pendingReview = ref([]);
const paid = ref([]);
const refunds = ref([]);
const selectedUnpaidIds = ref([]);

const pendingRefundCount = computed(() => refunds.value.filter((r) => r.status === 'pending').length);

const subTabs = computed(() => [
  { key: 'unpaid', label: 'Chưa trả', count: unpaid.value.length },
  { key: 'pending_review', label: 'Chờ duyệt CK', count: pendingReview.value.length },
  { key: 'paid', label: 'Đã trả', count: paid.value.length },
  { key: 'refunds', label: 'Khoản hoàn', count: refunds.value.length },
]);

const allUnpaidSelected = computed(
  () => unpaid.value.length > 0 && selectedUnpaidIds.value.length === unpaid.value.length
);

const toggleAllUnpaid = () => {
  if (allUnpaidSelected.value) {
    selectedUnpaidIds.value = [];
  } else {
    selectedUnpaidIds.value = unpaid.value.map((u) => u.participant_id);
  }
};

const formatMoney = (val) => `${Number(val || 0).toLocaleString('vi-VN')}đ`;

const methodLabel = (m) => ({ cash: 'Tiền mặt', transfer: 'Chuyển khoản', exempt: 'Miễn phí' }[m] || 'Đã thu');
const methodBadgeClass = (m) =>
  ({
    cash: 'bg-emerald-100 text-emerald-700',
    transfer: 'bg-blue-100 text-blue-700',
    exempt: 'bg-gray-100 text-gray-700',
  }[m] || 'bg-gray-100 text-gray-700');

const refundStatusLabel = (s) => ({ pending: 'Cần hoàn', refunded: 'Đã hoàn', kept: 'Giữ lại' }[s] || s);
const refundStatusClass = (s) =>
  ({
    pending: 'bg-purple-100 text-purple-700',
    refunded: 'bg-emerald-100 text-emerald-700',
    kept: 'bg-gray-100 text-gray-600',
  }[s] || 'bg-gray-100 text-gray-600');

const refundReasonLabel = (r) =>
  ({
    removed_by_host: 'Chủ kèo xoá',
    player_left: 'Người chơi rời kèo',
    event_cancelled: 'Huỷ kèo',
    overpayment: 'Đóng dư',
  }[r] || r);

const fetchLedger = async () => {
  loading.value = true;
  try {
    const data = await getLedgerV2(props.miniTournamentId);
    summary.value = data.summary || {};
    unpaid.value = data.unpaid || [];
    pendingReview.value = data.pending_review || [];
    paid.value = data.paid || [];
    refunds.value = data.refunds || [];
    selectedUnpaidIds.value = [];
  } catch (err) {
    toast.error(err?.response?.data?.message || 'Không tải được sổ tiền');
  } finally {
    loading.value = false;
  }
};

watch(
  () => props.isOpen,
  (open) => {
    if (open) fetchLedger();
  },
  { immediate: true }
);

const runAction = async (fn, successMsg) => {
  submitting.value = true;
  try {
    const res = await fn();
    if (successMsg) toast.success(successMsg);
    await fetchLedger();
    emit('updated', res);
    return res;
  } catch (err) {
    toast.error(err?.response?.data?.message || 'Thao tác thất bại');
  } finally {
    submitting.value = false;
  }
};

const handleRecordPayment = (method) =>
  runAction(
    () => recordPaymentV2(props.miniTournamentId, { participant_ids: selectedUnpaidIds.value, payment_method: method }),
    'Đã ghi nhận thanh toán'
  );

const quickRecord = (pid, method) =>
  runAction(
    () => recordPaymentV2(props.miniTournamentId, { participant_ids: [pid], payment_method: method }),
    'Đã ghi nhận thanh toán'
  );

const handleExempt = () =>
  runAction(() => exemptPaymentV2(props.miniTournamentId, selectedUnpaidIds.value), 'Đã đánh dấu miễn phí');

const handleRevert = (paymentId) =>
  runAction(() => revertPaymentV2(props.miniTournamentId, paymentId), 'Đã bỏ ghi nhận thanh toán');

const handleApproveTransfer = (paymentId) =>
  runAction(() => approveTransferV2(props.miniTournamentId, paymentId), 'Đã duyệt chuyển khoản');

const handleRejectTransfer = (paymentId) => {
  const note = window.prompt('Lý do từ chối ảnh chuyển khoản (có thể để trống):', '');
  if (note === null) return;
  runAction(() => rejectTransferV2(props.miniTournamentId, paymentId, note || null), 'Đã từ chối chuyển khoản');
};

const handleApproveAll = () =>
  runAction(() => approveAllTransfersV2(props.miniTournamentId), 'Đã duyệt toàn bộ chuyển khoản');

const handleReprice = () =>
  runAction(() => repriceSplitV2(props.miniTournamentId), 'Đã cập nhật mức chia tiền mới');

const handleRemind = async () => {
  const res = await runAction(() => remindPaymentsV2(props.miniTournamentId, selectedUnpaidIds.value));
  if (res?.data) {
    const skipped = res.data.cooldown_skipped || [];
    const reminded = res.data.reminded || [];
    if (reminded.length > 0) toast.success(`Đã nhắc ${reminded.length} người`);
    if (skipped.length > 0) toast.info(skipped.map((s) => `${s.name}: ${s.message}`).join(' • '));
  }
};

const quickRemind = async (pid) => {
  const res = await runAction(() => remindPaymentsV2(props.miniTournamentId, [pid]));
  if (res?.data) {
    const skipped = res.data.cooldown_skipped || [];
    if (skipped.length > 0) toast.info(skipped[0].message);
    else toast.success('Đã gửi nhắc thanh toán');
  }
};

const handleShareToChat = () =>
  runAction(() => shareLedgerToChatV2(props.miniTournamentId), 'Đã gửi tóm tắt sổ tiền vào Chat');

const handleResolveRefund = (refundId, action) =>
  runAction(
    () => resolveRefundV2(props.miniTournamentId, refundId, action),
    action === 'refunded' ? 'Đã đánh dấu đã hoàn tiền' : 'Đã đánh dấu giữ lại'
  );
</script>

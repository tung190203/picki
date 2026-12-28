<template>
  <div v-if="isOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" @click.self="emit('close')">
    <div class="bg-white rounded-xl shadow-2xl w-full max-w-md overflow-hidden">
      <div class="flex items-center justify-between px-5 py-4 border-b border-gray-100">
        <h3 class="text-base font-bold text-gray-900">Huỷ kèo đấu</h3>
        <button @click="emit('close')" class="p-1.5 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-100">✕</button>
      </div>

      <div class="p-5 space-y-4">
        <p class="text-xs text-gray-600">
          Kèo chỉ huỷ được khi chưa có trận nào xác nhận điểm. Nếu đã có người đóng tiền, hệ thống sẽ <strong>tự động tạo Khoản hoàn</strong> trong sổ tiền.
        </p>

        <div v-if="hasSeries" class="space-y-2">
          <p class="text-xs font-semibold text-gray-800">Chọn phạm vi huỷ:</p>
          <label class="flex items-start gap-2.5 p-2.5 rounded-lg border cursor-pointer" :class="scope === 'this_occurrence' ? 'border-red-500 bg-red-50/40' : 'border-gray-200'">
            <input type="radio" value="this_occurrence" v-model="scope" class="mt-0.5 text-red-600" />
            <div>
              <p class="text-sm font-semibold text-gray-900">Chỉ buổi này</p>
              <p class="text-xs text-gray-500">Các buổi khác trong chuỗi giữ nguyên</p>
            </div>
          </label>
          <label class="flex items-start gap-2.5 p-2.5 rounded-lg border cursor-pointer" :class="scope === 'this_and_following' ? 'border-red-500 bg-red-50/40' : 'border-gray-200'">
            <input type="radio" value="this_and_following" v-model="scope" class="mt-0.5 text-red-600" />
            <div>
              <p class="text-sm font-semibold text-gray-900">Buổi này và các buổi sau</p>
              <p class="text-xs text-gray-500">Các buổi đã diễn ra trước đó giữ nguyên</p>
            </div>
          </label>
          <label class="flex items-start gap-2.5 p-2.5 rounded-lg border cursor-pointer" :class="scope === 'entire_series' ? 'border-red-500 bg-red-50/40' : 'border-gray-200'">
            <input type="radio" value="entire_series" v-model="scope" class="mt-0.5 text-red-600" />
            <div>
              <p class="text-sm font-semibold text-gray-900">Cả chuỗi kèo</p>
              <p class="text-xs text-gray-500">Bỏ qua các buổi đã có trận xác nhận điểm</p>
            </div>
          </label>
        </div>

        <input
          v-model="reason"
          type="text"
          placeholder="Lý do huỷ kèo (tuỳ chọn)..."
          class="w-full rounded-lg border border-gray-200 px-3 py-2 text-xs focus:border-red-500 focus:ring-red-500"
        />
      </div>

      <div class="px-5 py-3.5 border-t border-gray-100 flex items-center justify-end gap-2 bg-gray-50">
        <button @click="emit('close')" class="px-4 py-2 text-xs font-semibold rounded-lg bg-gray-200 text-gray-800 hover:bg-gray-300">
          Quay lại
        </button>
        <button
          @click="handleCancel"
          :disabled="submitting"
          class="px-4 py-2 text-xs font-semibold rounded-lg bg-red-600 text-white hover:bg-red-700 disabled:opacity-50"
        >
          {{ submitting ? 'Đang huỷ...' : 'Xác nhận huỷ kèo' }}
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref } from 'vue';
import { toast } from 'vue3-toastify';
import { cancelMiniV2 } from '@/service/miniTournamentV2.js';

const props = defineProps({
  isOpen: { type: Boolean, default: false },
  miniTournamentId: { type: [Number, String], required: true },
  hasSeries: { type: Boolean, default: false },
});

const emit = defineEmits(['close', 'cancelled']);

const scope = ref('this_occurrence');
const reason = ref('');
const submitting = ref(false);

const handleCancel = async () => {
  submitting.value = true;
  try {
    const res = await cancelMiniV2(props.miniTournamentId, props.hasSeries ? scope.value : 'this_occurrence', reason.value || null);
    const d = res?.data || {};
    const msg = `Đã huỷ ${d.cancelled_count || 1} buổi` + (d.refunds_created ? ` • Tạo ${d.refunds_created} khoản hoàn` : '');
    toast.success(msg);
    if (d.skipped?.length) {
      toast.info(`Bỏ qua ${d.skipped.length} buổi đã có trận xác nhận điểm`);
    }
    emit('cancelled', d);
    emit('close');
  } catch (err) {
    toast.error(err?.response?.data?.message || 'Không thể huỷ kèo đấu');
  } finally {
    submitting.value = false;
  }
};
</script>

import axiosInstance from '@/utils/httpRequest.js';

const BASE = '/mini-tournaments';

const genIdempotencyKey = () => {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return `v2-${Date.now()}-${Math.random().toString(36).slice(2, 11)}`;
};

const idempConfig = (extra = {}) => ({
  ...extra,
  headers: {
    ...(extra.headers || {}),
    'Idempotency-Key': genIdempotencyKey(),
  },
});

// ========================
// NHÓM A — VÒNG ĐỜI, CHUỖI, TÁCH 4 PHẦN & AUDIT
// ========================
export const updateMiniInfoV2 = (id, payload) =>
  axiosInstance.patch(`${BASE}/${id}/info`, payload, idempConfig()).then((r) => r.data);

export const updateMiniFeeV2 = (id, payload) =>
  axiosInstance.patch(`${BASE}/${id}/fee`, payload, idempConfig()).then((r) => r.data);

export const updateMiniBrandingV2 = (id, payload) =>
  axiosInstance.patch(`${BASE}/${id}/branding`, payload, idempConfig()).then((r) => r.data);

export const publishMiniV2 = (id) =>
  axiosInstance.post(`${BASE}/${id}/publish`, {}, idempConfig()).then((r) => r.data);

export const unpublishMiniV2 = (id) =>
  axiosInstance.post(`${BASE}/${id}/unpublish`, {}, idempConfig()).then((r) => r.data);

export const closeMiniSessionV2 = (id) =>
  axiosInstance.post(`${BASE}/${id}/close`, {}, idempConfig()).then((r) => r.data);

export const reopenMiniSessionV2 = (id) =>
  axiosInstance.post(`${BASE}/${id}/reopen`, {}, idempConfig()).then((r) => r.data);

export const cancelMiniV2 = (id, scope = 'this_occurrence', reason = null) =>
  axiosInstance.post(`${BASE}/${id}/cancel`, { scope, reason }, idempConfig()).then((r) => r.data);

export const updateMiniSettingsV2 = (id, payload) =>
  axiosInstance.patch(`${BASE}/${id}/settings`, payload, idempConfig()).then((r) => r.data);

export const getMiniSeriesV2 = (id) =>
  axiosInstance.get(`${BASE}/${id}/series`).then((r) => r.data.data);

export const getMiniAuditLogsV2 = (id, page = 1) =>
  axiosInstance.get(`${BASE}/${id}/audit-logs`, { params: { page } }).then((r) => r.data.data);

// ========================
// NHÓM B — NGƯỜI CHƠI, MÀN 3A, DỰ BỊ, CÓ MẶT, KHÁCH & UNDO
// ========================
export const getCandidatesV2 = (id, payload = {}) =>
  axiosInstance.post(`/mini-participants/candidates/${id}`, payload).then((r) => r.data.data);

export const batchParticipantActionV2 = (id, action, participantIds) =>
  axiosInstance
    .post(`${BASE}/${id}/participants/batch-action`, { action, participant_ids: participantIds }, idempConfig())
    .then((r) => r.data);

export const admitParticipantV2 = (id, pid) =>
  axiosInstance.post(`${BASE}/${id}/participants/${pid}/admit`, {}, idempConfig()).then((r) => r.data);

export const updateAttendanceV2 = (id, pid, attendanceStatus) =>
  axiosInstance
    .patch(`${BASE}/${id}/participants/${pid}/attendance`, { attendance_status: attendanceStatus }, idempConfig())
    .then((r) => r.data);

export const updateEventProfileV2 = (id, pid, payload) =>
  axiosInstance.patch(`${BASE}/${id}/participants/${pid}/event-profile`, payload, idempConfig()).then((r) => r.data);

export const removeParticipantV2 = (id, pid) =>
  axiosInstance.delete(`${BASE}/${id}/participants/${pid}`, idempConfig()).then((r) => r.data);

export const undoParticipantActionV2 = (id, undoToken) =>
  axiosInstance.post(`${BASE}/${id}/participants/undo`, { undo_token: undoToken }, idempConfig()).then((r) => r.data);

export const leaveMiniV2 = (id) =>
  axiosInstance.post(`${BASE}/${id}/leave`, {}, idempConfig()).then((r) => r.data);

export const withdrawMiniV2 = (id) =>
  axiosInstance.post(`${BASE}/${id}/withdraw`, {}, idempConfig()).then((r) => r.data);

export const batchAddGuestsV2 = (id, guests, guestScope = 'event_only', guarantorUserId = null) =>
  axiosInstance
    .post(
      `${BASE}/${id}/guests/batch`,
      { guests, guest_scope: guestScope, guarantor_user_id: guarantorUserId },
      idempConfig()
    )
    .then((r) => r.data);

// ========================
// NHÓM C — SỔ TIỀN & KHOẢN HOÀN ĐỘC LẬP
// ========================
export const getLedgerV2 = (id) =>
  axiosInstance.get(`${BASE}/${id}/ledger`).then((r) => r.data.data);

export const recordPaymentV2 = (id, payload) =>
  axiosInstance.post(`${BASE}/${id}/ledger/record-payment`, payload, idempConfig()).then((r) => r.data);

export const exemptPaymentV2 = (id, participantIds, note = null) =>
  axiosInstance
    .post(`${BASE}/${id}/ledger/exempt`, { participant_ids: participantIds, note }, idempConfig())
    .then((r) => r.data);

export const revertPaymentV2 = (id, paymentId) =>
  axiosInstance.post(`${BASE}/${id}/ledger/revert-payment/${paymentId}`, {}, idempConfig()).then((r) => r.data);

export const approveTransferV2 = (id, paymentId) =>
  axiosInstance.post(`${BASE}/${id}/ledger/approve-transfer/${paymentId}`, {}, idempConfig()).then((r) => r.data);

export const rejectTransferV2 = (id, paymentId, adminNote = null) =>
  axiosInstance
    .post(`${BASE}/${id}/ledger/reject-transfer/${paymentId}`, { admin_note: adminNote }, idempConfig())
    .then((r) => r.data);

export const approveAllTransfersV2 = (id) =>
  axiosInstance.post(`${BASE}/${id}/ledger/approve-all-transfers`, {}, idempConfig()).then((r) => r.data);

export const repriceSplitV2 = (id) =>
  axiosInstance.post(`${BASE}/${id}/payments/reprice`, {}, idempConfig()).then((r) => r.data);

export const settleBalanceV2 = (id, paymentId, payload = {}) =>
  axiosInstance.post(`${BASE}/${id}/ledger/settle-balance/${paymentId}`, payload, idempConfig()).then((r) => r.data);

export const remindPaymentsV2 = (id, participantIds) =>
  axiosInstance
    .post(`${BASE}/${id}/ledger/remind`, { participant_ids: participantIds }, idempConfig())
    .then((r) => r.data);

export const shareLedgerToChatV2 = (id) =>
  axiosInstance.post(`${BASE}/${id}/payments/share-to-chat`, {}, idempConfig()).then((r) => r.data);

export const createRefundV2 = (id, payload) =>
  axiosInstance.post(`${BASE}/${id}/refunds`, payload, idempConfig()).then((r) => r.data);

export const resolveRefundV2 = (id, refundId, action, note = null) =>
  axiosInstance
    .post(`${BASE}/${id}/refunds/${refundId}/resolve`, { action, note }, idempConfig())
    .then((r) => r.data);

// ========================
// NHÓM D — MÀN 5 (XEM TRƯỚC LỊCH) & MÀN 7 (CHẤM ĐIỂM NHANH)
// ========================
export const previewScheduleV2 = (id, payload = {}) =>
  axiosInstance.post(`${BASE}/${id}/schedule/preview`, payload).then((r) => r.data.data);

export const saveMatchV2 = (id, payload) =>
  axiosInstance.post(`${BASE}/${id}/matches/save-v2`, payload, idempConfig()).then((r) => r.data);

export const scoreMatchV2 = (matchId, payload) =>
  axiosInstance.post(`/mini-matches/${matchId}/score`, payload, idempConfig()).then((r) => r.data);

export const disputeMatchScoreV2 = (matchId, note = null) =>
  axiosInstance.post(`/mini-matches/${matchId}/dispute`, { note }, idempConfig()).then((r) => r.data);

export const swapMatchPlayerV2 = (matchId, oldParticipantId, newParticipantId) =>
  axiosInstance
    .post(
      `/mini-matches/${matchId}/swap-player`,
      { old_participant_id: oldParticipantId, new_participant_id: newParticipantId },
      idempConfig()
    )
    .then((r) => r.data);

export const batchCancelMatchesV2 = (id, matchIds) =>
  axiosInstance
    .post(`${BASE}/${id}/matches/batch-cancel`, { match_ids: matchIds }, idempConfig())
    .then((r) => r.data);

export const undoMatchActionV2 = (id, undoToken) =>
  axiosInstance.post(`${BASE}/${id}/matches/undo`, { undo_token: undoToken }, idempConfig()).then((r) => r.data);

export const rescheduleRemainingV2 = (id, payload = {}) =>
  axiosInstance.post(`${BASE}/${id}/reschedule-remaining`, payload, idempConfig()).then((r) => r.data);

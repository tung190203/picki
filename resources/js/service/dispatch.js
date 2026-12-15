import axiosInstance from '@/utils/httpRequest.js';
import axios from 'axios';

export const createDispatchSession = async (tournamentIds, name = null) => {
  const res = await axiosInstance.post('/dispatch/sessions', {
    tournament_ids: tournamentIds,
    name,
  });
  return res.data.data;
};

export const simulateDispatchScenario = async (sessionId, payload = {}) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/simulate`, payload);
  return res.data.data;
};

export const applyDispatchScenario = async (sessionId, payload) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/apply`, payload);
  return res.data.data;
};

export const getDispatchBoard = async (sessionId, tournamentId = null) => {
  const params = tournamentId ? { tournament_id: tournamentId } : {};
  const res = await axiosInstance.get(`/dispatch/sessions/${sessionId}/board`, { params });
  return res.data.data;
};

export const getDispatchRefereeCourt = async (sessionId, courtNo = null) => {
  const params = courtNo ? { court_no: courtNo } : {};
  const res = await axiosInstance.get(`/dispatch/sessions/${sessionId}/referee-court`, { params });
  return res.data.data;
};

export const getDispatchLogs = async (sessionId, limit = 50) => {
  const res = await axiosInstance.get(`/dispatch/sessions/${sessionId}/logs`, { params: { limit } });
  return res.data.data;
};

export const callNextMatchOnCourt = async (sessionId, courtNo) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/courts/${courtNo}/call-next`);
  return res.data.data;
};

export const announceCourtMatch = async (sessionId, courtNo) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/courts/${courtNo}/announce`);
  return res.data.data;
};

export const moveDispatchMatchUp = async (sessionId, matchId) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/matches/${matchId}/move-up`);
  return res.data.data;
};

export const transferDispatchMatchCourt = async (sessionId, matchId, destCourtNo) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/matches/${matchId}/transfer-court`, {
    dest_court_no: destCourtNo,
  });
  return res.data.data;
};

export const startDispatchMatch = async (sessionId, matchId) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/matches/${matchId}/start`);
  return res.data.data;
};

export const updateDispatchLiveScore = async (sessionId, matchId, scoreA, scoreB) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/matches/${matchId}/score`, {
    score_a: scoreA,
    score_b: scoreB,
  });
  return res.data.data;
};

export const pauseDispatchMatch = async (sessionId, matchId) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/matches/${matchId}/pause`);
  return res.data.data;
};

export const resumeDispatchMatch = async (sessionId, matchId) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/matches/${matchId}/resume`);
  return res.data.data;
};

export const submitDispatchResult = async (sessionId, matchId, scoreA, scoreB, note = null) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/matches/${matchId}/submit`, {
    score_a: scoreA,
    score_b: scoreB,
    note,
  });
  return res.data.data;
};

export const reopenDispatchMatch = async (sessionId, matchId) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/matches/${matchId}/reopen`);
  return res.data.data;
};

export const confirmDispatchMatch = async (sessionId, matchId, payload = {}) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/matches/${matchId}/confirm`, payload);
  return res.data.data;
};

export const confirmAllDispatchPending = async (sessionId) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/confirm-all`);
  return res.data.data;
};

export const addDispatchTvScreen = async (sessionId) => {
  const res = await axiosInstance.post(`/dispatch/sessions/${sessionId}/tv-screens`);
  return res.data.data;
};

export const updateDispatchTvScreen = async (screenId, payload) => {
  const res = await axiosInstance.patch(`/dispatch/tv-screens/${screenId}`, payload);
  return res.data.data;
};

export const deleteDispatchTvScreen = async (screenId) => {
  const res = await axiosInstance.delete(`/dispatch/tv-screens/${screenId}`);
  return res.data;
};

export const getPublicTvDisplay = async (slug) => {
  const res = await axios.get(`/api/public/tv/${slug}`);
  return res.data.data;
};

import axiosInstance from '@/utils/httpRequest.js';

const unwrap = (res) => res?.data?.data ?? res?.data;

export const getMlpMatchDetail = async (matchId) => {
  const res = await axiosInstance.get(`/matches/${matchId}/mlp`);
  return unwrap(res);
};

export const saveMlpGameLineup = async (matchId, gameNo, homePlayerIds, awayPlayerIds) => {
  const res = await axiosInstance.put(`/matches/${matchId}/games/${gameNo}/lineup`, {
    home_player_ids: homePlayerIds,
    away_player_ids: awayPlayerIds,
  });
  return unwrap(res);
};

export const pushMlpGameEvents = async (matchId, gameNo, events) => {
  const res = await axiosInstance.post(`/matches/${matchId}/games/${gameNo}/events`, { events });
  return unwrap(res);
};

export const saveMlpMatchGames = async (matchId, games, meta = {}) => {
  const res = await axiosInstance.post(`/matches/${matchId}/mlp/save`, { games, ...meta });
  return unwrap(res);
};

export const submitMlpMatch = async (matchId, games = [], meta = {}) => {
  const res = await axiosInstance.post(`/matches/${matchId}/mlp/submit`, { games, ...meta });
  return unwrap(res);
};

export const confirmMlpMatch = async (matchId, games = null, meta = {}) => {
  const payload = { ...(games ? { games } : {}), ...meta };
  const res = await axiosInstance.post(`/matches/${matchId}/mlp/confirm`, payload);
  return unwrap(res);
};

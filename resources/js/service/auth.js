import axiosInstance from "@/utils/httpRequest.js";
import {API_ENDPOINT, LOCAL_STORAGE_KEY} from "@/constants/index.js";

const authEndpoint = API_ENDPOINT.AUTH;
const userEndpoint = API_ENDPOINT.USER;

export const login = async (data) => {
  return axiosInstance.post(`${authEndpoint}/login`, data).then((response) => response.data.data);
};

export const logout = async (refreshToken = null) => {
  const payload = refreshToken ? { refresh_token: refreshToken } : {};
  return axiosInstance.post(`${authEndpoint}/logout`, payload).then((response) => response.data);
};

export const register = async (data) => {
  return axiosInstance.post(`${authEndpoint}/register`, data).then((response) => response.data.data);
};

export const verifyOtp = async (data) => {
  return axiosInstance.post(`${authEndpoint}/verify-otp`, data).then((response) => response.data.data);
}

export const resendOtp = async (data) => {
  return axiosInstance.post(`${authEndpoint}/resend-otp`, data).then((response) => response.data.data);
}

export const fillPassword = async (data) => {
  return axiosInstance.post(`${authEndpoint}/fill-password`, data).then((response) => response.data.data);
}

export const forgotPassword = async (data) => {
  return axiosInstance.post(`${authEndpoint}/forgot-password`, data).then((response) => response.data.data);
}

export const verifyOtpPassword = async (data) => {
  return axiosInstance.post(`${authEndpoint}/verify-otp-password`, data).then((response) => response.data.data);
}

export const resendOtpPassword = async (data) => {
  return axiosInstance.post(`${authEndpoint}/resend-otp-password`, data).then((response) => response.data.data);
}

export const resetPassword = async (data) => {
  return axiosInstance.post(`${authEndpoint}/reset-password`, data).then((response) => response.data.data);
};

export const getBiometricChallenge = async () => {
  return axiosInstance.post(`${authEndpoint}/biometric/challenge`).then((response) => response.data.data);
};

export const loginWithBiometric = async (data) => {
  return axiosInstance.post(`${authEndpoint}/biometric/login`, data).then((response) => response.data.data);
};

export const registerBiometric = async (data) => {
  return axiosInstance.post(`${authEndpoint}/biometric/register`, data).then((response) => response.data.data);
};

export const listBiometrics = async () => {
  return axiosInstance.get(`${authEndpoint}/biometric/list`).then((response) => response.data.data);
};

export const deleteBiometric = async (id) => {
  return axiosInstance.delete(`${authEndpoint}/biometric/${id}`).then((response) => response.data.data);
};

export const updateUserSettings = async (data) => {
  return axiosInstance.post('/user/settings', data).then((response) => response.data.data);
};

export const updateUser = async (data) => {
  return axiosInstance.post(`${userEndpoint}/update`, data).then((response) => response.data.data);
}

export const detailUser = async (id) => {
  return axiosInstance.get(`${userEndpoint}/${id}`).then((response) => response.data.data);
}

export const getUserData = async (params = {}) => {
  return axiosInstance.get(`${userEndpoint}/index`, { params }).then((response) => response.data);
}

export const getMe = async () => {
    // Tránh gọi /me khi không có token (trang public như /live-score/tournament/10443)
    // → 401 không cần thiết, interceptor axios sẽ clear localStorage và redirect login.
    const token = localStorage.getItem(LOCAL_STORAGE_KEY.LOGIN_TOKEN);
    if (!token) {
        return null;
    }
    return axiosInstance.get('/me').then((response) => response.data.data);
}
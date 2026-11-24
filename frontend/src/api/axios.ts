import axios from 'axios';
import { IS_DEMO_MODE } from '../config/appMode';

const api = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || 'http://localhost:8000/api',
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
});

api.interceptors.request.use((config) => {
  // Token demo tidak boleh dikirim ke backend.
  if (!IS_DEMO_MODE) {
    const token = localStorage.getItem('token');

    if (token) {
      config.headers.Authorization = `Bearer ${token}`;
    }
  }

  return config;
});

api.interceptors.response.use(
  (response) => response,
  (error) => {
    const status = error.response?.status;
    const message = error.response?.data?.message;

    if (status === 401) {
      // Hapus token yang ditolak backend.
      if (!IS_DEMO_MODE) {
        localStorage.removeItem('token');
      }

      console.warn(
        '[Auth 401]',
        message || 'Autentikasi diperlukan atau sesi tidak lagi valid.'
      );
    }

    if (status === 403) {
      console.warn(
        '[RBAC 403]',
        message || 'Akses ditolak: Anda tidak memiliki izin untuk tindakan ini.'
      );
    }

    return Promise.reject(error);
  }
);

export default api;
// frontend/src/services/api.js

import axios from 'axios';

const api = axios.create({
  baseURL: import.meta.env.VITE_API_URL || 'http://localhost/api',
  headers: {
    'Content-Type': 'application/json'
  }
});

// Request interceptor - adicionar token em todas as requisições
api.interceptors.request.use(
  (config) => {
    const token = localStorage.getItem('access_token');
    if (token) {
      config.headers.Authorization = `Bearer ${token}`;
    }
    return config;
  },
  (error) => {
    return Promise.reject(error);
  }
);

// Response interceptor - tratar erros e refresh de token
api.interceptors.response.use(
  (response) => {
    // Se a resposta tiver data, retornar apenas data
    return response.data;
  },
  async (error) => {
    const originalRequest = error.config;

    // Se erro 401 (não autorizado) e não é uma retry
    if (error.response?.status === 401 && !originalRequest._retry) {
      originalRequest._retry = true;

      try {
        const refreshToken = localStorage.getItem('refresh_token');
        
        if (!refreshToken) {
          throw new Error('No refresh token');
        }

        // Tentar renovar o token
        const response = await axios.post(
          `${api.defaults.baseURL}/auth/refresh`,
          { refresh_token: refreshToken }
        );

        const { access_token } = response.data.data;
        
        // Salvar novo token
        localStorage.setItem('access_token', access_token);

        // Atualizar header da requisição original
        originalRequest.headers.Authorization = `Bearer ${access_token}`;

        // Tentar novamente a requisição original
        return axios(originalRequest);

      } catch (refreshError) {
        // Se refresh falhar, fazer logout
        localStorage.removeItem('access_token');
        localStorage.removeItem('refresh_token');
        localStorage.removeItem('user');
        
        // Redirecionar para login
        window.location.href = '/';
        
        return Promise.reject(refreshError);
      }
    }

    // Para outros erros, apenas rejeitar
    return Promise.reject(error);
  }
);

export default api;
// frontend/src/services/dashboard.js

import api from './api';

export const dashboardService = {
  // Buscar estatísticas do dashboard
  async getStats(date = null) {
    const params = date ? `?date=${date}` : '';
    return api.get(`/dashboard/stats${params}`);
  },

  // Buscar vendas recentes
  async getRecentSales(limit = 5) {
    return api.get(`/sales?limit=${limit}`);
  }
};
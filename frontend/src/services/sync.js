
// =============================================
// frontend/src/services/sync.js
// Synchronization Service
// =============================================

import { offlineDB } from '../offline/db';
import api from './api';

class SyncService {
  constructor() {
    this.isSyncing = false;
    this.syncListeners = [];
  }

  addSyncListener(callback) {
    this.syncListeners.push(callback);
  }

  removeSyncListener(callback) {
    this.syncListeners = this.syncListeners.filter(cb => cb !== callback);
  }

  notifyListeners(status) {
    this.syncListeners.forEach(callback => callback(status));
  }

  async syncPendingSales() {
    if (this.isSyncing) {
      console.log('Sync already in progress');
      return;
    }

    try {
      this.isSyncing = true;
      this.notifyListeners({ status: 'syncing', type: 'sales' });

      const pendingSales = await offlineDB.getPendingSales();

      if (pendingSales.length === 0) {
        this.notifyListeners({ status: 'idle' });
        return { synced: 0, errors: 0 };
      }

      console.log(`Syncing ${pendingSales.length} pending sales...`);

      const response = await api.post('/sync/sales', {
        sales: pendingSales
      });

      // Remover vendas sincronizadas
      for (const sale of response.data.synced) {
        await offlineDB.markSaleAsSynced(sale.local_id);
      }

      console.log(`Synced ${response.data.total_synced} sales`);
      
      this.notifyListeners({ 
        status: 'success', 
        type: 'sales',
        synced: response.data.total_synced,
        errors: response.data.total_errors
      });

      return response.data;

    } catch (error) {
      console.error('Sync error:', error);
      this.notifyListeners({ status: 'error', type: 'sales', error });
      throw error;
    } finally {
      this.isSyncing = false;
    }
  }

  async syncStock() {
    try {
      this.notifyListeners({ status: 'syncing', type: 'stock' });

      const response = await api.get('/sync/stock');
      const { products } = response.data;

      // Atualizar cache local de estoque
      for (const product of products) {
        await offlineDB.updateLocalStock(product.id, product.stock_quantity);
      }

      this.notifyListeners({ 
        status: 'success', 
        type: 'stock',
        products: products.length
      });

      return response.data;

    } catch (error) {
      console.error('Stock sync error:', error);
      this.notifyListeners({ status: 'error', type: 'stock', error });
      throw error;
    }
  }

  async performFullSync() {
    try {
      await this.syncPendingSales();
      await this.syncStock();
      
      // Atualizar timestamp da última sincronização
      await offlineDB.saveSetting('last_sync', new Date().toISOString());
      
      return true;
    } catch (error) {
      console.error('Full sync error:', error);
      return false;
    }
  }
}

export const syncService = new SyncService();
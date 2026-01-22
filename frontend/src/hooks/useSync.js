
// =============================================
// frontend/src/hooks/useSync.js
// Sync Management Hook
// =============================================

import { useState, useEffect, useCallback } from 'react';
import { syncService } from '../services/sync';
import { useOnlineStatus } from './useOnlineStatus';

export const useSync = () => {
  const { isOnline, lastOnline } = useOnlineStatus();
  const [syncStatus, setSyncStatus] = useState({ status: 'idle' });
  const [pendingCount, setPendingCount] = useState(0);

  useEffect(() => {
    const handleSyncUpdate = (status) => {
      setSyncStatus(status);
    };

    syncService.addSyncListener(handleSyncUpdate);

    return () => {
      syncService.removeSyncListener(handleSyncUpdate);
    };
  }, []);

  // Auto-sync quando voltar online
  useEffect(() => {
    if (isOnline && lastOnline) {
      const autoSync = async () => {
        try {
          await syncService.performFullSync();
        } catch (error) {
          console.error('Auto-sync failed:', error);
        }
      };

      // Aguardar 2 segundos antes de sincronizar
      const timer = setTimeout(autoSync, 2000);
      return () => clearTimeout(timer);
    }
  }, [isOnline, lastOnline]);

  const manualSync = useCallback(async () => {
    if (!isOnline) {
      throw new Error('Sem conexão com a internet');
    }
    return syncService.performFullSync();
  }, [isOnline]);

  return {
    isOnline,
    syncStatus,
    pendingCount,
    manualSync
  };
};

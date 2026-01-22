// =============================================
// frontend/src/offline/db.js
// IndexedDB Management
// =============================================

const DB_NAME = 'SplitSystemDB';
const DB_VERSION = 1;

class OfflineDB {
  constructor() {
    this.db = null;
  }

  async init() {
    return new Promise((resolve, reject) => {
      const request = indexedDB.open(DB_NAME, DB_VERSION);

      request.onerror = () => reject(request.error);
      request.onsuccess = () => {
        this.db = request.result;
        resolve(this.db);
      };

      request.onupgradeneeded = (event) => {
        const db = event.target.result;

        // Store para produtos
        if (!db.objectStoreNames.contains('products')) {
          const productStore = db.createObjectStore('products', { keyPath: 'id' });
          productStore.createIndex('company_id', 'company_id', { unique: false });
          productStore.createIndex('code', 'code', { unique: false });
        }

        // Store para vendas pendentes
        if (!db.objectStoreNames.contains('pending_sales')) {
          const saleStore = db.createObjectStore('pending_sales', { 
            keyPath: 'local_id',
            autoIncrement: false 
          });
          saleStore.createIndex('synced', 'synced', { unique: false });
          saleStore.createIndex('created_at', 'created_at', { unique: false });
        }

        // Store para configurações/cache
        if (!db.objectStoreNames.contains('settings')) {
          db.createObjectStore('settings', { keyPath: 'key' });
        }

        // Store para estoque local
        if (!db.objectStoreNames.contains('stock_cache')) {
          const stockStore = db.createObjectStore('stock_cache', { keyPath: 'product_id' });
          stockStore.createIndex('updated_at', 'updated_at', { unique: false });
        }
      };
    });
  }

  // Produtos
  async saveProducts(products) {
    const tx = this.db.transaction(['products'], 'readwrite');
    const store = tx.objectStore('products');
    
    for (const product of products) {
      await store.put(product);
    }
    
    return tx.complete;
  }

  async getProducts() {
    const tx = this.db.transaction(['products'], 'readonly');
    const store = tx.objectStore('products');
    return store.getAll();
  }

  async getProductById(id) {
    const tx = this.db.transaction(['products'], 'readonly');
    const store = tx.objectStore('products');
    return store.get(id);
  }

  // Vendas pendentes
  async savePendingSale(sale) {
    const tx = this.db.transaction(['pending_sales'], 'readwrite');
    const store = tx.objectStore('pending_sales');
    
    const saleData = {
      ...sale,
      local_id: sale.local_id || `offline_${Date.now()}_${Math.random().toString(36).substr(2, 9)}`,
      synced: false,
      created_at: new Date().toISOString()
    };
    
    await store.put(saleData);
    return saleData;
  }

  async getPendingSales() {
    const tx = this.db.transaction(['pending_sales'], 'readonly');
    const store = tx.objectStore('pending_sales');
    const index = store.index('synced');
    return index.getAll(false);
  }

  async markSaleAsSynced(localId) {
    const tx = this.db.transaction(['pending_sales'], 'readwrite');
    const store = tx.objectStore('pending_sales');
    await store.delete(localId);
    return tx.complete;
  }

  async deletePendingSale(localId) {
    const tx = this.db.transaction(['pending_sales'], 'readwrite');
    const store = tx.objectStore('pending_sales');
    await store.delete(localId);
    return tx.complete;
  }

  // Estoque local
  async updateLocalStock(productId, quantity) {
    const tx = this.db.transaction(['stock_cache'], 'readwrite');
    const store = tx.objectStore('stock_cache');
    
    await store.put({
      product_id: productId,
      quantity: quantity,
      updated_at: new Date().toISOString()
    });
    
    return tx.complete;
  }

  async getLocalStock(productId) {
    const tx = this.db.transaction(['stock_cache'], 'readonly');
    const store = tx.objectStore('stock_cache');
    return store.get(productId);
  }

  // Settings
  async saveSetting(key, value) {
    const tx = this.db.transaction(['settings'], 'readwrite');
    const store = tx.objectStore('settings');
    await store.put({ key, value, updated_at: new Date().toISOString() });
    return tx.complete;
  }

  async getSetting(key) {
    const tx = this.db.transaction(['settings'], 'readonly');
    const store = tx.objectStore('settings');
    const result = await store.get(key);
    return result?.value;
  }
}

export const offlineDB = new OfflineDB();



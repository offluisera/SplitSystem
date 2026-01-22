// frontend/src/services/products.js

import api from './api';

export const productService = {
  // Listar todos os produtos
  async getAll(search = '') {
    const params = search ? `?search=${encodeURIComponent(search)}` : '';
    return api.get(`/products${params}`);
  },

  // Buscar produto por ID
  async getById(id) {
    return api.get(`/products/${id}`);
  },

  // Criar novo produto
  async create(productData) {
    return api.post('/products', productData);
  },

  // Atualizar produto
  async update(id, productData) {
    return api.put(`/products/${id}`, productData);
  },

  // Deletar produto
  async delete(id) {
    return api.delete(`/products/${id}`);
  },

  // Produtos com estoque baixo
  async getLowStock() {
    return api.get('/products/low-stock');
  }
};
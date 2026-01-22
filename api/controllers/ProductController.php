<?php
// api/controllers/ProductController.php

require_once __DIR__ . '/../middlewares/AuthMiddleware.php';
require_once __DIR__ . '/../middlewares/TenantMiddleware.php';
require_once __DIR__ . '/../utils/Response.php';
require_once __DIR__ . '/../config/database.php';

class ProductController {
    
    // Listar todos os produtos
    public static function index() {
        $auth = AuthMiddleware::authenticate();
        $companyId = $auth['company_id'];
        
        $db = Database::getInstance()->getConnection();
        
        $search = $_GET['search'] ?? '';
        $status = $_GET['status'] ?? 'active';
        
        $sql = "
            SELECT p.*, pc.name as category_name
            FROM products p
            LEFT JOIN product_categories pc ON p.category_id = pc.id
            WHERE p.company_id = ? AND p.status = ?
        ";
        
        $params = [$companyId, $status];
        
        if (!empty($search)) {
            $sql .= " AND (p.name LIKE ? OR p.code LIKE ?)";
            $searchTerm = "%$search%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }
        
        $sql .= " ORDER BY p.name ASC";
        
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $products = $stmt->fetchAll();
        
        // Adicionar flag de estoque baixo
        foreach ($products as &$product) {
            $product['low_stock'] = $product['stock_quantity'] <= $product['min_stock'];
            $product['margin'] = $product['cost_price'] > 0 
                ? (($product['sale_price'] - $product['cost_price']) / $product['cost_price'] * 100)
                : 0;
        }
        
        Response::success($products);
    }
    
    // Criar novo produto
    public static function store() {
        $auth = AuthMiddleware::authenticate();
        $companyId = $auth['company_id'];
        $userId = $auth['user_id'];
        
        $data = json_decode(file_get_contents('php://input'), true);
        
        // Validações
        if (empty($data['name'])) {
            Response::error('Nome do produto é obrigatório');
        }
        
        if (empty($data['sale_price']) || $data['sale_price'] <= 0) {
            Response::error('Preço de venda deve ser maior que zero');
        }
        
        $db = Database::getInstance()->getConnection();
        
        // Verificar se código já existe
        if (!empty($data['code'])) {
            $stmt = $db->prepare("
                SELECT id FROM products 
                WHERE company_id = ? AND code = ? AND status = 'active'
            ");
            $stmt->execute([$companyId, $data['code']]);
            if ($stmt->fetch()) {
                Response::error('Código já existe para outro produto');
            }
        }
        
        try {
            $db->beginTransaction();
            
            // Buscar ou criar categoria
            $categoryId = null;
            if (!empty($data['category'])) {
                $stmt = $db->prepare("
                    SELECT id FROM product_categories 
                    WHERE company_id = ? AND name = ?
                ");
                $stmt->execute([$companyId, $data['category']]);
                $category = $stmt->fetch();
                
                if ($category) {
                    $categoryId = $category['id'];
                } else {
                    $stmt = $db->prepare("
                        INSERT INTO product_categories (company_id, name)
                        VALUES (?, ?)
                    ");
                    $stmt->execute([$companyId, $data['category']]);
                    $categoryId = $db->lastInsertId();
                }
            }
            
            // Inserir produto
            $stmt = $db->prepare("
                INSERT INTO products (
                    company_id, category_id, code, name, description,
                    cost_price, sale_price, stock_quantity, min_stock, unit
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            
            $stmt->execute([
                $companyId,
                $categoryId,
                $data['code'] ?? null,
                $data['name'],
                $data['description'] ?? null,
                $data['cost_price'] ?? 0,
                $data['sale_price'],
                $data['stock'] ?? 0,
                $data['min_stock'] ?? 0,
                $data['unit'] ?? 'UN'
            ]);
            
            $productId = $db->lastInsertId();
            
            // Registrar entrada de estoque inicial se houver
            if (!empty($data['stock']) && $data['stock'] > 0) {
                $stmt = $db->prepare("
                    CALL register_stock_movement(?, ?, ?, 'in', ?, ?, 'Estoque inicial', NULL)
                ");
                
                $stmt->execute([
                    $companyId,
                    $productId,
                    $userId,
                    $data['stock'],
                    $data['cost_price'] ?? 0
                ]);
            }
            
            $db->commit();
            
            // Buscar produto criado
            $stmt = $db->prepare("
                SELECT p.*, pc.name as category_name
                FROM products p
                LEFT JOIN product_categories pc ON p.category_id = pc.id
                WHERE p.id = ?
            ");
            $stmt->execute([$productId]);
            $product = $stmt->fetch();
            
            Response::success($product, 'Produto criado com sucesso');
            
        } catch (Exception $e) {
            $db->rollBack();
            error_log("Error creating product: " . $e->getMessage());
            Response::error('Erro ao criar produto', 500);
        }
    }
    
    // Atualizar produto
    public static function update() {
        $auth = AuthMiddleware::authenticate();
        $companyId = $auth['company_id'];
        
        // Extrair ID da URL
        $productId = self::getIdFromUri();
        
        if (!$productId) {
            Response::error('ID do produto não fornecido', 400);
        }
        
        $data = json_decode(file_get_contents('php://input'), true);
        
        $db = Database::getInstance()->getConnection();
        
        // Verificar se produto existe e pertence à empresa
        $stmt = $db->prepare("SELECT * FROM products WHERE id = ? AND company_id = ?");
        $stmt->execute([$productId, $companyId]);
        $product = $stmt->fetch();
        
        if (!$product) {
            Response::notFound('Produto não encontrado');
        }
        
        // Verificar código duplicado
        if (!empty($data['code']) && $data['code'] !== $product['code']) {
            $stmt = $db->prepare("
                SELECT id FROM products 
                WHERE company_id = ? AND code = ? AND id != ? AND status = 'active'
            ");
            $stmt->execute([$companyId, $data['code'], $productId]);
            if ($stmt->fetch()) {
                Response::error('Código já existe para outro produto');
            }
        }
        
        try {
            // Buscar ou criar categoria se fornecida
            $categoryId = $product['category_id'];
            if (!empty($data['category'])) {
                $stmt = $db->prepare("
                    SELECT id FROM product_categories 
                    WHERE company_id = ? AND name = ?
                ");
                $stmt->execute([$companyId, $data['category']]);
                $category = $stmt->fetch();
                
                if ($category) {
                    $categoryId = $category['id'];
                } else {
                    $stmt = $db->prepare("
                        INSERT INTO product_categories (company_id, name)
                        VALUES (?, ?)
                    ");
                    $stmt->execute([$companyId, $data['category']]);
                    $categoryId = $db->lastInsertId();
                }
            }
            
            // Atualizar produto
            $stmt = $db->prepare("
                UPDATE products SET
                    category_id = ?,
                    code = ?,
                    name = ?,
                    description = ?,
                    cost_price = ?,
                    sale_price = ?,
                    stock_quantity = ?,
                    min_stock = ?,
                    unit = ?
                WHERE id = ? AND company_id = ?
            ");
            
            $stmt->execute([
                $categoryId,
                $data['code'] ?? $product['code'],
                $data['name'] ?? $product['name'],
                $data['description'] ?? $product['description'],
                $data['cost_price'] ?? $product['cost_price'],
                $data['sale_price'] ?? $product['sale_price'],
                $data['stock'] ?? $product['stock_quantity'],
                $data['min_stock'] ?? $product['min_stock'],
                $data['unit'] ?? $product['unit'],
                $productId,
                $companyId
            ]);
            
            // Buscar produto atualizado
            $stmt = $db->prepare("
                SELECT p.*, pc.name as category_name
                FROM products p
                LEFT JOIN product_categories pc ON p.category_id = pc.id
                WHERE p.id = ?
            ");
            $stmt->execute([$productId]);
            $updatedProduct = $stmt->fetch();
            
            Response::success($updatedProduct, 'Produto atualizado com sucesso');
            
        } catch (Exception $e) {
            error_log("Error updating product: " . $e->getMessage());
            Response::error('Erro ao atualizar produto', 500);
        }
    }
    
    // Deletar produto (soft delete)
    public static function destroy() {
        $auth = AuthMiddleware::authenticate();
        $companyId = $auth['company_id'];
        
        $productId = self::getIdFromUri();
        
        if (!$productId) {
            Response::error('ID do produto não fornecido', 400);
        }
        
        $db = Database::getInstance()->getConnection();
        
        // Verificar se produto existe
        $stmt = $db->prepare("SELECT * FROM products WHERE id = ? AND company_id = ?");
        $stmt->execute([$productId, $companyId]);
        $product = $stmt->fetch();
        
        if (!$product) {
            Response::notFound('Produto não encontrado');
        }
        
        // Soft delete
        $stmt = $db->prepare("UPDATE products SET status = 'inactive' WHERE id = ?");
        $stmt->execute([$productId]);
        
        Response::success(null, 'Produto excluído com sucesso');
    }
    
    // Buscar produtos com estoque baixo
    public static function lowStock() {
        $auth = AuthMiddleware::authenticate();
        $companyId = $auth['company_id'];
        
        $db = Database::getInstance()->getConnection();
        
        $stmt = $db->prepare("
            SELECT p.*, pc.name as category_name,
                   (p.min_stock - p.stock_quantity) as deficit
            FROM products p
            LEFT JOIN product_categories pc ON p.category_id = pc.id
            WHERE p.company_id = ? 
            AND p.stock_quantity <= p.min_stock
            AND p.status = 'active'
            ORDER BY deficit DESC
        ");
        
        $stmt->execute([$companyId]);
        $products = $stmt->fetchAll();
        
        Response::success($products);
    }
    
    // Extrair ID da URI
    private static function getIdFromUri() {
        $uri = $_SERVER['REQUEST_URI'];
        if (preg_match('/\/products\/(\d+)/', $uri, $matches)) {
            return $matches[1];
        }
        return null;
    }
}
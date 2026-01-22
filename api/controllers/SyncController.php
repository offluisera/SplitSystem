<?php
// =============================================
// api/controllers/SyncController.php
// =============================================

require_once __DIR__ . '/../middlewares/AuthMiddleware.php';
require_once __DIR__ . '/../utils/Response.php';
require_once __DIR__ . '/../config/database.php';

class SyncController {
    
    // Sincronizar vendas offline
    public static function syncSales() {
        $auth = AuthMiddleware::authenticate();
        $companyId = $auth['company_id'];
        $userId = $auth['user_id'];
        
        $data = json_decode(file_get_contents('php://input'), true);
        
        if (empty($data['sales']) || !is_array($data['sales'])) {
            Response::error('Nenhuma venda para sincronizar');
        }
        
        $db = Database::getInstance()->getConnection();
        $synced = [];
        $errors = [];
        
        foreach ($data['sales'] as $saleData) {
            try {
                $db->beginTransaction();
                
                // Verificar se já foi sincronizada
                if (!empty($saleData['local_id'])) {
                    $stmt = $db->prepare("
                        SELECT id FROM sales 
                        WHERE company_id = ? AND local_id = ?
                    ");
                    $stmt->execute([$companyId, $saleData['local_id']]);
                    
                    if ($stmt->fetch()) {
                        $db->rollBack();
                        $errors[] = [
                            'local_id' => $saleData['local_id'],
                            'error' => 'Venda já sincronizada'
                        ];
                        continue;
                    }
                }
                
                $totalAmount = 0;
                $costTotal = 0;
                
                // Validar produtos
                $validatedItems = [];
                foreach ($saleData['items'] as $item) {
                    $stmt = $db->prepare("
                        SELECT * FROM products 
                        WHERE id = ? AND company_id = ? AND status = 'active'
                    ");
                    $stmt->execute([$item['product_id'], $companyId]);
                    $product = $stmt->fetch();
                    
                    if (!$product) {
                        throw new Exception("Produto não encontrado");
                    }
                    
                    $unitPrice = $item['unit_price'];
                    $unitCost = $product['cost_price'];
                    
                    $validatedItems[] = [
                        'product_id' => $product['id'],
                        'product_name' => $product['name'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $unitPrice,
                        'unit_cost' => $unitCost
                    ];
                    
                    $totalAmount += $unitPrice * $item['quantity'];
                    $costTotal += $unitCost * $item['quantity'];
                }
                
                // Criar venda com timestamp original
                $stmt = $db->prepare("
                    INSERT INTO sales (
                        company_id, user_id, total_amount, cost_total,
                        payment_method, notes, synced, local_id, created_at, synced_at
                    ) VALUES (?, ?, ?, ?, ?, ?, TRUE, ?, ?, NOW())
                ");
                
                $createdAt = $saleData['created_at'] ?? date('Y-m-d H:i:s');
                
                $stmt->execute([
                    $companyId,
                    $userId,
                    $totalAmount,
                    $costTotal,
                    $saleData['payment_method'],
                    $saleData['notes'] ?? null,
                    $saleData['local_id'] ?? null,
                    $createdAt
                ]);
                
                $saleId = $db->lastInsertId();
                
                // Inserir itens e dar baixa no estoque
                foreach ($validatedItems as $item) {
                    $stmt = $db->prepare("
                        INSERT INTO sale_items (
                            sale_id, product_id, product_name, quantity,
                            unit_price, unit_cost
                        ) VALUES (?, ?, ?, ?, ?, ?)
                    ");
                    
                    $stmt->execute([
                        $saleId,
                        $item['product_id'],
                        $item['product_name'],
                        $item['quantity'],
                        $item['unit_price'],
                        $item['unit_cost']
                    ]);
                    
                    // Verificar estoque atual
                    $stmt = $db->prepare("SELECT stock_quantity FROM products WHERE id = ?");
                    $stmt->execute([$item['product_id']]);
                    $currentStock = $stmt->fetchColumn();
                    
                    if ($currentStock >= $item['quantity']) {
                        $stmt = $db->prepare("
                            CALL register_stock_movement(?, ?, ?, 'out', ?, ?, 'Venda sincronizada', ?)
                        ");
                        
                        $stmt->execute([
                            $companyId,
                            $item['product_id'],
                            $userId,
                            $item['quantity'],
                            $item['unit_cost'],
                            $saleId
                        ]);
                    }
                }
                
                $db->commit();
                
                $synced[] = [
                    'local_id' => $saleData['local_id'],
                    'server_id' => $saleId,
                    'status' => 'success'
                ];
                
            } catch (Exception $e) {
                $db->rollBack();
                error_log("Sync error: " . $e->getMessage());
                
                $errors[] = [
                    'local_id' => $saleData['local_id'] ?? 'unknown',
                    'error' => $e->getMessage()
                ];
            }
        }
        
        Response::success([
            'synced' => $synced,
            'errors' => $errors,
            'total_synced' => count($synced),
            'total_errors' => count($errors)
        ], 'Sincronização concluída');
    }
    
    // Sincronizar atualizações de estoque
    public static function syncStock() {
        $auth = AuthMiddleware::authenticate();
        $companyId = $auth['company_id'];
        
        $db = Database::getInstance()->getConnection();
        
        // Retornar estoque atualizado de todos os produtos
        $stmt = $db->prepare("
            SELECT id, stock_quantity, updated_at
            FROM products
            WHERE company_id = ? AND status = 'active'
        ");
        
        $stmt->execute([$companyId]);
        $products = $stmt->fetchAll();
        
        Response::success([
            'products' => $products,
            'synced_at' => date('Y-m-d H:i:s')
        ]);
    }
}
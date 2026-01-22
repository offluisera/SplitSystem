<?php>

// =============================================
// api/controllers/SaleController.php
// =============================================

require_once __DIR__ . '/../middlewares/AuthMiddleware.php';
require_once __DIR__ . '/../utils/Response.php';
require_once __DIR__ . '/../config/database.php';

class SaleController {
    
    // Registrar nova venda
    public static function store() {
        $auth = AuthMiddleware::authenticate();
        $companyId = $auth['company_id'];
        $userId = $auth['user_id'];
        
        $data = json_decode(file_get_contents('php://input'), true);
        
        // Validações
        if (empty($data['items']) || !is_array($data['items'])) {
            Response::error('Venda deve conter pelo menos um item');
        }
        
        if (empty($data['payment_method'])) {
            Response::error('Forma de pagamento é obrigatória');
        }
        
        $db = Database::getInstance()->getConnection();
        
        try {
            $db->beginTransaction();
            
            $totalAmount = 0;
            $costTotal = 0;
            
            // Validar produtos e calcular totais
            $validatedItems = [];
            foreach ($data['items'] as $item) {
                if (empty($item['product_id']) || empty($item['quantity']) || $item['quantity'] <= 0) {
                    throw new Exception('Item inválido na venda');
                }
                
                // Buscar produto
                $stmt = $db->prepare("
                    SELECT * FROM products 
                    WHERE id = ? AND company_id = ? AND status = 'active'
                ");
                $stmt->execute([$item['product_id'], $companyId]);
                $product = $stmt->fetch();
                
                if (!$product) {
                    throw new Exception("Produto ID {$item['product_id']} não encontrado");
                }
                
                // Verificar estoque
                if ($product['stock_quantity'] < $item['quantity']) {
                    throw new Exception("Estoque insuficiente para {$product['name']}");
                }
                
                $unitPrice = $item['unit_price'] ?? $product['sale_price'];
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
            
            // Criar venda
            $stmt = $db->prepare("
                INSERT INTO sales (
                    company_id, user_id, total_amount, cost_total,
                    payment_method, notes, synced, local_id
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            
            $stmt->execute([
                $companyId,
                $userId,
                $totalAmount,
                $costTotal,
                $data['payment_method'],
                $data['notes'] ?? null,
                $data['synced'] ?? true,
                $data['local_id'] ?? null
            ]);
            
            $saleId = $db->lastInsertId();
            
            // Inserir itens e dar baixa no estoque
            foreach ($validatedItems as $item) {
                // Inserir item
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
                
                // Dar baixa no estoque
                $stmt = $db->prepare("
                    CALL register_stock_movement(?, ?, ?, 'out', ?, ?, 'Venda', ?)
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
            
            // Marcar como sincronizada
            if ($data['synced'] ?? true) {
                $stmt = $db->prepare("
                    UPDATE sales SET synced = TRUE, synced_at = NOW() 
                    WHERE id = ?
                ");
                $stmt->execute([$saleId]);
            }
            
            $db->commit();
            
            // Buscar venda completa
            $stmt = $db->prepare("
                SELECT s.*, u.name as seller_name,
                       (SELECT JSON_ARRAYAGG(
                           JSON_OBJECT(
                               'id', si.id,
                               'product_id', si.product_id,
                               'product_name', si.product_name,
                               'quantity', si.quantity,
                               'unit_price', si.unit_price,
                               'subtotal', si.subtotal
                           )
                       ) FROM sale_items si WHERE si.sale_id = s.id) as items
                FROM sales s
                INNER JOIN users u ON s.user_id = u.id
                WHERE s.id = ?
            ");
            
            $stmt->execute([$saleId]);
            $sale = $stmt->fetch();
            $sale['items'] = json_decode($sale['items'], true);
            
            Response::success($sale, 'Venda registrada com sucesso');
            
        } catch (Exception $e) {
            $db->rollBack();
            error_log("Error creating sale: " . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }
    
    // Listar vendas
    public static function index() {
        $auth = AuthMiddleware::authenticate();
        $companyId = $auth['company_id'];
        
        $db = Database::getInstance()->getConnection();
        
        $startDate = $_GET['start_date'] ?? date('Y-m-d');
        $endDate = $_GET['end_date'] ?? date('Y-m-d');
        
        $stmt = $db->prepare("
            SELECT s.*, u.name as seller_name
            FROM sales s
            INNER JOIN users u ON s.user_id = u.id
            WHERE s.company_id = ? 
            AND DATE(s.created_at) BETWEEN ? AND ?
            ORDER BY s.created_at DESC
            LIMIT 100
        ");
        
        $stmt->execute([$companyId, $startDate, $endDate]);
        $sales = $stmt->fetchAll();
        
        Response::success($sales);
    }
    
    // Relatório diário
    public static function dailyReport() {
        $auth = AuthMiddleware::authenticate();
        $companyId = $auth['company_id'];
        
        $db = Database::getInstance()->getConnection();
        
        $date = $_GET['date'] ?? date('Y-m-d');
        
        // Resumo do dia
        $stmt = $db->prepare("
            SELECT 
                COUNT(*) as total_sales,
                COALESCE(SUM(total_amount), 0) as total_revenue,
                COALESCE(SUM(cost_total), 0) as total_cost,
                COALESCE(SUM(profit), 0) as total_profit,
                COALESCE(AVG(total_amount), 0) as average_ticket
            FROM sales
            WHERE company_id = ? AND DATE(created_at) = ? AND synced = TRUE
        ");
        
        $stmt->execute([$companyId, $date]);
        $summary = $stmt->fetch();
        
        // Vendas por forma de pagamento
        $stmt = $db->prepare("
            SELECT 
                payment_method,
                COUNT(*) as count,
                SUM(total_amount) as total
            FROM sales
            WHERE company_id = ? AND DATE(created_at) = ? AND synced = TRUE
            GROUP BY payment_method
        ");
        
        $stmt->execute([$companyId, $date]);
        $byPayment = $stmt->fetchAll();
        
        // Top produtos vendidos
        $stmt = $db->prepare("
            SELECT 
                si.product_name,
                SUM(si.quantity) as total_quantity,
                SUM(si.subtotal) as total_revenue
            FROM sale_items si
            INNER JOIN sales s ON si.sale_id = s.id
            WHERE s.company_id = ? AND DATE(s.created_at) = ? AND s.synced = TRUE
            GROUP BY si.product_id, si.product_name
            ORDER BY total_quantity DESC
            LIMIT 10
        ");
        
        $stmt->execute([$companyId, $date]);
        $topProducts = $stmt->fetchAll();
        
        Response::success([
            'date' => $date,
            'summary' => $summary,
            'by_payment_method' => $byPayment,
            'top_products' => $topProducts
        ]);
    }
}
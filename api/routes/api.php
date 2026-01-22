<?php
// =============================================
// api/routes/api.php
// Sistema de Rotas da API
// =============================================

class Router {
    private static $routes = [];
    
    public static function get($path, $callback) {
        self::$routes['GET'][$path] = $callback;
    }
    
    public static function post($path, $callback) {
        self::$routes['POST'][$path] = $callback;
    }
    
    public static function put($path, $callback) {
        self::$routes['PUT'][$path] = $callback;
    }
    
    public static function delete($path, $callback) {
        self::$routes['DELETE'][$path] = $callback;
    }
    
    public static function dispatch() {
        $method = $_SERVER['REQUEST_METHOD'];
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        
        // Remover /api do path
        $path = str_replace('/api', '', $path);
        $path = rtrim($path, '/');
        
        if (empty($path)) {
            $path = '/';
        }
        
        // Tentar match exato
        if (isset(self::$routes[$method][$path])) {
            call_user_func(self::$routes[$method][$path]);
            return;
        }
        
        // Tentar match com parâmetros
        foreach (self::$routes[$method] ?? [] as $route => $callback) {
            $pattern = preg_replace('/\{[a-zA-Z0-9_]+\}/', '([0-9]+)', $route);
            $pattern = '#^' . $pattern . '$#';
            
            if (preg_match($pattern, $path, $matches)) {
                array_shift($matches);
                call_user_func_array($callback, $matches);
                return;
            }
        }
        
        // Rota não encontrada
        Response::notFound('Rota não encontrada');
    }
}

// =============================================
// Carregar Controllers
// =============================================

require_once __DIR__ . '/../controllers/AuthController.php';
require_once __DIR__ . '/../controllers/ProductController.php';
require_once __DIR__ . '/../controllers/SaleController.php';
require_once __DIR__ . '/../controllers/SyncController.php';
require_once __DIR__ . '/../utils/Response.php';
require_once __DIR__ . '/../middlewares/AuthMiddleware.php';

// =============================================
// ROTAS DE AUTENTICAÇÃO
// =============================================

Router::post('/auth/login', [AuthController::class, 'login']);
Router::post('/auth/refresh', [AuthController::class, 'refresh']);
Router::post('/auth/logout', [AuthController::class, 'logout']);

// =============================================
// ROTAS DE PRODUTOS
// =============================================

Router::get('/products', [ProductController::class, 'index']);
Router::get('/products/low-stock', [ProductController::class, 'lowStock']);
Router::get('/products/{id}', [ProductController::class, 'show']);
Router::post('/products', [ProductController::class, 'store']);
Router::put('/products/{id}', [ProductController::class, 'update']);
Router::delete('/products/{id}', [ProductController::class, 'destroy']);

// =============================================
// ROTAS DE VENDAS
// =============================================

Router::get('/sales', [SaleController::class, 'index']);
Router::post('/sales', [SaleController::class, 'store']);
Router::get('/sales/daily-report', [SaleController::class, 'dailyReport']);

// =============================================
// ROTAS DE SINCRONIZAÇÃO
// =============================================

Router::post('/sync/sales', [SyncController::class, 'syncSales']);
Router::get('/sync/stock', [SyncController::class, 'syncStock']);

// =============================================
// ROTA DE DASHBOARD
// =============================================

Router::get('/dashboard/stats', function() {
    $auth = AuthMiddleware::authenticate();
    $companyId = $auth['company_id'];
    
    $db = Database::getInstance()->getConnection();
    $date = $_GET['date'] ?? date('Y-m-d');
    
    try {
        // Vendas do dia
        $stmt = $db->prepare("
            SELECT 
                COUNT(*) as total_sales,
                COALESCE(SUM(total_amount), 0) as total_revenue,
                COALESCE(SUM(cost_total), 0) as total_cost,
                COALESCE(SUM(profit), 0) as total_profit,
                COALESCE(AVG(total_amount), 0) as average_ticket
            FROM sales
            WHERE company_id = ? AND DATE(created_at) = ?
        ");
        
        $stmt->execute([$companyId, $date]);
        $salesStats = $stmt->fetch();
        
        // Total de produtos
        $stmt = $db->prepare("
            SELECT COUNT(*) as total_products
            FROM products
            WHERE company_id = ? AND status = 'active'
        ");
        $stmt->execute([$companyId]);
        $products = $stmt->fetch();
        
        // Produtos com estoque baixo
        $stmt = $db->prepare("
            SELECT COUNT(*) as low_stock_count
            FROM products
            WHERE company_id = ? 
            AND stock_quantity <= min_stock 
            AND status = 'active'
        ");
        $stmt->execute([$companyId]);
        $lowStock = $stmt->fetch();
        
        Response::success([
            'date' => $date,
            'sales' => [
                'total_sales' => (int)$salesStats['total_sales'],
                'total_revenue' => (float)$salesStats['total_revenue'],
                'total_cost' => (float)$salesStats['total_cost'],
                'total_profit' => (float)$salesStats['total_profit'],
                'average_ticket' => (float)$salesStats['average_ticket'],
                'profit_growth' => 0
            ],
            'products' => [
                'total' => (int)$products['total_products'],
                'low_stock' => (int)$lowStock['low_stock_count']
            ]
        ]);
        
    } catch (Exception $e) {
        error_log("Dashboard error: " . $e->getMessage());
        Response::error('Erro ao buscar estatísticas', 500);
    }
});

// =============================================
// ROTA DE TESTE
// =============================================

Router::get('/', function() {
    Response::success([
        'message' => 'SplitSystem API',
        'version' => '1.0.0',
        'status' => 'online'
    ]);
});

Router::get('/health', function() {
    try {
        $db = Database::getInstance()->getConnection();
        $stmt = $db->query("SELECT 1");
        
        Response::success([
            'status' => 'healthy',
            'database' => 'connected'
        ]);
    } catch (Exception $e) {
        Response::error('Database connection failed', 500);
    }
});
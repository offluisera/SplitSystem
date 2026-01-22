<?php
// =============================================
// api/index.php - Entry Point
// =============================================

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/cors.php';
require_once __DIR__ . '/routes/api.php';

// Configurar CORS
handleCors();

// Processar rota
Router::dispatch();

// =============================================
// api/config/database.php
// =============================================

class Database {
    private static $instance = null;
    private $connection;
    
    private function __construct() {
        $host = getenv('DB_HOST') ?: 'localhost';
        $dbname = getenv('DB_NAME') ?: 'splitsystem';
        $user = getenv('DB_USER') ?: 'root';
        $pass = getenv('DB_PASS') ?: '';
        
        try {
            $this->connection = new PDO(
                "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
                $user,
                $pass,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]
            );
        } catch(PDOException $e) {
            error_log("Database Error: " . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Database connection failed']);
            exit;
        }
    }
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function getConnection() {
        return $this->connection;
    }
}

// =============================================
// api/config/jwt.php
// =============================================

class JWT {
    private static $secretKey;
    private static $algorithm = 'HS256';
    
    public static function init() {
        self::$secretKey = getenv('JWT_SECRET') ?: 'your-secret-key-change-in-production';
    }
    
    public static function encode($payload) {
        self::init();
        
        $header = json_encode(['typ' => 'JWT', 'alg' => self::$algorithm]);
        $payload = json_encode($payload);
        
        $base64UrlHeader = self::base64UrlEncode($header);
        $base64UrlPayload = self::base64UrlEncode($payload);
        
        $signature = hash_hmac('sha256', $base64UrlHeader . "." . $base64UrlPayload, self::$secretKey, true);
        $base64UrlSignature = self::base64UrlEncode($signature);
        
        return $base64UrlHeader . "." . $base64UrlPayload . "." . $base64UrlSignature;
    }
    
    public static function decode($jwt) {
        self::init();
        
        $tokenParts = explode('.', $jwt);
        if (count($tokenParts) !== 3) {
            return false;
        }
        
        $header = base64_decode($tokenParts[0]);
        $payload = base64_decode($tokenParts[1]);
        $signatureProvided = $tokenParts[2];
        
        $base64UrlHeader = self::base64UrlEncode($header);
        $base64UrlPayload = self::base64UrlEncode($payload);
        $signature = hash_hmac('sha256', $base64UrlHeader . "." . $base64UrlPayload, self::$secretKey, true);
        $base64UrlSignature = self::base64UrlEncode($signature);
        
        if ($base64UrlSignature !== $signatureProvided) {
            return false;
        }
        
        return json_decode($payload, true);
    }
    
    private static function base64UrlEncode($text) {
        return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($text));
    }
    
    public static function createAccessToken($userId, $companyId, $role) {
        $issuedAt = time();
        $expire = $issuedAt + 3600; // 1 hora
        
        $payload = [
            'iat' => $issuedAt,
            'exp' => $expire,
            'user_id' => $userId,
            'company_id' => $companyId,
            'role' => $role
        ];
        
        return self::encode($payload);
    }
    
    public static function createRefreshToken($userId) {
        return bin2hex(random_bytes(32));
    }
}

// =============================================
// api/config/cors.php
// =============================================

function handleCors() {
    $allowedOrigins = [
        'http://localhost:5173',
        'http://localhost:3000',
        getenv('FRONTEND_URL')
    ];
    
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    
    if (in_array($origin, $allowedOrigins)) {
        header("Access-Control-Allow-Origin: $origin");
    }
    
    header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Authorization");
    header("Access-Control-Allow-Credentials: true");
    header("Content-Type: application/json");
    
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

// =============================================
// api/utils/Response.php
// =============================================

class Response {
    public static function json($data, $statusCode = 200) {
        http_response_code($statusCode);
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }
    
    public static function success($data, $message = null) {
        self::json([
            'success' => true,
            'message' => $message,
            'data' => $data
        ]);
    }
    
    public static function error($message, $statusCode = 400, $errors = null) {
        self::json([
            'success' => false,
            'message' => $message,
            'errors' => $errors
        ], $statusCode);
    }
    
    public static function unauthorized($message = 'Unauthorized') {
        self::error($message, 401);
    }
    
    public static function forbidden($message = 'Forbidden') {
        self::error($message, 403);
    }
    
    public static function notFound($message = 'Resource not found') {
        self::error($message, 404);
    }
}

// =============================================
// api/middlewares/AuthMiddleware.php
// =============================================

class AuthMiddleware {
    public static function authenticate() {
        $headers = getallheaders();
        $authHeader = $headers['Authorization'] ?? '';
        
        if (empty($authHeader)) {
            Response::unauthorized('Token não fornecido');
        }
        
        $token = str_replace('Bearer ', '', $authHeader);
        $decoded = JWT::decode($token);
        
        if (!$decoded) {
            Response::unauthorized('Token inválido');
        }
        
        if ($decoded['exp'] < time()) {
            Response::unauthorized('Token expirado');
        }
        
        return $decoded;
    }
}

// =============================================
// api/middlewares/TenantMiddleware.php
// =============================================

class TenantMiddleware {
    public static function validateAccess($auth, $companyId) {
        if ($auth['company_id'] != $companyId) {
            Response::forbidden('Acesso negado a dados de outra empresa');
        }
    }
}

// =============================================
// api/routes/api.php
// =============================================

class Router {
    private static $routes = [];
    
    public static function post($path, $callback) {
        self::$routes['POST'][$path] = $callback;
    }
    
    public static function get($path, $callback) {
        self::$routes['GET'][$path] = $callback;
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
        $path = str_replace('/api', '', $path);
        
        if (isset(self::$routes[$method][$path])) {
            call_user_func(self::$routes[$method][$path]);
        } else {
            Response::notFound('Rota não encontrada');
        }
    }
}

// Carregar controllers
require_once __DIR__ . '/../controllers/AuthController.php';
require_once __DIR__ . '/../controllers/ProductController.php';
require_once __DIR__ . '/../controllers/SaleController.php';
require_once __DIR__ . '/../controllers/SyncController.php';

// Definir rotas
Router::post('/auth/login', [AuthController::class, 'login']);
Router::post('/auth/refresh', [AuthController::class, 'refresh']);
Router::post('/auth/logout', [AuthController::class, 'logout']);

Router::get('/products', [ProductController::class, 'index']);
Router::post('/products', [ProductController::class, 'store']);
Router::put('/products/{id}', [ProductController::class, 'update']);
Router::delete('/products/{id}', [ProductController::class, 'destroy']);

Router::post('/sales', [SaleController::class, 'store']);
Router::get('/sales', [SaleController::class, 'index']);
Router::get('/sales/daily-report', [SaleController::class, 'dailyReport']);

Router::post('/sync/sales', [SyncController::class, 'syncSales']);
Router::post('/sync/stock', [SyncController::class, 'syncStock']);

// =============================================
// api/controllers/AuthController.php
// =============================================

require_once __DIR__ . '/../utils/Response.php';
require_once __DIR__ . '/../config/jwt.php';
require_once __DIR__ . '/../config/database.php';

class AuthController {
    public static function login() {
        $data = json_decode(file_get_contents('php://input'), true);
        
        $email = $data['email'] ?? '';
        $password = $data['password'] ?? '';
        
        if (empty($email) || empty($password)) {
            Response::error('Email e senha são obrigatórios');
        }
        
        $db = Database::getInstance()->getConnection();
        
        $stmt = $db->prepare("
            SELECT u.*, c.name as company_name, c.status as company_status
            FROM users u
            INNER JOIN companies c ON u.company_id = c.id
            WHERE u.email = ? AND u.status = 'active'
        ");
        
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        
        if (!$user || !password_verify($password, $user['password'])) {
            Response::error('Credenciais inválidas', 401);
        }
        
        if ($user['company_status'] !== 'active') {
            Response::error('Empresa inativa ou suspensa', 403);
        }
        
        // Criar tokens
        $accessToken = JWT::createAccessToken($user['id'], $user['company_id'], $user['role']);
        $refreshToken = JWT::createRefreshToken($user['id']);
        
        // Salvar refresh token
        $expiresAt = date('Y-m-d H:i:s', time() + (30 * 24 * 60 * 60)); // 30 dias
        $stmt = $db->prepare("
            INSERT INTO refresh_tokens (user_id, token, expires_at)
            VALUES (?, ?, ?)
        ");
        $stmt->execute([$user['id'], $refreshToken, $expiresAt]);
        
        // Atualizar último login
        $stmt = $db->prepare("UPDATE users SET last_login = NOW() WHERE id = ?");
        $stmt->execute([$user['id']]);
        
        Response::success([
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'user' => [
                'id' => $user['id'],
                'name' => $user['name'],
                'email' => $user['email'],
                'role' => $user['role'],
                'company_id' => $user['company_id'],
                'company_name' => $user['company_name']
            ]
        ]);
    }
    
    public static function refresh() {
        $data = json_decode(file_get_contents('php://input'), true);
        $refreshToken = $data['refresh_token'] ?? '';
        
        if (empty($refreshToken)) {
            Response::error('Refresh token não fornecido');
        }
        
        $db = Database::getInstance()->getConnection();
        
        $stmt = $db->prepare("
            SELECT rt.*, u.company_id, u.role
            FROM refresh_tokens rt
            INNER JOIN users u ON rt.user_id = u.id
            WHERE rt.token = ? AND rt.expires_at > NOW()
        ");
        
        $stmt->execute([$refreshToken]);
        $tokenData = $stmt->fetch();
        
        if (!$tokenData) {
            Response::error('Refresh token inválido ou expirado', 401);
        }
        
        $newAccessToken = JWT::createAccessToken(
            $tokenData['user_id'],
            $tokenData['company_id'],
            $tokenData['role']
        );
        
        Response::success([
            'access_token' => $newAccessToken
        ]);
    }
    
    public static function logout() {
        $auth = AuthMiddleware::authenticate();
        
        $data = json_decode(file_get_contents('php://input'), true);
        $refreshToken = $data['refresh_token'] ?? '';
        
        if ($refreshToken) {
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare("DELETE FROM refresh_tokens WHERE token = ?");
            $stmt->execute([$refreshToken]);
        }
        
        Response::success(null, 'Logout realizado com sucesso');
    }
}

// =============================================
// api/.env.example
// =============================================
/*
DB_HOST=localhost
DB_NAME=splitsystem
DB_USER=root
DB_PASS=

JWT_SECRET=your-very-secret-key-change-this-in-production
FRONTEND_URL=http://localhost:5173
*/
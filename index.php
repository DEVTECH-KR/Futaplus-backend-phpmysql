<?php
// Backend/index.php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/vendor/autoload.php';

// ✅ En-têtes CORS
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: http://localhost:8081');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Credentials: true');

// ✅ IMPORTANT : gérer les requêtes prévol CORS
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    // on renvoie uniquement les headers CORS et un 200 OK
    header('Access-Control-Allow-Origin: http://localhost:8081');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Allow-Credentials: true');
    http_response_code(200);
    exit();
}

// ✅ ensuite seulement le reste de la logique
$method = $_SERVER['REQUEST_METHOD'];
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = rtrim(str_replace('/Futaplus-backend-phpmysql', '', $uri), '/');
$data = json_decode(file_get_contents('php://input'), true) ?? $_POST;
$headers = getallheaders();

if (!isset($headers['Authorization']) && isset($_SERVER['HTTP_AUTHORIZATION'])) {
    $headers['Authorization'] = $_SERVER['HTTP_AUTHORIZATION'];
}

// Log des headers (debug)
file_put_contents(__DIR__ . '/debug.log', "Method: $method, Path: $path\n", FILE_APPEND);

// Router
if (strpos($path, '/users') === 0 || strpos($path, '/user') === 0 || $path === '/register' || $path === '/login' || $path === '/update-personal' || $path === '/change-password' || $path === '/update-preferences' || $path === '/toggle-block' || $path === '/change-role' || $path === '/update-profile-image' || $path === '/reset-password' || $path === '/complete-reset-password') {
    require_once __DIR__ . '/src/controllers/UserController.php';
    $controller = new UserController();
    $controller->handleRequest($method, $path, $data, $headers);
} elseif (strpos($path, '/services') === 0 || strpos($path, '/service') === 0 || strpos($path, '/invoices') === 0 || strpos($path, '/invoice') === 0 || strpos($path, '/meters') === 0 || strpos($path, '/meter') === 0 || $path === '/dashboard/stats') {
    // AJOUT: Inclure les routes pour les factures et compteurs
    require_once __DIR__ . '/src/controllers/ServicesController.php';
    $controller = new ServicesController();
    $controller->handleRequest($method, $path, $data, $headers);
} elseif (strpos($path, '/payments') === 0 || strpos($path, '/payment') === 0) {
    require_once __DIR__ . '/src/controllers/PaymentsController.php';
    $controller = new PaymentsController();
    $controller->handleRequest($method, $path, $data, $headers);
} else {
    http_response_code(404);
    echo json_encode(['error' => 'Not found', 'uri' => $uri, 'path' => $path, 'method' => $method]);
}
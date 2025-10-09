<?php
require_once __DIR__ . '/../models/Services.php';
require_once __DIR__ . '/../models/User.php';

class ServicesController {
    private $servicesModel;

    public function __construct() {
        $this->servicesModel = new Services();
    }

    public function handleRequest($method, $path, $data, $headers) {
        $protectedPaths = ['/services', '/services/create', '/service/update', '/service/delete', '/invoices/user'];
        $adminPaths = ['/services/create', '/service/update', '/service/delete'];
        $needsAuth = in_array($path, $protectedPaths) || strpos($path, '/service/') === 0 || strpos($path, '/invoices/user') === 0 || strpos($path, '/invoice/') === 0;

        if ($needsAuth) {
            $token = null;
            if (isset($headers['Authorization'])) {
                $authHeader = $headers['Authorization'];
                if (preg_match('/Bearer\s+(\S+)/', $authHeader, $matches)) {
                    $token = $matches[1];
                }
            }
            if (!$token) {
                http_response_code(401);
                echo json_encode(['error' => 'Token required']);
                return;
            }
            $tokenData = (new User())->verifyToken($token);
            if (isset($tokenData['error'])) {
                http_response_code(401);
                echo json_encode($tokenData);
                return;
            }
            if (in_array($path, $adminPaths) && $tokenData['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['error' => 'Admin access required']);
                return;
            }
        }

        switch ($method) {
            case 'GET':
                if ($path === '/services') {
                    echo json_encode($this->servicesModel->getAllServices());
                } elseif (preg_match('/\/service\/(\d+)/', $path, $matches)) {
                    echo json_encode($this->servicesModel->getService($matches[1]));
                } elseif (preg_match('/\/services\/([^\/]+)\/invoices/', $path, $matches)) {
                    $serviceName = urldecode($matches[1]);
                    $meter = $_GET['meter'] ?? '';
                    // Si c'est le service impôts, utiliser la méthode spéciale
                    if (strpos(strtolower($serviceName), 'impot') !== false || 
                    strpos(strtolower($serviceName), 'tax') !== false) {
                    echo json_encode($this->servicesModel->getFiscalInvoices($meter));
                } else {
                    echo json_encode($this->servicesModel->getInvoicesForService($serviceName, $meter));
                }
                } elseif (preg_match('/\/invoices\/user/', $path)) {
                    echo json_encode($this->servicesModel->getInvoicesForUser($tokenData['id']));
                } elseif (preg_match('/\/service\/(\d+)\/plans/', $path, $matches)) {
                    echo json_encode($this->servicesModel->getServicePlans($matches[1]));
                } elseif (preg_match('/\/invoice\/(\d+)\/pdf/', $path, $matches)) {
                    $this->servicesModel->generateInvoicePdf($matches[1], $tokenData['id']);
                }
                break;
            case 'POST':
                if ($path === '/services') {
                    echo json_encode($this->servicesModel->createService($data));
                }
                break;
            case 'PUT':
                if (preg_match('/\/service\/(\d+)/', $path, $matches)) {
                    echo json_encode($this->servicesModel->updateService($matches[1], $data));
                }
                break;
            case 'DELETE':
                if (preg_match('/\/service\/(\d+)/', $path, $matches)) {
                    echo json_encode($this->servicesModel->deleteService($matches[1]));
                }
                break;
            default:
                http_response_code(405);
                echo json_encode(['error' => 'Method not allowed']);
        }
    }
}

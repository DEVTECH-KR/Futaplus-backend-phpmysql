<?php
require_once __DIR__ . '/../models/Services.php';
require_once __DIR__ . '/../models/User.php';

class ServicesController {
    private $servicesModel;

    public function __construct() {
        $this->servicesModel = new Services();
    }

    public function handleRequest($method, $path, $data, $headers) {
        // CORRECTION: Ajouter tous les chemins protégés
        $protectedPaths = [
            '/services', '/services/create', '/service/update', '/service/delete', 
            '/invoices/user', '/invoices/admin', '/meters', '/meter'
        ];
        
        // CORRECTION: Ajouter tous les chemins admin
        $adminPaths = [
            '/services/create', '/service/update', '/service/delete', 
            '/invoices/admin', '/meters', '/meter', '/services' 
        ];
        
        // CORRECTION: Vérification d'authentification étendue
        $needsAuth = in_array($path, $protectedPaths) || 
                    strpos($path, '/service/') === 0 || 
                    strpos($path, '/invoices/') === 0 || 
                    strpos($path, '/invoice/') === 0 ||
                    strpos($path, '/meters') === 0 || 
                    strpos($path, '/meter/') === 0;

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
            
            // CORRECTION: Vérification des droits admin pour tous les endpoints admin
            if (in_array($path, $adminPaths) && $tokenData['role'] !== 'admin') {
                http_response_code(403);
                echo json_encode(['error' => 'Admin access required']);
                return;
            }
        }

        switch ($method) {
            case 'GET':
                if ($path === '/services') {
                    // CORRECTION: Vérifier que seul l'admin peut voir tous les services
                    if ($tokenData['role'] !== 'admin') {
                        http_response_code(403);
                        echo json_encode(['error' => 'Admin access required']);
                        return;
                    }
                    echo json_encode($this->servicesModel->getAllServices());
                } elseif ($path === '/invoices/admin') {
                    // Déjà protégé par adminPaths
                    echo json_encode($this->servicesModel->getAllInvoicesForAdmin());
                } elseif (preg_match('/\/service\/(\d+)/', $path, $matches)) {
                    // CORRECTION: Autoriser l'accès aux détails d'un service pour tous les utilisateurs authentifiés
                    echo json_encode($this->servicesModel->getService($matches[1]));
                } elseif ($path === '/dashboard/stats') {
                    if ($tokenData['role'] !== 'admin') {
                        http_response_code(403);
                        echo json_encode(['error' => 'Admin access required']);
                        return;
                    }
                    echo json_encode($this->servicesModel->getDashboardStats());
                }elseif (preg_match('/\/services\/([^\/]+)\/invoices/', $path, $matches)) {
                    $serviceName = urldecode($matches[1]);
                    $meter = $_GET['meter'] ?? '';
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
                } elseif ($path === '/meters') {
                    $serviceSlug = $_GET['service'] ?? null;
                    echo json_encode($this->servicesModel->getMeters($serviceSlug));
                }
                break;
                
            case 'POST':
                if ($path === '/services') {
                    // CORRECTION: Vérification admin déjà faite dans adminPaths
                    echo json_encode($this->servicesModel->createService($data));
                } elseif ($path === '/meters') {
                    echo json_encode($this->servicesModel->createMeter($data));
                }
                break;
                
            case 'PUT':
                if (preg_match('/\/service\/(\d+)/', $path, $matches)) {
                    echo json_encode($this->servicesModel->updateService($matches[1], $data));
                } elseif (preg_match('/\/invoice\/(\d+)\/status/', $path, $matches)) {
                    echo json_encode($this->servicesModel->updateInvoiceStatus($matches[1], $data['status']));
                } elseif (preg_match('/\/meter\/(\d+)/', $path, $matches)) {
                    echo json_encode($this->servicesModel->updateMeter($matches[1], $data));
                }
                break;
                
            case 'DELETE':
                if (preg_match('/\/service\/(\d+)/', $path, $matches)) {
                    echo json_encode($this->servicesModel->deleteService($matches[1]));
                } elseif (preg_match('/\/invoice\/(\d+)/', $path, $matches)) {
                    echo json_encode($this->servicesModel->deleteInvoice($matches[1]));
                } elseif (preg_match('/\/meter\/(\d+)/', $path, $matches)) {
                    echo json_encode($this->servicesModel->deleteMeter($matches[1]));
                }
                break;
                
            default:
                http_response_code(405);
                echo json_encode(['error' => 'Method not allowed']);
        }
    }
}
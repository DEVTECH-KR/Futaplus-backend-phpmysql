<?php
require_once __DIR__ . '/../models/Payments.php';
require_once __DIR__ . '/../models/User.php'; // Ajout pour charger la classe User

class PaymentsController {
    private $paymentsModel;

    public function __construct() {
        $this->paymentsModel = new Payments();
    }

    public function handleRequest($method, $path, $data, $headers) {
        // Vérifier JWT pour tous les endpoints (protégés)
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
        $userId = $tokenData['id'];
        $isAdmin = $tokenData['role'] === 'admin';

        switch ($method) {
            case 'POST':
                if ($path === '/payment') {
                    $data['user_id'] = $userId; // Ajoute user_id du JWT
                    echo json_encode($this->paymentsModel->createPayment($data));
                }
                break;
            case 'GET':
                if ($path === '/payments') {
                    if ($isAdmin) {
                        echo json_encode($this->paymentsModel->getAllPayments());
                    } else {
                        echo json_encode($this->paymentsModel->getPaymentsForUser($userId));
                    }
                } elseif (preg_match('/\/payment\/(\d+)/', $path, $matches)) {
                    echo json_encode($this->paymentsModel->getPayment($matches[1]));
                } elseif (preg_match('/\/invoice\/(\d+)\/pdf/', $path, $matches)) {
                    $this->paymentsModel->generatePaymentPdf($matches[1], $userId);
                }
                break;
            case 'PUT':
                if (preg_match('/\/payment\/(\d+)/', $path, $matches)) {
                    if (!$isAdmin) {
                        http_response_code(403);
                        echo json_encode(['error' => 'Admin access required']);
                        return;
                    }
                    echo json_encode($this->paymentsModel->updatePayment($matches[1], $data));
                }
                break;
            case 'DELETE':
                if (preg_match('/\/payment\/(\d+)/', $path, $matches)) {
                    if (!$isAdmin) {
                        http_response_code(403);
                        echo json_encode(['error' => 'Admin access required']);
                        return;
                    }
                    echo json_encode($this->paymentsModel->deletePayment($matches[1]));
                }
                break;
            default:
                http_response_code(405);
                echo json_encode(['error' => 'Method not allowed']);
        }
    }
}
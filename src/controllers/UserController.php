<?php
$modelPath = __DIR__ . '/../models/User.php';
if (!file_exists($modelPath)) {
    die(json_encode(['error' => 'Model file not found: ' . $modelPath]));
}
require_once $modelPath;

class UserController {
    private $userModel;

    public function __construct() {
        $this->userModel = new User();
    }

    public function handleRequest($method, $path, $data, $headers) {
        // Vérifier le JWT pour les endpoints protégés
        $protectedPaths = ['/update-personal', '/change-password', '/update-preferences', '/toggle-block', '/change-role', '/users', '/update-profile-image'];
        $adminPaths = ['/toggle-block', '/change-role', '/users'];
        $needsAuth = in_array($path, $protectedPaths) || preg_match('/\/user\/(\d+)/', $path);
        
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
            $tokenData = $this->userModel->verifyToken($token);
            if (isset($tokenData['error'])) {
                http_response_code(401);
                echo json_encode($tokenData);
                return;
            }
            // Vérifier le rôle admin pour les endpoints admin
            if (in_array($path, $adminPaths) && (!isset($tokenData['role']) || $tokenData['role'] !== 'admin')) {
                http_response_code(403);
                echo json_encode(['error' => 'Admin access required']);
                return;
            }
            // Ajouter l'ID utilisateur vérifié aux données seulement pour les endpoints non-admin
            if (!in_array($path, $adminPaths)) {
                $data['id'] = $tokenData['id'];
            }
        }

        switch ($method) {
            case 'POST':
                if ($path === '/register') {
                    echo json_encode($this->userModel->register($data));
                } elseif ($path === '/login') {
                    echo json_encode($this->userModel->login($data['email'], $data['password']));
                } elseif ($path === '/change-password') {
                    echo json_encode($this->userModel->changePassword($data['id'], $data['old_password'], $data['new_password']));
                } elseif ($path === '/update-preferences') {
                    echo json_encode($this->userModel->updatePreferences($data['id'], $data['preferences']));
                } elseif ($path === '/update-personal') {
                    echo json_encode($this->userModel->updatePersonalInfo($data['id'], $data));
                } elseif ($path === '/toggle-block') {
                    echo json_encode($this->userModel->toggleBlock($data['id'], $data['is_blocked']));
                } elseif ($path === '/reset-password') {
                    echo json_encode($this->userModel->requestPasswordReset($data['email']));
                } elseif ($path === '/complete-reset-password') {
                    echo json_encode($this->userModel->resetPassword($data['token'], $data['new_password']));
                } elseif ($path === '/update-profile-image') {
                    if (!isset($_FILES['profile_image'])) {
                        http_response_code(400);
                        echo json_encode(['error' => 'No file uploaded']);
                        return;
                    }
                    echo json_encode($this->userModel->updateProfileImage($data['id'], $_FILES['profile_image']));
                }
                break;
            case 'GET':
                if ($path === '/users') {
                    echo json_encode($this->userModel->getAllUsers());
                } elseif (preg_match('/\/user\/(\d+)/', $path, $matches)) {
                    echo json_encode($this->userModel->getUser($matches[1]));
                }
                break;
            case 'DELETE':
                if (preg_match('/\/user\/(\d+)/', $path, $matches)) {
                    echo json_encode($this->userModel->deleteUser($matches[1]));
                }
                break;
            case 'PUT':
                if ($path === '/change-role') {
                    echo json_encode($this->userModel->changeRole($data['id'], $data['role']));
                }
                break;
            default:
                http_response_code(405);
                echo json_encode(['error' => 'Method not allowed']);
        }
    }
}
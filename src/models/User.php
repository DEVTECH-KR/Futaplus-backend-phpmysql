<?php
$dbPath = __DIR__ . '/../config/database.php';
if (!file_exists($dbPath)) {
    die(json_encode(['error' => 'Database file not found: ' . $dbPath]));
}
require_once $dbPath;
require_once __DIR__ . '/../../vendor/autoload.php';
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Dotenv\Dotenv;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Charger le fichier .env
$dotenv = Dotenv::createImmutable(__DIR__ . '/../../');
$dotenv->load();

class User {
    private $db;
    private $jwtSecret;

    public function __construct() {
        $this->db = Database::getInstance();
        $this->jwtSecret = $_ENV['JWT_SECRET'] ?? 'b6aba3a2e05b4f8e19aea18bb9dc8f86076a472fe48e0464c26121442fa3dfc0';
    }

    public function register($data) {
        if ($this->emailExists($data['email'])) {
            return ['error' => 'Email already exists'];
        }

        // Déterminer le rôle (par défaut 'user')
        $role = $data['role'] ?? 'client';
        $allowedRoles = ['admin', 'agent', 'client'];
        if (!in_array($role, $allowedRoles)) {
            $role = 'client';
        }
    
        $hashedPassword = password_hash($data['password'], PASSWORD_DEFAULT);
        $stmt = $this->db->prepare("INSERT INTO users (email, password, first_name, last_name, address, phone, role) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $data['email'], 
            $hashedPassword, 
            $data['first_name'], 
            $data['last_name'], 
            $data['address'], 
            $data['phone'], 
            $role
        ]);
        return ['success' => 'User registered', 'id' => $this->db->lastInsertId()];
    }

    public function login($email, $password) {
        $stmt = $this->db->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if ($user && password_verify($password, $user['password']) && !$user['is_blocked']) {
            $iat = time();
            $exp = $iat + 86400; // 24 heures
            $payload = [
                'iss' => $_ENV['APP_URL'] ?? 'http://localhost:8000',
                'sub' => $user['id'],
                'iat' => $iat,
                'exp' => $exp
            ];
            // Log des timestamps pour débogage
            file_put_contents(__DIR__ . '/../../debug.log', "Login - iat: $iat, exp: $exp\n", FILE_APPEND);
            $jwt = JWT::encode($payload, $this->jwtSecret, 'HS256');
            unset($user['password']);
            return ['success' => 'Login successful', 'user' => $user, 'token' => $jwt];
        }
        return ['error' => 'Invalid credentials or blocked'];
    }

    public function verifyToken($token) {
        try {
            $decoded = JWT::decode($token, new Key($this->jwtSecret, 'HS256'));
            // Log pour débogage
            file_put_contents(__DIR__ . '/../../debug.log', "VerifyToken - Token decoded: " . json_encode($decoded, JSON_PRETTY_PRINT) . "\n", FILE_APPEND);
            $stmt = $this->db->prepare("SELECT id, role, is_blocked FROM users WHERE id = ?");
            $stmt->execute([$decoded->sub]);
            $user = $stmt->fetch();
            if ($user && !$user['is_blocked']) {
                return ['id' => $decoded->sub, 'role' => $user['role']];
            }
            return ['error' => 'User not found or blocked'];
        } catch (\Exception $e) {
            file_put_contents(__DIR__ . '/../../debug.log', "VerifyToken - Error: " . $e->getMessage() . "\n", FILE_APPEND);
            return ['error' => 'Invalid token: ' . $e->getMessage()];
        }
    }

    public function updateProfileImage($id, $file) {
        // Vérifier si l'utilisateur existe
        $stmt = $this->db->prepare("SELECT id FROM users WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            return ['error' => 'User not found'];
        }

        // Vérifier le fichier
        if (!isset($file['name']) || $file['error'] !== UPLOAD_ERR_OK) {
            return ['error' => 'Invalid file upload'];
        }

        // Vérifier le type et la taille du fichier (max 5MB, formats: jpg, png)
        $allowedTypes = ['image/jpeg', 'image/png'];
        $maxSize = 5 * 1024 * 1024; // 5MB
        if (!in_array($file['type'], $allowedTypes) || $file['size'] > $maxSize) {
            return ['error' => 'Invalid file type or size. Use JPG/PNG, max 5MB.'];
        }

        // Créer le dossier uploads/profiles s'il n'existe pas
        $uploadDir = __DIR__ . '/../../uploads/profiles/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        // Générer un nom de fichier unique
        $fileExtension = pathinfo($file['name'], PATHINFO_EXTENSION);
        $fileName = 'user_' . $id . '_' . time() . '.' . $fileExtension;
        $filePath = $uploadDir . $fileName;
        $fileUrl = '/Uploads/profiles/' . $fileName;

        // Déplacer le fichier
        if (!move_uploaded_file($file['tmp_name'], $filePath)) {
            return ['error' => 'Failed to upload file'];
        }

        // Mettre à jour la base de données
        $stmt = $this->db->prepare("UPDATE users SET profile_image = ? WHERE id = ?");
        $stmt->execute([$fileUrl, $id]);

        return ['success' => 'Profile image updated', 'profile_image' => $fileUrl];
    }

    public function updatePersonalInfo($id, $data) {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            return ['error' => 'User not found'];
        }
        $stmt = $this->db->prepare("UPDATE users SET first_name = ?, last_name = ?, address = ?, phone = ? WHERE id = ?");
        $stmt->execute([$data['first_name'], $data['last_name'], $data['address'], $data['phone'], $id]);
        return ['success' => 'Personal info updated'];
    }

    public function updatePreferences($id, $preferences) {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            return ['error' => 'User not found'];
        }
        $stmt = $this->db->prepare("UPDATE users SET preferences = ? WHERE id = ?");
        $stmt->execute([json_encode($preferences), $id]);
        return ['success' => 'Preferences updated'];
    }

    public function changePassword($id, $oldPassword, $newPassword) {
        $stmt = $this->db->prepare("SELECT password FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $user = $stmt->fetch();
        if ($user && password_verify($oldPassword, $user['password'])) {
            $hashedNew = password_hash($newPassword, PASSWORD_DEFAULT);
            $stmt = $this->db->prepare("UPDATE users SET password = ? WHERE id = ?");
            $stmt->execute([$hashedNew, $id]);
            return ['success' => 'Password changed'];
        }
        return ['error' => 'Invalid old password or user not found'];
    }

    public function getUser($id) {
        file_put_contents(__DIR__ . '/../../debug.log', "getUser called with id: $id\n", FILE_APPEND);
        $stmt = $this->db->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user) {
            unset($user['password']);
            if ($user['preferences']) {
                $user['preferences'] = json_decode($user['preferences'], true);
            }
            file_put_contents(__DIR__ . '/../../debug.log', "getUser result for id $id: " . json_encode($user, JSON_PRETTY_PRINT) . "\n", FILE_APPEND);
            return $user;
        }
        file_put_contents(__DIR__ . '/../../debug.log', "User not found for id: $id\n", FILE_APPEND);
        return ['error' => 'User not found'];
    }

    public function getAllUsers() {
        $stmt = $this->db->query("SELECT * FROM users");
        return $stmt->fetchAll();
    }

    public function deleteUser($id) {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            return ['error' => 'User not found'];
        }
        $stmt = $this->db->prepare("DELETE FROM users WHERE id = ?");
        $stmt->execute([$id]);
        return ['success' => 'User deleted'];
    }

    public function changeRole($id, $role) {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            return ['error' => 'User not found'];
        }
        $stmt = $this->db->prepare("UPDATE users SET role = ? WHERE id = ?");
        $stmt->execute([$role, $id]);
        return ['success' => 'Role updated'];
    }

    public function toggleBlock($id, $isBlocked) {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            return ['error' => 'User not found'];
        }
        $stmt = $this->db->prepare("UPDATE users SET is_blocked = ? WHERE id = ?");
        $stmt->execute([$isBlocked, $id]);
        return ['success' => 'User block status updated'];
    }

    public function requestPasswordReset($email) {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE email = ? AND is_blocked = 0");
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if (!$user) {
            return ['error' => 'User not found or blocked'];
        }

        // Générer un token de réinitialisation
        $resetToken = bin2hex(random_bytes(32));
        $expiresAt = time() + 3600; // Expire dans 1 heure

        // Stocker le token dans la table reset_tokens
        $stmt = $this->db->prepare("INSERT INTO reset_tokens (user_id, token, expires_at) VALUES (?, ?, ?)");
        $stmt->execute([$user['id'], $resetToken, $expiresAt]);

        // Charger le template d'email
        $templatePath = __DIR__ . '/../../templates/reset_password_email.html';
        if (!file_exists($templatePath)) {
            file_put_contents(__DIR__ . '/../../debug.log', "Template not found: $templatePath\n", FILE_APPEND);
            return ['error' => 'Email template not found'];
        }
        $template = file_get_contents($templatePath);

        // Générer le lien de réinitialisation
        $resetLink = ($_ENV['APP_URL'] ?? 'http://localhost:8080') . '/reset-password?token=' . $resetToken;
        $emailBody = str_replace('{{reset_link}}', $resetLink, $template);

        // Configurer PHPMailer
        $mail = new PHPMailer(true);
        try {
            // Configuration du serveur SMTP
            $mail->isSMTP();
            $mail->Host = $_ENV['SMTP_HOST'] ?? 'smtp.gmail.com';
            $mail->SMTPAuth = true;
            $mail->Username = $_ENV['SMTP_USER'] ?? 'barakaalain76@gmail.com';
            $mail->Password = $_ENV['SMTP_PASS'] ?? 'loukxbllmskotczr';
            $mail->SMTPSecure = $_ENV['SMTP_SECURE'] === 'true' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port = $_ENV['SMTP_PORT'] ?? 465;

            // Destinataire
            $mail->setFrom('no-reply@futa.com', 'FuTa+');
            $mail->addAddress($email);

            // Contenu
            $mail->isHTML(true);
            $mail->Subject = 'Réinitialisation de votre mot de passe FuTa+';
            $mail->Body = $emailBody;
            $mail->AltBody = "Vous avez demandé à réinitialiser votre mot de passe. Cliquez ici pour créer un nouveau mot de passe : $resetLink\nCe lien expire dans 1 heure.";

            // Envoyer l'email
            $mail->send();
            file_put_contents(__DIR__ . '/../../debug.log', "Password reset email sent to: $email\n", FILE_APPEND);
            return ['success' => 'Password reset link sent'];
        } catch (Exception $e) {
            file_put_contents(__DIR__ . '/../../debug.log', "Failed to send reset email: {$mail->ErrorInfo}\n", FILE_APPEND);
            return ['error' => 'Failed to send reset email: ' . $mail->ErrorInfo];
        }
    }

    public function resetPassword($token, $newPassword) {
        // Extraire le token si une URL complète est fournie
        $parsedToken = $token;
        if (strpos($token, 'token=') !== false) {
            $urlParts = parse_url($token);
            if (isset($urlParts['query'])) {
                parse_str($urlParts['query'], $queryParams);
                $parsedToken = $queryParams['token'] ?? $token;
            }
        }

        // Log pour débogage
        file_put_contents(__DIR__ . '/../../debug.log', "ResetPassword - Received token: $token, Parsed token: $parsedToken\n", FILE_APPEND);
        
        // Vérifier le token
        $stmt = $this->db->prepare("SELECT user_id, expires_at FROM reset_tokens WHERE token = ?");
        $stmt->execute([$parsedToken]);
        $resetToken = $stmt->fetch();
        if (!$resetToken || $resetToken['expires_at'] < time()) {
            file_put_contents(__DIR__ . '/../../debug.log', "ResetPassword - Invalid or expired token: " . json_encode($resetToken, JSON_PRETTY_PRINT) . "\n", FILE_APPEND);
            return ['error' => 'Invalid or expired reset token'];
        }

        // Mettre à jour le mot de passe
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmt = $this->db->prepare("UPDATE users SET password = ? WHERE id = ?");
        $stmt->execute([$hashedPassword, $resetToken['user_id']]);

        // Supprimer le token utilisé
        $stmt = $this->db->prepare("DELETE FROM reset_tokens WHERE token = ?");
        $stmt->execute([$parsedToken]);

        return ['success' => 'Password reset successfully'];
    }

    private function emailExists($email) {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
        $stmt->execute([$email]);
        return $stmt->fetchColumn() > 0;
    }
}
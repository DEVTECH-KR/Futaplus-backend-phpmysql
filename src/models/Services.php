<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/User.php';

use Dompdf\Dompdf;

class Services {
    private $db;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    // Valider les données d'un service
    private function validateServiceData($data) {
        $errors = [];

        if (empty($data['name'])) {
            $errors[] = 'Name is required';
        } elseif (strlen($data['name']) > 100) {
            $errors[] = 'Name must be 100 characters or less';
        } elseif (!preg_match('/^[a-zA-ZÀ-ÿ\s]+$/u', $data['name'])) {
            $errors[] = 'Name must contain only letters and spaces';
        }

        if (empty($data['description'])) {
            $errors[] = 'Description is required';
        } elseif (strlen($data['description']) > 255) {
            $errors[] = 'Description must be 255 characters or less';
        }

        if (!empty($data['category']) && strlen($data['category']) > 100) {
            $errors[] = 'Category must be 100 characters or less';
        }

        if (!empty($data['image']) && strlen($data['image']) > 255) {
            $errors[] = 'Image path must be 255 characters or less';
        }

        if (!empty($data['slug']) && strlen($data['slug']) > 100) {
            $errors[] = 'Slug must be 100 characters or less';
        }

        if (!empty($data['type']) && !in_array($data['type'], ['prepaid', 'postpaid'])) {
            $errors[] = 'Type must be prepaid or postpaid';
        }

        if (!empty($data['plans']) && !is_array($data['plans'])) {
            $errors[] = 'Plans must be a valid JSON array';
        }

        return $errors;
    }

    // Vérifier si le nom du service existe déjà
    private function serviceNameExists($name, $excludeId = null) {
        $query = "SELECT COUNT(*) FROM services WHERE LOWER(name) = LOWER(?)";
        $params = [strtolower($name)];
        if ($excludeId) {
            $query .= " AND id != ?";
            $params[] = $excludeId;
        }
        $stmt = $this->db->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchColumn() > 0;
    }

    // Lister tous les services
    public function getAllServices() {
        $stmt = $this->db->query("SELECT id, name, description, category, image, slug, type, plans FROM services");
        $services = $stmt->fetchAll();
        foreach ($services as &$service) {
            if ($service['plans']) {
                $service['plans'] = json_decode($service['plans'], true);
            }
        }
        return $services;
    }

    // Détail d'un service
    public function getService($id) {
        if (!is_numeric($id) || $id <= 0) {
            return ['error' => 'Invalid service ID'];
        }
        $stmt = $this->db->prepare("SELECT id, name, description, category, image, slug, type, plans FROM services WHERE id = ?");
        $stmt->execute([$id]);
        $service = $stmt->fetch();
        if ($service) {
            if ($service['plans']) {
                $service['plans'] = json_decode($service['plans'], true);
            }
            return $service;
        }
        return ['error' => 'Service not found'];
    }

    // Récupérer les plans d'un service
    public function getServicePlans($id) {
        if (!is_numeric($id) || $id <= 0) {
            return ['error' => 'Invalid service ID'];
        }
        $stmt = $this->db->prepare("SELECT plans FROM services WHERE id = ?");
        $stmt->execute([$id]);
        $service = $stmt->fetch();
        if ($service && $service['plans']) {
            return json_decode($service['plans'], true);
        }
        return ['error' => 'No plans found for this service'];
    }

    // Créer un service (admin)
    public function createService($data) {
        $errors = $this->validateServiceData($data);
        if (!empty($errors)) {
            http_response_code(400);
            return ['error' => implode(', ', $errors)];
        }

        if ($this->serviceNameExists($data['name'])) {
            http_response_code(400);
            return ['error' => 'Service name already exists'];
        }

        $plansJson = null;
    if (!empty($data['plans']) && is_array($data['plans'])) {
        $plansJson = json_encode($data['plans']);
    }
    
        $stmt = $this->db->prepare("INSERT INTO services (name, description, category, image, slug, type, plans) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $data['name'],
            $data['description'],
            $data['category'] ?? null,
            $data['image'] ?? null,
            $data['slug'] ?? $this->generateSlug($data['name']),
            $data['type'] ?? 'postpaid',
            $plansJson
        ]);
        return ['success' => 'Service created', 'id' => $this->db->lastInsertId()];
    }

    // Modifier un service (admin)
    public function updateService($id, $data) {
        if (!is_numeric($id) || $id <= 0) {
            http_response_code(400);
            return ['error' => 'Invalid service ID'];
        }

        $errors = $this->validateServiceData($data);
        if (!empty($errors)) {
            http_response_code(400);
            return ['error' => implode(', ', $errors)];
        }

        

        if ($this->serviceNameExists($data['name'], $id)) {
            http_response_code(400);
            return ['error' => 'Service name already exists'];
        }

        $plansJson = null;
        if (!empty($data['plans']) && is_array($data['plans'])) {
            $plansJson = json_encode($data['plans']);
        }

        $stmt = $this->db->prepare("UPDATE services SET name = ?, description = ?, category = ?, image = ?, slug = ?, type = ?, plans = ? WHERE id = ?");
        $stmt->execute([
            $data['name'],
            $data['description'],
            $data['category'] ?? null,
            $data['image'] ?? null,
            $data['slug'] ?? $this->generateSlug($data['name']),
            $data['type'] ?? 'postpaid',
            $plansJson,
            $id
        ]);
        return ['success' => 'Service updated'];
    }

    // Supprimer un service (admin)
    public function deleteService($id) {
        if (!is_numeric($id) || $id <= 0) {
            http_response_code(400);
            return ['error' => 'Invalid service ID'];
        }
        $stmt = $this->db->prepare("DELETE FROM services WHERE id = ?");
        $stmt->execute([$id]);
        return ['success' => 'Service deleted'];
    }

    // Récupérer factures impayées pour un service
    public function getInvoicesForService($serviceName, $meterNumber) {
        if (empty($serviceName)) {
            http_response_code(400);
            return ['error' => 'Service name is required'];
        }
        if (empty($meterNumber)) {
            http_response_code(400);
            return ['error' => 'Meter number is required'];
        }
        if (!preg_match('/^[a-zA-Z0-9\-]+$/', $meterNumber)) {
            http_response_code(400);
            return ['error' => 'Invalid meter number format'];
        }

        $stmt = $this->db->prepare("SELECT id FROM services WHERE LOWER(name) LIKE LOWER(?)");
        $stmt->execute(['%' . $serviceName . '%']);
        $service = $stmt->fetch();
        if (!$service) {
            http_response_code(404);
            return ['error' => 'Service not found'];
        }

        $stmt = $this->db->prepare("SELECT id, month, amount FROM invoices WHERE service_id = ? AND meter_number = ? AND status = 'unpaid'");
        $stmt->execute([$service['id'], $meterNumber]);
        $invoices = $stmt->fetchAll();
        if (empty($invoices)) {
            http_response_code(404);
            return ['error' => 'No unpaid invoices found'];
        }
        return $invoices;
    }

    // Récupérer factures pour un utilisateur avec nom et prénom
    public function getInvoicesForUser($userId) {
        if (!is_numeric($userId) || $userId <= 0) {
            http_response_code(400);
            return ['error' => 'Invalid user ID'];
        }

        $stmt = $this->db->prepare("
            SELECT 
                i.id, 
                i.month, 
                i.amount, 
                i.status, 
                i.meter_number, 
                i.payment_id, 
                s.name AS service, 
                s.slug AS service_slug,
                u.first_name,
                u.last_name
            FROM invoices i
            JOIN services s ON i.service_id = s.id
            JOIN users u ON i.user_id = u.id
            WHERE i.user_id = ?
        ");

        $stmt->execute([$userId]);
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($invoices)) {
            http_response_code(404);
            return ['error' => 'No invoices found for user'];
        }

        return $invoices;
    }

    public function getAllInvoicesForAdmin() {
        $stmt = $this->db->prepare("
            SELECT 
                i.id, 
                i.month, 
                i.amount, 
                i.status, 
                i.meter_number, 
                i.payment_id, 
                i.created_at,
                s.name AS service, 
                s.slug AS service_slug,
                u.first_name,
                u.last_name,
                u.email
            FROM invoices i
            JOIN services s ON i.service_id = s.id
            JOIN users u ON i.user_id = u.id
            ORDER BY i.created_at DESC
        ");
        $stmt->execute();
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // S'assurer que les montants sont bien des nombres
        foreach ($invoices as &$invoice) {
            $invoice['amount'] = floatval($invoice['amount']);
        }
        
        return $invoices;
    }

    // Générer PDF pour une facture (unpaid invoice)
    public function generateInvoicePdf($id, $userId) {
        $stmt = $this->db->prepare("SELECT i.*, s.name AS service_name FROM invoices i JOIN services s ON i.service_id = s.id WHERE i.id = ? AND i.user_id = ? AND i.status = 'unpaid'");
        $stmt->execute([$id, $userId]);
        $invoice = $stmt->fetch();
        if (!$invoice) {
            file_put_contents(__DIR__ . '/../../debug.log', "Invoice not found for invoiceId: $id, userId: $userId\n", FILE_APPEND);
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Invoice not found or not accessible']);
            exit;
        }

        $userModel = new User();
        $user = $userModel->getUser($userId);

        file_put_contents(__DIR__ . '/../../debug.log', "User data for userId $userId: " . json_encode($user, JSON_PRETTY_PRINT) . "\n", FILE_APPEND);
        file_put_contents(__DIR__ . '/../../debug.log', "Invoice data for invoiceId $id: " . json_encode($invoice, JSON_PRETTY_PRINT) . "\n", FILE_APPEND);

        // Charger le template HTML
        $template = file_get_contents(__DIR__ . '/../../templates/invoice.html');
        file_put_contents(__DIR__ . '/../../debug.log', "Attempting to load template from: " . __DIR__ . '/../../templates/invoice.html' . "\n", FILE_APPEND);
        if ($template === false) {
            file_put_contents(__DIR__ . '/../../debug.log', "Template not found for invoiceId: $id, userId: $userId\n", FILE_APPEND);
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Failed to load invoice template']);
            exit;
        }

        // Remplacer les placeholders
        $html = str_replace(
            ['{id}', '{first_name}', '{last_name}', '{address}', '{phone}', '{service_name}', '{month}', '{meter_number}', '{amount}'],
            [$id, htmlspecialchars($user['first_name']), htmlspecialchars($user['last_name']), htmlspecialchars($user['address'] ?? 'N/A'), htmlspecialchars($user['phone'] ?? 'N/A'), htmlspecialchars($invoice['service_name']), htmlspecialchars($invoice['month']), htmlspecialchars($invoice['meter_number'] ?? 'N/A'), htmlspecialchars($invoice['amount'])],
            $template
        );

        $dompdf = new Dompdf();
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $dompdf->stream("invoice_{$id}.pdf", ['Attachment' => true]);
        exit;
    }

    // Dans Services.php - Ajouter cette méthode
    public function getFiscalInvoices($nif) {
        if (empty($nif)) {
            http_response_code(400);
            return ['error' => 'NIF is required'];
        }
        
        // Trouver le service Impôts
        $stmt = $this->db->prepare("SELECT id FROM services WHERE slug = 'impots' OR name LIKE '%impôt%' OR name LIKE '%tax%'");
        $stmt->execute();
        $service = $stmt->fetch();
        
        if (!$service) {
            http_response_code(404);
            return ['error' => 'Fiscal service not found'];
        }
        
        // Récupérer les déclarations impayées pour ce NIF
        $stmt = $this->db->prepare("
            SELECT id, month, amount, description, status, created_at 
            FROM invoices 
            WHERE service_id = ? AND meter_number = ? AND status = 'unpaid'
            ORDER BY month DESC
        ");
        $stmt->execute([$service['id'], $nif]);
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($invoices)) {
            http_response_code(404);
            return ['error' => 'No unpaid fiscal declarations found'];
        }
        
        return $invoices;
    }

    // Metter management
    // Dans Services.php - Ajouter cette méthode
    public function getMeters($serviceSlug = null) {
        $query = "
            SELECT m.*, u.first_name, u.last_name, s.name as service_name, s.slug as service_slug
            FROM meters m
            JOIN users u ON m.user_id = u.id
            JOIN services s ON m.service_id = s.id
            WHERE 1=1
        ";
        
        $params = [];
        
        if ($serviceSlug) {
            $query .= " AND s.slug = ?";
            $params[] = $serviceSlug;
        }
        
        $query .= " ORDER BY m.created_at DESC";
        
        $stmt = $this->db->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createMeter($data) {
        $errors = [];
        
        if (empty($data['number'])) {
            $errors[] = 'Meter number is required';
        }
        if (empty($data['user_id'])) {
            $errors[] = 'User ID is required';
        }
        if (empty($data['service_id'])) {
            $errors[] = 'Service ID is required';
        }
        
        if (!empty($errors)) {
            http_response_code(400);
            return ['error' => implode(', ', $errors)];
        }
        
        // Vérifier si le compteur existe déjà
        $stmt = $this->db->prepare("SELECT id FROM meters WHERE number = ? AND service_id = ?");
        $stmt->execute([$data['number'], $data['service_id']]);
        if ($stmt->fetch()) {
            http_response_code(400);
            return ['error' => 'Meter number already exists for this service'];
        }
        
        $stmt = $this->db->prepare("
            INSERT INTO meters (number, user_id, service_id, status, created_at, updated_at) 
            VALUES (?, ?, ?, 'Actif', NOW(), NOW())
        ");
        $stmt->execute([
            $data['number'],
            $data['user_id'],
            $data['service_id']
        ]);
        
        return ['success' => 'Meter created', 'id' => $this->db->lastInsertId()];
    }

    public function updateMeter($id, $data) {
        if (!is_numeric($id) || $id <= 0) {
            http_response_code(400);
            return ['error' => 'Invalid meter ID'];
        }
        
        $allowedFields = ['number', 'status'];
        $updates = [];
        $params = [];
        
        foreach ($allowedFields as $field) {
            if (isset($data[$field])) {
                $updates[] = "$field = ?";
                $params[] = $data[$field];
            }
        }
        
        if (empty($updates)) {
            http_response_code(400);
            return ['error' => 'No valid fields to update'];
        }
        
        $updates[] = "updated_at = NOW()";
        $params[] = $id;
        
        $stmt = $this->db->prepare("UPDATE meters SET " . implode(', ', $updates) . " WHERE id = ?");
        $stmt->execute($params);
        
        return ['success' => 'Meter updated'];
    }

    public function updateInvoiceStatus($id, $status) {
        if (!is_numeric($id) || $id <= 0) {
            http_response_code(400);
            return ['error' => 'Invalid invoice ID'];
        }
        
        $allowedStatuses = ['paid', 'unpaid'];
        if (!in_array($status, $allowedStatuses)) {
            http_response_code(400);
            return ['error' => 'Invalid status. Must be: ' . implode(', ', $allowedStatuses)];
        }
        
        $stmt = $this->db->prepare("UPDATE invoices SET status = ? WHERE id = ?");
        $stmt->execute([$status, $id]);
        
        return ['success' => 'Invoice status updated'];
    }

    public function deleteMeter($id) {
        if (!is_numeric($id) || $id <= 0) {
            http_response_code(400);
            return ['error' => 'Invalid meter ID'];
        }
        
        $stmt = $this->db->prepare("DELETE FROM meters WHERE id = ?");
        $stmt->execute([$id]);
        
        return ['success' => 'Meter deleted'];
    }

    public function deleteInvoice($id) {
        if (!is_numeric($id) || $id <= 0) {
            http_response_code(400);
            return ['error' => 'Invalid invoice ID'];
        }
        
        // Vérifier si la facture est déjà payée
        $stmt = $this->db->prepare("SELECT status, payment_id FROM invoices WHERE id = ?");
        $stmt->execute([$id]);
        $invoice = $stmt->fetch();
        
        if (!$invoice) {
            http_response_code(404);
            return ['error' => 'Invoice not found'];
        }
        
        if ($invoice['status'] === 'paid' && $invoice['payment_id']) {
            http_response_code(400);
            return ['error' => 'Cannot delete paid invoice'];
        }
        
        $stmt = $this->db->prepare("DELETE FROM invoices WHERE id = ?");
        $stmt->execute([$id]);
        
        return ['success' => 'Invoice deleted'];
    }

    private function generateSlug($name) {
        return strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $name)));
    }

    // Dans Services.php - Ajouter cette méthode
public function getDashboardStats() {
    // Nombre total d'utilisateurs
    $stmt = $this->db->query("SELECT COUNT(*) as total_users FROM users");
    $totalUsers = $stmt->fetch()['total_users'];
    
    // Nombre total de services
    $stmt = $this->db->query("SELECT COUNT(*) as total_services, SUM(is_active) as active_services FROM services");
    $services = $stmt->fetch();
    
    // Statistiques des paiements
    $stmt = $this->db->query("
        SELECT 
            COUNT(*) as total_payments,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_payments,
            SUM(CASE WHEN status = 'completed' THEN amount ELSE 0 END) as total_revenue
        FROM payments
    ");
    $payments = $stmt->fetch();
    
    return [
        'totalUsers' => (int)$totalUsers,
        'totalServices' => (int)$services['total_services'],
        'activeServices' => (int)$services['active_services'],
        'totalPayments' => (int)$payments['total_payments'],
        'pendingPayments' => (int)$payments['pending_payments'],
        'totalRevenue' => (float)$payments['total_revenue']
    ];
}
}

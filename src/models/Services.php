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

        $stmt = $this->db->prepare("INSERT INTO services (name, description, category, image, slug, type, plans) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $data['name'],
            $data['description'],
            $data['category'] ?? null,
            $data['image'] ?? null,
            $data['slug'] ?? null,
            $data['type'] ?? 'postpaid',
            !empty($data['plans']) ? json_encode($data['plans']) : null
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

        $stmt = $this->db->prepare("UPDATE services SET name = ?, description = ?, category = ?, image = ?, slug = ?, type = ?, plans = ? WHERE id = ?");
        $stmt->execute([
            $data['name'],
            $data['description'],
            $data['category'] ?? null,
            $data['image'] ?? null,
            $data['slug'] ?? null,
            $data['type'] ?? 'postpaid',
            !empty($data['plans']) ? json_encode($data['plans']) : null,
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
}

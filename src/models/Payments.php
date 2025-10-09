<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/User.php';

use Dompdf\Dompdf;

class Payments {
    private $db;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    // Générer un token pour les services prepaid
    private function generateToken($length = 12) {
        return substr(str_shuffle('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'), 0, $length);
    }

    // Valider les données d'un paiement
    private function validatePaymentData($data) {
        $errors = [];
        $allowedMethods = ['Airtel Money','Orange Money','Lumicash','Cashtel','Autre'];

        if (empty($data['service_id']) || !is_numeric($data['service_id']) || $data['service_id'] <= 0) {
            $errors[] = 'Valid service ID is required';
        }
        if (isset($data['invoice_numbers']) && !empty($data['invoice_numbers'])) {
            if (!is_array($data['invoice_numbers']) || !array_reduce($data['invoice_numbers'], fn($carry, $inv) => $carry && is_numeric($inv) && $inv > 0, true)) {
                $errors[] = 'Invoice numbers must be an array of valid IDs';
            }
        } elseif (empty($data['amount']) || !is_numeric($data['amount']) || $data['amount'] <= 0) {
            $errors[] = 'Valid amount is required for prepayment';
        }
        if (empty($data['payment_method']) || !in_array($data['payment_method'], $allowedMethods)) {
            $errors[] = 'Payment method must be one of: ' . implode(', ', $allowedMethods);
        }
        if (empty($data['phone_number'])) {
            $errors[] = 'Phone number is required';
        }
        if (empty($data['pin'])) {
            $errors[] = 'PIN is required';
        }
        if (isset($data['plan']) && !is_string($data['plan'])) {
            $errors[] = 'Plan must be a string';
        }

        return $errors;
    }

    // Créer un paiement (utilisateur authentifié)
    // public function createPayment($data) {
    //     $errors = $this->validatePaymentData($data);
    //     if (!empty($errors)) {
    //         http_response_code(400);
    //         return ['error' => implode(', ', $errors)];
    //     }

    //     // Vérifier si service_id existe et récupérer son type
    //     $stmt = $this->db->prepare("SELECT id, type, plans FROM services WHERE id = ?");
    //     $stmt->execute([$data['service_id']]);
    //     $service = $stmt->fetch();
    //     if (!$service) {
    //         http_response_code(404);
    //         return ['error' => 'Service not found'];
    //     }

    //     $token = null;
    //     $totalAmount = 0;

    //     if ($service['type'] === 'postpaid' && !empty($data['invoice_numbers'])) {
    //         // Paiement postpaid (ex: Regideso)
    //         foreach ($data['invoice_numbers'] as $invoiceId) {
    //             $stmt = $this->db->prepare("SELECT id, amount FROM invoices WHERE id = ? AND service_id = ? AND status = 'unpaid'");
    //             $stmt->execute([$invoiceId, $data['service_id']]);
    //             $invoice = $stmt->fetch();
    //             if (!$invoice) {
    //                 http_response_code(404);
    //                 return ['error' => "Invoice $invoiceId not found or already paid"];
    //             }
    //             $totalAmount += $invoice['amount'];
    //         }
    //     } elseif ($service['type'] === 'prepaid') {
    //         // Paiement prepaid (ex: CashPower, Internet, TV)
    //         $totalAmount = $data['amount'];
    //         if (!empty($data['plan']) && $service['plans']) {
    //             $plans = json_decode($service['plans'], true);
    //             $selectedPlan = array_filter($plans, fn($p) => $p['name'] === $data['plan']);
    //             if (empty($selectedPlan)) {
    //                 http_response_code(400);
    //                 return ['error' => 'Invalid plan selected'];
    //             }
    //             $totalAmount = reset($selectedPlan)['price'];
    //         }
    //         // Générer un token pour les services prepaid (ex: CashPower)
    //         $token = $this->generateToken();
    //     } else {
    //         http_response_code(400);
    //         return ['error' => 'Invalid payment type or missing invoice numbers'];
    //     }

    //     // Insérer le paiement
    //     $stmt = $this->db->prepare("
    //         INSERT INTO payments (user_id, service_id, invoice_number, amount, payment_method, phone_number, status, token, plan)
    //         VALUES (?, ?, ?, ?, ?, ?, 'completed', ?, ?)
    //     ");

    //     $stmt->execute([
    //         $data['user_id'],
    //         $data['service_id'],
    //         !empty($data['invoice_numbers']) ? implode(',', $data['invoice_numbers']) : null,
    //         $totalAmount,
    //         $data['payment_method'],
    //         $data['phone_number'],
    //         $token,
    //         $data['plan'] ?? null
    //     ]);

    //     $paymentId = $this->db->lastInsertId();

    //     // --- ⚡ Mettre à jour le token et le plan si c'est un service prepaid ---
    //     if ($service['type'] === 'prepaid') {
    //         $stmt = $this->db->prepare("UPDATE payments SET token = ?, plan = ? WHERE id = ?");
    //         $stmt->execute([$token, $data['plan'] ?? null, $paymentId]);
    //     }

    //     return ['success' => 'Payment completed', 'id' => $paymentId, 'token' => $token];
    // }

    public function createPayment($data) {
        // 1️⃣ Valider les données
        $errors = $this->validatePaymentData($data);
        if (!empty($errors)) {
            http_response_code(400);
            return ['error' => implode(', ', $errors)];
        }
    
        // 2️⃣ Vérifier si service_id existe
        $stmt = $this->db->prepare("SELECT id, name, type, plans FROM services WHERE id = ?");
        $stmt->execute([$data['service_id']]);
        $service = $stmt->fetch();
        if (!$service) {
            http_response_code(404);
            return ['error' => 'Service not found'];
        }
    
        // 3️⃣ Initialisation
        $totalAmount = 0;
        $token = $this->generateToken();
        $selectedPlan = ['name' => 'N/A', 'price' => 0];
    
        // 4️⃣ Calcul du montant et plan - CORRECTION ICI
        if ($service['type'] === 'postpaid' && !empty($data['invoice_numbers'])) {
            // Paiement postpaid avec factures (ex: Regideso)
            foreach ($data['invoice_numbers'] as $invoiceId) {
                $stmt = $this->db->prepare("SELECT id, amount FROM invoices WHERE id = ? AND service_id = ? AND status = 'unpaid'");
                $stmt->execute([$invoiceId, $data['service_id']]);
                $invoice = $stmt->fetch();
                if (!$invoice) {
                    http_response_code(404);
                    return ['error' => "Invoice $invoiceId not found or already paid"];
                }
                $totalAmount += $invoice['amount'];
            }
            $selectedPlan['name'] = 'Facture';
            $selectedPlan['price'] = $totalAmount;
        } elseif ($service['type'] === 'postpaid' && !empty($data['amount'])) {
            // Paiement postpaid sans factures (ex: CashPower avec type postpaid)
            $totalAmount = $data['amount'];
            $selectedPlan['name'] = 'Recharge';
            $selectedPlan['price'] = $totalAmount;
            $token = $this->generateToken();
        } elseif ($service['type'] === 'prepaid') {
            // Paiement prepaid (ex: Internet, TV)
            $totalAmount = $data['amount'];
            if (!empty($data['plan']) && $service['plans']) {
                $plans = json_decode($service['plans'], true);
                $filtered = array_filter($plans, fn($p) => $p['name'] === $data['plan']);
                if (empty($filtered)) {
                    http_response_code(400);
                    return ['error' => 'Invalid plan selected'];
                }
                $selectedPlan = reset($filtered);
                $totalAmount = $selectedPlan['price'];
            }
            $token = $this->generateToken();
        } else {
            http_response_code(400);
            return ['error' => 'Invalid payment type or missing required data'];
        }
    
        // 5️⃣ Insérer le paiement
        $stmt = $this->db->prepare("
            INSERT INTO payments (user_id, service_id, invoice_number, amount, payment_method, phone_number, status, token, plan, pin) 
            VALUES (?, ?, ?, ?, ?, ?, 'completed', ?, ?, ?)
        ");
        
        $invoiceNumber = !empty($data['invoice_numbers']) ? implode(',', $data['invoice_numbers']) : ('CP-' . time()); // Générer un numéro pour CashPower
        
        $stmt->execute([
            $data['user_id'],
            $data['service_id'],
            $invoiceNumber,
            $totalAmount,
            $data['payment_method'],
            $data['phone_number'],
            $token,
            $selectedPlan['name'],
            $data['pin']
        ]);
    
        $paymentId = $this->db->lastInsertId();
    
        // 6️⃣ Marquer les factures comme payées pour postpaid avec factures
        if (!empty($data['invoice_numbers'])) {
            foreach ($data['invoice_numbers'] as $invoiceId) {
                $stmt = $this->db->prepare("UPDATE invoices SET status = 'paid', payment_id = ? WHERE id = ?");
                $stmt->execute([$paymentId, $invoiceId]);
            }
        }
    
        // 7️⃣ Retourner le paiement
        return [
            'success' => 'Payment completed',
            'id' => $paymentId,
            'token' => $token,
            'plan' => $selectedPlan['name'],
            'amount' => $totalAmount
        ];
    }

    public function getPaymentsForUser($userId) {
        if (!is_numeric($userId) || $userId <= 0) return ['error' => 'Invalid user ID'];

        $stmt = $this->db->prepare("SELECT p.id, p.amount, p.payment_method, p.status, p.created_at, s.name AS service, 
                p.invoice_number, p.token, p.plan, u.first_name, u.last_name, u.address, u.phone
            FROM payments p
            JOIN services s ON p.service_id = s.id
            JOIN users u ON p.user_id = u.id
            WHERE p.user_id = ?
        ");
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Détail d'un paiement
    public function getPayment($id) {
        if (!is_numeric($id) || $id <= 0) {
            http_response_code(400);
            return ['error' => 'Invalid payment ID'];
        }
        $stmt = $this->db->prepare("SELECT p.*, s.name AS service FROM payments p JOIN services s ON p.service_id = s.id WHERE p.id = ?");
        $stmt->execute([$id]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($payment) {
            file_put_contents(__DIR__ . '/../../debug.log', "getPayment result for paymentId $id: " . json_encode($payment, JSON_PRETTY_PRINT) . "\n", FILE_APPEND);
            return $payment;
        }
        http_response_code(404);
        return ['error' => 'Payment not found'];
    }

    // Valider/Mettre à jour un paiement (admin)
    public function updatePayment($id, $data) {
        if (!is_numeric($id) || $id <= 0) {
            http_response_code(400);
            return ['error' => 'Invalid payment ID'];
        }
        if (empty($data['status']) || !in_array($data['status'], ['unpaid', 'paid', 'completed'])) {
            http_response_code(400);
            return ['error' => 'Invalid status. Must be unpaid, paid, or completed'];
        }
        $stmt = $this->db->prepare("UPDATE payments SET status = ? WHERE id = ?");
        $stmt->execute([$data['status'], $id]);
        return ['success' => 'Payment updated'];
    }

    // Supprimer un paiement (admin)
    public function deletePayment($id) {
        if (!is_numeric($id) || $id <= 0) {
            http_response_code(400);
            return ['error' => 'Invalid payment ID'];
        }
        $stmt = $this->db->prepare("DELETE FROM payments WHERE id = ?");
        $stmt->execute([$id]);
        return ['success' => 'Payment deleted'];
    }

}
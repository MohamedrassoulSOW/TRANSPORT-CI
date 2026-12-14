<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/http.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../services/BookingCheckout.php';

transportci_send_cors(['GET', 'OPTIONS']);
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Méthode HTTP non autorisée.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $user = requireAuth(['client']);
    $reference = trim((string) ($_GET['ref'] ?? ''));
    if ($reference === '') {
        throw new InvalidArgumentException('La référence de paiement est obligatoire.');
    }

    $checkout = new BookingCheckout(Database::getInstance()->getConnection());
    $status = $checkout->statusForClient((int) $user['id'], $reference);
    echo json_encode(['success' => true, 'data' => $status], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (InvalidArgumentException $exception) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $exception) {
    $status = $exception->getCode();
    http_response_code($status >= 400 && $status < 600 ? $status : 400);
    echo json_encode(['success' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    error_log('payment_status.php : ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Impossible de lire le paiement.'], JSON_UNESCAPED_UNICODE);
}

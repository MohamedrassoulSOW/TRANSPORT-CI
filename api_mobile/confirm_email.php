<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/http.php';
require_once __DIR__ . '/../services/AccountVerification.php';

transportci_send_cors(['POST', 'OPTIONS']);
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Méthode HTTP non autorisée.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$data = json_decode((string) file_get_contents('php://input'), true);
$token = trim((string) (is_array($data) ? ($data['token'] ?? '') : ''));

try {
    $pdo = Database::getInstance()->getConnection();
    $user = AccountVerification::confirm($pdo, $token);
    if ($user === null) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Ce lien de confirmation est invalide.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!empty($user['expired'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Ce lien a expiré. Demandez un nouvel e-mail.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $plainToken = bin2hex(random_bytes(32));
    $insert = $pdo->prepare(
        'INSERT INTO auth_tokens (user_id, token_hash, expires_at) VALUES (:user_id, :token_hash, :expires_at)'
    );
    $insert->execute([
        ':user_id' => (int) $user['id'],
        ':token_hash' => hash('sha256', $plainToken),
        ':expires_at' => (new DateTimeImmutable('+30 days'))->format('Y-m-d H:i:s'),
    ]);

    echo json_encode([
        'success' => true,
        'message' => 'Votre adresse mail est confirmée.',
        'token' => $plainToken,
        'user' => [
            'id' => (int) $user['id'],
            'nom' => trim($user['first_name'] . ' ' . $user['last_name']),
            'email' => $user['email'],
            'phone' => $user['phone_number'],
            'role' => $user['role'],
        ],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    error_log('confirm_email.php : ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Impossible de confirmer le compte.'], JSON_UNESCAPED_UNICODE);
}

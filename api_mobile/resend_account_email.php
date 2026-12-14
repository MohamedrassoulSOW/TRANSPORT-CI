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
$email = strtolower(trim((string) (is_array($data) ? ($data['email'] ?? $data['identifier'] ?? '') : '')));

if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Saisissez l’adresse mail du compte.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = Database::getInstance()->getConnection();
    $statement = $pdo->prepare(
        "SELECT id, first_name, last_name, email_verified_at
         FROM users
         WHERE email = :email AND role = 'client'
         LIMIT 1"
    );
    $statement->execute([':email' => $email]);
    $user = $statement->fetch(PDO::FETCH_ASSOC);

    if ($user && empty($user['email_verified_at'])) {
        $token = AccountVerification::issue($pdo, (int) $user['id']);
        $name = trim($user['first_name'] . ' ' . $user['last_name']);
        AccountVerification::sendLink($email, $name !== '' ? $name : 'Voyageur', $token);
    }

    $alreadyConfirmed = $user && !empty($user['email_verified_at']);
    echo json_encode([
        'success' => true,
        'already_confirmed' => $alreadyConfirmed,
        'message' => $alreadyConfirmed
            ? 'Ce compte est déjà confirmé. Vous pouvez vous connecter.'
            : 'Si un compte attend une confirmation, un nouveau mail vient d’être envoyé.',
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    error_log('resend_account_email.php : ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Impossible d’envoyer le mail.'], JSON_UNESCAPED_UNICODE);
}

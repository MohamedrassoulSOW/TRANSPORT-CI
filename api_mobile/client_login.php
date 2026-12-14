<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Méthode HTTP non autorisée.']);
    exit;
}

require_once __DIR__ . '/../config/http.php';
require_once __DIR__ . '/../services/PhoneNumber.php';

try {
    $pdo = Database::getInstance()->getConnection();
    $rawBody = file_get_contents('php://input');
    $data = json_decode($rawBody, true);

    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Le corps de la requête est invalide.']);
        exit;
    }

    $identifier = trim((string) ($data['identifier'] ?? $data['email'] ?? $data['phone'] ?? ''));
    $password = (string) ($data['password'] ?? '');
    $isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false;
    $normalizedPhone = $isEmail ? null : PhoneNumber::normalizeIvoryCoast($identifier);

    if ($identifier === '' || $password === '' || (!$isEmail && $normalizedPhone === null)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Saisissez un numéro ou une adresse mail, et votre mot de passe.']);
        exit;
    }

    $phoneVariants = $normalizedPhone !== null ? PhoneNumber::variants($normalizedPhone) : ['___NOMATCH___'];
    $phonePlaceholders = [];
    $parameters = [':email' => $isEmail ? strtolower($identifier) : ''];
    foreach ($phoneVariants as $index => $phoneVariant) {
        $placeholder = ':phone_' . $index;
        $phonePlaceholders[] = $placeholder;
        $parameters[$placeholder] = $phoneVariant;
    }

    $statement = $pdo->prepare("
        SELECT id, first_name, last_name, email, email_verified_at, phone_number, profile_photo_url, password_hash, role
        FROM users
        WHERE role = 'client'
        AND (
            email = :email
            OR phone_number IN (" . implode(', ', $phonePlaceholders) . ")
        )
        LIMIT 1
    ");
    $statement->execute($parameters);
    $user = $statement->fetch(PDO::FETCH_ASSOC);

    $dummyPasswordHash = '$2y$10$92IXUNpkjO0rOQ5ByMi.Ye4oKoEa3Ro9llCz7J5aK9uF9pB3v3v3u';
    $passwordIsValid = password_verify($password, $user['password_hash'] ?? $dummyPasswordHash);

    if (!$user || !$passwordIsValid) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Identifiants incorrects.']);
        exit;
    }

    if (transportci_is_production() && !empty($user['email']) && empty($user['email_verified_at'])) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'verification_required' => true,
            'email' => $user['email'],
            'message' => 'Confirmez votre adresse mail avant de vous connecter.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Générer le token
    $plainToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $plainToken);
    $expiresAt = (new DateTimeImmutable('+30 days'))->format('Y-m-d H:i:s');

    // Nettoyer les tokens expirés
    $deleteExpiredTokens = $pdo->prepare('DELETE FROM auth_tokens WHERE expires_at < NOW()');
    $deleteExpiredTokens->execute();

    // Sauvegarder le token
    $insertToken = $pdo->prepare('
        INSERT INTO auth_tokens (user_id, token_hash, expires_at)
        VALUES (:user_id, :token_hash, :expires_at)
    ');
    $insertToken->execute([
        ':user_id' => $user['id'],
        ':token_hash' => $tokenHash,
        ':expires_at' => $expiresAt,
    ]);

    $displayName = trim($user['first_name'] . ' ' . $user['last_name']);

    echo json_encode([
        'success' => true,
        'token' => $plainToken,
        'user' => [
            'id' => (int)$user['id'],
            'nom' => $displayName,
            'email' => $user['email'],
            'phone' => $user['phone_number'] ?? null,
            'photo_url' => $user['profile_photo_url'] ?? null,
            'role' => $user['role']
        ]
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (PDOException $e) {
    error_log('Erreur client_login.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erreur serveur.']);
} catch (Throwable $e) {
    error_log('Erreur inattendue client_login.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erreur serveur.']);
}

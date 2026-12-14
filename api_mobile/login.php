<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

function jsonResponse(
    bool $success,
    string $message = '',
    ?string $token = null,
    ?array $user = null,
    int $statusCode = 200
): never {
    http_response_code($statusCode);

    $response = ['success' => $success];

    if ($success) {
        $response['token'] = $token;
        $response['user'] = $user;
    } else {
        $response['message'] = $message;
    }

    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, 'Méthode HTTP non autorisée.', null, null, 405);
}

require_once __DIR__ . '/../config/http.php';
require_once __DIR__ . '/../services/PhoneNumber.php';
require_once __DIR__ . '/../services/LoginThrottle.php';

try {
    $pdo = Database::getInstance()->getConnection();
    $rawBody = file_get_contents('php://input');
    $data = json_decode($rawBody, true);

    if (!is_array($data)) {
        jsonResponse(false, 'Le corps de la requête est invalide.', null, null, 400);
    }

    $identifier = trim((string) ($data['identifier'] ?? $data['phone'] ?? $data['email'] ?? ''));
    $password = (string) ($data['password'] ?? $data['pin'] ?? '');

    if ($identifier === '' || $password === '') {
        jsonResponse(false, 'Veuillez saisir vos identifiants (téléphone/e-mail et mot de passe/code PIN).', null, null, 400);
    }

    $isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false;
    $normalizedPhone = $isEmail ? null : PhoneNumber::normalizeIvoryCoast($identifier);
    $phoneVariants = $normalizedPhone !== null
        ? PhoneNumber::variants($normalizedPhone)
        : ['___NOMATCH___'];
    $phonePlaceholders = [];
    $parameters = [':email' => $isEmail ? strtolower($identifier) : ''];
    foreach ($phoneVariants as $index => $phoneVariant) {
        $placeholder = ':phone_' . $index;
        $phonePlaceholders[] = $placeholder;
        $parameters[$placeholder] = $phoneVariant;
    }

    $statement = $pdo->prepare("
        SELECT id, first_name, last_name, email, email_verified_at, phone_number, profile_photo_url, password_hash,
               CASE
                   WHEN EXISTS (
                       SELECT 1 FROM company_users cu
                       WHERE cu.user_id = users.id AND cu.role = 'owner'
                   ) THEN 'assistant'
                   ELSE role
               END AS role,
               (
                   SELECT c.name
                   FROM companies c
                   INNER JOIN company_users cu ON cu.company_id = c.id
                   WHERE cu.user_id = users.id
                   ORDER BY CASE WHEN cu.role = 'owner' THEN 0 ELSE 1 END
                   LIMIT 1
               ) AS company_name
        FROM users
        WHERE (
            email = :email
            OR phone_number IN (" . implode(', ', $phonePlaceholders) . ")
        )
        LIMIT 1
    ");
    $clientAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    LoginThrottle::assertAllowed($pdo, $identifier, $clientAddress);

    $statement->execute($parameters);
    $user = $statement->fetch(PDO::FETCH_ASSOC);

    $dummyPasswordHash = '$2y$10$92IXUNpkjO0rOQ5ByMi.Ye4oKoEa3Ro9llCz7J5aK9uF9pB3v3v3u';
    $passwordIsValid = password_verify($password, $user['password_hash'] ?? $dummyPasswordHash);

    if (!$user || !$passwordIsValid) {
        LoginThrottle::record($pdo, $identifier, $clientAddress, false);
        jsonResponse(false, 'Identifiants ou code PIN incorrects.', null, null, 401);
    }

    LoginThrottle::record($pdo, $identifier, $clientAddress, true);

    if (transportci_is_production() && $user['role'] === 'client' && !empty($user['email']) && empty($user['email_verified_at'])) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'verification_required' => true,
            'email' => $user['email'],
            'message' => 'Confirmez votre adresse mail avant de vous connecter.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $allowedRoles = ['client', 'agent', 'admin', 'assistant', 'admin_ville', 'chef_gare', 'guichetier'];
    if (!in_array($user['role'], $allowedRoles, true)) {
        jsonResponse(false, 'Le rôle de ce compte est invalide.', null, null, 403);
    }

    $plainToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $plainToken);
    $expiresAt = (new DateTimeImmutable('+30 days'))->format('Y-m-d H:i:s');

    $deleteExpiredTokens = $pdo->prepare('DELETE FROM auth_tokens WHERE expires_at < NOW()');
    $deleteExpiredTokens->execute();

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
    try {
        require_once __DIR__ . '/../models/CompanySession.php';
        CompanySession::recordForUser(
            $pdo,
            (int) $user['id'],
            $tokenHash,
            $displayName !== '' ? $displayName : 'Utilisateur',
            (string) $user['role']
        );
    } catch (Throwable $exception) {
        error_log('Enregistrement de session compagnie impossible : ' . $exception->getMessage());
    }

    jsonResponse(true, '', $plainToken, [
        'id' => (int) $user['id'],
        'nom' => $displayName,
        'email' => $user['email'],
        'phone' => $user['phone_number'] ?? null,
        'photo_url' => $user['profile_photo_url'] ?? null,
        'role' => $user['role'],
        'company_name' => $user['company_name'] ?? null,
    ]);
} catch (PDOException $exception) {
    error_log('Erreur login.php : ' . $exception->getMessage());
    jsonResponse(false, 'Une erreur interne est survenue.', null, null, 500);
} catch (Throwable $exception) {
    error_log('Erreur inattendue login.php : ' . $exception->getMessage());
    jsonResponse(false, 'Une erreur interne est survenue.', null, null, 500);
}

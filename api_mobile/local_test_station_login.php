<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

function localTestResponse(bool $success, string $message = '', ?string $token = null, ?array $user = null, int $status = 200): never
{
    http_response_code($status);
    echo json_encode(
        $success
            ? ['success' => true, 'token' => $token, 'user' => $user]
            : ['success' => false, 'message' => $message],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    localTestResponse(false, 'Méthode HTTP non autorisée.', status: 405);
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/http.php';
transportci_forbid_local_tools();

$remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$requestHost = strtolower((string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
$isLocalRequest = in_array($remoteAddress, ['127.0.0.1', '::1'], true)
    && in_array($requestHost, ['localhost', '127.0.0.1', '::1'], true);
$appEnvironment = (string) ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? '');
$isProduction = in_array(strtolower($appEnvironment), ['production', 'prod'], true);

if ($isProduction || !$isLocalRequest) {
    localTestResponse(false, 'L’accès de test est limité au serveur local.', status: 404);
}

try {
    $pdo = Database::getInstance()->getConnection();
    $statement = $pdo->query(
        "SELECT u.id, u.first_name, u.last_name, u.email, u.phone_number,
                u.role, c.name AS company_name
         FROM users u
         INNER JOIN stations s ON s.id = u.id_gare AND s.is_active = 1
         LEFT JOIN companies c ON c.id = s.company_id
         WHERE u.role = 'chef_gare' AND u.is_active = 1
         ORDER BY u.id DESC
         LIMIT 1"
    );
    $user = $statement->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        $stationStatement = $pdo->query(
            'SELECT s.id, c.name AS company_name
             FROM stations s
             INNER JOIN companies c ON c.id = s.company_id AND c.is_active = 1
             WHERE s.is_active = 1
             ORDER BY s.id DESC
             LIMIT 1'
        );
        $station = $stationStatement->fetch(PDO::FETCH_ASSOC);

        if (!$station) {
            localTestResponse(false, 'Aucune gare active n’est présente en base.', status: 404);
        }

        $testEmail = 'local-test-chef-gare-' . (int) $station['id'] . '@transportci.test';
        $testUserStatement = $pdo->prepare(
            'SELECT id, first_name, last_name, email, role
             FROM users WHERE email = :email AND role = \'chef_gare\' LIMIT 1'
        );
        $testUserStatement->execute([':email' => $testEmail]);
        $testUser = $testUserStatement->fetch(PDO::FETCH_ASSOC);

        if ($testUser) {
            $activateTestUser = $pdo->prepare(
                'UPDATE users SET is_active = 1, id_gare = :station_id WHERE id = :user_id'
            );
            $activateTestUser->execute([
                ':station_id' => (int) $station['id'],
                ':user_id' => (int) $testUser['id'],
            ]);
        } else {
            $testUser = [
                'first_name' => 'Test local',
                'last_name' => 'Chef de gare',
                'email' => $testEmail,
                'role' => 'chef_gare',
            ];
            $createTestUser = $pdo->prepare(
                'INSERT INTO users (first_name, last_name, email, password_hash, role, id_gare, is_active)
                 VALUES (:first_name, :last_name, :email, :password_hash, :role, :station_id, 1)'
            );
            $createTestUser->execute([
                ':first_name' => $testUser['first_name'],
                ':last_name' => $testUser['last_name'],
                ':email' => $testUser['email'],
                ':password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                ':role' => $testUser['role'],
                ':station_id' => (int) $station['id'],
            ]);
            $testUser['id'] = (int) $pdo->lastInsertId();
        }

        $user = [
            'id' => (int) $testUser['id'],
            'first_name' => $testUser['first_name'],
            'last_name' => $testUser['last_name'],
            'email' => $testUser['email'],
            'phone_number' => null,
            'role' => $testUser['role'],
            'company_name' => $station['company_name'],
        ];
    }

    $plainToken = bin2hex(random_bytes(32));
    $insertToken = $pdo->prepare(
        'INSERT INTO auth_tokens (user_id, token_hash, expires_at)
         VALUES (:user_id, :token_hash, :expires_at)'
    );
    $insertToken->execute([
        ':user_id' => (int) $user['id'],
        ':token_hash' => hash('sha256', $plainToken),
        ':expires_at' => (new DateTimeImmutable('+30 days'))->format('Y-m-d H:i:s'),
    ]);

    $displayName = trim((string) $user['first_name'] . ' ' . (string) $user['last_name']);
    localTestResponse(true, token: $plainToken, user: [
        'id' => (int) $user['id'],
        'nom' => $displayName,
        'first_name' => $user['first_name'],
        'last_name' => $user['last_name'],
        'email' => $user['email'],
        'phone' => $user['phone_number'],
        'role' => $user['role'],
        'company_name' => $user['company_name'],
    ]);
} catch (Throwable $exception) {
    error_log('Erreur accès de test Chef de gare : ' . $exception->getMessage());
    localTestResponse(false, 'Impossible de créer la session de test.', status: 500);
}
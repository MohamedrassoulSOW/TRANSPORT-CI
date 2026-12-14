<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
$allowedOrigins = [
    'http://localhost:3000',
    'http://127.0.0.1:3000',
    'http://localhost:5173',
    'http://127.0.0.1:5173',
];
if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}

function adminPreviewResponse(bool $success, array $data = [], string $message = '', int $status = 200): never
{
    http_response_code($status);
    echo json_encode(
        $success ? ['success' => true] + $data : ['success' => false, 'message' => $message],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    adminPreviewResponse(false, message: 'Méthode HTTP non autorisée.', status: 405);
}

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/http.php';
transportci_forbid_local_tools();

$remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$requestHost = strtolower((string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
$isLocalRequest = in_array($remoteAddress, ['127.0.0.1', '::1'], true)
    && in_array($requestHost, ['localhost', '127.0.0.1', '::1'], true);
$appEnvironment = strtolower((string) ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV') ?: 'development'));
if (!$isLocalRequest || in_array($appEnvironment, ['production', 'prod'], true)) {
    adminPreviewResponse(false, message: 'L’aperçu est réservé au développement local.', status: 404);
}

$owner = requireAuth(['assistant']);
$input = json_decode((string) file_get_contents('php://input'), true);
$adminId = is_array($input) ? (int) ($input['user_id'] ?? 0) : 0;
if ($adminId <= 0) {
    adminPreviewResponse(false, message: 'Administrateur de ville invalide.', status: 422);
}

try {
    $pdo = Database::getInstance()->getConnection();
    $membershipStatement = $pdo->prepare(
        "SELECT company_id
         FROM company_users
         WHERE user_id = :user_id AND role = 'owner'
         ORDER BY company_id
         LIMIT 1"
    );
    $membershipStatement->execute([':user_id' => (int) $owner['id']]);
    $companyId = $membershipStatement->fetchColumn();
    if ($companyId === false) {
        adminPreviewResponse(false, message: 'Seul le propriétaire de la compagnie peut ouvrir cet aperçu.', status: 403);
    }

    $adminStatement = $pdo->prepare(
        "SELECT u.id, u.first_name, u.last_name, u.email, u.phone_number, u.role,
                u.is_active, u.id_ville, v.nom AS city, c.name AS company_name
         FROM users u
         INNER JOIN company_users cu ON cu.user_id = u.id AND cu.company_id = :company_id
         INNER JOIN villes v ON v.id = u.id_ville AND v.company_id = cu.company_id
         INNER JOIN companies c ON c.id = cu.company_id AND c.is_active = 1
         WHERE u.id = :user_id AND u.role = 'admin_ville'
         LIMIT 1"
    );
    $adminStatement->execute([
        ':company_id' => (int) $companyId,
        ':user_id' => $adminId,
    ]);
    $admin = $adminStatement->fetch(PDO::FETCH_ASSOC);
    if (!$admin) {
        adminPreviewResponse(false, message: 'Administrateur introuvable dans votre compagnie.', status: 404);
    }

    $previewToken = 'preview-' . bin2hex(random_bytes(32));
    $tokenStatement = $pdo->prepare(
        'INSERT INTO auth_tokens (user_id, token_hash, expires_at)
         VALUES (:user_id, :token_hash, DATE_ADD(NOW(), INTERVAL 30 MINUTE))'
    );
    $tokenStatement->execute([
        ':user_id' => (int) $admin['id'],
        ':token_hash' => hash('sha256', $previewToken),
    ]);

    adminPreviewResponse(true, [
        'token' => $previewToken,
        'user' => [
            'id' => (int) $admin['id'],
            'first_name' => $admin['first_name'],
            'last_name' => $admin['last_name'],
            'email' => $admin['email'],
            'phone' => $admin['phone_number'],
            'role' => 'admin_ville',
            'id_ville' => (int) $admin['id_ville'],
            'city' => $admin['city'],
            'company_name' => $admin['company_name'],
        ],
    ]);
} catch (Throwable $exception) {
    error_log('Erreur aperçu local administrateur de ville : ' . $exception->getMessage());
    adminPreviewResponse(false, message: 'Impossible d’ouvrir l’aperçu.', status: 500);
}

<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
$allowedOrigins = ['http://localhost:5173', 'http://127.0.0.1:5173'];
if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}

function previewResponse(bool $success, array $data = [], string $message = '', int $status = 200): never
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
    previewResponse(false, message: 'Méthode HTTP non autorisée.', status: 405);
}

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/http.php';
transportci_forbid_local_tools();

$remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$requestHost = strtolower((string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
$isLocalRequest = in_array($remoteAddress, ['127.0.0.1', '::1'], true)
    && in_array($requestHost, ['localhost', '127.0.0.1', '::1'], true);
$appEnvironment = strtolower((string) ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? 'development'));
if (!$isLocalRequest || in_array($appEnvironment, ['production', 'prod'], true)) {
    previewResponse(false, message: 'L’aperçu est réservé au développement local.', status: 404);
}

$admin = requireAuth(['admin_ville', 'assistant']);
$input = json_decode((string) file_get_contents('php://input'), true);
$chefId = (int) ($input['user_id'] ?? 0);
if ($chefId <= 0) {
    previewResponse(false, message: 'Chef de gare invalide.', status: 422);
}

try {
    $pdo = Database::getInstance()->getConnection();
    $chefStatement = $pdo->prepare(
        "SELECT u.id, u.first_name, u.last_name, u.email, u.phone_number,
                u.role, u.is_active, u.id_gare, s.id_ville, s.company_id,
                s.name AS station_name, s.city, c.name AS company_name
         FROM users u
         INNER JOIN stations s ON s.id = u.id_gare AND s.is_active = 1
         INNER JOIN companies c ON c.id = s.company_id AND c.is_active = 1
         WHERE u.id = :user_id AND u.role = 'chef_gare'
         LIMIT 1"
    );
    $chefStatement->execute([':user_id' => $chefId]);
    $chef = $chefStatement->fetch(PDO::FETCH_ASSOC);
    if (!$chef) {
        previewResponse(false, message: 'Chef ou gare introuvable.', status: 404);
    }

    $membershipStatement = $pdo->prepare(
        'SELECT role FROM company_users WHERE user_id = :user_id AND company_id = :company_id LIMIT 1'
    );
    $membershipStatement->execute([
        ':user_id' => (int) $admin['id'],
        ':company_id' => (int) $chef['company_id'],
    ]);
    $membershipRole = $membershipStatement->fetchColumn();
    if ($membershipRole === false) {
        previewResponse(false, message: 'Ce chef ne fait pas partie de votre compagnie.', status: 403);
    }
    if (($admin['role'] ?? '') === 'admin_ville') {
        $cityStatement = $pdo->prepare(
            'SELECT nom FROM villes WHERE id = :city_id AND company_id = :company_id LIMIT 1'
        );
        $cityStatement->execute([
            ':city_id' => (int) ($admin['id_ville'] ?? 0),
            ':company_id' => (int) $chef['company_id'],
        ]);
        $adminCityName = $cityStatement->fetchColumn();
        $sameCity = (int) ($admin['id_ville'] ?? 0) === (int) $chef['id_ville']
            || ($adminCityName !== false
                && mb_strtolower(trim((string) $adminCityName)) === mb_strtolower(trim((string) $chef['city'])));
        if (!$sameCity) {
            previewResponse(false, message: 'Ce chef ne fait pas partie de votre ville.', status: 403);
        }
    }
    if (($admin['role'] ?? '') === 'assistant' && $membershipRole !== 'owner') {
        previewResponse(false, message: 'Seul le propriétaire peut ouvrir cet aperçu.', status: 403);
    }

    $previewToken = 'preview-' . bin2hex(random_bytes(32));
    $tokenStatement = $pdo->prepare(
        'INSERT INTO auth_tokens (user_id, token_hash, expires_at)
         VALUES (:user_id, :token_hash, DATE_ADD(NOW(), INTERVAL 30 MINUTE))'
    );
    $tokenStatement->execute([
        ':user_id' => (int) $chef['id'],
        ':token_hash' => hash('sha256', $previewToken),
    ]);

    previewResponse(true, [
        'token' => $previewToken,
        'user' => [
            'id' => (int) $chef['id'],
            'first_name' => $chef['first_name'],
            'last_name' => $chef['last_name'],
            'email' => $chef['email'],
            'phone' => $chef['phone_number'],
            'role' => 'chef_gare',
            'company_name' => $chef['company_name'],
            'station_name' => $chef['station_name'],
            'city' => $chef['city'],
        ],
    ]);
} catch (Throwable $exception) {
    error_log('Erreur aperçu local chef de gare : ' . $exception->getMessage());
    previewResponse(false, message: 'Impossible d’ouvrir l’aperçu.', status: 500);
}
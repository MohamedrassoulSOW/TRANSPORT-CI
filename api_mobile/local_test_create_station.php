<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

function localStationResponse(bool $success, string $message = '', ?int $stationId = null, int $status = 200): never
{
    http_response_code($status);
    echo json_encode(
        $success
            ? ['success' => true, 'station_id' => $stationId]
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
    localStationResponse(false, 'Méthode HTTP non autorisée.', status: 405);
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
    localStationResponse(false, 'Création locale indisponible.', status: 404);
}

$headers = function_exists('getallheaders') ? getallheaders() : [];
$authorization = (string) ($headers['Authorization'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('/Bearer\s+(.+)$/i', $authorization, $matches)) {
    localStationResponse(false, 'Session de test requise.', status: 401);
}

$input = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($input)) {
    localStationResponse(false, 'Les données de la gare sont invalides.', status: 400);
}

$city = trim((string) ($input['city'] ?? ''));
$name = trim((string) ($input['name'] ?? ''));
$quartier = trim((string) ($input['quartier'] ?? ''));
$address = trim((string) ($input['address'] ?? ''));
if ($city === '' || $name === '') {
    localStationResponse(false, 'La ville et le nom de la gare sont obligatoires.', status: 422);
}

if (mb_strlen($city) > 100 || mb_strlen($name) > 150 || mb_strlen($quartier) > 100 || mb_strlen($address) > 255) {
    localStationResponse(false, 'Un des champs dépasse la longueur autorisée.', status: 422);
}

$latitude = $input['latitude'] ?? null;
$longitude = $input['longitude'] ?? null;
if ($latitude === '' || $latitude === null) $latitude = null;
if ($longitude === '' || $longitude === null) $longitude = null;
if (($latitude === null) !== ($longitude === null)) {
    localStationResponse(false, 'La latitude et la longitude doivent être renseignées ensemble.', status: 422);
}
if ($latitude !== null) {
    $latitude = filter_var($latitude, FILTER_VALIDATE_FLOAT);
    $longitude = filter_var($longitude, FILTER_VALIDATE_FLOAT);
    if ($latitude === false || $latitude < -90 || $latitude > 90
        || $longitude === false || $longitude < -180 || $longitude > 180) {
        localStationResponse(false, 'Les coordonnées GPS ne sont pas valides.', status: 422);
    }
}

try {
    $pdo = Database::getInstance()->getConnection();
    $userStatement = $pdo->prepare(
        'SELECT u.id, u.email, u.role, s.company_id
         FROM auth_tokens t
         INNER JOIN users u ON u.id = t.user_id
         INNER JOIN stations s ON s.id = u.id_gare AND s.is_active = 1
         INNER JOIN companies c ON c.id = s.company_id AND c.is_active = 1
         WHERE t.token_hash = :token_hash AND t.expires_at > NOW() AND u.is_active = 1
         LIMIT 1'
    );
    $userStatement->execute([':token_hash' => hash('sha256', $matches[1])]);
    $user = $userStatement->fetch(PDO::FETCH_ASSOC);

    if (!$user || $user['role'] !== 'chef_gare'
        || !preg_match('/^local-test-chef-gare-\d+@transportci\.test$/', (string) $user['email'])) {
        localStationResponse(false, 'Cette action est réservée au compte Chef de gare de test local.', status: 403);
    }

    $stationStatement = $pdo->prepare(
        'INSERT INTO stations (company_id, city, name, quartier, address, latitude, longitude, is_active)
         VALUES (:company_id, :city, :name, :quartier, :address, :latitude, :longitude, 1)'
    );
    $stationStatement->execute([
        ':company_id' => (int) $user['company_id'],
        ':city' => $city,
        ':name' => $name,
        ':quartier' => $quartier !== '' ? $quartier : null,
        ':address' => $address !== '' ? $address : null,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
    ]);

    localStationResponse(true, stationId: (int) $pdo->lastInsertId(), status: 201);
} catch (PDOException $exception) {
    if ($exception->getCode() === '23000') {
        localStationResponse(false, 'Une gare portant ce nom existe déjà dans cette compagnie.', status: 409);
    }
    error_log('Erreur création gare locale : ' . $exception->getMessage());
    localStationResponse(false, 'Impossible d’enregistrer cette gare.', status: 500);
} catch (Throwable $exception) {
    error_log('Erreur création gare locale : ' . $exception->getMessage());
    localStationResponse(false, 'Impossible d’enregistrer cette gare.', status: 500);
}
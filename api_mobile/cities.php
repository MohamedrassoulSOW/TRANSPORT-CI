<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/http.php';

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
    $pdo = Database::getInstance()->getConnection();
    $statement = $pdo->query(
        "SELECT MIN(nom) AS nom
         FROM villes
         WHERE nom IS NOT NULL AND TRIM(nom) <> ''
         GROUP BY LOWER(TRIM(nom))
         ORDER BY nom"
    );
    $cities = array_map(
        static fn (array $row): string => (string) $row['nom'],
        $statement->fetchAll(PDO::FETCH_ASSOC)
    );
    echo json_encode(['success' => true, 'data' => $cities], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    error_log('cities.php : ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Impossible de charger les villes.'], JSON_UNESCAPED_UNICODE);
}

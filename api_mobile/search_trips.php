<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Méthode HTTP non autorisée.']);
    exit;
}

require_once __DIR__ . '/../config/database.php';

try {
    $pdo = Database::getInstance()->getConnection();

    $from = trim($_GET['from'] ?? '');
    $to = trim($_GET['to'] ?? '');
    $date = trim($_GET['date'] ?? '');
    $catalog = $from === '' && $to === '';

    if (!$catalog && ($from === '' || $to === '')) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Indiquez la ville de départ et la ville d’arrivée.']);
        exit;
    }

    $fromPattern = '%' . $from . '%';
    $toPattern = '%' . $to . '%';

    $sql = "
        SELECT
            t.id,
            t.departure_date,
            t.departure_time,
            t.arrival_date,
            t.arrival_time,
            t.price,
            t.available_seats,
            t.status,
            c.name as company_name,
            c.logo_url as company_logo,
            c.rating as company_rating,
            b.label as bus_label,
            b.bus_type,
            b.total_seats,
            b.gold_seats,
            b.silver_seats,
            s1.name as departure_station,
            s1.city as departure_city,
            s2.name as arrival_station,
            s2.city as arrival_city,
            v1.nom as departure_ville,
            v2.nom as arrival_ville
        FROM trips t
        INNER JOIN companies c ON t.company_id = c.id
        INNER JOIN buses b ON t.bus_id = b.id
        INNER JOIN stations s1 ON t.departure_station_id = s1.id
        INNER JOIN stations s2 ON t.arrival_station_id = s2.id
        INNER JOIN villes v1 ON s1.id_ville = v1.id
        INNER JOIN villes v2 ON s2.id_ville = v2.id
        WHERE t.status = 'publie'
        AND t.available_seats > 0
    ";

    $params = [];
    if (!$catalog) {
        $sql .= "
        AND (
            LOWER(v1.nom) LIKE LOWER(?)
            OR LOWER(s1.city) LIKE LOWER(?)
            OR LOWER(s1.name) LIKE LOWER(?)
        )
        AND (
            LOWER(v2.nom) LIKE LOWER(?)
            OR LOWER(s2.city) LIKE LOWER(?)
            OR LOWER(s2.name) LIKE LOWER(?)
        )";
        $params = [$fromPattern, $fromPattern, $fromPattern, $toPattern, $toPattern, $toPattern];
    }

    // Filtrer par date si fournie
    if ($date !== '') {
        $sql .= " AND t.departure_date = ?";
        $params[] = $date;
    }

    $sql .= $catalog
        ? " ORDER BY t.departure_date DESC, t.departure_time ASC LIMIT 24"
        : " ORDER BY t.departure_date ASC, t.departure_time ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $trips = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Formater les résultats
    $formattedTrips = array_map(function($trip) {
        return [
            'id' => (int)$trip['id'],
            'company_name' => $trip['company_name'],
            'company_logo' => $trip['company_logo'],
            'company_rating' => (float)$trip['company_rating'],
            'departure_city' => $trip['departure_city'],
            'arrival_city' => $trip['arrival_city'],
            'departure_station' => $trip['departure_station'],
            'arrival_station' => $trip['arrival_station'],
            'departure_date' => $trip['departure_date'],
            'departure_time' => substr($trip['departure_time'], 0, 5),
            'arrival_date' => $trip['arrival_date'],
            'arrival_time' => substr($trip['arrival_time'], 0, 5),
            'price' => (float)$trip['price'],
            'available_seats' => (int)$trip['available_seats'],
            'bus_type' => $trip['bus_type'],
            'bus_label' => $trip['bus_label'],
            'total_seats' => (int)$trip['total_seats'],
            'gold_seats' => (int)$trip['gold_seats'],
            'silver_seats' => (int)$trip['silver_seats'],
        ];
    }, $trips);

    echo json_encode([
        'success' => true,
        'trips' => $formattedTrips,
        'count' => count($formattedTrips)
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (PDOException $e) {
    error_log('Erreur search_trips.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erreur serveur.']);
} catch (Throwable $e) {
    error_log('Erreur inattendue search_trips.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erreur serveur.']);
}

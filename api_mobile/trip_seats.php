<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/http.php';
require_once __DIR__ . '/../services/BookingCheckout.php';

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

$tripId = (int) ($_GET['trip_id'] ?? 0);
if ($tripId < 1) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Trajet obligatoire.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = Database::getInstance()->getConnection();
    (new BookingCheckout($pdo))->releaseExpiredHolds();

    $tripStatement = $pdo->prepare(
        "SELECT t.id, t.departure_date, t.departure_time, t.arrival_time, t.price, t.available_seats,
                COALESCE(NULLIF(t.total_seats, 0), NULLIF(b.total_seats, 0), t.available_seats) AS total_seats,
                c.name AS company_name, s1.name AS departure_station, s2.name AS arrival_station,
                COALESCE(NULLIF(v1.nom, ''), s1.city, t.departure_city) AS departure_city,
                COALESCE(NULLIF(v2.nom, ''), s2.city, t.arrival_city) AS arrival_city
         FROM trips t
         INNER JOIN companies c ON c.id = t.company_id
         INNER JOIN stations s1 ON s1.id = t.departure_station_id
         INNER JOIN stations s2 ON s2.id = t.arrival_station_id
         LEFT JOIN buses b ON b.id = t.bus_id
         LEFT JOIN villes v1 ON v1.id = s1.id_ville
         LEFT JOIN villes v2 ON v2.id = s2.id_ville
         WHERE t.id = :id AND t.status = 'publie'
         LIMIT 1"
    );
    $tripStatement->execute([':id' => $tripId]);
    $trip = $tripStatement->fetch(PDO::FETCH_ASSOC);
    if (!$trip) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Trajet introuvable.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $seats = $pdo->prepare('SELECT seat_number FROM bookings WHERE trip_id = :id');
    $seats->execute([':id' => $tripId]);
    $taken = array_map(static fn (array $row): string => (string) $row['seat_number'], $seats->fetchAll(PDO::FETCH_ASSOC));
    $totalSeats = (int) $trip['total_seats'];
    if ($totalSeats < 1) {
        $totalSeats = max((int) $trip['available_seats'] + count($taken), 1);
    }

    echo json_encode([
        'success' => true,
        'data' => [
            'id' => (int) $trip['id'],
            'company_name' => $trip['company_name'],
            'departure_city' => $trip['departure_city'],
            'arrival_city' => $trip['arrival_city'],
            'departure_station' => $trip['departure_station'],
            'arrival_station' => $trip['arrival_station'],
            'departure_date' => $trip['departure_date'],
            'departure_time' => substr((string) $trip['departure_time'], 0, 5),
            'arrival_time' => substr((string) $trip['arrival_time'], 0, 5),
            'price' => (int) round((float) $trip['price']),
            'available_seats' => (int) $trip['available_seats'],
            'total_seats' => $totalSeats,
            'taken_seats' => $taken,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $exception) {
    error_log('trip_seats.php : ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Impossible de charger les sièges.'], JSON_UNESCAPED_UNICODE);
}

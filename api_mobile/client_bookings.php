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
require_once __DIR__ . '/../config/auth.php';

try {
    $pdo = Database::getInstance()->getConnection();

    // Authentifier l'utilisateur
    $user = requireAuth(['client']);

    // Récupérer les réservations du client
    $stmt = $pdo->prepare("
        SELECT
            b.id,
            b.reservation_code,
            COALESCE(NULLIF(b.seat_label, ''), b.seat_number) AS seat_number,
            b.passenger_name,
            b.passenger_phone,
            b.passenger_email,
            b.total_price,
            b.status,
            b.created_at,
            t.id as trip_id,
            t.departure_date,
            t.departure_time,
            t.arrival_date,
            t.arrival_time,
            c.name as company_name,
            c.logo_url as company_logo,
            bus.label as bus_label,
            bus.bus_type,
            s1.name as departure_station,
            COALESCE(NULLIF(v1.nom, ''), NULLIF(s1.city, ''), s1.name) as departure_city,
            s2.name as arrival_station,
            COALESCE(NULLIF(v2.nom, ''), NULLIF(s2.city, ''), s2.name) as arrival_city,
            tk.id as ticket_id,
            tk.qr_payload,
            tk.status as ticket_status
        FROM bookings b
        INNER JOIN trips t ON b.trip_id = t.id
        INNER JOIN companies c ON t.company_id = c.id
        LEFT JOIN buses bus ON t.bus_id = bus.id
        INNER JOIN stations s1 ON t.departure_station_id = s1.id
        INNER JOIN stations s2 ON t.arrival_station_id = s2.id
        LEFT JOIN villes v1 ON v1.id = s1.id_ville
        LEFT JOIN villes v2 ON v2.id = s2.id_ville
        LEFT JOIN tickets tk ON b.id = tk.booking_id
        WHERE b.client_id = ?
        ORDER BY b.created_at DESC
    ");
    $stmt->execute([$user['id']]);
    $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Formater les résultats
    $formattedBookings = array_map(function($booking) {
        return [
            'id' => (int)$booking['id'],
            'reservation_code' => $booking['reservation_code'],
            'seat_number' => $booking['seat_number'],
            'passenger_name' => $booking['passenger_name'],
            'passenger_phone' => $booking['passenger_phone'],
            'passenger_email' => $booking['passenger_email'],
            'total_price' => (float)$booking['total_price'],
            'status' => $booking['status'],
            'created_at' => $booking['created_at'],
            'trip' => [
                'id' => (int)$booking['trip_id'],
                'departure_date' => $booking['departure_date'],
                'departure_time' => substr($booking['departure_time'], 0, 5),
                'arrival_date' => $booking['arrival_date'],
                'arrival_time' => substr($booking['arrival_time'], 0, 5),
                'company_name' => $booking['company_name'],
                'company_logo' => $booking['company_logo'],
                'bus_label' => $booking['bus_label'],
                'bus_type' => $booking['bus_type'],
                'departure_station' => $booking['departure_station'],
                'departure_city' => $booking['departure_city'],
                'arrival_station' => $booking['arrival_station'],
                'arrival_city' => $booking['arrival_city'],
            ],
            'ticket' => $booking['ticket_id'] ? [
                'id' => (int)$booking['ticket_id'],
                'qr_payload' => $booking['qr_payload'],
                'status' => $booking['ticket_status']
            ] : null
        ];
    }, $bookings);

    echo json_encode([
        'success' => true,
        'bookings' => $formattedBookings,
        'count' => count($formattedBookings)
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (PDOException $e) {
    error_log('Erreur client_bookings.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erreur serveur.']);
} catch (Throwable $e) {
    error_log('Erreur inattendue client_bookings.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erreur serveur.']);
}

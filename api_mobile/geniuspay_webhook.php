<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/GeniusPayClient.php';
require_once __DIR__ . '/../services/BookingCheckout.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo 'method';
    exit;
}

$rawBody = file_get_contents('php://input');
$rawBody = $rawBody === false ? '' : $rawBody;
$signature = $_SERVER['HTTP_X_GENIUSPAY_SIGNATURE'] ?? null;
$timestamp = $_SERVER['HTTP_X_GENIUSPAY_TIMESTAMP'] ?? null;
$deliveryId = trim((string) ($_SERVER['HTTP_X_GENIUSPAY_DELIVERY'] ?? ''));

$client = new GeniusPayClient();
if (!GeniusPayClient::verifySignature($rawBody, $signature, $timestamp, $client->webhookSecret())) {
    http_response_code(401);
    echo 'invalid signature';
    exit;
}

try {
    $pdo = Database::getInstance()->getConnection();

    if ($deliveryId !== '') {
        $known = $pdo->prepare('SELECT delivery_id FROM geniuspay_webhook_deliveries WHERE delivery_id = :id LIMIT 1');
        $known->execute([':id' => mb_substr($deliveryId, 0, 80)]);
        if ($known->fetchColumn()) {
            http_response_code(200);
            echo 'duplicate';
            exit;
        }
    }

    $event = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($event)) {
        throw new RuntimeException('Corps webhook illisible.');
    }

    $reference = trim((string) ($event['transaction_ref'] ?? ($event['data']['external_reference'] ?? '')));
    if ($reference !== '') {
        $checkout = new BookingCheckout($pdo);
        $checkout->reconcile($reference);
    }

    if ($deliveryId !== '') {
        $insert = $pdo->prepare(
            'INSERT INTO geniuspay_webhook_deliveries (delivery_id, processed_at) VALUES (:id, NOW())'
        );
        $insert->execute([':id' => mb_substr($deliveryId, 0, 80)]);
    }

    http_response_code(200);
    echo 'ok';
} catch (Throwable $exception) {
    error_log('geniuspay_webhook.php : ' . $exception->getMessage());
    http_response_code(500);
    echo 'retry';
}

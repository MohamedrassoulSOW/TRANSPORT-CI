<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/http.php';

final class SmsSender
{
    public function send(string $phone, string $message): bool
    {
        $url = trim((string) ($_ENV['SMS_HTTP_URL'] ?? $_SERVER['SMS_HTTP_URL'] ?? ''));
        if ($url === '') {
            if (!transportci_is_production()) {
                error_log('SMS non configuré. Message pour ' . $phone . ' : ' . $message);
            }

            return false;
        }

        $payload = json_encode([
            'to' => $phone,
            'message' => $message,
            'sender' => (string) ($_ENV['SMS_SENDER'] ?? $_SERVER['SMS_SENDER'] ?? 'TransportCI'),
        ], JSON_UNESCAPED_UNICODE);

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        $apiKey = trim((string) ($_ENV['SMS_API_KEY'] ?? $_SERVER['SMS_API_KEY'] ?? ''));
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }

        $handle = curl_init($url);
        if ($handle === false) {
            return false;
        }

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
        ]);
        curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return $status >= 200 && $status < 300;
    }
}

<?php

declare(strict_types=1);

final class GeniusPayException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message
    ) {
        parent::__construct($message);
    }
}

final class GeniusPayClient
{
    private string $baseUrl;
    private string $secretKey;
    private string $webhookSecret;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) ($_ENV['GENIUSPAY_API_BASE'] ?? $_SERVER['GENIUSPAY_API_BASE'] ?? 'https://api.geniuspay.ci/v2'), '/');
        $this->secretKey = trim((string) ($_ENV['GENIUSPAY_SECRET_KEY'] ?? $_SERVER['GENIUSPAY_SECRET_KEY'] ?? ''));
        $this->webhookSecret = trim((string) ($_ENV['GENIUSPAY_WEBHOOK_SECRET'] ?? $_SERVER['GENIUSPAY_WEBHOOK_SECRET'] ?? ''));
    }

    public function isConfigured(): bool
    {
        return $this->secretKey !== '';
    }

    public function webhookSecret(): string
    {
        return $this->webhookSecret;
    }

    public function initiate(array $payload): array
    {
        return $this->request('POST', '/payments/initiate', $payload);
    }

    public function getPayment(string $reference): array
    {
        return $this->request('GET', '/payments/' . rawurlencode($reference), null);
    }

    public static function verifySignature(
        string $rawBody,
        ?string $signatureHeader,
        ?string $timestampHeader,
        string $secret,
        ?int $now = null
    ): bool {
        if ($signatureHeader === null || $signatureHeader === '' || $timestampHeader === null || $secret === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $signatureHeader) as $pair) {
            $separator = strpos($pair, '=');
            if ($separator === false) {
                continue;
            }
            $parts[trim(substr($pair, 0, $separator))] = trim(substr($pair, $separator + 1));
        }

        $timestamp = $parts['t'] ?? '';
        $signature = $parts['v1'] ?? '';
        if ($timestamp === '' || $signature === '' || $timestamp !== trim($timestampHeader) || !ctype_digit($timestamp)) {
            return false;
        }

        if (abs(($now ?? time()) - (int) $timestamp) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);

        return hash_equals($expected, $signature);
    }

    private function request(string $method, string $path, ?array $body): array
    {
        if (!$this->isConfigured()) {
            throw new GeniusPayException(503, 'GeniusPay n’est pas configuré.');
        }

        $handle = curl_init($this->baseUrl . $path);
        if ($handle === false) {
            throw new GeniusPayException(500, 'Impossible de contacter GeniusPay.');
        }

        $headers = [
            'Authorization: Bearer ' . $this->secretKey,
            'Accept: application/json',
            'Content-Type: application/json',
        ];
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        curl_setopt_array($handle, $options);

        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($raw === false) {
            throw new GeniusPayException(502, $error !== '' ? 'GeniusPay injoignable.' : 'Réponse GeniusPay vide.');
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new GeniusPayException($status >= 400 ? $status : 502, 'Réponse GeniusPay illisible.');
        }

        if ($status < 200 || $status >= 300) {
            $message = trim((string) ($decoded['error'] ?? 'Le paiement a été refusé.'));
            throw new GeniusPayException($status, $message !== '' ? $message : 'Le paiement a été refusé.');
        }

        return $decoded;
    }
}

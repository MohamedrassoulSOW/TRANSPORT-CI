<?php

declare(strict_types=1);

require_once __DIR__ . '/database.php';

function transportci_is_production(): bool
{
    $environment = strtolower((string) ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? 'development'));

    return in_array($environment, ['production', 'prod'], true);
}

function transportci_allowed_origins(): array
{
    $origins = [
        'http://localhost:3000',
        'http://127.0.0.1:3000',
    ];

    foreach (['APP_FRONTEND_URL', 'FRONTEND_URL', 'APP_URL'] as $key) {
        $value = trim((string) ($_ENV[$key] ?? $_SERVER[$key] ?? ''));
        if ($value !== '') {
            $origins[] = rtrim($value, '/');
        }
    }

    $extra = trim((string) ($_ENV['ALLOWED_ORIGINS'] ?? $_SERVER['ALLOWED_ORIGINS'] ?? ''));
    if ($extra !== '') {
        foreach (explode(',', $extra) as $origin) {
            $origin = rtrim(trim($origin), '/');
            if ($origin !== '') {
                $origins[] = $origin;
            }
        }
    }

    return array_values(array_unique($origins));
}

function transportci_send_cors(array $methods): void
{
    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    $allowed = transportci_allowed_origins();

    if ($origin !== '' && in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }

    header('Access-Control-Allow-Methods: ' . implode(', ', $methods));
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
}

function transportci_public_base_url(): ?string
{
    $configured = trim((string) ($_ENV['APP_PUBLIC_URL'] ?? $_ENV['APP_FRONTEND_URL'] ?? $_SERVER['APP_PUBLIC_URL'] ?? $_SERVER['APP_FRONTEND_URL'] ?? ''));
    if ($configured === '') {
        return null;
    }

    $host = strtolower((string) parse_url($configured, PHP_URL_HOST));
    if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
        return null;
    }

    if (filter_var($host, FILTER_VALIDATE_IP)
        && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return null;
    }

    return rtrim($configured, '/');
}

function transportci_forbid_local_tools(): void
{
    if (!transportci_is_production()) {
        return;
    }

    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Introuvable.'], JSON_UNESCAPED_UNICODE);
    exit;
}

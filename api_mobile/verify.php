<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Méthode HTTP non autorisée.']);
    exit;
}

require_once __DIR__ . '/../config/database.php';

try {
    $pdo = Database::getInstance()->getConnection();
    $rawBody = file_get_contents('php://input');
    $data = json_decode($rawBody, true);

    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Données invalides.']);
        exit;
    }

    $phone = trim((string) ($data['phone'] ?? $data['phone_number'] ?? ''));
    $email = trim((string) ($data['email'] ?? ''));
    $code = trim((string) ($data['code'] ?? $data['otp'] ?? ''));

    if ($code === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Veuillez saisir le code de vérification.']);
        exit;
    }

    // Clean phone number formats
    $cleanPhone = preg_replace('/[^\d+]/', '', $phone);
    $localPhone = preg_replace('/^\+225/', '', $cleanPhone);
    $fullPhone = str_starts_with($cleanPhone, '+225') ? $cleanPhone : '+225' . ltrim($cleanPhone, '0');

    // Find verification record
    $stmt = $pdo->prepare("
        SELECT id, user_id, code, expires_at, is_verified
        FROM otp_verifications
        WHERE (
            phone_number IN (?, ?, ?)
            OR (email != '' AND email = ?)
        )
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([
        $cleanPhone,
        $localPhone,
        $fullPhone,
        $email,
    ]);
    $otpRecord = $stmt->fetch(PDO::FETCH_ASSOC);

    $isValidCode = false;

    if ($otpRecord) {
        if ($otpRecord['code'] === $code) {
            $expiresAt = new DateTimeImmutable($otpRecord['expires_at']);
            if ($expiresAt >= new DateTimeImmutable()) {
                $isValidCode = true;
            } else {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Le code a expiré. Veuillez en demander un nouveau.']);
                exit;
            }
        }
    }

    if (!$isValidCode) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Code de vérification incorrect.']);
        exit;
    }

    // Mark OTP as verified
    if ($otpRecord) {
        $updateOtp = $pdo->prepare("UPDATE otp_verifications SET is_verified = 1 WHERE id = ?");
        $updateOtp->execute([$otpRecord['id']]);
    }

    // Locate user
    $user = null;
    if ($otpRecord && !empty($otpRecord['user_id'])) {
        $userStmt = $pdo->prepare("SELECT id, first_name, last_name, email, phone_number, role FROM users WHERE id = ? LIMIT 1");
        $userStmt->execute([(int)$otpRecord['user_id']]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$user) {
        $userStmt = $pdo->prepare("
            SELECT id, first_name, last_name, email, phone_number, role
            FROM users
            WHERE (
                (phone_number IS NOT NULL AND phone_number IN (?, ?, ?))
                OR (email != '' AND email = ?)
            )
            LIMIT 1
        ");
        $userStmt->execute([
            $cleanPhone,
            $localPhone,
            $fullPhone,
            $email,
        ]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$user) {
        echo json_encode([
            'success' => true,
            'message' => 'Numéro vérifié avec succès.',
            'user' => null,
            'token' => null,
        ]);
        exit;
    }

    // Generate auth token for auto-login
    $plainToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $plainToken);
    $tokenExpires = (new DateTimeImmutable('+30 days'))->format('Y-m-d H:i:s');

    $insertToken = $pdo->prepare("
        INSERT INTO auth_tokens (user_id, token_hash, expires_at)
        VALUES (?, ?, ?)
    ");
    $insertToken->execute([
        $user['id'],
        $tokenHash,
        $tokenExpires,
    ]);

    $displayName = trim($user['first_name'] . ' ' . $user['last_name']);
    try {
        require_once __DIR__ . '/../models/CompanySession.php';
        CompanySession::recordForUser(
            $pdo,
            (int) $user['id'],
            $tokenHash,
            $displayName !== '' ? $displayName : 'Utilisateur',
            (string) ($user['role'] ?? 'client')
        );
    } catch (Throwable $exception) {
        error_log('Enregistrement de session compagnie impossible : ' . $exception->getMessage());
    }

    echo json_encode([
        'success' => true,
        'message' => 'Votre compte est vérifié avec succès.',
        'token' => $plainToken,
        'user' => [
            'id' => (int) $user['id'],
            'nom' => $displayName,
            'email' => $user['email'],
            'phone' => $user['phone_number'],
            'role' => $user['role'] ?? 'client',
        ],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erreur serveur: ' . $e->getMessage()]);
}

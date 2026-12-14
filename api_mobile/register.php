<?php
declare(strict_types=1);

header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=utf-8');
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

require_once __DIR__ . '/../config/http.php';
require_once __DIR__ . '/../services/PhoneNumber.php';

$data = json_decode((string) file_get_contents('php://input'), true);

if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Format de données invalide.']);
    exit;
}

$fullName = trim((string) ($data['nom_complet'] ?? $data['full_name'] ?? ''));
$firstName = trim((string) ($data['first_name'] ?? ''));
$lastName = trim((string) ($data['last_name'] ?? ''));

if ($fullName !== '') {
    $parts = preg_split('/\s+/', $fullName, 2);
    $firstName = $parts[0] ?? '';
    $lastName = $parts[1] ?? $parts[0];
}

$rawIdentifier = trim((string) ($data['identifier'] ?? $data['email'] ?? $data['phone'] ?? $data['phone_number'] ?? $data['telephone'] ?? ''));
$pin = trim((string) ($data['pin'] ?? $data['password'] ?? ''));

if ($firstName === '' || $lastName === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Veuillez renseigner votre nom complet.']);
    exit;
}

$email = null;
$phone = null;
if (str_contains($rawIdentifier, '@')) {
    $email = strtolower($rawIdentifier);
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Veuillez saisir une adresse mail valide.']);
        exit;
    }
} else {
    $phone = PhoneNumber::normalizeIvoryCoast($rawIdentifier);
    if ($phone === null) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Saisissez un numéro ivoirien à 10 chiffres ou une adresse mail.']);
        exit;
    }
}

$isPin = preg_match('/^\d{4,6}$/', $pin) === 1;
if (!$isPin && (strlen($pin) < 6 || strlen($pin) > 72)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Le mot de passe doit contenir au moins 6 caractères.']);
    exit;
}

try {
    $pdo = Database::getInstance()->getConnection();
    $pdo->beginTransaction();

    if ($phone !== null) {
        $phoneVariants = PhoneNumber::variants($phone);
        $phonePlaceholders = [];
        $phoneParameters = [];
        foreach ($phoneVariants as $index => $phoneVariant) {
            $placeholder = ':phone_' . $index;
            $phonePlaceholders[] = $placeholder;
            $phoneParameters[$placeholder] = $phoneVariant;
        }
        $checkPhone = $pdo->prepare(
            'SELECT id FROM users WHERE phone_number IN (' . implode(', ', $phonePlaceholders) . ') LIMIT 1'
        );
        $checkPhone->execute($phoneParameters);
        if ($checkPhone->fetch()) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'Un compte existe déjà avec ce numéro de téléphone.']);
            exit;
        }
    }

    if ($email !== null) {
        $checkEmail = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $checkEmail->execute([':email' => $email]);
        if ($checkEmail->fetch()) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'Un compte existe déjà avec cette adresse mail.']);
            exit;
        }
    }

    $passwordHash = password_hash($pin, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare(
        "INSERT INTO users (first_name, last_name, email, phone_number, password_hash, role, is_active)
         VALUES (:first_name, :last_name, :email, :phone_number, :password_hash, 'client', 1)"
    );
    $stmt->execute([
        ':first_name' => $firstName,
        ':last_name' => $lastName,
        ':email' => $email,
        ':phone_number' => $phone,
        ':password_hash' => $passwordHash,
    ]);
    $newUserId = (int) $pdo->lastInsertId();
    $displayName = trim($firstName . ' ' . $lastName);
    $verificationToken = null;
    $confirmEmail = $email !== null && transportci_is_production();

    if ($confirmEmail) {
        require_once __DIR__ . '/../services/AccountVerification.php';
        $verificationToken = AccountVerification::issue($pdo, $newUserId);
    } else {
        if ($email !== null) {
            $verifyNow = $pdo->prepare('UPDATE users SET email_verified_at = NOW() WHERE id = :id');
            $verifyNow->execute([':id' => $newUserId]);
        }
        $plainToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $plainToken);
        $tokenExpiresAt = (new DateTimeImmutable('+30 days'))->format('Y-m-d H:i:s');
        $tokenStatement = $pdo->prepare(
            'INSERT INTO auth_tokens (user_id, token_hash, expires_at) VALUES (:user_id, :token_hash, :expires_at)'
        );
        $tokenStatement->execute([
            ':user_id' => $newUserId,
            ':token_hash' => $tokenHash,
            ':expires_at' => $tokenExpiresAt,
        ]);
    }

    $pdo->commit();

    if ($confirmEmail && $verificationToken !== null) {
        $mailSent = AccountVerification::sendLink($email, $displayName, $verificationToken);
        echo json_encode([
            'success' => true,
            'verification_required' => true,
            'email' => $email,
            'message' => $mailSent
                ? 'Un mail de confirmation a été envoyé. Ouvrez-le pour activer le compte.'
                : 'Le compte est créé, mais le mail de confirmation n’a pas pu partir. Demandez un nouvel envoi.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'success' => true,
        'message' => 'Compte créé avec succès.',
        'token' => $plainToken,
        'user' => [
            'id' => $newUserId,
            'nom' => $displayName,
            'email' => $email,
            'phone' => $phone,
            'role' => 'client',
        ],
    ], JSON_UNESCAPED_UNICODE);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Erreur inscription client : ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erreur serveur.']);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Erreur inattendue inscription client : ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erreur serveur.']);
}

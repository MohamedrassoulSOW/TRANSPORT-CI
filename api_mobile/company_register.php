<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Requested-With');

function companyRegisterResponse(bool $success, string $message, int $status, array $extra = []): never
{
    http_response_code($status);
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    companyRegisterResponse(false, 'Méthode HTTP non autorisée.', 405);
}

require_once __DIR__ . '/../config/http.php';

$input = json_decode(file_get_contents('php://input'), true);
$firstName = trim((string) ($input['first_name'] ?? ''));
$lastName = trim((string) ($input['last_name'] ?? ''));
$email = strtolower(trim((string) ($input['email'] ?? '')));
$password = (string) ($input['password'] ?? '');
$phone = trim((string) ($input['phone'] ?? $input['phone_number'] ?? ''));
$companyName = trim((string) ($input['company_name'] ?? ''));

if ($firstName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    companyRegisterResponse(false, 'Tous les champs obligatoires doivent être valides.', 422);
}

if (strlen($password) < 6) {
    companyRegisterResponse(false, 'Le mot de passe doit contenir au moins 6 caractères.', 422);
}

try {
    $pdo = Database::getInstance()->getConnection();
    $pdo->beginTransaction();

    $checkUser = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
    $checkUser->execute([':email' => $email]);
    $existingUser = $checkUser->fetch(PDO::FETCH_ASSOC);

    if ($existingUser) {
        $userId = (int) $existingUser['id'];
        $updateStmt = $pdo->prepare('UPDATE users SET first_name = :first_name, last_name = :last_name, phone_number = :phone, password_hash = :password_hash, role = "assistant" WHERE id = :id');
        $updateStmt->execute([
            ':first_name' => $firstName,
            ':last_name' => $lastName !== '' ? $lastName : $firstName,
            ':phone' => $phone !== '' ? $phone : null,
            ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ':id' => $userId,
        ]);
    } else {
        $insertUser = $pdo->prepare("INSERT INTO users (first_name, last_name, email, phone_number, password_hash, role) VALUES (:first_name, :last_name, :email, :phone, :password_hash, 'assistant')");
        $insertUser->execute([
            ':first_name' => $firstName,
            ':last_name' => $lastName !== '' ? $lastName : $firstName,
            ':email' => $email,
            ':phone' => $phone !== '' ? $phone : null,
            ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ]);
        $userId = (int) $pdo->lastInsertId();
    }

    $companyId = null;
    if ($companyName !== '') {
        $compStmt = $pdo->prepare('SELECT id FROM companies WHERE name = :name LIMIT 1');
        $compStmt->execute([':name' => $companyName]);
        $comp = $compStmt->fetch(PDO::FETCH_ASSOC);

        if ($comp) {
            $companyId = (int) $comp['id'];
        } else {
            $insertComp = $pdo->prepare('INSERT INTO companies (name, is_active, rating, reviews_count) VALUES (:name, 1, 0, 0)');
            $insertComp->execute([':name' => $companyName]);
            $companyId = (int) $pdo->lastInsertId();
        }

        // Link in company_users
        $linkStmt = $pdo->prepare('INSERT INTO company_users (company_id, user_id, role) VALUES (:company_id, :user_id, "owner") ON DUPLICATE KEY UPDATE role = "owner"');
        $linkStmt->execute([
            ':company_id' => $companyId,
            ':user_id' => $userId,
        ]);
    }

    $otpCode = '';
    $cleanPhone = '';
    if ($phone !== '' || $email !== '') {
        $cleanPhone = preg_replace('/[^\d+]/', '', $phone) ?? '';
        $otpCode = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        $otpStmt = $pdo->prepare('INSERT INTO otp_verifications (user_id, phone_number, email, code, expires_at, is_verified) VALUES (:user_id, :phone, :email, :code, DATE_ADD(NOW(), INTERVAL 15 MINUTE), 0)');
        $otpStmt->execute([
            ':user_id' => $userId,
            ':phone' => $cleanPhone !== '' ? $cleanPhone : $phone,
            ':email' => $email,
            ':code' => $otpCode,
        ]);
    }

    $pdo->commit();

    $mailSent = false;
    try {
        if ($cleanPhone !== '' && $otpCode !== '') {
            require_once __DIR__ . '/../services/SmsSender.php';
            (new SmsSender())->send($cleanPhone, 'Votre code TransportCI est ' . $otpCode . '. Il expire dans 15 minutes.');
        }
        if ($email !== '' && $otpCode !== '') {
            require_once __DIR__ . '/../services/EmailService.php';
            $mailSent = (new EmailService())->sendVerificationCodeEmail($email, trim($firstName . ' ' . $lastName), $otpCode);
        }
    } catch (Throwable $deliveryError) {
        error_log('company_register.php envoi : ' . $deliveryError->getMessage());
    }

    $extra = [
        'user_id' => $userId,
        'company_id' => $companyId,
    ];
    if (!transportci_is_production() && !$mailSent && $otpCode !== '') {
        $extra['otp_code'] = $otpCode;
    }
    companyRegisterResponse(true, 'Compte assistant créé avec succès.', 201, $extra);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Erreur company_register.php : ' . $exception->getMessage());
    companyRegisterResponse(false, 'Impossible de créer le compte compagnie.', 500);
}
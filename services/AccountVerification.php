<?php

declare(strict_types=1);

require_once __DIR__ . '/EmailService.php';

final class AccountVerification
{
    public static function issue(PDO $pdo, int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $statement = $pdo->prepare(
            'UPDATE users
             SET email_verification_token = :token_hash,
                 email_verification_expires_at = DATE_ADD(NOW(), INTERVAL 24 HOUR)
             WHERE id = :id'
        );
        $statement->execute([
            ':token_hash' => hash('sha256', $token),
            ':id' => $userId,
        ]);

        return $token;
    }

    public static function confirmUrl(string $token): string
    {
        $base = rtrim((string) ($_ENV['APP_FRONTEND_URL'] ?? $_SERVER['APP_FRONTEND_URL'] ?? 'http://localhost:3000'), '/');

        return $base . '/voyageur/verifier-email?token=' . rawurlencode($token);
    }

    public static function sendLink(string $email, string $name, string $token): bool
    {
        return (new EmailService())->sendAccountVerificationEmail($email, $name, self::confirmUrl($token));
    }

    public static function confirm(PDO $pdo, string $token): ?array
    {
        $token = trim($token);
        if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }

        $statement = $pdo->prepare(
            'SELECT id, first_name, last_name, email, phone_number, role, email_verification_expires_at
             FROM users
             WHERE email_verification_token = :token_hash
             LIMIT 1'
        );
        $statement->execute([':token_hash' => hash('sha256', $token)]);
        $user = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            return null;
        }

        $expiresAt = new DateTimeImmutable((string) $user['email_verification_expires_at']);
        if ($expiresAt < new DateTimeImmutable()) {
            return ['expired' => true];
        }

        $update = $pdo->prepare(
            'UPDATE users
             SET email_verified_at = NOW(),
                 email_verification_token = NULL,
                 email_verification_expires_at = NULL,
                 is_active = 1
             WHERE id = :id'
        );
        $update->execute([':id' => (int) $user['id']]);

        return $user;
    }
}

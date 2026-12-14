<?php

declare(strict_types=1);

final class LoginThrottle
{
    public static function assertAllowed(PDO $pdo, string $identifier, string $ipAddress): void
    {
        self::ensureTable($pdo);

        $statement = $pdo->prepare(
            "SELECT COUNT(*) FROM login_attempts
             WHERE success = 0
               AND created_at > (NOW() - INTERVAL 15 MINUTE)
               AND (identifier = :identifier OR ip_address = :ip_address)"
        );
        $statement->execute([
            ':identifier' => mb_substr($identifier, 0, 191),
            ':ip_address' => mb_substr($ipAddress, 0, 45),
        ]);

        if ((int) $statement->fetchColumn() >= 5) {
            http_response_code(429);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'message' => 'Trop de tentatives. Réessayez dans 15 minutes.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    public static function record(PDO $pdo, string $identifier, string $ipAddress, bool $success): void
    {
        self::ensureTable($pdo);

        $statement = $pdo->prepare(
            'INSERT INTO login_attempts (identifier, ip_address, success) VALUES (:identifier, :ip_address, :success)'
        );
        $statement->execute([
            ':identifier' => mb_substr($identifier, 0, 191),
            ':ip_address' => mb_substr($ipAddress, 0, 45),
            ':success' => $success ? 1 : 0,
        ]);
    }

    private static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS login_attempts (
                id INT NOT NULL AUTO_INCREMENT,
                identifier VARCHAR(191) NOT NULL,
                ip_address VARCHAR(45) NOT NULL,
                success TINYINT NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_login_attempts_lookup (identifier, created_at),
                KEY idx_login_attempts_ip (ip_address, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }
}

ALTER TABLE bookings
    ADD COLUMN seat_label VARCHAR(10) NULL AFTER seat_number;

UPDATE bookings SET seat_label = seat_number WHERE seat_label IS NULL;

ALTER TABLE payments
    ADD COLUMN reference VARCHAR(64) NULL AFTER transaction_id,
    ADD COLUMN idempotency_key VARCHAR(64) NULL AFTER reference,
    ADD COLUMN geniuspay_transaction_id VARCHAR(64) NULL AFTER idempotency_key,
    ADD COLUMN geniuspay_status VARCHAR(40) NULL AFTER geniuspay_transaction_id,
    ADD COLUMN currency CHAR(3) NOT NULL DEFAULT 'XOF' AFTER geniuspay_status;

CREATE UNIQUE INDEX uniq_payments_reference ON payments (reference);

CREATE TABLE IF NOT EXISTS payment_events (
    id INT NOT NULL AUTO_INCREMENT,
    payment_id INT NULL,
    booking_id INT NULL,
    event_type VARCHAR(80) NOT NULL,
    message VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_payment_events_booking (booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS geniuspay_webhook_deliveries (
    delivery_id VARCHAR(80) NOT NULL,
    processed_at DATETIME NOT NULL,
    PRIMARY KEY (delivery_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
    id INT NOT NULL AUTO_INCREMENT,
    identifier VARCHAR(191) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    success TINYINT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_login_attempts_lookup (identifier, created_at),
    KEY idx_login_attempts_ip (ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

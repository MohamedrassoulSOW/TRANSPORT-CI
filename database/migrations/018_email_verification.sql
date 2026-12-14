ALTER TABLE users
    ADD COLUMN email_verified_at DATETIME NULL AFTER email,
    ADD COLUMN email_verification_token CHAR(64) NULL AFTER email_verified_at,
    ADD COLUMN email_verification_expires_at DATETIME NULL AFTER email_verification_token;

UPDATE users
SET email_verified_at = COALESCE(created_at, NOW())
WHERE email IS NOT NULL
  AND TRIM(email) <> ''
  AND email_verified_at IS NULL;

CREATE INDEX idx_users_email_verification_token ON users (email_verification_token);

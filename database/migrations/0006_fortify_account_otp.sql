-- 0006 — additive Fortify profile and email OTP compatibility.
-- Existing users.id values remain BINARY(16); email and password_hash remain
-- nullable after 0004, and role/ownership columns are not changed.
-- Apply with the existing forward-only runner: php tools/migrate.php

ALTER TABLE users ADD COLUMN first_name VARCHAR(100) NULL AFTER email;
ALTER TABLE users ADD COLUMN last_name VARCHAR(100) NULL AFTER first_name;

-- One current challenge per user and purpose. A resend replaces the previous
-- challenge. Only a keyed hash is stored; the six-digit code is never persisted.
CREATE TABLE IF NOT EXISTS email_otps (
    user_id      BINARY(16)   NOT NULL,
    purpose      VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    email        VARCHAR(190) NOT NULL,
    code_hash    CHAR(64)     NOT NULL,
    expires_at   DATETIME     NOT NULL,
    consumed_at  DATETIME     NULL,
    created_at   DATETIME     NOT NULL,
    PRIMARY KEY (user_id, purpose),
    KEY idx_email_otps_expiry (expires_at),
    CONSTRAINT fk_email_otps_user
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

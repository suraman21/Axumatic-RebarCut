-- 0005 — additive Laravel 13 / Passport 13 compatibility tables.
--
-- Existing internal user keys stay BINARY(16), email/password_hash stay
-- nullable after 0004, roles and all ownership foreign keys stay unchanged.
-- The sole additive users change is nullable email_verified_at metadata below.
-- OAuth client IDs are separate CHAR(36) UUIDs; OAuth user_id columns use the
-- same bytes as users.id.
--
-- Apply with the existing forward-only runner:
--   php tools/migrate.php
-- Do not run Laravel's default users/cache/jobs migrations over this database.
-- The only users-table change is additive verification metadata; existing
-- values and all identity/ownership columns remain untouched.
ALTER TABLE users ADD COLUMN email_verified_at DATETIME NULL AFTER password_hash;

CREATE TABLE IF NOT EXISTS password_reset_tokens (
    email       VARCHAR(190) NOT NULL,
    token       VARCHAR(255) NOT NULL,
    created_at  DATETIME NULL,
    PRIMARY KEY (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oauth_clients (
    id           CHAR(36)     NOT NULL,
    owner_type   VARCHAR(255) NULL,
    owner_id     BINARY(16)   NULL,
    name         VARCHAR(255) NOT NULL,
    secret       VARCHAR(255) NULL,
    provider     VARCHAR(255) NULL,
    redirect_uris TEXT         NOT NULL,
    grant_types  TEXT         NOT NULL,
    revoked      TINYINT(1)   NOT NULL DEFAULT 0,
    created_at   DATETIME     NULL,
    updated_at   DATETIME     NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oauth_auth_codes (
    id         CHAR(80)   NOT NULL,
    user_id    BINARY(16) NOT NULL,
    client_id  CHAR(36)   NOT NULL,
    scopes     TEXT       NULL,
    revoked    TINYINT(1) NOT NULL DEFAULT 0,
    expires_at DATETIME   NULL,
    PRIMARY KEY (id),
    KEY idx_oauth_auth_codes_client (client_id),
    KEY idx_oauth_auth_codes_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oauth_access_tokens (
    id         CHAR(80)   NOT NULL,
    user_id    BINARY(16) NULL,
    client_id  CHAR(36)   NOT NULL,
    name       VARCHAR(255) NULL,
    scopes     TEXT       NULL,
    revoked    TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME   NULL,
    updated_at DATETIME   NULL,
    expires_at DATETIME   NULL,
    PRIMARY KEY (id),
    KEY idx_oauth_access_tokens_user (user_id),
    KEY idx_oauth_access_tokens_client (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oauth_refresh_tokens (
    id              CHAR(80)   NOT NULL,
    access_token_id CHAR(80)   NOT NULL,
    revoked         TINYINT(1) NOT NULL DEFAULT 0,
    expires_at      DATETIME   NULL,
    PRIMARY KEY (id),
    KEY idx_oauth_refresh_tokens_access (access_token_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Passport 13 includes this table in its package schema. The V1 provider
-- disables device-code grants, but keeping the additive table makes package
-- upgrades and later explicitly approved flows non-destructive.
CREATE TABLE IF NOT EXISTS oauth_device_codes (
    id               CHAR(80)   NOT NULL,
    user_id          BINARY(16) NULL,
    client_id        CHAR(36)   NOT NULL,
    user_code        CHAR(8)    NOT NULL,
    scopes           TEXT       NOT NULL,
    revoked          TINYINT(1) NOT NULL DEFAULT 0,
    user_approved_at DATETIME   NULL,
    last_polled_at   DATETIME   NULL,
    expires_at       DATETIME   NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_oauth_device_codes_user_code (user_code),
    KEY idx_oauth_device_codes_client (client_id),
    KEY idx_oauth_device_codes_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

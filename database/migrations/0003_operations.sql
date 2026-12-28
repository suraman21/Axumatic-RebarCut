-- 0003 — operations: advisory locks and per-account settings.
-- The lock table is how concurrency is limited without any background worker
-- (ADR-0002): one row per key, with a TTL so a crashed request self-heals.

CREATE TABLE IF NOT EXISTS account_locks (
    lock_key     VARCHAR(64) NOT NULL,
    owner_token  CHAR(36)    NOT NULL,
    acquired_at  DATETIME    NOT NULL,
    expires_at   DATETIME    NOT NULL,
    PRIMARY KEY (lock_key),
    KEY idx_locks_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
    name       VARCHAR(64) NOT NULL,
    value      JSON        NOT NULL,
    updated_at DATETIME    NOT NULL,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

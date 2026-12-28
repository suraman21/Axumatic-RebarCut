-- 0001 — accounts, uploads, sheets, mapping versions and the normalised schedule.
-- Target: MariaDB 10.4+ and 11.4 (production). No 10.6+/11-only syntax.

CREATE TABLE IF NOT EXISTS users (
    id            BINARY(16)   NOT NULL,
    email         VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role          ENUM('admin','member') NOT NULL DEFAULT 'member',
    created_at    DATETIME     NOT NULL,
    updated_at    DATETIME     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS uploads (
    id            BINARY(16)   NOT NULL,
    user_id       BINARY(16)   NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_path   VARCHAR(512) NOT NULL,
    sha256        CHAR(64)     NOT NULL,
    size_bytes    INT UNSIGNED NOT NULL,
    mime          VARCHAR(100) NOT NULL DEFAULT '',
    status        ENUM('uploaded','parsed','failed') NOT NULL DEFAULT 'uploaded',
    parse_ms      INT UNSIGNED NULL,
    created_at    DATETIME     NOT NULL,
    PRIMARY KEY (id),
    KEY idx_uploads_user_created (user_id, created_at),
    KEY idx_uploads_sha256 (sha256),
    CONSTRAINT fk_uploads_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sheets (
    id          BINARY(16)   NOT NULL,
    upload_id   BINARY(16)   NOT NULL,
    name        VARCHAR(120) NOT NULL,
    sheet_index SMALLINT UNSIGNED NOT NULL,
    header_row  INT UNSIGNED NULL,
    row_count   INT UNSIGNED NOT NULL DEFAULT 0,
    selected    TINYINT(1)   NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    KEY idx_sheets_upload (upload_id, sheet_index),
    CONSTRAINT fk_sheets_upload FOREIGN KEY (upload_id) REFERENCES uploads (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mapping_versions (
    id         BINARY(16)   NOT NULL,
    upload_id  BINARY(16)   NOT NULL,
    version    INT UNSIGNED NOT NULL,
    columns    JSON         NOT NULL,
    units      JSON         NOT NULL,
    created_by BINARY(16)   NULL,
    created_at DATETIME     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_mapping_version (upload_id, version),
    KEY idx_mapping_upload (upload_id),
    CONSTRAINT fk_mapping_upload FOREIGN KEY (upload_id) REFERENCES uploads (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bbs_rows (
    id                 BINARY(16)   NOT NULL,
    upload_id          BINARY(16)   NOT NULL,
    sheet_id           BINARY(16)   NULL,
    mapping_version_id BINARY(16)   NULL,
    source_row         INT UNSIGNED NOT NULL,
    bar_mark           VARCHAR(64)  NOT NULL DEFAULT '',
    diameter_mm        SMALLINT UNSIGNED NULL,
    grade              VARCHAR(32)  NULL,
    length_mm          INT UNSIGNED NOT NULL,
    quantity           INT UNSIGNED NOT NULL,
    member_ref         VARCHAR(120) NULL,
    notes              VARCHAR(255) NULL,
    status             ENUM('valid','warning','error','excluded') NOT NULL DEFAULT 'valid',
    error_code         VARCHAR(16)  NULL,
    raw                JSON         NULL,
    PRIMARY KEY (id),
    KEY idx_bbs_upload_status (upload_id, mapping_version_id, status),
    KEY idx_bbs_upload_mark (upload_id, bar_mark),
    CONSTRAINT fk_bbs_upload FOREIGN KEY (upload_id) REFERENCES uploads (id) ON DELETE CASCADE,
    CONSTRAINT fk_bbs_sheet FOREIGN KEY (sheet_id) REFERENCES sheets (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

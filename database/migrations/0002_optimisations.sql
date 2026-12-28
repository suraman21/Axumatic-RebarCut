-- 0002 — optimisation snapshots: groups, patterns, bars and traceable pieces.
-- Immutable by design (docs/DATA-MODEL.md §3.6-3.9): nothing here is updated
-- after insert, so a printed cutting plan can always be reproduced.

CREATE TABLE IF NOT EXISTS optimisations (
    id                 BINARY(16)   NOT NULL,
    upload_id          BINARY(16)   NOT NULL,
    mapping_version_id BINARY(16)   NULL,
    params             JSON         NOT NULL,
    params_hash        CHAR(64)     NOT NULL,
    status             ENUM('queued','running','succeeded','failed') NOT NULL DEFAULT 'queued',
    error_code         VARCHAR(16)  NULL,
    exit_code          TINYINT      NULL,
    parse_ms           INT UNSIGNED NULL,
    solve_ms           INT UNSIGNED NULL,
    total_ms           INT UNSIGNED NULL,
    result_bytes       INT UNSIGNED NULL,
    engine             VARCHAR(64)  NULL,
    git_commit         CHAR(40)     NULL,
    created_at         DATETIME     NOT NULL,
    finished_at        DATETIME     NULL,
    PRIMARY KEY (id),
    KEY idx_opt_upload (upload_id, created_at),
    KEY idx_opt_hash (params_hash),
    CONSTRAINT fk_opt_upload FOREIGN KEY (upload_id) REFERENCES uploads (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS optimisation_groups (
    id                   BINARY(16)   NOT NULL,
    optimisation_id      BINARY(16)   NOT NULL,
    diameter_mm          SMALLINT UNSIGNED NOT NULL,
    grade                VARCHAR(32)  NOT NULL,
    stock_len_mm         INT UNSIGNED NOT NULL,
    kerf_mm              SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    trim_mm              SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    min_reusable_mm      INT UNSIGNED NOT NULL DEFAULT 0,
    bars_used            INT UNSIGNED NOT NULL,
    total_pieces         INT UNSIGNED NOT NULL,
    useful_mm            BIGINT UNSIGNED NOT NULL,
    kerf_loss_mm         BIGINT UNSIGNED NOT NULL,
    trim_loss_mm         BIGINT UNSIGNED NOT NULL,
    reusable_offcut_mm   BIGINT UNSIGNED NOT NULL,
    scrap_mm             BIGINT UNSIGNED NOT NULL,
    total_consumption_mm BIGINT UNSIGNED NOT NULL,
    utilisation_pct      DECIMAL(6,2) NOT NULL,
    waste_pct            DECIMAL(6,2) NOT NULL,
    lower_bound_bars     INT UNSIGNED NOT NULL,
    lp_bound             DECIMAL(18,6) NULL,
    optimality           ENUM('PROVEN_OPTIMAL','BEST_FOUND','FEASIBLE') NOT NULL,
    gap_pct              DECIMAL(6,2) NULL,
    solver               VARCHAR(64)  NOT NULL DEFAULT '',
    runtime_ms           INT UNSIGNED NULL,
    patterns_count       INT UNSIGNED NOT NULL DEFAULT 0,
    cg_iterations        INT UNSIGNED NOT NULL DEFAULT 0,
    converged            TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_ogroup_opt (optimisation_id),
    CONSTRAINT fk_ogroup_opt FOREIGN KEY (optimisation_id) REFERENCES optimisations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cutting_patterns (
    id              BINARY(16)   NOT NULL,
    group_id        BINARY(16)   NOT NULL,
    signature       VARCHAR(255) NOT NULL,
    pieces          JSON         NOT NULL,
    multiplicity    INT UNSIGNED NOT NULL,
    useful_mm       INT UNSIGNED NOT NULL,
    remainder_mm    INT UNSIGNED NOT NULL,
    remainder_class ENUM('reusable','scrap') NOT NULL,
    PRIMARY KEY (id),
    KEY idx_pattern_group (group_id),
    CONSTRAINT fk_pattern_group FOREIGN KEY (group_id) REFERENCES optimisation_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bars (
    id              BINARY(16)   NOT NULL,
    group_id        BINARY(16)   NOT NULL,
    bar_index       INT UNSIGNED NOT NULL,
    pattern_id      BINARY(16)   NULL,
    useful_mm       INT UNSIGNED NOT NULL,
    kerf_mm         INT UNSIGNED NOT NULL,
    trim_mm         INT UNSIGNED NOT NULL,
    remainder_mm    INT UNSIGNED NOT NULL,
    remainder_class ENUM('reusable','scrap') NOT NULL,
    PRIMARY KEY (id),
    KEY idx_bars_group (group_id, bar_index),
    CONSTRAINT fk_bars_group FOREIGN KEY (group_id) REFERENCES optimisation_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_bars_pattern FOREIGN KEY (pattern_id) REFERENCES cutting_patterns (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bar_pieces (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bar_id     BINARY(16)   NOT NULL,
    ordinal    SMALLINT UNSIGNED NOT NULL,
    length_mm  INT UNSIGNED NOT NULL,
    bbs_row_id BINARY(16)   NULL,
    PRIMARY KEY (id),
    KEY idx_piece_bar (bar_id, ordinal),
    KEY idx_piece_row (bbs_row_id),
    CONSTRAINT fk_piece_bar FOREIGN KEY (bar_id) REFERENCES bars (id) ON DELETE CASCADE,
    CONSTRAINT fk_piece_row FOREIGN KEY (bbs_row_id) REFERENCES bbs_rows (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

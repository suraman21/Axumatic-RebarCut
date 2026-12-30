-- 0004 — provider-independent accounts and external identity references.
-- RebarCut users keep their permanent BINARY(16) UUID primary keys. Clerk (or
-- a future PHP provider) is represented only by auth_identities rows.

-- Clerk-managed accounts do not have a local password, and some sign-in
-- methods do not have an email address. NULL is intentional; no placeholder
-- email or password hash is invented.
ALTER TABLE users MODIFY email VARCHAR(190) NULL;
ALTER TABLE users MODIFY password_hash VARCHAR(255) NULL;

CREATE TABLE IF NOT EXISTS auth_identities (
    id           BINARY(16)   NOT NULL,
    user_id      BINARY(16)   NOT NULL,
    -- Provider names are restricted to ASCII by UserRepository. External
    -- identifiers are compared as exact bytes (case-sensitive), and the
    -- 32 + 191 byte unique key stays within older MariaDB/InnoDB limits.
    provider     VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    external_id  VARBINARY(191) NOT NULL,
    created_at   DATETIME     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_auth_identity_provider_external (provider, external_id),
    UNIQUE KEY uq_auth_identity_user_provider (user_id, provider),
    CONSTRAINT fk_auth_identities_user
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- uploads.user_id and mapping_versions.created_by already reference users.id
-- (the internal UUID); users.role is backend authorization metadata.
-- optimisations inherit ownership through optimisations.upload_id ->
-- uploads.user_id; no Clerk ID is added to any of those relationships.

-- 0005 — remove the account/authentication schema.
-- Schedule and plan records are retained. Only account identities and ownership
-- metadata are removed; the file-backed workspace no longer uses either.

DROP TABLE IF EXISTS auth_identities;

ALTER TABLE uploads DROP FOREIGN KEY fk_uploads_user;
ALTER TABLE uploads DROP COLUMN user_id;
ALTER TABLE mapping_versions DROP COLUMN created_by;

DROP TABLE IF EXISTS users;

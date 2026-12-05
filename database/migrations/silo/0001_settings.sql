-- Runtime settings and the sealed secret store (D48; contracts configuration/*, rules configuration.*).
--   * configuration_versions is the Silo layer's history: every change is a new version, never edited or
--     removed (configuration.history). A key's override is its latest version; value NULL: cleared.
--   * configuration_secrets holds each secret sealed (XChaCha20-Poly1305, nonce || ciphertext) with its
--     fingerprint; replacing a secret overwrites the row, so the old value is gone (configuration.secrets).
-- Migrations only add.

CREATE TABLE configuration_versions (
    silo_id        text        NOT NULL DEFAULT silokit_current_silo(),
    version_id     text        PRIMARY KEY CHECK (version_id ~ '^stv_[0-9A-HJKMNP-TV-Z]{26}$'),
    key            text        NOT NULL CHECK (char_length(key) <= 128 AND key ~ '^[a-z][a-z0-9_]{0,31}(\.[a-z][a-z0-9_]{0,47}){1,3}$'
                                   AND key !~ '^(silokit|core|security|ledger|payment)\.'),
    version        integer     NOT NULL CHECK (version >= 1),
    change         text        NOT NULL CHECK (change IN ('set', 'clear', 'rollback')),
    value          jsonb       NULL,
    previous_value jsonb       NULL,
    rolled_back_to integer     NULL CHECK (rolled_back_to >= 1),
    reason         text        NOT NULL CHECK (char_length(reason) BETWEEN 1 AND 500),
    changed_by     text        NOT NULL CHECK (changed_by ~ '^(psn|spn)_[0-9A-HJKMNP-TV-Z]{26}$'),
    change_id      text        NULL CHECK (change_id ~ '^chg_[0-9A-HJKMNP-TV-Z]{26}$'),
    created_at     timestamptz NOT NULL DEFAULT now(),
    UNIQUE (silo_id, key, version),
    CHECK (change <> 'clear' OR (value IS NULL AND rolled_back_to IS NULL)),
    CHECK (change <> 'set' OR (value IS NOT NULL AND rolled_back_to IS NULL)),
    CHECK (change <> 'rollback' OR (rolled_back_to IS NOT NULL AND rolled_back_to < version)),
    CHECK (value IS NULL OR jsonb_typeof(value) <> 'number' OR value::text ~ '^-?[0-9]+$')
);
SELECT silokit_protect_table('configuration_versions');

CREATE FUNCTION configuration_versions_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'setting versions are never changed or removed' USING ERRCODE = 'check_violation';
END $$;
CREATE TRIGGER configuration_versions_append_only BEFORE UPDATE OR DELETE ON configuration_versions
    FOR EACH ROW EXECUTE FUNCTION configuration_versions_append_only();

-- A new version follows the key's latest one, with no gap.
CREATE FUNCTION configuration_versions_next() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    latest integer;
BEGIN
    SELECT max(version) INTO latest FROM configuration_versions WHERE silo_id = NEW.silo_id AND key = NEW.key;
    IF NEW.version <> coalesce(latest, 0) + 1 THEN
        RAISE EXCEPTION 'setting % expects version %', NEW.key, coalesce(latest, 0) + 1 USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER configuration_versions_next BEFORE INSERT ON configuration_versions
    FOR EACH ROW EXECUTE FUNCTION configuration_versions_next();

CREATE TABLE configuration_secrets (
    silo_id     text        NOT NULL DEFAULT silokit_current_silo(),
    ref         text        NOT NULL CHECK (char_length(ref) <= 300 AND ref ~ '^vault://[A-Za-z0-9/_.-]+$' AND position('..' IN ref) = 0),
    key_id      text        NOT NULL CHECK (key_id ~ '^[a-z0-9][a-z0-9_-]{0,31}$'),
    sealed      bytea       NOT NULL CHECK (octet_length(sealed) > 40),
    fingerprint text        NOT NULL CHECK (fingerprint ~ '^[0-9a-f]{16}$'),
    set_by      text        NOT NULL CHECK (set_by ~ '^(psn|spn)_[0-9A-HJKMNP-TV-Z]{26}$'),
    set_at      timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (silo_id, ref)
);
SELECT silokit_protect_table('configuration_secrets');

-- Idempotent changes. request_hash is keyed (HMAC) for secrets, so it reveals nothing about a value.
CREATE TABLE configuration_requests (
    silo_id      text        NOT NULL DEFAULT silokit_current_silo(),
    principal_id text        NOT NULL,
    operation    text        NOT NULL CHECK (operation IN ('setSetting', 'clearSetting', 'rollbackSetting', 'setSecret', 'clearSecret')),
    key_hash     text        NOT NULL CHECK (key_hash ~ '^sha256:[0-9a-f]{64}$'),
    request_hash text        NOT NULL CHECK (request_hash ~ '^sha256:[0-9a-f]{64}$'),
    result       jsonb       NOT NULL,
    created_at   timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (silo_id, principal_id, operation, key_hash)
);
SELECT silokit_protect_table('configuration_requests');

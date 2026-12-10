-- Settings per place inside a Silo (D51, amendment v12.1.18; rules configuration.scope, configuration.history).
--   * configuration_place_versions is each place's history, as configuration_versions is the Silo layer's:
--     every change a new version, never edited or removed. A place is `<scope_type>:<id>` such as
--     rank:park-station; SiloKit keeps no registry of places, and a wildcard is never stored.
--   * Versions count per (key, scope), so each place starts at 1. That is why places have their own table:
--     0001's UNIQUE (silo_id, key, version) stays as it is, and migrations only add.

CREATE TABLE configuration_place_versions (
    silo_id        text        NOT NULL DEFAULT silokit_current_silo(),
    version_id     text        PRIMARY KEY CHECK (version_id ~ '^stv_[0-9A-HJKMNP-TV-Z]{26}$'),
    scope          text        NOT NULL CHECK (scope ~ '^[a-z][a-z0-9_]{0,31}:[a-z0-9][a-z0-9-]{0,63}$'),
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
    UNIQUE (silo_id, key, scope, version),
    CHECK (change <> 'clear' OR (value IS NULL AND rolled_back_to IS NULL)),
    CHECK (change <> 'set' OR (value IS NOT NULL AND rolled_back_to IS NULL)),
    CHECK (change <> 'rollback' OR (rolled_back_to IS NOT NULL AND rolled_back_to < version)),
    CHECK (value IS NULL OR jsonb_typeof(value) <> 'number' OR value::text ~ '^-?[0-9]+$')
);
SELECT silokit_protect_table('configuration_place_versions');

-- Never changed or removed (0001's function raises for any row).
CREATE TRIGGER configuration_place_versions_append_only BEFORE UPDATE OR DELETE ON configuration_place_versions
    FOR EACH ROW EXECUTE FUNCTION configuration_versions_append_only();

-- A new version follows the latest one of the same key and place, with no gap.
CREATE FUNCTION configuration_place_versions_next() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    latest integer;
BEGIN
    SELECT max(version) INTO latest FROM configuration_place_versions
        WHERE silo_id = NEW.silo_id AND key = NEW.key AND scope = NEW.scope;
    IF NEW.version <> coalesce(latest, 0) + 1 THEN
        RAISE EXCEPTION 'setting % at % expects version %', NEW.key, NEW.scope, coalesce(latest, 0) + 1 USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER configuration_place_versions_next BEFORE INSERT ON configuration_place_versions
    FOR EACH ROW EXECUTE FUNCTION configuration_place_versions_next();

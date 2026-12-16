# Changelog

## Unreleased (0.1.0-dev)

- **Settings in the caller's unit of work (D63, amendment v12.1.30).** `SiloSettings::setIn` and `clearIn`
  (module-core-contracts `Settings`, 7b7a573) make the same change as `set`/`clear` inside a `WorkTransaction`
  the caller already holds: the version, audit record, outbox event and idempotency record commit or roll back
  with the caller's work. The context must be the unit of work's Silo (`silokit_current_silo()`), else
  VALIDATION_FAILED. The per-Silo cache is dropped before and after the change, so a rolled-back change is
  never served. `set`/`clear` and `setIn`/`clearIn` share one body and one operation, so the same key replays
  across them. 60 tests, including 5 PostgreSQL tests, pass on PostgreSQL 16 (Docker), 16 Dec 2026.

- **Settings per place (D51, amendment v12.1.18).** Contracts pinned at `951297a` (configuration 0.2.0). A
  definition may name a `scope_type`; `SiloSettings` resolves default < application < Silo < place for a read
  that names a place of that type, changes a place's value through `set`/`clear`/`rollback` with `scope`
  (versions per key and place), lists places with their own value (`overrides`), binds a sensitive change's
  approval to the place, gives Policy and Audit the `scope`, caches per (Silo, place), and publishes
  `SettingChanged.v2` for every change plus `v1` for Silo-layer changes. Silo migration
  `0002_setting_scopes` adds `configuration_place_versions` (a table of its own rather than a column on
  `configuration_versions`, because 0001's `UNIQUE (silo_id, key, version)` would need a DROP, which Core's
  Migrator refuses). 59 tests, including 4 PostgreSQL tests, pass on PostgreSQL 16 (Docker), 10 Dec 2026.

- `ConfigurationPgTest` passes on local PostgreSQL 18 on 5 Dec 2026 (3 tests); a replay is compared in canonical JSON, since jsonb reorders keys.

- **Settings and secrets, adoption track T3.3 (D48).** `ConfigurationModule` (provider,
  `$kit->extension('configuration')`), `Definitions`, `SiloSettings` (contracts `Settings`: layers, history,
  rollback, approved sensitive changes, a per-Silo cache), `Secrets\SealedSecrets` (contracts `SecretStore`,
  XChaCha20-Poly1305, rotatable master keys), `Secrets\ScopedSecrets` (contracts `Secrets`) with the
  environment and key-directory sources, Silo migration `0001_settings`, `Postgres\PgRecords`. Unit and
  conformance tests pass (41); the PostgreSQL test has not run. Approving a sensitive setting needs Core
  `62459a1` or later (D49), and has not been run end to end. Contracts pinned at `dade312`. The manifest now grants
  database access through Core, Policy actions CONFIGURE and READ, and `vault://configuration`, and
  publishes `SettingChanged`. `ConfigurationExtension` (the skeleton placeholder) is replaced by
  `ConfigurationModule`.
- Tests: read the contracts checkout's commit portably, so conformance also runs on Windows.
- Skeleton: Registry extension, least-privilege manifest, unit and manifest conformance tests, CI.

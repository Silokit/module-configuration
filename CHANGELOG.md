# Changelog

## Unreleased (0.1.0-dev)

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

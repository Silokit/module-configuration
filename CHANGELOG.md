# Changelog

## Unreleased (0.1.0-dev)

- **Settings and secrets, adoption track T3.3 (D48).** `ConfigurationModule` (provider,
  `$kit->extension('configuration')`), `Definitions`, `SiloSettings` (contracts `Settings`: layers, history,
  rollback, approved sensitive changes, a per-Silo cache), `Secrets\SealedSecrets` (contracts `SecretStore`,
  XChaCha20-Poly1305, rotatable master keys), `Secrets\ScopedSecrets` (contracts `Secrets`) with the
  environment and key-directory sources, Silo migration `0001_settings`, `Postgres\PgRecords`. Unit and
  conformance tests pass (41); the PostgreSQL test has not run. Changing a sensitive setting fails closed
  until Core accepts the `configuration` change type. Contracts pinned at `dade312`. The manifest now grants
  database access through Core, Policy actions CONFIGURE and READ, and `vault://configuration`, and
  publishes `SettingChanged`. `ConfigurationExtension` (the skeleton placeholder) is replaced by
  `ConfigurationModule`.
- Tests: read the contracts checkout's commit portably, so conformance also runs on Windows.
- Skeleton: Registry extension, least-privilege manifest, unit and manifest conformance tests, CI.

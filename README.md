# silokit/module-configuration: Configuration

> **Status: IN DEVELOPMENT (adoption track T3.3, [D48](https://github.com/Silokit/docs/blob/main/decisions.md#d48)). Settings, history, rollback and the secret sources are unit-tested; the PostgreSQL migration passes its integration test, and approving a sensitive setting end to end needs Core at `62459a1` or later and has not been run (§12). Not released.**

| | |
| --- | --- |
| **Module ID** | `configuration` (`$kit->extension('configuration')`) |
| **Composer** | `silokit/module-configuration` |
| **Platform** | Application Platform |
| **Scheduled** | Application Platform milestone ([D33](https://github.com/Silokit/docs/blob/main/decisions.md#d33)); built early on the adoption track ([D38](https://github.com/Silokit/docs/blob/main/decisions.md#d38) T3.3, [D48](https://github.com/Silokit/docs/blob/main/decisions.md#d48)) |
| **Status** | IN DEVELOPMENT, 0.1.0-dev, not released |
| **Owner** | TBD (`silokit-configuration`) |
| **Architecture** | [SK-ARCH-13 v13.0 Rev 3](https://github.com/Silokit/docs/blob/main/spec/sk-arch-13-r3-PROPOSED.md) §8.8; this module approved by the BDFL on 3 Dec 2026 ([D37](https://github.com/Silokit/docs/blob/main/decisions.md#d37)); scope of this first version: contracts amendment v12.1.16 (D48) |

## 1. Purpose

Give an application and its modules typed, versioned runtime settings, with a history and rollback per Silo, and give module code the secrets it needs by reference, without the secret values ever passing through settings, logs, events or the API.

## 2. What this module must achieve

Built in this version (D48):

- Typed setting definitions, declared by the application and its modules and checked at boot (rule configuration.definition)
- Layers, resolved per read: the definition's default, then the application's value, then the Silo's (G2; rule configuration.layers), then, for a read that names a place of the definition's `scope_type`, that place's (`<scope_type>:<id>`, such as `rank:park-station`; [D51](https://github.com/Silokit/docs/blob/main/decisions.md#d51))
- Silo values set, cleared and rolled back through the API, each change a new, append-only version with a reason (rule configuration.history)
- Sensitive settings changed only with an approved change of type `configuration` bound to the exact change (G6)
- A per-Silo cache with a bounded staleness (default 30 seconds)
- Secrets named by `vault://` references (G3): a sealed per-Silo store an operator writes to, environment variables and a key directory as further sources
- Secrets revealed only to module code, and only within the prefixes its manifest declares (G4)

Later (SK-ARCH-13 §8.8; not in this version):

- Global (Hub) settings shared by every Silo
- Staged rollout of a change across Silos
- External vaults as secret sources

## 3. Scope and ownership

Setting definitions, the Silo layer and each place's layer with their versions, the sealed secret store and the secret sources.

## 4. Non-responsibilities

- `silokit.yaml` and its production rules, which stay with Core (D31 C11)
- Settings that storage and communications keep in their own tables (G7)
- What each setting means: the application or module that defines it owns that
- Weakening any Core security invariant: keys under `silokit`, `core`, `security`, `ledger` and `payment` are reserved (G5)

## 5. Consumers

Every module and application; the Admin. Applications never import this module's classes: they reach it through Core (`$kit->extension('configuration')->settings` and `->secretStore`), and `silokit module install configuration` adds it to their `composer.json`. Module code gets its secrets through `->secretsFor(<its manifest's secret prefixes>)` until Core hands each module its own (§14).

## 6. Dependencies

- `silokit/module-core-contracts` (the only build-time dependency, D27); `ext-sodium`
- Core Policy, Audit, units of work and approved changes

Dependencies between modules go through declared contracts, never another module's classes or tables (SK-ARCH-13 §20). The manifest declares no module dependencies.

## 7. Public contracts and capabilities

| Capability | Contract | Status |
| --- | --- | --- |
| `configuration.settings` | `SiloKit\Contracts\Configuration\Settings` (`value`, `setting`, `settings`, `versions`; `set`, `clear`, `rollback`), implemented by `SiloSettings` | Implemented; unit and conformance tested |
| `configuration.secret_store` | `SiloKit\Contracts\Configuration\SecretStore` (`status`, `set`, `clear`), implemented by `Secrets\SealedSecrets` | Implemented; unit tested |
| `configuration.secrets` | `SiloKit\Contracts\Secrets\Secrets` (`reveal`), implemented by `Secrets\ScopedSecrets` over `SealedSecrets`, `EnvironmentSecrets` and `KeyDirectorySecrets` | Implemented; unit tested |

Configuration (the `configuration` section): `definitions` (contracts `configuration/definition` documents), `values` (the application layer, key ⇒ value), `max_staleness_seconds` (0–3600, default 30), `secret_sources` (order to look in; default `sealed`, `environment`, `key_directory`), `environment_secrets` (reference ⇒ environment variable), `key_directory` and `master_key_id`; at runtime, from the environment, never `silokit.yaml`: `secrets.master` (key id ⇒ key of at least 32 bytes; earlier keys still open what they sealed).

## 8. Events

Publishes `SettingChanged.v2` through the Outbox for every change: key, owner, layer, the place (`scope`, null for the Silo layer), version, change and whether the setting is sensitive. During the migration a Silo-layer change is also published as `SettingChanged.v1`. Never the value.

## 9. Security and isolation

- Policy: `READ` and `CONFIGURE` on `setting` and on `secret`; changing a sensitive setting and setting or removing a secret are sensitive actions.
- Audit: every change with its reason, and the value before and after for settings; for secrets only whether one was set and its fingerprint.
- Secrets are sealed with XChaCha20-Poly1305 under a per-Silo key derived from a master key held outside the database, bound to the reference, Silo and key id. The API never returns a secret, only its status and a keyed 16-hex fingerprint.
- The request hash used for idempotency of secret writes is keyed (HMAC), so it reveals nothing about the value.
- A module can reveal only references under the prefixes its manifest declares; without a Silo context the sealed store is not consulted.

The manifest grants database access through Core, Policy actions `CONFIGURE` and `READ`, and `vault://configuration`, and declares no network hosts.

## 10. Persistence and lifecycle

Silo migration `0001_settings`: `configuration_versions`, `configuration_secrets`, `configuration_requests`, each carrying `silo_id` and protected with `silokit_protect_table()`. Its checks and triggers enforce what the rules say: versions are never changed or removed, each key's versions run 1, 2, 3 without gaps, keys have the contract's form and avoid the reserved owners, each change type carries what it should (a set has a value, a clear none, a rollback names an earlier version), and a number is an integer, never a float. Silo migration `0002_setting_scopes` adds `configuration_place_versions`, each place's history, with the same rules per key and place (D51). Migrations only add; Core runs them.

## 11. Testing and conformance

```bash
COMPOSER=composer.local.json composer install   # path repos to ../module-core-contracts and ../module-core
git clone https://github.com/Silokit/contracts .contracts && git -C .contracts checkout "$(jq -r .commit contracts.lock.json)"
composer test
SILOKIT_TEST_PG_DSN='pgsql:host=localhost;port=5432;dbname=postgres' SILOKIT_TEST_PG_USER=... composer test   # with PostgreSQL
```

## 12. Development status

- **Built and tested (unit and conformance, 41 tests):** `Definitions` (boot checks: unknown fields, duplicates, application values that do not fit or are not allowed at that layer); `SiloSettings` with rules configuration.layers, history, rollback (a version whose value no longer fits its definition is refused), sensitive (approved change bound to the exact change), cache staleness, Policy, audit, events and idempotency; `SealedSecrets` (sealing and binding, master key rotation, keyed request hash, status without the value); `ScopedSecrets` with the environment and key-directory sources; `ConfigurationModule` boot. A conformance test checks that every document and event the module emits validates against the pinned contracts, and that the migration's key check matches the contract's. 23 mutations of the rules are all caught.
- **Integration-tested on local PostgreSQL 18 on 5 Dec 2026 (3 tests):** Silo migration `0001_settings` and `Postgres\PgRecords`, with `tests/Integration/ConfigurationPgTest` (round trip with history, isolation between Silos, sealed secrets in the database, the database's refusals). It skips without PostgreSQL. With places (D51, migration 0002): 4 tests pass on PostgreSQL 16 in Docker, 10 Dec 2026.
- **Not yet run end to end:** approving a sensitive setting through Core. Core accepts change type `configuration` from `62459a1` ([D49](https://github.com/Silokit/docs/blob/main/decisions.md#d49), Hub migration 0009), and Core's tests propose and refuse that type in PostgreSQL; no test yet drives a sensitive setting from this module through a real Core. The proposal's `proposed_after_state` must be exactly `{key, silo_id, value}`, whose digest is `SettingRules::changeDigest`. With an older Core, such a change is refused (fails closed).
- **Not built:** everything under "Later" in §2.

## 13. Where to start

1. Read this README, `docs/architecture.md`, contracts amendment v12.1.16 and SK-ARCH-13 §8.8.
2. `src/Configuration/SiloSettings.php` is the settings service, `src/Configuration/Secrets/` the secrets; `database/migrations/silo/0001_settings.sql` holds the rules again in the database.
3. Open an ADR in `docs/decisions/` before changing a boundary above.

## 14. Open decisions

- Core handing each module its own scoped `Secrets` at boot, instead of the framework integration calling `secretsFor()`
- Global (Hub) settings and staged rollout

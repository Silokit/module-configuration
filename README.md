# silokit/module-configuration: Configuration

> **Status: SCAFFOLD. Interfaces and implementation are not yet complete. Read the architecture and open decisions before contributing.**

| | |
| --- | --- |
| **Module ID** | `configuration` (`$kit->extension('configuration')`) |
| **Composer** | `silokit/module-configuration` |
| **Platform** | Application Platform |
| **Scheduled** | Application Platform milestone ([D33](https://github.com/Silokit/docs/blob/main/decisions.md#d33)) |
| **Status** | SCAFFOLDED, 0.1.0-dev, not released |
| **Owner** | TBD (`silokit-configuration`) |
| **Architecture** | [SK-ARCH-13 v13.0 Rev 3](https://github.com/Silokit/docs/blob/main/spec/sk-arch-13-r3-PROPOSED.md) §8.8; this module approved by the BDFL on 3 Dec 2026 ([D37](https://github.com/Silokit/docs/blob/main/decisions.md#d37)) |

## 1. Purpose

Manage versioned, scoped application and Silo runtime settings, with history, approval and rollback.

## 2. What this module must achieve

- Configuration schemas and validation
- Global, application and Silo-scoped configuration
- Secret references (never secret values)
- Change history, approvals and rollout
- Versioning and rollback

## 3. Scope and ownership

Runtime settings and their history.

## 4. Non-responsibilities

- `silokit.yaml` and its production rules, which stay with Core (D31 C11)
- Secret values (the vault)
- Weakening any Core security invariant

## 5. Consumers

Every module and app; the Admin. Applications never import this module's classes: they reach it through Core
(`$kit->extension('configuration')`), and `silokit module install configuration` adds it to their `composer.json`.

## 6. Dependencies

- `silokit/module-core-contracts` (the only build-time dependency, D27)
- Core Policy and Audit; the vault for secret references

Dependencies between modules go through declared contracts, never another module's classes or
tables (SK-ARCH-13 §20). The manifest declares no module dependencies yet.

## 7. Public contracts and capabilities

| Capability | Contract | Status |
| --- | --- | --- |
| `configuration.extension` | `SiloKit\Contracts\Module\Extension` (Registry entry: `ConfigurationExtension`) | Implemented (placeholder) |
| The responsibilities in §2 | To be drafted in `Silokit/contracts`, then `module-core-contracts` | Proposed |

## 8. Events

Proposed: `configuration.changed`. Every event is versioned, carries Silo and correlation context, goes through the
Outbox and never carries secrets (SK-ARCH-13 §13).

## 9. Security and isolation

Changes that affect privileged behaviour need authorization and audit. Validation rejects any setting that would weaken a Core invariant.

Deny by default: every action passes Core Policy and is audited. Never Raw: no raw database, HTTP,
shell or environment access outside approved adapters; Sniffer Dog's install scan enforces this.
The manifest grants **no** database, network, secret or Policy-action permissions yet; widen it only
together with the code and tests that need it.

## 10. Persistence and lifecycle

Settings and versions in the Silo database (global settings in the Hub). Migrations only add; Core runs them (D31 C5). Every business table carries
`silo_id` and is protected with `silokit_protect_table()`.

## 11. Testing and conformance

Invalid or invariant-weakening settings refused; rollback restores the previous version.

Each module needs unit, integration (PostgreSQL), contract/conformance, failure-mode and
Silo-isolation tests (SK-ARCH-13 §22.2). Adapters must pass the canonical conformance suite (§22.6).

## 12. Development status

- **Exists:** the Registry entry (`src/Configuration/ConfigurationExtension.php`), a least-privilege manifest
  (`silokit-module.json`), a unit test that the extension and manifest names match, a conformance
  test that validates the manifest against contracts 0.2.0, and CI.
- **Missing:** everything in §2. Nothing in §2 is built.
- **Verified:** `composer test` passes; Core's Registry accepts the module.

## 13. Where to start

1. Read this README, `docs/architecture.md` and SK-ARCH-13 §8.8.
2. Draft the setting schema and scope rules
3. Write the “cannot weaken security” validation tests
4. Add Silo-isolation and Policy tests before any feature code.
5. Open an ADR in `docs/decisions/` before changing a boundary above.

```bash
COMPOSER=composer.local.json composer install   # path repos to ../module-core-contracts and ../module-core
git clone https://github.com/Silokit/contracts .contracts && git -C .contracts checkout v0.2.0
composer test
```

## 14. Open decisions

- Which settings are global vs per Silo
- Every interface below is proposed until it is approved in `Silokit/contracts`.

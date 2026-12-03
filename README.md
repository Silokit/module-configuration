# silokit/module-configuration

SiloKit's Configuration module (Application Platform, scheduled for the App Platform milestone; SK-ARCH-13).
Optional: apps reach it through Core as `$kit->extension('configuration')`, never by importing its classes.
Depends at build time only on [`silokit/module-core-contracts`](https://github.com/Silokit/module-core-contracts).

**Status:** SCAFFOLDED, 0.1.0-dev. Conforms to contracts **0.2.0** (`contracts.lock.json`). Not released.

| Owns | Does not own |
| --- | --- |
| Application and Silo runtime settings | silokit.yaml and its production rules (Core, D31 C11) |

## Built so far

- The Registry entry (`ConfigurationExtension`) and a least-privilege manifest (`silokit-module.json`):
  no database, network hosts, secrets or Policy actions.

## Not built yet

- Contracts first: schemas, events and state machines in `Silokit/contracts`, then interfaces in
  `module-core-contracts`. The manifest's only capability is a placeholder until then.
- Everything this module owns (see the table above).

## Develop

```bash
COMPOSER=composer.local.json composer install   # path repos to ../module-core-contracts and ../module-core
git clone https://github.com/Silokit/contracts .contracts && git -C .contracts checkout v0.2.0
composer test
```

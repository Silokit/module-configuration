# Configuration: architecture

Source: [SK-ARCH-13 v13.0 Rev 3](https://github.com/Silokit/docs/blob/main/spec/sk-arch-13-r3-PROPOSED.md) §8.8.
Rulings that bind this module: [D31](https://github.com/Silokit/docs/blob/main/decisions.md#d31),
[D33](https://github.com/Silokit/docs/blob/main/decisions.md#d33),
[D37](https://github.com/Silokit/docs/blob/main/decisions.md#d37),
[D48](https://github.com/Silokit/docs/blob/main/decisions.md#d48).
Catalogue entry: [module-catalogue.md](https://github.com/Silokit/docs/blob/main/architecture/module-catalogue.md).

## Place in the platform

```
app ──► SiloKit facade (module-core) ──► Registry ──► module-configuration
                    │                                   │
                    └── Policy, Audit, Silo context ◄───┘  (every call)
module-configuration ──build-time──► module-core-contracts ──pinned──► Silokit/contracts
```

## Boundaries

**Owns:** Setting definitions, the Silo layer and each place's layer (D51) with their versions; the sealed secret store and the secret sources (D48 G3).

**Does not own:**

- `silokit.yaml` and its production rules, which stay with Core (D31 C11)
- Settings that storage and communications keep themselves (D48 G7)
- Weakening any Core security invariant (reserved owners, D48 G5)

## Design notes

- Layers resolve per read: default < application < Silo (D48 G2) < place (D51, only for a read naming a place of the definition's `scope_type`). Each layer is append-only versions, counted per key and place; a rollback is a new version.
- Secrets are referenced as `vault://…`; settings hold references, never values. Module code reveals through a `Secrets` scoped to its manifest's prefixes (G4). Sources are consulted in a configured order; the sealed store needs a Silo context.
- No provider or network call; every change runs in one Core unit of work with audit and outbox.

Record each further design decision as an ADR in [decisions/](decisions/).

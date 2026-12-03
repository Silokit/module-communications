# Communications: architecture

Source: [SK-ARCH-13 v13.0 Rev 3](https://github.com/Silokit/docs/blob/main/spec/sk-arch-13-r3-PROPOSED.md) §8.9, §12.
Rulings that bind this module: [D31](https://github.com/Silokit/docs/blob/main/decisions.md#d31),
[D33](https://github.com/Silokit/docs/blob/main/decisions.md#d33),
[D36](https://github.com/Silokit/docs/blob/main/decisions.md#d36).
Catalogue entry: [module-catalogue.md](https://github.com/Silokit/docs/blob/main/architecture/module-catalogue.md).

## Place in the platform

```
app ──► SiloKit facade (module-core) ──► Registry ──► module-communications
                    │                                   │
                    └── Policy, Audit, Silo context ◄───┘  (every call)
module-communications ──build-time──► module-core-contracts ──pinned──► Silokit/contracts
```

## Boundaries

**Owns:** Delivery jobs, their states, templates and communication history.

**Does not own:**

- Inbound channels (`module-channels`, D31 C10)
- The source business domains whose events trigger messages
- Customer-facing wording and brand, which each app owns

## Design notes

None yet. Record each design decision as an ADR in [decisions/](decisions/).

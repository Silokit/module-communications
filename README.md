# silokit/module-communications: Communications

> **Status: SCAFFOLD. Interfaces and implementation are not yet complete. Read the architecture and open decisions before contributing.**

| | |
| --- | --- |
| **Module ID** | `communications` (`$kit->extension('communications')`) |
| **Composer** | `silokit/module-communications` |
| **Platform** | Application Platform |
| **Scheduled** | Gate 4 ([D33](https://github.com/Silokit/docs/blob/main/decisions.md#d33)) |
| **Status** | SCAFFOLDED, 0.1.0-dev, not released |
| **Owner** | TBD (`silokit-communications`) |
| **Architecture** | [SK-ARCH-13 v13.0 Rev 3](https://github.com/Silokit/docs/blob/main/spec/sk-arch-13-r3-PROPOSED.md) §8.9, §12; this module approved by the BDFL on 3 Dec 2026 ([D36](https://github.com/Silokit/docs/blob/main/decisions.md#d36)) |

## 1. Purpose

Send, schedule, track and govern outbound communications (email, SMS, WhatsApp, push, in-app, webhooks) through provider-neutral adapters, with consent and suppression checked at the moment of dispatch.

## 2. What this module must achieve

- Outbound requests and durable delivery jobs
- Provider routing and adapter selection
- Scheduling, retries, rate limits and delivery windows
- Idempotency and duplicate suppression
- Provider callbacks, receipts and status reconciliation
- Communication history and delivery evidence
- Consent, preferences and suppression enforcement
- Explicit category on every request: transactional, operational or marketing
- Templates: typed variables, locale variants, immutable published versions, non-executable

## 3. Scope and ownership

Delivery jobs, their states, templates and communication history.

## 4. Non-responsibilities

- Inbound channels (`module-channels`, D31 C10)
- The source business domains whose events trigger messages
- Customer-facing wording and brand, which each app owns

## 5. Consumers

`module-ecommerce` (receipts), `module-security` (alerts), `module-launch`, `module-gigs`, `module-backup` and observability alerts. Applications never import this module's classes: they reach it through Core
(`$kit->extension('communications')`), and `silokit module install communications` adds it to their `composer.json`.

## 6. Dependencies

- `silokit/module-core-contracts` (the only build-time dependency, D27)
- Provider adapters
- Domain events through the Outbox

Dependencies between modules go through declared contracts, never another module's classes or
tables (SK-ARCH-13 §20). The manifest declares no module dependencies yet.

## 7. Public contracts and capabilities

| Capability | Contract | Status |
| --- | --- | --- |
| `communications.extension` | `SiloKit\Contracts\Module\Extension` (Registry entry: `CommunicationsExtension`) | Implemented (placeholder) |
| The responsibilities in §2 | To be drafted in `Silokit/contracts`, then `module-core-contracts` | Proposed |

## 8. Events

Consumes domain events (for example order placed). Proposed publishes: `communication.dispatched`, `communication.delivered`, `communication.failed`. Every event is versioned, carries Silo and correlation context, goes through the
Outbox and never carries secrets (SK-ARCH-13 §13).

## 9. Security and isolation

Marketing can never be sent as transactional. Templates cannot execute code or reach secrets; output is escaped by default. Provider callbacks are signature-checked.

Deny by default: every action passes Core Policy and is audited. Never Raw: no raw database, HTTP,
shell or environment access outside approved adapters; Sniffer Dog's install scan enforces this.
The manifest grants **no** database, network, secret or Policy-action permissions yet; widen it only
together with the code and tests that need it.

## 10. Persistence and lifecycle

Jobs, templates and history in the Silo database. Migrations only add; Core runs them (D31 C5). Every business table carries
`silo_id` and is protected with `silokit_protect_table()`.

## 11. Testing and conformance

All of SK-ARCH-13 §22.4: opt-out stops delivery, retries never bypass consent, provider acceptance is not delivery, template variables are validated and escaped.

Each module needs unit, integration (PostgreSQL), contract/conformance, failure-mode and
Silo-isolation tests (SK-ARCH-13 §22.2). Adapters must pass the canonical conformance suite (§22.6).

## 12. Development status

- **Exists:** the Registry entry (`src/Communications/CommunicationsExtension.php`), a least-privilege manifest
  (`silokit-module.json`), a unit test that the extension and manifest names match, a conformance
  test that validates the manifest against contracts 0.2.0, and CI.
- **Missing:** everything in §2. Nothing in §2 is built.
- **Verified:** `composer test` passes; Core's Registry accepts the module.

## 13. Where to start

1. Read this README, `docs/architecture.md` and SK-ARCH-13 §8.9, §12.
2. Draft the communication request schema with its required category
3. Draft the template schema
4. Write consent and suppression tests before any adapter
5. Add Silo-isolation and Policy tests before any feature code.
6. Open an ADR in `docs/decisions/` before changing a boundary above.

```bash
COMPOSER=composer.local.json composer install   # path repos to ../module-core-contracts and ../module-core
git clone https://github.com/Silokit/contracts .contracts && git -C .contracts checkout v0.2.0
composer test
```

## 14. Open decisions

- First providers per channel in South Africa
- Template language choice (must be non-executable)
- Every interface below is proposed until it is approved in `Silokit/contracts`.

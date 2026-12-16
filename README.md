# silokit/module-communications: Communications

> **Status: IN DEVELOPMENT (adoption track T3.2, [D46](https://github.com/Silokit/docs/blob/main/decisions.md#d46)). The queue, sealing, worker and transport adapters are unit-tested; the PostgreSQL migrations pass their integration tests. WhatsApp (D60) is built against scripted Meta and Twilio answers; no real provider has been tried. Not released.**

| | |
| --- | --- |
| **Module ID** | `communications` (`$kit->extension('communications')`) |
| **Composer** | `silokit/module-communications` |
| **Platform** | Application Platform |
| **Scheduled** | Gate 4 ([D33](https://github.com/Silokit/docs/blob/main/decisions.md#d33)); built early on the adoption track ([D38](https://github.com/Silokit/docs/blob/main/decisions.md#d38) T3.2, [D46](https://github.com/Silokit/docs/blob/main/decisions.md#d46)) |
| **Status** | IN DEVELOPMENT, 0.1.0-dev, not released |
| **Owner** | TBD (`silokit-communications`) |
| **Architecture** | [SK-ARCH-13 v13.0 Rev 3](https://github.com/Silokit/docs/blob/main/spec/sk-arch-13-r3-PROPOSED.md) §8.9, §12; this module approved by the BDFL on 3 Dec 2026 ([D37](https://github.com/Silokit/docs/blob/main/decisions.md#d37)); scope of this first version: contracts amendment v12.1.15 (D46) |

## 1. Purpose

Send a Silo's transactional and operational email and SMS (sign-in codes, receipts, order updates) through provider-neutral transports, with the recipient and content sealed at rest, a per-recipient daily cap, retries and expiry.

## 2. What this module must achieve

Built in this version (D46):

- Durable message rows in the Silo database, and a worker operation any framework can drive
- An explicit category on every request: transactional or operational; marketing is refused
- Recipient and content sealed (XChaCha20-Poly1305, per-Silo key from the vault, rotatable); erased when the message closes
- A masked recipient and a keyed fingerprint kept for history and the cap
- Idempotent sends; retries with backoff (4, 8, 16, 32 minutes; given up after 5 attempts); expiry; a per-recipient, per-channel daily cap
- Retention of closed records (default 90 days) and a purge operation

Added by D60 (WhatsApp out, contracts communications 0.3.0):

- Channel `whatsapp`, sent on a `module-channels` connection named by `connection_id`: text, reply buttons (1–3), lists (1–10 rows) and registered templates (utility or authentication only)
- The 24-hour window and the template list checked when the message is queued (`WHATSAPP_WINDOW_CLOSED`) and again just before the provider call; a window that closed meanwhile gives the message up
- SiloKit's own Meta Cloud API and Twilio adapters; Twilio sends buttons and lists as numbered text (`rendered_as`)
- A refusal retrying cannot help (an invalid number, an unknown template) gives up at once with the provider's code
- A failure the provider reports after accepting a message is kept once as `delivery_error`; the message stays `sent`

Later (SK-ARCH-13 §8.9; not in this version):

- Marketing, with consent, preferences and suppression enforced at dispatch
- Templates: typed variables, locale variants, immutable published versions, non-executable
- Provider callbacks, receipts and status reconciliation
- WhatsApp media; push, in-app and webhooks
- Scheduling and delivery windows (with `module-workflow`)

## 3. Scope and ownership

Message records, their lifecycle (`message`), per-Silo communication settings and the sealed parts.

## 4. Non-responsibilities

- Inbound channels (`module-channels`, D31 C10)
- The source business domains whose events trigger messages
- Wording, language and brand of each message, which each app owns: it sends finished text
- Choosing a provider: the adopter names one by DSN (email, SMS); a WhatsApp connection names its provider (module-channels)
- WhatsApp connections, templates, the window and inbound messages (`module-channels`)

## 5. Consumers

Applications (sign-in codes, order updates), `module-ecommerce` (receipts), `module-security` (alerts). Applications never import this module's classes: they reach it through Core (`$kit->extension('communications')->messages`), and `silokit module install communications` adds it to their `composer.json`.

## 6. Dependencies

- `silokit/module-core-contracts` (the only build-time dependency, D27); `ext-sodium`
- Suggested: `symfony/mailer` for email, `symfony/notifier` plus a texter bridge for SMS, `ext-curl` for WhatsApp
- For WhatsApp: `module-channels`' `Conversations`, looked up through Core when first needed

Dependencies between modules go through declared contracts, never another module's classes or tables (SK-ARCH-13 §20). The manifest declares no module dependencies.

## 7. Public contracts and capabilities

| Capability | Contract | Status |
| --- | --- | --- |
| `communications.messages` | `SiloKit\Contracts\Communications\Messages` (operations `sendMessage`, `getMessage`, `setCommunicationSettings`; `deliverDue`, `purgeClosed` for the operator) | Implemented; unit and conformance tested |
| `communications.delivery_failures` | `SiloKit\Contracts\Communications\DeliveryFailures` (`recordDeliveryFailure`, called by `module-channels`) | Implemented; unit and PostgreSQL tested |
| WhatsApp transports | `SiloKit\Contracts\Communications\WhatsAppTransport`: `Transport\WhatsApp\MetaWhatsAppTransport`, `Transport\WhatsApp\TwilioWhatsAppTransport` over `CurlWhatsAppHttp` | Implemented; tested against scripted answers only |
| Transports | `SiloKit\Contracts\Communications\MessageTransport`: `Transport\SymfonyMailerTransport`, `Transport\SymfonyTexterTransport`, `Transport\LogTransport` (development only) | Implemented; tested against stand-in providers only |

Configuration (the `communications` section): `transports` per channel (`{type: mailer, from, provider?}`, `{type: texter, provider?}`, or in development `{type: log, path}`) and `sealing_key_id`; at runtime, from the environment or `vault://communications`, never `silokit.yaml`: `secrets.sealing` (key id ⇒ secret of at least 32 bytes; earlier keys still open older messages), `secrets.fingerprint` (at least 32 bytes) and `secrets.dsn.email` / `secrets.dsn.sms`.

## 8. Events

Publishes `MessageSent.v1` and `MessageClosed.v1` (status given_up, expired, suppressed or dropped) through the Outbox: ids, channel, category, purpose and subject reference only. Never a recipient, masked or not, nor content. No event at queue time.

## 9. Security and isolation

- Policy: `SEND` on `message` (attributes channel, category, purpose), `READ`; `DELIVER` and `PURGE` for the worker's operator; `CONFIGURE` on `communication_settings`.
- Audit: sends, give-ups, drops, cap suppressions and settings changes; never a recipient or content. Successful deliveries are recorded on the message, not audited one by one.
- No provider call ever runs inside a unit of work (Core may retry one); a provider's error text is replaced, so it cannot carry the recipient.
- The request hash used for idempotency is keyed (HMAC), so it reveals nothing about a code or a recipient.
- The `log` transport writes content to a file: the module refuses it outside development (the rule refuses it in production; staging is refused too).

The manifest grants database access through Core, the five Policy actions above and `vault://communications`. Its network hosts are the WhatsApp providers' only (`graph.facebook.com`, `api.twilio.com`); email and SMS hosts depend on the DSN the adopter chooses, so the bundle or the adopter declares them (open item below).
- WhatsApp: the window, templates and connection are checked outside any unit of work (Core's do not nest) and only after Policy allowed the send, so a caller who may not send cannot learn whether a number wrote in. The adapters reach the providers over HTTPS with certificates verified and no redirects; their failures carry HTTP status and provider code only.

## 10. Persistence and lifecycle

Silo migration `0001_messages`: `communication_messages`, `communication_settings`, `communication_requests`, each carrying `silo_id` and protected with `silokit_protect_table()`. Its checks and trigger enforce the lifecycle (`queued → sending → sent | retrying | given_up | dropped`, `retrying → sending | expired | dropped`, `queued → suppressed | expired | dropped`), that a closed message has no sealed part and an open one has, that identity and the sealing key id never change, that a recipient is only ever erased, and that attempts only grow. Migrations only add; Core runs them. Silo migration `0002_message_locale` adds `locale` (canonical, nullable, fixed once queued). Channels are rows of `communication_channels`, not a CHECK ([D61](https://github.com/Silokit/docs/blob/main/decisions.md#d61), as D49 and D57); Silo migration `0003_whatsapp` adds `whatsapp`, `connection_id` (required exactly for WhatsApp, fixed), `rendered_as` (set once, on a sent WhatsApp message) and `delivery_error_code`/`delivery_failed_at` (set once, on a sent WhatsApp message).

## 11. Testing and conformance

```bash
COMPOSER=composer.local.json composer install   # path repos to ../module-core-contracts and ../module-core
git clone https://github.com/Silokit/contracts .contracts && git -C .contracts checkout "$(jq -r .commit contracts.lock.json)"
composer test
SILOKIT_TEST_PG_DSN='pgsql:host=localhost;port=5432;dbname=postgres' SILOKIT_TEST_PG_USER=... composer test   # with PostgreSQL
```

## 12. Development status

- **Built and tested (unit and conformance, 48 tests):** `MessageQueue` (contracts `Messages`) with rules communications.recipient, sealing, queue, marketing, cap (per recipient and channel, UTC day, retries not counted), expiry, retry (backoff and give-up), retention (sealed part erased on close; purge), transport (no call inside a unit of work; missing transport is a failed attempt), audit and idempotency; recovery of a message left `sending` by a dead worker after a 10-minute lease; `Sealer` (binding to the message fields and Silo, key rotation, retired keys drop); the three transport adapters against stand-in Symfony transports; `CommunicationsModule` configuration checks. A conformance test checks that the migration's trigger allows exactly lifecycle `message`, that the queue makes only those moves, and that every message and event it emits validates against the pinned contracts. 18 mutations of the queue's rules are all caught.
- **Integration-tested on local PostgreSQL 18 on 5 Dec 2026 (4 tests):** Silo migrations `0001_messages` and `0002_message_locale` and `Postgres\PgMessageRecords`, with `tests/Integration/CommunicationsPgTest` (isolation between Silos, the bytea and timestamp round trip, cap, retry and purge in the database, the trigger's refusals). It skips without PostgreSQL.
- **WhatsApp (D60), 16 Dec 2026:** 14 unit tests (`WhatsAppTest`, `WhatsAppTransportsTest`: window and templates at send and delivery, replay after the window closed, content validation, permanent and retried refusals, paused and removed connections, Twilio's numbered text and content SIDs, Meta's payloads, late failures recorded once) and a PostgreSQL test (round trip, late failure once and per Silo, the new guards, channels as a lookup table). 71 tests pass on PostgreSQL 16.
- **Not tried:** any real email, SMS or WhatsApp provider.
- **Not built:** PERSON erasure (rule communications.erasure; Core's PERSON erasure is not built); scheduling the worker and purge (`module-workflow`; until then the operator or the framework integration calls them); everything under "Later" in §2.

## 13. Where to start

1. Read this README, `docs/architecture.md`, contracts amendment v12.1.15 and SK-ARCH-13 §8.9, §12.
2. `src/Communications/MessageQueue.php` is the service; `database/migrations/silo/0001_messages.sql` the rules again in the database.
3. Open an ADR in `docs/decisions/` before changing a boundary above.

## 14. Open decisions

- How a bundle declares the network hosts of the providers an adopter chooses
- First providers per channel in South Africa
- Consent and suppression design before marketing
- Template language (must be non-executable)

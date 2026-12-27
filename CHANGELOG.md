# Changelog

## Unreleased (0.1.0-dev)

- **Phones erased last (D68, contracts `6bd431b`).** `erasePerson` also matches messages sent to the addresses Core
  passes in `ErasureSubject::$addresses` (the PERSON's phones and recovery email, from module-auth), fingerprinted
  with this module's key. This closes most of 744f1ff's limit; what remains is a Silo restored after the final Hub
  step. 81/81 (PostgreSQL included).

- **PERSON erasure (D68, contracts pinned at `7ddaec7`).** Module 0.2.0, manifest `personal_data: true`;
  `CommunicationsModule` provides `CommunicationsPersonEraser` (Silo scope, rule communications.erasure, through
  `MessageQueue::erasePerson`). A PERSON's messages are those naming them (`recipient_person_id`) and those sent to an
  address a message to them was sent to (the fingerprints those messages recorded). No address is looked up: the Hub
  tombstone is applied first, so module-auth has already forgotten the PERSON's phones. Each message gets `erased` as
  its masked recipient and fingerprint. Open ones close `dropped`, with the sealed part erased and MessageClosed
  published (its causation is the tombstone). Core audits the report. Limit: a message sent only by address, to an
  address no message to the PERSON ever used, is not found. Needs module-core `1ed845f`. 81/81 (PostgreSQL included).

- **Send to a PERSON (D62, communications 0.4.0).** A send request may name `recipient_person_id` (SMS, WhatsApp)
  instead of `recipient`. After SEND is authorized (Policy attribute `recipient_kind`), module-auth's `PersonPhones`
  finds the bound phone; the PERSON must hold a PERSONA in the Silo or, on WhatsApp, have written to the connection,
  else `RECIPIENT_UNAVAILABLE`. The sealed part holds the PERSON's id, never the phone; delivery finds the phone again
  (a new number is followed; none gives the message up with `recipient_unavailable`). Silo migration
  `0004_person_recipient` adds `recipient_person_id`, its index and a guard. Contracts pinned at `add8ae8`; needs
  `silokit/module-core-contracts` `c08f796` and `silokit/module-auth` `6827ee9` for PERSONs.
  80/80 on PostgreSQL 16.

- **WhatsApp out** (D60 W6–W8, contracts communications 0.3.0, pinned at `c17eba3`; needs
  `silokit/module-core-contracts` `bfbf9f5` or later). Channel `whatsapp` with `connection_id`; the window and
  templates checked through `module-channels`' `Conversations` at send and before delivery; Meta Cloud API and
  Twilio adapters (`Transport\WhatsApp\*`, ext-curl); numbered text recorded as `rendered_as`; permanent
  refusals give up at once (any channel, `TransportFailure::$permanent`); `MessageQueue` implements
  `DeliveryFailures`. Silo migration `0001_messages` is edited once, before any release, so that channels are a
  lookup table (D61, the D49/D57 pattern); `0003_whatsapp` adds the channel, columns, checks and guard. Manifest:
  network hosts `api.twilio.com`, `graph.facebook.com`; capability `communications.delivery_failures`.

- **A message's locale** (contracts communications 0.2.0, D50 L9, rule localization.messages). Contracts pinned at
  `860f52d`; needs `silokit/module-core-contracts` `f5dd04b` or later. A send request may carry `locale`,
  the canonical locale the application rendered the text in. It is recorded on the message unsealed, returned
  on the message record, part of the idempotency request hash, and never changed. Silo migration
  `0002_message_locale` adds the column, its check and a trigger that keeps it fixed. 52 unit and conformance
  tests and the 4 PostgreSQL tests pass on 5 Dec 2026 (local PostgreSQL 18).

- `CommunicationsPgTest` passes on local PostgreSQL 18 on 5 Dec 2026 (4 tests); a replay is compared in canonical JSON, since jsonb reorders keys.

- **Outbound email and SMS, adoption track T3.2 (D46).** `CommunicationsModule` (provider,
  `$kit->extension('communications')->messages`), `MessageQueue` (contracts `Messages`), `Sealer`
  (XChaCha20-Poly1305, rotatable keys), transports `SymfonyMailerTransport`, `SymfonyTexterTransport` and
  `LogTransport` (development only), Silo migration `0001_messages`, `Postgres\PgMessageRecords`. Unit and
  conformance tests pass (48); the PostgreSQL test has not run and no real provider has been tried.
  Contracts pinned at `7b6e0a1`. The manifest now grants database access through Core, Policy actions
  CONFIGURE, DELIVER, PURGE, READ and SEND, and `vault://communications`, and publishes `MessageSent` and
  `MessageClosed`. `CommunicationsExtension` (the skeleton placeholder) is replaced by `CommunicationsModule`.
- Tests: read the contracts checkout's commit portably, so conformance also runs on Windows.
- Skeleton: Registry extension, least-privilege manifest, unit and manifest conformance tests, CI.

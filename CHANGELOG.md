# Changelog

## Unreleased (0.1.0-dev)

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

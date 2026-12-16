-- Outbound email and SMS (D46; contracts communications/message, lifecycle message, rules
-- communications.*). The recipient and content exist only sealed (XChaCha20-Poly1305, nonce || ciphertext,
-- rule communications.sealing) and only while the message is open:
--   * a closed message has no sealed part (communications.retention), an open one always has one;
--   * identity, recipient fingerprint and the sealing key id are fixed once queued;
--   * status moves only along the message lifecycle;
--   * admitted_at marks the first claim, which the daily cap counts (communications.cap).
-- Migrations only add.

-- Channels are a lookup table, not a CHECK (D61, the D49 and D57 pattern): a channel the contracts add is one
-- INSERT in a later migration; none is changed or removed. Global, the same in every Silo, and readable only.
CREATE TABLE communication_channels (
    channel text PRIMARY KEY CHECK (channel ~ '^[a-z][a-z0-9_]{1,31}$')
);
INSERT INTO communication_channels (channel) VALUES ('email'), ('sms');

CREATE TABLE communication_messages (
    silo_id               text        NOT NULL DEFAULT silokit_current_silo(),
    message_id            text        PRIMARY KEY CHECK (message_id ~ '^msg_[0-9A-HJKMNP-TV-Z]{26}$'),
    channel               text        NOT NULL REFERENCES communication_channels (channel),
    category              text        NOT NULL CHECK (category IN ('transactional', 'operational')),
    purpose               text        NOT NULL CHECK (purpose ~ '^[a-z][a-z0-9_]{1,63}$'),
    recipient_masked      text        NOT NULL CHECK (char_length(recipient_masked) BETWEEN 1 AND 64),
    recipient_fingerprint text        NOT NULL CHECK (recipient_fingerprint ~ '^(hmac-sha256:[0-9a-f]{64}|erased)$'),
    subject_ref_type      text        NULL CHECK (subject_ref_type ~ '^[a-z][a-z0-9_]{1,63}$'),
    subject_ref_id        text        NULL CHECK (char_length(subject_ref_id) BETWEEN 1 AND 200),
    expires_at            timestamptz NULL,
    status                text        NOT NULL DEFAULT 'queued'
                          CHECK (status IN ('queued', 'sending', 'retrying', 'sent', 'given_up', 'expired', 'suppressed', 'dropped')),
    attempts              integer     NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 20),
    provider              text        NULL CHECK (provider ~ '^[a-z][a-z0-9_-]{1,63}$'),
    provider_message_id   text        NULL CHECK (char_length(provider_message_id) BETWEEN 1 AND 200),
    key_id                text        NOT NULL CHECK (key_id ~ '^[a-z0-9][a-z0-9_-]{0,31}$'),
    sealed                bytea       NULL,
    created_at            timestamptz NOT NULL DEFAULT now(),
    admitted_at           timestamptz NULL,
    claimed_at            timestamptz NULL,
    next_attempt_at       timestamptz NULL,
    sent_at               timestamptz NULL,
    closed_at             timestamptz NULL,
    UNIQUE (silo_id, message_id),
    CHECK ((subject_ref_type IS NULL) = (subject_ref_id IS NULL)),
    CHECK ((status IN ('sent', 'given_up', 'expired', 'suppressed', 'dropped')) = (closed_at IS NOT NULL)),
    CHECK ((closed_at IS NULL) = (sealed IS NOT NULL)),
    CHECK ((status = 'sent') = (sent_at IS NOT NULL)),
    CHECK (status <> 'sent' OR provider IS NOT NULL),
    CHECK (status <> 'retrying' OR next_attempt_at IS NOT NULL),
    CHECK (closed_at IS NULL OR next_attempt_at IS NULL),
    CHECK ((recipient_fingerprint = 'erased') = (recipient_masked = 'erased'))
);
CREATE INDEX communication_messages_due ON communication_messages (silo_id, next_attempt_at, created_at)
    WHERE status IN ('queued', 'retrying', 'sending');
CREATE INDEX communication_messages_cap ON communication_messages (silo_id, recipient_fingerprint, channel, admitted_at)
    WHERE admitted_at IS NOT NULL;
CREATE INDEX communication_messages_closed ON communication_messages (silo_id, closed_at) WHERE closed_at IS NOT NULL;
SELECT silokit_protect_table('communication_messages');

CREATE FUNCTION communication_messages_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF (NEW.silo_id, NEW.message_id, NEW.channel, NEW.category, NEW.purpose, NEW.subject_ref_type, NEW.subject_ref_id,
        NEW.expires_at, NEW.key_id, NEW.created_at)
       IS DISTINCT FROM (OLD.silo_id, OLD.message_id, OLD.channel, OLD.category, OLD.purpose, OLD.subject_ref_type, OLD.subject_ref_id,
        OLD.expires_at, OLD.key_id, OLD.created_at) THEN
        RAISE EXCEPTION 'a message keeps its identity' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.recipient_fingerprint IS DISTINCT FROM OLD.recipient_fingerprint AND NEW.recipient_fingerprint <> 'erased' THEN
        RAISE EXCEPTION 'a recipient is only ever erased' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.sealed IS DISTINCT FROM OLD.sealed AND NEW.sealed IS NOT NULL THEN
        RAISE EXCEPTION 'a sealed part is written once' USING ERRCODE = 'check_violation';
    END IF;
    IF OLD.admitted_at IS NOT NULL AND NEW.admitted_at IS DISTINCT FROM OLD.admitted_at THEN
        RAISE EXCEPTION 'a message is admitted once' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.attempts < OLD.attempts THEN
        RAISE EXCEPTION 'attempts only grow' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.status IS DISTINCT FROM OLD.status AND (OLD.status, NEW.status) NOT IN (
        ('queued', 'sending'), ('queued', 'suppressed'), ('queued', 'expired'), ('queued', 'dropped'),
        ('sending', 'sent'), ('sending', 'retrying'), ('sending', 'given_up'), ('sending', 'dropped'),
        ('retrying', 'sending'), ('retrying', 'expired'), ('retrying', 'dropped')) THEN
        RAISE EXCEPTION 'message % cannot move from % to %', OLD.message_id, OLD.status, NEW.status USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER communication_messages_guard BEFORE UPDATE ON communication_messages
    FOR EACH ROW EXECUTE FUNCTION communication_messages_guard();

-- A Silo's cap and retention (rule communications.cap, D46 C7). No row: the defaults (10, 90 days).
CREATE TABLE communication_settings (
    silo_id        text        PRIMARY KEY DEFAULT silokit_current_silo(),
    daily_cap      integer     NOT NULL CHECK (daily_cap BETWEEN 1 AND 1000),
    retention_days integer     NOT NULL CHECK (retention_days BETWEEN 1 AND 3650),
    reason         text        NOT NULL CHECK (char_length(reason) BETWEEN 1 AND 500),
    updated_at     timestamptz NOT NULL DEFAULT now()
);
SELECT silokit_protect_table('communication_settings');

-- Idempotent sends and settings changes. request_hash is keyed (HMAC), so it reveals nothing about a
-- code or a recipient even to someone holding the database.
CREATE TABLE communication_requests (
    silo_id      text        NOT NULL DEFAULT silokit_current_silo(),
    principal_id text        NOT NULL,
    operation    text        NOT NULL CHECK (operation IN ('sendMessage', 'setCommunicationSettings')),
    key_hash     text        NOT NULL CHECK (key_hash ~ '^sha256:[0-9a-f]{64}$'),
    request_hash text        NOT NULL CHECK (request_hash ~ '^sha256:[0-9a-f]{64}$'),
    result       jsonb       NOT NULL,
    created_at   timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (silo_id, principal_id, operation, key_hash)
);
SELECT silokit_protect_table('communication_requests');

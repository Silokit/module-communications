-- Send to a PERSON (contracts communications 0.4.0, D62, rule communications.person). An SMS or WhatsApp message may
-- name a PERSON instead of an address; module-auth finds their bound phone at send and again at delivery. The
-- phone is never stored: the masked recipient and the fingerprint are of the phone found at send, and the sealed
-- part holds the PERSON's id in place of the recipient. Migrations only add.

ALTER TABLE communication_messages
    ADD COLUMN recipient_person_id text NULL CHECK (recipient_person_id ~ '^per_[0-9A-HJKMNP-TV-Z]{26}$'),
    ADD CONSTRAINT communication_messages_person_channel CHECK (recipient_person_id IS NULL OR channel IN ('sms', 'whatsapp'));

-- Erasure finds a PERSON's messages by id as well as by fingerprint (rule communications.erasure).
CREATE INDEX communication_messages_person ON communication_messages (silo_id, recipient_person_id)
    WHERE recipient_person_id IS NOT NULL;

CREATE FUNCTION communication_messages_person_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.recipient_person_id IS DISTINCT FROM OLD.recipient_person_id THEN
        RAISE EXCEPTION 'a message keeps its PERSON' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER communication_messages_person_guard BEFORE UPDATE ON communication_messages
    FOR EACH ROW EXECUTE FUNCTION communication_messages_person_guard();

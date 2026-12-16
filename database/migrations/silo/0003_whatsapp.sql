-- WhatsApp out (contracts communications 0.3.0, D60 W6–W8). A WhatsApp message names the connection that
-- sends it (module-channels); records whether buttons or a list went as numbered text (rule
-- communications.whatsapp-fallback); and keeps a failure the provider reported after accepting it, while its
-- status stays `sent` (W8). The window and the templates are module-channels' records, checked at send and at
-- delivery; a window that closes while the message waits gives it up (`sending → given_up`, already allowed).
-- Migrations only add.

INSERT INTO communication_channels (channel) VALUES ('whatsapp');

ALTER TABLE communication_messages
    ADD COLUMN connection_id       text        NULL CHECK (connection_id ~ '^chn_[0-9A-HJKMNP-TV-Z]{26}$'),
    ADD COLUMN rendered_as         text        NULL CHECK (rendered_as IN ('native', 'numbered_text')),
    ADD COLUMN delivery_error_code text        NULL CHECK (delivery_error_code ~ '^[A-Za-z0-9_.-]{1,64}$'),
    ADD COLUMN delivery_failed_at  timestamptz NULL,
    ADD CONSTRAINT communication_messages_whatsapp_connection CHECK ((channel = 'whatsapp') = (connection_id IS NOT NULL)),
    ADD CONSTRAINT communication_messages_rendered CHECK ((rendered_as IS NOT NULL) = (channel = 'whatsapp' AND status = 'sent')),
    ADD CONSTRAINT communication_messages_delivery_error CHECK ((delivery_error_code IS NULL) = (delivery_failed_at IS NULL)
        AND (delivery_error_code IS NULL OR (channel = 'whatsapp' AND status = 'sent')));

-- A late failure finds its message by the provider's id.
CREATE INDEX communication_messages_provider_id ON communication_messages (silo_id, provider, provider_message_id)
    WHERE provider_message_id IS NOT NULL;

CREATE FUNCTION communication_messages_whatsapp_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.connection_id IS DISTINCT FROM OLD.connection_id THEN
        RAISE EXCEPTION 'a message keeps its connection' USING ERRCODE = 'check_violation';
    END IF;
    IF OLD.rendered_as IS NOT NULL AND NEW.rendered_as IS DISTINCT FROM OLD.rendered_as THEN
        RAISE EXCEPTION 'how a message was rendered is recorded once' USING ERRCODE = 'check_violation';
    END IF;
    IF OLD.delivery_error_code IS NOT NULL
       AND (NEW.delivery_error_code, NEW.delivery_failed_at) IS DISTINCT FROM (OLD.delivery_error_code, OLD.delivery_failed_at) THEN
        RAISE EXCEPTION 'a delivery failure is recorded once' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER communication_messages_whatsapp_guard BEFORE UPDATE ON communication_messages
    FOR EACH ROW EXECUTE FUNCTION communication_messages_whatsapp_guard();

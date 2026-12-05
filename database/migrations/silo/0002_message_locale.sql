-- The locale a message's text was rendered in (contracts communications 0.2.0, D50 L9, rule
-- localization.messages). The application renders the text and passes it in; communications only records the
-- locale, unsealed, so support can see which language was sent. Fixed once queued. Migrations only add.

ALTER TABLE communication_messages
    ADD COLUMN locale text NULL CHECK (locale ~ '^[a-z]{2,3}(-[A-Z][a-z]{3})?(-([A-Z]{2}|[0-9]{3}))?$');

CREATE FUNCTION communication_messages_locale_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.locale IS DISTINCT FROM OLD.locale THEN
        RAISE EXCEPTION 'a message keeps its locale' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER communication_messages_locale_guard BEFORE UPDATE ON communication_messages
    FOR EACH ROW EXECUTE FUNCTION communication_messages_locale_guard();

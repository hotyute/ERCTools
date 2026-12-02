ALTER TABLE hub_event_calendar_events
    ADD COLUMN IF NOT EXISTS rota_title VARCHAR(200) NULL AFTER title;

ALTER TABLE hub_event_calendar_events
    ADD COLUMN IF NOT EXISTS text_format_json TEXT NULL AFTER description;

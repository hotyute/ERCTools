ALTER TABLE hub_event_calendar_events
    ADD COLUMN IF NOT EXISTS repeat_missing_date_direction VARCHAR(8) NULL;

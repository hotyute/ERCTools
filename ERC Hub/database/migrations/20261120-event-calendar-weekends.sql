ALTER TABLE hub_event_calendar_events
    ADD COLUMN IF NOT EXISTS repeat_weekend_direction VARCHAR(8) NULL AFTER repeat_until,
    ADD COLUMN IF NOT EXISTS repeat_weekend_weekday TINYINT UNSIGNED NULL AFTER repeat_weekend_direction;

ALTER TABLE hub_event_calendar_events
    ADD COLUMN IF NOT EXISTS repeat_move_for VARCHAR(26) NULL AFTER repeat_weekend_weekday;

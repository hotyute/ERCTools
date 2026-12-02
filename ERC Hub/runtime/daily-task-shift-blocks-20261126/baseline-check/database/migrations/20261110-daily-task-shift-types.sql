-- Rules covering multiple or all working shift types store their scope in schedule_json.
ALTER TABLE hub_daily_task_rules
    MODIFY COLUMN shift_type_id SMALLINT UNSIGNED NULL;

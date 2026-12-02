-- Keep future schedule changes linked to the rule they replace.
ALTER TABLE hub_daily_task_rules
    ADD COLUMN IF NOT EXISTS previous_rule_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS previous_ends_on DATE NULL;

<?php
declare(strict_types=1);

$db->exec("CREATE TABLE IF NOT EXISTS hub_repeat_exceptions (
    scope_key TEXT NOT NULL, series_id INTEGER NOT NULL, series_anchor TEXT NOT NULL DEFAULT '',
    occurrence_date TEXT NOT NULL, starts_on TEXT, ends_on TEXT, replacement_json TEXT,
    PRIMARY KEY (scope_key, series_id, series_anchor, occurrence_date)
)");

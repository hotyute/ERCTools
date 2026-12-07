<?php
declare(strict_types=1);

$db->exec('CREATE TABLE rota_day_note_rows (
    id INTEGER PRIMARY KEY AUTOINCREMENT, month_start TEXT NOT NULL, display_name TEXT NOT NULL,
    display_order INTEGER NOT NULL, height_px INTEGER, created_by_user_id INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$db->exec('ALTER TABLE rota_months ADD COLUMN day_note_height_px INTEGER');
$db->exec('CREATE TABLE IF NOT EXISTS hub_user_preferences (
    user_id INTEGER NOT NULL, preference_key TEXT NOT NULL, preference_value TEXT NOT NULL,
    PRIMARY KEY(user_id, preference_key)
)');
$db->exec('CREATE TABLE rota_supplementary_day_notes (
    row_id INTEGER NOT NULL, shift_date TEXT NOT NULL, note TEXT NOT NULL, note_ends_on TEXT,
    background_color TEXT, note_text_color TEXT, note_font_size_px INTEGER,
    note_bold INTEGER DEFAULT 0, note_italic INTEGER DEFAULT 0, note_underline INTEGER DEFAULT 0,
    note_align TEXT DEFAULT "center", updated_by_user_id INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(row_id, shift_date), FOREIGN KEY(row_id) REFERENCES rota_day_note_rows(id) ON DELETE CASCADE
)');

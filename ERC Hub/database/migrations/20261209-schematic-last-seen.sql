CREATE TABLE IF NOT EXISTS hub_schematic_last_seen (
    set_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    annotation_id BIGINT UNSIGNED NOT NULL,
    marked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_schematic_last_seen_set FOREIGN KEY (set_id) REFERENCES hub_schematic_sets(id) ON DELETE CASCADE,
    CONSTRAINT fk_schematic_last_seen_annotation FOREIGN KEY (annotation_id) REFERENCES hub_schematic_annotations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

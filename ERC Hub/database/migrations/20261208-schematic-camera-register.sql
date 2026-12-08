CREATE TABLE IF NOT EXISTS hub_schematic_cameras (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    set_id BIGINT UNSIGNED NOT NULL,
    camera_number VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    asset_id VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    maintenance_status ENUM('unrecorded', 'due', 'scheduled', 'complete') NOT NULL DEFAULT 'unrecorded',
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_schematic_camera_number (set_id, camera_number),
    CONSTRAINT fk_schematic_camera_set FOREIGN KEY (set_id) REFERENCES hub_schematic_sets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

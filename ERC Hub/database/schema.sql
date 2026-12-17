USE erc_tools;

CREATE TABLE IF NOT EXISTS hub_personnel_files (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    employee_name VARCHAR(160) NOT NULL,
    employee_number VARCHAR(60) NOT NULL DEFAULT '',
    employment_status VARCHAR(20) NOT NULL DEFAULT 'active',
    joined_on DATE NULL,
    left_on DATE NULL,
    review_on DATE NULL,
    retention_review_on DATE NULL,
    owner_user_id BIGINT UNSIGNED NULL,
    profile_json MEDIUMTEXT NOT NULL,
    legal_hold TINYINT(1) NOT NULL DEFAULT 0,
    archived_at DATETIME NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_personnel_account (user_id),
    INDEX idx_personnel_registry (archived_at, employee_name),
    CONSTRAINT fk_personnel_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_personnel_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_personnel_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_personnel_records (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    file_id BIGINT UNSIGNED NOT NULL,
    section_key VARCHAR(40) NOT NULL,
    title VARCHAR(200) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    event_on DATE NOT NULL,
    due_on DATE NULL,
    expires_on DATE NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'open',
    restricted TINYINT(1) NOT NULL DEFAULT 0,
    pinned TINYINT(1) NOT NULL DEFAULT 0,
    owner_user_id BIGINT UNSIGNED NULL,
    template_key VARCHAR(80) NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_personnel_template (file_id, template_key),
    INDEX idx_personnel_records (file_id, restricted, event_on, id),
    INDEX idx_personnel_due (status, due_on, expires_on),
    CONSTRAINT fk_personnel_record_file FOREIGN KEY (file_id) REFERENCES hub_personnel_files(id) ON DELETE RESTRICT,
    CONSTRAINT fk_personnel_record_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_personnel_record_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_personnel_versions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    record_id BIGINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    snapshot_json MEDIUMTEXT NOT NULL,
    reason VARCHAR(1000) NOT NULL,
    actor_name VARCHAR(160) NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_personnel_version (record_id, revision),
    CONSTRAINT fk_personnel_version_record FOREIGN KEY (record_id) REFERENCES hub_personnel_records(id) ON DELETE RESTRICT,
    CONSTRAINT fk_personnel_version_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_personnel_documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    file_id BIGINT UNSIGNED NOT NULL,
    record_id BIGINT UNSIGNED NULL,
    supersedes_id BIGINT UNSIGNED NULL,
    original_name VARCHAR(255) NOT NULL,
    storage_name VARCHAR(80) NOT NULL,
    mime_type VARCHAR(160) NOT NULL,
    byte_size BIGINT UNSIGNED NOT NULL,
    sha256 CHAR(64) NOT NULL,
    restricted TINYINT(1) NOT NULL DEFAULT 0,
    withdrawn_at DATETIME NULL,
    uploaded_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_personnel_documents (file_id, id),
    UNIQUE KEY uq_personnel_storage (storage_name),
    CONSTRAINT fk_personnel_document_file FOREIGN KEY (file_id) REFERENCES hub_personnel_files(id) ON DELETE RESTRICT,
    CONSTRAINT fk_personnel_document_record FOREIGN KEY (record_id) REFERENCES hub_personnel_records(id) ON DELETE RESTRICT,
    CONSTRAINT fk_personnel_document_previous FOREIGN KEY (supersedes_id) REFERENCES hub_personnel_documents(id) ON DELETE RESTRICT,
    CONSTRAINT fk_personnel_document_uploader FOREIGN KEY (uploaded_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_personnel_activity (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    file_id BIGINT UNSIGNED NOT NULL,
    record_id BIGINT UNSIGNED NULL,
    action VARCHAR(40) NOT NULL,
    summary VARCHAR(240) NOT NULL,
    details_json MEDIUMTEXT NOT NULL,
    restricted TINYINT(1) NOT NULL DEFAULT 0,
    actor_name VARCHAR(160) NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_personnel_activity (file_id, id),
    CONSTRAINT fk_personnel_activity_file FOREIGN KEY (file_id) REFERENCES hub_personnel_files(id) ON DELETE RESTRICT,
    CONSTRAINT fk_personnel_activity_record FOREIGN KEY (record_id) REFERENCES hub_personnel_records(id) ON DELETE RESTRICT,
    CONSTRAINT fk_personnel_activity_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The original SOP catalogue is seeded once, retaining manager edits on subsequent releases.
CREATE TABLE IF NOT EXISTS hub_sop_procedures (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    topic VARCHAR(24) NOT NULL,
    title VARCHAR(160) NOT NULL,
    summary VARCHAR(500) NOT NULL DEFAULT '',
    deck_id VARCHAR(128) NOT NULL,
    slide_id VARCHAR(100) NULL,
    sort_order BIGINT UNSIGNED NULL,
    archived_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO hub_sop_procedures (id, topic, title, summary, deck_id, slide_id) VALUES
    (1, 'operations', 'AG Job Roles SOP', 'Role responsibilities in the ERC.', '1eAbdFh6EJUS0Q0jMDlJNGJXfAdNGwF0pS25GoBaQdbo', 'id.p'),
    (2, 'operations', 'AG FLOWCHART', 'A flowchart for navigating the AG operating procedure.', '1ADlGidrN8axvdmSb_V7gbTa_IRSAERCNt6rCk4c7Tbk', 'id.p1'),
    (3, 'systems', 'AG QR Codes SOP', 'Reference for QR codes used in AG operations.', '17paTlNsT705OftrpDKdjZvPcLRyroB_qG_MbhpUid-0', 'id.p'),
    (4, 'setup', 'AG Camera Setup SOP', 'Setup reference for the camera system.', '13QWEL_0JvEszqhtB035t730e9nI4-WjNq8yyNxkkZXY', 'id.p'),
    (5, 'systems', 'AG Controls Screen - SOP', 'Reference for the AG controls screen.', '1ZN3gIc4SbZu65-6SnMbFrusvofawdJTDyOBSElMN7Fs', 'id.g3f58f80c5d0_0_16'),
    (6, 'systems', 'ACTPro Monitor - SOP', 'Reference for using the ACTPro monitor.', '13-bEfxbS0baC-wvBNzyr_aWpdH8LewXKgKRqPV5m9wI', 'id.g3f58f80c5d0_0_16'),
    (7, 'setup', 'AG How to Setup Screens after shut down', 'Setting up the screens again after a shutdown.', '1ZAnQ5pAzolFzQTPhmwvM7j2BO16lwRrT9QIe6CPbY04', 'id.g3f54b762598_0_28'),
    (8, 'operations', 'ERC Exclusion Zones SOP', 'Reference for exclusion zones in the ERC.', '1G4IOknnntJk0XDmVG97jLdU2bdSdkrgtaEIoGNPkqDE', 'id.g3f66bd06a52_1_0'),
    (9, 'systems', 'AG IT Troubleshooting', 'Troubleshooting reference for AG IT.', '1VORf1h6PLVerXxVkv0VtGB3IzrCKpSUtv9U2uJ649sE', 'id.g3f60c249c50_0_0'),
    (10, 'setup', 'Clear Screens', 'Reference for clearing screens.', '16VNx73h-4qAknkACPMkjX09STZc4mVWYOVHX7YksqN8', 'id.g3f66bd06a52_1_0'),
    (11, 'operations', 'ERC SOPs Rework', 'The ERC’s reworked procedures deck.', '1VppL8GuX8xHI--ryFGaafvXhItc8QIrHjU4M0VbhTR0', 'id.g3f3dad30e88_2_44'),
    (12, 'systems', 'AG Smart Alarm Login SOP', 'Reference for signing into AG Smart Alarm.', '1U7gUTRiUBGOzw-PdRmL3oT98QV5vLBL0TGV3vY6tEeo', 'id.p')
ON DUPLICATE KEY UPDATE id = id;

-- Training separates the reading catalogue, person-specific assignments and
-- dated completion events. Legacy spreadsheet identities can remain unlinked
-- until a manager confirms the corresponding Hub account.
CREATE TABLE IF NOT EXISTS hub_training_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    legacy_key VARCHAR(100) NULL,
    category VARCHAR(120) NOT NULL,
    title VARCHAR(300) NOT NULL,
    url TEXT NULL,
    edition VARCHAR(120) NULL,
    source_date DATE NULL,
    renewal_months SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_training_item_legacy (legacy_key),
    INDEX idx_hub_training_item_category (category, active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A roster entry is independent of a Hub account and of any one material.
-- Removed trainees retain their assignments and reading history for audit.
CREATE TABLE IF NOT EXISTS hub_training_staff (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    archived_at DATETIME NULL,
    archived_by_user_id BIGINT UNSIGNED NULL,
    deleted_at DATETIME NULL,
    deleted_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_training_staff_user (user_id),
    INDEX idx_hub_training_staff_roster (deleted_at, name),
    CONSTRAINT fk_hub_training_staff_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_training_staff_deleter FOREIGN KEY (deleted_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_training_staff_archiver FOREIGN KEY (archived_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_training_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    item_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    staff_id BIGINT UNSIGNED NULL,
    legacy_key VARCHAR(150) NULL,
    legacy_staff_name VARCHAR(120) NULL,
    due_on DATE NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    assigned_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_training_assignment_legacy (legacy_key),
    UNIQUE KEY uq_hub_training_assignment_person (item_id, user_id),
    UNIQUE KEY uq_hub_training_assignment_staff (item_id, staff_id),
    INDEX idx_hub_training_assignment_staff (staff_id, active),
    INDEX idx_hub_training_assignment_user (user_id, active),
    INDEX idx_hub_training_assignment_legacy_name (legacy_staff_name),
    CONSTRAINT fk_hub_training_assignment_item FOREIGN KEY (item_id) REFERENCES hub_training_items(id) ON DELETE RESTRICT,
    CONSTRAINT fk_hub_training_assignment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_training_assignment_staff FOREIGN KEY (staff_id) REFERENCES hub_training_staff(id) ON DELETE RESTRICT,
    CONSTRAINT fk_hub_training_assignment_actor FOREIGN KEY (assigned_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_training_assignments
    ADD COLUMN IF NOT EXISTS staff_id BIGINT UNSIGNED NULL AFTER user_id,
    ADD UNIQUE INDEX IF NOT EXISTS uq_hub_training_assignment_staff (item_id, staff_id),
    ADD INDEX IF NOT EXISTS idx_hub_training_assignment_staff (staff_id, active);

CREATE TABLE IF NOT EXISTS hub_training_completions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    assignment_id BIGINT UNSIGNED NOT NULL,
    completed_on DATE NOT NULL,
    source VARCHAR(16) NOT NULL DEFAULT 'self',
    recorded_by_user_id BIGINT UNSIGNED NULL,
    voided_at DATETIME NULL,
    voided_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_training_completion_assignment (assignment_id, voided_at, completed_on),
    CONSTRAINT fk_hub_training_completion_assignment FOREIGN KEY (assignment_id) REFERENCES hub_training_assignments(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_training_completion_actor FOREIGN KEY (recorded_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_training_completion_voider FOREIGN KEY (voided_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Country work is maintained outside the Hub; this module tracks the owner,
-- update cadence, three dated components and a separate manager sign-off.
CREATE TABLE IF NOT EXISTS hub_country_staff (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    legacy_name VARCHAR(120) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_country_staff_user (user_id),
    UNIQUE KEY uq_hub_country_staff_legacy (legacy_name),
    CONSTRAINT fk_hub_country_staff_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_countries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    legacy_key VARCHAR(80) NULL,
    name VARCHAR(180) NOT NULL,
    assignee_user_id BIGINT UNSIGNED NULL,
    legacy_owner_name VARCHAR(120) NULL,
    cycle_months TINYINT UNSIGNED NULL,
    set_code VARCHAR(32) NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_country_legacy (legacy_key),
    UNIQUE KEY uq_hub_country_name (name),
    INDEX idx_hub_country_owner (assignee_user_id, active, name),
    CONSTRAINT fk_hub_country_owner FOREIGN KEY (assignee_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_countries
    ADD COLUMN IF NOT EXISTS staff_id BIGINT UNSIGNED NULL AFTER assignee_user_id;

ALTER TABLE hub_countries
    ADD COLUMN IF NOT EXISTS set_code VARCHAR(32) NULL AFTER cycle_months;

CREATE TABLE IF NOT EXISTS hub_country_components (
    country_id BIGINT UNSIGNED NOT NULL,
    component_key VARCHAR(24) NOT NULL,
    updated_on DATE NULL,
    submitted TINYINT(1) NOT NULL DEFAULT 0,
    signed_off TINYINT(1) NOT NULL DEFAULT 0,
    changes_requested TINYINT(1) NOT NULL DEFAULT 0,
    signed_off_on DATE NULL,
    review_note TEXT NULL,
    changes_note TEXT NULL,
    actioned_on DATE NULL,
    legacy_staff_checked TINYINT(1) NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (country_id, component_key),
    INDEX idx_hub_country_component_review (submitted, signed_off),
    CONSTRAINT fk_hub_country_component_country FOREIGN KEY (country_id) REFERENCES hub_countries(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_country_component_updater FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_country_component_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_country_components
    ADD COLUMN IF NOT EXISTS changes_requested TINYINT(1) NOT NULL DEFAULT 0 AFTER signed_off;

-- The legacy review_note is now the general Note; change requests have their own optional note.
ALTER TABLE hub_country_components
    ADD COLUMN IF NOT EXISTS changes_note TEXT NULL AFTER review_note;

CREATE TABLE IF NOT EXISTS hub_country_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    country_id BIGINT UNSIGNED NOT NULL,
    component_key VARCHAR(24) NULL,
    action VARCHAR(40) NOT NULL,
    summary VARCHAR(500) NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_country_event_country (country_id, created_at, id),
    CONSTRAINT fk_hub_country_event_country FOREIGN KEY (country_id) REFERENCES hub_countries(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_country_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_country_sets (
    code VARCHAR(32) NOT NULL PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_country_set_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The two country lists in James and Samuel's sheets are both labelled Set B.
-- Earlier imports treated the left-hand list as three-month Set A. Correct only
-- untouched imported assignments; an administrator's later edit takes priority.
UPDATE hub_countries c
SET c.cycle_months = 6, c.set_code = 'B'
WHERE c.set_code IS NULL AND c.cycle_months = 3
  AND c.legacy_key LIKE 'country-profiles-2026:%'
  AND c.legacy_owner_name IN ('James', 'Samuel')
  AND NOT EXISTS (
      SELECT 1 FROM hub_country_events e
      WHERE e.country_id = c.id AND e.action = 'updated'
  );

-- NULL marks a row that predates sets; N explicitly means no set, so a later
-- decision to leave a country ungrouped will not be reversed on the next deploy.
UPDATE hub_countries
SET set_code = CASE cycle_months WHEN 3 THEN 'A' WHEN 6 THEN 'B' ELSE 'N' END
WHERE set_code IS NULL;

ALTER TABLE hub_countries
    MODIFY COLUMN set_code VARCHAR(32) NOT NULL DEFAULT 'N';

-- Portal initials belong to the shared ERC Tools account so the same identity
-- is used everywhere in the Hub. Existing accounts keep the automatic fallback
-- until an Administrator chooses a custom value.
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS initials VARCHAR(6) NULL AFTER display_name;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS avatar_colour CHAR(7) NULL AFTER initials;

-- The shared account position must accept Observer, below ERC. Legacy ERC
-- Tools deliberately rejects this rank at login; Hub access is configured
-- separately per Observer account and defaults to no modules.
ALTER TABLE users
    MODIFY COLUMN position ENUM('Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer') NOT NULL;

CREATE TABLE IF NOT EXISTS hub_observer_module_access (
    user_id BIGINT UNSIGNED NOT NULL,
    module_key VARCHAR(32) NOT NULL,
    granted_by_user_id BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, module_key),
    CONSTRAINT fk_hub_observer_access_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_observer_access_actor FOREIGN KEY (granted_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_login_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(128) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    succeeded TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_login_username_time (username, created_at),
    INDEX idx_hub_login_ip_time (ip_address, created_at),
    INDEX idx_hub_login_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Administrator-only Hub Account Creator history. Passwords, salts and hashes
-- are deliberately excluded: the log records who changed an account and
-- whether its password changed, never any credential material.
CREATE TABLE IF NOT EXISTS hub_account_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    action VARCHAR(32) NOT NULL,
    target_user_id BIGINT UNSIGNED NULL,
    target_username VARCHAR(128) NOT NULL,
    display_name VARCHAR(255) NOT NULL,
    position VARCHAR(32) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    password_changed TINYINT(1) NOT NULL DEFAULT 0,
    observer_modules VARCHAR(255) NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    actor_username VARCHAR(128) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_account_audit_target (target_user_id, created_at, id),
    INDEX idx_hub_account_audit_created (created_at, id),
    CONSTRAINT fk_hub_account_audit_target FOREIGN KEY (target_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_account_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_account_audit
    ADD COLUMN IF NOT EXISTS observer_modules VARCHAR(255) NULL AFTER password_changed;

-- Include explicit per-module write grants alongside viewing and messaging actions.
ALTER TABLE hub_account_audit MODIFY COLUMN observer_modules VARCHAR(1024) NULL;

-- Granular powers support position grants plus explicit grant/deny overrides
-- for individual accounts. Administrator defaults remain protected in code.
CREATE TABLE IF NOT EXISTS hub_position_capabilities (
    position_name VARCHAR(100) NOT NULL,
    capability VARCHAR(64) NOT NULL,
    granted_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (position_name, capability),
    INDEX idx_hub_position_capability (capability, position_name),
    CONSTRAINT fk_hub_position_capability_granter FOREIGN KEY (granted_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_user_capabilities (
    user_id BIGINT UNSIGNED NOT NULL,
    capability VARCHAR(64) NOT NULL,
    effect VARCHAR(10) NOT NULL DEFAULT 'grant',
    granted_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, capability),
    INDEX idx_hub_user_capability (capability, user_id),
    CONSTRAINT fk_hub_user_capability_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_user_capability_granter FOREIGN KEY (granted_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_user_capabilities
    ADD COLUMN IF NOT EXISTS effect VARCHAR(10) NOT NULL DEFAULT 'grant' AFTER capability;

CREATE TABLE IF NOT EXISTS hub_power_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    subject_type VARCHAR(20) NOT NULL,
    subject_value VARCHAR(100) NOT NULL,
    capability VARCHAR(64) NOT NULL,
    action VARCHAR(20) NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    actor_username VARCHAR(128) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_power_audit_subject (subject_type, subject_value, created_at),
    INDEX idx_hub_power_audit_created (created_at),
    CONSTRAINT fk_hub_power_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Durable portal-level choices. The rota layout is intentionally global so
-- Playground can exchange its candidate with the version shown to everybody.
CREATE TABLE IF NOT EXISTS hub_portal_settings (
    setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
    setting_value TEXT NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_hub_portal_setting_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Colour palettes contain several status colours; keep existing settings intact.
ALTER TABLE hub_portal_settings MODIFY COLUMN setting_value TEXT NOT NULL;

-- Account-level interface choices follow a person between devices without
-- turning personal display preferences into global portal settings.
CREATE TABLE IF NOT EXISTS hub_user_preferences (
    user_id BIGINT UNSIGNED NOT NULL,
    preference_key VARCHAR(64) NOT NULL,
    preference_value VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, preference_key),
    CONSTRAINT fk_hub_user_preference_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hub_portal_settings (setting_key, setting_value)
  VALUES ('rota_live_layout', 'classic'),
         ('notice_board_live_layout', 'classic'),
         ('portal_name', 'ERC Hub'),
         ('workspace_label', 'MANAGEMENT HUB'),
         ('organisation_label', 'AG WORKPLACE'),
         ('status_message', 'Hub connected'),
         ('notice_title_display_length', '30'),
         ('notice_default_display_period', 'week'),
         ('notice_default_audience', 'all'),
         ('notice_body_font_size', '15'),
         ('notice_posts_bold', '1'),
         ('notice_card_density', 'compact'),
         ('notice_link_previews', '1'),
         ('notice_priority_ordering', '1'),
         ('message_image_uploads_enabled', '1'),
         ('message_image_max_mb', '5'),
         ('message_image_expiry_hours', '48');

-- One small monotonic counter per live module. Writers advance the relevant
-- channel only after their domain change succeeds; authenticated viewers use
-- it to receive a lightweight Server-Sent Event without exposing record data.
CREATE TABLE IF NOT EXISTS hub_live_revisions (
    channel VARCHAR(40) NOT NULL PRIMARY KEY,
    revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hub_live_revisions (channel, revision) VALUES
    ('brew-fund', 0),
    ('tests', 0),
    ('leave', 0),
    ('notices', 0),
    ('calls', 0),
    ('it-faults', 0),
    ('threat-levels', 0);

-- Private-message revisions are created on demand as messages-{user_id}, so
-- only the two conversation participants receive an update notification.

CREATE TABLE IF NOT EXISTS rota_shift_types (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(12) NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL,
    category VARCHAR(24) NOT NULL DEFAULT 'other',
    rota_effect VARCHAR(20) NOT NULL DEFAULT 'none',
    color CHAR(7) NOT NULL,
    text_color CHAR(7) NOT NULL DEFAULT '#14263B',
    sort_order SMALLINT NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existing installations receive their initial behaviour once. Subsequent
-- publishes preserve every name, colour, code, ordering and effect chosen in
-- the Hub instead of restoring the original seed values.
ALTER TABLE rota_shift_types
    ADD COLUMN IF NOT EXISTS rota_effect VARCHAR(20) NULL DEFAULT NULL AFTER category;

UPDATE rota_shift_types
SET rota_effect = CASE code
    WHEN 'D' THEN 'day'
    WHEN 'N' THEN 'night'
    WHEN 'L' THEN 'leave'
    WHEN 'XX' THEN 'vacancy'
    WHEN 'XXN' THEN 'vacancy'
    ELSE 'none'
END
WHERE rota_effect IS NULL;

ALTER TABLE rota_shift_types
    MODIFY COLUMN rota_effect VARCHAR(20) NOT NULL DEFAULT 'none';

INSERT IGNORE INTO rota_shift_types (code, name, category, rota_effect, color, text_color, sort_order) VALUES
    ('D', 'Day shift', 'working', 'day', '#F4D35E', '#5F4700', 10),
    ('N', 'Night shift', 'working', 'night', '#EF6461', '#742927', 20),
    ('L', 'Leave', 'leave', 'leave', '#667085', '#FFFFFF', 30),
    ('S', 'Sick', 'absence', 'none', '#47C96B', '#123E20', 40),
    ('A', 'Not here', 'absence', 'none', '#E955C8', '#5C184D', 50),
    ('DO', 'Days owed', 'leave', 'none', '#69A7E8', '#173F66', 60),
    ('T', 'Training', 'working', 'none', '#F59E42', '#613407', 70),
    ('C', 'Compassionate', 'leave', 'none', '#35D5D2', '#124E4D', 80),
    ('AP', 'Appointment', 'absence', 'none', '#C98CA9', '#4D2438', 90),
    ('XX', 'Vacant', 'vacancy', 'vacancy', '#FFF078', '#674D00', 110),
    ('XXN', 'Vacant (night)', 'vacancy', 'vacancy', '#EF6461', '#742927', 115),
    ('OFF', 'Rest day', 'off', 'none', '#E6EBF0', '#536273', 120);

-- Bring the original built-in vacancy labels forward without overwriting any
-- later custom label an administrator may have chosen.
UPDATE rota_shift_types SET name = 'Vacant'
WHERE code = 'XX' AND name = 'Position to fill';
UPDATE rota_shift_types SET name = 'Vacant (night)'
WHERE code = 'XXN' AND name = 'Night position to fill';

CREATE TABLE IF NOT EXISTS rota_staff (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    display_name VARCHAR(255) NOT NULL,
    team_label VARCHAR(100) NOT NULL DEFAULT 'ERC team',
    display_order INT NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    is_temporary TINYINT(1) NOT NULL DEFAULT 0,
    description VARCHAR(1000) NOT NULL DEFAULT '',
    merged_into_staff_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rota_staff_user (user_id),
    INDEX idx_rota_staff_active_order (active, display_order, display_name),
    CONSTRAINT fk_rota_staff_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE rota_staff
    ADD COLUMN IF NOT EXISTS is_temporary TINYINT(1) NOT NULL DEFAULT 0 AFTER active,
    ADD COLUMN IF NOT EXISTS description VARCHAR(1000) NOT NULL DEFAULT '' AFTER is_temporary,
    ADD COLUMN IF NOT EXISTS merged_into_staff_id BIGINT UNSIGNED NULL AFTER description;

CREATE TABLE IF NOT EXISTS rota_staff_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    staff_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    display_name VARCHAR(255) NOT NULL,
    team_label VARCHAR(100) NOT NULL DEFAULT 'ERC team',
    is_vacant TINYINT(1) NOT NULL DEFAULT 0,
    starts_on DATE NOT NULL,
    ends_on DATE NULL,
    changed_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_rota_assignment_staff_dates (staff_id, starts_on, ends_on),
    INDEX idx_rota_assignment_user_dates (user_id, starts_on, ends_on),
    CONSTRAINT fk_rota_assignment_staff FOREIGN KEY (staff_id) REFERENCES rota_staff(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_assignment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_rota_assignment_editor FOREIGN KEY (changed_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existing rota rows become their first effective-dated position occupants. Legacy
-- XX/Position-to-fill rows are vacancies; rota-only people remain normal occupants.
INSERT INTO rota_staff_assignments
    (staff_id, user_id, display_name, team_label, is_vacant, starts_on)
SELECT
    rs.id,
    CASE
        WHEN UPPER(TRIM(rs.display_name)) IN ('XX', 'VACANT', 'POSITION TO FILL')
          OR LOWER(TRIM(rs.display_name)) LIKE '%position to fill%'
        THEN NULL ELSE rs.user_id
    END,
    CASE
        WHEN UPPER(TRIM(rs.display_name)) IN ('XX', 'VACANT', 'POSITION TO FILL')
          OR LOWER(TRIM(rs.display_name)) LIKE '%position to fill%'
        THEN 'Vacant' ELSE rs.display_name
    END,
    CASE
        WHEN UPPER(TRIM(rs.display_name)) IN ('XX', 'VACANT', 'POSITION TO FILL')
          OR LOWER(TRIM(rs.display_name)) LIKE '%position to fill%'
        THEN 'Vacant rota position' ELSE rs.team_label
    END,
    CASE
        WHEN UPPER(TRIM(rs.display_name)) IN ('XX', 'VACANT', 'POSITION TO FILL')
          OR LOWER(TRIM(rs.display_name)) LIKE '%position to fill%'
        THEN 1 ELSE 0
    END,
    '1900-01-01'
FROM rota_staff rs
WHERE rs.is_temporary = 0 AND rs.merged_into_staff_id IS NULL AND NOT EXISTS (
    SELECT 1 FROM rota_staff_assignments rsa WHERE rsa.staff_id = rs.id
);

-- Existing effective-dated vacancy rows retain their history while adopting
-- the shorter label in every month where they appear.
UPDATE rota_staff_assignments
SET display_name = 'Vacant'
WHERE is_vacant = 1
  AND (UPPER(TRIM(display_name)) IN ('XX', 'POSITION TO FILL')
       OR LOWER(TRIM(display_name)) LIKE '%position to fill%');

UPDATE rota_staff
SET display_name = 'Vacant'
WHERE UPPER(TRIM(display_name)) IN ('XX', 'POSITION TO FILL')
   OR LOWER(TRIM(display_name)) LIKE '%position to fill%';

CREATE TABLE IF NOT EXISTS rota_months (
    month_start DATE NOT NULL PRIMARY KEY,
    status VARCHAR(16) NOT NULL DEFAULT 'draft',
    announcement VARCHAR(1000) NULL,
    published_at TIMESTAMP NULL,
    published_by_user_id BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_rota_month_publisher FOREIGN KEY (published_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE rota_months ADD COLUMN IF NOT EXISTS day_note_height_px SMALLINT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS rota_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    staff_id BIGINT UNSIGNED NOT NULL,
    shift_date DATE NOT NULL,
    shift_type_id SMALLINT UNSIGNED NOT NULL,
    display_code VARCHAR(12) NOT NULL,
    text_size_px TINYINT UNSIGNED NULL,
    wrap_text TINYINT(1) NOT NULL DEFAULT 1,
    note VARCHAR(1000) NULL,
    confirmed TINYINT(1) NOT NULL DEFAULT 0,
    extra_duty TINYINT(1) NOT NULL DEFAULT 0,
    shift_swap TINYINT(1) NOT NULL DEFAULT 0,
    pattern_changed TINYINT(1) NOT NULL DEFAULT 0,
    pending_confirmation TINYINT(1) NOT NULL DEFAULT 0,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rota_entry_staff_date (staff_id, shift_date),
    INDEX idx_rota_entry_date (shift_date),
    CONSTRAINT fk_rota_entry_staff FOREIGN KEY (staff_id) REFERENCES rota_staff(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_entry_type FOREIGN KEY (shift_type_id) REFERENCES rota_shift_types(id),
    CONSTRAINT fk_rota_entry_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE rota_entries
    ADD COLUMN IF NOT EXISTS text_size_px TINYINT UNSIGNED NULL AFTER display_code;

ALTER TABLE rota_entries
    ADD COLUMN IF NOT EXISTS wrap_text TINYINT(1) NOT NULL DEFAULT 1 AFTER text_size_px;

ALTER TABLE rota_entries
    ADD COLUMN IF NOT EXISTS work_start_time TIME NULL AFTER wrap_text,
    ADD COLUMN IF NOT EXISTS work_end_time TIME NULL AFTER work_start_time,
    ADD COLUMN IF NOT EXISTS work_shift_type VARCHAR(8) NULL;

CREATE TABLE IF NOT EXISTS rota_shift_swap_links (
    entry_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    linked_entry_id BIGINT UNSIGNED NOT NULL UNIQUE,
    CONSTRAINT chk_rota_swap_distinct_entries CHECK (entry_id <> linked_entry_id),
    CONSTRAINT fk_rota_swap_entry FOREIGN KEY (entry_id) REFERENCES rota_entries(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_swap_linked_entry FOREIGN KEY (linked_entry_id) REFERENCES rota_entries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rota_days_owed_links (
    entry_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    linked_entry_id BIGINT UNSIGNED NOT NULL,
    INDEX idx_rota_do_linked_entry (linked_entry_id),
    CONSTRAINT chk_rota_do_distinct_entries CHECK (entry_id <> linked_entry_id),
    CONSTRAINT fk_rota_do_source FOREIGN KEY (entry_id) REFERENCES rota_entries(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_do_target FOREIGN KEY (linked_entry_id) REFERENCES rota_entries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rota_day_notes (
    shift_date DATE NOT NULL PRIMARY KEY,
    note VARCHAR(1000) NOT NULL,
    note_ends_on DATE NULL,
    background_color CHAR(7) NULL,
    note_text_color CHAR(7) NULL,
    note_font_size_px TINYINT UNSIGNED NULL,
    note_bold TINYINT(1) NOT NULL DEFAULT 0,
    note_italic TINYINT(1) NOT NULL DEFAULT 0,
    note_underline TINYINT(1) NOT NULL DEFAULT 0,
    note_align VARCHAR(10) NOT NULL DEFAULT 'center',
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_rota_note_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE rota_day_notes
    ADD COLUMN IF NOT EXISTS note_ends_on DATE NULL AFTER note;

ALTER TABLE rota_day_notes
    ADD COLUMN IF NOT EXISTS background_color CHAR(7) NULL AFTER note,
    ADD COLUMN IF NOT EXISTS note_text_color CHAR(7) NULL AFTER background_color,
    ADD COLUMN IF NOT EXISTS note_font_size_px TINYINT UNSIGNED NULL AFTER note_text_color,
    ADD COLUMN IF NOT EXISTS note_bold TINYINT(1) NOT NULL DEFAULT 0 AFTER note_font_size_px,
    ADD COLUMN IF NOT EXISTS note_italic TINYINT(1) NOT NULL DEFAULT 0 AFTER note_bold,
    ADD COLUMN IF NOT EXISTS note_underline TINYINT(1) NOT NULL DEFAULT 0 AFTER note_italic,
    ADD COLUMN IF NOT EXISTS note_align VARCHAR(10) NOT NULL DEFAULT 'center' AFTER note_underline;

CREATE TABLE IF NOT EXISTS rota_day_note_rows (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    month_start DATE NOT NULL,
    display_name VARCHAR(80) NOT NULL,
    display_order INT UNSIGNED NOT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_rota_note_rows_month (month_start, display_order, id),
    CONSTRAINT fk_rota_note_row_author FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE rota_day_note_rows ADD COLUMN IF NOT EXISTS height_px SMALLINT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS rota_supplementary_day_notes (
    row_id BIGINT UNSIGNED NOT NULL,
    shift_date DATE NOT NULL,
    note VARCHAR(1000) NOT NULL,
    note_ends_on DATE NULL,
    background_color CHAR(7) NULL,
    note_text_color CHAR(7) NULL,
    note_font_size_px TINYINT UNSIGNED NULL,
    note_bold TINYINT(1) NOT NULL DEFAULT 0,
    note_italic TINYINT(1) NOT NULL DEFAULT 0,
    note_underline TINYINT(1) NOT NULL DEFAULT 0,
    note_align VARCHAR(10) NOT NULL DEFAULT 'center',
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (row_id, shift_date),
    CONSTRAINT fk_rota_extra_note_row FOREIGN KEY (row_id) REFERENCES rota_day_note_rows(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_extra_note_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A zero row ID identifies the main Day Details row.
CREATE TABLE IF NOT EXISTS rota_day_note_repeats (
    row_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    shift_date DATE NOT NULL,
    repeat_rule VARCHAR(12) NOT NULL,
    repeat_until DATE NOT NULL,
    repeat_weekend_direction VARCHAR(8) NULL,
    repeat_weekend_weekday TINYINT UNSIGNED NULL,
    repeat_move_for VARCHAR(32) NULL,
    repeat_missing_date_direction VARCHAR(8) NULL,
    PRIMARY KEY (row_id, shift_date),
    INDEX idx_rota_note_repeats_range (repeat_until, shift_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_repeat_exceptions (
    scope_key VARCHAR(24) NOT NULL,
    series_id BIGINT UNSIGNED NOT NULL,
    series_anchor VARCHAR(10) NOT NULL DEFAULT '',
    occurrence_date DATE NOT NULL,
    starts_on DATE NULL,
    ends_on DATE NULL,
    replacement_json TEXT NULL,
    PRIMARY KEY (scope_key, series_id, series_anchor, occurrence_date),
    INDEX idx_repeat_exceptions_span (scope_key, starts_on, ends_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rota_cell_notes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    staff_id BIGINT UNSIGNED NOT NULL,
    shift_date DATE NOT NULL,
    content VARCHAR(500) NOT NULL,
    text_color CHAR(7) NULL,
    font_size_px TINYINT UNSIGNED NULL,
    is_bold TINYINT(1) NOT NULL DEFAULT 0,
    is_italic TINYINT(1) NOT NULL DEFAULT 0,
    is_underline TINYINT(1) NOT NULL DEFAULT 0,
    text_align VARCHAR(10) NOT NULL DEFAULT 'center',
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rota_cell_note_staff_date (staff_id, shift_date),
    INDEX idx_rota_cell_note_date (shift_date),
    CONSTRAINT fk_rota_cell_note_staff FOREIGN KEY (staff_id) REFERENCES rota_staff(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_cell_note_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Notes in this table are deliberately separate from the public shift note and
-- from text placed visibly inside a rota cell. They are returned only to rota
-- managers and to the account occupying the position on the note's date.
CREATE TABLE IF NOT EXISTS rota_private_notes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    staff_id BIGINT UNSIGNED NOT NULL,
    shift_date DATE NOT NULL,
    content TEXT NOT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rota_private_note_staff_date (staff_id, shift_date),
    INDEX idx_rota_private_note_date (shift_date),
    CONSTRAINT fk_rota_private_note_staff FOREIGN KEY (staff_id) REFERENCES rota_staff(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_private_note_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_rota_private_note_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A discussion follows the saved private note, including when temporary staff
-- records are linked. Removing the note removes its private discussion too.
CREATE TABLE IF NOT EXISTS rota_private_note_replies (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    note_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    content TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_rota_private_note_reply_thread (note_id, id),
    CONSTRAINT fk_rota_private_note_reply_note FOREIGN KEY (note_id) REFERENCES rota_private_notes(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_private_note_reply_author FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Each viewer reads a private discussion independently. A reply-ID cursor
-- acknowledges only the replies displayed, never a reply arriving afterwards.
CREATE TABLE IF NOT EXISTS rota_private_note_reads (
    note_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    last_read_reply_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (note_id, user_id),
    CONSTRAINT fk_rota_private_note_read_note FOREIGN KEY (note_id) REFERENCES rota_private_notes(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_private_note_read_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rota_bank_holidays (
    holiday_date DATE NOT NULL PRIMARY KEY,
    title VARCHAR(160) NOT NULL,
    source VARCHAR(64) NOT NULL DEFAULT 'manual',
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_rota_bank_holiday_source (source),
    CONSTRAINT fk_rota_bank_holiday_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- England and Wales dates currently published by GOV.UK within the supported rota range.
INSERT IGNORE INTO rota_bank_holidays (holiday_date, title, source) VALUES
    ('2023-01-02', 'New Year''s Day', 'gov.uk:england-and-wales'),
    ('2023-04-07', 'Good Friday', 'gov.uk:england-and-wales'),
    ('2023-04-10', 'Easter Monday', 'gov.uk:england-and-wales'),
    ('2023-05-01', 'Early May bank holiday', 'gov.uk:england-and-wales'),
    ('2023-05-08', 'Bank holiday for the coronation of King Charles III', 'gov.uk:england-and-wales'),
    ('2023-05-29', 'Spring bank holiday', 'gov.uk:england-and-wales'),
    ('2023-08-28', 'Summer bank holiday', 'gov.uk:england-and-wales'),
    ('2023-12-25', 'Christmas Day', 'gov.uk:england-and-wales'),
    ('2023-12-26', 'Boxing Day', 'gov.uk:england-and-wales'),
    ('2024-01-01', 'New Year''s Day', 'gov.uk:england-and-wales'),
    ('2024-03-29', 'Good Friday', 'gov.uk:england-and-wales'),
    ('2024-04-01', 'Easter Monday', 'gov.uk:england-and-wales'),
    ('2024-05-06', 'Early May bank holiday', 'gov.uk:england-and-wales'),
    ('2024-05-27', 'Spring bank holiday', 'gov.uk:england-and-wales'),
    ('2024-08-26', 'Summer bank holiday', 'gov.uk:england-and-wales'),
    ('2024-12-25', 'Christmas Day', 'gov.uk:england-and-wales'),
    ('2024-12-26', 'Boxing Day', 'gov.uk:england-and-wales'),
    ('2025-01-01', 'New Year''s Day', 'gov.uk:england-and-wales'),
    ('2025-04-18', 'Good Friday', 'gov.uk:england-and-wales'),
    ('2025-04-21', 'Easter Monday', 'gov.uk:england-and-wales'),
    ('2025-05-05', 'Early May bank holiday', 'gov.uk:england-and-wales'),
    ('2025-05-26', 'Spring bank holiday', 'gov.uk:england-and-wales'),
    ('2025-08-25', 'Summer bank holiday', 'gov.uk:england-and-wales'),
    ('2025-12-25', 'Christmas Day', 'gov.uk:england-and-wales'),
    ('2025-12-26', 'Boxing Day', 'gov.uk:england-and-wales'),
    ('2026-01-01', 'New Year''s Day', 'gov.uk:england-and-wales'),
    ('2026-04-03', 'Good Friday', 'gov.uk:england-and-wales'),
    ('2026-04-06', 'Easter Monday', 'gov.uk:england-and-wales'),
    ('2026-05-04', 'Early May bank holiday', 'gov.uk:england-and-wales'),
    ('2026-05-25', 'Spring bank holiday', 'gov.uk:england-and-wales'),
    ('2026-08-31', 'Summer bank holiday', 'gov.uk:england-and-wales'),
    ('2026-12-25', 'Christmas Day', 'gov.uk:england-and-wales'),
    ('2026-12-28', 'Boxing Day', 'gov.uk:england-and-wales'),
    ('2027-01-01', 'New Year''s Day', 'gov.uk:england-and-wales'),
    ('2027-03-26', 'Good Friday', 'gov.uk:england-and-wales'),
    ('2027-03-29', 'Easter Monday', 'gov.uk:england-and-wales'),
    ('2027-05-03', 'Early May bank holiday', 'gov.uk:england-and-wales'),
    ('2027-05-31', 'Spring bank holiday', 'gov.uk:england-and-wales'),
    ('2027-08-30', 'Summer bank holiday', 'gov.uk:england-and-wales'),
    ('2027-12-27', 'Christmas Day', 'gov.uk:england-and-wales'),
    ('2027-12-28', 'Boxing Day', 'gov.uk:england-and-wales'),
    ('2028-01-03', 'New Year''s Day', 'gov.uk:england-and-wales'),
    ('2028-04-14', 'Good Friday', 'gov.uk:england-and-wales'),
    ('2028-04-17', 'Easter Monday', 'gov.uk:england-and-wales'),
    ('2028-05-01', 'Early May bank holiday', 'gov.uk:england-and-wales'),
    ('2028-05-29', 'Spring bank holiday', 'gov.uk:england-and-wales'),
    ('2028-08-28', 'Summer bank holiday', 'gov.uk:england-and-wales'),
    ('2028-12-25', 'Christmas Day', 'gov.uk:england-and-wales'),
    ('2028-12-26', 'Boxing Day', 'gov.uk:england-and-wales');

-- Convert any legacy per-person BH cells into one date-level holiday.
INSERT IGNORE INTO rota_bank_holidays (holiday_date, title, source)
SELECT DISTINCT re.shift_date, 'Bank holiday', 'legacy-rota-cell'
FROM rota_entries re
JOIN rota_shift_types st ON st.id = re.shift_type_id
WHERE st.code = 'BH';

DELETE re
FROM rota_entries re
JOIN rota_shift_types st ON st.id = re.shift_type_id
WHERE st.code = 'BH';

UPDATE rota_shift_types SET active = 0 WHERE code = 'BH';

-- Linked accounts now use a neutral rota label instead of organisation metadata.
UPDATE rota_staff SET team_label = 'ERC team' WHERE user_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS rota_audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    action VARCHAR(40) NOT NULL,
    staff_id BIGINT UNSIGNED NULL,
    shift_date DATE NULL,
    summary VARCHAR(500) NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    actor_username VARCHAR(128) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_rota_audit_created (created_at),
    INDEX idx_rota_audit_date (shift_date, created_at),
    CONSTRAINT fk_rota_audit_staff FOREIGN KEY (staff_id) REFERENCES rota_staff(id) ON DELETE SET NULL,
    CONSTRAINT fk_rota_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Shared in-app notifications. These are intentionally portal-specific so
-- they cannot clash with notification tables used by the desktop project.
CREATE TABLE IF NOT EXISTS hub_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    type VARCHAR(40) NOT NULL DEFAULT 'general',
    title VARCHAR(180) NOT NULL,
    message VARCHAR(1000) NOT NULL,
    link_url VARCHAR(500) NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    read_at DATETIME NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_notifications_user_read (user_id, is_read, created_at),
    INDEX idx_hub_notifications_created (created_at),
    CONSTRAINT fk_hub_notification_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_notification_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Administrator-authored reminders feed the same notification inbox. Times
-- are stored in UTC; end_on is an inclusive date in the portal time zone.
CREATE TABLE IF NOT EXISTS hub_custom_notification_schedules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    recipient_user_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    message VARCHAR(1000) NOT NULL,
    source_date DATE NULL,
    source_staff_id BIGINT UNSIGNED NULL,
    source_label VARCHAR(255) NULL,
    start_at DATETIME NOT NULL,
    end_on DATE NOT NULL,
    frequency VARCHAR(20) NOT NULL DEFAULT 'once',
    interval_days SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    next_run_at DATETIME NULL,
    last_scheduled_at DATETIME NULL,
    last_sent_at DATETIME NULL,
    sent_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_custom_notification_due (status, next_run_at, id),
    INDEX idx_hub_custom_notification_recipient (recipient_user_id, id),
    CONSTRAINT fk_hub_custom_notification_recipient FOREIGN KEY (recipient_user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_custom_notification_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_custom_notification_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_custom_notification_schedules
    ADD COLUMN IF NOT EXISTS source_date DATE NULL AFTER message,
    ADD COLUMN IF NOT EXISTS source_staff_id BIGINT UNSIGNED NULL AFTER source_date,
    ADD COLUMN IF NOT EXISTS source_label VARCHAR(255) NULL AFTER source_staff_id;

-- One schedule may notify several people. Existing single-recipient schedules
-- remain valid and are read through their original recipient_user_id until edited.
CREATE TABLE IF NOT EXISTS hub_custom_notification_recipients (
    schedule_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (schedule_id, user_id),
    INDEX idx_hub_custom_notification_recipient_user (user_id, schedule_id),
    CONSTRAINT fk_hub_custom_notification_recipient_schedule FOREIGN KEY (schedule_id)
        REFERENCES hub_custom_notification_schedules(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_custom_notification_recipient_user FOREIGN KEY (user_id)
        REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Annual leave is stored against the ERC Tools user account. Allowance and
-- adjustments remain separate so every balance can be explained and audited.
CREATE TABLE IF NOT EXISTS hub_leave_entitlements (
    user_id BIGINT UNSIGNED NOT NULL,
    leave_year SMALLINT UNSIGNED NOT NULL,
    allowance_days DECIMAL(6,2) NOT NULL DEFAULT 28.00,
    adjustment_days DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    used_days DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    advance_used_days DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, leave_year),
    INDEX idx_hub_leave_entitlement_year (leave_year),
    CONSTRAINT fk_hub_leave_entitlement_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_leave_entitlement_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_leave_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    leave_year SMALLINT UNSIGNED NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    requested_days DECIMAL(6,2) NOT NULL,
    next_year_days DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    reason VARCHAR(1000) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    supervisor_note VARCHAR(1000) NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    condition_responded_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_leave_requests_user (user_id, leave_year, status),
    INDEX idx_hub_leave_requests_review (status, start_date),
    CONSTRAINT fk_hub_leave_request_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_leave_request_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_leave_requests
    ADD COLUMN IF NOT EXISTS condition_responded_at DATETIME NULL AFTER reviewed_at,
    ADD COLUMN IF NOT EXISTS next_year_days DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER requested_days;

ALTER TABLE hub_leave_entitlements
    ADD COLUMN IF NOT EXISTS advance_used_days DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER used_days;

-- A leave request can contain several separate date blocks while still being
-- reviewed, charged and audited as one request.
CREATE TABLE IF NOT EXISTS hub_leave_request_periods (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    request_id BIGINT UNSIGNED NOT NULL,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    UNIQUE KEY uq_hub_leave_period_order (request_id, sort_order),
    INDEX idx_hub_leave_period_dates (start_date, end_date),
    CONSTRAINT fk_hub_leave_period_request FOREIGN KEY (request_id) REFERENCES hub_leave_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preserve every existing single-range request as its first date block.
INSERT INTO hub_leave_request_periods (request_id, sort_order, start_date, end_date)
SELECT r.id, 1, r.start_date, r.end_date
FROM hub_leave_requests r
WHERE NOT EXISTS (
    SELECT 1 FROM hub_leave_request_periods p WHERE p.request_id = r.id
);

CREATE TABLE IF NOT EXISTS hub_leave_request_days (
    request_id BIGINT UNSIGNED NOT NULL,
    leave_date DATE NOT NULL,
    is_bank_holiday TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (request_id, leave_date),
    INDEX idx_hub_leave_day_date (leave_date),
    CONSTRAINT fk_hub_leave_day_request FOREIGN KEY (request_id) REFERENCES hub_leave_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_leave_request_days
    ADD COLUMN IF NOT EXISTS is_bank_holiday TINYINT(1) NOT NULL DEFAULT 0 AFTER leave_date;

CREATE TABLE IF NOT EXISTS hub_leave_balance_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    leave_year SMALLINT UNSIGNED NOT NULL,
    action VARCHAR(40) NOT NULL,
    amount_days DECIMAL(6,2) NOT NULL,
    balance_before DECIMAL(6,2) NOT NULL,
    balance_after DECIMAL(6,2) NOT NULL,
    leave_request_id BIGINT UNSIGNED NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    note VARCHAR(500) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_leave_audit_user (user_id, leave_year, created_at),
    CONSTRAINT fk_hub_leave_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_leave_audit_request FOREIGN KEY (leave_request_id) REFERENCES hub_leave_requests(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_leave_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Staff-managed hours are an approval-gated ledger, separate from annual
-- leave days. A NULL debtor means the company owes the named person.
CREATE TABLE IF NOT EXISTS hub_leave_hours_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    creditor_user_id BIGINT UNSIGNED NOT NULL,
    debtor_user_id BIGINT UNSIGNED NULL,
    entry_type VARCHAR(16) NOT NULL,
    minutes INT UNSIGNED NOT NULL,
    occurred_on DATE NOT NULL,
    note VARCHAR(1000) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    submitted_by_user_id BIGINT UNSIGNED NOT NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    review_note VARCHAR(1000) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_leave_hours_creditor (creditor_user_id, status, id),
    INDEX idx_hub_leave_hours_debtor (debtor_user_id, status, id),
    INDEX idx_hub_leave_hours_review (status, id),
    CONSTRAINT fk_hub_leave_hours_creditor FOREIGN KEY (creditor_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_hub_leave_hours_debtor FOREIGN KEY (debtor_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_hub_leave_hours_submitter FOREIGN KEY (submitted_by_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_hub_leave_hours_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preserve a review decision and its note when the linked entry later changes status.
CREATE TABLE IF NOT EXISTS hub_leave_hours_approval_log (
    hours_entry_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    decision VARCHAR(8) NOT NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewer_name VARCHAR(255) NOT NULL,
    reviewed_at DATETIME NOT NULL,
    review_note VARCHAR(1000) NULL,
    INDEX idx_hub_hours_approval_time (reviewed_at, hours_entry_id),
    CONSTRAINT fk_hub_hours_approval_entry FOREIGN KEY (hours_entry_id) REFERENCES hub_leave_hours_entries(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_hours_approval_rota_links (
    hours_entry_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    rota_entry_id BIGINT UNSIGNED NOT NULL,
    rota_user_id BIGINT UNSIGNED NOT NULL,
    INDEX idx_hours_approval_rota_entry (rota_entry_id),
    CONSTRAINT fk_hours_rota_approval FOREIGN KEY (hours_entry_id) REFERENCES hub_leave_hours_approval_log(hours_entry_id) ON DELETE CASCADE,
    CONSTRAINT fk_hours_rota_shift FOREIGN KEY (rota_entry_id) REFERENCES rota_entries(id) ON DELETE CASCADE,
    CONSTRAINT fk_hours_rota_occupant FOREIGN KEY (rota_user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_hours_approval_rota_links
    ADD COLUMN IF NOT EXISTS hours_kind VARCHAR(16) NULL;

-- A settled manual entry was reviewed. Rota entries set by Administrators
-- at creation record the submitter as reviewer with the same timestamp.
-- A withdrawn Rota entry's review note may have been replaced by its removal reason.
INSERT INTO hub_leave_hours_approval_log (hours_entry_id, decision, reviewed_by_user_id, reviewer_name, reviewed_at, review_note)
SELECT h.id, CASE WHEN h.status = 'declined' THEN 'declined' ELSE 'approved' END,
       h.reviewed_by_user_id, COALESCE(NULLIF(r.display_name, ''), r.username, ''),
       h.reviewed_at, CASE WHEN h.status <> 'withdrawn' THEN h.review_note END
FROM hub_leave_hours_entries h
LEFT JOIN users r ON r.id = h.reviewed_by_user_id
WHERE h.reviewed_at IS NOT NULL
  AND (
      (h.entry_type IN ('earned', 'repaid') AND h.status IN ('approved', 'declined', 'cancelled'))
      OR (
          SUBSTR(h.entry_type, 1, 5) = 'rota_'
          AND h.status IN ('approved', 'declined', 'cancelled', 'withdrawn')
          AND (h.status = 'declined' OR h.reviewed_by_user_id <> h.submitted_by_user_id OR h.reviewed_at > h.created_at)
      )
  )
ON DUPLICATE KEY UPDATE hours_entry_id = VALUES(hours_entry_id);

-- Keep the original approval and explanation intact when a future entry is cancelled.
CREATE TABLE IF NOT EXISTS hub_leave_hours_cancellations (
    hours_entry_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    cancelled_by_user_id BIGINT UNSIGNED NOT NULL,
    cancelled_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_hours_cancellation_time (cancelled_at, hours_entry_id),
    CONSTRAINT fk_hub_hours_cancellation_entry FOREIGN KEY (hours_entry_id) REFERENCES hub_leave_hours_entries(id) ON DELETE RESTRICT,
    CONSTRAINT fk_hub_hours_cancellation_actor FOREIGN KEY (cancelled_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- D/N/L shifts, DO, Extra duty, SS and CS hours changes are explicitly set by rota editors.
-- The link type identifies the shift/modifier; its ledger entry records direction.
-- The original link table name is retained to preserve existing DO history.
CREATE TABLE IF NOT EXISTS hub_rota_hours_deductions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    staff_id BIGINT UNSIGNED NOT NULL,
    shift_date DATE NOT NULL,
    entry_type VARCHAR(16) NOT NULL DEFAULT 'rota_do',
    hours_entry_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY idx_hub_rota_hours_cell (staff_id, shift_date, entry_type),
    UNIQUE KEY uq_hub_rota_hours_entry (hours_entry_id),
    CONSTRAINT fk_hub_rota_hours_staff FOREIGN KEY (staff_id) REFERENCES rota_staff(id) ON DELETE RESTRICT,
    CONSTRAINT fk_hub_rota_hours_entry FOREIGN KEY (hours_entry_id) REFERENCES hub_leave_hours_entries(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_rota_hours_deductions
    ADD COLUMN IF NOT EXISTS entry_type VARCHAR(16) NOT NULL DEFAULT 'rota_do' AFTER shift_date;
SET @erc_rota_hours_key_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'hub_rota_hours_deductions' AND INDEX_NAME = 'PRIMARY' AND COLUMN_NAME = 'id'
), 'SELECT 1', 'ALTER TABLE hub_rota_hours_deductions DROP PRIMARY KEY,
    ADD COLUMN id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT FIRST, ADD PRIMARY KEY (id),
    ADD KEY idx_hub_rota_hours_cell (staff_id, shift_date, entry_type)');
PREPARE erc_rota_hours_key_upgrade FROM @erc_rota_hours_key_sql;
EXECUTE erc_rota_hours_key_upgrade;
DEALLOCATE PREPARE erc_rota_hours_key_upgrade;

-- Sick leave is opt-in per S cell. Store the account that actually occupied the
-- position on that date, so subsequent staff moves cannot transfer their history.
CREATE TABLE IF NOT EXISTS hub_rota_sick_leave (
    staff_id BIGINT UNSIGNED NOT NULL,
    shift_date DATE NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (staff_id, shift_date),
    INDEX idx_hub_sick_leave_account_date (user_id, shift_date),
    CONSTRAINT fk_hub_sick_leave_staff FOREIGN KEY (staff_id) REFERENCES rota_staff(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_sick_leave_account FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_sick_leave_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A prefilled or replenished Rota day keeps its checkbox without an active charge.
CREATE TABLE IF NOT EXISTS hub_rota_annual_leave (
    staff_id BIGINT UNSIGNED NOT NULL,
    shift_date DATE NOT NULL,
    counted TINYINT(1) NOT NULL DEFAULT 1,
    charged_user_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (staff_id, shift_date),
    UNIQUE KEY uq_rota_annual_leave_account_day (charged_user_id, shift_date),
    CONSTRAINT fk_rota_annual_leave_staff FOREIGN KEY (staff_id) REFERENCES rota_staff(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_annual_leave_account FOREIGN KEY (charged_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Each account can have one future allowance replenishment policy. Dates are
-- stored in UTC; recurring policies retain the same Europe/London local time
-- when the next annual run is calculated by the application.
CREATE TABLE IF NOT EXISTS hub_leave_replenishment_schedules (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    allowance_days DECIMAL(6,2) NOT NULL DEFAULT 28.00,
    next_run_at DATETIME NOT NULL,
    carry_over TINYINT(1) NOT NULL DEFAULT 0,
    recurring_annually TINYINT(1) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    note VARCHAR(500) NULL,
    last_run_at DATETIME NULL,
    last_run_leave_year SMALLINT UNSIGNED NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_leave_replenishment_due (status, next_run_at),
    CONSTRAINT fk_hub_leave_replenishment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_leave_replenishment_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_leave_replenishment_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Approved leave temporarily owns the corresponding rota cell. The previous
-- entry snapshot lets a later cancellation restore the rota without losing data.
CREATE TABLE IF NOT EXISTS hub_leave_rota_changes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    leave_request_id BIGINT UNSIGNED NOT NULL,
    staff_id BIGINT UNSIGNED NOT NULL,
    leave_date DATE NOT NULL,
    previous_entry_json LONGTEXT NULL,
    applied_entry_id BIGINT UNSIGNED NULL,
    restored_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_leave_rota_request_date (leave_request_id, staff_id, leave_date),
    INDEX idx_hub_leave_rota_date (leave_date),
    CONSTRAINT fk_hub_leave_rota_request FOREIGN KEY (leave_request_id) REFERENCES hub_leave_requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_leave_rota_staff FOREIGN KEY (staff_id) REFERENCES rota_staff(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_leave_rota_entry FOREIGN KEY (applied_entry_id) REFERENCES rota_entries(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Test Centre definitions and a reusable question bank.
CREATE TABLE IF NOT EXISTS hub_tests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(180) NOT NULL,
    description VARCHAR(1000) NULL,
    instructions LONGTEXT NULL,
    time_limit_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    pass_mark_percent DECIMAL(5,2) NOT NULL DEFAULT 80.00,
    questions_per_attempt SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    max_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    randomize_questions TINYINT(1) NOT NULL DEFAULT 1,
    randomize_options TINYINT(1) NOT NULL DEFAULT 1,
    require_fullscreen TINYINT(1) NOT NULL DEFAULT 1,
    max_focus_violations SMALLINT UNSIGNED NOT NULL DEFAULT 3,
    status VARCHAR(20) NOT NULL DEFAULT 'draft',
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_tests_status (status, title),
    CONSTRAINT fk_hub_test_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_test_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_question_bank (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    question_text LONGTEXT NOT NULL,
    question_type VARCHAR(20) NOT NULL DEFAULT 'single',
    category VARCHAR(120) NOT NULL DEFAULT 'General',
    options_json LONGTEXT NULL,
    correct_answer_json LONGTEXT NOT NULL,
    explanation LONGTEXT NULL,
    points DECIMAL(7,2) NOT NULL DEFAULT 1.00,
    tags VARCHAR(500) NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_question_active (active, created_at),
    CONSTRAINT fk_hub_question_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_question_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add question categories to portals first installed before categorisation was
-- introduced. MariaDB treats this as a no-op on newer installations.
ALTER TABLE hub_question_bank
    ADD COLUMN IF NOT EXISTS category VARCHAR(120) NOT NULL DEFAULT 'General' AFTER question_type;

UPDATE hub_question_bank SET category = 'General' WHERE TRIM(category) = '';

-- Question categories are first-class records so they can be nested, renamed
-- and reordered without rewriting historic attempt snapshots. The original
-- category text remains on each question as a compatibility label.
CREATE TABLE IF NOT EXISTS hub_question_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    parent_id BIGINT UNSIGNED NULL,
    display_order INT NOT NULL DEFAULT 0,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_question_category_sibling (parent_id, name),
    INDEX idx_hub_question_category_tree (parent_id, display_order, id),
    CONSTRAINT fk_hub_question_category_parent FOREIGN KEY (parent_id) REFERENCES hub_question_categories(id) ON DELETE RESTRICT,
    CONSTRAINT fk_hub_question_category_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_question_category_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO hub_question_categories (name, parent_id, display_order)
SELECT 'General', NULL, 100
WHERE NOT EXISTS (
    SELECT 1 FROM hub_question_categories WHERE parent_id IS NULL AND LOWER(TRIM(name)) = 'general'
);

INSERT INTO hub_question_categories (name, parent_id, display_order)
SELECT source.category, NULL, 1000
FROM (
    SELECT DISTINCT TRIM(category) AS category
    FROM hub_question_bank
    WHERE TRIM(category) <> ''
) AS source
WHERE NOT EXISTS (
    SELECT 1 FROM hub_question_categories existing
    WHERE existing.parent_id IS NULL AND LOWER(TRIM(existing.name)) = LOWER(source.category)
);

ALTER TABLE hub_question_bank
    ADD COLUMN IF NOT EXISTS category_id BIGINT UNSIGNED NULL AFTER category;

ALTER TABLE hub_question_bank
    ADD COLUMN IF NOT EXISTS display_order INT NOT NULL DEFAULT 0 AFTER category_id;

UPDATE hub_question_bank question
JOIN hub_question_categories category
  ON category.parent_id IS NULL AND LOWER(TRIM(category.name)) = LOWER(TRIM(question.category))
SET question.category_id = category.id
WHERE question.category_id IS NULL;

ALTER TABLE hub_question_bank
    ADD INDEX IF NOT EXISTS idx_hub_question_category (category_id, active, updated_at);

ALTER TABLE hub_question_bank
    ADD INDEX IF NOT EXISTS idx_hub_question_manual_order (category_id, display_order, id);

CREATE TABLE IF NOT EXISTS hub_test_questions (
    test_id BIGINT UNSIGNED NOT NULL,
    question_id BIGINT UNSIGNED NOT NULL,
    display_order INT NOT NULL DEFAULT 0,
    points_override DECIMAL(7,2) NULL,
    PRIMARY KEY (test_id, question_id),
    INDEX idx_hub_test_questions_order (test_id, display_order),
    CONSTRAINT fk_hub_test_question_test FOREIGN KEY (test_id) REFERENCES hub_tests(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_test_question_question FOREIGN KEY (question_id) REFERENCES hub_question_bank(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_test_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    test_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'assigned',
    due_at DATETIME NULL,
    assigned_by_user_id BIGINT UNSIGNED NULL,
    assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_test_assignment_user (user_id, status, assigned_at),
    INDEX idx_hub_test_assignment_test (test_id, status),
    CONSTRAINT fk_hub_test_assignment_test FOREIGN KEY (test_id) REFERENCES hub_tests(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_test_assignment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_test_assignment_assigner FOREIGN KEY (assigned_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_test_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    assignment_id BIGINT UNSIGNED NOT NULL,
    attempt_number SMALLINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'in_progress',
    session_hash CHAR(64) NOT NULL,
    started_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    submitted_at DATETIME NULL,
    score_points DECIMAL(9,2) NULL,
    possible_points DECIMAL(9,2) NULL,
    percentage DECIMAL(5,2) NULL,
    passed TINYINT(1) NULL,
    integrity_status VARCHAR(20) NOT NULL DEFAULT 'clear',
    focus_violations SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    integrity_events SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    forced_reason VARCHAR(255) NULL,
    ip_address VARCHAR(45) NULL,
    user_agent VARCHAR(500) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_test_attempt_number (assignment_id, attempt_number),
    INDEX idx_hub_test_attempt_status (status, expires_at),
    CONSTRAINT fk_hub_test_attempt_assignment FOREIGN KEY (assignment_id) REFERENCES hub_test_assignments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_test_attempt_questions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    attempt_id BIGINT UNSIGNED NOT NULL,
    question_id BIGINT UNSIGNED NULL,
    display_order INT NOT NULL,
    question_text LONGTEXT NOT NULL,
    question_type VARCHAR(20) NOT NULL,
    options_json LONGTEXT NULL,
    correct_answer_json LONGTEXT NOT NULL,
    answer_json LONGTEXT NULL,
    points DECIMAL(7,2) NOT NULL DEFAULT 1.00,
    answered_at DATETIME NULL,
    UNIQUE KEY uq_hub_attempt_question_order (attempt_id, display_order),
    INDEX idx_hub_attempt_question_attempt (attempt_id),
    CONSTRAINT fk_hub_attempt_question_attempt FOREIGN KEY (attempt_id) REFERENCES hub_test_attempts(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_attempt_question_source FOREIGN KEY (question_id) REFERENCES hub_question_bank(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_test_attempt_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    attempt_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    details_json LONGTEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_attempt_event_attempt (attempt_id, created_at),
    CONSTRAINT fk_hub_attempt_event_attempt FOREIGN KEY (attempt_id) REFERENCES hub_test_attempts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_test_attempt_events
    ADD COLUMN IF NOT EXISTS classification VARCHAR(20) NOT NULL DEFAULT 'review' AFTER event_type,
    ADD COLUMN IF NOT EXISTS counts_toward_limit TINYINT(1) NOT NULL DEFAULT 0 AFTER classification;

-- Anti-cheat behaviour is configurable without rewriting historical events.
-- Each event stores the classification that applied when it happened.
CREATE TABLE IF NOT EXISTS hub_test_integrity_rules (
    event_type VARCHAR(40) NOT NULL PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(500) NOT NULL,
    classification VARCHAR(20) NOT NULL DEFAULT 'review',
    counts_toward_limit TINYINT(1) NOT NULL DEFAULT 0,
    auto_submit TINYINT(1) NOT NULL DEFAULT 0,
    display_order SMALLINT NOT NULL DEFAULT 0,
    updated_by_user_id BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_hub_test_integrity_rule_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hub_test_integrity_rules
    (event_type, name, description, classification, counts_toward_limit, auto_submit, display_order)
VALUES
    ('visibility_hidden', 'Tab or app left', 'The secure test became hidden because the candidate changed tab or application.', 'review', 1, 0, 10),
    ('window_blur', 'Test window lost focus', 'The browser window stopped being the active window.', 'review', 1, 0, 20),
    ('fullscreen_exit', 'Fullscreen exited', 'The candidate left the required fullscreen test workspace.', 'review', 1, 0, 30),
    ('copy', 'Copy attempted', 'Content was copied while the secure test was open.', 'breach', 0, 0, 40),
    ('cut', 'Cut attempted', 'Content was cut while the secure test was open.', 'breach', 0, 0, 50),
    ('paste', 'Paste attempted', 'Content was pasted into the secure test.', 'breach', 0, 0, 60),
    ('context_menu', 'Context menu attempted', 'The browser context menu was requested inside the test.', 'review', 0, 0, 70),
    ('blocked_shortcut', 'Blocked shortcut attempted', 'A restricted keyboard shortcut was used.', 'breach', 0, 0, 80),
    ('duplicate_tab', 'Duplicate test detected', 'The same secure attempt appeared in another tab or browser context.', 'breach', 1, 0, 90),
    ('refresh', 'Page refreshed', 'The secure test page was refreshed during an attempt.', 'review', 0, 0, 100),
    ('network_reconnect', 'Network reconnected', 'The browser reconnected after temporarily losing the live session.', 'record', 0, 0, 110),
    ('multiple_displays_at_gate', 'Multiple displays at entry', 'More than one active display was detected before entering the secure workspace.', 'breach', 0, 0, 120),
    ('multiple_displays_during_attempt', 'Multiple displays detected', 'More than one active display was detected during the attempt.', 'breach', 1, 0, 130),
    ('display_configuration_changed', 'Display configuration changed', 'The display arrangement changed while the test was in progress.', 'breach', 1, 0, 140),
    ('screen_check_unavailable', 'Display check unavailable', 'The browser could not complete the display-integrity check.', 'review', 0, 0, 150);

-- Restore the original anti-cheat preset once for installations that received
-- the configurable popup before the explicit restore action was available.
-- The marker prevents later deployments from overwriting administrator edits.
UPDATE hub_test_integrity_rules
SET classification = CASE
        WHEN event_type IN ('copy', 'cut', 'paste', 'blocked_shortcut', 'duplicate_tab',
                            'multiple_displays_at_gate', 'multiple_displays_during_attempt',
                            'display_configuration_changed') THEN 'breach'
        WHEN event_type = 'network_reconnect' THEN 'record'
        ELSE 'review'
    END,
    counts_toward_limit = CASE
        WHEN event_type IN ('visibility_hidden', 'window_blur', 'fullscreen_exit', 'duplicate_tab',
                            'multiple_displays_during_attempt', 'display_configuration_changed') THEN 1
        ELSE 0
    END,
    auto_submit = 0,
    updated_by_user_id = NULL
WHERE event_type IN ('visibility_hidden', 'window_blur', 'fullscreen_exit', 'copy', 'cut', 'paste',
                     'context_menu', 'blocked_shortcut', 'duplicate_tab', 'refresh', 'network_reconnect',
                     'multiple_displays_at_gate', 'multiple_displays_during_attempt',
                     'display_configuration_changed', 'screen_check_unavailable')
  AND NOT EXISTS (
      SELECT 1 FROM hub_portal_settings WHERE setting_key = 'test_integrity_defaults_v1'
  );
INSERT IGNORE INTO hub_portal_settings (setting_key, setting_value)
VALUES ('test_integrity_defaults_v1', 'restored');

-- Every active account starts with the standard current-year allowance. Future
-- years are created lazily when a request or balance screen first needs them.
INSERT IGNORE INTO hub_leave_entitlements (user_id, leave_year, allowance_days)
SELECT id, YEAR(CURDATE()), 28.00 FROM users WHERE active = 1;

-- Spreadsheet authors survive independently of Hub accounts. Once an
-- administrator links a stand-in, every notice attributed to it resolves to
-- that account while retaining the original workbook label as history.
CREATE TABLE IF NOT EXISTS hub_notice_import_authors (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    source_key VARCHAR(190) NOT NULL,
    display_name VARCHAR(160) NOT NULL,
    initials VARCHAR(12) NOT NULL DEFAULT '',
    linked_user_id BIGINT UNSIGNED NULL,
    linked_by_user_id BIGINT UNSIGNED NULL,
    linked_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_notice_import_author_source (source_key),
    INDEX idx_hub_notice_import_author_link (linked_user_id),
    CONSTRAINT fk_hub_notice_import_author_user FOREIGN KEY (linked_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_notice_import_author_editor FOREIGN KEY (linked_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Official workplace announcements. Every signed-in user may publish and
-- manage their own notices; trusted moderators can manage the whole board.
CREATE TABLE IF NOT EXISTS hub_notice_posts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(180) NOT NULL,
    body LONGTEXT NOT NULL,
    body_html LONGTEXT NULL,
    category VARCHAR(40) NOT NULL DEFAULT 'General',
    priority VARCHAR(20) NOT NULL DEFAULT 'normal',
    pinned TINYINT(1) NOT NULL DEFAULT 0,
    kind VARCHAR(20) NOT NULL DEFAULT 'standard',
    sticky_background CHAR(7) NOT NULL DEFAULT '#FFF4A3',
    sticky_text_color CHAR(7) NOT NULL DEFAULT '#172B3D',
    status VARCHAR(20) NOT NULL DEFAULT 'published',
    expires_at DATETIME NULL,
    author_user_id BIGINT UNSIGNED NULL,
    legacy_author_id BIGINT UNSIGNED NULL,
    legacy_source_key VARCHAR(190) NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_notice_board (status, pinned, created_at),
    INDEX idx_hub_notice_sticky (status, kind, created_at),
    INDEX idx_hub_notice_expiry (expires_at),
    INDEX idx_hub_notice_legacy_author (legacy_author_id),
    UNIQUE KEY uq_hub_notice_legacy_source (legacy_source_key),
    CONSTRAINT fk_hub_notice_author FOREIGN KEY (author_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_notice_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Short-lived composer presence only; notice draft content is never stored here.
CREATE TABLE IF NOT EXISTS hub_notice_composing (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    updated_at DATETIME NOT NULL,
    INDEX idx_hub_notice_composing_updated (updated_at),
    CONSTRAINT fk_hub_notice_composing_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Uploaded notice files are stored outside the public release. Only metadata
-- lives here; downloads go through an authenticated, permission-checked route.
CREATE TABLE IF NOT EXISTS hub_notice_attachments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    notice_id BIGINT UNSIGNED NOT NULL,
    storage_name VARCHAR(64) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    byte_size BIGINT UNSIGNED NOT NULL,
    width INT UNSIGNED NOT NULL DEFAULT 0,
    height INT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NULL,
    INDEX idx_hub_notice_attachments_notice (notice_id, id),
    INDEX idx_hub_notice_attachments_expiry (expires_at, id),
    UNIQUE KEY uq_hub_notice_attachment_storage (storage_name),
    CONSTRAINT fk_hub_notice_attachment_notice FOREIGN KEY (notice_id) REFERENCES hub_notice_posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_notice_attachments
    ADD COLUMN IF NOT EXISTS expires_at DATETIME NULL AFTER created_at,
    ADD INDEX IF NOT EXISTS idx_hub_notice_attachments_expiry (expires_at, id);

-- Files uploaded before configurable expiry existed receive a full 30 days from migration.
UPDATE hub_notice_attachments
SET expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 720 HOUR)
WHERE expires_at IS NULL;

-- Editable Notice Board category/priority presentation. Stable priority codes
-- remain on posts so ordering and notification behaviour do not change when
-- a manager edits their labels or colours.
CREATE TABLE IF NOT EXISTS hub_notice_taxonomy (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    config_json LONGTEXT NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_hub_notice_taxonomy_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_notice_posts
    ADD COLUMN IF NOT EXISTS body_html LONGTEXT NULL AFTER body,
    ADD COLUMN IF NOT EXISTS kind VARCHAR(20) NOT NULL DEFAULT 'standard' AFTER pinned,
    ADD COLUMN IF NOT EXISTS sticky_background CHAR(7) NOT NULL DEFAULT '#FFF4A3' AFTER kind,
    ADD COLUMN IF NOT EXISTS sticky_text_color CHAR(7) NOT NULL DEFAULT '#172B3D' AFTER sticky_background,
    ADD COLUMN IF NOT EXISTS legacy_author_id BIGINT UNSIGNED NULL AFTER author_user_id,
    ADD COLUMN IF NOT EXISTS legacy_source_key VARCHAR(190) NULL AFTER legacy_author_id,
    ADD INDEX IF NOT EXISTS idx_hub_notice_sticky (status, kind, created_at),
    ADD INDEX IF NOT EXISTS idx_hub_notice_legacy_author (legacy_author_id),
    ADD UNIQUE INDEX IF NOT EXISTS uq_hub_notice_legacy_source (legacy_source_key);

CREATE TABLE IF NOT EXISTS hub_notice_reads (
    notice_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notice_id, user_id),
    INDEX idx_hub_notice_reads_user (user_id, read_at),
    CONSTRAINT fk_hub_notice_read_notice FOREIGN KEY (notice_id) REFERENCES hub_notice_posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_notice_read_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Personal bookmarks are separate from pins, which affect the shared board.
CREATE TABLE IF NOT EXISTS hub_notice_favourites (
    notice_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notice_id, user_id),
    INDEX idx_hub_notice_favourites_user (user_id, created_at, notice_id),
    CONSTRAINT fk_hub_notice_favourite_notice FOREIGN KEY (notice_id) REFERENCES hub_notice_posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_notice_favourite_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A notice remains visible to the whole workplace, while this snapshot records
-- exactly who the poster requires to acknowledge it.
CREATE TABLE IF NOT EXISTS hub_notice_required_readers (
    notice_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    required_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notice_id, user_id),
    INDEX idx_hub_notice_required_user (user_id, required_at),
    CONSTRAINT fk_hub_notice_required_notice FOREIGN KEY (notice_id) REFERENCES hub_notice_posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_notice_required_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Replies stay attached to the notice record. Reading remains open to the
-- workplace, while write access is checked against the notice's author and
-- current required-reader list for every reply.
CREATE TABLE IF NOT EXISTS hub_notice_replies (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    notice_id BIGINT UNSIGNED NOT NULL,
    author_user_id BIGINT UNSIGNED NULL,
    legacy_author_id BIGINT UNSIGNED NULL,
    legacy_source_key VARCHAR(190) NULL,
    body TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_notice_reply_thread (notice_id, created_at, id),
    INDEX idx_hub_notice_reply_author (author_user_id, created_at),
    INDEX idx_hub_notice_reply_legacy_author (legacy_author_id),
    UNIQUE KEY uq_hub_notice_reply_legacy_source (legacy_source_key),
    CONSTRAINT fk_hub_notice_reply_notice FOREIGN KEY (notice_id) REFERENCES hub_notice_posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_notice_reply_author FOREIGN KEY (author_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_notice_replies
    ADD COLUMN IF NOT EXISTS legacy_author_id BIGINT UNSIGNED NULL AFTER author_user_id,
    ADD COLUMN IF NOT EXISTS legacy_source_key VARCHAR(190) NULL AFTER legacy_author_id,
    ADD INDEX IF NOT EXISTS idx_hub_notice_reply_legacy_author (legacy_author_id),
    ADD UNIQUE INDEX IF NOT EXISTS uq_hub_notice_reply_legacy_source (legacy_source_key);

CREATE TABLE IF NOT EXISTS hub_notice_reply_reads (
    reply_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (reply_id, user_id),
    INDEX idx_hub_notice_reply_reads_user (user_id),
    CONSTRAINT fk_hub_notice_reply_reads_reply FOREIGN KEY (reply_id) REFERENCES hub_notice_replies(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_notice_reply_reads_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_notice_reply_likes (
    reply_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (reply_id, user_id),
    INDEX idx_hub_notice_reply_likes_user (user_id),
    CONSTRAINT fk_hub_notice_reply_likes_reply FOREIGN KEY (reply_id) REFERENCES hub_notice_replies(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_notice_reply_likes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_notice_link_previews (
    url_hash CHAR(64) NOT NULL PRIMARY KEY,
    url TEXT NOT NULL,
    resolved_url TEXT NOT NULL,
    title VARCHAR(500) NOT NULL,
    description VARCHAR(1000) NULL,
    site_name VARCHAR(255) NOT NULL,
    image_url TEXT NULL,
    favicon_url TEXT NULL,
    frame_blocked TINYINT(1) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'ready',
    fetched_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_notice_preview_fetched (fetched_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_notice_link_previews
    ADD COLUMN IF NOT EXISTS image_url TEXT NULL AFTER site_name;

ALTER TABLE hub_notice_link_previews
    ADD COLUMN IF NOT EXISTS favicon_url TEXT NULL AFTER image_url;

ALTER TABLE hub_notice_link_previews
    ADD COLUMN IF NOT EXISTS frame_blocked TINYINT(1) NOT NULL DEFAULT 0 AFTER favicon_url;

-- Recheck cached framing policies after browser-only preview support was added.
UPDATE hub_notice_link_previews
SET fetched_at = '2000-01-01 00:00:00'
WHERE NOT EXISTS (
    SELECT 1 FROM hub_portal_settings
    WHERE setting_key = 'notice_link_preview_frame_policy_v3'
);
INSERT IGNORE INTO hub_portal_settings (setting_key, setting_value)
VALUES ('notice_link_preview_frame_policy_v3', 'enabled');

-- Existing notices predate audience selection, so preserve their established
-- behaviour by requiring every currently active account exactly once.
INSERT IGNORE INTO hub_notice_required_readers (notice_id, user_id)
SELECT n.id, u.id
FROM hub_notice_posts n
JOIN users u ON u.active = 1
WHERE n.status = 'published'
  AND NOT EXISTS (
      SELECT 1 FROM hub_portal_settings
      WHERE setting_key = 'notice_required_readers_v1'
  );
INSERT IGNORE INTO hub_portal_settings (setting_key, setting_value)
VALUES ('notice_required_readers_v1', 'backfilled');

-- Earlier builds marked every visible notice as read just by opening the
-- board. Clear those non-acknowledgements exactly once so the new checkbox is
-- truthful, then retain all explicitly recorded ticks on later publishes.
DELETE FROM hub_notice_reads
WHERE NOT EXISTS (
    SELECT 1 FROM hub_portal_settings
    WHERE setting_key = 'notice_explicit_acknowledgement_v1'
);
INSERT IGNORE INTO hub_portal_settings (setting_key, setting_value)
VALUES ('notice_explicit_acknowledgement_v1', 'enabled');

-- Twice-daily national and Northern Ireland threat-level checks. Calendar
-- slots are generated by the Hub, so the database stores only completed
-- checks rather than pre-built blank spreadsheet rows. A snapshot of the
-- checker's initials keeps imported and historic records intelligible if an
-- account is later renamed or removed.
CREATE TABLE IF NOT EXISTS hub_threat_level_checks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    check_date DATE NOT NULL,
    shift VARCHAR(10) NOT NULL,
    national_level VARCHAR(20) NOT NULL,
    ni_level VARCHAR(20) NOT NULL,
    note TEXT NULL,
    checked_at DATETIME NOT NULL,
    checker_user_id BIGINT UNSIGNED NULL,
    checker_initials VARCHAR(6) NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    legacy_source_key VARCHAR(190) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_threat_slot (check_date, shift),
    UNIQUE KEY uq_hub_threat_legacy_source (legacy_source_key),
    INDEX idx_hub_threat_period (check_date, shift, id),
    INDEX idx_hub_threat_checker (checker_user_id, check_date),
    CONSTRAINT fk_hub_threat_checker FOREIGN KEY (checker_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_threat_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_threat_level_check_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    check_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(30) NOT NULL,
    message VARCHAR(255) NOT NULL,
    before_json LONGTEXT NULL,
    after_json LONGTEXT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_threat_event (check_id, created_at, id),
    CONSTRAINT fk_hub_threat_event_check FOREIGN KEY (check_id) REFERENCES hub_threat_level_checks(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_threat_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preserve the full record and its event history when its original checker
-- removes a mistaken entry. The calendar slot then becomes available again.
CREATE TABLE IF NOT EXISTS hub_threat_level_deleted_checks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    original_check_id BIGINT UNSIGNED NOT NULL,
    record_json LONGTEXT NOT NULL,
    events_json LONGTEXT NOT NULL,
    deleted_by_user_id BIGINT UNSIGNED NULL,
    deleted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_threat_deleted_original (original_check_id),
    CONSTRAINT fk_hub_threat_deleted_actor FOREIGN KEY (deleted_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- IT fault reporting and its immutable operational log. Reports retain their
-- complete conversation and workflow history after resolution.
CREATE TABLE IF NOT EXISTS hub_it_faults (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(180) NOT NULL,
    description LONGTEXT NOT NULL,
    category VARCHAR(40) NOT NULL DEFAULT 'Issue',
    component VARCHAR(40) NULL,
    legacy_category VARCHAR(40) NULL,
    priority VARCHAR(20) NOT NULL DEFAULT 'normal',
    status VARCHAR(20) NOT NULL DEFAULT 'open',
    location VARCHAR(160) NULL,
    asset_name VARCHAR(160) NULL,
    reporter_user_id BIGINT UNSIGNED NULL,
    source_reporter_name VARCHAR(120) NULL,
    source_reported_on DATE NULL,
    legacy_source_key VARCHAR(190) NULL,
    assigned_to_user_id BIGINT UNSIGNED NULL,
    resolution_note LONGTEXT NULL,
    resolved_by_user_id BIGINT UNSIGNED NULL,
    resolved_at DATETIME NULL,
    occurred_at DATETIME NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    deleted_at DATETIME NULL,
    deleted_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_it_fault_status (status, priority, created_at),
    INDEX idx_hub_it_fault_reporter (reporter_user_id, created_at),
    INDEX idx_hub_it_fault_assignee (assigned_to_user_id, status),
    UNIQUE KEY uq_hub_it_fault_legacy_source (legacy_source_key),
    CONSTRAINT fk_hub_it_fault_reporter FOREIGN KEY (reporter_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_it_fault_assignee FOREIGN KEY (assigned_to_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_it_fault_resolver FOREIGN KEY (resolved_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_it_faults
    ADD COLUMN IF NOT EXISTS component VARCHAR(40) NULL AFTER category,
    ADD COLUMN IF NOT EXISTS legacy_category VARCHAR(40) NULL AFTER component,
    ADD COLUMN IF NOT EXISTS source_reporter_name VARCHAR(120) NULL AFTER reporter_user_id,
    ADD COLUMN IF NOT EXISTS source_reported_on DATE NULL AFTER source_reporter_name,
    ADD COLUMN IF NOT EXISTS legacy_source_key VARCHAR(190) NULL AFTER source_reported_on,
    ADD COLUMN IF NOT EXISTS occurred_at DATETIME NULL AFTER resolved_at,
    MODIFY COLUMN category VARCHAR(40) NOT NULL DEFAULT 'Issue',
    ADD UNIQUE INDEX IF NOT EXISTS uq_hub_it_fault_legacy_source (legacy_source_key);

-- Keep the original pre-2026 category for audit while moving existing reports
-- into the Issue/Suggestion taxonomy. Only clear-cut component matches map.
UPDATE hub_it_faults
SET legacy_category = COALESCE(legacy_category, category),
    component = CASE
        WHEN category IN ('Hardware', 'Software', 'Network') AND component IS NULL THEN category
        ELSE component
    END,
    category = 'Issue'
WHERE category NOT IN ('Issue', 'Suggestion');

CREATE TABLE IF NOT EXISTS hub_it_fault_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    fault_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    message LONGTEXT NOT NULL,
    old_value VARCHAR(255) NULL,
    new_value VARCHAR(255) NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_it_fault_event (fault_id, created_at, id),
    CONSTRAINT fk_hub_it_fault_event_fault FOREIGN KEY (fault_id) REFERENCES hub_it_faults(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_it_fault_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Historical IT workbook records are inserted below. The source key makes
-- each import idempotent, and the date-only source is retained separately.
-- 202 dated IT records from the five workbook tabs (January–September 2026).
-- The workbook supplies dates, not reliable times; source_reported_on is authoritative.
-- The sortable noon timestamp is not presented as the original report time.
-- Three source date typos were normalised; their raw values are recorded in import events.
INSERT INTO hub_it_faults
    (title, description, category, source_reporter_name, source_reported_on,
     legacy_source_key, created_at, updated_at)
VALUES
    ('RH, Navy pod unable to access sticky notes on email.', 'RH, Navy pod unable to access sticky notes on email.', 'Issue', 'Shandy', '2026-01-28', 'it-issues-2026:Jan to May 26:8', '2026-01-28 12:00:00', '2026-01-28 12:00:00'),
    ('LH. Black pod, warning issue on smart alarm helth system', 'LH. Black pod,  warning issue on smart alarm helth system', 'Issue', 'Nat', '2026-02-12', 'it-issues-2026:Jan to May 26:10', '2026-02-12 12:00:00', '2026-02-12 12:00:00'),
    ('During live testing a second call came in. Original call responding pod went to a blue answer…', 'During live testing a second call came in. Original call responding pod went to a blue answer screen and afterwards whenthe second pod answered the call the two incoming calls had a shared messgaer and the orignal messages had diasppered ', 'Issue', 'Nat', '2026-02-13', 'it-issues-2026:Jan to May 26:11', '2026-02-13 12:00:00', '2026-02-13 12:00:00'),
    ('When first setting up for the shift on pod 10 ALL screens blanked out and the computer shut down…', 'When first setting up for the shift on pod 10 ALL screens blanked out and the computer shut down and restarted without a command to do so', 'Issue', 'Stew', '2026-02-24', 'it-issues-2026:Jan to May 26:12', '2026-02-24 12:00:00', '2026-02-24 12:00:00'),
    ('Headsets on the NAVY pod are temperamental, dont appear to be working properly', 'Headsets on the NAVY pod are temperamental, dont appear to be working properly', 'Issue', 'Nat', '2026-03-07', 'it-issues-2026:Jan to May 26:14', '2026-03-07 12:00:00', '2026-03-07 12:00:00'),
    ('Pod 5 screen 4 keeps turning itself off (Potentily fixed HDMI cable loose may need replacing)', 'Pod 5 screen 4 keeps turning itself off (Potentily fixed HDMI cable loose may need replacing)', 'Issue', 'Leroy', '2026-03-09', 'it-issues-2026:Jan to May 26:15', '2026-03-09 12:00:00', '2026-03-09 12:00:00'),
    ('All pods bar Black (LH) have been logged out of smart alarm, an OTP is required, but not being…', 'All pods bar Black (LH) have been logged out of smart alarm, an OTP is required, but not being sent. TF briefed and now dealing.', 'Issue', 'Shandy', '2026-03-12', 'it-issues-2026:Jan to May 26:16', '2026-03-12 12:00:00', '2026-03-12 12:00:00'),
    ('pod 4 & 5 stay connected after demo com check and have to be force closed', 'pod 4 & 5 stay connected after demo com check and have to be force closed', 'Issue', 'Jeff', '2026-03-15', 'it-issues-2026:Jan to May 26:17', '2026-03-15 12:00:00', '2026-03-15 12:00:00'),
    ('exclusion zones and Job track have stopped working. also we have lost the satellite map on all pods…', 'exclusion zones and Job track have stopped working. also we have lost the satellite map on all pods when doing AG test calls. TF informed (now fixed)', 'Issue', 'Stew', '2026-03-28', 'it-issues-2026:Jan to May 26:18', '2026-03-28 12:00:00', '2026-03-28 12:00:00'),
    ('Comms Check Call dropped without connecting with ERC. On 2nd call, all Pods continued to ring…', 'Comms Check Call dropped without connecting with ERC. On 2nd call, all Pods continued to ring despite one being answered.', 'Issue', 'Shandy', '2026-03-29', 'it-issues-2026:Jan to May 26:19', '2026-03-29 12:00:00', '2026-03-29 12:00:00'),
    ('19:39 Comms Checking Hanging Call Pod 9', '19:39 Comms Checking Hanging Call Pod 9', 'Issue', 'Shandy', '2026-03-29', 'it-issues-2026:Jan to May 26:20', '2026-03-29 12:00:00', '2026-03-29 12:00:00'),
    ('22:58 Comms Check Hanging Call Pod 5', '22:58 Comms Check Hanging Call Pod 5', 'Issue', 'Shandy', '2026-03-29', 'it-issues-2026:Jan to May 26:21', '2026-03-29 12:00:00', '2026-03-29 12:00:00'),
    ('10:05 During comms check all pods were joined to the call, pods 3 & 6 were creating feed back…', '10:05 During comms check all pods were joined to the call, pods 3 & 6 were creating feed back making the comms check unworkable', 'Issue', 'Jeff', '2026-03-30', 'it-issues-2026:Jan to May 26:22', '2026-03-30 12:00:00', '2026-03-30 12:00:00'),
    ('06:01 Comms check, pod 3 still hanging.', '06:01 Comms check, pod 3 still hanging. ', 'Issue', 'Nat', '2026-03-31', 'it-issues-2026:Jan to May 26:23', '2026-03-31 12:00:00', '2026-03-31 12:00:00'),
    ('09:58 Comms check, Pod 4 and 10 smart alarm logged out between last comms check 08:19', '09:58 Comms check, Pod 4 and 10 smart alarm logged out between last comms check 08:19', 'Issue', 'James', '2026-04-01', 'it-issues-2026:Jan to May 26:27', '2026-04-01 12:00:00', '2026-04-01 12:00:00'),
    ('14:50 Comms Check, Pod 4 and Pod 5 Still hanging after call ended.', '14:50 Comms Check, Pod 4 and Pod 5 Still hanging after call ended.', 'Issue', 'Dave', '2026-04-01', 'it-issues-2026:Jan to May 26:28', '2026-04-01 12:00:00', '2026-04-01 12:00:00'),
    ('16:19 Comms check, Pod 3 and Pod 9 still hanging after call ended.', '16:19 Comms check, Pod 3 and Pod 9 still hanging after call ended.', 'Issue', 'Dave', '2026-04-02', 'it-issues-2026:Jan to May 26:29', '2026-04-02 12:00:00', '2026-04-02 12:00:00'),
    ('05:00, Nightshift started to clear call logs on ERC App, when App was re-opened, it would not…', '05:00, Nightshift started to clear call logs on ERC App, when App was re-opened, it would not connect.  Pods 1 - 4 and 9&10 off line.  Pods 5&6 not shut down and still working. ', 'Issue', 'Shandy', '2026-04-03', 'it-issues-2026:Jan to May 26:30', '2026-04-03 12:00:00', '2026-04-03 12:00:00'),
    ('05:17 Message sent to TF.', '05:17 Message sent to TF.', 'Issue', 'Shandy', '2026-04-03', 'it-issues-2026:Jan to May 26:31', '2026-04-03 12:00:00', '2026-04-03 12:00:00'),
    ('07:24 TF stated unlikely anything will be done until after the weekend.', '07:24 TF stated unlikely anything will be done until after the weekend.', 'Issue', 'Shandy', '2026-04-03', 'it-issues-2026:Jan to May 26:32', '2026-04-03 12:00:00', '2026-04-03 12:00:00'),
    ('09:16 TF contacted Ops Room, he stated that Issue was now resolved. All Pods checked and confirmed.', '09:16 TF contacted Ops Room, he stated that Issue was now resolved.  All Pods checked and confirmed.', 'Issue', 'Shandy', '2026-04-03', 'it-issues-2026:Jan to May 26:33', '2026-04-03 12:00:00', '2026-04-03 12:00:00'),
    ('09:59 Comms Check Hanging Call Pods 5&6', '09:59 Comms Check Hanging Call Pods 5&6', 'Issue', 'Shandy', '2026-04-03', 'it-issues-2026:Jan to May 26:34', '2026-04-03 12:00:00', '2026-04-03 12:00:00'),
    ('11:36 Comms Check Hanging Call Pods 5,6,7 & 3', '11:36 Comms Check Hanging Call Pods 5,6,7 & 3', 'Issue', 'Shandy', '2026-04-03', 'it-issues-2026:Jan to May 26:35', '2026-04-03 12:00:00', '2026-04-03 12:00:00'),
    ('13:10 Comms Check Hanging Calls 4,5,6,7,8,9 & 10', '13:10 Comms Check Hanging Calls 4,5,6,7,8,9 & 10', 'Issue', 'Shandy', '2026-04-03', 'it-issues-2026:Jan to May 26:36', '2026-04-03 12:00:00', '2026-04-03 12:00:00'),
    ('16:30 Comms Check Pod 8 Smart Alarm Logged Out', '16:30 Comms Check Pod 8 Smart Alarm Logged Out', 'Issue', 'Shandy', '2026-04-03', 'it-issues-2026:Jan to May 26:37', '2026-04-03 12:00:00', '2026-04-03 12:00:00'),
    ('19:02 On comms check pod 7 smart alarm logged out.', '19:02 On comms check  pod 7 smart alarm logged out.', 'Issue', 'Dave', '2026-04-03', 'it-issues-2026:Jan to May 26:38', '2026-04-03 12:00:00', '2026-04-03 12:00:00'),
    ('16:35 Comms Check Hanging Call Pods 5', '16:35 Comms Check Hanging Call Pods 5', 'Issue', 'Mick', '2026-04-04', 'it-issues-2026:Jan to May 26:39', '2026-04-04 12:00:00', '2026-04-04 12:00:00'),
    ('18:29 Pod 8 Comms Check, Tryed To Join The Call But It Wouldnt Join, But Had a Call Hanging…', '18:29 Pod 8 Comms Check, Tryed To Join The Call But It Wouldnt Join, But Had a Call Hanging, Remaining Pods Still Ringing, Went To Each Pod To Answer, Still Didnt Join The Call, But Showed As Call ', 'Issue', 'Dave', '2026-04-04', 'it-issues-2026:Jan to May 26:40', '2026-04-04 12:00:00', '2026-04-04 12:00:00'),
    ('Hanging, Remaining Pods Still Ringing Repeated On Each Pod, But Same As Above, Joined The Call On…', 'Hanging, Remaining Pods Still Ringing Repeated On Each Pod, But Same As Above, Joined The Call On Pod 8 And Then Closed The Call And All Remaining Pods, Nothing Was Hangng. Redid Comms Check.', 'Issue', 'Dave', '2026-04-04', 'it-issues-2026:Jan to May 26:41', '2026-04-04 12:00:00', '2026-04-04 12:00:00'),
    ('19.43 after comes check all pods had to be forced shut down', '19.43 after comes check all pods had to be forced shut down', 'Issue', 'Nick', '2026-04-07', 'it-issues-2026:Jan to May 26:42', '2026-04-07 12:00:00', '2026-04-07 12:00:00'),
    ('23.18 after comms check all the pods that where not joined from had to be forced shut down', '23.18 after comms check all the pods that where not joined from had to be forced shut down', 'Issue', 'Nick', '2026-04-07', 'it-issues-2026:Jan to May 26:43', '2026-04-07 12:00:00', '2026-04-07 12:00:00'),
    ('03.05 - confirmed that when a comms check is done all the pods that do not join have to be forced…', '03.05 - confirmed that when a comms check is done all the pods that do not join have to be forced to shut, all the ones that join shut of as they should.', 'Issue', 'Nick', '2026-04-08', 'it-issues-2026:Jan to May 26:44', '2026-04-08 12:00:00', '2026-04-08 12:00:00'),
    ('04.39 - tried to do comms check but on pod 8 - did not ring but others did - when rung off and…', '04.39 - tried to do comms check but on pod 8 - did not ring but others did - when rung off and resert the comms call then went through - comms check completed without isue after that.', 'Issue', 'Nick', '2026-04-08', 'it-issues-2026:Jan to May 26:45', '2026-04-08 12:00:00', '2026-04-08 12:00:00'),
    ('06:04 Comms check, Pod 4 smart alarm logged out between last comms check', '06:04 Comms check, Pod 4 smart alarm logged out between last comms check ', 'Issue', 'Leroy', '2026-04-09', 'it-issues-2026:Jan to May 26:46', '2026-04-09 12:00:00', '2026-04-09 12:00:00'),
    ('09:38 after comms check hanging Call on Pods 4. Pod 3/4 was not opened up to check smart alarm', '09:38  after comms check hanging Call on  Pods 4. Pod 3/4 was not opened up to check smart alarm ', 'Issue', 'Leroy', '2026-04-09', 'it-issues-2026:Jan to May 26:47', '2026-04-09 12:00:00', '2026-04-09 12:00:00'),
    ('01:05 - Comms checks have been perfect all shift until - Answered on Pod 9 and smart alarm had…', '01:05 -  Comms checks have been perfect all shift until - Answered on Pod 9 and smart alarm had logged out, logged back in during the call, worked fine but Pod 10 was hanging the call after. ', 'Issue', 'Nat', '2026-04-10', 'it-issues-2026:Jan to May 26:48', '2026-04-10 12:00:00', '2026-04-10 12:00:00'),
    ('06:52 Comms check, Pod 5 & 6 smart alarm logged out between last comms check no calls hanging after…', '06:52 Comms check, Pod 5 & 6 smart alarm logged out between last comms check no calls hanging after shut down of check ', 'Issue', 'Leroy', '2026-04-10', 'it-issues-2026:Jan to May 26:49', '2026-04-10 12:00:00', '2026-04-10 12:00:00'),
    ('17:16 Comms check, Pod 3 & 8 smart alarm logged out between last comms check no calls hanging after…', '17:16 Comms check, Pod 3 & 8 smart alarm logged out between last comms check no calls hanging after shut down of check ', 'Issue', 'Leroy', '2026-04-10', 'it-issues-2026:Jan to May 26:50', '2026-04-10 12:00:00', '2026-04-10 12:00:00'),
    ('2251 comms check, smart alarm on pod needed logging in ???what pod Nat', '2251 comms check, smart alarm on pod needed logging in  ???what pod Nat', 'Issue', 'Nat', '2026-04-10', 'it-issues-2026:Jan to May 26:51', '2026-04-10 12:00:00', '2026-04-10 12:00:00'),
    ('06:12 Comms Check Hanging Call Pod 8', '06:12 Comms Check Hanging Call Pod 8', 'Issue', 'Shandy', '2026-04-11', 'it-issues-2026:Jan to May 26:52', '2026-04-11 12:00:00', '2026-04-11 12:00:00'),
    ('14:17 Comms Check Hanging Call Pod 10', ' 14:17 Comms Check Hanging Call Pod 10', 'Issue', 'Shandy', '2026-04-11', 'it-issues-2026:Jan to May 26:53', '2026-04-11 12:00:00', '2026-04-11 12:00:00'),
    ('07:50 Comms Check Hanging Call Pod 5&6', ' 07:50 Comms Check Hanging Call Pod 5&6', 'Issue', 'Shandy', '2026-04-12', 'it-issues-2026:Jan to May 26:54', '2026-04-12 12:00:00', '2026-04-12 12:00:00'),
    ('21:23 Comms Check Pod 5 delayed single click. Joined call after double click.', '21:23 Comms Check Pod 5 delayed single click. Joined call after double click.', 'Issue', 'Samuel', '2026-04-12', 'it-issues-2026:Jan to May 26:55', '2026-04-12 12:00:00', '2026-04-12 12:00:00'),
    ('08:52 Comms Check call answerd on pod 9 but carried on ringing on all over pods', '08:52 Comms Check call answerd on pod 9 but carried on ringing on all over pods', 'Issue', 'James', '2026-04-13', 'it-issues-2026:Jan to May 26:56', '2026-04-13 12:00:00', '2026-04-13 12:00:00'),
    ('18:15 Comms Check, Comms Check call answerd on pod 9 but carried on ringing on all other pods', '18:15 Comms Check, Comms Check call answerd on pod 9 but carried on ringing on all other pods', 'Issue', 'Shandy', '2026-04-14', 'it-issues-2026:Jan to May 26:57', '2026-04-14 12:00:00', '2026-04-14 12:00:00'),
    ('18:17 Comms check, hanging calls Pod 6,7 & 10', '18:17 Comms check, hanging calls Pod 6,7 & 10', 'Issue', 'Shandy', '2026-04-14', 'it-issues-2026:Jan to May 26:58', '2026-04-14 12:00:00', '2026-04-14 12:00:00'),
    ('12:12 Comms check, Pod 10 smart alarm logged out', '12:12 Comms check, Pod 10 smart alarm logged out', 'Issue', 'James', '2026-04-15', 'it-issues-2026:Jan to May 26:59', '2026-04-15 12:00:00', '2026-04-15 12:00:00'),
    ('10:37 Comms check Pod 5 and 6 smart alarms logged out', '10:37 Comms check Pod 5 and 6 smart alarms logged out ', 'Issue', 'James', '2026-04-17', 'it-issues-2026:Jan to May 26:60', '2026-04-17 12:00:00', '2026-04-17 12:00:00'),
    ('10:47 Comms Check Hanging Call Pod 7', '10:47 Comms Check Hanging Call Pod 7', 'Issue', 'Leroy', '2026-04-18', 'it-issues-2026:Jan to May 26:61', '2026-04-18 12:00:00', '2026-04-18 12:00:00'),
    ('12:48 Comms Check Hanging Call Pod 7', '12:48 Comms Check Hanging Call Pod 7', 'Issue', 'Leroy', '2026-04-18', 'it-issues-2026:Jan to May 26:62', '2026-04-18 12:00:00', '2026-04-18 12:00:00')
ON DUPLICATE KEY UPDATE id = id;

INSERT INTO hub_it_faults
    (title, description, category, source_reporter_name, source_reported_on,
     legacy_source_key, created_at, updated_at)
VALUES
    ('15:40 comms check hanging call pod 3,4,5,6,7', '15:40 comms check hanging call pod 3,4,5,6,7', 'Issue', 'Mick', '2026-04-19', 'it-issues-2026:Jan to May 26:63', '2026-04-19 12:00:00', '2026-04-19 12:00:00'),
    ('14:32 Comms check one pod 3 would answer the call. pods 4,5,6,7,8 all haning', '14:32 Comms check one pod 3 would answer the call. pods 4,5,6,7,8 all haning ', 'Issue', 'Mick', '2026-04-20', 'it-issues-2026:Jan to May 26:64', '2026-04-20 12:00:00', '2026-04-20 12:00:00'),
    ('11:58 Phantom phone call did not ring just come up on screen joined call no sound then call ended', '11:58 Phantom phone call did not ring just come up on screen joined call no sound then call ended', 'Issue', 'James', '2026-04-21', 'it-issues-2026:Jan to May 26:65', '2026-04-21 12:00:00', '2026-04-21 12:00:00'),
    ('20.00 comms check hanging call pod 5,7,8,10', '20.00 comms check hanging call pod 5,7,8,10', 'Issue', 'Mick', '2026-04-22', 'it-issues-2026:Jan to May 26:66', '2026-04-22 12:00:00', '2026-04-22 12:00:00'),
    ('12:56 Pod 10 Smart alarm logged out during scenario call', '12:56 Pod 10 Smart alarm logged out during scenario call', 'Issue', 'James', '2026-04-22', 'it-issues-2026:Jan to May 26:67', '2026-04-22 12:00:00', '2026-04-22 12:00:00'),
    ('13:08 Pods 4,6 and 7 logged out of Smart alarm during comms check', '13:08 Pods 4,6 and 7 logged out of Smart alarm during comms check', 'Issue', 'James', '2026-04-23', 'it-issues-2026:Jan to May 26:68', '2026-04-23 12:00:00', '2026-04-23 12:00:00'),
    ('00:57 all phones are out of credit so no more check calls', '00:57 all phones are out of credit so no more check calls', 'Issue', 'Nick', '2026-04-24', 'it-issues-2026:Jan to May 26:69', '2026-04-24 12:00:00', '2026-04-24 12:00:00'),
    ('10:32 Comms check pod 8 smart alarm logged out', '10:32 Comms check pod 8 smart alarm logged out', 'Issue', 'James', '2026-04-24', 'it-issues-2026:Jan to May 26:70', '2026-04-24 12:00:00', '2026-04-24 12:00:00'),
    ('12:50 Comms check pods 5 and 6 logged out of smart alarm and pod 9 carried on calling after had…', '12:50 Comms check pods 5 and 6 logged out of smart alarm and pod 9 carried on calling after had been answerd on another pod', 'Issue', 'James', '2026-04-24', 'it-issues-2026:Jan to May 26:71', '2026-04-24 12:00:00', '2026-04-24 12:00:00'),
    ('08:10 on comms check pods 7/8 logged out of smart alarm pods 3,4,5,6 checked next comms check', '08:10 on comms check pods 7/8 logged out of smart alarm pods 3,4,5,6 checked next comms check ', 'Issue', 'Leroy', '2026-04-25', 'it-issues-2026:Jan to May 26:72', '2026-04-25 12:00:00', '2026-04-25 12:00:00'),
    ('06:48 Comms check pod 3 smart alarm logged out', '06:48 Comms check pod 3 smart alarm logged out', 'Issue', 'Leroy', '2026-04-26', 'it-issues-2026:Jan to May 26:73', '2026-04-26 12:00:00', '2026-04-26 12:00:00'),
    ('16:39 Pod 7 dropped off when recieving call.', '16:39 Pod 7 dropped off when recieving call.', 'Issue', 'Samuel', '2026-04-27', 'it-issues-2026:Jan to May 26:74', '2026-04-27 12:00:00', '2026-04-27 12:00:00'),
    ('09:27 Attempted to answer Pod 9 call disconnected, redialled to Pod could answer.', '09:27 Attempted to answer Pod 9 call disconnected, redialled to Pod could answer.', 'Issue', 'Shandy', '2026-04-28', 'it-issues-2026:Jan to May 26:75', '2026-04-28 12:00:00', '2026-04-28 12:00:00'),
    ('20:09/20:18 Doing a comms check as call went through all screen went off line, phone down tried…', '20:09/20:18 Doing a comms check as call went through all screen went off line, phone down tried again this time pod 9 answered but remaining pods carried on ringing answer all pod ', 'Issue', 'Leroy', '2026-04-28', 'it-issues-2026:Jan to May 26:76', '2026-04-28 12:00:00', '2026-04-28 12:00:00'),
    ('on comms check from pod 9 finised check pods 3,4,5,6,7,8,10 all had a hanging call', 'on comms check from pod 9 finised check pods 3,4,5,6,7,8,10 all had a hanging call ', 'Issue', 'Leroy', '2026-04-29', 'it-issues-2026:Jan to May 26:77', '2026-04-29 12:00:00', '2026-04-29 12:00:00'),
    ('14:01 Comms check pod 10 logged out of smart alarm', '14:01 Comms check pod 10 logged out of smart alarm ', 'Issue', 'James', '2026-04-29', 'it-issues-2026:Jan to May 26:78', '2026-04-29 12:00:00', '2026-04-29 12:00:00'),
    ('15:23 Pod 7''s Ubitrac call windows all get opened on Screen 2 when a call is recieved and will not…', '15:23 Pod 7''s Ubitrac call windows all get opened on Screen 2 when a call is recieved and will not save position.', 'Issue', 'Samuel', '2026-04-30', 'it-issues-2026:Jan to May 26:79', '2026-04-30 12:00:00', '2026-04-30 12:00:00'),
    ('22:40 Comms Check, Pod 9 answered all other Pods continued ringing. Answered each, then reset all…', '22:40 Comms Check, Pod 9 answered all other Pods continued ringing. Answered each, then reset all Pods, no issues on next Comms Check', 'Issue', 'Shandy', '2026-04-30', 'it-issues-2026:Jan to May 26:80', '2026-04-30 12:00:00', '2026-04-30 12:00:00'),
    ('03:01 Comms Check, Pod 9 answered all other Pods continued ringing. Answered each, then reset all…', '03:01 Comms Check, Pod 9 answered all other Pods continued ringing. Answered each, then reset all Pods, no issues on next Comms Check', 'Issue', 'Mick', '2026-05-01', 'it-issues-2026:Jan to May 26:84', '2026-05-01 12:00:00', '2026-05-01 12:00:00'),
    ('13:31 Comms Check, Pod 6 & 8 Hanging calls.', '13:31 Comms Check, Pod 6 & 8 Hanging calls.', 'Issue', 'Shandy', '2026-05-05', 'it-issues-2026:Jan to May 26:85', '2026-05-05 12:00:00', '2026-05-05 12:00:00'),
    ('06:06 Comms Check hanging calls Pod 3,4,5,6,7,8 & 10', '06:06 Comms Check hanging calls Pod 3,4,5,6,7,8 & 10', 'Issue', 'Shandy', '2026-05-06', 'it-issues-2026:Jan to May 26:86', '2026-05-06 12:00:00', '2026-05-06 12:00:00'),
    ('15:08 Comms check Pod 10 Smart alarm logged out', '15:08 Comms check Pod 10 Smart alarm logged out', 'Issue', 'James', '2026-05-06', 'it-issues-2026:Jan to May 26:87', '2026-05-06 12:00:00', '2026-05-06 12:00:00'),
    ('23:13 Comms Check, Pod 9 answered all other Pods continued ringing. Answered each, then reset all…', '23:13 Comms Check, Pod 9 answered all other Pods continued ringing. Answered each, then reset all Pods, no issues on next Comms Check', 'Issue', 'Mick', '2026-05-06', 'it-issues-2026:Jan to May 26:88', '2026-05-06 12:00:00', '2026-05-06 12:00:00'),
    ('03:50 Comms Check, Pod 6 & 8 Hanging calls.', '03:50 Comms Check, Pod 6 & 8 Hanging calls.', 'Issue', 'Mick', '2026-05-06', 'it-issues-2026:Jan to May 26:89', '2026-05-06 12:00:00', '2026-05-06 12:00:00'),
    ('22:27 Comms Check, Pod 8 Hanging call', '22:27 Comms Check, Pod 8 Hanging call', 'Issue', 'Mick', '2026-05-07', 'it-issues-2026:Jan to May 26:90', '2026-05-07 12:00:00', '2026-05-07 12:00:00'),
    ('02:12:00 Comms Check, Pod 9 did not answer the incoming call. all other pods worked. Re-completed…', '02:12:00 Comms Check, Pod 9 did not answer the incoming call. all other pods worked. Re-completed coms check all pods working ', 'Issue', 'Mick', '2026-05-08', 'it-issues-2026:Jan to May 26:91', '2026-05-08 12:00:00', '2026-05-08 12:00:00'),
    ('06:24 on comms check Pod 4 hanging call', '06:24 on comms check Pod 4 hanging call ', 'Issue', 'Leroy', '2026-05-11', 'it-issues-2026:Jan to May 26:92', '2026-05-11 12:00:00', '2026-05-11 12:00:00'),
    ('08 :30 Comms check Pod 3 Smart alarm logged out', '08 :30  Comms check Pod 3 Smart alarm logged out', 'Issue', 'Leroy', '2026-05-11', 'it-issues-2026:Jan to May 26:93', '2026-05-11 12:00:00', '2026-05-11 12:00:00'),
    ('13:00 Comms Check, Pods 8 & 9 hanging after call.', '13:00 Comms Check, Pods 8 & 9 hanging after call.', 'Issue', 'Samuel', '2026-05-11', 'it-issues-2026:Jan to May 26:94', '2026-05-11 12:00:00', '2026-05-11 12:00:00'),
    ('07:23 Comms Check Pods 5, 6 & 7 Hanging Call', '07:23 Comms Check Pods 5, 6 & 7 Hanging Call', 'Issue', 'Shandy', '2026-05-13', 'it-issues-2026:Jan to May 26:95', '2026-05-13 12:00:00', '2026-05-13 12:00:00'),
    ('10:15 Comms check, called failed to connect twice, on third attempt all pods had to be answered to…', '10:15 Comms check, called failed to connect twice, on third attempt all pods had to be answered to stop ringing', 'Issue', 'Shandy', '2026-05-14', 'it-issues-2026:Jan to May 26:96', '2026-05-14 12:00:00', '2026-05-14 12:00:00'),
    ('15:35 Comms Check Pod 10 Smart Alarm logged out', '15:35 Comms Check Pod 10 Smart Alarm logged out', 'Issue', 'Shandy', '2026-05-14', 'it-issues-2026:Jan to May 26:97', '2026-05-14 12:00:00', '2026-05-14 12:00:00'),
    ('1:34 think we opened a virus from google alerts pod 10', '1:34 think we opened a virus from google alerts pod 10 ', 'Issue', 'Leroy', '2026-05-15', 'it-issues-2026:Jan to May 26:98', '2026-05-15 12:00:00', '2026-05-15 12:00:00'),
    ('07:07 Comms Check Hanging calls Pods 3,4,5 & 6', '07:07 Comms Check Hanging calls Pods 3,4,5 & 6', 'Issue', 'Shandy', '2026-05-15', 'it-issues-2026:Jan to May 26:99', '2026-05-15 12:00:00', '2026-05-15 12:00:00'),
    ('11:29 Pod 7 often randomly focuses on the touch screen TV unprompted by any user input. This causes…', '11:29 Pod 7 often randomly focuses on the touch screen TV unprompted by any user input. This causes interuption in work flow and random, unwanted actions and behaviour on the touchscreen TV.', 'Issue', 'Samuel', '2026-05-15', 'it-issues-2026:Jan to May 26:100', '2026-05-15 12:00:00', '2026-05-15 12:00:00'),
    ('20:00hrs coms check, system disconnected at the point of answering the test call, had to close and…', '20:00hrs coms check, system disconnected at the point of answering the test call, had to close and reopen all pods call system screens. ', 'Issue', 'Stew', '2026-05-18', 'it-issues-2026:Jan to May 26:101', '2026-05-18 12:00:00', '2026-05-18 12:00:00'),
    ('22:00hrs coms check, system disconnected at the point of answering the test call, had to close and…', '22:00hrs coms check, system disconnected at the point of answering the test call, had to close and reopen all pods call system screens. ', 'Issue', 'Stew', '2026-05-18', 'it-issues-2026:Jan to May 26:102', '2026-05-18 12:00:00', '2026-05-18 12:00:00'),
    ('03:05 Comms Check, system disconnected at point of answering, had to close and reopen all pods…', '03:05 Comms Check, system disconnected at point of answering, had to close and reopen all pods standy screens', 'Issue', 'Shandy', '2026-05-21', 'it-issues-2026:Jan to May 26:103', '2026-05-21 12:00:00', '2026-05-21 12:00:00'),
    ('15:05 Comms check, system disconnected at point of answering, closed down all pods and reopend them.', '15:05 Comms check, system disconnected at point of answering, closed down all pods and reopend them.', 'Issue', 'James', '2026-05-21', 'it-issues-2026:Jan to May 26:104', '2026-05-21 12:00:00', '2026-05-21 12:00:00'),
    ('11.39 Comms check, system disconnected at point of answering, closed down all pods and reopend them.', '11.39 Comms check, system disconnected at point of answering, closed down all pods and reopend them.', 'Issue', 'Shandy', '2026-05-22', 'it-issues-2026:Jan to May 26:105', '2026-05-22 12:00:00', '2026-05-22 12:00:00'),
    ('at 14:51hrs Coms Check All except 9 and 10 pods smart alarm screens where logged out', 'at 14:51hrs Coms Check All except 9 and 10 pods  smart alarm screens where logged out', 'Issue', 'Stew', '2026-05-23', 'it-issues-2026:Jan to May 26:106', '2026-05-23 12:00:00', '2026-05-23 12:00:00'),
    ('20:36 Comms Check Hanging calls Pods 5&6', '20:36 Comms Check Hanging calls Pods 5&6', 'Issue', 'Shandy', '2026-05-23', 'it-issues-2026:Jan to May 26:107', '2026-05-23 12:00:00', '2026-05-23 12:00:00'),
    ('(night shift) During coms checks the system was constantly disconnecting when answering test calls.', '(night shift) During coms checks the system was constantly disconnecting when answering test calls.', 'Issue', 'Stew', '2026-05-27', 'it-issues-2026:Jan to May 26:108', '2026-05-27 12:00:00', '2026-05-27 12:00:00'),
    ('07:11 Comms Check Hanging Call Pod 6', '07:11 Comms Check Hanging Call Pod 6', 'Issue', 'Shandy', '2026-05-29', 'it-issues-2026:Jan to May 26:109', '2026-05-29 12:00:00', '2026-05-29 12:00:00'),
    ('12:10 Comms Check Smart Alarm logged out. All other Pods Ok', '12:10 Comms Check Smart Alarm logged out. All other Pods Ok', 'Issue', 'Shandy', '2026-05-30', 'it-issues-2026:Jan to May 26:110', '2026-05-30 12:00:00', '2026-05-30 12:00:00'),
    ('12:12 Comms Check System disconnected at point of answering, closed all pods down and reopened.', '12:12 Comms Check System disconnected at point of answering, closed all pods down and reopened.', 'Issue', 'Shandy', '2026-05-30', 'it-issues-2026:Jan to May 26:111', '2026-05-30 12:00:00', '2026-05-30 12:00:00'),
    ('01:38 Comms Check Smart Alarm Logged Out on pods 4,5,6,7,8,', '01:38 Comms Check Smart Alarm Logged Out on pods 4,5,6,7,8,', 'Issue', 'Leroy', '2026-05-31', 'it-issues-2026:Jan to May 26:112', '2026-05-31 12:00:00', '2026-05-31 12:00:00'),
    ('10:30 All Pods are not displaying their individual maps when call is answered. Blank black screen.', '10:30 All Pods are not displaying their individual maps when call is answered. Blank black screen.', 'Issue', 'Samuel', '2026-06-16', 'it-issues-2026:Jan to May 26:113', '2026-06-16 12:00:00', '2026-06-16 12:00:00'),
    ('09:07 Pod 4 Smart alarm logged out', '09:07 Pod 4 Smart alarm logged out', 'Issue', 'James', '2026-06-29', 'it-issues-2026:Jan to May 26:114', '2026-06-29 12:00:00', '2026-06-29 12:00:00'),
    ('11.59 call from Boston Collage Sam Newsom Campus - rang but did not respond when answered, Smart…', '11.59 call from Boston Collage Sam Newsom Campus - rang but did not respond when answered, Smart alarm did not load on any pod - schematics loaded ok - Boston Collage then dropped off', 'Issue', 'Nick', '2026-06-01', 'it-issues-2026:June 26:11', '2026-06-01 12:00:00', '2026-06-01 12:00:00')
ON DUPLICATE KEY UPDATE id = id;

INSERT INTO hub_it_faults
    (title, description, category, source_reporter_name, source_reported_on,
     legacy_source_key, created_at, updated_at)
VALUES
    ('16:53 Comms check: Hanging ring after answering from Pod 9. Cleared and refreshed all Pods before…', '16:53 Comms check: Hanging ring after answering from Pod 9. Cleared and refreshed all Pods before ringing again and no hanging ring was experienced afterwards.', 'Issue', 'Samuel', '2026-06-02', 'it-issues-2026:June 26:12', '2026-06-02 12:00:00', '2026-06-02 12:00:00'),
    ('22.20 allpods wont connect, tried resetting them when started again connects to the internet but…', '22.20 allpods wont connect, tried resetting them when started again connects to the internet but will not connect for calls, Tony and Leroy messaged, tony responded that he messaged Mark and to keep trying every 20 mins to see if the system goes up. - 23.20 systems back up and running no issues', 'Issue', 'Nick', '2026-06-02', 'it-issues-2026:June 26:13', '2026-06-02 12:00:00', '2026-06-02 12:00:00'),
    ('15:06 Comms check: Hanging ring after answering from Pod 10. Cleared and refreshed all Pods before…', '15:06 Comms check: Hanging ring after answering from Pod 10. Cleared and refreshed all Pods before ringing again and no hanging ring was experienced afterwards.', 'Issue', 'James', '2026-06-03', 'it-issues-2026:June 26:14', '2026-06-03 12:00:00', '2026-06-03 12:00:00'),
    ('06:38 Comms Check Smart Alarm Logged Out on pods 9', '06:38 Comms Check Smart Alarm Logged Out on pods 9', 'Issue', 'Leroy', '2026-06-04', 'it-issues-2026:June 26:15', '2026-06-04 12:00:00', '2026-06-04 12:00:00'),
    ('05:05 exclusion zone ,create when you press the blue button ,circle polygon etc normally your icon…', '05:05 exclusion zone ,create when you press the blue button ,circle polygon etc normally your icon changes to a cross hair its not changing so cant put on an exclusion zone , tried on off ,pc restart ,', 'Issue', 'Leroy', '2026-06-05', 'it-issues-2026:June 26:16', '2026-06-05 12:00:00', '2026-06-05 12:00:00'),
    ('07:24 Comms check, called failed to connect twice, on third attempt all pods had to be answered to…', '07:24 Comms check, called failed to connect twice, on third attempt all pods had to be answered to stop ringing then on cancelling call all pods hanging call ', 'Issue', 'Leroy', '2026-06-05', 'it-issues-2026:June 26:17', '2026-06-05 12:00:00', '2026-06-05 12:00:00'),
    ('2200 comms check all pods were ringing and we couldnt asnswer any of them. Had to force close all…', '2200 comms check all pods were ringing and we couldnt asnswer any of them. Had to force close all computers. When they all came back on and were reset the demo college number was just ringing out. Informed Tony who got Mark on the job, was fixed for the next comms check. ', 'Issue', 'Nat', '2026-06-05', 'it-issues-2026:June 26:18', '2026-06-05 12:00:00', '2026-06-05 12:00:00'),
    ('12:52 Pod 4 Smarrt Alarm Logged Out, Pods 3, 4 & 6 Hanging call', '12:52 Pod 4 Smarrt Alarm Logged Out, Pods 3, 4 & 6 Hanging call', 'Issue', 'Shandy', '2026-06-06', 'it-issues-2026:June 26:19', '2026-06-06 12:00:00', '2026-06-06 12:00:00'),
    ('14:18 Pod 9 Smart Alarm Logged Out, Pods 4 & 6 Hanging call', '14:18 Pod 9 Smart Alarm Logged Out, Pods 4 & 6 Hanging call', 'Issue', 'Shandy', '2026-06-06', 'it-issues-2026:June 26:20', '2026-06-06 12:00:00', '2026-06-06 12:00:00'),
    ('06:47 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', '06:47 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', 'Issue', 'Stew', '2026-06-08', 'it-issues-2026:June 26:21', '2026-06-08 12:00:00', '2026-06-08 12:00:00'),
    ('08.00 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', '08.00 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', 'Issue', 'Stew', '2026-06-08', 'it-issues-2026:June 26:22', '2026-06-08 12:00:00', '2026-06-08 12:00:00'),
    ('05:52 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', '05:52 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', 'Issue', 'Shandy', '2026-06-14', 'it-issues-2026:June 26:23', '2026-06-14 12:00:00', '2026-06-14 12:00:00'),
    ('11.37 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', '11.37 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', 'Issue', 'Shandy', '2026-06-14', 'it-issues-2026:June 26:24', '2026-06-14 12:00:00', '2026-06-14 12:00:00'),
    ('10:15 Pods 4,5 & 6 Smart Alarms logged out', '10:15 Pods 4,5 & 6 Smart Alarms logged out', 'Issue', 'Shandy', '2026-06-15', 'it-issues-2026:June 26:25', '2026-06-15 12:00:00', '2026-06-15 12:00:00'),
    ('12:45 Pod 7 Smart Alarm logged out', '12:45 Pod 7 Smart Alarm logged out', 'Issue', 'Samuel', '2026-06-15', 'it-issues-2026:June 26:26', '2026-06-15 12:00:00', '2026-06-15 12:00:00'),
    ('16:04 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', '16:04 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', 'Issue', 'Shandy', '2026-06-23', 'it-issues-2026:June 26:27', '2026-06-23 12:00:00', '2026-06-23 12:00:00'),
    ('19:51 Comms Check Pod 9 Smart Alarm logged out', '19:51 Comms Check Pod 9 Smart Alarm logged out', 'Issue', 'Shandy', '2026-06-24', 'it-issues-2026:June 26:28', '2026-06-24 12:00:00', '2026-06-24 12:00:00'),
    ('00:30 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', '00:30 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', 'Issue', 'Shandy', '2026-06-25', 'it-issues-2026:June 26:29', '2026-06-25 12:00:00', '2026-06-25 12:00:00'),
    ('01:50 Comms Check, Pods 7 & 6 Hanging call', '01:50 Comms Check, Pods 7 & 6 Hanging call', 'Issue', 'Shandy', '2026-06-25', 'it-issues-2026:June 26:30', '2026-06-25 12:00:00', '2026-06-25 12:00:00'),
    ('04:27 Comms Check, Pods 3, 5, 6 & 8 Hanging call', '04:27 Comms Check, Pods 3, 5, 6 & 8 Hanging call', 'Issue', 'Shandy', '2026-06-25', 'it-issues-2026:June 26:31', '2026-06-25 12:00:00', '2026-06-25 12:00:00'),
    ('19:02 Comms Check, Pods 3, 4, 5, 6, 7, 8 & 10 Hanging call', '19:02 Comms Check, Pods 3, 4, 5, 6, 7, 8 & 10 Hanging call', 'Issue', 'Shandy', '2026-06-25', 'it-issues-2026:June 26:32', '2026-06-25 12:00:00', '2026-06-25 12:00:00'),
    ('20:19 Comms Check, Pods 4 & 6, Hanging call', '20:19 Comms Check, Pods 4 & 6, Hanging call', 'Issue', 'Shandy', '2026-06-25', 'it-issues-2026:June 26:33', '2026-06-25 12:00:00', '2026-06-25 12:00:00'),
    ('22:54 Comms Check, Pod 8 Hanging call', '22:54 Comms Check, Pod 8 Hanging call', 'Issue', 'Shandy', '2026-06-25', 'it-issues-2026:June 26:34', '2026-06-25 12:00:00', '2026-06-25 12:00:00'),
    ('07:24 Comms Check, Pod 3 Hanging call', '07:24 Comms Check, Pod 3 Hanging call', 'Issue', 'Shandy', '2026-06-30', 'it-issues-2026:June 26:35', '2026-06-30 12:00:00', '2026-06-30 12:00:00'),
    ('18:39 after comms check Pods 3,4,6 Hanging call force close to close', '18:39 after comms check Pods 3,4,6 Hanging call force close to close ', 'Issue', 'Leroy', '2026-06-30', 'it-issues-2026:June 26:36', '2026-06-30 12:00:00', '2026-06-30 12:00:00'),
    ('20:46,Comms check Pods 3,7,6 & 8 Hanging calls', '20:46,Comms check Pods 3,7,6 & 8 Hanging calls', 'Issue', 'Shandy', '2026-07-01', 'it-issues-2026:JULY 26:11', '2026-07-01 12:00:00', '2026-07-01 12:00:00'),
    ('23:04,Comms check Pods 3,7,6 & 8 Hanging calls', '23:04,Comms check Pods 3,7,6 & 8 Hanging calls', 'Issue', 'Shandy', '2026-07-01', 'it-issues-2026:JULY 26:12', '2026-07-01 12:00:00', '2026-07-01 12:00:00'),
    ('13:00 During the Day shift the system failed not allowing incoming calls as well as being unable to…', '13:00 During the Day shift  the system failed not allowing incoming calls as well as being unable to disconnect. we opened and closed the system and still not working. Tony informed. ', 'Issue', 'Stew', '2026-07-02', 'it-issues-2026:JULY 26:13', '2026-07-02 12:00:00', '2026-07-02 12:00:00'),
    ('17:37 Tony rang in on Demo College, now working, still issues with SLT calling, Tony will pass to…', '17:37 Tony rang in on Demo College, now working, still issues with SLT calling, Tony will pass to Luke to sort (JS)', 'Issue', 'Shandy', '2026-07-02', 'it-issues-2026:JULY 26:14', '2026-07-02 12:00:00', '2026-07-02 12:00:00'),
    ('20:51,Comms check Pods 3,4,6,8 & 10 Hanging calls', '20:51,Comms check Pods 3,4,6,8 & 10 Hanging calls', 'Issue', 'Shandy', '2026-07-03', 'it-issues-2026:JULY 26:15', '2026-07-03 12:00:00', '2026-07-03 12:00:00'),
    ('00:18 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', '00:18 Comms Check System disconnected at the point of answering, closed all pods down and reopened.', 'Issue', 'Shandy', '2026-07-04', 'it-issues-2026:JULY 26:16', '2026-07-04 12:00:00', '2026-07-04 12:00:00'),
    ('08:15 Comms check Pods 3,4 & 7 Hanging calls', '08:15 Comms check Pods 3,4 & 7 Hanging calls', 'Issue', 'Shandy', '2026-07-08', 'it-issues-2026:JULY 26:17', '2026-07-08 12:00:00', '2026-07-08 12:00:00'),
    ('16:10 Messaging during incident froze and would not show most recent messages. (JM)', '16:10 Messaging during incident froze and would not show most recent messages. (JM)', 'Issue', 'James', '2026-07-15', 'it-issues-2026:JULY 26:18', '2026-07-15 12:00:00', '2026-07-15 12:00:00'),
    ('17:40 Pods 9, Smart Alarms Logged Out', '17:40 Pods 9, Smart Alarms Logged Out', 'Issue', 'Leroy', '2026-07-16', 'it-issues-2026:JULY 26:19', '2026-07-16 12:00:00', '2026-07-16 12:00:00'),
    ('19:47 Pod 3,6 Smart Alarms Logged Out', '19:47 Pod 3,6 Smart Alarms Logged Out ', 'Issue', 'Leroy', '2026-07-16', 'it-issues-2026:JULY 26:20', '2026-07-16 12:00:00', '2026-07-16 12:00:00'),
    ('13:20 Pod 3,5 & 6 Smart Alarms logged out', '13:20 Pod 3,5 & 6 Smart Alarms logged out', 'Issue', 'Shandy', '2026-07-17', 'it-issues-2026:JULY 26:21', '2026-07-17 12:00:00', '2026-07-17 12:00:00'),
    ('09.43 call dropped before answering - 07713070595 - TF - cleared all pods (NB)', '09.43 call dropped before answering - 07713070595 - TF - cleared all pods (NB)', 'Issue', 'Nick', '2026-07-18', 'it-issues-2026:JULY 26:22', '2026-07-18 12:00:00', '2026-07-18 12:00:00'),
    ('19:17 Comms check Pods 4,6 & 8 Hanging calls', '19:17 Comms check Pods 4,6 & 8 Hanging calls', 'Issue', 'Shandy', '2026-07-18', 'it-issues-2026:JULY 26:23', '2026-07-18 12:00:00', '2026-07-18 12:00:00'),
    ('06:36 cannot do com check due to server error tried on all phones plus my own, will try ever 15…', '06:36 cannot do com check due to server error tried on all phones plus my own, will try ever 15 mins will inform tony when he come in.', 'Issue', 'Jeff', '2026-07-20', 'it-issues-2026:JULY 26:24', '2026-07-20 12:00:00', '2026-07-20 12:00:00'),
    ('02:05 pod 8 dropped smart alarm, reinstalled', '02:05 pod 8 dropped smart alarm, reinstalled', 'Issue', 'Jeff', '2026-07-22', 'it-issues-2026:JULY 26:25', '2026-07-22 12:00:00', '2026-07-22 12:00:00'),
    ('05:30 on comms check pods 10,7,6,5 Smart Alarms log out', '05:30 on comms check pods 10,7,6,5 Smart Alarms log out ', 'Issue', 'Leroy', '2026-07-23', 'it-issues-2026:JULY 26:26', '2026-07-23 12:00:00', '2026-07-23 12:00:00'),
    ('13:52,Comms check Pods 3,7,10 Hanging calls', '13:52,Comms check Pods 3,7,10 Hanging calls', 'Issue', 'Samuel', '2026-07-23', 'it-issues-2026:JULY 26:27', '2026-07-23 12:00:00', '2026-07-23 12:00:00'),
    ('08:03 Call dropped mid call.', '08:03 Call dropped mid call.', 'Issue', 'Shandy', '2026-07-24', 'it-issues-2026:JULY 26:28', '2026-07-24 12:00:00', '2026-07-24 12:00:00'),
    ('08:04 Comms check answered on pod 7, all other pods still ringing out, all ERC logged out and…', '08:04 Comms check answered on pod 7, all other pods still ringing out, all ERC logged out and restarted', 'Issue', 'Shandy', '2026-07-24', 'it-issues-2026:JULY 26:29', '2026-07-24 12:00:00', '2026-07-24 12:00:00'),
    ('14:16, inbound call from 01244 257773, showed up as Chesterfield Road College, West Notts - Was a…', '14:16, inbound call from 01244 257773, showed up as Chesterfield Road College, West Notts -  Was a salesman from ICE ', 'Issue', 'Shandy', '2026-07-24', 'it-issues-2026:JULY 26:30', '2026-07-24 12:00:00', '2026-07-24 12:00:00'),
    ('14:16 Same call as above, attempted to answer on Pod 9, would not take call reverted back to…', '14:16 Same call as above, attempted to answer on Pod 9, would not take call reverted back to Standby Screen, answered by Pod 10', 'Issue', 'Shandy', '2026-07-24', 'it-issues-2026:JULY 26:31', '2026-07-24 12:00:00', '2026-07-24 12:00:00'),
    ('14:02 Comms check Pods 3,& 8 Hanging calls', '14:02 Comms check Pods 3,& 8 Hanging calls', 'Issue', 'Shandy', '2026-07-24', 'it-issues-2026:JULY 26:32', '2026-07-24 12:00:00', '2026-07-24 12:00:00'),
    ('21:49 on comms check smart alarm would not load tried other pc''s same issue', '21:49 on comms check smart alarm would not load tried other pc''s same issue ', 'Issue', 'Leroy', '2026-07-25', 'it-issues-2026:JULY 26:33', '2026-07-25 12:00:00', '2026-07-25 12:00:00'),
    ('22:01 on comms check smart alarm still not working pod 4,8 hanging calls', '22:01 on comms check smart alarm still not working pod 4,8 hanging calls ', 'Issue', 'Leroy', '2026-07-25', 'it-issues-2026:JULY 26:34', '2026-07-25 12:00:00', '2026-07-25 12:00:00'),
    ('23:17 on comms check smart alarm still not working pod 5,7,8,10 hanging calls', '23:17 on comms check smart alarm still not working pod 5,7,8,10 hanging calls ', 'Issue', 'Leroy', '2026-07-25', 'it-issues-2026:JULY 26:35', '2026-07-25 12:00:00', '2026-07-25 12:00:00')
ON DUPLICATE KEY UPDATE id = id;

INSERT INTO hub_it_faults
    (title, description, category, source_reporter_name, source_reported_on,
     legacy_source_key, created_at, updated_at)
VALUES
    ('17:29 Call dropped on ringing', '17:29 Call dropped on ringing', 'Issue', 'Shandy', '2026-07-26', 'it-issues-2026:JULY 26:36', '2026-07-26 12:00:00', '2026-07-26 12:00:00'),
    ('17:29 Comms check answered on pod 9, all other pods still ringing out, all ERC logged out and…', '17:29 Comms check answered on pod 9, all other pods still ringing out, all ERC logged out and restarted', 'Issue', 'Shandy', '2026-07-26', 'it-issues-2026:JULY 26:37', '2026-07-26 12:00:00', '2026-07-26 12:00:00'),
    ('03:48 Comms check Pods 4, 5, 6, 8 & 10 Hanging calls', '03:48 Comms check Pods 4, 5, 6, 8 & 10 Hanging calls', 'Issue', 'Shandy', '2026-07-27', 'it-issues-2026:JULY 26:38', '2026-07-27 12:00:00', '2026-07-27 12:00:00'),
    ('19:55 Comms check Pods 4,& 8 Hanging calls', '19:55 Comms check Pods 4,& 8 Hanging calls', 'Issue', 'Shandy', '2026-07-27', 'it-issues-2026:JULY 26:39', '2026-07-27 12:00:00', '2026-07-27 12:00:00'),
    ('22:28 Comms check Pods 3,4,5,6,7,8 & 10 Hanging calls', '22:28 Comms check Pods 3,4,5,6,7,8 & 10 Hanging calls', 'Issue', 'Shandy', '2026-07-27', 'it-issues-2026:JULY 26:40', '2026-07-27 12:00:00', '2026-07-27 12:00:00'),
    ('23:44 Comms check Pods 3 & 4 Hanging calls', '23:44 Comms check Pods 3 & 4 Hanging calls', 'Issue', 'Shandy', '2026-07-27', 'it-issues-2026:JULY 26:41', '2026-07-27 12:00:00', '2026-07-27 12:00:00'),
    ('01;05 Comms check, call dropped whilst ringing', '01;05 Comms check, call dropped whilst ringing', 'Issue', 'Shandy', '2026-07-28', 'it-issues-2026:JULY 26:42', '2026-07-28 12:00:00', '2026-07-28 12:00:00'),
    ('20:41 Comms Check', ' 20:41 Comms Check ', 'Issue', 'Samuel', '2026-07-28', 'it-issues-2026:JULY 26:43', '2026-07-28 12:00:00', '2026-07-28 12:00:00'),
    ('20:42 Comms check Pods 3,4,5,6,7,8 & 10 Hanging calls', '20:42 Comms check Pods 3,4,5,6,7,8 & 10 Hanging calls', 'Issue', 'Mick', '2026-07-28', 'it-issues-2026:JULY 26:44', '2026-07-28 12:00:00', '2026-07-28 12:00:00'),
    ('16:45 - Pod 10: After Windows Update (Restart), Ubitrac Comunication Display Screen would not…', '16:45 - Pod 10: After Windows Update (Restart), Ubitrac Comunication Display Screen would not Connect or recognise Microphone. Later solved manually in Settings.', 'Issue', 'Samuel', '2026-07-29', 'it-issues-2026:JULY 26:45', '2026-07-29 12:00:00', '2026-07-29 12:00:00'),
    ('13:50 - Pod 10: Hardware issues with USB port. Constant USB connect noises and eventual crash of…', '13:50 - Pod 10: Hardware issues with USB port. Constant USB connect noises and eventual crash of machine. Could inidicate faulty USB port or overload.', 'Issue', 'Samuel', '2026-07-30', 'it-issues-2026:JULY 26:46', '2026-07-30 12:00:00', '2026-07-30 12:00:00'),
    ('10:28 Comms check Pods 3,4,5,6,7,8 & 10 Hanging calls', '10:28 Comms check Pods 3,4,5,6,7,8 & 10 Hanging calls', 'Issue', 'Mick', '2026-07-01', 'it-issues-2026:JULY 26:47', '2026-07-01 12:00:00', '2026-07-01 12:00:00'),
    ('done last comms check went around clearing the logs system wont relog on showing as offline', 'done last comms check went around clearing the logs system wont relog on  showing as offline ', 'Issue', 'Leroy', '2026-08-03', 'it-issues-2026:Aug 2026:11', '2026-08-03 12:00:00', '2026-08-03 12:00:00'),
    ('01:15 Call dropped before answereing, all ERC screens logged off and re opened.', '01:15 Call dropped before answereing, all ERC screens logged off and re opened.', 'Issue', 'Shandy', '2026-08-04', 'it-issues-2026:Aug 2026:12', '2026-08-04 12:00:00', '2026-08-04 12:00:00'),
    ('01:18 Call dropped before answereing, all ERC screens logged off and re opened.', '01:18 Call dropped before answereing, all ERC screens logged off and re opened.', 'Issue', 'Shandy', '2026-08-04', 'it-issues-2026:Aug 2026:13', '2026-08-04 12:00:00', '2026-08-04 12:00:00'),
    ('00:16 Comms Check, hanging call Pod 10', '00:16 Comms Check, hanging call Pod 10', 'Issue', 'Shandy', '2026-08-05', 'it-issues-2026:Aug 2026:14', '2026-08-05 12:00:00', '2026-08-05 12:00:00'),
    ('13:44 Call dropped before answereing, all ERC screens logged off and re opened.', '13:44 Call dropped before answereing, all ERC screens logged off and re opened.', 'Issue', 'Samuel', '2026-08-06', 'it-issues-2026:Aug 2026:15', '2026-08-06 12:00:00', '2026-08-06 12:00:00'),
    ('20:55 Comms Check System disconnected at the point of answering, had to closed all pods down and…', '20:55 Comms Check System disconnected at the point of answering, had to closed all pods down and reopened. as they where all ringing ', 'Issue', 'Marlon', '2026-08-09', 'it-issues-2026:Aug 2026:16', '2026-08-09 12:00:00', '2026-08-09 12:00:00'),
    ('08:45 Test call for Teams numbers check resulted in Red Call Screens with no Pod able to answer…', '08:45 Test call for Teams numbers check resulted in Red Call Screens with no Pod able to answer. Had to sign off and back into windows to reset Pods. After reconnecting UbiTrac Pods are unable to disconnect. Unable able to call-in using phones, just hangs on dialing. Possible Server Issue.', 'Issue', 'Samuel', '2026-08-12', 'it-issues-2026:Aug 2026:17', '2026-08-12 12:00:00', '2026-08-12 12:00:00'),
    ('04:30 Comms Check System disconnected at the point of answering, had to closed all pods down and…', '04:30 Comms Check System disconnected at the point of answering, had to closed all pods down and reopened. as they where all ringing ', 'Issue', 'Mick', '2026-08-13', 'it-issues-2026:Aug 2026:18', '2026-08-13 12:00:00', '2026-08-13 12:00:00'),
    ('06:36 - On Comms Check Pod 3 screen layout was incorrect and had to be reset', '06:36 - On Comms Check Pod 3 screen layout was incorrect and had to be reset', 'Issue', 'Marlon', '2026-08-15', 'it-issues-2026:Aug 2026:19', '2026-08-15 12:00:00', '2026-08-15 12:00:00'),
    ('06:55 - Pod 8 left hanging', '06:55 - Pod 8 left hanging ', 'Issue', 'Mick', '2026-08-17', 'it-issues-2026:Aug 2026:20', '2026-08-17 12:00:00', '2026-08-17 12:00:00'),
    ('05:57 Comms Check, hanging call Pod 5', '05:57 Comms Check, hanging call Pod 5', 'Issue', 'Shandy', '2026-08-18', 'it-issues-2026:Aug 2026:21', '2026-08-18 12:00:00', '2026-08-18 12:00:00'),
    ('07:14 Comms Check, hanging call Pod 10', '07:14 Comms Check, hanging call Pod 10', 'Issue', 'Shandy', '2026-08-18', 'it-issues-2026:Aug 2026:22', '2026-08-18 12:00:00', '2026-08-18 12:00:00'),
    ('00:14 Comms check, Hanging call Pod 7', '00:14 Comms check, Hanging call Pod 7', 'Issue', 'Mick', '2026-08-19', 'it-issues-2026:Aug 2026:23', '2026-08-19 12:00:00', '2026-08-19 12:00:00'),
    ('03:05 Comms check Pods 3,4,6,8 & 10 Hanging calls', '03:05 Comms check Pods 3,4,6,8 & 10 Hanging calls', 'Issue', 'Mick', '2026-08-19', 'it-issues-2026:Aug 2026:24', '2026-08-19 12:00:00', '2026-08-19 12:00:00'),
    ('11.59 power surge shut down all systems but restarted everything ok', '11.59 power surge shut down all systems but restarted everything ok', 'Issue', 'Nick', '2026-08-19', 'it-issues-2026:Aug 2026:25', '2026-08-19 12:00:00', '2026-08-19 12:00:00'),
    ('16:58 pod 7 hanging call', '16:58 pod 7 hanging call', 'Issue', 'Leroy', '2026-08-23', 'it-issues-2026:Aug 2026:26', '2026-08-23 12:00:00', '2026-08-23 12:00:00'),
    ('10:43 Hanging Call on Pod 10', '10:43 Hanging Call on Pod 10', 'Issue', 'Marlon', '2026-08-24', 'it-issues-2026:Aug 2026:27', '2026-08-24 12:00:00', '2026-08-24 12:00:00'),
    ('00:27 Hanging call pod 3 & 4', '00:27 Hanging call pod 3 & 4', 'Issue', 'Jeff', '2026-08-25', 'it-issues-2026:Aug 2026:28', '2026-08-25 12:00:00', '2026-08-25 12:00:00'),
    ('07:45 Hanging call pod 9', '07:45 Hanging call pod 9', 'Issue', 'Shandy', '2026-08-25', 'it-issues-2026:Aug 2026:29', '2026-08-25 12:00:00', '2026-08-25 12:00:00'),
    ('23:37 Hanging call on all pods, no calls made', '23:37 Hanging call on all pods, no calls made', 'Issue', 'Marlon', '2026-08-25', 'it-issues-2026:Aug 2026:30', '2026-08-25 12:00:00', '2026-08-25 12:00:00'),
    ('23:42 Hanging call Pod 6', '23:42 Hanging call Pod 6', 'Issue', 'Marlon', '2026-08-25', 'it-issues-2026:Aug 2026:31', '2026-08-25 12:00:00', '2026-08-25 12:00:00'),
    ('07:24 Call dropped before answereing, all ERC screens logged off and re opened.', '07:24 Call dropped before answereing, all ERC screens logged off and re opened.', 'Issue', 'Shandy', '2026-08-26', 'it-issues-2026:Aug 2026:32', '2026-08-26 12:00:00', '2026-08-26 12:00:00'),
    ('09:00:00 Attempting to intentionally logout of the Smart Alarm system using the logout menu only…', '09:00:00 Attempting to intentionally logout of the Smart Alarm system using the logout menu only resets the selected college. It seems the only way to logout is to be kicked out.', 'Issue', 'Samuel', '2026-08-27', 'it-issues-2026:Aug 2026:33', '2026-08-27 12:00:00', '2026-08-27 12:00:00'),
    ('14:57 Comms check pod 6 was left hanging call', '14:57 Comms check pod 6 was left hanging call ', 'Issue', 'James', '2026-08-27', 'it-issues-2026:Aug 2026:34', '2026-08-27 12:00:00', '2026-08-27 12:00:00'),
    ('23:33 Hanging calls Pod 3 & 10', '23:33 Hanging calls Pod 3 & 10', 'Issue', 'Shandy', '2026-08-27', 'it-issues-2026:Aug 2026:35', '2026-08-27 12:00:00', '2026-08-27 12:00:00'),
    ('17:44 Hanging calls Pod 4', '17:44 Hanging calls Pod 4', 'Issue', 'Shandy', '2026-08-28', 'it-issues-2026:Aug 2026:36', '2026-08-28 12:00:00', '2026-08-28 12:00:00'),
    ('22:11 Hanging calls Pod 7 & 8', '22:11 Hanging calls Pod 7 & 8', 'Issue', 'Shandy', '2026-08-28', 'it-issues-2026:Aug 2026:37', '2026-08-28 12:00:00', '2026-08-28 12:00:00'),
    ('10:10 hanging call Pod 4', '10:10 hanging call Pod 4', 'Issue', 'Jeff', '2026-08-29', 'it-issues-2026:Aug 2026:38', '2026-08-29 12:00:00', '2026-08-29 12:00:00'),
    ('1633: Hanging Calls Pod 3,4,5,6', '1633: Hanging Calls Pod 3,4,5,6', 'Issue', 'Marlon', '2026-09-01', 'it-issues-2026:Sep  2026:6', '2026-09-01 12:00:00', '2026-09-01 12:00:00'),
    ('20:37 Pod 7 shut down by itself', '20:37 Pod 7 shut down by itself', 'Issue', 'Marlon', '2026-09-03', 'it-issues-2026:Sep  2026:7', '2026-09-03 12:00:00', '2026-09-03 12:00:00'),
    ('18:04 Hanging Calls Pods 4,6,7,8 &10', '18:04 Hanging Calls Pods 4,6,7,8 &10', 'Issue', 'Shandy', '2026-09-04', 'it-issues-2026:Sep  2026:8', '2026-09-04 12:00:00', '2026-09-04 12:00:00'),
    ('23:28 Hanging Calls Pod 5', '23:28 Hanging Calls Pod 5', 'Issue', 'Shandy', '2026-09-04', 'it-issues-2026:Sep  2026:9', '2026-09-04 12:00:00', '2026-09-04 12:00:00'),
    ('07.33 the phone was not fixing tried various things and switched off a couple tof time - finally…', '07.33 the phone was not fixing tried various things and switched off a couple tof time - finally got the phone to fix', 'Issue', 'Nick', '2026-09-05', 'it-issues-2026:Sep  2026:10', '2026-09-05 12:00:00', '2026-09-05 12:00:00'),
    ('04.50 power surge tv stopped working', '04.50 power surge tv stopped working ', 'Issue', 'Nick', '2026-09-08', 'it-issues-2026:Sep  2026:11', '2026-09-08 12:00:00', '2026-09-08 12:00:00'),
    ('16:30 Comms check Pods 3,5,6,8,9,10 all hanging call answerd from Pod 7', '16:30 Comms check Pods 3,5,6,8,9,10 all hanging call answerd from Pod 7 ', 'Issue', 'James', '2026-09-09', 'it-issues-2026:Sep  2026:12', '2026-09-09 12:00:00', '2026-09-09 12:00:00'),
    ('the system is working ok but sound is still coming out the tv''s making it echo, tony and leroy…', 'the system is working ok but sound is still coming out the tv''s making it echo, tony and leroy informed', 'Issue', 'Nick', '2026-09-13', 'it-issues-2026:Sep  2026:13', '2026-09-13 12:00:00', '2026-09-13 12:00:00'),
    ('Pod 10 just shut down on its own 19:19 just telling you as this was the day you changed thecards…', 'Pod 10 just shut down on its own 19:19 just telling you as this was the day you changed thecards over on the two end PC''s ', 'Issue', 'Leroy', '2026-09-19', 'it-issues-2026:Sep  2026:14', '2026-09-19 12:00:00', '2026-09-19 12:00:00'),
    ('21.07 pod 10 shut its self down again', '21.07 pod 10 shut its self down again ', 'Issue', 'Leroy', '2026-09-19', 'it-issues-2026:Sep  2026:15', '2026-09-19 12:00:00', '2026-09-19 12:00:00')
ON DUPLICATE KEY UPDATE id = id;

INSERT INTO hub_it_faults
    (title, description, category, source_reporter_name, source_reported_on,
     legacy_source_key, created_at, updated_at)
VALUES
    ('00:39 touch screen on tv 4 going left to right wont touch screen', '00:39 touch screen on tv  4 going left to right wont touch screen ', 'Issue', 'Leroy', '2026-09-20', 'it-issues-2026:Sep  2026:16', '2026-09-20 12:00:00', '2026-09-20 12:00:00'),
    ('06:05 university cctv screens both gone to grey, is this the norm now, will ask day shift', '06:05 university cctv screens both gone to grey, is this the norm now, will ask day shift', 'Issue', 'Jeff', '2026-09-22', 'it-issues-2026:Sep  2026:17', '2026-09-22 12:00:00', '2026-09-22 12:00:00')
ON DUPLICATE KEY UPDATE id = id;

-- Link only exact, unique account-name matches. Original workbook names remain intact.
UPDATE hub_it_faults f
JOIN (
    SELECT label, MIN(id) AS user_id
    FROM (
        SELECT id, LOWER(TRIM(username)) AS label FROM users WHERE active = 1
        UNION
        SELECT id, LOWER(TRIM(display_name)) AS label FROM users
        WHERE active = 1 AND TRIM(COALESCE(display_name, '')) <> ''
    ) names
    GROUP BY label
    HAVING COUNT(DISTINCT id) = 1
) matched ON matched.label = LOWER(TRIM(f.source_reporter_name))
SET f.reporter_user_id = matched.user_id
WHERE f.legacy_source_key LIKE 'it-issues-2026:%' AND f.reporter_user_id IS NULL;

-- One source event per imported entry; reruns preserve later edits and comments.
INSERT INTO hub_it_fault_events
    (fault_id, event_type, message, actor_user_id, created_at)
SELECT f.id, 'imported',
       CASE WHEN f.legacy_source_key = 'it-issues-2026:Jan to May 26:74'
            THEN CONCAT('Imported from ', f.legacy_source_key,
                        '. Workbook date 2704/2026 was read as 27 April 2026.')
            WHEN f.legacy_source_key = 'it-issues-2026:Sep  2026:11'
            THEN CONCAT('Imported from ', f.legacy_source_key,
                        '. Workbook date 8 September 2029 was read as 8 September 2026 based on the sheet and adjacent entries.')
            WHEN f.legacy_source_key = 'it-issues-2026:Sep  2026:12'
            THEN CONCAT('Imported from ', f.legacy_source_key,
                        '. Workbook date 9 September 2029 was read as 9 September 2026 based on the sheet and adjacent entries.')
            ELSE CONCAT('Imported from ', f.legacy_source_key,
                        '. Workbook date and reporter preserved; no time or resolution was supplied.')
       END,
       NULL, f.created_at
FROM hub_it_faults f
WHERE f.legacy_source_key LIKE 'it-issues-2026:%'
  AND NOT EXISTS (
      SELECT 1 FROM hub_it_fault_events e
      WHERE e.fault_id = f.id AND e.event_type = 'imported'
  );

-- Shared incoming-call register. The main row carries the current ownership
-- and follow-up state; the append-only event table preserves every action.
CREATE TABLE IF NOT EXISTS hub_call_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    received_at DATETIME NOT NULL,
    caller_name VARCHAR(160) NOT NULL,
    caller_email VARCHAR(254) NULL,
    caller_number VARCHAR(80) NULL,
    organisation VARCHAR(160) NULL,
    category VARCHAR(80) NOT NULL DEFAULT 'General',
    priority VARCHAR(20) NOT NULL DEFAULT 'normal',
    subject VARCHAR(180) NOT NULL,
    message LONGTEXT NULL,
    action_required TINYINT(1) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'open',
    assigned_to_user_id BIGINT UNSIGNED NULL,
    follow_up_at DATETIME NULL,
    outcome LONGTEXT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    completed_at DATETIME NULL,
    legacy_source_key VARCHAR(190) NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    deleted_at DATETIME NULL,
    deleted_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_call_legacy_source (legacy_source_key),
    INDEX idx_hub_call_period (received_at, id),
    INDEX idx_hub_call_workflow (status, action_required, follow_up_at),
    INDEX idx_hub_call_assignee (assigned_to_user_id, status),
    INDEX idx_hub_call_creator (created_by_user_id, received_at),
    CONSTRAINT fk_hub_call_assignee FOREIGN KEY (assigned_to_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_call_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_call_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existing portals receive the caller-email field and an idempotency key for
-- the one-off historical workbook migration. The key also makes a retry safe
-- if a deployment is interrupted before its transaction can commit.
ALTER TABLE hub_call_logs
    ADD COLUMN IF NOT EXISTS caller_email VARCHAR(254) NULL AFTER caller_name,
    ADD COLUMN IF NOT EXISTS legacy_source_key VARCHAR(190) NULL AFTER completed_at,
    MODIFY COLUMN category VARCHAR(80) NOT NULL DEFAULT 'General',
    ADD UNIQUE INDEX IF NOT EXISTS uq_hub_call_legacy_source (legacy_source_key);

-- Call Log definitions are data rather than hard-coded UI choices. Categories
-- retain their name on each call so an Administrator can rename the complete
-- register transactionally; priority codes stay immutable while presentation
-- and escalation behaviour can be edited safely.
CREATE TABLE IF NOT EXISTS hub_call_log_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    colour CHAR(7) NOT NULL DEFAULT '#718096',
    active TINYINT(1) NOT NULL DEFAULT 1,
    display_order INT NOT NULL DEFAULT 0,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_call_category_name (name),
    INDEX idx_hub_call_category_order (active, display_order, name),
    CONSTRAINT fk_hub_call_category_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_call_category_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_call_log_priorities (
    code VARCHAR(20) NOT NULL PRIMARY KEY,
    name VARCHAR(60) NOT NULL,
    colour CHAR(7) NOT NULL DEFAULT '#718096',
    behaviour VARCHAR(20) NOT NULL DEFAULT 'standard',
    active TINYINT(1) NOT NULL DEFAULT 1,
    display_order INT NOT NULL DEFAULT 0,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_call_priority_name (name),
    INDEX idx_hub_call_priority_order (active, display_order, name),
    CONSTRAINT fk_hub_call_priority_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_call_priority_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Deleting a selectable definition is intentionally a soft deletion. Call rows
-- already carry their category name / priority code, while the retained hidden
-- definition preserves the historical label, colour and behaviour forever.
ALTER TABLE hub_call_log_categories
    ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL AFTER active,
    ADD COLUMN IF NOT EXISTS deleted_by_user_id BIGINT UNSIGNED NULL AFTER updated_by_user_id;

ALTER TABLE hub_call_log_priorities
    ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL AFTER active,
    ADD COLUMN IF NOT EXISTS deleted_by_user_id BIGINT UNSIGNED NULL AFTER updated_by_user_id;

INSERT IGNORE INTO hub_call_log_categories (name, colour, display_order) VALUES
    ('Accidental', '#E07A5F', 10),
    ('Accidental, Called Back', '#D98B5F', 20),
    ('Accidental, Covert', '#C76D7E', 30),
    ('Accidental, SLK', '#B7796A', 40),
    ('Accidental, Unknown', '#A57C73', 50),
    ('Admin', '#6979B8', 60),
    ('AG', '#168B7A', 70),
    ('Called Back', '#4F8FCB', 80),
    ('Covert', '#9564A8', 90),
    ('EST', '#3F91A8', 100),
    ('Missed Call', '#718096', 110),
    ('NHS Monitor', '#4A9D78', 120),
    ('NST', '#5D75B9', 130),
    ('NST Dub', '#6B63B5', 140),
    ('NST, Accidental', '#8A6BAA', 150),
    ('NST, Test', '#526FA2', 160),
    ('SLK', '#718C52', 170),
    ('Test', '#2C9E9B', 180),
    ('Test Overt', '#3C97B3', 190),
    ('Test, AG', '#2A887A', 200),
    ('Test, Covert', '#6B77A8', 210),
    ('Training', '#D49A35', 220),
    ('Travel', '#B98345', 230),
    ('Unknown', '#778491', 240),
    ('Unknown, NST', '#7D789B', 250);

INSERT IGNORE INTO hub_call_log_priorities (code, name, colour, behaviour, display_order) VALUES
    ('normal', 'Normal', '#5F8F86', 'standard', 10),
    ('important', 'Important', '#D69A33', 'important', 20),
    ('urgent', 'Urgent', '#D95C57', 'urgent', 30);

-- Preserve any choices created by an older Hub build before definitions became
-- configurable. These one-time deployment backfills never overwrite edits.
INSERT IGNORE INTO hub_call_log_categories (name, colour, active, display_order)
SELECT DISTINCT TRIM(category), '#718096', 1, 1000
FROM hub_call_logs
WHERE TRIM(category) <> '';

INSERT IGNORE INTO hub_call_log_priorities (code, name, colour, behaviour, active, display_order)
SELECT DISTINCT
    TRIM(priority),
    CONCAT(UPPER(LEFT(TRIM(priority), 1)), REPLACE(SUBSTRING(TRIM(priority), 2), '_', ' ')),
    CASE TRIM(priority) WHEN 'urgent' THEN '#D95C57' WHEN 'important' THEN '#D69A33' ELSE '#718096' END,
    CASE TRIM(priority) WHEN 'urgent' THEN 'urgent' WHEN 'important' THEN 'important' ELSE 'standard' END,
    1,
    1000
FROM hub_call_logs
WHERE TRIM(priority) <> '';

CREATE TABLE IF NOT EXISTS hub_call_log_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    call_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    message LONGTEXT NOT NULL,
    old_value VARCHAR(255) NULL,
    new_value VARCHAR(255) NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_call_event (call_id, created_at, id),
    CONSTRAINT fk_hub_call_event_call FOREIGN KEY (call_id) REFERENCES hub_call_logs(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_call_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Private direct/group messaging. Membership is stored separately from message
-- content so every read and write can be authorised at the conversation edge.
CREATE TABLE IF NOT EXISTS hub_message_conversations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    direct_key VARCHAR(50) NOT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_message_direct_key (direct_key),
    INDEX idx_hub_message_conversation_updated (updated_at, id),
    CONSTRAINT fk_hub_message_conversation_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_message_group_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    requested_by_user_id BIGINT UNSIGNED NOT NULL,
    group_name VARCHAR(100) NOT NULL,
    recipient_user_ids TEXT NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'pending',
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    conversation_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_group_request_owner (requested_by_user_id, status, id),
    INDEX idx_hub_group_request_review (status, id),
    CONSTRAINT fk_hub_group_request_owner FOREIGN KEY (requested_by_user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_group_request_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_group_request_conversation FOREIGN KEY (conversation_id) REFERENCES hub_message_conversations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_message_participants (
    conversation_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    last_read_message_id BIGINT UNSIGNED NULL,
    cleared_through_message_id BIGINT UNSIGNED NULL,
    deleted_through_message_id BIGINT UNSIGNED NULL,
    last_read_at DATETIME NULL,
    joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (conversation_id, user_id),
    INDEX idx_hub_message_participant_user (user_id, conversation_id),
    CONSTRAINT fk_hub_message_participant_conversation FOREIGN KEY (conversation_id) REFERENCES hub_message_conversations(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_message_participant_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_private_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    conversation_id BIGINT UNSIGNED NOT NULL,
    sender_user_id BIGINT UNSIGNED NULL,
    reply_to_message_id BIGINT UNSIGNED NULL,
    body LONGTEXT NOT NULL,
    edited_at DATETIME NULL,
    deleted_at DATETIME NULL,
    deleted_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_private_message_conversation (conversation_id, id),
    INDEX idx_hub_private_message_sender (sender_user_id, created_at),
    INDEX idx_hub_private_message_reply (reply_to_message_id),
    CONSTRAINT fk_hub_private_message_conversation FOREIGN KEY (conversation_id) REFERENCES hub_message_conversations(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_private_message_sender FOREIGN KEY (sender_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_private_message_deleter FOREIGN KEY (deleted_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_message_conversations
    ADD COLUMN IF NOT EXISTS group_name VARCHAR(100) NULL AFTER direct_key,
    ADD COLUMN IF NOT EXISTS closed_at DATETIME NULL AFTER group_name;

ALTER TABLE hub_message_participants
    ADD COLUMN IF NOT EXISTS left_at DATETIME NULL AFTER last_read_at,
    ADD COLUMN IF NOT EXISTS cleared_through_message_id BIGINT UNSIGNED NULL AFTER last_read_message_id,
    ADD COLUMN IF NOT EXISTS deleted_through_message_id BIGINT UNSIGNED NULL AFTER cleared_through_message_id;

ALTER TABLE hub_private_messages
    ADD COLUMN IF NOT EXISTS is_forwarded TINYINT(1) NOT NULL DEFAULT 0 AFTER body,
    ADD COLUMN IF NOT EXISTS system_event VARCHAR(40) NULL AFTER is_forwarded,
    ADD COLUMN IF NOT EXISTS reply_to_message_id BIGINT UNSIGNED NULL AFTER sender_user_id,
    ADD COLUMN IF NOT EXISTS edited_at DATETIME NULL AFTER body,
    ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL AFTER body,
    ADD COLUMN IF NOT EXISTS deleted_by_user_id BIGINT UNSIGNED NULL AFTER deleted_at;

-- A block is a personal, reversible delivery rule; existing history stays visible.
CREATE TABLE IF NOT EXISTS hub_message_blocks (
    blocker_user_id BIGINT UNSIGNED NOT NULL,
    blocked_user_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (blocker_user_id, blocked_user_id),
    INDEX idx_hub_message_blocks_blocked (blocked_user_id, blocker_user_id),
    CONSTRAINT fk_hub_message_blocker FOREIGN KEY (blocker_user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_message_blocked FOREIGN KEY (blocked_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_private_message_likes (
    message_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (message_id, user_id),
    INDEX idx_hub_private_message_likes_user (user_id),
    CONSTRAINT fk_hub_private_message_like_message FOREIGN KEY (message_id) REFERENCES hub_private_messages(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_private_message_like_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reports keep the submitted evidence even if its original message is edited or deleted.
CREATE TABLE IF NOT EXISTS hub_private_message_reports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    conversation_id BIGINT UNSIGNED NOT NULL,
    message_id BIGINT UNSIGNED NOT NULL,
    reporter_user_id BIGINT UNSIGNED NOT NULL,
    sender_user_id BIGINT UNSIGNED NULL,
    message_snapshot LONGTEXT NOT NULL,
    reason VARCHAR(1000) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'open',
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_private_message_report_once (message_id, reporter_user_id),
    INDEX idx_hub_private_message_report_status (status, created_at, id),
    CONSTRAINT fk_hub_private_message_report_conversation FOREIGN KEY (conversation_id) REFERENCES hub_message_conversations(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_private_message_report_message FOREIGN KEY (message_id) REFERENCES hub_private_messages(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_private_message_report_reporter FOREIGN KEY (reporter_user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_private_message_report_sender FOREIGN KEY (sender_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_private_message_report_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Private-message attachments (images and files) are metadata-only in MySQL. The corresponding
-- random-named file is held outside the public release and is only streamed
-- after checking conversation membership. A scheduled cleanup removes it after
-- the configured retention period while this row remains as an expired marker.
CREATE TABLE IF NOT EXISTS hub_private_message_images (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    message_id BIGINT UNSIGNED NOT NULL,
    storage_name VARCHAR(100) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(50) NOT NULL,
    byte_size INT UNSIGNED NOT NULL,
    width INT UNSIGNED NOT NULL,
    height INT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    purged_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_private_message_image_message (message_id),
    UNIQUE KEY uq_hub_private_message_image_storage (storage_name),
    INDEX idx_hub_private_message_image_expiry (purged_at, expires_at),
    CONSTRAINT fk_hub_private_message_image_message FOREIGN KEY (message_id) REFERENCES hub_private_messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Hub connectivity is tracked per authenticated browser session, not per chat.
-- Credential epochs invalidate old sessions without making another device offline.
CREATE TABLE IF NOT EXISTS hub_account_presence (
    session_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    auth_version CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    credential_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    last_seen_at DATETIME NOT NULL,
    INDEX idx_hub_account_presence_user (user_id, last_seen_at),
    INDEX idx_hub_account_presence_expiry (last_seen_at),
    CONSTRAINT fk_hub_account_presence_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ephemeral chat presence. It suppresses alert spam while a conversation is
-- open and carries a short-lived typing flag without becoming message history.
CREATE TABLE IF NOT EXISTS hub_message_presence (
    conversation_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    is_typing TINYINT(1) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (conversation_id, user_id),
    INDEX idx_hub_message_presence_updated (updated_at),
    CONSTRAINT fk_hub_message_presence_conversation FOREIGN KEY (conversation_id) REFERENCES hub_message_conversations(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_message_presence_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Administrator-controlled copy and navigation order for the interactive
-- on-page site editor. Values remain plain text and are always escaped by the
-- browser; the audit table keeps every global presentation change traceable.
CREATE TABLE IF NOT EXISTS hub_site_content_overrides (
    content_key VARCHAR(160) NOT NULL PRIMARY KEY,
    content_value TEXT NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_hub_site_content_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_site_editor_settings (
    setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
    setting_json LONGTEXT NOT NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_hub_site_editor_setting_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_site_edit_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    action VARCHAR(40) NOT NULL,
    target_key VARCHAR(160) NOT NULL,
    previous_value LONGTEXT NULL,
    new_value LONGTEXT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    actor_username VARCHAR(128) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_site_edit_audit_target (target_key, created_at, id),
    INDEX idx_hub_site_edit_audit_created (created_at, id),
    CONSTRAINT fk_hub_site_edit_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rename the established reading module once, preserving other custom wording
-- and any labels Administrators choose after this migration.
UPDATE hub_site_content_overrides
SET content_value = 'Reading List'
WHERE content_key IN ('nav.training', 'nav.admin.training')
  AND content_value = 'Training'
  AND NOT EXISTS (
      SELECT 1 FROM hub_site_editor_settings
      WHERE setting_key = 'reading_list_labels_migrated_v1'
  );
INSERT IGNORE INTO hub_site_editor_settings (setting_key, setting_json)
VALUES ('reading_list_labels_migrated_v1', 'true');

-- Brew Fund: a reconciled cash-and-contribution ledger migrated from the
-- workplace workbook. One account is the active steward at a time; an
-- Administrator or Supervisor can hand that responsibility to another user.
CREATE TABLE IF NOT EXISTS hub_brew_fund_settings (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    manager_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_hub_brew_manager FOREIGN KEY (manager_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_brew_manager_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_brew_fund_members (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    display_name VARCHAR(120) NOT NULL,
    monthly_due DECIMAL(10,2) NOT NULL DEFAULT 3.00,
    start_period DATE NULL,
    end_period DATE NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    notes VARCHAR(1000) NULL,
    source_key VARCHAR(100) NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_brew_member_user (user_id),
    UNIQUE KEY uq_hub_brew_member_source (source_key),
    INDEX idx_hub_brew_member_active (active, display_name),
    CONSTRAINT fk_hub_brew_member_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_brew_member_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_brew_member_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_brew_fund_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    occurred_at DATETIME NOT NULL,
    scenario VARCHAR(40) NOT NULL,
    member_id BIGINT UNSIGNED NULL,
    person_name VARCHAR(120) NULL,
    description VARCHAR(500) NOT NULL,
    vendor VARCHAR(160) NULL,
    category VARCHAR(80) NULL,
    payment_method VARCHAR(60) NULL,
    receipt_reference VARCHAR(80) NULL,
    cash_delta DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    contribution_credit DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    expense_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    notes VARCHAR(2000) NULL,
    allocation_complete TINYINT(1) NOT NULL DEFAULT 1,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    void_reason VARCHAR(500) NULL,
    voided_by_user_id BIGINT UNSIGNED NULL,
    voided_at DATETIME NULL,
    source_key VARCHAR(100) NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_brew_entry_source (source_key),
    INDEX idx_hub_brew_entry_time (status, occurred_at, id),
    INDEX idx_hub_brew_entry_member (member_id, occurred_at),
    CONSTRAINT fk_hub_brew_entry_member FOREIGN KEY (member_id) REFERENCES hub_brew_fund_members(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_brew_entry_voider FOREIGN KEY (voided_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_brew_entry_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_brew_entry_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Receipt claims are separate from the historic ledger: preserve old duplicate
-- references, but reserve each number once and never reuse voided/corrected ones.
CREATE TABLE IF NOT EXISTS hub_brew_fund_receipts (
    receipt_key VARCHAR(82) NOT NULL PRIMARY KEY,
    entry_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_brew_receipt_entry (entry_id),
    CONSTRAINT fk_hub_brew_receipt_entry FOREIGN KEY (entry_id) REFERENCES hub_brew_fund_entries(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_brew_fund_entry_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    entry_id BIGINT UNSIGNED NOT NULL,
    item_name VARCHAR(255) NOT NULL,
    quantity DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    unit_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    line_total DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    sort_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_brew_entry_item_order (entry_id, sort_order, id),
    CONSTRAINT fk_hub_brew_entry_item_entry FOREIGN KEY (entry_id) REFERENCES hub_brew_fund_entries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_brew_fund_contribution_periods (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    member_id BIGINT UNSIGNED NOT NULL,
    period_start DATE NOT NULL,
    amount_due DECIMAL(10,2) NOT NULL DEFAULT 3.00,
    baseline_paid DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    status_override VARCHAR(20) NULL,
    paid_at DATE NULL,
    notes VARCHAR(1000) NULL,
    source_key VARCHAR(120) NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_brew_contribution_period (member_id, period_start),
    UNIQUE KEY uq_hub_brew_contribution_source (source_key),
    INDEX idx_hub_brew_contribution_month (period_start, member_id),
    CONSTRAINT fk_hub_brew_contribution_member FOREIGN KEY (member_id) REFERENCES hub_brew_fund_members(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_brew_contribution_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_brew_fund_entry_allocations (
    entry_id BIGINT UNSIGNED NOT NULL,
    contribution_period_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (entry_id, contribution_period_id),
    INDEX idx_hub_brew_allocation_period (contribution_period_id, entry_id),
    CONSTRAINT fk_hub_brew_allocation_entry FOREIGN KEY (entry_id) REFERENCES hub_brew_fund_entries(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_brew_allocation_period FOREIGN KEY (contribution_period_id) REFERENCES hub_brew_fund_contribution_periods(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_brew_fund_checks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    occurred_at DATETIME NOT NULL,
    checked_by_user_id BIGINT UNSIGNED NULL,
    checked_by_name VARCHAR(120) NOT NULL,
    denominations_json LONGTEXT NOT NULL,
    total_amount DECIMAL(10,2) NOT NULL,
    expected_amount DECIMAL(10,2) NULL,
    variance DECIMAL(10,2) NULL,
    notes VARCHAR(1000) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    void_reason VARCHAR(500) NULL,
    voided_by_user_id BIGINT UNSIGNED NULL,
    voided_at DATETIME NULL,
    verified_by_user_id BIGINT UNSIGNED NULL,
    verified_at DATETIME NULL,
    source_key VARCHAR(100) NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_brew_check_source (source_key),
    INDEX idx_hub_brew_check_time (status, occurred_at, id),
    CONSTRAINT fk_hub_brew_check_user FOREIGN KEY (checked_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_brew_check_voider FOREIGN KEY (voided_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_brew_check_verifier FOREIGN KEY (verified_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_brew_check_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_brew_check_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_brew_fund_checks
    ADD COLUMN IF NOT EXISTS verified_by_user_id BIGINT UNSIGNED NULL AFTER voided_at,
    ADD COLUMN IF NOT EXISTS verified_at DATETIME NULL AFTER verified_by_user_id,
    ADD COLUMN IF NOT EXISTS updated_by_user_id BIGINT UNSIGNED NULL AFTER created_by_user_id,
    ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at;

CREATE TABLE IF NOT EXISTS hub_brew_fund_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    target_type VARCHAR(32) NOT NULL,
    target_id BIGINT UNSIGNED NULL,
    action VARCHAR(40) NOT NULL,
    details_json LONGTEXT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    actor_username VARCHAR(128) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_brew_audit_target (target_type, target_id, created_at, id),
    INDEX idx_hub_brew_audit_created (created_at, id),
    CONSTRAINT fk_hub_brew_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hub_brew_fund_settings (id, manager_user_id) VALUES (1, NULL);
UPDATE hub_brew_fund_settings
SET manager_user_id = COALESCE(
    manager_user_id,
    (SELECT id FROM users WHERE active = 1 AND position = 'Administrator' ORDER BY id LIMIT 1)
)
WHERE id = 1;

INSERT IGNORE INTO hub_brew_fund_members
    (user_id, display_name, monthly_due, start_period, end_period, active, notes, source_key)
VALUES
    ((SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'leroy' OR LOWER(TRIM(display_name)) = 'leroy' OR LOWER(TRIM(display_name)) LIKE 'leroy %') ORDER BY id LIMIT 1), 'Leroy', 3.00, '2025-09-01', NULL, 1, 'Migrated from the Brew Fund workbook.', 'legacy-leroy'),
    ((SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'stewart' OR LOWER(TRIM(display_name)) = 'stewart' OR LOWER(TRIM(display_name)) LIKE 'stewart %') ORDER BY id LIMIT 1), 'Stewart', 3.00, '2025-09-01', '2026-11-01', 0, 'Workbook marks later months N/A.', 'legacy-stewart'),
    ((SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'jeff' OR LOWER(TRIM(display_name)) = 'jeff' OR LOWER(TRIM(display_name)) LIKE 'jeff %') ORDER BY id LIMIT 1), 'Jeff', 3.00, '2025-09-01', NULL, 1, 'Migrated from the Brew Fund workbook.', 'legacy-jeff'),
    ((SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'jon' OR LOWER(TRIM(display_name)) = 'jon' OR LOWER(TRIM(display_name)) LIKE 'jon %') ORDER BY id LIMIT 1), 'Jon', 3.00, '2025-09-01', NULL, 1, 'Migrated from the Brew Fund workbook.', 'legacy-jon'),
    ((SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'nick' OR LOWER(TRIM(display_name)) = 'nick' OR LOWER(TRIM(display_name)) LIKE 'nick %') ORDER BY id LIMIT 1), 'Nick', 3.00, '2025-09-01', NULL, 1, 'Migrated from the Brew Fund workbook.', 'legacy-nick'),
    ((SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'nat' OR LOWER(TRIM(display_name)) = 'nat' OR LOWER(TRIM(display_name)) LIKE 'nat %') ORDER BY id LIMIT 1), 'Nat', 3.00, '2025-09-01', NULL, 1, 'Migrated from the Brew Fund workbook.', 'legacy-nat'),
    ((SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'mick' OR LOWER(TRIM(display_name)) = 'mick' OR LOWER(TRIM(display_name)) LIKE 'mick %') ORDER BY id LIMIT 1), 'Mick', 3.00, '2026-02-01', NULL, 1, 'Migrated from the Brew Fund workbook.', 'legacy-mick'),
    ((SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'james' OR LOWER(TRIM(display_name)) = 'james' OR LOWER(TRIM(display_name)) LIKE 'james %') ORDER BY id LIMIT 1), 'James', 3.00, '2026-02-01', NULL, 1, 'Migrated from the Brew Fund workbook.', 'legacy-james'),
    ((SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'sam' OR LOWER(TRIM(display_name)) = 'sam' OR LOWER(TRIM(display_name)) LIKE 'sam %') ORDER BY id LIMIT 1), 'Sam', 3.00, '2026-02-01', NULL, 1, 'Migrated from the Brew Fund workbook.', 'legacy-sam'),
    ((SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'marlon' OR LOWER(TRIM(display_name)) = 'marlon' OR LOWER(TRIM(display_name)) LIKE 'marlon %') ORDER BY id LIMIT 1), 'Marlon', 3.00, NULL, NULL, 0, 'Listed in the workbook without contribution records.', 'legacy-marlon');

INSERT IGNORE INTO hub_brew_fund_contribution_periods
    (member_id, period_start, amount_due, baseline_paid, status_override, paid_at, notes, source_key)
SELECT m.id, source.period_start, source.amount_due, source.baseline_paid, source.status_override,
       source.paid_at, source.notes, source.source_key
FROM (
    SELECT 'legacy-leroy' AS member_key, '2025-09-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-leroy-2025-09' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2025-10-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-leroy-2025-10' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2025-11-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-leroy-2025-11' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2025-12-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2025-11-13' AS paid_at, 'Workbook paid date: 2025-11-13.' AS notes, 'workbook-2026-09-leroy-2025-12' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2026-01-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2025-11-13' AS paid_at, 'Workbook paid date: 2025-11-13.' AS notes, 'workbook-2026-09-leroy-2026-01' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2026-02-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2025-11-13' AS paid_at, 'Workbook paid date: 2025-11-13.' AS notes, 'workbook-2026-09-leroy-2026-02' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2026-03-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-04-08' AS paid_at, 'Workbook paid date: 2026-04-08.' AS notes, 'workbook-2026-09-leroy-2026-03' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2026-04-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-04-08' AS paid_at, 'Workbook paid date: 2026-04-08.' AS notes, 'workbook-2026-09-leroy-2026-04' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2026-05-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-17' AS paid_at, 'Workbook paid date: 2026-07-17.' AS notes, 'workbook-2026-09-leroy-2026-05' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2026-06-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-17' AS paid_at, 'Workbook paid date: 2026-07-17.' AS notes, 'workbook-2026-09-leroy-2026-06' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2026-07-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-17' AS paid_at, 'Workbook paid date: 2026-07-17.' AS notes, 'workbook-2026-09-leroy-2026-07' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2026-08-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-17' AS paid_at, 'Workbook paid date: 2026-07-17.' AS notes, 'workbook-2026-09-leroy-2026-08' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2026-09-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-17' AS paid_at, 'Workbook paid date: 2026-07-17.' AS notes, 'workbook-2026-09-leroy-2026-09' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2026-10-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-17' AS paid_at, 'Workbook paid date: 2026-07-17.' AS notes, 'workbook-2026-09-leroy-2026-10' AS source_key
    UNION ALL
    SELECT 'legacy-leroy' AS member_key, '2026-11-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-17' AS paid_at, 'Workbook paid date: 2026-07-17.' AS notes, 'workbook-2026-09-leroy-2026-11' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2025-09-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-stewart-2025-09' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2025-10-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2025-10' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2025-11-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2025-11' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2025-12-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2025-12' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2026-01-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2026-01' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2026-02-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2026-02' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2026-03-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2026-03' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2026-04-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2026-04' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2026-05-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2026-05' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2026-06-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2026-06' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2026-07-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2026-07' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2026-08-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2026-08' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2026-09-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2026-09' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2026-10-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2026-10' AS source_key
    UNION ALL
    SELECT 'legacy-stewart' AS member_key, '2026-11-01' AS period_start, 3.00 AS amount_due, 0.00 AS baseline_paid, 'exempt' AS status_override, NULL AS paid_at, 'Workbook marker: N/A (exempt for this month).' AS notes, 'workbook-2026-09-stewart-2026-11' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2025-09-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2025-12-16' AS paid_at, 'Workbook paid date: 2025-12-16.' AS notes, 'workbook-2026-09-jeff-2025-09' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2025-10-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2025-12-16' AS paid_at, 'Workbook paid date: 2025-12-16.' AS notes, 'workbook-2026-09-jeff-2025-10' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2025-11-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2025-12-16' AS paid_at, 'Workbook paid date: 2025-12-16.' AS notes, 'workbook-2026-09-jeff-2025-11' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2025-12-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2025-12-16' AS paid_at, 'Workbook paid date: 2025-12-16.' AS notes, 'workbook-2026-09-jeff-2025-12' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2026-01-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2025-12-16' AS paid_at, 'Workbook paid date: 2025-12-16.' AS notes, 'workbook-2026-09-jeff-2026-01' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2026-02-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-02-05' AS paid_at, 'Workbook paid date: 2026-02-05.' AS notes, 'workbook-2026-09-jeff-2026-02' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2026-03-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-02-14' AS paid_at, 'Workbook paid date: 2026-02-14.' AS notes, 'workbook-2026-09-jeff-2026-03' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2026-04-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-02-14' AS paid_at, 'Workbook paid date: 2026-02-14.' AS notes, 'workbook-2026-09-jeff-2026-04' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2026-05-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-02-14' AS paid_at, 'Workbook paid date: 2026-02-14.' AS notes, 'workbook-2026-09-jeff-2026-05' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2026-06-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-03-02' AS paid_at, 'Workbook paid date: 2026-03-02.' AS notes, 'workbook-2026-09-jeff-2026-06' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2026-07-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-28' AS paid_at, 'Workbook paid date: 2026-07-28.' AS notes, 'workbook-2026-09-jeff-2026-07' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2026-08-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-28' AS paid_at, 'Workbook paid date: 2026-07-28.' AS notes, 'workbook-2026-09-jeff-2026-08' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2026-09-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-28' AS paid_at, 'Workbook paid date: 2026-07-28.' AS notes, 'workbook-2026-09-jeff-2026-09' AS source_key
    UNION ALL
    SELECT 'legacy-jeff' AS member_key, '2026-10-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-28' AS paid_at, 'Workbook paid date: 2026-07-28.' AS notes, 'workbook-2026-09-jeff-2026-10' AS source_key
    UNION ALL
    SELECT 'legacy-jon' AS member_key, '2025-09-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-jon-2025-09' AS source_key
    UNION ALL
    SELECT 'legacy-jon' AS member_key, '2025-10-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook note: £10 in. This month was marked paid; the excess allocation was not explicit.' AS notes, 'workbook-2026-09-jon-2025-10' AS source_key
    UNION ALL
    SELECT 'legacy-jon' AS member_key, '2025-11-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-jon-2025-11' AS source_key
    UNION ALL
    SELECT 'legacy-jon' AS member_key, '2025-12-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-jon-2025-12' AS source_key
    UNION ALL
    SELECT 'legacy-jon' AS member_key, '2026-01-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-01-03' AS paid_at, 'Workbook paid date: 2026-01-03.' AS notes, 'workbook-2026-09-jon-2026-01' AS source_key
    UNION ALL
    SELECT 'legacy-jon' AS member_key, '2026-02-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-01-03' AS paid_at, 'Workbook paid date: 2026-01-03.' AS notes, 'workbook-2026-09-jon-2026-02' AS source_key
    UNION ALL
    SELECT 'legacy-jon' AS member_key, '2026-03-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-02-14' AS paid_at, 'Workbook paid date: 2026-02-14.' AS notes, 'workbook-2026-09-jon-2026-03' AS source_key
    UNION ALL
    SELECT 'legacy-jon' AS member_key, '2026-04-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-02-14' AS paid_at, 'Workbook paid date: 2026-02-14.' AS notes, 'workbook-2026-09-jon-2026-04' AS source_key
    UNION ALL
    SELECT 'legacy-jon' AS member_key, '2026-05-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-05-01' AS paid_at, 'Workbook paid date: 2026-05-01.' AS notes, 'workbook-2026-09-jon-2026-05' AS source_key
    UNION ALL
    SELECT 'legacy-jon' AS member_key, '2026-06-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-05-15' AS paid_at, 'Workbook paid date: 2026-05-15.' AS notes, 'workbook-2026-09-jon-2026-06' AS source_key
    UNION ALL
    SELECT 'legacy-jon' AS member_key, '2026-07-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-06-15' AS paid_at, 'Workbook paid date: 2026-06-15.' AS notes, 'workbook-2026-09-jon-2026-07' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2025-09-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-nick-2025-09' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2025-10-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-nick-2025-10' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2025-11-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2025-11-13' AS paid_at, 'Workbook paid date: 2025-11-13.' AS notes, 'workbook-2026-09-nick-2025-11' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2025-12-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2025-11-13' AS paid_at, 'Workbook paid date: 2025-11-13.' AS notes, 'workbook-2026-09-nick-2025-12' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2026-01-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2025-11-13' AS paid_at, 'Workbook paid date: 2025-11-13.' AS notes, 'workbook-2026-09-nick-2026-01' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2026-02-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-02-11' AS paid_at, 'Workbook paid date: 2026-02-11.' AS notes, 'workbook-2026-09-nick-2026-02' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2026-03-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-03-20' AS paid_at, 'Workbook paid date: 2026-03-20.' AS notes, 'workbook-2026-09-nick-2026-03' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2026-04-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-03-20' AS paid_at, 'Workbook paid date: 2026-03-20.' AS notes, 'workbook-2026-09-nick-2026-04' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2026-05-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-03-20' AS paid_at, 'Workbook paid date: 2026-03-20.' AS notes, 'workbook-2026-09-nick-2026-05' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2026-06-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-06-01' AS paid_at, 'Workbook paid date: 2026-06-01.' AS notes, 'workbook-2026-09-nick-2026-06' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2026-07-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-06-01' AS paid_at, 'Workbook paid date: 2026-06-01.' AS notes, 'workbook-2026-09-nick-2026-07' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2026-08-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-06-01' AS paid_at, 'Workbook paid date: 2026-06-01.' AS notes, 'workbook-2026-09-nick-2026-08' AS source_key
    UNION ALL
    SELECT 'legacy-nick' AS member_key, '2026-09-01' AS period_start, 3.00 AS amount_due, 1.85 AS baseline_paid, NULL AS status_override, '2026-08-12' AS paid_at, 'Workbook part-payment: £1.85 paid, £1.15 still owed.' AS notes, 'workbook-2026-09-nick-2026-09' AS source_key
    UNION ALL
    SELECT 'legacy-nat' AS member_key, '2025-09-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-nat-2025-09' AS source_key
    UNION ALL
    SELECT 'legacy-nat' AS member_key, '2025-10-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-nat-2025-10' AS source_key
    UNION ALL
    SELECT 'legacy-nat' AS member_key, '2025-11-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-nat-2025-11' AS source_key
    UNION ALL
    SELECT 'legacy-nat' AS member_key, '2025-12-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-nat-2025-12' AS source_key
    UNION ALL
    SELECT 'legacy-nat' AS member_key, '2026-01-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-nat-2026-01' AS source_key
    UNION ALL
    SELECT 'legacy-nat' AS member_key, '2026-02-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-02-11' AS paid_at, 'Workbook paid date: 2026-02-11.' AS notes, 'workbook-2026-09-nat-2026-02' AS source_key
    UNION ALL
    SELECT 'legacy-nat' AS member_key, '2026-03-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-02-14' AS paid_at, 'Workbook paid date: 2026-02-14.' AS notes, 'workbook-2026-09-nat-2026-03' AS source_key
    UNION ALL
    SELECT 'legacy-nat' AS member_key, '2026-04-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-02-14' AS paid_at, 'Workbook paid date: 2026-02-14.' AS notes, 'workbook-2026-09-nat-2026-04' AS source_key
    UNION ALL
    SELECT 'legacy-nat' AS member_key, '2026-05-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-02-14' AS paid_at, 'Workbook paid date: 2026-02-14.' AS notes, 'workbook-2026-09-nat-2026-05' AS source_key
    UNION ALL
    SELECT 'legacy-nat' AS member_key, '2026-06-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-08-17' AS paid_at, 'Workbook paid date: 2026-08-17.' AS notes, 'workbook-2026-09-nat-2026-06' AS source_key
    UNION ALL
    SELECT 'legacy-nat' AS member_key, '2026-07-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-15' AS paid_at, 'Workbook paid date: 2026-07-15.' AS notes, 'workbook-2026-09-nat-2026-07' AS source_key
    UNION ALL
    SELECT 'legacy-nat' AS member_key, '2026-08-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-08-17' AS paid_at, 'Workbook paid date: 2026-08-17.' AS notes, 'workbook-2026-09-nat-2026-08' AS source_key
    UNION ALL
    SELECT 'legacy-mick' AS member_key, '2026-02-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-mick-2026-02' AS source_key
    UNION ALL
    SELECT 'legacy-mick' AS member_key, '2026-03-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-mick-2026-03' AS source_key
    UNION ALL
    SELECT 'legacy-mick' AS member_key, '2026-04-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-04-08' AS paid_at, 'Workbook paid date: 2026-04-08.' AS notes, 'workbook-2026-09-mick-2026-04' AS source_key
    UNION ALL
    SELECT 'legacy-mick' AS member_key, '2026-05-01' AS period_start, 3.00 AS amount_due, 2.00 AS baseline_paid, NULL AS status_override, '2026-08-17' AS paid_at, 'Workbook part-payment: £2.00 paid, £1.00 still owed.' AS notes, 'workbook-2026-09-mick-2026-05' AS source_key
    UNION ALL
    SELECT 'legacy-james' AS member_key, '2026-02-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-james-2026-02' AS source_key
    UNION ALL
    SELECT 'legacy-james' AS member_key, '2026-03-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-james-2026-03' AS source_key
    UNION ALL
    SELECT 'legacy-james' AS member_key, '2026-04-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-04-08' AS paid_at, 'Workbook paid date: 2026-04-08.' AS notes, 'workbook-2026-09-james-2026-04' AS source_key
    UNION ALL
    SELECT 'legacy-james' AS member_key, '2026-05-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-08' AS paid_at, 'Workbook paid date: 2026-07-08.' AS notes, 'workbook-2026-09-james-2026-05' AS source_key
    UNION ALL
    SELECT 'legacy-james' AS member_key, '2026-06-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-08' AS paid_at, 'Workbook paid date: 2026-07-08.' AS notes, 'workbook-2026-09-james-2026-06' AS source_key
    UNION ALL
    SELECT 'legacy-james' AS member_key, '2026-07-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-08' AS paid_at, 'Workbook paid date: 2026-07-08.' AS notes, 'workbook-2026-09-james-2026-07' AS source_key
    UNION ALL
    SELECT 'legacy-james' AS member_key, '2026-08-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-08-24' AS paid_at, 'Workbook paid date: 2026-08-24.' AS notes, 'workbook-2026-09-james-2026-08' AS source_key
    UNION ALL
    SELECT 'legacy-james' AS member_key, '2026-09-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-08-24' AS paid_at, 'Workbook paid date: 2026-08-24.' AS notes, 'workbook-2026-09-james-2026-09' AS source_key
    UNION ALL
    SELECT 'legacy-james' AS member_key, '2026-10-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-08-27' AS paid_at, 'Workbook paid date: 2026-08-27.' AS notes, 'workbook-2026-09-james-2026-10' AS source_key
    UNION ALL
    SELECT 'legacy-james' AS member_key, '2026-11-01' AS period_start, 3.00 AS amount_due, 0.05 AS baseline_paid, NULL AS status_override, '2026-08-27' AS paid_at, 'Workbook part-payment: £0.05 paid, £2.95 still owed.' AS notes, 'workbook-2026-09-james-2026-11' AS source_key
    UNION ALL
    SELECT 'legacy-sam' AS member_key, '2026-02-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-sam-2026-02' AS source_key
    UNION ALL
    SELECT 'legacy-sam' AS member_key, '2026-03-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-sam-2026-03' AS source_key
    UNION ALL
    SELECT 'legacy-sam' AS member_key, '2026-04-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook marker: x (paid; date not recorded).' AS notes, 'workbook-2026-09-sam-2026-04' AS source_key
    UNION ALL
    SELECT 'legacy-sam' AS member_key, '2026-05-01' AS period_start, 3.00 AS amount_due, 1.96 AS baseline_paid, NULL AS status_override, NULL AS paid_at, 'Workbook part-payment: £1.96 paid, £1.04 still owed.' AS notes, 'workbook-2026-09-sam-2026-05' AS source_key
    UNION ALL
    SELECT 'legacy-sam' AS member_key, '2026-06-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-06-01' AS paid_at, 'Workbook paid date: 2026-06-01.' AS notes, 'workbook-2026-09-sam-2026-06' AS source_key
    UNION ALL
    SELECT 'legacy-sam' AS member_key, '2026-07-01' AS period_start, 3.00 AS amount_due, 3.00 AS baseline_paid, NULL AS status_override, '2026-07-08' AS paid_at, 'Workbook paid date: 2026-07-08.' AS notes, 'workbook-2026-09-sam-2026-07' AS source_key
) AS source
JOIN hub_brew_fund_members m ON m.source_key = source.member_key;

INSERT IGNORE INTO hub_brew_fund_entries
    (occurred_at, scenario, member_id, person_name, description, vendor, category, payment_method,
     receipt_reference, cash_delta, contribution_credit, expense_amount, notes, allocation_complete, source_key)
VALUES
    ('2026-08-04 09:04:00', 'legacy_tin_purchase', (SELECT id FROM hub_brew_fund_members WHERE source_key = 'legacy-james'), 'James', '1 CP FRSH PST MLK 1 DOUWE EGBERT COF', 'Co-Op, Kirton', 'Food', 'Cash', '031', -9.35, 0.00, 9.35, 'Migrated from Outgoing row 32; purchase paid directly from the tin.', 1, 'workbook-2026-09-entry-031'),
    ('2026-08-12 11:57:00', 'legacy_personal_purchase', (SELECT id FROM hub_brew_fund_members WHERE source_key = 'legacy-nick'), 'Nick', '1 CP FRSH PST MILK', 'Co-Op, Kirton', 'Food', 'Receipt', '032', 0.00, 1.85, 1.85, 'Merged matching Incoming and Outgoing workbook rows; card purchase used as contribution.', 1, 'workbook-2026-09-entry-032'),
    ('2026-08-17 09:15:00', 'legacy_mixed_contribution', (SELECT id FROM hub_brew_fund_members WHERE source_key = 'legacy-nat'), 'Nat', 'Purchase plus contribution', 'Co-Op, Kirton', 'Food', 'Cash + receipt', '033', 4.05, 6.00, 1.95, 'Workbook recorded £6 contribution via receipt + coins linked to a £1.95 card purchase; £4.05 is represented as cash placed in the tin.', 1, 'workbook-2026-09-entry-033'),
    ('2026-08-17 09:40:00', 'legacy_cash_contribution', (SELECT id FROM hub_brew_fund_members WHERE source_key = 'legacy-mick'), 'Mick', 'Cash contribution', NULL, NULL, 'Cash', NULL, 2.00, 2.00, 0.00, 'Migrated from the Safe Deposit contribution row.', 1, 'workbook-2026-09-entry-mick-20260817'),
    ('2026-08-24 09:00:00', 'legacy_personal_purchase', (SELECT id FROM hub_brew_fund_members WHERE source_key = 'legacy-sam'), 'Sam', 'Store purchase contributed by receipt', NULL, NULL, 'Receipt', NULL, 0.00, 1.66, 0.00, 'The workbook records this incoming store purchase without a matching Outgoing row, so no expense has been inferred.', 1, 'workbook-2026-09-entry-sam-20260824'),
    ('2026-08-24 08:00:00', 'legacy_personal_purchase', (SELECT id FROM hub_brew_fund_members WHERE source_key = 'legacy-james'), 'James', '1 ROBINSONS O&M / 1 ROB S/FRT F&B / 1 T&G F/T G. SGR', 'Co-Op, Kirton', 'Food', 'Receipt', '034', 0.00, 4.60, 4.60, 'Merged matching Incoming and Outgoing workbook rows; card purchase used as contribution.', 1, 'workbook-2026-09-entry-034'),
    ('2026-08-25 07:54:00', 'legacy_cash_contribution', (SELECT id FROM hub_brew_fund_members WHERE source_key = 'legacy-jon'), 'Jon', 'Cash contribution', NULL, NULL, 'Cash', NULL, 6.70, 6.70, 0.00, 'Migrated from the Safe Deposit contribution row.', 1, 'workbook-2026-09-entry-jon-20260825'),
    ('2026-08-27 07:22:00', 'legacy_personal_purchase', (SELECT id FROM hub_brew_fund_members WHERE source_key = 'legacy-james'), 'James', '1 CP FRSH PST MILK', 'Co-Op, Kirton', 'Food', 'Receipt', '035', 0.00, 1.95, 1.95, 'Merged matching Incoming and Outgoing workbook rows; card purchase used as contribution.', 1, 'workbook-2026-09-entry-035');

INSERT IGNORE INTO hub_brew_fund_checks
    (occurred_at, checked_by_user_id, checked_by_name, denominations_json, total_amount,
     expected_amount, variance, notes, source_key)
VALUES
    ('2026-08-05 09:00:00', (SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'sam' OR LOWER(TRIM(display_name)) = 'sam') ORDER BY id LIMIT 1), 'Sam', '{"50":0,"20":2,"10":0,"5":1,"2":1,"1":4,"0.50":3,"0.20":1,"0.10":2,"0.05":1,"0.02":2,"0.01":11}', 53.10, NULL, NULL, 'First valid physical tin count in the source workbook.', 'workbook-2026-09-check-20260805-1000'),
    ('2026-08-13 15:21:00', (SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'sam' OR LOWER(TRIM(display_name)) = 'sam') ORDER BY id LIMIT 1), 'Sam', '{"50":0,"20":2,"10":0,"5":1,"2":1,"1":4,"0.50":3,"0.20":1,"0.10":2,"0.05":1,"0.02":2,"0.01":11}', 53.10, 53.10, 0.00, 'Migrated physical tin count.', 'workbook-2026-09-check-20260813-1621'),
    ('2026-08-17 09:45:00', (SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'sam' OR LOWER(TRIM(display_name)) = 'sam') ORDER BY id LIMIT 1), 'Sam', '{"50":0,"20":1,"10":2,"5":0,"2":2,"1":11,"0.50":3,"0.20":1,"0.10":3,"0.05":3,"0.02":2,"0.01":11}', 57.30, 59.15, -1.85, 'Migrated physical count. The new explicit cash model exposes the £1.85 source-workbook variance.', 'workbook-2026-09-check-20260817-1045'),
    ('2026-08-20 15:29:00', (SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'sam' OR LOWER(TRIM(display_name)) = 'sam') ORDER BY id LIMIT 1), 'Sam', '{"50":0,"20":1,"10":2,"5":0,"2":2,"1":11,"0.50":3,"0.20":1,"0.10":3,"0.05":3,"0.02":2,"0.01":11}', 57.30, 57.30, 0.00, 'Migrated physical tin count.', 'workbook-2026-09-check-20260820-1629'),
    ('2026-08-25 08:01:00', (SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'sam' OR LOWER(TRIM(display_name)) = 'sam') ORDER BY id LIMIT 1), 'Sam', '{"50":0,"20":1,"10":2,"5":0,"2":2,"1":11,"0.50":3,"0.20":22,"0.10":17,"0.05":25,"0.02":2,"0.01":11}', 64.00, 64.00, 0.00, 'Migrated physical tin count.', 'workbook-2026-09-check-20260825-0901'),
    ('2026-08-26 16:15:00', (SELECT id FROM users WHERE active = 1 AND (LOWER(TRIM(username)) = 'sam' OR LOWER(TRIM(display_name)) = 'sam') ORDER BY id LIMIT 1), 'Sam', '{"50":0,"20":1,"10":2,"5":0,"2":2,"1":11,"0.50":6,"0.20":23,"0.10":18,"0.05":26,"0.02":2,"0.01":11}', 65.85, 64.00, 1.85, 'Latest valid physical count from the workbook; it is the authoritative cash anchor.', 'workbook-2026-09-check-20260826-1715');

-- Idempotently reserve all existing receipts, including voided/imported entries.
-- Numeric leading zeroes and an optional displayed # do not create new numbers.
INSERT IGNORE INTO hub_brew_fund_receipts (receipt_key, entry_id)
SELECT CASE WHEN reference REGEXP '^[0-9]+$'
            THEN CONCAT('n:', COALESCE(NULLIF(TRIM(LEADING '0' FROM reference), ''), '0'))
            ELSE CONCAT('t:', LOWER(reference)) END AS receipt_key,
       MIN(id)
FROM (
    SELECT id, TRIM(REGEXP_REPLACE(TRIM(receipt_reference), '^#[[:space:]]*', '')) AS reference
    FROM hub_brew_fund_entries
    WHERE receipt_reference IS NOT NULL
) AS existing_receipts
WHERE reference <> ''
GROUP BY receipt_key;

-- Appraisals are deliberately snapshot based. Renaming or retiring a grade or
-- criterion changes future forms only; historic records retain the wording,
-- score and colour that were actually used when the review was completed.
CREATE TABLE IF NOT EXISTS hub_appraisal_grades (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(12) NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL,
    description VARCHAR(500) NULL,
    score DECIMAL(5,2) NOT NULL,
    colour CHAR(7) NOT NULL DEFAULT '#168B7A',
    display_order SMALLINT NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_appraisal_grades_active (active, display_order, id),
    CONSTRAINT fk_hub_appraisal_grade_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_appraisal_grade_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_appraisal_criteria (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(1000) NULL,
    display_order SMALLINT NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_appraisal_criteria_active (active, display_order, id),
    CONSTRAINT fk_hub_appraisal_criterion_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_appraisal_criterion_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_appraisals (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    subject_user_id BIGINT UNSIGNED NULL,
    subject_name VARCHAR(255) NOT NULL,
    subject_username VARCHAR(128) NOT NULL,
    subject_position VARCHAR(100) NOT NULL,
    reviewer_user_id BIGINT UNSIGNED NULL,
    reviewer_name VARCHAR(255) NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    meeting_at DATETIME NULL,
    meeting_reminder_offsets VARCHAR(255) NOT NULL DEFAULT '[]',
    status VARCHAR(24) NOT NULL DEFAULT 'draft',
    overall_grade_id SMALLINT UNSIGNED NULL,
    overall_grade_code VARCHAR(12) NULL,
    overall_grade_name VARCHAR(80) NULL,
    overall_grade_colour CHAR(7) NULL,
    overall_grade_score DECIMAL(5,2) NULL,
    summary MEDIUMTEXT NULL,
    achievements MEDIUMTEXT NULL,
    development_needs MEDIUMTEXT NULL,
    private_notes MEDIUMTEXT NULL,
    employee_comment MEDIUMTEXT NULL,
    employee_responded_at DATETIME NULL,
    employee_acknowledged_at DATETIME NULL,
    shared_at DATETIME NULL,
    finalised_at DATETIME NULL,
    archived_at DATETIME NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_appraisals_subject_period (subject_user_id, period_start, status, id),
    INDEX idx_hub_appraisals_reviewer_status (reviewer_user_id, status, updated_at, id),
    INDEX idx_hub_appraisals_period (period_start, period_end, status),
    CONSTRAINT fk_hub_appraisal_subject FOREIGN KEY (subject_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_appraisal_reviewer FOREIGN KEY (reviewer_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_appraisal_overall_grade FOREIGN KEY (overall_grade_id) REFERENCES hub_appraisal_grades(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_appraisal_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_appraisal_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_appraisals
    ADD COLUMN IF NOT EXISTS meeting_reminder_offsets VARCHAR(255) NOT NULL DEFAULT '[]' AFTER meeting_at;

-- Each chosen lead time creates one pending delivery per participant. Sent rows
-- remain as history, while edits cancel and recreate only unsent reminders.
CREATE TABLE IF NOT EXISTS hub_appraisal_meeting_reminders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    appraisal_id BIGINT UNSIGNED NOT NULL,
    recipient_user_id BIGINT UNSIGNED NOT NULL,
    meeting_at DATETIME NOT NULL,
    offset_minutes INT UNSIGNED NOT NULL,
    send_at DATETIME NOT NULL,
    sent_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_appraisal_reminder (appraisal_id, recipient_user_id, meeting_at, offset_minutes),
    INDEX idx_hub_appraisal_reminder_due (sent_at, send_at, id),
    CONSTRAINT fk_hub_appraisal_reminder_parent FOREIGN KEY (appraisal_id) REFERENCES hub_appraisals(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_appraisal_reminder_recipient FOREIGN KEY (recipient_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_appraisal_preparation_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    appraisal_id BIGINT UNSIGNED NOT NULL,
    dialogue TEXT NOT NULL,
    possible_answer TEXT NULL,
    display_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_appraisal_preparation (appraisal_id, display_order, id),
    CONSTRAINT fk_hub_appraisal_preparation_parent FOREIGN KEY (appraisal_id) REFERENCES hub_appraisals(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reusable interview questions are deliberately separate from the test bank.
-- An appraisal keeps a snapshot, so edits or deletion of a bank question
-- never rewrite a meeting's original wording, options or saved response.
CREATE TABLE IF NOT EXISTS hub_appraisal_interview_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    display_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_appraisal_interview_category_name (name),
    INDEX idx_hub_appraisal_interview_category_order (display_order, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_appraisal_interview_bank (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    category_id BIGINT UNSIGNED NULL,
    prompt TEXT NOT NULL,
    answer_type VARCHAR(16) NOT NULL,
    options_json TEXT NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    display_order INT NOT NULL DEFAULT 0,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_appraisal_interview_bank_order (active, display_order, id),
    CONSTRAINT fk_hub_appraisal_interview_bank_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_appraisal_interview_bank_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_appraisal_interview_bank
    ADD COLUMN IF NOT EXISTS category_id BIGINT UNSIGNED NULL AFTER id;

CREATE TABLE IF NOT EXISTS hub_appraisal_interview_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    appraisal_id BIGINT UNSIGNED NOT NULL,
    bank_question_id BIGINT UNSIGNED NULL,
    prompt TEXT NOT NULL,
    answer_type VARCHAR(16) NOT NULL,
    options_json TEXT NOT NULL,
    response_json TEXT NULL,
    display_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_appraisal_interview_bank_choice (appraisal_id, bank_question_id),
    INDEX idx_hub_appraisal_interview_items (appraisal_id, display_order, id),
    CONSTRAINT fk_hub_appraisal_interview_parent FOREIGN KEY (appraisal_id) REFERENCES hub_appraisals(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_appraisal_interview_bank_question FOREIGN KEY (bank_question_id) REFERENCES hub_appraisal_interview_bank(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_appraisal_ratings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    appraisal_id BIGINT UNSIGNED NOT NULL,
    criterion_id BIGINT UNSIGNED NULL,
    grade_id SMALLINT UNSIGNED NULL,
    criterion_name VARCHAR(120) NOT NULL,
    criterion_description VARCHAR(1000) NULL,
    grade_code VARCHAR(12) NULL,
    grade_name VARCHAR(80) NULL,
    grade_colour CHAR(7) NULL,
    grade_score DECIMAL(5,2) NULL,
    manager_comment MEDIUMTEXT NULL,
    display_order SMALLINT NOT NULL DEFAULT 0,
    INDEX idx_hub_appraisal_rating_appraisal (appraisal_id, display_order, id),
    CONSTRAINT fk_hub_appraisal_rating_parent FOREIGN KEY (appraisal_id) REFERENCES hub_appraisals(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_appraisal_rating_criterion FOREIGN KEY (criterion_id) REFERENCES hub_appraisal_criteria(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_appraisal_rating_grade FOREIGN KEY (grade_id) REFERENCES hub_appraisal_grades(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_appraisal_objectives (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    appraisal_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    description MEDIUMTEXT NULL,
    success_measure MEDIUMTEXT NULL,
    due_date DATE NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'planned',
    employee_update MEDIUMTEXT NULL,
    display_order SMALLINT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_appraisal_objective_parent (appraisal_id, display_order, id),
    INDEX idx_hub_appraisal_objective_due (due_date, status),
    CONSTRAINT fk_hub_appraisal_objective_parent FOREIGN KEY (appraisal_id) REFERENCES hub_appraisals(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_appraisal_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    appraisal_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    actor_name VARCHAR(255) NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    message VARCHAR(1000) NOT NULL,
    old_value VARCHAR(500) NULL,
    new_value VARCHAR(500) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_appraisal_event_parent (appraisal_id, created_at, id),
    CONSTRAINT fk_hub_appraisal_event_parent FOREIGN KEY (appraisal_id) REFERENCES hub_appraisals(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_appraisal_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hub_appraisal_grades
    (code, name, description, score, colour, display_order)
VALUES
    ('A+', 'Exceptional (higher band)', 'Performance at the very top of the exceptional band.', 5.33, '#0F6E5E', 5),
    ('A', 'Exceptional', 'Consistently performs well beyond the expectations of the role.', 5.00, '#137A68', 10),
    ('A-', 'Exceptional (lower band)', 'Exceptional performance with some room to strengthen consistency.', 4.67, '#379985', 15),
    ('B+', 'Exceeds expectations (higher band)', 'Strongly exceeds the standard expected for the role.', 4.33, '#236F9A', 16),
    ('B', 'Exceeds expectations', 'Frequently delivers above the standard expected for the role.', 4.00, '#2F7FAD', 20),
    ('B-', 'Exceeds expectations (lower band)', 'Exceeds expectations, though less consistently across the role.', 3.67, '#5696BA', 25),
    ('C+', 'Meets expectations (higher band)', 'Reliably meets expectations and often shows additional strengths.', 3.33, '#536F88', 26),
    ('C', 'Meets expectations', 'Dependably meets the requirements and standards of the role.', 3.00, '#6E7F91', 30),
    ('C-', 'Meets expectations (lower band)', 'Meets core requirements with some areas to improve.', 2.67, '#8796A4', 35),
    ('D+', 'Development required (higher band)', 'Development is needed in a limited number of important areas.', 2.33, '#BA7515', 36),
    ('D', 'Development required', 'Some important requirements need focused development and support.', 2.00, '#D58A20', 40),
    ('D-', 'Development required (lower band)', 'Significant development is needed to meet role requirements.', 1.67, '#DE9F45', 45),
    ('E', 'Unsatisfactory', 'Performance is currently below the required standard.', 1.00, '#C64E4E', 50);

INSERT IGNORE INTO hub_appraisal_criteria
    (name, description, display_order)
SELECT source.name, source.description, source.display_order
FROM (
    SELECT 'Role knowledge & competence' AS name, 'Knowledge, judgement and practical capability in the role.' AS description, 10 AS display_order
    UNION ALL SELECT 'Quality & accuracy', 'The standard, completeness and accuracy of work produced.', 20
    UNION ALL SELECT 'Reliability & attendance', 'Dependability, attendance, punctuality and ownership of commitments.', 30
    UNION ALL SELECT 'Communication & teamwork', 'Clear communication, cooperation and contribution to the wider team.', 40
    UNION ALL SELECT 'Initiative & development', 'Initiative, adaptability, learning and continuing professional development.', 50
    UNION ALL SELECT 'Safety & compliance', 'Safe working, policy compliance and responsible risk awareness.', 60
) AS source
WHERE NOT EXISTS (
    SELECT 1 FROM hub_appraisal_criteria existing
    WHERE LOWER(TRIM(existing.name)) = LOWER(TRIM(source.name))
);

INSERT IGNORE INTO hub_live_revisions (channel, revision) VALUES ('appraisals', 0);

-- Shared files and reference notes.
CREATE TABLE IF NOT EXISTS hub_schematic_sets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    archive_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    imported_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    archived_at DATETIME NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_schematic_archive (archive_sha256),
    INDEX idx_schematic_set_status (archived_at, name),
    CONSTRAINT fk_schematic_set_importer FOREIGN KEY (imported_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_schematic_sheets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    set_id BIGINT UNSIGNED NOT NULL,
    sort_order INT UNSIGNED NOT NULL,
    name VARCHAR(180) NOT NULL,
    width SMALLINT UNSIGNED NOT NULL,
    height SMALLINT UNSIGNED NOT NULL,
    png MEDIUMBLOB NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_schematic_sheet_order (set_id, sort_order),
    CONSTRAINT fk_schematic_sheet_set FOREIGN KEY (set_id) REFERENCES hub_schematic_sets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_schematic_sets
    MODIFY COLUMN archive_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL;

ALTER TABLE hub_schematic_sheets
    MODIFY COLUMN sort_order INT UNSIGNED NOT NULL,
    ADD COLUMN IF NOT EXISTS version INT UNSIGNED NOT NULL DEFAULT 1 AFTER png;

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

CREATE TABLE IF NOT EXISTS hub_schematic_annotations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    sheet_id BIGINT UNSIGNED NOT NULL,
    kind ENUM('crosshair', 'oval', 'polygon') NOT NULL,
    label VARCHAR(120) NOT NULL DEFAULT '',
    colour CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    opacity DECIMAL(4,3) UNSIGNED NOT NULL,
    border_width DECIMAL(5,2) UNSIGNED NOT NULL,
    geometry_json JSON NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    INDEX idx_schematic_annotation_sheet (sheet_id, deleted_at, id),
    CONSTRAINT fk_schematic_annotation_sheet FOREIGN KEY (sheet_id) REFERENCES hub_schematic_sheets(id) ON DELETE CASCADE,
    CONSTRAINT fk_schematic_annotation_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_schematic_annotation_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_schematic_annotations
    ADD COLUMN IF NOT EXISTS area VARCHAR(120) NOT NULL DEFAULT '' AFTER label;

ALTER TABLE hub_schematic_annotations
    ADD COLUMN IF NOT EXISTS secondary_area VARCHAR(120) NOT NULL DEFAULT '' AFTER area;

CREATE TABLE IF NOT EXISTS hub_schematic_annotation_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    set_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(80) NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_schematic_category_name (set_id, name),
    CONSTRAINT fk_schematic_category_set FOREIGN KEY (set_id) REFERENCES hub_schematic_sets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_schematic_annotations
    ADD COLUMN IF NOT EXISTS category_id BIGINT UNSIGNED NULL AFTER secondary_area,
    ADD INDEX IF NOT EXISTS idx_schematic_annotation_category (category_id);

SET @schematic_category_fk = IF(EXISTS (
    SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'hub_schematic_annotations'
      AND CONSTRAINT_NAME = 'fk_schematic_annotation_category'
), 'DO 0', 'ALTER TABLE hub_schematic_annotations ADD CONSTRAINT fk_schematic_annotation_category FOREIGN KEY (category_id) REFERENCES hub_schematic_annotation_categories(id) ON DELETE SET NULL');
PREPARE schematic_category_fk FROM @schematic_category_fk;
EXECUTE schematic_category_fk;
DEALLOCATE PREPARE schematic_category_fk;

CREATE TABLE IF NOT EXISTS hub_schematic_last_seen (
    set_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    annotation_id BIGINT UNSIGNED NOT NULL,
    marked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_schematic_last_seen_set FOREIGN KEY (set_id) REFERENCES hub_schematic_sets(id) ON DELETE CASCADE,
    CONSTRAINT fk_schematic_last_seen_annotation FOREIGN KEY (annotation_id) REFERENCES hub_schematic_annotations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_dossier_entries (

    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    entry_type ENUM('abbreviation', 'reference') NOT NULL,
    title VARCHAR(160) NOT NULL,
    expansion VARCHAR(200) NULL,
    body TEXT NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    archived_at TIMESTAMP NULL DEFAULT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    INDEX idx_dossier_archive_title (archived_at, title, id),
    INDEX idx_dossier_section_title (entry_type, archived_at, title, id),
    CONSTRAINT fk_dossier_creator FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_dossier_editor FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_dossier_entry_types (
    type_key VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    name VARCHAR(64) NOT NULL,
    icon_name VARCHAR(80) NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_dossier_entry_type_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_dossier_entry_types
    ADD COLUMN IF NOT EXISTS fields_json JSON NULL;

ALTER TABLE hub_dossier_entries
    ADD COLUMN IF NOT EXISTS field_values_json JSON NULL,
    ADD COLUMN IF NOT EXISTS field_search MEDIUMTEXT NULL;

INSERT IGNORE INTO hub_dossier_entry_types (type_key, name, icon_name) VALUES
    ('abbreviation', 'Abbreviation', 'text-aa'),
    ('reference', 'Reference note', 'file-text'),
    ('section', 'Section', 'folder-open');

SET @erc_dossier_type_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hub_dossier_entries'
        AND COLUMN_NAME = 'entry_type' AND DATA_TYPE = 'enum'
), 'ALTER TABLE hub_dossier_entries MODIFY COLUMN entry_type VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL', 'DO 0');
PREPARE erc_dossier_type_upgrade FROM @erc_dossier_type_sql;
EXECUTE erc_dossier_type_upgrade;
DEALLOCATE PREPARE erc_dossier_type_upgrade;

ALTER TABLE hub_dossier_entries
    ADD COLUMN IF NOT EXISTS parent_id BIGINT UNSIGNED NULL AFTER id,
    ADD COLUMN IF NOT EXISTS is_tab TINYINT(1) NOT NULL DEFAULT 1 AFTER parent_id,
    ADD COLUMN IF NOT EXISTS is_dossier TINYINT(1) NOT NULL DEFAULT 0 AFTER is_tab,
    ADD INDEX IF NOT EXISTS idx_dossier_parent_title (parent_id, archived_at, title, id);

SET @erc_dossier_type_fk_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'hub_dossier_entries' AND CONSTRAINT_NAME = 'fk_dossier_entry_type'
), 'DO 0', 'ALTER TABLE hub_dossier_entries ADD CONSTRAINT fk_dossier_entry_type FOREIGN KEY (entry_type) REFERENCES hub_dossier_entry_types (type_key)');
PREPARE erc_dossier_type_fk FROM @erc_dossier_type_fk_sql;
EXECUTE erc_dossier_type_fk;
DEALLOCATE PREPARE erc_dossier_type_fk;

SET @erc_dossier_parent_fk_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'hub_dossier_entries' AND CONSTRAINT_NAME = 'fk_dossier_parent'
), 'DO 0', 'ALTER TABLE hub_dossier_entries ADD CONSTRAINT fk_dossier_parent FOREIGN KEY (parent_id) REFERENCES hub_dossier_entries (id)');
PREPARE erc_dossier_parent_fk FROM @erc_dossier_parent_fk_sql;
EXECUTE erc_dossier_parent_fk;
DEALLOCATE PREPARE erc_dossier_parent_fk;

-- Shared wording cards. Current cards stay compact while immutable versions
-- retain earlier wording for recovery and per-user favourites stay private.
CREATE TABLE IF NOT EXISTS hub_wording_templates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(120) NOT NULL,
    purpose VARCHAR(240) NULL,
    content LONGTEXT NOT NULL,
    category VARCHAR(60) NOT NULL DEFAULT 'General',
    sort_order INT NOT NULL DEFAULT 0,
    colour CHAR(7) NOT NULL DEFAULT '#168B7A',
    tags_json TEXT NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'active',
    owner_user_id BIGINT UNSIGNED NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    use_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_used_at TIMESTAMP NULL,
    last_used_by_user_id BIGINT UNSIGNED NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_wording_status_category (status, category, updated_at, id),
    INDEX idx_hub_wording_owner (owner_user_id, status, id),
    CONSTRAINT fk_hub_wording_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_wording_last_user FOREIGN KEY (last_used_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_wording_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_wording_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_wording_templates
    ADD COLUMN IF NOT EXISTS sort_order INT NOT NULL DEFAULT 0 AFTER category;

CREATE TABLE IF NOT EXISTS hub_wording_template_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(60) NOT NULL,
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 0,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_wording_category_name (name),
    INDEX idx_hub_wording_category_order (sort_order, id),
    CONSTRAINT fk_hub_wording_category_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_wording_template_categories
    ADD COLUMN IF NOT EXISTS is_default TINYINT(1) NOT NULL DEFAULT 0 AFTER name;

INSERT INTO hub_wording_template_categories (name, sort_order, is_default)
SELECT 'General', 100, 1
WHERE NOT EXISTS (
    SELECT 1 FROM hub_wording_template_categories WHERE is_default = 1
)
ON DUPLICATE KEY UPDATE is_default = 1;

INSERT IGNORE INTO hub_wording_template_categories (name, sort_order)
SELECT category, 200 FROM hub_wording_templates GROUP BY category;

CREATE TABLE IF NOT EXISTS hub_wording_template_versions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    template_id BIGINT UNSIGNED NOT NULL,
    version_no INT UNSIGNED NOT NULL,
    title VARCHAR(120) NOT NULL,
    purpose VARCHAR(240) NULL,
    content LONGTEXT NOT NULL,
    category VARCHAR(60) NOT NULL,
    colour CHAR(7) NOT NULL,
    tags_json TEXT NOT NULL,
    change_summary VARCHAR(180) NOT NULL,
    editor_user_id BIGINT UNSIGNED NULL,
    editor_name VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_wording_version (template_id, version_no),
    INDEX idx_hub_wording_version_created (template_id, created_at, id),
    CONSTRAINT fk_hub_wording_version_parent FOREIGN KEY (template_id) REFERENCES hub_wording_templates(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_wording_version_editor FOREIGN KEY (editor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_wording_template_favourites (
    template_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (template_id, user_id),
    INDEX idx_hub_wording_favourite_user (user_id, created_at, template_id),
    CONSTRAINT fk_hub_wording_favourite_template FOREIGN KEY (template_id) REFERENCES hub_wording_templates(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_wording_favourite_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hub_live_revisions (channel, revision) VALUES ('templates', 0);

-- Incident reports. Revisions preserve every saved version, while the
-- monthly UK school summary is calculated from published school records.
CREATE TABLE IF NOT EXISTS hub_report_categories (
    code VARCHAR(40) NOT NULL PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    region VARCHAR(8) NOT NULL DEFAULT 'general',
    school_related TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_report_categories
    ADD COLUMN IF NOT EXISTS region VARCHAR(8) NOT NULL DEFAULT 'general' AFTER name;

INSERT IGNORE INTO hub_report_categories (code, name, region, school_related, sort_order) VALUES
    ('uk', 'UK Schools', 'uk', 1, 0),
    ('non_uk', 'Non-UK Schools', 'non_uk', 1, 1),
    ('general', 'General incidents', 'general', 0, 2);

CREATE TABLE IF NOT EXISTS hub_school_reports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    legacy_source_key VARCHAR(64) NULL,
    legacy_source_path VARCHAR(500) NULL,
    category_code VARCHAR(40) NOT NULL DEFAULT 'uk',
    region VARCHAR(8) NOT NULL,
    country VARCHAR(100) NOT NULL,
    incident_date DATE NOT NULL,
    source_name VARCHAR(255) NOT NULL DEFAULT '',
    source_url VARCHAR(1000) NOT NULL DEFAULT '',
    incident_title VARCHAR(255) NOT NULL DEFAULT '',
    local_time VARCHAR(80) NOT NULL DEFAULT '',
    uk_time VARCHAR(80) NOT NULL DEFAULT '',
    source_date_time VARCHAR(120) NOT NULL DEFAULT '',
    lockdown_type VARCHAR(40) NOT NULL DEFAULT '',
    primary_incident_type VARCHAR(40) NOT NULL DEFAULT '',
    school_phase VARCHAR(24) NOT NULL DEFAULT '',
    incident_types_json TEXT NOT NULL,
    schools_json LONGTEXT NOT NULL,
    casualties_amount INT UNSIGNED NOT NULL DEFAULT 0,
    casualties_injured INT UNSIGNED NOT NULL DEFAULT 0,
    casualties_dead INT UNSIGNED NOT NULL DEFAULT 0,
    police_reported VARCHAR(120) NOT NULL DEFAULT '',
    police_arrived VARCHAR(120) NOT NULL DEFAULT '',
    incident_report LONGTEXT NOT NULL,
    updates_json LONGTEXT NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'draft',
    version_no INT UNSIGNED NOT NULL DEFAULT 1,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_school_reports_month (region, incident_date, status, id),
    INDEX idx_hub_school_reports_updated (updated_at, id),
    UNIQUE KEY uq_hub_school_report_legacy_source (legacy_source_key),
    CONSTRAINT fk_hub_school_report_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_school_report_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_school_reports
    ADD COLUMN IF NOT EXISTS legacy_source_key VARCHAR(64) NULL AFTER id,
    ADD COLUMN IF NOT EXISTS legacy_source_path VARCHAR(500) NULL AFTER legacy_source_key,
    ADD COLUMN IF NOT EXISTS category_code VARCHAR(40) NOT NULL DEFAULT 'uk' AFTER id,
    ADD COLUMN IF NOT EXISTS primary_incident_type VARCHAR(40) NOT NULL DEFAULT '' AFTER lockdown_type,
    ADD COLUMN IF NOT EXISTS school_phase VARCHAR(24) NOT NULL DEFAULT '' AFTER primary_incident_type,
    ADD UNIQUE INDEX IF NOT EXISTS uq_hub_school_report_legacy_source (legacy_source_key);

UPDATE hub_school_reports SET category_code = CASE WHEN region = 'non_uk' THEN 'non_uk' ELSE 'uk' END
    WHERE category_code IN ('uk', 'school') AND region IN ('uk', 'non_uk');

CREATE TABLE IF NOT EXISTS hub_school_report_versions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    report_id BIGINT UNSIGNED NOT NULL,
    version_no INT UNSIGNED NOT NULL,
    snapshot_json LONGTEXT NOT NULL,
    editor_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_school_report_version (report_id, version_no),
    CONSTRAINT fk_hub_school_version_report FOREIGN KEY (report_id) REFERENCES hub_school_reports(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_school_version_editor FOREIGN KEY (editor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hub_live_revisions (channel, revision) VALUES ('school-reports', 0);
INSERT IGNORE INTO hub_live_revisions (channel, revision) VALUES ('countries', 0);

CREATE TABLE IF NOT EXISTS hub_sentryp_tracker_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    group_name VARCHAR(240) NULL,
    school_name VARCHAR(240) NULL,
    destination VARCHAR(500) NULL,
    country VARCHAR(160) NULL,
    start_date DATE NOT NULL,
    start_time TIME NULL,
    end_date DATE NOT NULL,
    end_time TIME NULL,
    finished TINYINT(1) NOT NULL DEFAULT 0,
    tracking_url VARCHAR(1500) NULL,
    leader_name VARCHAR(240) NULL,
    leader_email VARCHAR(255) NULL,
    leader_phone VARCHAR(100) NULL,
    staff_count INT UNSIGNED NULL,
    student_count INT UNSIGNED NULL,
    details_json MEDIUMTEXT NULL,
    notes TEXT NULL,
    source_key VARCHAR(180) NULL,
    source_sheet VARCHAR(80) NULL,
    source_row INT UNSIGNED NULL,
    source_values_json MEDIUMTEXT NULL,
    import_warnings_json TEXT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    deleted_at DATETIME NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hub_sentryp_source (source_key),
    INDEX idx_hub_sentryp_dates (deleted_at, start_date, end_date),
    INDEX idx_hub_sentryp_open (finished, deleted_at, end_date),
    CONSTRAINT fk_hub_sentryp_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_sentryp_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_sentryp_tracker_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    entry_id BIGINT UNSIGNED NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    action VARCHAR(30) NOT NULL,
    summary VARCHAR(500) NOT NULL,
    changes_json MEDIUMTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_sentryp_event (entry_id, id),
    CONSTRAINT fk_hub_sentryp_event_entry FOREIGN KEY (entry_id) REFERENCES hub_sentryp_tracker_entries(id) ON DELETE RESTRICT,
    CONSTRAINT fk_hub_sentryp_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_sentryp_tracker_codes (
    code VARCHAR(16) NOT NULL PRIMARY KEY,
    description VARCHAR(500) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    version INT UNSIGNED NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hub_live_revisions (channel, revision) VALUES ('sentryp-tracker', 0);

CREATE TABLE IF NOT EXISTS hub_event_calendar_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    color CHAR(7) NOT NULL DEFAULT '#E8F4F1',
    text_color CHAR(7) NOT NULL DEFAULT '#174F49',
    active TINYINT(1) NOT NULL DEFAULT 1,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_hub_event_category_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_event_calendar_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    rota_title VARCHAR(200) NULL,
    description TEXT NOT NULL,
    text_format_json TEXT NULL,
    location VARCHAR(300) NOT NULL DEFAULT '',
    category_id BIGINT UNSIGNED NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    start_time TIME NULL,
    end_time TIME NULL,
    all_day TINYINT(1) NOT NULL DEFAULT 1,
    status VARCHAR(20) NOT NULL DEFAULT 'confirmed',
    repeat_rule VARCHAR(15) NOT NULL DEFAULT 'none',
    repeat_until DATE NULL,
    repeat_weekend_direction VARCHAR(8) NULL,
    repeat_weekend_weekday TINYINT UNSIGNED NULL,
    repeat_move_for VARCHAR(26) NULL,
    repeat_missing_date_direction VARCHAR(8) NULL,
    linked_rota TINYINT(1) NOT NULL DEFAULT 0,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    deleted_at DATETIME NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_event_dates (deleted_at, start_date, end_date),
    INDEX idx_hub_event_repeats (repeat_until),
    INDEX idx_hub_event_rota (linked_rota, deleted_at, start_date),
    CONSTRAINT fk_hub_event_category FOREIGN KEY (category_id) REFERENCES hub_event_calendar_categories(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_event_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_event_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_event_calendar_events
    ADD COLUMN IF NOT EXISTS text_format_json TEXT NULL AFTER description,
    ADD COLUMN IF NOT EXISTS rota_title VARCHAR(200) NULL AFTER title,
    ADD COLUMN IF NOT EXISTS repeat_weekend_direction VARCHAR(8) NULL AFTER repeat_until,
    ADD COLUMN IF NOT EXISTS repeat_weekend_weekday TINYINT UNSIGNED NULL AFTER repeat_weekend_direction,
    ADD COLUMN IF NOT EXISTS repeat_move_for VARCHAR(26) NULL AFTER repeat_weekend_weekday,
    ADD COLUMN IF NOT EXISTS repeat_missing_date_direction VARCHAR(8) NULL;

CREATE TABLE IF NOT EXISTS hub_event_calendar_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    event_id BIGINT UNSIGNED NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    action VARCHAR(30) NOT NULL,
    summary VARCHAR(500) NOT NULL,
    changes_json MEDIUMTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_event_history (event_id, id),
    CONSTRAINT fk_hub_event_history_event FOREIGN KEY (event_id) REFERENCES hub_event_calendar_events(id) ON DELETE RESTRICT,
    CONSTRAINT fk_hub_event_history_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hub_event_calendar_categories (id,name,color,text_color) VALUES
    (1,'General','#E8F4F1','#174F49'), (2,'Meeting','#E7EFFB','#254B7B'),
    (3,'Training','#F0E9FA','#66438B'), (4,'Operational','#FFF0D3','#805407');
INSERT IGNORE INTO hub_live_revisions (channel,revision) VALUES ('event-calendar',0);

ALTER TABLE hub_call_logs
    ADD COLUMN IF NOT EXISTS revision INT UNSIGNED NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS deleted_by_user_id BIGINT UNSIGNED NULL,
    ADD INDEX IF NOT EXISTS idx_hub_call_deleted_month (deleted_at, received_at);

ALTER TABLE hub_it_faults
    ADD COLUMN IF NOT EXISTS revision INT UNSIGNED NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS deleted_by_user_id BIGINT UNSIGNED NULL,
    ADD INDEX IF NOT EXISTS idx_hub_it_deleted_month (deleted_at, created_at);

CREATE TABLE IF NOT EXISTS hub_development_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    product VARCHAR(30) NOT NULL DEFAULT 'hub',
    kind VARCHAR(20) NOT NULL DEFAULT 'bug',
    priority VARCHAR(20) NOT NULL DEFAULT 'normal',
    status VARCHAR(20) NOT NULL DEFAULT 'new',
    affected_area VARCHAR(160) NOT NULL DEFAULT '',
    description MEDIUMTEXT NOT NULL,
    expected_result TEXT NOT NULL,
    reproduce_steps TEXT NOT NULL,
    reference_url VARCHAR(1000) NOT NULL DEFAULT '',
    checklist_json MEDIUMTEXT NOT NULL,
    requested_by_user_id BIGINT UNSIGNED NULL,
    assigned_to_user_id BIGINT UNSIGNED NULL,
    target_date DATE NULL,
    completed_at DATETIME NULL,
    archived_at DATETIME NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_development_queue (archived_at, status, created_at, id),
    INDEX idx_hub_development_product (product, kind),
    INDEX idx_hub_development_requester (requested_by_user_id),
    INDEX idx_hub_development_assignee (assigned_to_user_id),
    CONSTRAINT fk_hub_development_requester FOREIGN KEY (requested_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_development_assignee FOREIGN KEY (assigned_to_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_development_activity (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    entry_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    kind VARCHAR(20) NOT NULL,
    body TEXT NOT NULL,
    changes_json MEDIUMTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_development_activity (entry_id, id),
    CONSTRAINT fk_hub_development_activity_entry FOREIGN KEY (entry_id) REFERENCES hub_development_entries(id) ON DELETE RESTRICT,
    CONSTRAINT fk_hub_development_activity_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hub_live_revisions (channel,revision) VALUES ('development-tracker',0);

CREATE TABLE IF NOT EXISTS hub_employee_shifts (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    shift_code VARCHAR(20) NOT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    updated_by_user_id BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL,
    CONSTRAINT fk_employee_shift_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_employee_shift_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_employee_shift_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(40) NOT NULL,
    previous_json MEDIUMTEXT NOT NULL,
    current_json MEDIUMTEXT NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    actor_name VARCHAR(160) NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_employee_shift_audit (user_id,id),
    CONSTRAINT fk_employee_shift_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_employee_shift_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_leave_shift_snapshots (
    request_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    shift_code VARCHAR(20) NULL,
    minutes_per_shift SMALLINT UNSIGNED NULL,
    includes_weekends TINYINT(1) NOT NULL,
    shift_revision INT UNSIGNED NOT NULL,
    captured_at DATETIME NOT NULL,
    CONSTRAINT fk_leave_shift_snapshot_request FOREIGN KEY (request_id) REFERENCES hub_leave_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_sentryp_trip_data_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    category VARCHAR(32) NOT NULL,
    subcategory VARCHAR(120) NULL,
    country VARCHAR(120) NULL,
    label VARCHAR(180) NOT NULL,
    details TEXT NOT NULL,
    phone VARCHAR(120) NULL,
    email VARCHAR(254) NULL,
    website VARCHAR(1500) NULL,
    address TEXT NULL,
    notes TEXT NULL,
    version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    source_key VARCHAR(160) NULL,
    source_sheet VARCHAR(80) NULL,
    source_cell VARCHAR(40) NULL,
    source_group VARCHAR(160) NULL,
    source_values_json LONGTEXT NULL,
    import_warnings_json TEXT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    deleted_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY uq_sentryp_trip_data_source (source_key),
    INDEX idx_sentryp_trip_data_directory (deleted_at, category, country),
    CONSTRAINT fk_trip_data_created_by FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_trip_data_updated_by FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_trip_data_deleted_by FOREIGN KEY (deleted_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_sentryp_trip_data_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    entry_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    action VARCHAR(32) NOT NULL,
    changes_json LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_trip_data_history (entry_id, id),
    CONSTRAINT fk_trip_data_event_entry FOREIGN KEY (entry_id) REFERENCES hub_sentryp_trip_data_entries(id) ON DELETE CASCADE,
    CONSTRAINT fk_trip_data_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Daily Tasks. A recurring rule is a dated instruction for selected working shifts.
CREATE TABLE IF NOT EXISTS hub_daily_task_rules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(160) NOT NULL,
    instructions VARCHAR(2000) NOT NULL DEFAULT '',
    shift_type_id SMALLINT UNSIGNED NOT NULL,
    starts_on DATE NOT NULL,
    ends_on DATE NULL,
    cancelled_at DATETIME NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    INDEX idx_daily_task_rules_dates (starts_on, ends_on, cancelled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_daily_task_rules
    ADD COLUMN IF NOT EXISTS schedule_json TEXT NULL,
    ADD COLUMN IF NOT EXISTS previous_rule_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS previous_ends_on DATE NULL,
    ADD COLUMN IF NOT EXISTS link_url VARCHAR(2048) NULL,
    ADD COLUMN IF NOT EXISTS link_new_tab TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS instructions_format_json TEXT NULL,
    MODIFY COLUMN shift_type_id SMALLINT UNSIGNED NULL;

-- Keep the assignee and Rota slot as a snapshot when shifts are edited or removed.
CREATE TABLE IF NOT EXISTS hub_daily_tasks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    rule_id BIGINT UNSIGNED NULL,
    staff_id BIGINT UNSIGNED NOT NULL,
    shift_date DATE NOT NULL,
    shift_type_id SMALLINT UNSIGNED NOT NULL,
    shift_code VARCHAR(12) NOT NULL,
    shift_name VARCHAR(80) NOT NULL,
    assignee_user_id BIGINT UNSIGNED NOT NULL,
    assignee_name VARCHAR(255) NOT NULL,
    title VARCHAR(160) NOT NULL,
    instructions VARCHAR(2000) NOT NULL DEFAULT '',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    cancelled_at DATETIME NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_daily_task_occurrence (rule_id, staff_id, shift_date, assignee_user_id),
    INDEX idx_daily_tasks_date (shift_date, id),
    INDEX idx_daily_tasks_assignee (assignee_user_id, shift_date),
    CONSTRAINT fk_daily_task_rule FOREIGN KEY (rule_id) REFERENCES hub_daily_task_rules(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Shared tasks use the shift date and type for their assignment.
ALTER TABLE hub_daily_tasks
    MODIFY COLUMN staff_id BIGINT UNSIGNED NULL,
    MODIFY COLUMN assignee_user_id BIGINT UNSIGNED NULL,
    MODIFY COLUMN assignee_name VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS completed_by_user_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS completed_by_name VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS shared_shift_type_id SMALLINT UNSIGNED
        GENERATED ALWAYS AS (CASE WHEN assignee_user_id IS NULL THEN shift_type_id END) VIRTUAL,
    ADD UNIQUE KEY IF NOT EXISTS uq_daily_task_shared_occurrence (rule_id, shift_date, shared_shift_type_id);

ALTER TABLE hub_daily_tasks
    ADD COLUMN IF NOT EXISTS skipped_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS skipped_by_user_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS skipped_by_name VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS link_url VARCHAR(2048) NULL,
    ADD COLUMN IF NOT EXISTS link_new_tab TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS instructions_format_json TEXT NULL;

ALTER TABLE hub_daily_tasks ADD COLUMN IF NOT EXISTS work_shift_type VARCHAR(8) NULL;

-- A discrepancy belongs to one recorded completion or skip.
CREATE TABLE IF NOT EXISTS hub_daily_task_discrepancies (
    task_id BIGINT UNSIGNED NOT NULL,
    outcome_version INT UNSIGNED NOT NULL,
    outcome VARCHAR(12) NOT NULL,
    outcome_at DATETIME NOT NULL,
    recipient_user_id BIGINT UNSIGNED NULL,
    flagged_by_user_id BIGINT UNSIGNED NOT NULL,
    flagged_by_name VARCHAR(255) NOT NULL,
    flagged_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    note VARCHAR(500) NOT NULL DEFAULT '',
    PRIMARY KEY (task_id, outcome_version),
    CONSTRAINT fk_daily_task_discrepancy_task FOREIGN KEY (task_id) REFERENCES hub_daily_tasks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One receipt per Team Tasks submission, committed with its assignments.
CREATE TABLE IF NOT EXISTS hub_daily_task_assignment_requests (
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    request_key CHAR(36) NOT NULL,
    payload_hash CHAR(64) NOT NULL,
    PRIMARY KEY (created_by_user_id, request_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

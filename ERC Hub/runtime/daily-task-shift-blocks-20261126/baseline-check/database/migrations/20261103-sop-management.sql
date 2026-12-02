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

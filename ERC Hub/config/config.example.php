<?php

declare(strict_types=1);

return [
    'app' => [
        'name' => 'ERC Hub',
        'url' => 'http://127.0.0.1:8080',
        'base_path' => '',
        'timezone' => 'Europe/London',
        'debug' => false,
    ],
    'database' => [
        'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=erc_tools;charset=utf8mb4',
        'username' => 'erc_hub',
        'password' => 'replace-me',
    ],
    'session' => [
        'name' => 'erc_hub_session',
        'lifetime_seconds' => 43200,
        'save_path' => dirname(__DIR__) . '/var/sessions',
    ],
    'messages' => [
        // Keep private images outside the public release so deployments cannot
        // expose or remove them. The repository supplies the same safe defaults
        // when these optional settings are absent from an existing config file.
        'image_upload_path' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erc-hub-message-images',
        'image_max_bytes' => 5 * 1024 * 1024,
        'image_lifetime_seconds' => 2 * 24 * 60 * 60,
    ],
    'notices' => [
        // Persistent uploads live outside the deployable web root.
        'attachment_path' => DIRECTORY_SEPARATOR === '/' ? '/var/lib/erc-hub/notice-attachments'
            : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erc-hub-notice-attachments',
    ],
    'schematics' => [
        // Optional absolute path to the Python executable with the DXF renderer's dependencies installed.
        'dxf_python' => null,
    ],
];

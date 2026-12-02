<?php
declare(strict_types=1);
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
$siteEditorState = [];
$siteSettings = [];
$noticeAttachmentStorage = ['attachment_count' => 5, 'byte_size' => 1048576];
$messageImageStorage = ['image_count' => 3, 'byte_size' => 2097152];
if (getenv('ERC_ATTACHMENT_STORAGE_EMPTY') === '1') {
    $noticeAttachmentStorage = ['attachment_count' => 0, 'byte_size' => 0];
    $messageImageStorage = ['image_count' => 0, 'byte_size' => 0];
}
include dirname(__DIR__) . '/views/site-settings.php';

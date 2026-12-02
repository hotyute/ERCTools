<?php

declare(strict_types=1);

require __DIR__ . '/IpAccessPolicy.php';

try {
    $path = getenv('ERC_HUB_IP_ACCESS_PATH');
    if ($path === false || $path === '') {
        throw new RuntimeException('The Nginx IP policy path is missing.');
    }
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $access = new ERCHub\IpAccessPolicy($path);
    http_response_code($access->allowsRequest((string) ($_SERVER['REMOTE_ADDR'] ?? ''), $uri) ? 204 : 403);
} catch (Throwable $error) {
    error_log('ERC Hub IP access check failed: ' . $error->getMessage());
    http_response_code(503);
}

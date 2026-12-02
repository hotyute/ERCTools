<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/SenTrypTrackingStatus.php';

use ERCHub\SenTrypTrackingStatus;

$same = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) throw new RuntimeException($message . ': ' . json_encode($actual, JSON_THROW_ON_ERROR));
};
$token = 'a817e7b0-9433-4808-837e-f19d166ecb8b';
$origin = 'https://trip.sentryp.com';
$share = "$origin/track/$token";
$direct = "$origin/trip/TESTTRIP2026?token=$token&day=2";
$same(['token' => $token, 'trip_id' => null], SenTrypTrackingStatus::share($share), 'Parent access URL');
$same(['token' => $token, 'trip_id' => 'TESTTRIP2026'], SenTrypTrackingStatus::share($direct), 'Direct URL');
foreach (["https://trip.sentryp.com.example.org/track/$token", "http://trip.sentryp.com/track/$token",
    "https://trip.sentryp.com:444/track/$token", "https://user@trip.sentryp.com/track/$token",
    "$origin/trip/TESTTRIP2026", "$origin/trip/TESTTRIP2026?token%5B%5D=$token",
    "$origin/track/$token/other", "$origin/track/%2e%2e"] as $url) {
    $same(null, SenTrypTrackingStatus::share($url), 'Only SenTryp share links with an access token can be read');
}

$now = strtotime('2026-10-20T12:20:00Z');
$position = '2026-10-20T12:15:00Z';
$lastFix = '2026-10-20T12:16:00Z';
$same(['available', $position], SenTrypTrackingStatus::position([
    'lastGpsTime' => '2026-10-20T13:15:00.000+01:00', 'lastFixTime' => $lastFix, 'latitude' => 1, 'longitude' => 2,
], $now), 'The timestamp reflects the GPS fix in UTC');
$same(['available', $lastFix], SenTrypTrackingStatus::position([
    'lastGpsTime' => '2026-99-99T12:15:00Z', 'lastFixTime' => $lastFix,
], $now), 'Fall back to the fix timestamp when the GPS clock is invalid');
$same(['no_data', null], SenTrypTrackingStatus::position([
    'lastGpsTime' => null, 'lastFixTime' => null, 'tripDates' => ['any' => 'date'],
], $now), 'The provider confirmed there are no positions');
$same(['unavailable', null], SenTrypTrackingStatus::position([
    'lastGpsTime' => '2026-11-20T12:15:00Z', 'lastFixTime' => null,
], $now), 'Future timestamps must not imply a known position');
$same(['available', null], SenTrypTrackingStatus::position([
    'lastGpsTime' => null, 'lastFixTime' => null, 'latitude' => 0, 'longitude' => 10,
], $now), 'A usable point can exist without a valid time');
$same(['unavailable', null], SenTrypTrackingStatus::position([], $now), 'A changed provider response must not be treated as an empty trip');

$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erc-sentryp-status-test-' . bin2hex(random_bytes(6));
$calls = 0;
$response = ['available', $position];
$source = new SenTrypTrackingStatus($dir, static function () use (&$calls, &$response): array {
    $calls++;
    return $response;
}, static function () use (&$now): int { return $now; });
try {
    $same('no_link', $source->status(null, true)['state'], 'No saved link');
    $same('unsupported', $source->status("$origin/trip/TESTTRIP2026", true)['state'], 'Missing share token');
    $same(0, $calls, 'No upstream requests for unsupported links');
    $first = $source->status($share, true);
    $same(['state' => 'available', 'last_position_at' => $position, 'checked_at' => '2026-10-20T12:20:00Z', 'check_again_in' => 60],
        $first, 'Only availability, timestamp and timing metadata reach the Hub');
    $now += 30;
    $same(30, $source->status($share, true)['check_again_in'], 'Share the most recent check across sessions');
    $same(1, $calls, 'The cache must prevent duplicate upstream checks');
    $now += 31;
    $response = ['unavailable', null];
    $failed = $source->status($share, true);
    $same('unavailable', $failed['state'], 'A failed request is not a report of no data');
    $same($position, $failed['last_position_at'], 'Keep the last known position time on temporary failure');
    $same(null, $source->status($direct, true)['last_position_at'], 'Do not share stale status across different link identities');
    $now += 61;
    $response = ['link_unavailable', null];
    $expired = $source->status($share, true);
    $same('link_unavailable', $expired['state'], 'Link expiry has its own status');
    $same(null, $expired['last_position_at'], 'Do not show the cached time when access has been revoked');
    $same(900, $expired['check_again_in'], 'Unavailable links are checked less often');
} finally {
    foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $path) unlink($path);
    if (is_dir($dir)) rmdir($dir);
}

echo "SenTryp tracking status: authorised link shapes, GPS time and fallback, empty data, failure, expiry and cache isolation passed.\n";

<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/LiveUpdateRepository.php';

use ERCHub\LiveUpdateRepository;

$live = new LiveUpdateRepository(new PDO('sqlite::memory:'));
if ($live->subscriptionChannel('sentryp-tracker', 42) !== 'sentryp-tracker') throw new RuntimeException('Tracker live updates are not registered.');
$healthSource = file_get_contents(dirname(__DIR__) . '/public/index.php');
preg_match('/\$healthChannels !== (\[[^\n]+\])/', $healthSource, $healthChannels);
if (!isset($healthChannels[1]) || eval('return '.$healthChannels[1].';') !== $live->channels()) throw new RuntimeException('The publisher health check and registered live channels disagree.');
$channel = $live->notificationChannel(42);
if ($channel !== 'notifications-42' || $live->subscriptionChannel($channel, 42) !== $channel) {
    throw new RuntimeException('The account could not subscribe to its own notification channel.');
}

foreach ([
    ['notifications-42', 43],
    ['notifications-0', 42],
    ['notifications-42-extra', 42],
] as [$requested, $userId]) {
    try {
        $live->subscriptionChannel($requested, $userId);
        throw new RuntimeException('An invalid or another account\'s notification channel was accepted.');
    } catch (InvalidArgumentException) {
        // Expected: private live-update channels are account-bound.
    }
}

echo "Notification live channel ownership checks passed.\n";

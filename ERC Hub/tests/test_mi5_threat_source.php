<?php

declare(strict_types=1);

use ERCHub\Mi5ThreatLevelSource;
use ERCHub\ThreatLevelSourceUnavailable;

require dirname(__DIR__) . '/src/Mi5ThreatLevelSource.php';

$feed = static function (string $title, string $description): string {
    return '<rss version="2.0"><channel><title>Threat Level</title><item><title>'
        . htmlspecialchars($title, ENT_XML1, 'UTF-8') . '</title><description>'
        . htmlspecialchars($description, ENT_XML1, 'UTF-8') . '</description></item></channel></rss>';
};

$current = $feed(
    'Current Threat Level: SEVERE',
    '<p>The current national threat level is SEVERE. &nbsp;The threat to Northern Ireland from Northern Ireland-related terrorism is SUBSTANTIAL.</p>'
);
$levels = Mi5ThreatLevelSource::parseFeed($current);
if ($levels !== ['national_level' => 'SEVERE', 'ni_level' => 'SUBSTANTIAL']) {
    throw new RuntimeException('The MI5 feed levels were not parsed correctly.');
}

foreach ([
    $feed('Current Threat Level: LOW', 'The current national threat level is SEVERE. The threat to Northern Ireland from Northern Ireland-related terrorism is SUBSTANTIAL.'),
    $feed('Current Threat Level: SEVERE', 'The current national threat level is SEVERE.'),
    '<html><body>Access denied</body></html>',
] as $invalid) {
    try {
        Mi5ThreatLevelSource::parseFeed($invalid);
        throw new RuntimeException('An invalid MI5 feed was accepted.');
    } catch (ThreatLevelSourceUnavailable) {
        // Missing or inconsistent official values must never mean "no change".
    }
}

echo "MI5 threat source parser checks passed.\n";

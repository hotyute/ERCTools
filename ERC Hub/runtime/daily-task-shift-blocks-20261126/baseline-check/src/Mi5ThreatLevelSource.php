<?php

declare(strict_types=1);

namespace ERCHub;

use DOMDocument;
use RuntimeException;

final class ThreatLevelSourceUnavailable extends RuntimeException
{
}

final class Mi5ThreatLevelSource
{
    public const PAGE_URL = 'https://www.mi5.gov.uk/threats-and-advice/terrorism-threat-levels';
    // The official page links to this structured change-alert feed; the page HTML is challenge-protected.
    public const FEED_URL = 'https://www.mi5.gov.uk/UKThreatLevel/UKThreatLevel.xml';
    private const LEVEL_PATTERN = 'LOW|MODERATE|SUBSTANTIAL|SEVERE|CRITICAL';
    private const UNAVAILABLE = 'Could not verify the current levels with MI5. Open the MI5 page and try again.';

    public function current(): array
    {
        if (!function_exists('curl_init')) {
            throw new ThreatLevelSourceUnavailable(self::UNAVAILABLE);
        }

        $body = '';
        $handle = curl_init(self::FEED_URL);
        if ($handle === false) {
            throw new ThreatLevelSourceUnavailable(self::UNAVAILABLE);
        }
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_USERAGENT => 'ERC-Hub-Threat-Level-Check/1.0',
            CURLOPT_HTTPHEADER => ['Accept: application/rss+xml, application/xml, text/xml'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 65536) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $completed = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $contentType = strtolower((string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE));
        curl_close($handle);

        if ($completed === false || $status !== 200 || $body === ''
            || ($contentType !== '' && !str_contains($contentType, 'xml'))) {
            throw new ThreatLevelSourceUnavailable(self::UNAVAILABLE);
        }

        $levels = self::parseFeed($body);
        return $levels + [
            'fetched_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'source_url' => self::PAGE_URL,
        ];
    }

    public static function parseFeed(string $body): array
    {
        if (!class_exists(DOMDocument::class) || stripos($body, '<!DOCTYPE') !== false) {
            throw new ThreatLevelSourceUnavailable(self::UNAVAILABLE);
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            $document->resolveExternals = false;
            $document->substituteEntities = false;
            if (!$document->loadXML($body, LIBXML_NONET)) {
                throw new ThreatLevelSourceUnavailable(self::UNAVAILABLE);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($document->documentElement?->nodeName !== 'rss') {
            throw new ThreatLevelSourceUnavailable(self::UNAVAILABLE);
        }
        $channel = $document->getElementsByTagName('channel')->item(0);
        $item = $channel?->getElementsByTagName('item')->item(0);
        $title = trim((string) $item?->getElementsByTagName('title')->item(0)?->textContent);
        $description = trim((string) $item?->getElementsByTagName('description')->item(0)?->textContent);
        $description = html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (!preg_match('/\bCurrent Threat Level:\s*(' . self::LEVEL_PATTERN . ')\b/i', $title, $titleMatch)
            || !preg_match('/\bcurrent national threat level is\s+(' . self::LEVEL_PATTERN . ')\b/i', $description, $nationalMatch)
            || !preg_match('/\bthreat to Northern Ireland from Northern Ireland-related terrorism is\s+(' . self::LEVEL_PATTERN . ')\b/i', $description, $niMatch)
            || strtoupper($titleMatch[1]) !== strtoupper($nationalMatch[1])) {
            throw new ThreatLevelSourceUnavailable(self::UNAVAILABLE);
        }

        return [
            'national_level' => strtoupper($nationalMatch[1]),
            'ni_level' => strtoupper($niMatch[1]),
        ];
    }
}

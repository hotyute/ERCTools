<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class LinkPreviewRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function linkPreview(string $rawUrl): array
    {
        $url = $this->normalisePreviewUrl($rawUrl);
        $hash = hash('sha256', $url);
        $cached = $this->db->prepare(
            "SELECT url, resolved_url, title, description, site_name, image_url, favicon_url, frame_blocked, status
             FROM hub_notice_link_previews
             WHERE url_hash = ? AND fetched_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
             LIMIT 1"
        );
        $cached->execute([$hash]);
        $record = $cached->fetch();
        if ($record) {
            return $this->normaliseLinkPreviewRecord($record, true);
        }

        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $origin = (string) ($parts['scheme'] ?? 'https') . '://' . $host;
        if (isset($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }
        $record = [
            'url' => $url,
            'resolved_url' => $url,
            'title' => $host,
            'description' => mb_strimwidth($url, 0, 1000, '…'),
            'site_name' => $host,
            'image_url' => null,
            'favicon_url' => $origin . '/favicon.ico',
            'frame_blocked' => false,
            'status' => 'generic',
        ];
        try {
            $document = $this->fetchPreviewDocument($url);
            $record = array_merge($record, $this->extractPreviewMetadata($document['body'], $document['url']));
            $record['resolved_url'] = $document['url'];
            $record['frame_blocked'] = $document['frame_blocked'];
            $record['status'] = 'ready';
        } catch (Throwable) {
            // A safe URL card remains useful when the linked site blocks preview bots.
        }

        $this->db->prepare(
            'INSERT INTO hub_notice_link_previews
                (url_hash, url, resolved_url, title, description, site_name, image_url, favicon_url, frame_blocked, status, fetched_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE resolved_url = VALUES(resolved_url), title = VALUES(title),
                 description = VALUES(description), site_name = VALUES(site_name), status = VALUES(status),
                 image_url = VALUES(image_url), favicon_url = VALUES(favicon_url),
                 frame_blocked = VALUES(frame_blocked), fetched_at = VALUES(fetched_at)'
        )->execute([
            $hash,
            $url,
            $record['resolved_url'],
            mb_substr((string) $record['title'], 0, 500),
            ($record['description'] ?? '') === '' ? null : mb_substr((string) $record['description'], 0, 1000),
            mb_substr((string) $record['site_name'], 0, 255),
            ($record['image_url'] ?? '') === '' ? null : mb_substr((string) $record['image_url'], 0, 2048),
            ($record['favicon_url'] ?? '') === '' ? null : mb_substr((string) $record['favicon_url'], 0, 2048),
            (int) $record['frame_blocked'],
            $record['status'],
        ]);
        return $this->normaliseLinkPreviewRecord($record, false);
    }

    private function normalisePreviewUrl(string $rawUrl): string
    {
        $url = trim(html_entity_decode($rawUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (preg_match('#^www\.#i', $url)) {
            $url = 'https://' . $url;
        }
        if (strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('That link is not a valid web address.');
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === ''
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Only public HTTP and HTTPS links can be previewed.');
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, [80, 443], true)) {
            throw new InvalidArgumentException('Only standard web links can be previewed.');
        }
        $this->assertPublicPreviewHost($host);
        return $url;
    }

    private function assertPublicPreviewHost(string $host): string
    {
        if ($host === 'localhost' || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException('Only public web links can be previewed.');
        }
        $addresses = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $addresses[] = $host;
        } else {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
            foreach ($records as $record) {
                $address = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
                if ($address !== '') {
                    $addresses[] = $address;
                }
            }
        }
        if ($addresses === []) {
            throw new InvalidArgumentException('That website could not be resolved.');
        }
        $publicAddresses = [];
        foreach (array_unique($addresses) as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new InvalidArgumentException('Only public web links can be previewed.');
            }
            $publicAddresses[] = $address;
        }
        usort($publicAddresses, static fn (string $left, string $right): int => (int) str_contains($left, ':') <=> (int) str_contains($right, ':'));
        return $publicAddresses[0];
    }

    private function fetchPreviewDocument(string $initialUrl): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Link preview fetching is unavailable.');
        }
        $url = $initialUrl;
        for ($redirect = 0; $redirect < 4; $redirect++) {
            $url = $this->normalisePreviewUrl($url);
            $parts = parse_url($url);
            $host = strtolower((string) ($parts['host'] ?? ''));
            $port = isset($parts['port']) ? (int) $parts['port'] : (strtolower((string) ($parts['scheme'] ?? '')) === 'https' ? 443 : 80);
            $publicAddress = $this->assertPublicPreviewHost($host);
            $resolveAddress = str_contains($publicAddress, ':') ? '[' . $publicAddress . ']' : $publicAddress;
            $body = '';
            $responseHeaders = [];
            $handle = curl_init($url);
            curl_setopt_array($handle, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 7,
                CURLOPT_USERAGENT => 'ERC-Hub-Link-Preview/1.0',
                CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.1', 'Accept-Language: en-GB,en;q=0.8'],
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $host, $port, $resolveAddress)],
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                    $remaining = 600000 - strlen($body);
                    if ($remaining <= 0) {
                        return 0;
                    }
                    $accepted = substr($chunk, 0, $remaining);
                    $body .= $accepted;
                    return strlen($accepted) === strlen($chunk) ? strlen($chunk) : 0;
                },
            ]);
            $completed = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $contentType = strtolower((string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE));
            $error = curl_error($handle);
            curl_close($handle);

            if ($status >= 300 && $status < 400 && !empty($responseHeaders['location'])) {
                $url = $this->resolvePreviewRedirect($url, (string) $responseHeaders['location']);
                continue;
            }
            if (($completed === false && $body === '') || $status < 200 || $status >= 300) {
                throw new RuntimeException($error !== '' ? $error : 'The linked page did not return a preview.');
            }
            if ($contentType !== '' && !str_contains($contentType, 'text/html')
                && !str_contains($contentType, 'application/xhtml')) {
                throw new RuntimeException('The linked resource is not an HTML page.');
            }
            $frameOption = strtolower(trim((string) ($responseHeaders['x-frame-options'] ?? '')));
            $frameBlocked = preg_match('/(?:^|[,\s])(?:deny|sameorigin)(?:$|[,\s])/i', $frameOption) === 1;
            $csp = (string) ($responseHeaders['content-security-policy'] ?? '');
            if (preg_match('/(?:^|;)\s*frame-ancestors\s+([^;]+)/i', $csp, $ancestors)) {
                $policy = strtolower(trim($ancestors[1]));
                $frameBlocked = $frameBlocked || str_contains($policy, "'none'")
                    || (str_contains($policy, "'self'") && !str_contains($policy, 'erchub.co.uk'));
            }
            return ['url' => $url, 'body' => $body, 'frame_blocked' => $frameBlocked];
        }
        throw new RuntimeException('The linked page redirected too many times.');
    }

    private function resolvePreviewRedirect(string $baseUrl, string $location): string
    {
        $location = trim(html_entity_decode($location, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $base = parse_url($baseUrl);
        $scheme = (string) ($base['scheme'] ?? 'https');
        $host = (string) ($base['host'] ?? '');
        $port = isset($base['port']) ? ':' . (int) $base['port'] : '';
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $scheme . '://' . $host . $port . $location;
        }
        $path = (string) ($base['path'] ?? '/');
        $directory = preg_replace('#/[^/]*$#', '/', $path) ?: '/';
        $segments = explode('/', $directory . $location);
        $normalised = [];
        foreach ($segments as $segment) {
            if ($segment === '..') {
                array_pop($normalised);
            } elseif ($segment !== '.' && $segment !== '') {
                $normalised[] = $segment;
            }
        }
        return $scheme . '://' . $host . $port . '/' . implode('/', $normalised);
    }

    private function extractPreviewMetadata(string $html, string $url): array
    {
        if (!class_exists(\DOMDocument::class)) {
            return [];
        }
        $document = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$document->loadHTML($html, LIBXML_NOWARNING | LIBXML_NOERROR)) {
                return [];
            }
            $metadata = [];
            foreach ($document->getElementsByTagName('meta') as $meta) {
                $key = strtolower(trim($meta->getAttribute('property') ?: $meta->getAttribute('name')));
                $content = trim($meta->getAttribute('content'));
                if ($key !== '' && $content !== '') {
                    $metadata[$key] = $content;
                }
            }
            $titles = $document->getElementsByTagName('title');
            $documentTitle = $titles->length > 0 ? trim((string) $titles->item(0)?->textContent) : '';
            $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
            $clean = static fn (string $value, int $limit): string => mb_strimwidth(
                trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))),
                0,
                $limit,
                '…'
            );
            $title = $clean((string) ($metadata['og:title'] ?? $metadata['twitter:title'] ?? $documentTitle), 500);
            $description = $clean((string) ($metadata['og:description'] ?? $metadata['twitter:description'] ?? $metadata['description'] ?? ''), 1000);
            $siteName = $clean((string) ($metadata['og:site_name'] ?? $host), 255);
            $imageUrl = null;
            $faviconUrl = null;
            $imageCandidate = trim((string) (
                $metadata['og:image:secure_url']
                ?? $metadata['og:image']
                ?? $metadata['twitter:image']
                ?? $metadata['twitter:image:src']
                ?? $metadata['image']
                ?? ''
            ));
            if ($imageCandidate !== '') {
                try {
                    $imageUrl = $this->normalisePreviewUrl($this->resolvePreviewRedirect($url, $imageCandidate));
                } catch (Throwable) {
                    // Unsafe, private or malformed images are simply omitted from the card.
                }
            }
            // Some publishers have no social-image tag but do provide a large
            // image in their public HTML. Use that, never a tiny icon or pixel.
            if ($imageUrl === null) {
                $pageImages = [];
                foreach ($document->getElementsByTagName('img') as $image) {
                    $width = (int) $image->getAttribute('width');
                    $height = (int) $image->getAttribute('height');
                    if ($width < 320 || $height < 160 || $width > $height * 4) {
                        continue;
                    }
                    $source = trim((string) ($image->getAttribute('src') ?: $image->getAttribute('data-src')));
                    if ($source === '' || preg_match('/^(?:data|blob|javascript):/i', $source)) {
                        continue;
                    }
                    $pageImages[] = ['url' => $source, 'area' => $width * $height];
                }
                usort($pageImages, static fn (array $left, array $right): int => $right['area'] <=> $left['area']);
                foreach (array_slice($pageImages, 0, 5) as $pageImage) {
                    try {
                        $imageUrl = $this->normalisePreviewUrl(
                            $this->resolvePreviewRedirect($url, (string) $pageImage['url'])
                        );
                        break;
                    } catch (Throwable) {
                        // Try another substantive image if this URL is unsafe.
                    }
                }
            }
            $iconCandidates = [];
            foreach ($document->getElementsByTagName('link') as $link) {
                $rel = strtolower(trim((string) $link->getAttribute('rel')));
                $href = trim((string) $link->getAttribute('href'));
                if ($href === '' || !preg_match('/(?:^|\s)(?:icon|shortcut icon|apple-touch-icon)(?:\s|$)/i', $rel)) {
                    continue;
                }
                $sizes = strtolower(trim((string) $link->getAttribute('sizes')));
                $score = str_contains($rel, 'apple-touch-icon') ? 3 : 2;
                if ($sizes !== '' && $sizes !== 'any') {
                    if (preg_match('/(\d+)x(\d+)/', $sizes, $sizeMatch)) {
                        $score += min(4, (int) $sizeMatch[1] >= 64 ? 2 : 1);
                    }
                }
                $iconCandidates[] = ['url' => $href, 'score' => $score];
            }
            usort($iconCandidates, static fn (array $left, array $right): int => $right['score'] <=> $left['score']);
            foreach ($iconCandidates as $iconCandidate) {
                try {
                    $faviconUrl = $this->normalisePreviewUrl(
                        $this->resolvePreviewRedirect($url, (string) $iconCandidate['url'])
                    );
                    break;
                } catch (Throwable) {
                    // Try the next advertised icon.
                }
            }
            if ($faviconUrl === null) {
                $parts = parse_url($url);
                $origin = (string) ($parts['scheme'] ?? 'https') . '://' . (string) ($parts['host'] ?? '');
                if (isset($parts['port'])) {
                    $origin .= ':' . (int) $parts['port'];
                }
                try {
                    $faviconUrl = $this->normalisePreviewUrl($origin . '/favicon.ico');
                } catch (Throwable) {
                    $faviconUrl = null;
                }
            }
            return [
                'title' => $title !== '' ? $title : $host,
                'description' => $description,
                'site_name' => $siteName !== '' ? $siteName : $host,
                'image_url' => $imageUrl,
                'favicon_url' => $faviconUrl,
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function normaliseLinkPreviewRecord(array $record, bool $cached): array
    {
        $resolved = (string) ($record['resolved_url'] ?? $record['url'] ?? '');
        return [
            'url' => (string) ($record['url'] ?? ''),
            'resolved_url' => $resolved,
            'title' => (string) ($record['title'] ?? ''),
            'description' => (string) ($record['description'] ?? ''),
            'site_name' => (string) ($record['site_name'] ?? ''),
            'image_url' => ($record['image_url'] ?? '') === '' ? null : (string) $record['image_url'],
            'favicon_url' => ($record['favicon_url'] ?? '') === '' ? null : (string) $record['favicon_url'],
            'frame_blocked' => (bool) ($record['frame_blocked'] ?? false),
            'host' => strtolower((string) (parse_url($resolved, PHP_URL_HOST) ?? '')),
            'status' => (string) ($record['status'] ?? 'generic'),
            'cached' => $cached,
        ];
    }
}

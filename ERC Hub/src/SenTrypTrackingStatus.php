<?php

declare(strict_types=1);

namespace ERCHub;

use Closure;
use DateTimeImmutable;
use RuntimeException;

/** Reads the parent map's status message. The Hub only keeps its timestamp and availability. */
final class SenTrypTrackingStatus
{
    private const TOKEN = '[0-9a-fA-F]{8}-(?:[0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}';
    private const TRIP_ID = '[A-Za-z0-9_-]{1,64}';

    public function __construct(
        private readonly string $cacheDirectory,
        private readonly ?Closure $probe = null,
        private readonly ?Closure $clock = null,
    ) {
    }

    public static function share(?string $url): ?array
    {
        if ($url === null || strlen($url) > 1500) return null;
        $parts = parse_url($url);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https'
            || strtolower($parts['host'] ?? '') !== 'trip.sentryp.com'
            || ($parts['port'] ?? 443) !== 443 || isset($parts['user']) || isset($parts['pass'])) return null;

        $path = $parts['path'] ?? '';
        if (preg_match('~^/track/(' . self::TOKEN . ')/?$~D', $path, $match)) {
            return ['token' => $match[1], 'trip_id' => null];
        }
        if (preg_match('~^/trip/(' . self::TRIP_ID . ')/?$~D', $path, $match)) {
            parse_str($parts['query'] ?? '', $query);
            if (is_string($query['token'] ?? null) && preg_match('~^' . self::TOKEN . '$~D', $query['token'])) {
                return ['token' => $query['token'], 'trip_id' => $match[1]];
            }
        }
        return null;
    }

    public function status(?string $url, bool $current): array
    {
        $link = self::share($url);
        if ($link === null) {
            return self::result(trim($url ?? '') === '' ? 'no_link' : 'unsupported');
        }
        $directory = $this->cacheDirectory;
        if ((!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))
            || is_link($directory) || (DIRECTORY_SEPARATOR === '/' && (fileperms($directory) & 0077) !== 0)) {
            return self::result('unavailable', retry: 120);
        }
        $key = hash('sha256', $link['token'] . ':' . ($link['trip_id'] ?? ''));
        $file = @fopen($directory . DIRECTORY_SEPARATOR . $key . '.json', 'c+b');
        if (!$file) return self::result('unavailable', retry: 120);
        try {
            if (!flock($file, LOCK_EX | LOCK_NB)) return self::result('checking', retry: 4);
            $cached = json_decode((string) stream_get_contents($file, 1024), true);
            $now = $this->clock ? ($this->clock)() : time();
            if (is_array($cached) && isset($cached['state'], $cached['checked_at'])) {
                $expiry = $cached['checked_at'] + self::ttl($cached['state'], $current);
                if ($expiry > $now) return self::result($cached['state'], $cached['last_position_at'] ?? null, $cached['checked_at'], $expiry - $now);
            }
            try {
                [$state, $position] = $this->probe ? ($this->probe)($link, $now) : self::readProvider($link, $now);
            } catch (RuntimeException) {
                $state = 'unavailable';
                $position = null;
            }
            if ($state === 'unavailable') $position = $cached['last_position_at'] ?? null;
            rewind($file);
            if (ftruncate($file, 0)) {
                fwrite($file, json_encode(['state' => $state, 'last_position_at' => $position, 'checked_at' => $now], JSON_THROW_ON_ERROR));
            }
            return self::result($state, $position, $now, self::ttl($state, $current));
        } finally {
            fclose($file);
        }
    }

    private static function result(string $state, ?string $position = null, ?int $checked = null, int $retry = 0): array
    {
        return [
            'state' => $state, 'last_position_at' => $position,
            'checked_at' => $checked === null ? null : gmdate('Y-m-d\TH:i:s\Z', $checked),
            'check_again_in' => $retry,
        ];
    }

    private static function ttl(string $state, bool $current): int
    {
        return match ($state) {
            'link_unavailable' => 900,
            'unavailable' => $current ? 60 : 300,
            default => $current ? 60 : 3600,
        };
    }

    private static function readProvider(array $link, int $now): array
    {
        if (!function_exists('curl_init')) return ['unavailable', null];
        $token = $link['token'];
        $handle = curl_init('https://trip.sentryp.com/api/parent-access/' . $token . '/validate');
        if ($handle === false) return ['unavailable', null];
        $body = '';
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 1700,
            CURLOPT_TIMEOUT_MS => 2500,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'ERC-Hub-SenTryp-Status/1.0',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 8192) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $http = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        unset($handle);
        if (in_array($http, [400, 401, 403, 404, 410], true)) return ['link_unavailable', null];
        if ($ok === false || $http !== 200) return ['unavailable', null];
        $access = json_decode($body, true);
        if (($access['success'] ?? null) === false || ($access['data']['valid'] ?? null) === false) return ['link_unavailable', null];
        $id = $access['data']['tripId'] ?? null;
        if (($access['success'] ?? null) !== true || !is_string($id) || !preg_match('~^' . self::TRIP_ID . '$~D', $id)) {
            return ['unavailable', null];
        }
        if ($link['trip_id'] !== null && $link['trip_id'] !== $id) return ['link_unavailable', null];

        $socket = new SenTrypStatusSocket($token);
        $socket->send(['type' => 'subscribe', 'tripId' => $id, 'token' => $token]);
        $socket->send(['type' => 'getLocationStatus', 'tripId' => $id]);
        for ($i = 0; $i < 16; $i++) {
            $message = $socket->receive();
            if (($message['type'] ?? null) === 'error') break;
            if (($message['type'] ?? null) === 'locationStatus' && ($message['tripId'] ?? null) === $id) {
                return self::position($message['status'] ?? null, $now);
            }
        }
        return ['unavailable', null];
    }

    public static function position(mixed $status, int $now): array
    {
        if (!is_array($status) || !array_key_exists('lastFixTime', $status) || !array_key_exists('lastGpsTime', $status)) {
            return ['unavailable', null];
        }
        // The parent map prefers the GPS timestamp. A fix timestamp is its fallback.
        $time = self::timestamp($status['lastGpsTime'], $now) ?? self::timestamp($status['lastFixTime'], $now);
        if ($time !== null) return ['available', $time];
        $latitude = $status['latitude'] ?? null;
        $longitude = $status['longitude'] ?? null;
        if (is_numeric($latitude) && abs((float) $latitude) <= 90 && is_numeric($longitude) && abs((float) $longitude) <= 180) {
            return ['available', null];
        }
        return $status['lastFixTime'] === null && $status['lastGpsTime'] === null && $latitude === null && $longitude === null
            ? ['no_data', null] : ['unavailable', null];
    }

    private static function timestamp(mixed $value, int $now): ?string
    {
        if (!is_string($value) || !preg_match('/^20\d{2}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }
        try {
            $date = new DateTimeImmutable($value);
        } catch (\DateMalformedStringException) {
            return null;
        }
        $errors = DateTimeImmutable::getLastErrors();
        $stamp = $date->getTimestamp();
        return ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) && $stamp <= $now + 300
            ? gmdate('Y-m-d\TH:i:s\Z', $stamp) : null;
    }
}

/** A bounded TLS WebSocket exchange with the provider's fixed status host. */
final class SenTrypStatusSocket
{
    private const HOST = 'ws.sentryp.com';
    private const MAX_BYTES = 131072;
    private const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
    private $stream = null;
    private readonly float $deadline;

    public function __construct(string $token)
    {
        $this->deadline = microtime(true) + 3.5;
        $this->stream = @stream_socket_client('tls://' . self::HOST . ':443', $code, $error, 1.8, STREAM_CLIENT_CONNECT,
            stream_context_create(['ssl' => ['peer_name' => self::HOST, 'verify_peer' => true, 'verify_peer_name' => true]]));
        if (!$this->stream) throw new RuntimeException('Tracker status connection failed.');
        $key = base64_encode(random_bytes(16));
        $this->write("GET /?token=" . rawurlencode($token) . " HTTP/1.1\r\nHost: " . self::HOST
            . "\r\nOrigin: https://trip.sentryp.com\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n");

        $headers = [];
        $status = $this->line();
        for ($i = 0; $i < 32; $i++) {
            $line = $this->line();
            if ($line === "\r\n") break;
            $header = explode(':', $line, 2);
            if (count($header) === 2) $headers[strtolower(trim($header[0]))] = trim($header[1]);
        }
        if (!preg_match('/^HTTP\/1\.1 101(?:\s|$)/', $status)
            || strtolower($headers['upgrade'] ?? '') !== 'websocket'
            || !preg_match('/(?:^|,)\s*upgrade\s*(?:,|$)/i', $headers['connection'] ?? '')
            || ($headers['sec-websocket-accept'] ?? '') !== base64_encode(sha1($key . self::GUID, true))) {
            throw new RuntimeException('Tracker status handshake failed.');
        }
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) fclose($this->stream);
    }

    public function send(array $message): void
    {
        $this->frame(1, json_encode($message, JSON_THROW_ON_ERROR));
    }

    public function receive(): ?array
    {
        $body = '';
        $started = false;
        for ($i = 0; $i < 24; $i++) {
            [$first, $length] = array_values(unpack('C2', $this->read(2)));
            $opcode = $first & 15;
            $final = ($first & 128) !== 0;
            if (($first & 112) || ($length & 128)) throw new RuntimeException('Invalid tracker status frame.');
            if ($length === 126) $length = unpack('n', $this->read(2))[1];
            elseif ($length === 127) {
                $size = unpack('Nhigh/Nlow', $this->read(8));
                $length = $size['high'] === 0 ? $size['low'] : self::MAX_BYTES + 1;
            }
            if ($length > self::MAX_BYTES - strlen($body) || ($opcode >= 8 && (!$final || $length > 125))) {
                throw new RuntimeException('Tracker status message is too large.');
            }
            $data = $this->read($length);
            if ($opcode === 8) throw new RuntimeException('Tracker closed the status connection.');
            if ($opcode === 9) { $this->frame(10, $data); continue; }
            if ($opcode === 10) continue;
            if (($opcode === 1 && !$started) || ($opcode === 0 && $started)) {
                $body .= $data;
                $started = true;
                if (!$final) continue;
                $message = json_decode($body, true, 16);
                return is_array($message) ? $message : null;
            }
            throw new RuntimeException('Invalid tracker status message.');
        }
        throw new RuntimeException('Incomplete tracker status message.');
    }

    private function frame(int $opcode, string $data): void
    {
        $length = strlen($data);
        $mask = random_bytes(4);
        $header = $length < 126 ? chr(128 | $length) : chr(128 | 126) . pack('n', $length);
        $this->write(chr(128 | $opcode) . $header . $mask . ($data ^ substr(str_repeat($mask, intdiv($length + 3, 4)), 0, $length)));
    }

    private function timeLimit(): void
    {
        $left = (int) (($this->deadline - microtime(true)) * 1000000);
        if ($left <= 0) throw new RuntimeException('Tracker status request timed out.');
        stream_set_timeout($this->stream, intdiv($left, 1000000), $left % 1000000);
    }

    private function line(): string
    {
        $this->timeLimit();
        $line = @fgets($this->stream, 2048);
        if ($line === false || !str_ends_with($line, "\r\n")) throw new RuntimeException('Tracker status handshake was incomplete.');
        return $line;
    }

    private function read(int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $this->timeLimit();
            $chunk = @fread($this->stream, $length - strlen($data));
            if ($chunk === false || $chunk === '') throw new RuntimeException('Tracker status response was incomplete.');
            $data .= $chunk;
        }
        return $data;
    }

    private function write(string $data): void
    {
        while ($data !== '') {
            $this->timeLimit();
            $size = @fwrite($this->stream, $data);
            if (!$size) throw new RuntimeException('Tracker status request could not be sent.');
            $data = substr($data, $size);
        }
    }
}

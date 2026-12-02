<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class IpAccessPolicy
{
    public const DEFAULT_POLICY = ['revision' => 0, 'default' => 'allow', 'whitelist' => [], 'blacklist' => []];
    private const MAX_FILE_BYTES = 65536;
    private const MAX_LIST_BYTES = 16384;
    private const MAX_ENTRIES = 256;
    private const MAPPED_IPV4_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    public function __construct(private readonly string $path, private readonly bool $required = true)
    {
    }

    public static function forSite(string $root): self
    {
        $path = getenv('ERC_HUB_IP_ACCESS_PATH');
        return $path !== false && $path !== '' ? new self($path) : new self($root . '/var/ip-access.json', false);
    }

    public function state(): array
    {
        $contents = @file_get_contents($this->path, false, null, 0, self::MAX_FILE_BYTES + 1);
        if ($contents === false && !$this->required && !file_exists($this->path)) {
            return self::DEFAULT_POLICY;
        }
        if ($contents === false || strlen($contents) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Could not read the IP access policy.');
        }
        try {
            $state = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($state) || !is_array($state['whitelist'] ?? null) || !is_array($state['blacklist'] ?? null)) {
                throw new InvalidArgumentException('The IP policy must contain both lists.');
            }
            return self::normalise($state);
        } catch (InvalidArgumentException | JsonException $error) {
            throw new RuntimeException('The stored IP access policy is invalid.', 0, $error);
        }
    }

    public function allowsRequest(string $address, string $path): bool
    {
        // Preserve the server's own health probes and maintenance jobs.
        if (in_array($address, ['127.0.0.1', '::1'], true) && ($path === '/health' || str_starts_with($path, '/internal/'))) {
            return true;
        }
        return self::permits($this->state(), $address);
    }

    public function save(array $input, string $currentAddress): array
    {
        $next = self::normalise($input);
        if (!self::permits($next, $currentAddress)) {
            throw new InvalidArgumentException('These rules would block your current IP. Check the whitelist and blacklist before saving.');
        }

        $directory = dirname($this->path);
        if (!$this->required && !is_dir($directory)) {
            @mkdir($directory, 0700, true);
        }
        $lock = @fopen($this->path . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Could not open the IP access policy lock.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Could not lock the IP access policy.');
            }
            $current = $this->state();
            if ($next['revision'] !== $current['revision']) {
                throw new RuntimeException('IP Access changed in another session. Reload Site Admin before saving.', 409);
            }
            if ($next !== $current) {
                $next['revision']++;
                $this->write($directory, $next);
            }
            return $next;
        } finally {
            fclose($lock);
        }
    }

    private function write(string $directory, array $policy): void
    {
        $json = json_encode($policy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        $temporary = @tempnam($directory, '.ip-access-');
        if ($temporary === false) {
            throw new RuntimeException('Could not stage the IP access policy.');
        }
        try {
            if (realpath(dirname($temporary)) !== realpath($directory)
                || !@chmod($temporary, 0600)
                || @file_put_contents($temporary, $json) !== strlen($json)
                || !@rename($temporary, $this->path)) {
                throw new RuntimeException('Could not replace the IP access policy.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private static function normalise(array $input): array
    {
        $revision = $input['revision'] ?? null;
        $default = $input['default'] ?? null;
        if (!is_int($revision) || $revision < 0 || $revision === PHP_INT_MAX || !in_array($default, ['allow', 'deny'], true)) {
            throw new InvalidArgumentException('Choose a valid default IP rule and refresh Site Admin if needed.');
        }
        return [
            'revision' => $revision,
            'default' => $default,
            'whitelist' => self::normaliseList($input['whitelist'] ?? null, 'Whitelist'),
            'blacklist' => self::normaliseList($input['blacklist'] ?? null, 'Blacklist'),
        ];
    }

    private static function normaliseList(mixed $value, string $label): array
    {
        if (is_string($value) && strlen($value) <= self::MAX_LIST_BYTES) {
            $value = preg_split('/\r\n|\n|\r/', $value);
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException("$label must contain one IP address or CIDR range per line.");
        }
        $rules = [];
        foreach ($value as $index => $line) {
            $entry = is_string($line) ? trim($line) : null;
            if ($entry === '') {
                continue;
            }
            $network = $entry !== null && strlen($entry) <= 49 ? self::network($entry) : null;
            if ($network === null) {
                $number = $index + 1;
                throw new InvalidArgumentException("$label line $number needs a valid IPv4 or IPv6 address or CIDR range.");
            }
            [$packed, $prefix] = $network;
            $name = inet_ntop($packed);
            if ($prefix < strlen($packed) * 8) {
                $name .= '/' . $prefix;
            }
            $rules[$name] = true;
            if (count($rules) > self::MAX_ENTRIES) {
                throw new InvalidArgumentException("$label can contain up to " . self::MAX_ENTRIES . ' entries.');
            }
        }
        return array_keys($rules);
    }

    private static function permits(array $policy, string $address): bool
    {
        $client = self::packed($address);
        if ($client === false) {
            return false;
        }
        if (str_starts_with($client, self::MAPPED_IPV4_PREFIX)) {
            $client = substr($client, 12);
        }
        return !self::matches($client, $policy['blacklist'])
            && ($policy['default'] === 'allow' || self::matches($client, $policy['whitelist']));
    }

    private static function matches(string $client, array $rules): bool
    {
        foreach ($rules as $rule) {
            [$network, $prefix] = self::network($rule);
            if (strlen($network) === strlen($client) && self::mask($client, $prefix) === $network) {
                return true;
            }
        }
        return false;
    }

    private static function packed(string $address): string|false
    {
        return preg_match('/^[0-9a-f:.]+$/iD', $address) ? @inet_pton($address) : false;
    }

    private static function network(string $entry): ?array
    {
        [$address, $suffix] = array_pad(explode('/', $entry, 2), 2, null);
        $packed = self::packed($address);
        if ($packed === false) {
            return null;
        }
        $size = strlen($packed) * 8;
        if ($suffix !== null && (!preg_match('/^[0-9]{1,3}$/D', $suffix) || (int) $suffix > $size)) {
            return null;
        }
        $prefix = $suffix === null ? $size : (int) $suffix;
        if (str_starts_with($packed, self::MAPPED_IPV4_PREFIX)) {
            if ($prefix < 96) {
                return null;
            }
            $packed = substr($packed, 12);
            $prefix -= 96;
        }
        return [self::mask($packed, $prefix), $prefix];
    }

    private static function mask(string $packed, int $prefix): string
    {
        $bytes = intdiv($prefix, 8);
        $bits = $prefix % 8;
        $network = substr($packed, 0, $bytes);
        if ($bits !== 0) {
            $network .= chr(ord($packed[$bytes]) & (0xff << (8 - $bits)));
        }
        return str_pad($network, strlen($packed), "\0");
    }
}

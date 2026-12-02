<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/IpAccessPolicy.php';

use ERCHub\IpAccessPolicy;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $action, string $exception, int $status = 0): void
{
    try {
        $action();
    } catch (Throwable $error) {
        check($error instanceof $exception && $error->getCode() === $status, 'Unexpected rejection: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected the IP policy operation to fail.');
}

$directory = sys_get_temp_dir() . '/erc-hub-ip-test-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$path = $directory . '/policy.json';

try {
    $required = new IpAccessPolicy($path);
    rejects(fn () => $required->allowsRequest('198.51.100.130', '/login'), RuntimeException::class);

    $policy = new IpAccessPolicy($path, false);
    $admin = '198.51.100.130';
    check($policy->state() === IpAccessPolicy::DEFAULT_POLICY, 'A fresh development policy must allow unlisted addresses.');
    check($policy->allowsRequest('2001:db8::2', '/login'), 'IPv6 must work with the default policy.');
    check(!$policy->allowsRequest('', '/login'), 'Requests without a valid connection IP must be denied.');
    $allow = $policy->save([
        'revision' => 0, 'default' => 'allow',
        'whitelist' => "198.51.100.205/25\n::ffff:198.51.100.131/128\n198.51.100.131\n2001:DB8:1234::7/48",
        'blacklist' => "::ffff:192.0.2.17/120\n2001:db8:1234:1::/64",
    ], $admin);
    check($allow['revision'] === 1 && $allow['whitelist'] === ['198.51.100.128/25', '198.51.100.131', '2001:db8:1234::/48'], 'Ranges and duplicate addresses must be canonical.');
    check($allow['blacklist'][0] === '192.0.2.0/24', 'A mapped IPv4 range must use its equivalent IPv4 prefix.');
    check(!$required->allowsRequest('192.0.2.11', '/api/search'), 'The blacklist must apply while unlisted addresses are allowed.');
    check(!$required->allowsRequest('::ffff:192.0.2.11', '/reports/example.pdf'), 'Mapped IPv4 clients must also be blocked.');
    check(!$required->allowsRequest('2001:db8:1234:1::4', '/login'), 'The blacklist must take priority over an overlapping whitelist.');
    check($required->allowsRequest('203.0.113.11', '/login'), 'Unlisted addresses must be allowed in Allow All mode.');

    $deny = $policy->save(array_replace($allow, ['default' => 'deny']), $admin);
    check($deny['revision'] === 2 && $required->allowsRequest('198.51.100.255', '/login'), 'A partial-byte IPv4 whitelist must admit matching addresses.');
    check(!$required->allowsRequest('198.51.100.127', '/login'), 'An address just outside a CIDR range must be denied.');
    check($required->allowsRequest('2001:db8:1234:2::4', '/login'), 'A whitelisted IPv6 range must work in Deny All mode.');
    check(!$required->allowsRequest('203.0.113.11', '/login'), 'Unlisted addresses must be denied in Deny All mode.');
    check(!$required->allowsRequest('127.0.0.1', '/admin/site-admin'), 'Loopback must not bypass the policy on the site.');
    check($required->allowsRequest('127.0.0.1', '/health') && $required->allowsRequest('::1', '/internal/custom-notifications'), 'Server maintenance and probes must still work.');
    check(!$required->allowsRequest('203.0.113.11', '/internal/custom-notifications'), 'Remote requests must not inherit the server-only exception.');
    rejects(fn () => $policy->save(array_replace($deny, ['whitelist' => []]), $admin), InvalidArgumentException::class);
    rejects(fn () => $policy->save(array_replace($deny, ['blacklist' => ['198.51.100.0/24']]), $admin), InvalidArgumentException::class);
    rejects(fn () => $policy->save($allow, $admin), RuntimeException::class, 409);
    foreach (['192.0.2.2/33', '2001:db8::/129', '127.0.0.1; allow all', "::1\0example", ['nested']] as $invalid) {
        rejects(fn () => $policy->save(array_replace($deny, ['blacklist' => [$invalid]]), $admin), InvalidArgumentException::class);
    }
    check($required->state() === $deny, 'Invalid and stale saves must leave the active policy intact.');
    check($policy->save($deny, $admin) === $deny, 'Saving identical rules must keep the same revision.');

    file_put_contents($path, '{"default":"allow"}');
    rejects(fn () => $required->allowsRequest($admin, '/login'), RuntimeException::class);
    echo "IP Access passed: IPv4, IPv6, ranges, deny precedence, lockout protection, revision checks and fail-closed reads.\n";
} finally {
    foreach ([$path, $path . '.lock'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($directory);
}

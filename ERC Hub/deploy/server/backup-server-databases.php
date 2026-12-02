#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_OS_FAMILY !== 'Linux' || posix_geteuid() !== 0 || $argc !== 2) {
    throw new RuntimeException('Run as root with an existing private backup directory.');
}
$directory = realpath($argv[1]);
if ($directory === false || !str_starts_with($directory, '/var/backups/erc-hub/ubuntu-upgrade-')
    || is_link($argv[1]) || (fileperms($directory) & 0077) !== 0) {
    throw new RuntimeException('Unsafe backup directory.');
}
$raw = file_get_contents('/home/sam/Desktop/ERC Files/server/server_config.json');
$config = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw), true, 32, JSON_THROW_ON_ERROR);
$connection = [];
foreach (explode(';', $config['databaseConnectionString']) as $part) {
    if (str_contains($part, '=')) {
        [$key, $value] = array_map('trim', explode('=', $part, 2));
        $connection[strtoupper($key)] = $value;
    }
}
foreach (['SERVER', 'UID', 'PWD'] as $key) {
    if (empty($connection[$key])) {
        throw new RuntimeException('Database configuration is incomplete.');
    }
}
$output = $directory . '/all-databases.sql';
if (file_exists($output)) {
    throw new RuntimeException('Refusing to overwrite an existing database backup.');
}
umask(0077);
$environment = getenv();
$environment['MYSQL_PWD'] = $connection['PWD'];
$command = [
    '/usr/bin/mariadb-dump', '--protocol=TCP', '--host=' . $connection['SERVER'],
    '--port=' . ($connection['PORT'] ?? '3306'), '--user=' . $connection['UID'],
    '--all-databases', '--lock-all-tables', '--routines', '--events', '--triggers',
    '--hex-blob', '--default-character-set=utf8mb4', '--result-file=' . $output,
];
$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
if (!is_resource($process)) {
    throw new RuntimeException('Unable to start the database backup.');
}
$error = stream_get_contents($pipes[2]);
fclose($pipes[2]);
if (proc_close($process) !== 0) {
    throw new RuntimeException('Database backup failed: ' . trim($error));
}
if (!is_file($output) || filesize($output) < 1024) {
    throw new RuntimeException('Database backup is unexpectedly small.');
}
echo "All databases, users, routines, events and triggers backed up.\n";

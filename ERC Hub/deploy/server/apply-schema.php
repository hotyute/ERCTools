#!/usr/bin/env php
<?php

declare(strict_types=1);

if ($argc !== 4) {
    fwrite(STDERR, "Usage: apply-schema.php CONFIG SCHEMA BACKUP\n");
    exit(64);
}

[$script, $configPath, $schemaPath, $backupPath] = $argv;
foreach ([$configPath, $schemaPath] as $path) {
    if (!is_file($path) || is_link($path)) {
        fwrite(STDERR, "Required deployment input is missing or unsafe.\n");
        exit(65);
    }
}

$raw = file_get_contents($configPath);
if ($raw === false) {
    throw new RuntimeException('Could not read the database server configuration.');
}
$raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
$config = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
$connectionString = (string) ($config['databaseConnectionString'] ?? '');
if ($connectionString === '') {
    throw new RuntimeException('The database connection string is missing.');
}

$connection = [];
foreach (explode(';', $connectionString) as $part) {
    if (!str_contains($part, '=')) {
        continue;
    }
    [$key, $value] = array_map('trim', explode('=', $part, 2));
    $connection[strtoupper($key)] = $value;
}

$host = $connection['SERVER'] ?? '';
$port = $connection['PORT'] ?? '3306';
$database = $connection['DATABASE'] ?? '';
$username = $connection['UID'] ?? '';
$password = $connection['PWD'] ?? '';
if ($host === '' || $database === '' || $username === '') {
    throw new RuntimeException('The database connection string is incomplete.');
}

function runDatabaseCommand(array $command, string $password, ?string $inputPath, ?string $outputPath): void
{
    $descriptors = [
        0 => $inputPath === null ? ['file', '/dev/null', 'r'] : ['file', $inputPath, 'r'],
        1 => $outputPath === null ? ['file', '/dev/null', 'w'] : ['file', $outputPath, 'w'],
        2 => ['pipe', 'w'],
    ];
    $environment = getenv();
    if (!is_array($environment)) {
        $environment = [];
    }
    $environment['MYSQL_PWD'] = $password;
    $process = proc_open($command, $descriptors, $pipes, null, $environment, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the database client.');
    }
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0) {
        throw new RuntimeException(trim((string) $error) ?: 'The database client failed.');
    }
}

$common = [
    '--protocol=TCP',
    '--host=' . $host,
    '--port=' . $port,
    '--user=' . $username,
    '--default-character-set=utf8mb4',
];
runDatabaseCommand(
    array_merge(['/usr/bin/mariadb-dump'], $common, ['--single-transaction', '--skip-comments', '--no-tablespaces', $database]),
    $password,
    null,
    $backupPath
);
runDatabaseCommand(
    array_merge(['/usr/bin/mariadb'], $common, ['--database=' . $database]),
    $password,
    $schemaPath,
    null
);

fwrite(STDOUT, "Database backup and schema update completed.\n");

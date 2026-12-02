#!/usr/bin/env php
<?php

declare(strict_types=1);

/** One-time, idempotent import of the reviewed DOCX archive manifest. */

if ($argc !== 3 || !in_array($argv[2], ['--dry-run', '--apply'], true)
    || !is_file($argv[1]) || is_link($argv[1])) {
    fwrite(STDERR, "Usage: import-reports-archive.php SERVER_CONFIG_JSON --dry-run|--apply\n");
    exit(64);
}

$root = dirname(__DIR__, 2);
$manifestPath = $root . '/database/imports/reports-archive-2026.json';
if (!is_file($manifestPath) || is_link($manifestPath)) {
    throw new RuntimeException('The checked reports archive manifest is missing.');
}
$manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
$reports = $manifest['reports'] ?? null;
if (($manifest['format'] ?? '') !== 'erc-hub-reports-archive-v1'
    || !is_array($reports) || !array_is_list($reports) || count($reports) !== 98) {
    throw new RuntimeException('The reports archive manifest failed its count/format check.');
}

$seen = [];
foreach ($reports as $report) {
    if (!is_array($report) || !preg_match('/^[a-f0-9]{64}$/', (string) ($report['legacy_source_key'] ?? ''))
        || isset($seen[$report['legacy_source_key']])
        || !in_array($report['region'] ?? '', ['uk', 'non_uk', 'general'], true)
        || ($report['category_code'] ?? '') !== $report['region']
        || !preg_match('/^20\d\d-\d\d-\d\d$/', (string) ($report['incident_date'] ?? ''))
        || !isset($report['incident_report']) || trim((string) $report['incident_report']) === '') {
        throw new RuntimeException('A reports archive entry is invalid or duplicated.');
    }
    $seen[$report['legacy_source_key']] = true;
}

$raw = (string) file_get_contents($argv[1]);
$raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
$config = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
$parts = [];
foreach (explode(';', (string) ($config['databaseConnectionString'] ?? '')) as $part) {
    if (str_contains($part, '=')) {
        [$key, $value] = array_map('trim', explode('=', $part, 2));
        $parts[strtoupper($key)] = $value;
    }
}
if (empty($parts['SERVER']) || empty($parts['DATABASE']) || empty($parts['UID'])) {
    throw new RuntimeException('The database connection string is incomplete.');
}
$db = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $parts['SERVER'], $parts['PORT'] ?? '3306', $parts['DATABASE']),
    $parts['UID'], $parts['PWD'] ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00'",
    ]
);

$db->beginTransaction();
try {
    // Existing human-written reports must never be overwritten by an archive import.
    $existing = $db->query(
        'SELECT id, legacy_source_key, region, incident_date, incident_title, incident_report
         FROM hub_school_reports FOR UPDATE'
    )->fetchAll();
    $byLegacyKey = [];
    $byNaturalKey = [];
    foreach ($existing as $row) {
        if ($row['legacy_source_key'] !== null) {
            $byLegacyKey[(string) $row['legacy_source_key']] = (int) $row['id'];
        }
        $naturalKey = implode('|', [$row['region'], $row['incident_date'], mb_strtolower(trim((string) $row['incident_title']))]);
        $byNaturalKey[$naturalKey][] = $row;
    }
    $new = [];
    $alreadyImported = 0;
    $matchedExisting = 0;
    $conflicts = [];
    foreach ($reports as $report) {
        if (isset($byLegacyKey[$report['legacy_source_key']])) {
            $alreadyImported++;
            continue;
        }
        $naturalKey = implode('|', [$report['region'], $report['incident_date'], mb_strtolower(trim($report['incident_title']))]);
        $matches = $byNaturalKey[$naturalKey] ?? [];
        if ($matches) {
            $identical = false;
            foreach ($matches as $match) {
                if (trim((string) $match['incident_report']) === trim($report['incident_report'])) {
                    $identical = true;
                    break;
                }
            }
            if ($identical) {
                $matchedExisting++;
                continue;
            }
            $conflicts[] = $report['legacy_source_path'];
            continue;
        }
        $new[] = $report;
    }
    if ($conflicts) {
        throw new RuntimeException('Existing reports need manual duplicate review: ' . implode('; ', $conflicts));
    }
    fwrite(STDOUT, sprintf(
        "Archive import: %d new, %d already imported, %d matching existing reports.\n",
        count($new), $alreadyImported, $matchedExisting
    ));
    if ($argv[2] === '--dry-run') {
        $db->rollBack();
        exit(0);
    }

    $columns = [
        'legacy_source_key', 'legacy_source_path', 'category_code', 'region', 'country',
        'incident_date', 'source_name', 'source_url', 'incident_title', 'local_time',
        'uk_time', 'source_date_time', 'lockdown_type', 'primary_incident_type',
        'school_phase', 'incident_types_json', 'schools_json', 'casualties_amount',
        'casualties_injured', 'casualties_dead', 'police_reported', 'police_arrived',
        'incident_report', 'updates_json', 'status',
    ];
    $insert = $db->prepare('INSERT INTO hub_school_reports (' . implode(', ', $columns)
        . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
    $snapshot = $db->prepare('SELECT * FROM hub_school_reports WHERE id = ?');
    $insertVersion = $db->prepare(
        'INSERT INTO hub_school_report_versions (report_id, version_no, snapshot_json, editor_user_id)
         VALUES (?, 1, ?, NULL)'
    );
    foreach ($new as $report) {
        $row = $report;
        $row['incident_types_json'] = json_encode($row['incident_types'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $row['schools_json'] = json_encode($row['schools'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $row['updates_json'] = json_encode($row['updates'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $insert->execute(array_map(static fn (string $column): mixed => $row[$column], $columns));
        $id = (int) $db->lastInsertId();
        $snapshot->execute([$id]);
        $saved = $snapshot->fetch();
        if (!$saved) throw new RuntimeException('An imported report could not be read back.');
        $saved['id'] = $id;
        $saved['version'] = 1;
        $saved['schools'] = $row['schools'];
        $saved['updates'] = $row['updates'];
        $saved['incident_types'] = $row['incident_types'];
        unset($saved['schools_json'], $saved['updates_json'], $saved['incident_types_json'], $saved['version_no']);
        $insertVersion->execute([$id, json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
    }
    if ($new) {
        $db->exec("UPDATE hub_live_revisions SET revision = revision + 1 WHERE channel = 'school-reports'");
    }
    $verify = $db->prepare(
        'SELECT COUNT(*) FROM hub_school_reports WHERE legacy_source_key IN ('
        . implode(', ', array_fill(0, count($reports), '?')) . ')'
    );
    $verify->execute(array_column($reports, 'legacy_source_key'));
    if ((int) $verify->fetchColumn() !== count($reports) - $matchedExisting) {
        throw new RuntimeException('The imported report count did not match the archive manifest.');
    }
    $db->commit();
    fwrite(STDOUT, sprintf("Archive import committed: %d reports.\n", count($new)));
} catch (Throwable $error) {
    if ($db->inTransaction()) $db->rollBack();
    throw $error;
}

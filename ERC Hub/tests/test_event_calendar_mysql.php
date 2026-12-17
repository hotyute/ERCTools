<?php

declare(strict_types=1);

// Run against the installed MySQL driver/schema without ever writing permanent application tables.
if (PHP_SAPI !== 'cli') exit(77);
$root = realpath($argv[1] ?? dirname(__DIR__));
if ($root === false) throw new RuntimeException('Choose an installed Hub root.');
$configPath = $argv[2] ?? (getenv('ERC_HUB_CONFIG') ?: $root . '/config/config.php');
if (!is_file($configPath)) throw new RuntimeException('Choose the installed Hub configuration file.');
require $root . '/src/Database.php';
require $root . '/src/EventCalendarRepository.php';
require $root . '/src/RotaRepository.php';
$config = require $configPath;
// The web account deliberately lacks CREATE TEMPORARY TABLES. An existing private
// deployment configuration can supply test-only credentials without changing its grants.
if (isset($argv[3])) {
    $raw = (string) file_get_contents($argv[3]);
    $admin = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw), true, 32, JSON_THROW_ON_ERROR);
    $parts = [];
    foreach (explode(';', (string) ($admin['databaseConnectionString'] ?? '')) as $part) {
        if (str_contains($part, '=')) {
            [$name, $value] = array_map('trim', explode('=', $part, 2));
            $parts[strtoupper($name)] = $value;
        }
    }
    if (empty($parts['UID']) || !isset($parts['PWD'])) throw new RuntimeException('The test database credentials are incomplete.');
    $config['database']['username'] = $parts['UID'];
    $config['database']['password'] = $parts['PWD'];
    unset($raw, $admin, $parts);
}
$db = (new ERCHub\Database($config['database']))->pdo();
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') throw new RuntimeException('This check requires MySQL.');
$db->exec("SET SESSION sql_mode = CONCAT_WS(',', @@SESSION.sql_mode, 'STRICT_TRANS_TABLES')");
$tables = ['hub_event_calendar_events', 'hub_event_calendar_history', 'hub_live_revisions', 'rota_audit_log', 'rota_bank_holidays', 'rota_day_notes', 'rota_day_note_repeats', 'hub_repeat_exceptions'];
$temporary = [];
$check = static function (bool $valid, string $message): void {
    if (!$valid) throw new RuntimeException($message);
};
if (($argv[4] ?? '') === '--installed') {
    $column=$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='hub_event_calendar_events' AND COLUMN_NAME='text_format_json'")->fetchColumn();
    $check((int)$column===1,'Installed event formatting column is missing.');
    $column=$db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='hub_event_calendar_events' AND COLUMN_NAME='rota_title'")->fetchColumn();
    $check($column==='YES','Installed Rota Title must be optional.');
    $columns = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='hub_event_calendar_events' AND COLUMN_NAME IN ('repeat_weekend_direction', 'repeat_weekend_weekday')
        AND IS_NULLABLE='YES'")->fetchColumn();
    $check((int) $columns === 2, 'Installed weekend options must be optional.');
    $column = $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='hub_event_calendar_events' AND COLUMN_NAME='repeat_move_for'")->fetchColumn();
    $check($column === 'YES', 'Installed Bank Holiday options must preserve existing weekend rules.');
    $column = $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='hub_event_calendar_events' AND COLUMN_NAME='repeat_missing_date_direction'")->fetchColumn();
    $check($column === 'YES', 'Installed missing-date options must be optional.');
}
try {
    foreach ($tables as $table) {
        // MySQL disallows CREATE ... LIKE when source and destination names match.
        // Clone to a private temporary name first; its DDL has no foreign keys.
        $template = 'erc_event_test_' . $table;
        $db->exec('CREATE TEMPORARY TABLE ' . $template . ' LIKE ' . $table);
        $temporary[] = $template;
        $definition = $db->query('SHOW CREATE TABLE ' . $template)->fetch(PDO::FETCH_NUM);
        $check(str_contains(strtoupper($definition[1]), 'CREATE TEMPORARY TABLE'), 'Refusing to clone a permanent table.');
        $shadow = str_replace('`' . $template . '`', '`' . $table . '`', $definition[1]);
        $check($shadow !== $definition[1], 'Could not name the isolated temporary table.');
        $db->exec($shadow);
        $temporary[] = $table;
        $definition = $db->query('SHOW CREATE TABLE ' . $table)->fetch(PDO::FETCH_NUM);
        $check(str_contains(strtoupper($definition[1]), 'CREATE TEMPORARY TABLE'), 'Refusing to test against a permanent table.');
    }
    $db->exec('ALTER TABLE hub_event_calendar_events ADD COLUMN IF NOT EXISTS text_format_json TEXT NULL AFTER description');
    $db->exec(file_get_contents($root . '/database/migrations/20261112-event-rota-title.sql'));
    $db->exec(file_get_contents($root . '/database/migrations/20261120-event-calendar-weekends.sql'));
    $db->exec(file_get_contents($root . '/database/migrations/20261120-event-calendar-bank-holidays.sql'));
    $db->exec(file_get_contents($root . '/database/migrations/20261120-event-calendar-missing-dates.sql'));
    // CREATE LIKE does not copy foreign keys. Only verified temporary tables are written below.
    $db->exec("INSERT INTO hub_live_revisions (channel, revision) VALUES ('event-calendar', 0)");
    $repo = new ERCHub\EventCalendarRepository($db);
    $manager = ['id' => 1, 'username' => 'isolated-calendar-test', 'position' => 'Administrator',
        'can_manage_event_calendar' => true, 'can_edit_rota' => true];
    $base = ['title' => 'Isolated calendar save regression', 'start_date' => '2031-04-01', 'end_date' => '2031-04-01',
        'start_time' => '09:00', 'end_time' => '10:00'];
    foreach ([true, false] as $allDay) foreach ([false, true] as $linkedRota) {
        $event = $repo->save(null, $base + ['all_day' => $allDay, 'linked_rota' => $linkedRota], $manager);
        $check($event['all_day'] === $allDay && $event['linked_rota'] === $linkedRota, 'Event flags changed on create.');
        $event = $repo->save($event['id'], ['version' => $event['version'], 'all_day' => !$allDay,
            'linked_rota' => !$linkedRota, 'start_time' => '09:00', 'end_time' => '10:00'], $manager);
        $check($event['all_day'] === !$allDay && $event['linked_rota'] === !$linkedRota, 'Event flags changed on edit.');
        $onRota = array_filter($repo->rotaDays($manager, '2031-04-01', '2031-04-01')['2031-04-01'] ?? [],
            static fn (array $item): bool => $item['id'] === $event['id']);
        $check((bool) $onRota === !$linkedRota, 'Rota linking/unlinking did not follow the saved flag.');
        $history = $event['history'][0];
        $check($history['summary'] === 'Event updated', 'Updated event history is missing.');
    }
    $auditCount = (int) $db->query('SELECT COUNT(*) FROM rota_audit_log')->fetchColumn();
    $calendarOnlyManager = array_replace($manager, ['can_edit_rota' => false]);
    $standalone = $repo->save(null, $base + ['all_day' => false, 'linked_rota' => false], $calendarOnlyManager);
    $standalone = $repo->save($standalone['id'], ['version' => $standalone['version'], 'title' => 'Updated standalone event'], $calendarOnlyManager);
    $check($standalone['linked_rota'] === false && $standalone['all_day'] === false, 'A calendar manager without Rota powers could not save.');
    $check((int) $db->query('SELECT COUNT(*) FROM rota_audit_log')->fetchColumn() === $auditCount, 'A calendar-only save changed the Rota audit.');
    $styled=$repo->save(null,$base+['text_format'=>['title'=>['text_color'=>'#123456','font_size_px'=>18,'is_bold'=>false],'description'=>['font_size_px'=>16,'is_underline'=>true]]],$manager);
    $check($styled['text_format']['title']['text_color']==='#123456' && $styled['text_format']['description']['is_underline'],'Formatting did not round-trip on MySQL.');
    $styled=$repo->save($styled['id'],['version'=>$styled['version'],'linked_rota'=>true,'rota_title'=>'Short Rota label'],$manager);
    $linked=array_values(array_filter($repo->rotaDays($manager,'2031-04-01','2031-04-01')['2031-04-01'],static fn(array $e):bool=>$e['id']===$styled['id']))[0];
    $check($linked['text_format']===$styled['text_format'],'A Rota link erased event formatting on MySQL.');
    $check($linked['title']==='Short Rota label' && $styled['title']===$base['title'],'Rota Title did not round-trip separately on MySQL.');
    $styled=$repo->save($styled['id'],['version'=>$styled['version'],'text_format'=>[], 'rota_title'=>null],$manager);
    $check($styled['text_format']['title']['text_color']==='' && $styled['text_format']['description']['font_size_px']===null,'Formatting reset failed on MySQL.');
    $linked=array_values(array_filter($repo->rotaDays($manager,'2031-04-01','2031-04-01')['2031-04-01'],static fn(array $e):bool=>$e['id']===$styled['id']))[0];
    $check($styled['rota_title']===null && $linked['title']===$styled['title'],'Resetting the Rota Title must restore the event title on MySQL.');
    $weekend = $repo->save(null, array_replace($base, [
        'start_date' => '2031-04-06', 'end_date' => '2031-04-07', 'repeat_rule' => 'weekly', 'repeat_until' => '2031-04-06',
        'repeat_weekend_direction' => 'forward', 'repeat_weekend_weekday' => 2, 'linked_rota' => true,
    ]), $manager);
    $check($weekend['repeat_weekend_weekday'] === 2 && $weekend['first_occurrence_start'] === '2031-04-08'
        && array_keys($repo->rotaDays($manager, '2031-04-08', '2031-04-09')) === ['2031-04-08', '2031-04-09'],
        'A final weekend repeat must round-trip and span its new Rota days on MySQL.');
    $weekend = $repo->save($weekend['id'], ['version' => $weekend['version'], 'repeat_weekend_direction' => 'backward',
        'repeat_weekend_weekday' => 1], $manager);
    $check($weekend['first_occurrence_start'] === '2031-03-31'
        && count($repo->overview($manager, '2031-03-31', '2031-03-31')['events']) === 1,
        'A moved repeat must be found before the stored start date on MySQL.');

    $series = $repo->save(null, array_replace($base, [
        'title' => 'Bank Holiday-linked repeat', 'start_date' => '2031-04-06', 'end_date' => '2031-04-06',
        'repeat_rule' => 'weekly', 'repeat_until' => '2031-04-06', 'repeat_weekend_direction' => 'forward',
        'repeat_move_for' => 'weekends_and_bank_holidays', 'linked_rota' => true,
    ]), $manager);
    $rota = new ERCHub\RotaRepository($db, 'Europe/London', eventCalendar: $repo);
    $revision = static fn (): int => (int) $db->query("SELECT revision FROM hub_live_revisions WHERE channel='event-calendar'")->fetchColumn();
    $beforeRevision = $revision();
    $beforeRotaRevision = $rota->revision('2031-05');
    $rota->saveDaySettings(['date' => '2031-04-07', 'bank_holiday' => true, 'bank_holiday_title' => 'Test Rota holiday'], $manager);
    $check($revision() === $beforeRevision + 1 && $rota->revision('2031-05') > $beforeRotaRevision,
        'Adding a Bank Holiday must refresh the Calendar and linked Rota views across months.');
    $check($repo->detail($series['id'], $manager)['first_occurrence_start'] === '2031-04-08'
        && in_array($series['id'], array_column($repo->rotaDays($manager, '2031-04-08', '2031-04-08')['2031-04-08'], 'id'), true),
        'The calendar and Rota must both follow the date entered in Rota Day Settings.');
    $rota->saveDaySettings(['date' => '2031-04-07', 'bank_holiday' => true, 'bank_holiday_title' => 'Renamed holiday'], $manager);
    $check($revision() === $beforeRevision + 1, 'Changing only the holiday label should preserve the Calendar revision.');
    $rota->saveDaySettings(['date' => '2031-04-07', 'bank_holiday' => false], $manager);
    $check($revision() === $beforeRevision + 2 && $repo->detail($series['id'], $manager)['first_occurrence_start'] === '2031-04-07',
        'Removing the holiday must recalculate the linked occurrence and refresh the Calendar.');
    $monthEnd = $repo->save(null, array_replace($base, [
        'title' => 'Month-end on MySQL', 'start_date' => '2031-01-31', 'end_date' => '2031-01-31',
        'repeat_rule' => 'monthly', 'repeat_until' => '2031-02-28', 'repeat_missing_date_direction' => 'forward',
        'linked_rota' => true,
    ]), $manager);
    $check($monthEnd['repeat_missing_date_direction'] === 'forward'
        && array_keys($repo->rotaDays($manager, '2031-03-01', '2031-03-01')) === ['2031-03-01'],
        'A missing date must move past the month-end cutoff and appear on its linked Rota day.');
    $monthEnd = $repo->save($monthEnd['id'], ['version' => $monthEnd['version'], 'repeat_missing_date_direction' => 'backward'], $manager);
    $check($monthEnd['repeat_missing_date_direction'] === 'backward'
        && array_keys($repo->rotaDays($manager, '2031-02-28', '2031-03-01')) === ['2031-02-28'],
        'Editing the missing date direction must move the Rota badge and remove it from the previous date.');
    echo "MySQL calendar regression passed: missing dates, weekend repeats, Rota Bank Holidays, live updates, links and history. Temporary tables only.\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
    foreach (array_reverse($temporary) as $table) $db->exec('DROP TEMPORARY TABLE IF EXISTS ' . $table);
}

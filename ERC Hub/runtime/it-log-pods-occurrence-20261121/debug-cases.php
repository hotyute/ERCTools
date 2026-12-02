<?php

declare(strict_types=1);

function itFaultEditingCases(PDO $db, ERCHub\ITFaultRepository $repo): void
{
    $check = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
    $snapshot = static fn (): array => array_map(static fn (string $table): array => $db->query('SELECT * FROM ' . $table . ' ORDER BY id')->fetchAll(),
        ['hub_it_faults', 'hub_it_fault_events', 'hub_notifications']);
    $reject = static function (callable $action) use ($check, $snapshot): void {
        $before = $snapshot();
        $denied = false;
        try { $action(); } catch (InvalidArgumentException|RuntimeException) { $denied = true; }
        $check($denied && $before === $snapshot(), 'Rejected IT edits must not change entries, history or notifications.');
    };
    $admin = ['id' => 1, 'position' => 'Administrator', 'can_manage_it_faults' => true];
    $manager = ['id' => 2, 'position' => 'ERC', 'can_manage_it_faults' => true];
    $reporter = ['id' => 3, 'position' => 'ERC'];
    $assignee = ['id' => 4, 'position' => 'ERC'];
    $beforeDetails = str_repeat('Previous detailed troubleshooting information. ', 20);
    $afterDetails = trim(str_repeat('Updated detailed troubleshooting information. ', 25));
    $db->prepare("INSERT INTO hub_it_faults (id,title,description,category,component,priority,location,asset_name,reporter_user_id,assigned_to_user_id)
        VALUES (101,'Another Person’s IT Report',?,'Issue','Network','normal','Control Room','Pod 3',3,4)")->execute([$beforeDetails]);
    $db->exec("INSERT INTO hub_it_faults (id,title,description,category,component,priority,asset_name,reporter_user_id,source_reporter_name,source_reported_on,legacy_source_key,legacy_category)
        VALUES (102,'Historical IT Entry','','Issue','Previous Component','normal','Service Laptop',NULL,'Former Colleague','2026-01-14','edit-test-import','Old Category')");
    $initial = $repo->detail(101, $manager)['fault'];
    $check($repo->detail(101, $admin)['can_manage'] && $repo->detail(101, $manager)['can_manage'], 'Admins and powered accounts need edit access to other people’s entries.');
    $check(!$repo->detail(101, $reporter)['can_manage'] && !$repo->detail(101, $assignee)['can_manage'], 'Being reporter or assignee must not grant manager edit controls.');
    foreach ([$reporter, $assignee, ['id' => 4, 'position' => 'Observer', 'can_manage_it_faults' => true,
        'observer_modules' => ['it_faults'], 'observer_write_modules' => ['it_faults']]] as $actor) {
        $reject(fn () => $repo->update(101, ['revision' => $initial['revision'], 'title' => 'Forbidden Edit'], $actor));
    }
    $payload = ['revision' => $initial['revision'], 'title' => 'Corrected IT Entry', 'description' => $afterDetails,
        'category' => 'Suggestion', 'component' => 'Software', 'priority' => 'high', 'location' => 'Office', 'asset_name' => 'Pod 5, Pod 10',
        'reporter_user_id' => 1, 'source_reporter_name' => 'Must Not Replace Attribution'];
    $saved = $repo->update(101, $payload, $manager);
    foreach (['title', 'description', 'category', 'component', 'priority', 'location', 'asset_name'] as $field) {
        $check($saved['fault'][$field] === $payload[$field], 'IT edit did not save ' . $field . '.');
    }
    foreach (['reporter_user_id', 'assigned_to_user_id', 'status', 'created_at', 'source_reporter_name', 'source_reported_on', 'legacy_source_key'] as $field) {
        $check($saved['fault'][$field] === $initial[$field], 'An IT edit changed protected attribution or workflow: ' . $field . '.');
    }
    $edits = array_values(array_filter($saved['events'], static fn (array $event): bool => $event['event_type'] === 'entry_edited'));
    $check(count($edits) === 1 && $edits[0]['actor_user_id'] === 2, 'The editor must be attributed in the permanent history.');
    $check(str_contains($edits[0]['message'], $beforeDetails) && str_contains($edits[0]['message'], $afterDetails), 'Before/after history must retain full descriptions beyond 255 characters.');
    $check(str_contains($edits[0]['message'], "Before: Pod 3\nAfter: Pod 5, Pod 10"), 'History must record the complete Pod selection.');
    $payload['revision'] = $saved['fault']['revision'];
    $payload['asset_name'] = 'Pod 10, Pod 5, Pod 10';
    $unchanged = $snapshot();
    $repo->update(101, $payload, $manager);
    $check($snapshot() === $unchanged, 'An unchanged edit must not create history, revisions or notifications.');
    $reject(fn () => $repo->update(101, ['title' => 'Missing Revision'], $manager));
    $reject(fn () => $repo->update(101, ['revision' => $initial['revision'], 'title' => 'Stale Edit'], $admin));
    foreach (['title' => 'x', 'description' => 'Short', 'category' => 'Invalid', 'component' => 'Invalid', 'asset_name' => 'Pod 5, Invalid', 'location' => []] as $field => $value) {
        $reject(fn () => $repo->update(101, ['revision' => $saved['fault']['revision'], $field => $value], $manager));
    }
    $allPods = implode(', ', array_map(static fn (int $number): string => "Pod $number", range(1, 10)));
    $adminEdit = $repo->update(101, ['revision' => $saved['fault']['revision'], 'title' => 'Administrator Correction', 'asset_name' => $allPods], $admin);
    $check($adminEdit['fault']['title'] === 'Administrator Correction', 'An Administrator could not edit another reporter’s entry.');
    $check($adminEdit['fault']['asset_name'] === $allPods, 'The IT entry must support all ten Pods.');
    $check($adminEdit['fault']['asset_label'] === 'All Pods', 'An entry affecting every Pod should get the compact display label.');

    $legacyBefore = $repo->detail(102, $manager)['fault'];
    $legacy = $repo->update(102, ['revision' => $legacyBefore['revision'], 'location' => 'Archive Office'], $manager)['fault'];
    foreach (['description', 'asset_name', 'component', 'source_reporter_name', 'source_reported_on', 'legacy_source_key', 'legacy_category', 'occurred_at'] as $field) {
        $check($legacy[$field] === $legacyBefore[$field], 'Editing a historical entry must preserve its original ' . $field . '.');
    }
    $check($legacy['occurred_at'] === null && $legacy['created_label'] === '14 Jan 2026', 'An imported date should retain its date-only precision.');
    $reject(fn () => $repo->create(1, ['title' => 'A New Entry', 'description' => 'A useful new description', 'asset_name' => 'Service Laptop'], $admin));
    $reject(fn () => $repo->create(1, ['title' => 'A New Entry', 'description' => 'Short', 'asset_name' => 'Pod 1'], $admin));

    $newEntry = ['title' => 'A Fault across All Pods', 'description' => 'A shared connection fault on the network.', 'asset_name' => 'All Pods'];
    foreach (['2026-11-31T12:15', '2026-03-29T01:25', ['2026-07-13T15:36']] as $badDate) {
        $reject(fn () => $repo->create(3, $newEntry + ['occurred_at' => $badDate], $reporter));
    }
    $created = $repo->create(3, $newEntry + ['occurred_at' => '2026-07-13T15:36'], $reporter);
    $check($created['asset_name'] === $allPods && $created['asset_label'] === 'All Pods', 'All Pods must include every individual Pod in the saved entry.');
    $check($created['occurred_at'] === '2026-07-13T14:36:00Z' && $created['occurred_label'] === '13 Jul 2026, 15:36', 'Occurrence time did not round trip from BST through UTC.');
    $check($created['created_at'] !== $created['occurred_at'], 'Saving a backdated occurrence must preserve the new entry’s logged time.');
    $recordedMonth = (new DateTimeImmutable($created['created_at']))->setTimezone(new DateTimeZone('Europe/London'))->format('Y-m');
    $period = (new ReflectionMethod($repo, 'monthContext'))->invoke($repo, $recordedMonth);
    $allRows = $db->query("SELECT id, created_at, deleted_at FROM hub_it_faults ORDER BY id")->fetchAll();
    $overview = $repo->overview($manager, $recordedMonth);
    fwrite(STDERR, json_encode([
        'created_id' => $created['id'], 'created_at' => $created['created_at'], 'period' => $period,
        'overview_ids' => array_column($overview['faults'], 'id'), 'fixture_rows' => $allRows,
    ], JSON_THROW_ON_ERROR) . "\n");
    $listed = array_column($repo->overview($manager, $recordedMonth)['faults'], null, 'id')[$created['id']];
    $check($listed['occurred_label'] === $created['occurred_label'] && $listed['asset_label'] === 'All Pods', 'The log must include the occurrence and All Pods label.');
    $reject(fn () => $repo->update($created['id'], ['occurred_at' => '2026-11-20T17:18'], $manager));
    $corrected = $repo->update($created['id'], ['revision' => $created['revision'], 'occurred_at' => '2026-11-20T17:18'], $manager);
    $check($corrected['fault']['occurred_at'] === '2026-11-20T17:18:00Z' && $corrected['fault']['created_at'] === $created['created_at'], 'Editing the occurrence must update the right timestamp.');
    $lastEvent = end($corrected['events']);
    $check($lastEvent['event_type'] === 'entry_edited' && str_contains($lastEvent['message'], "Occurred At\nBefore: 13 Jul 2026, 15:36\nAfter: 20 Nov 2026, 17:18"), 'Occurrence edits must be recorded in the history in UK time.');
    $workflowUpdate = $repo->update($created['id'], ['status' => 'investigating'], $manager)['fault'];
    $check($workflowUpdate['occurred_at'] === $corrected['fault']['occurred_at'], 'A progress update must preserve the occurrence time.');

    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $db->exec("CREATE TEMP TRIGGER fail_it_edit_audit BEFORE INSERT ON hub_it_fault_events WHEN NEW.event_type='entry_edited' BEGIN SELECT RAISE(ABORT,'Audit failure'); END");
        $reject(fn () => $repo->update(101, ['revision' => $adminEdit['fault']['revision'], 'title' => 'Must Roll Back', 'priority' => 'low'], $manager));
        $db->exec('DROP TRIGGER fail_it_edit_audit');
        $check(!$db->inTransaction(), 'An audit failure left the edit transaction open.');
    }
    $db->exec("UPDATE hub_it_faults SET deleted_at = CURRENT_TIMESTAMP WHERE id = 101");
    $reject(fn () => $repo->update(101, ['revision' => $adminEdit['fault']['revision'], 'title' => 'Deleted Edit'], $manager));
}

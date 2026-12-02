<?php

declare(strict_types=1);

require __DIR__ . '/test_hours_tracker_audit.php';

$insert = $db->prepare("INSERT INTO hub_leave_hours_entries
    (id,creditor_user_id,entry_type,minutes,occurred_on,note,status,submitted_by_user_id)
    VALUES (?,?,'earned',1,'2026-10-13',?,'approved',1)");
$insert->execute([998, 3, 'Other person private history']);
$insert->execute([999, 2, 'Old owned history']);
for ($id = 1000; $id <= 1300; ++$id) $insert->execute([$id, 2, 'Recent owned history']);
$ordinary = $repo->overview($alice);
$check(!in_array(999, array_column($ordinary['entries'], 'id'), true), 'The normal compact history window changed.');
$focused = $repo->overview($alice, 999);
$check(in_array(999, array_column($focused['entries'], 'id'), true) && count($focused['entries']) === 301, 'An old owned search result did not load alongside current history.');
$check(!in_array(998, array_column($repo->overview($alice, 998)['entries'], 'id'), true), 'A focused ID exposed another person’s private hours history.');
$auditInsert = $db->prepare("INSERT INTO rota_audit_log (id,action,summary,actor_user_id,actor_username,shift_date,created_at)
    VALUES (?,'rota_hours_deducted','Search audit fixture',1,'admin','2026-10-13',?)");
$auditInsert->execute([999, '2020-01-01 00:00:00']);
for ($id = 1000; $id <= 1100; ++$id) $auditInsert->execute([$id, '2026-10-13 09:00:00']);
$manualInsert = $db->prepare("INSERT INTO hub_leave_hours_entries
    (id,creditor_user_id,entry_type,minutes,occurred_on,note,status,submitted_by_user_id,created_at)
    VALUES (?,2,'adjust_add',1,'2026-10-13','Manual audit fixture','approved',1,'2030-01-01 00:00:00')");
for ($id = 1400; $id <= 1504; ++$id) $manualInsert->execute([$id]);
$recentAudit = $repo->overview($admin)['audit_trail'];
$recentRota = array_filter($recentAudit, static fn (array $event): bool => $event['source'] === 'rota');
$check(count($recentRota) === 100 && count($recentAudit) === 200 && in_array('adjustment:1504', array_column($recentAudit, 'key'), true),
    'Each audit tab must have its own independent recent history.');
$check(!in_array('rota:999', array_column($recentAudit, 'key'), true), 'Normal recent Rota audit history was expanded without a focus request.');
$check(in_array('rota:999', array_column($repo->overview($admin, null, 999)['audit_trail'], 'key'), true), 'An older audit search match was not included.');
$check($repo->overview($alice, null, 999)['audit_trail'] === [], 'An audit focus ID bypassed administrator-only access.');
$db->exec("INSERT INTO rota_audit_log (id,action,summary,created_at) VALUES (997,'private_note_reply_added','Private discussion','2020-01-01 00:00:00')");
$check(!in_array('rota:997', array_column($repo->overview($admin, null, 997)['audit_trail'], 'key'), true), 'Audit focus included unrelated private discussions.');
echo "Hours search focus: old owned history and authorized audit events, unchanged normal windows, cross-account/privacy guards passed.\n";

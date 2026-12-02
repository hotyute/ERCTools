<?php

declare(strict_types=1);

// Reuse the complete rota fixture, including its assignment/reuse regressions.
ob_start();
require __DIR__ . '/test_rota_temporary_staff.php';
ob_end_clean();
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('ALTER TABLE rota_audit_log ADD COLUMN created_at TEXT DEFAULT NULL');
$db->exec("INSERT INTO users (id, username, display_name, active, position) VALUES
    (3, 'later', 'Later Employee', 1, 'ERC'), (4, 'observer', 'Observer', 1, 'Observer')");
$db->exec("DELETE FROM rota_staff_assignments WHERE staff_id = $permanentId");
$db->exec("INSERT INTO rota_staff_assignments (staff_id, user_id, display_name, team_label, starts_on, ends_on) VALUES
    ($permanentId, 2, 'Rota Reader', 'ERC team', '2026-10-01', '2026-10-15'),
    ($permanentId, 3, 'Later Employee', 'ERC team', '2026-10-16', NULL)");
$later = ['id' => 3, 'username' => 'later', 'position' => 'ERC', 'can_edit_rota' => false];
$observer = ['id' => 4, 'username' => 'observer', 'position' => 'Observer', 'can_edit_rota' => true];
$slot = ['staff_id' => $permanentId, 'date' => '2026-10-07'];
$fails(fn () => $repo->privateNoteReplies($slot + ['note_id' => 999], $reader), 'deleted or replaced');
$fails(fn () => $repo->replyToPrivateNote($slot + ['note_id' => 999, 'content' => 'Before saving'], $reader), 'deleted or replaced');
$note = $repo->savePrivateNote($slot + ['content' => 'A private reminder'], $reader);
$thread = $slot + ['note_id' => $note['id']];
$check($note['reply_count'] === 0 && $repo->privateNoteReplies($thread, $manager)['replies'] === [], 'New note has an unexpected discussion.');
$initialRevision = $repo->revision('2026-10');
$first = $repo->replyToPrivateNote($thread + ['content' => '  My reply <script>not HTML</script>  '], $reader);
$second = $repo->replyToPrivateNote($thread + ['content' => 'Manager response'], $manager);
$check($first['reply_count'] === 1 && $second['reply_count'] === 2, 'Reply counts did not increase.');
$check(array_column($second['replies'], 'author_name') === ['Rota Reader', 'Rota Manager'], 'Reply order or authors are incorrect.');
$check($second['replies'][0]['content'] === 'My reply <script>not HTML</script>', 'Reply text was not trimmed and preserved.');
$readerDiscussion = $repo->privateNoteReplies($thread, $reader);
$check($readerDiscussion['replies'] === $second['replies'], 'Employee cannot read the manager response.');
$check($first['unread_reply_count'] === 0 && $second['unread_reply_count'] === 1 && $readerDiscussion['unread_reply_count'] === 1,
    'Unread counts included the viewer\'s own replies or omitted another author.');
$check($repo->privateNoteReplies($thread, $reader)['unread_reply_count'] === 1, 'Fetching replies marked them read without an acknowledgement.');
$read = $repo->markPrivateNoteRepliesRead($thread + ['through_reply_id' => $readerDiscussion['last_reply_id']], $reader);
$check($read['unread_reply_count'] === 0 && $read['reply_count'] === 2, 'Opening replies did not clear only the unread count.');
$check($repo->privateNoteReplies($thread, $manager)['unread_reply_count'] === 1, 'One viewer reading cleared another viewer\'s unread count.');
$check($repo->month('2026-10', $reader)['private_notes'][$permanentId . ':2026-10-07']['unread_reply_count'] === 0,
    'Read status did not persist in the month response.');
$readRevision = $repo->revision('2026-10');
$repo->markPrivateNoteRepliesRead($thread + ['through_reply_id' => $first['last_reply_id']], $reader);
$check($repo->privateNoteReplies($thread, $reader)['last_read_reply_id'] === $read['last_read_reply_id'], 'A late acknowledgement moved the read cursor backwards.');
$check($repo->revision('2026-10') === $readRevision, 'An unchanged read acknowledgement triggered a live-update loop.');

// A message arriving after the displayed response must stay unread.
$newer = $repo->replyToPrivateNote($thread + ['content' => 'Arrived after opening'], $manager);
$read = $repo->markPrivateNoteRepliesRead($thread + ['through_reply_id' => $readerDiscussion['last_reply_id']], $reader);
$check($read['unread_reply_count'] === 1 && $read['last_reply_id'] === $newer['last_reply_id'], 'Acknowledging displayed replies also cleared a newer unseen reply.');
$repo->markPrivateNoteRepliesRead($thread + ['through_reply_id' => $newer['last_reply_id']], $reader);
$check($repo->revision('2026-10') > $initialRevision, 'Replies did not trigger live rota updates.');
$check(array_filter($repo->recentChanges($manager), static fn (array $item): bool => str_starts_with($item['action'], 'private_note_')) === [], 'A private discussion leaked to the public audit trail.');

foreach ([$later, $observer, ['id' => 0, 'can_edit_rota' => true]] as $notAllowed) {
    $fails(fn () => $repo->privateNoteReplies($thread, $notAllowed), 'Private notes');
    $fails(fn () => $repo->replyToPrivateNote($thread + ['content' => 'Not allowed'], $notAllowed), 'Private notes');
    $fails(fn () => $repo->markPrivateNoteRepliesRead($thread + ['through_reply_id' => $newer['last_reply_id']], $notAllowed), 'Private notes');
    $check($repo->month('2026-10', $notAllowed)['private_notes'] === [], 'An unauthorised viewer received note contents or reply counts.');
}
foreach (['', '  ', str_repeat('a', 4001)] as $invalidContent) {
    $fails(fn () => $repo->replyToPrivateNote($thread + ['content' => $invalidContent], $reader), '1 and 4,000');
}
$fails(fn () => $repo->privateNoteReplies(['staff_id' => $permanentId, 'date' => 'bad', 'note_id' => $note['id']], $reader), 'saved private');
$fails(fn () => $repo->markPrivateNoteRepliesRead($thread + ['through_reply_id' => -1], $reader), 'last displayed');
$fails(fn () => $repo->markPrivateNoteRepliesRead($thread + ['through_reply_id' => 99999], $reader), 'does not belong');
$check($repo->privateNoteReplies($thread, $reader)['reply_count'] === 3, 'A denied/invalid reply changed the discussion.');
$edited = $repo->savePrivateNote($slot + ['content' => 'Edited note, same discussion'], $reader);
$check($edited['id'] === $note['id'] && $edited['reply_count'] === 3 && $edited['unread_reply_count'] === 0, 'Editing a note detached its replies or reset read status.');
$check($repo->month('2026-10', $reader)['private_notes'][$permanentId . ':2026-10-07']['reply_count'] === 3, 'Month response omitted the count for the authorised employee.');

// Ownership is determined by the note date, not who currently holds the slot.
$futureSlot = ['staff_id' => $permanentId, 'date' => '2026-10-17'];
$futureNote = $repo->savePrivateNote($futureSlot + ['content' => 'Later occupant note'], $manager);
$futureThread = $futureSlot + ['note_id' => $futureNote['id']];
$repo->replyToPrivateNote($futureThread + ['content' => 'Later occupant response'], $later);
$fails(fn () => $repo->markPrivateNoteRepliesRead($thread + ['through_reply_id' => $repo->privateNoteReplies($futureThread, $manager)['last_reply_id']], $reader), 'does not belong');
$fails(fn () => $repo->privateNoteReplies($futureThread, $reader), 'Private notes');
$check(!isset($repo->month('2026-10', $reader)['private_notes'][$permanentId . ':2026-10-17']), 'An earlier occupant received a later occupant discussion.');

$repo->savePrivateNote($slot + ['content' => ''], $reader);
$check((int) $db->query('SELECT COUNT(*) FROM rota_private_note_replies WHERE note_id = ' . $note['id'])->fetchColumn() === 0, 'Deleting the note left its replies behind.');
$check((int) $db->query('SELECT COUNT(*) FROM rota_private_note_reads WHERE note_id = ' . $note['id'])->fetchColumn() === 0, 'Deleting the note left read cursors behind.');
$replacement = $repo->savePrivateNote($slot + ['content' => 'A different note'], $reader);
$check($replacement['id'] !== $note['id'] && $replacement['reply_count'] === 0, 'Recreated note inherited an old discussion.');
$fails(fn () => $repo->replyToPrivateNote($thread + ['content' => 'Stale composer'], $reader), 'deleted or replaced');
$check($repo->privateNoteReplies($slot + ['note_id' => $replacement['id']], $reader)['reply_count'] === 0, 'A stale reply attached to the replacement note.');

// Linking temporary identities retains the note ID and its complete thread.
$target = $repo->addTemporaryStaff($cover('2026-11-02', '2026-11-03', 'Thread target'), $manager);
$source = $repo->addTemporaryStaff($cover('2026-11-05', '2026-11-06', 'Thread source'), $manager);
$sourceSlot = ['staff_id' => $source['id'], 'date' => '2026-11-05'];
$sourceNote = $repo->savePrivateNote($sourceSlot + ['content' => 'Temporary note'], $manager);
$sourceDiscussion = $repo->replyToPrivateNote($sourceSlot + ['note_id' => $sourceNote['id'], 'content' => 'Keep this reply'], $manager);
$repo->markPrivateNoteRepliesRead($sourceSlot + ['note_id' => $sourceNote['id'], 'through_reply_id' => $sourceDiscussion['last_reply_id']], $manager);
$repo->updateStaff($source['id'], ['link_temporary_staff_id' => $target['id'], 'display_name' => 'Thread target', 'team_label' => 'Temporary cover'], $manager);
$linkedDiscussion = $repo->privateNoteReplies(['staff_id' => $target['id'], 'date' => '2026-11-05', 'note_id' => $sourceNote['id']], $manager);
$check($linkedDiscussion['replies'][0]['content'] === 'Keep this reply', 'Linking staff lost the private discussion.');
$check($linkedDiscussion['last_read_reply_id'] === $sourceDiscussion['last_reply_id'], 'Linking staff lost the discussion read cursor.');
$disabled = new ERCHub\RotaRepository($db, 'Europe/London', false);
$fails(fn () => $disabled->privateNoteReplies(['staff_id' => $target['id'], 'date' => '2026-11-05', 'note_id' => $sourceNote['id']], $manager), 'disabled');
$db->exec('DELETE FROM users WHERE id = 3');
$former = $repo->privateNoteReplies($futureThread, $manager)['replies'][0];
$check($former['user_id'] === null && $former['author_name'] === 'Former account', 'Removing an author removed or misattributed the reply.');

echo "Private rota replies: saved-note identity, dated access, Observer restrictions, per-viewer unread counts, monotonic read cursors, unseen-reply races, live revision, public audit privacy, validation, edits, deletion and temporary linking passed.\n";

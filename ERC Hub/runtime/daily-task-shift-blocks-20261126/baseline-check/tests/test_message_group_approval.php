<?php
declare(strict_types=1);
define('ERC_MESSAGE_REPOSITORY_TEST_LIBRARY', true);
require __DIR__ . '/test_private_message_recipients.php';

$db = new MessageTestDatabase();
$db->exec("UPDATE users SET position = 'Administrator' WHERE id = 1");
$notifications = new ERCHub\NotificationRepository($db);
$off = new ERCHub\MessageRepository($db, $notifications);
$on = new ERCHub\MessageRepository($db, $notifications, ['groups_on_approval' => true]);
$admin = ['id' => 1, 'position' => 'Administrator'];
$staff = ['id' => 2, 'position' => 'ERC'];
$other = ['id' => 3, 'position' => 'ERC'];
$observer = ['id' => 5, 'position' => 'Observer', 'observer_modules' => ['messages'], 'observer_message_actions' => []];
$count = static fn () => (int) $db->query('SELECT COUNT(*) FROM hub_message_group_requests')->fetchColumn();

messageCheck(!$off->overview(2)['group_creation']['requests_enabled'], 'Group requests must default to off.');
messageReject(fn () => $off->startGroup(2, [1,3], 'Forbidden', '', $staff), 'Only Administrators');
messageReject(fn () => $off->startGroup(2, [1,3], 'Spoofed admin', '', ['id'=>2,'position'=>'Administrator']), 'Only Administrators');
messageCheck($count() === 0 && messageCounts($db) === [0,0,0,0], 'Off policy left request/group data.');
$direct = $off->startGroup(1, [2,3], 'Admin Group', 'Admin welcome', $admin);
messageCheck($direct['data']['conversation']['is_group'] && !$count(), 'Administrators should create groups directly.');
$before = messageCounts($db);
$request = $on->startGroup(2, [1,3], 'Proposed Group', '', $staff);
$id = $request['group_request_id'];
messageCheck($request['approval_pending'] && $count() === 1, 'Staff creation did not become a pending request.');
messageCheck(array_slice(messageCounts($db), 0, 2) === array_slice($before, 0, 2), 'A pending group created messages or a conversation.');
messageCheck(count($on->groupRequests(1)) === 1 && count($on->groupRequests(2)) === 1 && $on->groupRequests(3) === [], 'Requests leaked to unrelated staff.');
$adminNotice = $db->query("SELECT * FROM hub_notifications WHERE type = 'private_message_group_request'")->fetchAll();
messageCheck(count($adminNotice) === 1 && (int) $adminNotice[0]['user_id'] === 1, 'Requests must notify administrators, not proposed members.');
messageReject(fn () => $on->startGroup(2, [1,3], 'proposed group', '', $staff), 'already have a group');
messageReject(fn () => $on->startGroup(2, [1,3], 'Needs review', 'Do not silently discard this message', $staff), 'without messages or attachments');
messageReject(fn () => $on->startGroup(5, [1,3], 'Read Only', '', $observer), 'cannot start');
messageReject(fn () => $on->reviewGroupRequest($id, 'approve', $staff), 'Only Administrators');
messageReject(fn () => $on->reviewGroupRequest($id, 'approve', ['id'=>2,'position'=>'Administrator']), 'Only Administrators');
messageReject(fn () => $on->reviewGroupRequest($id, 'invalid', $admin), 'Approve or Reject');
messageCheck($count() === 1 && !$db->inTransaction(), 'Denied operations changed requests or left a transaction.');

// Approval still works when the switch is off: only an administrator creates it.
$approved = $off->reviewGroupRequest($id, 'approve', $admin);
$group = $approved['conversation_id'];
$detail = $on->conversation($group, 2);
messageCheck((int) $detail['conversation']['created_by_user_id'] === 2, 'The requester lost group ownership.');
messageCheck(array_column($detail['messages'], 'system_event') === ['group_created','group_approved'], 'Approval needs immutable creation and approval notices, not an invented first message.');
messageCheck($on->groupRequests(1) === [] && $on->groupRequests(2) === [], 'Reviewed requests remained pending.');
$before = messageCounts($db);
messageReject(fn () => $off->reviewGroupRequest($id, 'approve', $admin), 'no longer awaiting');
messageCheck(messageCounts($db) === $before, 'Repeated approval created a second group.');
$off->reply($group, 2, 'An existing approved group still works with the switch off', null, $staff);
$row = $db->query('SELECT * FROM hub_message_group_requests WHERE id = ' . $id)->fetch();
messageCheck($row['status'] === 'approved' && (int) $row['reviewed_by_user_id'] === 1 && (int) $row['conversation_id'] === $group, 'Approval attribution/history was not retained.');

// Permission, membership and block validation is repeated at approval time.
$pending = $on->startGroup(2, [1,3], 'Blocked Later', '', $staff)['group_request_id'];
$db->exec('INSERT INTO hub_message_blocks VALUES (1,3)');
$before = messageCounts($db);
messageReject(fn () => $on->reviewGroupRequest($pending, 'approve', $admin), 'not currently receiving');
messageCheck(messageCounts($db) === $before && !$db->inTransaction(), 'A blocked approval partially created a group.');
$db->exec('DELETE FROM hub_message_blocks');
$db->exec('UPDATE users SET active = 0 WHERE id = 3');
messageReject(fn () => $on->reviewGroupRequest($pending, 'approve', $admin), 'active ERC account');
$db->exec('UPDATE users SET active = 1 WHERE id = 3');
$before = messageCounts($db);
$on->reviewGroupRequest($pending, 'reject', $admin);
messageCheck(array_slice(messageCounts($db), 0, 2) === array_slice($before, 0, 2), 'Declining created a group or messages.');
messageCheck($db->query('SELECT status FROM hub_message_group_requests WHERE id = ' . $pending)->fetchColumn() === 'rejected', 'Decline was not recorded.');
messageCheck((int) $db->query("SELECT COUNT(*) FROM hub_notifications WHERE type = 'private_message_group_review' AND user_id = 2")->fetchColumn() === 2, 'The requester did not receive approval/decline notifications.');

// Observers retain their granular permissions; revocation before review is honoured.
$db->exec("INSERT INTO hub_observer_module_access VALUES (5,'messages'),(5,'messages:start'),(5,'messages:send')");
$observer['observer_message_actions'] = ['start','send'];
$pending = $on->startGroup(5, [1,2], 'Observer Request', '', $observer)['group_request_id'];
$db->exec("DELETE FROM hub_observer_module_access WHERE user_id = 5 AND module_key = 'messages:start'");
messageReject(fn () => $on->reviewGroupRequest($pending, 'approve', $admin), 'cannot start');
$on->reviewGroupRequest($pending, 'reject', $admin);

// Failed notification/review updates roll back every creation side effect.
$pending = $on->startGroup(2, [1,3], 'Atomic Approval', '', $staff)['group_request_id'];
$before = messageCounts($db);
$db->exec("CREATE TRIGGER fail_group_review BEFORE UPDATE ON hub_message_group_requests BEGIN SELECT RAISE(ABORT, 'Review failure'); END");
try { $on->reviewGroupRequest($pending, 'approve', $admin); throw new RuntimeException('Failed approval accepted.'); }
catch (PDOException $error) { messageCheck(str_contains($error->getMessage(), 'Review failure'), $error->getMessage()); }
$db->exec('DROP TRIGGER fail_group_review');
messageCheck(messageCounts($db) === $before && $db->query('SELECT status FROM hub_message_group_requests WHERE id = ' . $pending)->fetchColumn() === 'pending', 'Failed approval left a group or partial notifications.');
$on->reviewGroupRequest($pending, 'reject', $admin);
$beforeRequests = $count();
$before = messageCounts($db);
$db->exec("CREATE TRIGGER fail_group_request_notice BEFORE INSERT ON hub_notifications WHEN NEW.type = 'private_message_group_request' BEGIN SELECT RAISE(ABORT, 'Notification failure'); END");
try { $on->startGroup(2, [1,3], 'Atomic Request', '', $staff); throw new RuntimeException('Failed request accepted.'); }
catch (PDOException $error) { messageCheck(str_contains($error->getMessage(), 'Notification failure'), $error->getMessage()); }
$db->exec('DROP TRIGGER fail_group_request_notice');
messageCheck($count() === $beforeRequests && messageCounts($db) === $before, 'Failed request notification left a partial request.');
for ($i = 0; $i < 5; $i++) $on->startGroup(2, [1,3], 'Pending ' . $i, '', $staff);
messageReject(fn () => $on->startGroup(2, [1,3], 'Too Many', '', $staff), 'five groups awaiting');
messageCheck(!$db->inTransaction(), 'Approval tests left a transaction open.');
echo "Group approvals: safe defaults, admin-only direct creation, private pending requests, administrator notifications, attributed atomic approvals/declines, existing groups, permissions/revalidation, duplicate and rate guards passed.\n";

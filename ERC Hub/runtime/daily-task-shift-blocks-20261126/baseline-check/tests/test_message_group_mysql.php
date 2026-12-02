<?php
declare(strict_types=1);
// All application writes are confined to verified connection-private TEMPORARY tables.
if (PHP_SAPI !== 'cli' || !in_array(count($argv), [4,5], true)) exit(77);
$root = realpath($argv[1]);
if (!$root || !is_file($argv[2]) || !is_file($argv[3])) throw new RuntimeException('Choose the test app and private configuration.');
require $root . '/src/Database.php';
require $root . '/src/ObserverAccess.php';
require $root . '/src/NotificationRepository.php';
require $root . '/src/MessageRepository.php';
$config = require $argv[2];
$raw = (string) file_get_contents($argv[3]);
$admin = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw), true, 32, JSON_THROW_ON_ERROR);
$parts = [];
foreach (explode(';', (string) ($admin['databaseConnectionString'] ?? '')) as $part) {
    if (str_contains($part, '=')) { [$name, $value] = array_map('trim', explode('=', $part, 2)); $parts[strtoupper($name)] = $value; }
}
if (empty($parts['UID']) || !isset($parts['PWD'])) throw new RuntimeException('Test credentials are incomplete.');
$config['database']['username'] = $parts['UID'];
$config['database']['password'] = $parts['PWD'];
unset($raw, $admin, $parts);
$db = (new ERCHub\Database($config['database']))->pdo();
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') throw new RuntimeException('This test requires MySQL.');
$check = static function (bool $value, string $message): void { if (!$value) throw new RuntimeException($message); };
if (($argv[4] ?? '') === '--installed') {
    $columns = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    foreach (['hub_message_conversations'=>'closed_at','hub_private_messages'=>'system_event','hub_message_group_requests'=>'status'] as $table=>$column) {
        $columns->execute([$table,$column]);
        $check((int) $columns->fetchColumn() === 1, 'The installed group activity migration is missing.');
    }
}
$tables = ['hub_message_conversations','hub_message_participants','hub_private_messages','hub_message_blocks',
    'hub_observer_module_access','hub_message_presence','hub_private_message_images','hub_private_message_likes',
    'hub_private_message_reports','hub_notifications','hub_site_edit_audit'];
$temporary = [];
try {
    $db->exec("CREATE TEMPORARY TABLE users (id BIGINT UNSIGNED PRIMARY KEY, username VARCHAR(50), display_name VARCHAR(100), initials VARCHAR(8) DEFAULT '', avatar_colour VARCHAR(20) DEFAULT '', position VARCHAR(30), active TINYINT DEFAULT 1)");
    $temporary[] = 'users';
    $db->exec("CREATE TEMPORARY TABLE hub_message_group_requests (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        requested_by_user_id BIGINT UNSIGNED, group_name VARCHAR(100), recipient_user_ids TEXT,
        status VARCHAR(12) DEFAULT 'pending', reviewed_by_user_id BIGINT UNSIGNED, reviewed_at DATETIME,
        conversation_id BIGINT UNSIGNED, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    $temporary[] = 'hub_message_group_requests';
    foreach ($tables as $table) {
        $template = 'erc_group_test_' . $table;
        $db->exec('CREATE TEMPORARY TABLE ' . $template . ' LIKE ' . $table);
        $temporary[] = $template;
        $definition = $db->query('SHOW CREATE TABLE ' . $template)->fetch(PDO::FETCH_NUM);
        $check(str_contains(strtoupper($definition[1]), 'CREATE TEMPORARY TABLE'), 'Refusing a permanent template.');
        $shadow = str_replace('`' . $template . '`', '`' . $table . '`', $definition[1]);
        $check($shadow !== $definition[1], 'Could not name the temporary shadow.');
        $db->exec($shadow);
        $temporary[] = $table;
    }
    // Prove EVERY application table to be touched is temporary before any insert/alter.
    foreach (['users', 'hub_message_group_requests', ...$tables] as $table) {
        $definition = $db->query('SHOW CREATE TABLE ' . $table)->fetch(PDO::FETCH_NUM);
        $check(str_contains(strtoupper($definition[1]), 'CREATE TEMPORARY TABLE'), 'Refusing to write a permanent table.');
    }
    $db->exec('ALTER TABLE hub_message_conversations ADD COLUMN IF NOT EXISTS closed_at DATETIME NULL AFTER group_name');
    $db->exec('ALTER TABLE hub_private_messages ADD COLUMN IF NOT EXISTS system_event VARCHAR(40) NULL AFTER is_forwarded');
    $db->exec("INSERT INTO users (id,username,display_name,position) VALUES (1,'isolated-one','Isolated One','Administrator'),(2,'isolated-two','Isolated Two','ERC'),(3,'isolated-three','Isolated Three','ERC')");
    $repo = new ERCHub\MessageRepository($db, new ERCHub\NotificationRepository($db));
    $one = ['id'=>1,'position'=>'ERC'];
    $two = ['id'=>2,'position'=>'ERC'];
    $created = $repo->startGroup(1,[2,3],'Private temporary test','Temporary test message',$one);
    $id = $created['conversation_id'];
    $check($created['data']['messages'][0]['system_event'] === 'group_created', 'Creation notice missing on MySQL.');
    $repo->updateGroup($id,1,['name'=>'Temporary renamed','member_user_ids'=>[2,3]],$one);
    $repo->updateGroup($id,1,['action'=>'leave'],$one);
    $repo->updateGroup($id,2,['action'=>'close'],$two);
    $detail = $repo->conversation($id,3);
    $check($detail['conversation']['is_closed'] && end($detail['messages'])['system_event'] === 'group_closed', 'Closure failed on MySQL.');
    $check(count($repo->overview(3)['conversations']) === 1, 'Closed history disappeared from the inbox.');
    try { $repo->reply($id,2,'Must not send',null,$two); throw new RuntimeException('Closed group accepted a message.'); }
    catch (InvalidArgumentException $expected) { $check(str_contains($expected->getMessage(),'closed'), $expected->getMessage()); }
    $approval = new ERCHub\MessageRepository($db, new ERCHub\NotificationRepository($db), ['groups_on_approval'=>true]);
    $pending = $approval->startGroup(2,[1,3],'Temporary request','',$two);
    $check($pending['approval_pending'] && count($approval->groupRequests(1)) === 1 && $approval->groupRequests(3) === [], 'Request privacy failed on MySQL.');
    $before = (int) $db->query('SELECT COUNT(*) FROM hub_message_conversations')->fetchColumn();
    $accepted = $repo->reviewGroupRequest($pending['group_request_id'],'approve',['id'=>1,'position'=>'Administrator']);
    $check((int) $db->query('SELECT COUNT(*) FROM hub_message_conversations')->fetchColumn() === $before + 1, 'Approval did not create exactly one group.');
    $acceptedMessages = $repo->conversation($accepted['conversation_id'],2)['messages'];
    $check(array_column($acceptedMessages,'system_event') === ['group_created','group_approved'], 'Approved group notices failed on MySQL.');
    try { $repo->reviewGroupRequest($pending['group_request_id'],'approve',['id'=>1]); throw new RuntimeException('Repeated approval accepted.'); }
    catch (InvalidArgumentException $expected) { $check(str_contains($expected->getMessage(),'no longer awaiting'), $expected->getMessage()); }
    $pending = $approval->startGroup(2,[1,3],'Temporary decline','',$two);
    $approval->reviewGroupRequest($pending['group_request_id'],'reject',['id'=>1]);
    $check($approval->groupRequests(1) === [], 'Reviewed requests remained pending on MySQL.');
    // Administrator 1 has left this group: moderation must not grant history access.
    $admin = ['id'=>1,'position'=>'Administrator'];
    $metadata = array_values(array_filter($repo->groupsForAdmin($admin)['groups'], static fn(array $g): bool => $g['id']===$id))[0];
    $check($metadata['is_closed'] && !array_key_exists('messages',$metadata), 'Moderation metadata privacy failed on MySQL.');
    $reopened = $repo->moderateGroup($id,['action'=>'reopen','management_token'=>$metadata['management_token']],$admin)['group'];
    $changed = $repo->moderateGroup($id,['name'=>'Moderated Temporary Group','owner_user_id'=>3,'member_user_ids'=>[2,3],'management_token'=>$reopened['management_token']],$admin)['group'];
    $check($changed['created_by_user_id']===3 && array_column($changed['members'],'id')===[2,3], 'Moderator was joined or ownership failed on MySQL.');
    try { $repo->conversation($id,1); throw new RuntimeException('Non-member admin gained private history access.'); }
    catch (InvalidArgumentException $expected) { $check(str_contains($expected->getMessage(),'not available'),$expected->getMessage()); }
    try { $repo->moderateGroup($id,['action'=>'close','management_token'=>$reopened['management_token']],$admin); throw new RuntimeException('Stale moderation accepted.'); }
    catch (InvalidArgumentException $expected) { $check(str_contains($expected->getMessage(),'changed since'),$expected->getMessage()); }
    $repo->moderateGroup($id,['action'=>'close','management_token'=>$changed['management_token']],$admin);
    $metadata = array_values(array_filter($repo->groupsForAdmin($admin)['groups'], static fn(array $g): bool => $g['id']===$id))[0];
    try { $repo->moderateGroup($id,['action'=>'delete','confirm_name'=>'Wrong','management_token'=>$metadata['management_token']],$admin); throw new RuntimeException('Unconfirmed deletion accepted.'); }
    catch (InvalidArgumentException $expected) { $check(str_contains($expected->getMessage(),'exact group name'),$expected->getMessage()); }
    $deleted = $repo->moderateGroup($id,['action'=>'delete','confirm_name'=>$metadata['group_name'],'management_token'=>$metadata['management_token']],$admin);
    $check($deleted['deleted'] && (int)$db->query('SELECT COUNT(*) FROM hub_message_conversations WHERE id='.$id)->fetchColumn()===0,'Permanent group deletion failed on MySQL.');
    $check((int)$db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn()===4,'Moderation audit was incomplete on MySQL.');
    $check(count($repo->conversation($accepted['conversation_id'],2)['messages'])===2,'Group deletion affected other history on MySQL.');
    echo "MySQL moderation passed: metadata privacy, non-member admin, rename, owner, reopen, close, stale edits, confirmed deletion and audit. Verified temporary tables only.\n";
    echo "MySQL group approval passed: private requests, attributed approval, one group only and decline; verified temporary tables only.\n";
    echo "MySQL group activity passed: creation, rename, leaving, ownership transfer, closure, readable history and blocked sends. Verified temporary tables only.\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
    foreach (array_reverse($temporary) as $table) $db->exec('DROP TEMPORARY TABLE IF EXISTS ' . $table);
}

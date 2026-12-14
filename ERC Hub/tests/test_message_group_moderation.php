<?php
declare(strict_types=1);
define('ERC_MESSAGE_REPOSITORY_TEST_LIBRARY', true);
require __DIR__ . '/test_private_message_recipients.php';

$db = new MessageTestDatabase();
$db->exec("UPDATE users SET position='Administrator' WHERE id=1;
    INSERT INTO users (id,username,display_name,position) VALUES (6,'moderator','Moderator','Administrator'),(7,'other','Other','ERC')");
$storage = sys_get_temp_dir() . '/erc-group-moderation-' . bin2hex(random_bytes(5));
mkdir($storage, 0700);
$repo = new ERCHub\MessageRepository($db, new ERCHub\NotificationRepository($db), ['image_upload_path'=>$storage]);
$admin = ['id'=>6,'position'=>'Administrator'];
$owner = ['id'=>1,'position'=>'Administrator'];
$group = $repo->startGroup(1,[2,3],'Operations','Confidential previous messages',$owner)['conversation_id'];
$other = $repo->startGroup(1,[2,3],'Keep This Group','Keep this message',$owner)['conversation_id'];
$direct = $repo->start(1,2,'Private direct chat',$owner)['conversation_id'];
$get = static fn (): array => array_values(array_filter($repo->groupsForAdmin($admin)['groups'], static fn(array $g): bool => $g['id']===$group))[0];
$metadata = $get();
messageCheck($metadata['member_count']===3 && $metadata['message_count']===2 && !str_contains(json_encode($metadata),'Confidential'), 'Admin metadata leaked message content or has wrong counts.');
messageCheck(count($repo->groupsForAdmin($admin)['groups'])===2, 'Direct chats appeared in group management.');
messageReject(fn () => $repo->groupsForAdmin(['id'=>2,'position'=>'Administrator']), 'Only Administrators');
messageReject(fn () => $repo->moderateGroup($group,['action'=>'close','management_token'=>$metadata['management_token']],['id'=>2,'position'=>'Administrator']), 'Only Administrators');
messageReject(fn () => $repo->conversation($group,6), 'not available');
messageReject(fn () => $repo->moderateGroup($direct,['action'=>'delete','confirm_name'=>'','management_token'=>$metadata['management_token']],$admin), 'could not be found');
messageReject(fn () => $repo->moderateGroup($group,['action'=>'close'],$admin), 'changed since');
messageCheck(!$db->inTransaction(), 'Failed permissions left an open transaction.');

$repo->reply($group,2,'New post should not invalidate metadata',null,['id'=>2,'position'=>'ERC']);
messageCheck($get()['management_token']===$metadata['management_token'], 'Incoming message invalidated metadata edit.');
$change = ['name'=>'Operations Revised','owner_user_id'=>2,'member_user_ids'=>[2,3,7],'management_token'=>$metadata['management_token']];
$result = $repo->moderateGroup($group,$change,$admin);
messageCheck($result['data']===null && $result['group']['created_by_user_id']===2 && array_column($result['group']['members'],'id')===[2,3,7], 'Moderation silently joined admin, lost owner or members, or leaked history.');
messageReject(fn () => $repo->conversation($group,6), 'not available');
messageReject(fn () => $repo->conversation($group,1), 'not available');
messageCheck(!str_contains(json_encode($repo->conversation($group,7)['messages']),'Confidential'), 'Added member received previous history.');
$events = array_column($repo->conversation($group,2)['messages'],'body');
messageCheck(in_array('Moderator made Two the group owner.',$events,true), 'Ownership change was not attributed to moderator.');
messageCheck((int)$db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn()===1, 'Moderation was not audited.');
messageReject(fn () => $repo->moderateGroup($group,$change,$admin), 'changed since');
$metadata = $get();
$repo->moderateGroup($group,['action'=>'close','management_token'=>$metadata['management_token']],$admin);
messageCheck($get()['is_closed'], 'Admin closure failed.');
messageReject(fn () => $repo->reply($group,2,'Not allowed',null,['id'=>2,'position'=>'ERC']), 'closed');
$metadata=$get();
messageReject(fn () => $repo->moderateGroup($group,['name'=>'No','owner_user_id'=>2,'member_user_ids'=>[2,3],'management_token'=>$metadata['management_token']],$admin), 'closed');
messageReject(fn () => $repo->updateGroup($group,2,['action'=>'reopen'],['id'=>2,'position'=>'ERC']), 'Only Administrators');
$repo->moderateGroup($group,['action'=>'reopen','management_token'=>$metadata['management_token']],$admin);
$detail=$repo->conversation($group,2);
messageCheck(!$detail['conversation']['is_closed'] && end($detail['messages'])['system_event']==='group_reopened', 'Admin reopening missing or not logged.');
$repo->reply($group,2,'Sending works again',null,['id'=>2,'position'=>'ERC']);

// Ownership, Observer access and blocks are validated without widening admin access.
$metadata=$get();
$base=['name'=>'Operations Revised','owner_user_id'=>2,'member_user_ids'=>[2,3,7],'management_token'=>$metadata['management_token']];
messageReject(fn () => $repo->moderateGroup($group,array_replace($base,['owner_user_id'=>6]),$admin), 'selected members');
messageReject(fn () => $repo->moderateGroup($group,array_replace($base,['member_user_ids'=>[2]]),$admin), 'at least two');
messageReject(fn () => $repo->moderateGroup($group,array_replace($base,['member_user_ids'=>[2,4],'owner_user_id'=>4]),$admin), 'active');
messageReject(fn () => $repo->moderateGroup($group,array_replace($base,['member_user_ids'=>[2,5]]),$admin), 'Observer');
$db->exec("INSERT INTO hub_observer_module_access VALUES(5,'messages')");
messageReject(fn () => $repo->moderateGroup($group,array_replace($base,['member_user_ids'=>[2,5],'owner_user_id'=>5]),$admin), 'start');
$db->exec('INSERT INTO hub_message_blocks VALUES(5,2)');
messageReject(fn () => $repo->moderateGroup($group,array_replace($base,['member_user_ids'=>[2,5]]),$admin), 'not currently receiving');
$db->exec('DELETE FROM hub_message_blocks');

// Audit failures must roll back names, members, notices and permanent deletion.
$db->exec("CREATE TRIGGER reject_group_audit BEFORE INSERT ON hub_site_edit_audit BEGIN SELECT RAISE(ABORT,'Audit failure'); END");
foreach ([array_replace($base,['name'=>'Must Roll Back']),['action'=>'delete','confirm_name'=>$metadata['group_name'],'management_token'=>$metadata['management_token']]] as $payload) {
    $before=messageCounts($db);
    try { $repo->moderateGroup($group,$payload,$admin); throw new RuntimeException('Audit failure was ignored.'); }
    catch (PDOException $error) { messageCheck(str_contains($error->getMessage(),'Audit failure'),$error->getMessage()); }
    messageCheck($before===messageCounts($db) && $get()['group_name']==='Operations Revised' && !$db->inTransaction(),'Audit failure left partial changes.');
}
$db->exec('DROP TRIGGER reject_group_audit');

// Confirmed deletion is exact, scoped, includes child rows and removes only its files after commit.
messageReject(fn () => $repo->moderateGroup($group,['action'=>'delete','confirm_name'=>'Wrong','management_token'=>$metadata['management_token']],$admin), 'exact group name');
$messageId=(int)$db->query('SELECT MAX(id) FROM hub_private_messages WHERE conversation_id='.$group)->fetchColumn();
$storageName=str_repeat('a',48).'.png';
file_put_contents($storage.'/'.$storageName,'isolated test attachment');
file_put_contents($storage.'/keep.txt','unrelated file');
$db->prepare('INSERT INTO hub_private_message_images(message_id,storage_name,original_name) VALUES(?,?,?)')->execute([$messageId,$storageName,'proof.png']);
$db->exec("INSERT INTO hub_private_message_likes VALUES($messageId,2); INSERT INTO hub_private_message_reports VALUES($messageId,3)");
$deleted=$repo->moderateGroup($group,['action'=>'delete','confirm_name'=>$metadata['group_name'],'management_token'=>$metadata['management_token']],$admin);
messageCheck($deleted['deleted'] && !$deleted['attachment_cleanup_pending'] && !is_file($storage.'/'.$storageName) && is_file($storage.'/keep.txt'),'Permanent deletion did not safely clean only its files.');
foreach(['hub_message_participants','hub_private_messages','hub_message_presence'] as $table) messageCheck((int)$db->query("SELECT COUNT(*) FROM $table WHERE conversation_id=$group")->fetchColumn()===0,'Group data survived permanent deletion.');
foreach(['hub_private_message_images','hub_private_message_likes','hub_private_message_reports'] as $table) messageCheck((int)$db->query("SELECT COUNT(*) FROM $table WHERE message_id=$messageId")->fetchColumn()===0,'Child data survived deletion.');
$remainingLinks = $db->query("SELECT link_url FROM hub_notifications WHERE type='private_message'")->fetchAll(PDO::FETCH_COLUMN);
messageCheck(count($remainingLinks) > 0 && !array_filter($remainingLinks, static fn (string $link): bool =>
    $link === '/messages?conversation=' . $group || str_starts_with($link, '/messages?conversation=' . $group . '&message=')),
    'Deleting the group left a notification linked to its conversation or messages.');
messageCheck(count($repo->conversation($other,1)['messages'])===2 && count($repo->conversation($direct,1)['messages'])===1,'Deleting a group affected another conversation.');
messageCheck($db->query("SELECT new_value FROM hub_site_edit_audit ORDER BY id DESC LIMIT 1")->fetchColumn()==='permanently_deleted','Permanent deletion audit missing.');
messageCheck(!str_contains(json_encode($db->query('SELECT * FROM hub_site_edit_audit')->fetchAll()),'Confidential'),'Audit retained private message contents.');
messageReject(fn () => $repo->moderateGroup($group,['action'=>'delete','confirm_name'=>$metadata['group_name'],'management_token'=>$metadata['management_token']],$admin),'could not be found');
unlink($storage.'/keep.txt'); rmdir($storage);
echo "Group moderation passed: real-role checks, metadata privacy, stale edits, ownership, membership, join fences, close/reopen, atomic audits and exact scoped deletion.\n";

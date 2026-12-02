<?php
declare(strict_types=1);
define('ERC_MESSAGE_REPOSITORY_TEST_LIBRARY', true);
require __DIR__ . '/test_private_message_recipients.php';

$db = new MessageTestDatabase();
$storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erc-message-selection-' . bin2hex(random_bytes(8));
ERCHub\AttachmentFile::ensureDirectory($storage);
$repo = new ERCHub\MessageRepository($db, new ERCHub\NotificationRepository($db), ['image_upload_path'=>$storage]);
$one = ['id'=>1,'position'=>'ERC'];
$two = ['id'=>2,'position'=>'ERC'];
$observer = ['id'=>5,'position'=>'Observer','observer_modules'=>['messages'],'observer_message_actions'=>[]];
$entries = static function (int $conversation, int $user, ?array $ids = null) use ($repo): array {
    return array_values(array_map(static fn ($m): array => ['id'=>$m['id'],'token'=>$m['selection_token']], array_filter(
        $repo->conversation($conversation,$user)['messages'], static fn ($m): bool => !$m['is_deleted'] && ($ids === null || in_array($m['id'],$ids,true)))));
};
try {
    $first = $repo->start(1,2,'First selected',$one);
    $source = $first['conversation_id'];
    $second = $repo->reply($source,1,'Second selected',null,$one);
    $received = $repo->reply($source,2,'Received from Two',null,$two);
    $selected = $entries($source,1);
    $forward = $repo->applySelection($source,'forward',['messages'=>array_reverse($selected),'recipient_user_ids'=>[3]],$one);
    $target = $forward['conversation_ids'][0];
    $copies = $repo->conversation($target,3)['messages'];
    messageCheck(array_column($copies,'body') === ['First selected','Second selected','Received from Two'], 'Selected forwards lost original order/content.');
    messageCheck(array_reduce($copies, static fn ($ok,$m): bool => $ok && $m['is_forwarded'] && !$m['reply_to_message_id'], true), 'Copied messages missing forwarded flag or leaked reply context.');
    messageCheck($forward['message_count'] === 3, 'Forward count incorrect.');
    messageReject(fn () => $repo->conversation($source,3),'not available');
    $before = messageCounts($db);
    messageReject(fn () => $repo->applySelection($source,'delete',['messages'=>$selected],$one),'only delete messages that you sent');
    messageCheck(messageCounts($db)===$before && !$repo->conversation($source,1)['messages'][0]['is_deleted'],'Mixed-ownership delete partially applied.');
    foreach ([[], [['id'=>0,'token'=>str_repeat('a',64)]], [$selected[0],$selected[0]], [['id'=>1,'token'=>'bad']], array_fill(0,151,$selected[0]), 'bad'] as $invalid) {
        messageReject(fn () => $repo->applySelection($source,'delete',['messages'=>$invalid],$one), is_array($invalid) && count($invalid)>0 && count($invalid)<=150 ? 'valid messages' : 'between 1 and 150');
    }
    $old = $entries($source,1,[$first['message_id'],$second['message_id']]);
    $repo->editMessage($source,$second['message_id'],1,'Changed since selected');
    foreach (['forward','delete'] as $action) {
        $before = messageCounts($db);
        messageReject(fn () => $repo->applySelection($source,$action,['messages'=>$old,'recipient_user_ids'=>[3]],$one),'selected message changed');
        messageCheck(messageCounts($db)===$before && !$db->inTransaction(),'Stale selection left partial data.');
    }
    $fresh = $entries($source,1,[$first['message_id'],$second['message_id']]);
    $before = messageCounts($db);
    $db->exec("CREATE TRIGGER fail_second_forward BEFORE UPDATE OF is_forwarded ON hub_private_messages WHEN NEW.body = 'Changed since selected' BEGIN SELECT RAISE(ABORT,'Second forward failed'); END");
    try { $repo->applySelection($source,'forward',['messages'=>$fresh,'recipient_user_ids'=>[3]],$one); throw new RuntimeException('Failed forward accepted.'); }
    catch (PDOException $e) { messageCheck(str_contains($e->getMessage(),'Second forward failed'),$e->getMessage()); }
    $db->exec('DROP TRIGGER fail_second_forward');
    messageCheck(messageCounts($db)===$before,'A later forwarding failure left earlier copies behind.');
    $db->exec('INSERT INTO hub_message_blocks VALUES (3,1)');
    messageReject(fn () => $repo->applySelection($source,'forward',['messages'=>$fresh,'recipient_user_ids'=>[3]],$one),'not currently receiving');
    messageCheck(messageCounts($db)===$before,'A blocked forward partially applied.');
    $db->exec('DELETE FROM hub_message_blocks');
    // Each copy has independent private storage; deleting selected sources must not remove copies.
    $file = str_repeat('a',48).'.bin'; file_put_contents($storage.DIRECTORY_SEPARATOR.$file,'Private file');
    $db->prepare('INSERT INTO hub_private_message_images (message_id, storage_name, original_name, mime_type, byte_size, expires_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$first['message_id'],$file,'briefing.txt','text/plain',12,gmdate('Y-m-d H:i:s',time()+3600)]);
    $copied = $repo->applySelection($source,'forward',['messages'=>$fresh,'recipient_user_ids'=>[3]],$one);
    $targetMessages = $repo->conversation($target,3)['messages'];
    $fileCopy = $targetMessages[count($targetMessages)-2];
    messageCheck($fileCopy['image_available'],'Selected forwarding lost attachment.');
    $result = $repo->applySelection($source,'delete',['messages'=>$fresh],$one);
    messageCheck($result['deleted_count']===2 && count(array_filter($result['data']['messages'],static fn ($m)=>$m['is_deleted']))===2,'Selected deletion incomplete.');
    messageCheck(!$result['data']['messages'][2]['is_deleted'],'Received message was deleted.');
    messageCheck(!is_file($storage.DIRECTORY_SEPARATOR.$file) && is_file($repo->imageForUser($fileCopy['image_id'],3)['path']),'Attachment cleanup was not isolated.');
    messageReject(fn () => $repo->applySelection($source,'forward',['messages'=>$fresh,'recipient_user_ids'=>[3]],$one),'no longer available');
    // Permission checks are also enforced by the repository, not just the page/route.
    $db->exec("INSERT INTO hub_observer_module_access VALUES (5,'messages')");
    $observerChat = $repo->start(1,5,'Observer can view this',$one);
    $observerEntries = $entries($observerChat['conversation_id'],5);
    messageReject(fn () => $repo->applySelection($observerChat['conversation_id'],'forward',['messages'=>$observerEntries,'conversation_ids'=>[$source]],$observer),'cannot forward');
    messageReject(fn () => $repo->applySelection($observerChat['conversation_id'],'delete',['messages'=>$observerEntries],$observer),'cannot delete');
    $sendOnly = $observer + []; $sendOnly['observer_message_actions']=['send'];
    messageReject(fn () => $repo->applySelection($observerChat['conversation_id'],'forward',['messages'=>$observerEntries,'recipient_user_ids'=>[2]],$sendOnly),'cannot start');
    $observerReply = $repo->reply($observerChat['conversation_id'],5,'My reply',null,$sendOnly);
    $deleteOnly=$observer; $deleteOnly['observer_message_actions']=['delete'];
    $repo->applySelection($observerChat['conversation_id'],'delete',['messages'=>$entries($observerChat['conversation_id'],5,[$observerReply['message_id']])],$deleteOnly);
    $repo->clearConversation($source,1);
    messageReject(fn () => $repo->applySelection($source,'delete',['messages'=>[$selected[2]]],$one),'no longer available');
    messageCheck(!$db->inTransaction(),'Selection left a transaction open.');
    echo "Message selection: ordered atomic forwarding, own-only atomic deletion, stale snapshots, validation, blocks, attachment isolation and Observer permissions passed.\n";
} finally {
    foreach (glob($storage.DIRECTORY_SEPARATOR.'*') ?: [] as $file) unlink($file);
    rmdir($storage);
}

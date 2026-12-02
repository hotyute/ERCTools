<?php
declare(strict_types=1);
ob_start();
require __DIR__ . '/test_notice_reply_editing.php';
ob_end_clean();
$db->exec('DROP TRIGGER reject_reply_update');
$writer=array_replace($author,['position'=>'Observer','observer_modules'=>['notices'],'observer_write_modules'=>['notices']]);
$viewer=array_replace($writer,['observer_write_modules'=>[]]);
$beforeCount=(int)$db->query('SELECT COUNT(*) FROM hub_notice_replies')->fetchColumn();
$repo->addReply(1,'Own Observer follow-up',$writer);
check((int)$db->query('SELECT COUNT(*) FROM hub_notice_replies')->fetchColumn()===$beforeCount+1,'Write did not permit a scoped Notice reply.');
$previous=$db->query('SELECT body FROM hub_notice_replies WHERE id=1')->fetchColumn();
$repo->editReply(1,1,'Corrected with explicit Observer writing',$writer,$previous);
foreach ([fn()=>$repo->addReply(1,'Not allowed',$viewer),fn()=>$repo->editReply(1,1,'Not allowed',$viewer),
    fn()=>$repo->create(7,['body'=>'Not allowed'],$viewer),fn()=>$repo->archive(1,$viewer),
    fn()=>$repo->editReply(1,2,'Another person reply',$writer)] as $forbidden) {
    try { $forbidden(); throw new LogicException('Observer Notice actions exceeded the module grant or ownership.'); } catch (InvalidArgumentException) {}
}
echo "Observer Notices: own replies/edits, read-only revocation, creation/archive guards and ownership boundaries passed.\n";

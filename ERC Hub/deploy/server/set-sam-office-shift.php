<?php
declare(strict_types=1);
if(PHP_OS_FAMILY!=='Linux'||posix_geteuid()!==0)throw new RuntimeException('Run as root on the Hub server.');
putenv('ERC_HUB_CONFIG=/etc/erc-hub/config.php');require '/var/www/erc/src/bootstrap.php';
$db=hub_db();$q=$db->prepare("SELECT id,username,display_name,position,active FROM users WHERE username=?");$q->execute(['sam011']);$actor=$q->fetch();
if(!$actor||(int)$actor['active']!==1||$actor['position']!=='Administrator')throw new RuntimeException('The expected active Administrator account was not found.');
$id=(int)$actor['id'];$repo=hub_employee_shifts();$current=$repo->forUser($id);
if(!in_array($current['code'],[null,'office'],true))throw new RuntimeException('This account has a different assigned shift. Review before replacing it.');
$repo->save($id,['shift_code'=>'office','revision'=>$current['revision']],$actor);
echo "Office (9h, Monday–Friday) assigned to the requested account; assignment audited.\n";
$matches=array_values(array_filter(hub_leave()->pendingShiftReview($id,$actor),static fn($request)=>$request['start_date']==='2026-11-13'&&$request['end_date']==='2026-11-16'));
if(count($matches)===1){$request=$matches[0];
    if($request['changed']&&$request['old_days']===4.0&&$request['new_days']===2&&$request['dates']===['2026-11-13','2026-11-16']){
        hub_leave()->recalculatePendingShift($request['id'],['preview_token'=>$request['preview_token']],$actor);
        echo "The pending 13–16 November request was corrected from 4 to 2 days; correction audited.\n";
    }else echo "The matching pending request does not need the expected 4-to-2-day correction; it was retained.\n";
}else echo "No single matching pending request was found; existing requests were retained.\n";
hub_live_updates()->touch('leave');

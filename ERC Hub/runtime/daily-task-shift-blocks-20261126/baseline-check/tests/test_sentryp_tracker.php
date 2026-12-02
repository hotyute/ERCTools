<?php

declare(strict_types=1);

require __DIR__ . '/sentryp_fixture.php';
$check=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$snapshot=static fn():array=>array_map(static fn(string $table):array=>$db->query('SELECT * FROM '.$table.' ORDER BY 1')->fetchAll(),
    ['hub_sentryp_tracker_entries','hub_sentryp_tracker_events','hub_sentryp_tracker_codes','hub_portal_settings']);
$reject=static function(Closure $operation)use($check,$snapshot,$db):void{
    $before=$snapshot();try{$operation();throw new LogicException('Invalid tracker action accepted.');}catch(InvalidArgumentException){}
    $check(!$db->inTransaction()&&$snapshot()===$before,'A rejected action partially changed tracker data.');
};
$reject(fn()=>$repo->overview(['id'=>0],'all'));
$reject(fn()=>$repo->overview(['id'=>3,'position'=>'Observer'],'all'));
$all=$repo->overview($admin,'all');
$checkNewestFirst=static function(array $entries)use($check):void{
    $previous=null;
    foreach($entries as $entry){
        $key=[$entry['start_date'],$entry['start_time']??'',(int)$entry['id']];
        $check($previous===null||$previous>=$key,'Tracker trips are not newest first by start date, time and ID.');
        $previous=$key;
    }
};
$checkNewestFirst($all['entries']);
$checkNewestFirst($repo->overview($staff,'2026-10')['entries']);
$check(count($all['entries'])===58&&count($all['codes'])===6,'Source records or abbreviations were lost during import.');
$check($all['stats']===['total'=>58,'in_progress'=>2,'upcoming'=>0,'to_close'=>2,'finished'=>54],'Current tracker states do not match dates and manual Finished values.');
$check(count($repo->overview($staff,'2026-10')['entries'])===15,'October must include the 12 October rows and three September trips returning in October.');
$check(count($repo->overview($staff,'2026-08')['entries'])===0,'The empty August template became trip data.');
$check($repo->overview($observer,'all')['can_edit']===false&&!$repo->overview($observer,'all')['can_manage'],'Observer access gained writing powers.');
$check(!isset($all['entries'][0]['leader_email'],$all['entries'][0]['details'],$all['entries'][0]['source_values_json']),'The compact list contains unnecessary contact/raw import data.');
$before=$snapshot();
$same=new ERCHub\SenTrypTrackerRepository($db,$import);
$same->overview($staff,'all');
$check($snapshot()===$before,'A second import duplicated or rewrote records.');
$source=json_decode(file_get_contents($import),true,64,JSON_THROW_ON_ERROR);
foreach($source['rows'] as $item){
    $q=$db->prepare('SELECT id FROM hub_sentryp_tracker_entries WHERE source_key=?');$q->execute([$item['source_key']]);
    $row=$repo->detail((int)$q->fetchColumn(),$staff);
    foreach(['start_date','start_time','end_date','end_time','finished','tracking_url','school_name','group_name','notes','leader_phone','student_count','details'] as $key){
        $check($row[$key]===$item[$key],'The importer changed a source value: '.$item['source_key'].' '.$key);
    }
    $check($row['boys_count'] === null && $row['girls_count'] === null, 'An import assumed a student breakdown.');
    if ($item['leader_name'] !== null || $item['leader_email'] !== null || $item['leader_phone'] !== null) {
        $check($row['contacts'][0]['title'] === 'Team Leader' && $row['contacts'][0]['name'] === $item['leader_name']
            && $row['contacts'][0]['phone'] === $item['leader_phone'] && $row['contacts'][0]['email'] === $item['leader_email'],
            'Imported leader details were not kept as a Team Leader contact.');
    }
    $check(count($row['history'])===1&&$row['history'][0]['action']==='imported','Imported provenance is missing.');
}
$urlCounts=$db->query('SELECT tracking_url, COUNT(*) AS n FROM hub_sentryp_tracker_entries GROUP BY tracking_url HAVING COUNT(*)>1')->fetchAll();
$check(count($urlCounts)>0,'Trips sharing a tracking URL were incorrectly merged.');
$id=array_values(array_filter($all['entries'],static fn(array $trip):bool=>(bool)$trip['finished']))[0]['id'];$entry=$repo->detail($id,$staff);
$check($repo->trackingLink($id,$observer)===['url'=>$entry['tracking_url'],'version'=>$entry['version'],'current'=>false],
    'A read-only Tracker viewer could not check the status of a visible trip.');
$reject(fn()=>$repo->trackingLink($id,['id'=>3,'position'=>'Observer']));
$reject(fn()=>$repo->save($id,['version'=>$entry['version'],'notes'=>'Non-owner overwrite'],$staff));
$saved=$repo->save($id,['version'=>$entry['version'],'notes'=>'A tracker manager note'],$admin);
$check($saved['version']===$entry['version']+1&&$saved['notes']==='A tracker manager note','Managers could not update an imported trip.');
$reject(fn()=>$repo->save($id,['version'=>$entry['version'],'notes'=>'Stale overwrite'],$admin));
$before=$snapshot();$noop=$repo->save($id,['version'=>$saved['version']],$admin);
$check($noop['version']===$saved['version']&&$snapshot()===$before,'Saving unchanged values created a duplicate revision or event.');
$finished=$repo->save($id,['version'=>$saved['version'],'finished'=>false],$admin);
$check($finished['history'][0]['action']==='reopened','The quick Finished action did not use the shared update workflow.');
$reject(fn()=>$repo->save($id,['version'=>$finished['version'],'notes'=>'Observer write'],$observer));
$reject(fn()=>$repo->archive($id,['version'=>$finished['version']],$staff));
$check($repo->overview($staff,'all',true)['entries']===[],'Staff should only see their own deleted entries.');
$archived=$repo->archive($id,['version'=>$finished['version']],$admin);
$check($archived['deleted_at']!==null&&count($repo->overview($admin,'all',true)['entries'])===1,'Archiving did not retain a recoverable record.');
$reject(fn()=>$repo->detail($id,$staff));
$reject(fn()=>$repo->trackingLink($id,$staff));
$check($repo->trackingLink($id,$admin)['current']===false,'Deleted trips should not be checked at the active rate.');
$reject(fn()=>$repo->save($id,['version'=>$archived['version'],'notes'=>'Archived overwrite'],$admin));
$restored=$repo->archive($id,['version'=>$archived['version']],$admin,true);
$check($restored['deleted_at']===null&&count($repo->overview($staff,'all')['entries'])===58,'Restoring did not recover the original trip.');

$payload=['school_name'=>'Example party','destination'=>'Example place','start_date'=>'2026-10-20','end_date'=>'2026-10-21',
    'start_time'=>'00:00','end_time'=>null,'staff_count'=>0,'student_count'=>null,'tracking_url'=>'https://trip.sentryp.com/track/test',
    'details'=>['school_emergency'=>'Local escalation plan']];
$new=$repo->save(null,$payload,$staff);
$check($new['staff_count']===0&&$new['end_time']===null&&$new['details']['school_emergency']==='Local escalation plan','Zero, unknown times or optional details were lost.');
$spoof=$repo->save($new['id'],['version'=>$new['version'],'created_by_user_id'=>1,'id'=>999,'deleted_at'=>'2026-10-20'],$staff);
$check((int)$spoof['created_by_user_id']===2&&$spoof['id']===$new['id']&&$spoof['deleted_at']===null,'A payload forged ownership, identity or deletion state.');
$check($new['can_archive']&&!$all['entries'][0]['can_restore']&&!$repo->detail($id,$staff)['can_archive'],'Delete controls do not respect ownership.');
$otherStaff=['id'=>1,'position'=>'ERC'];
$reject(fn()=>$repo->save($new['id'],['version'=>$new['version'],'notes'=>'Non-owner update'],$otherStaff));
$reject(fn()=>$repo->archive($new['id'],['version'=>$new['version']],$otherStaff));
$ownDeleted=$repo->archive($new['id'],['version'=>$new['version']],$staff);
$check($ownDeleted['deleted_at']!==null&&count($repo->overview($staff,'all',true)['entries'])===1,'Staff could not delete their own entry.');
$check($repo->overview($otherStaff,'all',true)['entries']===[],'Staff saw another person’s deleted entries.');
$reject(fn()=>$repo->detail($new['id'],$otherStaff));
$reject(fn()=>$repo->archive($new['id'],['version'=>$ownDeleted['version']],$staff,true));
$new=$repo->archive($new['id'],['version'=>$ownDeleted['version']],$admin,true);
$check($new['created_by_user_id']===$ownDeleted['created_by_user_id'],'Restoring changed ownership.');
foreach([
    ['end_date'=>'2026-10-19'],['start_date'=>'2026-02-31'],['start_time'=>'24:60'],
    ['tracking_url'=>'javascript:alert(1)'],['tracking_url'=>'https://trip.sentryp.com.evil.test/track/x'],
    ['tracking_url'=>'https://user:password@trip.sentryp.com/track/x'],['school_name'=>['array']],
    ['details'=>['unknown'=>'x']],['leader_email'=>'invalid email'],['staff_count'=>-1],
    ['school_name'=>'','group_name'=>''],['finished'=>'false'],
] as $bad)$reject(fn()=>$repo->save(null,array_replace($payload,$bad),$staff));
$reject(fn()=>$repo->save($new['id'],['version'=>'1oops'],$staff));
$reject(fn()=>$repo->overview($staff,'2026-13'));
$reject(fn()=>$repo->overview($staff,'2026-01junk'));
$reject(fn()=>$repo->saveCode('NEW',['description'=>'No power'],$staff));
$repo->saveCode('NEW',['description'=>'New abbreviation'],$admin);
$code=array_values(array_filter($repo->overview($staff,'all')['codes'],static fn(array $code):bool=>$code['code']==='NEW'))[0];
$repo->saveCode('NEW',['version'=>(int)$code['version'],'description'=>'Updated description'],$admin);
$reject(fn()=>$repo->saveCode('NEW',['version'=>(int)$code['version'],'description'=>'Stale'],$admin));
$repo->saveCode('NEW',['version'=>(int)$code['version']+1],$admin,true);
$check(!in_array('NEW',array_column($repo->overview($staff,'all')['codes'],'code'),true),'Removed reference code stayed active.');

$before=$snapshot();$db->exec("CREATE TEMP TRIGGER reject_tracker_event BEFORE INSERT ON hub_sentryp_tracker_events BEGIN SELECT RAISE(ABORT,'Audit failure'); END");
try{$repo->save($new['id'],['version'=>$new['version'],'notes'=>'Must roll back'],$staff);throw new LogicException('An unaudited update succeeded.');}catch(PDOException){}
$check(!$db->inTransaction()&&$snapshot()===$before,'A failed event write partially updated a trip.');
$db->exec('DROP TRIGGER reject_tracker_event');
$future=$repo->save(null,array_replace($payload,['school_name'=>'Time boundaries','start_date'=>'2026-10-21','start_time'=>'09:00','end_date'=>'2026-10-21','end_time'=>'17:00']),$staff);
$check($future['state']==='upcoming','Future trips should not show in progress.');
$clockNow=new DateTimeImmutable('2026-10-21 09:00:00',new DateTimeZone('Europe/London'));
$check($repo->detail($future['id'],$staff)['state']==='in_progress','Start-time boundary used the wrong timezone.');
$clockNow=$clockNow->setTime(17,1);
$check($repo->detail($future['id'],$staff)['state']==='to_close','End-time boundary automatically finished a trip or failed to flag it.');
$early=$repo->save(null,array_replace($payload,['school_name'=>'Earlier same-day trip','start_date'=>'2027-01-10','start_time'=>'08:00','end_date'=>'2027-01-11']),$staff);
$later=$repo->save(null,array_replace($payload,['school_name'=>'Later same-day trip','start_date'=>'2027-01-10','start_time'=>'10:00','end_date'=>'2027-01-11']),$staff);
$tie=$repo->save(null,array_replace($payload,['school_name'=>'Same start, newer entry','start_date'=>'2027-01-10','start_time'=>'10:00','end_date'=>'2027-01-11']),$staff);
$ordered=$repo->overview($staff,'all')['entries'];
$checkNewestFirst($ordered);
$check(array_slice(array_column($ordered,'id'),0,3)===[$tie['id'],$later['id'],$early['id']],'Equal dates/times do not have a stable newest-first order.');
foreach([$early,$later,$tie] as $trip)$repo->archive($trip['id'],['version'=>$trip['version']],$staff);
$checkNewestFirst($repo->overview($admin,'all',true)['entries']);
$observerWriter = array_replace($observer, ['observer_write_modules'=>['sentryp_tracker']]);
$observerTrip = $repo->save(null,array_replace($payload,['school_name'=>'Observer own trip']),$observerWriter);
$check($observerTrip['can_edit'] && $repo->overview($observerWriter,'all')['can_edit'] && !$repo->overview($observerWriter,'all')['can_manage'],'Explicit trip writing was not scoped to normal staff actions.');
$reject(fn()=>$repo->save($new['id'],['version'=>$new['version'],'notes'=>'Not their trip'],$observerWriter));
$reject(fn()=>$repo->save($observerTrip['id'],['version'=>$observerTrip['version'],'notes'=>'Downgraded'],$observer));
$observerTrip = $repo->save($observerTrip['id'],['version'=>$observerTrip['version'],'notes'=>'Own update'],$observerWriter);
$repo->archive($observerTrip['id'],['version'=>$observerTrip['version']],$observerWriter);
$check(in_array($observerTrip['id'],array_column($repo->overview($observerWriter,'all',true)['entries'],'id'),true),'Observer cannot see their own deleted trips.');

$check($repo->detail($new['id'], $staff)['contacts'] === [], 'A trip without contacts should open with an empty list.');
$withContacts = $repo->save(null, $payload + ['contacts' => [
    ['title' => ' Duty manager ', 'name' => 'Night Desk', 'phone' => '+44 20 7946 0123', 'email' => 'duty@example.test',
        'out_of_hours' => true, 'from_time' => '18:00', 'to_time' => '08:00'],
    ['title' => 'Control room', 'out_of_hours' => true, 'all_day' => true, 'from_time' => '07:00'],
    [],
]], $staff);
$contacts = $withContacts['contacts'];
$check($contacts === [
    ['title' => 'Duty manager', 'name' => 'Night Desk', 'phone' => '+44 20 7946 0123', 'email' => 'duty@example.test',
        'out_of_hours' => true, 'all_day' => false, 'from_time' => '18:00', 'to_time' => '08:00'],
    ['title' => 'Control room', 'name' => null, 'phone' => null, 'email' => null, 'out_of_hours' => true,
        'all_day' => true, 'from_time' => null, 'to_time' => null],
], 'Contact details, overnight hours, or All Day did not save correctly.');
$contactId = $withContacts['id'];
$check($repo->detail($contactId, $observer)['contacts'] === $contacts, 'A read-only Tracker viewer could not see saved contact details.');
$contactSummary = array_values(array_filter($repo->overview($staff, 'all')['entries'], static fn (array $entry): bool => $entry['id'] === $contactId))[0];
$check(!array_key_exists('contacts', $contactSummary), 'The compact register exposes the contact list.');
$withContacts = $repo->save($contactId, ['version' => $withContacts['version'], 'finished' => true], $staff);
$check($withContacts['contacts'] === $contacts && $withContacts['history'][0]['action'] === 'finished', 'Finishing a trip replaced its contacts.');
$contactVersion = $withContacts['version'];
$before = $snapshot();
$repo->save($contactId, ['version' => $contactVersion, 'contacts' => $contacts], $staff);
$check($snapshot() === $before, 'Saving unchanged contacts rewrote the trip or its history.');
foreach ([null, ['name' => 'Invalid list'], [['name' => 'Invalid email', 'email' => 'bad']],
    [['name' => 'Missing hours', 'out_of_hours' => true, 'from_time' => '17:00']],
    [['name' => 'Invalid time', 'out_of_hours' => true, 'from_time' => '24:00', 'to_time' => '08:00']],
    [['name' => 'Zero length', 'out_of_hours' => true, 'from_time' => '08:00', 'to_time' => '08:00']],
] as $invalidContacts) $reject(fn () => $repo->save($contactId, ['version' => $contactVersion, 'contacts' => $invalidContacts], $staff));
$edited = $repo->save($contactId, ['version' => $contactVersion, 'contacts' => [array_replace($contacts[0], ['out_of_hours' => false])]], $staff);
$check(count($edited['contacts']) === 1 && $edited['contacts'][0]['from_time'] === null && $edited['contacts'][0]['to_time'] === null,
    'Removing a contact or switching off Out of Hours kept stale values.');
$cleared = $repo->save($contactId, ['version' => $edited['version'], 'contacts' => []], $staff);
$check($cleared['contacts'] === [] && $cleared['details'] === $payload['details'], 'Clearing contacts changed other trip details.');

$legacy = $repo->save(null, array_replace($payload, ['student_count' => 27, 'leader_name' => 'Legacy leader',
    'leader_phone' => '01234567890', 'leader_email' => 'leader@example.test']), $staff);
$legacyDetails = $legacy['details'] + ['contacts' => [$contacts[0]]];
$db->prepare('UPDATE hub_sentryp_tracker_entries SET details_json = ? WHERE id = ?')
    ->execute([json_encode($legacyDetails, JSON_THROW_ON_ERROR), $legacy['id']]);
$legacy = $repo->detail($legacy['id'], $staff);
$check(count($legacy['contacts']) === 2 && $legacy['contacts'][0]['title'] === 'Team Leader'
    && $legacy['contacts'][0]['phone'] === '01234567890' && $legacy['contacts'][1] === $contacts[0],
    'A previous trip with a separate leader and saved contacts lost details.');
$check($legacy['student_count'] === 27 && $legacy['boys_count'] === null && $legacy['girls_count'] === null,
    'A previous student total was lost or turned into a guessed split.');
$olderEditor = $repo->save($legacy['id'], ['version' => $legacy['version'], 'leader_name' => 'Legacy leader',
    'leader_email' => 'leader@example.test', 'leader_phone' => '01234567890', 'contacts' => [$contacts[0]], 'notes' => 'Older form save'], $staff);
$check($olderEditor['contacts'] === $legacy['contacts'], 'Saving an already-open older editor lost its leader contact.');
$withBreakdown = $repo->save($legacy['id'], ['version' => $olderEditor['version'], 'staff_count' => '2',
    'boys_count' => '0', 'girls_count' => '18', 'contacts' => []], $staff);
$check($withBreakdown['staff_count'] === 2 && $withBreakdown['boys_count'] === 0 && $withBreakdown['girls_count'] === 18
    && $withBreakdown['student_count'] === 27 && $withBreakdown['contacts'] === [], 'The split or explicit contact removal did not save.');
$unchanged = $repo->save($legacy['id'], ['version' => $withBreakdown['version'], 'finished' => true], $staff);
$check($unchanged['contacts'] === [] && $unchanged['boys_count'] === 0 && $unchanged['girls_count'] === 18
    && $unchanged['history'][0]['action'] === 'finished', 'A partial save lost counts or brought back a removed leader.');
foreach ([['boys_count' => -1], ['girls_count' => '1.5'], ['boys_count' => 100001]] as $invalidBreakdown) {
    $reject(fn () => $repo->save($legacy['id'], ['version' => $unchanged['version']] + $invalidBreakdown, $staff));
}
echo "SenTryp Tracker: 58-row import/provenance, six codes, source fidelity, duplicate links, roles/Observers, date states, safe links, optimistic edits, no-op saves, archive/restore and audit rollback passed.\n";
echo "Newest-first ordering: monthly/all-date registers, same-day times, stable equal-time IDs, and deleted entries passed.\n";
echo "Trip contacts: create, edit, overnight hours, All Day, validation, partial saves and detail-only access passed.\n";
echo "Trip team: leader carry-over, older editors, student totals, separate counts and persistent contact removal passed.\n";

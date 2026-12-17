<?php
declare(strict_types=1);
require __DIR__.'/event-calendar-fixture.php';
$check=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$snapshot=static fn():array=>array_map(static fn(string $table):array=>$db->query('SELECT * FROM '.$table.' ORDER BY 1')->fetchAll(),['hub_event_calendar_events','hub_event_calendar_categories','hub_event_calendar_history','hub_live_revisions','rota_audit_log','hub_notifications','hub_repeat_exceptions']);
$reject=static function(Closure $action)use($snapshot,$check,$db):void{$before=$snapshot();try{$action();throw new LogicException('Invalid event action accepted.');}catch(InvalidArgumentException){}$check(!$db->inTransaction()&&$before===$snapshot(),'A rejected event action partially changed data.');};
$base=['title'=>'Team briefing','description'=>'Shared notes','category_id'=>2,'location'=>'Office','start_date'=>'2026-10-22','end_date'=>'2026-10-22','all_day'=>false,'start_time'=>'09:00','end_time'=>'10:00'];
$reject(fn()=>$repo->overview(['id'=>0],'2026-10-01','2026-10-31'));
$reject(fn()=>$repo->overview(['id'=>3,'position'=>'Observer'],'2026-10-01','2026-10-31'));
$reject(fn()=>$repo->save(null,$base,$staff));
$reject(fn()=>$repo->save(null,$base,array_replace($observer,['can_manage_event_calendar'=>true,'can_edit_rota'=>true])));
$event=$repo->save(null,$base,$manager);
$eventAlerts = static fn (): array => $db->query('SELECT user_id, type, message, link_url, actor_user_id FROM hub_notifications ORDER BY id')->fetchAll();
$firstAlerts = $eventAlerts();
$calendarOff = $staff + ['disabled_modules' => ['event_calendar']];
$reject(fn()=>$repo->overview($calendarOff,'2026-10-01','2026-10-31'));
$check(array_column($firstAlerts, 'user_id') === [2, 5], 'New event alerts reached the wrong accounts.');
$check($firstAlerts[0]['type'] === 'event_calendar_created' && $firstAlerts[0]['actor_user_id'] === 1
    && str_contains($firstAlerts[0]['message'], '22 Oct 2026 at 09:00')
    && $firstAlerts[0]['link_url'] === '/tools/event-calendar?date=2026-10-22&event=' . $event['id'],
    'Calendar alert did not describe and open the event.');
$check($notifications->unreadCountsByModule(2) === ['event-calendar' => 1]
    && $notifications->markReadForLocation(2, '/tools/event-calendar') === 1
    && $notifications->unreadCountsByModule(2) === [], 'Calendar notification badge did not clear on visit.');
$check($event['text_format']['title']['is_bold'] && !$event['text_format']['description']['is_bold'] && $event['text_format']['title']['text_color']==='', 'Existing/plain events lost native formatting defaults.');
$check($event['title']==='Team briefing'&&$event['creator_name']==='Calendar Manager'&&count($event['history'])===1,'Create or history failed.');
$check(!$repo->overview($staff,'2026-10-01','2026-10-31')['can_manage'],'Staff gained event writing powers.');
$check(count($repo->overview($observer,'2026-10-01','2026-10-31')['events'])===1,'Granted Observers cannot view events.');
$check($repo->rotaDays($manager,'2026-10-01','2026-10-31')===[],'Unlinked events appeared on the Rota.');
$before=$snapshot();$repo->save($event['id'],['version'=>$event['version']],$manager);$check($before===$snapshot(),'An unchanged save created history/revisions.');
$noRota=array_replace($manager,['position'=>'Manager','can_edit_rota'=>false]);
$check($repo->overview($noRota, '2026-10-01', '2026-10-31')['can_link_rota'], 'Calendar managers must be able to link without Rota powers.');
$reject(fn()=>$repo->linkRota($event['id'],['version'=>$event['version'],'linked_rota'=>true],$staff));
$reject(fn()=>$repo->save(null,$base+['linked_rota'=>true],$staff));
$linked=$repo->linkRota($event['id'],['version'=>$event['version'],'linked_rota'=>true,'title'=>'Ignored payload'],$manager);
$check($linked['title']===$event['title']&&$linked['linked_rota']&&$linked['version']===2,'Linking changed unrelated event fields.');
$check(count($repo->rotaDays($manager,'2026-10-01','2026-10-31')['2026-10-22'])===1,'Linked event missing from Rota.');
$preview = $repo->rotaDays($calendarOff, '2026-10-01', '2026-10-31')['2026-10-22'][0];
$check($preview['title'] === $base['title'] && $preview['start_time'] === $base['start_time']
    && !isset($preview['location']) && !isset($preview['description']), 'Calendar Off did not provide the limited badge preview.');
$restricted = new ERCHub\EventCalendarRepository($db, showRotaBadgesWithoutAccess: false, allowWriterRotaLinks: false);
$check($restricted->rotaDays($calendarOff, '2026-10-01', '2026-10-31') === [], 'Turning the badge switch off must hide events for Calendar Off accounts.');
$check(count($restricted->rotaDays($manager, '2026-10-01', '2026-10-31')['2026-10-22']) === 1, 'The badge switch must preserve previews for calendar viewers.');
$check($repo->rotaDays(['id'=>3,'position'=>'Observer','observer_modules'=>['rota']],'2026-10-01','2026-10-31')===[],'Calendar data leaked through an Observer Rota-only grant.');
$check(count($db->query('SELECT * FROM rota_audit_log')->fetchAll())===1,'Rota link was not audited.');
$reject(fn()=>$repo->save($event['id'],['version'=>$event['version'],'title'=>'Stale write'],$manager));
$moved=$repo->save($event['id'],['version'=>$linked['version'],'start_date'=>'2026-10-24','end_date'=>'2026-10-25','title'=>'Revised briefing'],$manager);
$days=$repo->rotaDays($manager,'2026-10-01','2026-10-31');
$check(!isset($days['2026-10-22'])&&$days['2026-10-24'][0]['title']==='Revised briefing'&&isset($days['2026-10-25']),'Moving an event left stale Rota links or failed to span dates.');
$cancelled=$repo->save($moved['id'],['version'=>$moved['version'],'status'=>'cancelled'],$manager);
$check($repo->rotaDays($manager,'2026-10-01','2026-10-31')===[],'Cancelled events still appear on Rota.');
$deleted=$repo->archive($event['id'],['version'=>$cancelled['version']],$manager);
$check($deleted['deleted_at']!==null&&$repo->overview($staff,'2026-10-01','2026-10-31')['events']===[],'Deleted events stayed visible.');
$reject(fn()=>$repo->detail($event['id'],$staff));
$reject(fn()=>$repo->overview($staff,'2026-10-01','2026-10-31',true));
$check(count($repo->overview($manager,'2026-10-01','2026-10-31',true)['events'])===1,'Deleted event is not recoverable.');
$restored=$repo->archive($event['id'],['version'=>$deleted['version']],$manager,true);
$check($restored['created_by_user_id']===1&&$restored['deleted_at']===null,'Restore changed ownership or failed.');
$check($eventAlerts() === $firstAlerts, 'Editing, linking, cancelling or restoring resent a creation alert.');
$repo->save(null, array_replace($base, ['title' => 'Cancelled on creation', 'status' => 'cancelled',
    'start_date' => '2030-11-05', 'end_date' => '2030-11-05']), $manager);
$check($eventAlerts() === $firstAlerts, 'A cancelled event sent a creation alert.');
$weekly=$repo->save(null,array_replace($base,['title'=>'Weekly','all_day'=>true,'start_date'=>'2026-10-02','end_date'=>'2026-10-03','repeat_rule'=>'weekly','repeat_until'=>'2026-11-30','linked_rota'=>true]),$manager);
$check(count($eventAlerts()) === 4, 'A repeating event should send only one notification per recipient.');
$oct=array_values(array_filter($repo->overview($staff,'2026-10-01','2026-10-31')['events'],fn(array $e):bool=>$e['id']===$weekly['id']));
$check(array_column($oct,'occurrence_start')===['2026-10-02','2026-10-09','2026-10-16','2026-10-23','2026-10-30'],'Weekly expansion lost dates or duplicates.');
$check($repo->rotaDays($manager,'2026-11-01','2026-11-30')['2026-11-06'][0]['id']===$weekly['id'],'Repeats do not link to future Rota months.');
$monthly=$repo->save(null,array_replace($base,['all_day'=>true,'start_date'=>'2026-01-31','end_date'=>'2026-01-31','repeat_rule'=>'monthly','repeat_until'=>'2026-05-31']),$manager);
$monthEvents=$repo->overview($staff,'2026-02-01','2026-04-30')['events'];
$check(array_column(array_filter($monthEvents,fn(array $e):bool=>$e['id']===$monthly['id']),'occurrence_start')===['2026-03-31'],'Monthly repeats drifted into the next month.');
$leap=$repo->save(null,array_replace($base,['all_day'=>true,'start_date'=>'2024-02-29','end_date'=>'2024-02-29','repeat_rule'=>'yearly','repeat_until'=>'2029-02-28']),$manager);
$check(count(array_filter($repo->overview($staff,'2028-02-01','2028-03-01')['events'],fn(array $e):bool=>$e['id']===$leap['id']))===1,'Leap-day yearly repeat failed.');
$midnight=$repo->save(null,array_replace($base,['title'=>'Late event','start_date'=>'2026-10-28','end_date'=>'2026-10-29','start_time'=>'22:00','end_time'=>'00:00','linked_rota'=>true]),$manager);
$days=$repo->rotaDays($manager,'2026-10-28','2026-10-29');$check(isset($days['2026-10-28'])&&!isset($days['2026-10-29']),'Midnight end incorrectly occupies the following Rota day.');
$reject(fn()=>$repo->save(null,array_replace($base,['start_date'=>'2026-03-29','end_date'=>'2026-03-29','start_time'=>'01:30','end_time'=>'03:00']),$manager));
$dst=$repo->save(null,array_replace($base,['start_date'=>'2026-03-22','end_date'=>'2026-03-22','start_time'=>'01:30','end_time'=>'03:00','repeat_rule'=>'weekly','repeat_until'=>'2026-04-06']),$manager);
$dstEvents=array_values(array_filter($repo->overview($staff,'2026-03-22','2026-04-06')['events'],fn(array $e):bool=>$e['id']===$dst['id']));
$check(array_column($dstEvents,'occurrence_start')===['2026-03-22','2026-04-05'],'A recurring event used a non-existent clock time at the spring DST change.');
foreach([['title'=>''],['title'=>['array']],['start_date'=>'2026-02-31'],['end_date'=>'2026-10-21'],['end_time'=>'09:00'],['start_time'=>'24:00'],['status'=>'invalid'],['repeat_rule'=>'hourly'],['repeat_rule'=>'weekly','repeat_until'=>'2026-10-01'],['repeat_rule'=>'daily','repeat_until'=>'2032-01-01'],['category_id'=>999],['linked_rota'=>'false']] as $bad)$reject(fn()=>$repo->save(null,array_replace($base,$bad),$manager));
$reject(fn()=>$repo->overview($staff,'2026-01-01','2026-12-31'));
$reject(fn()=>$repo->saveCategory(null,['name'=>'New','color'=>'#FFFFFF','text_color'=>'#123456'],$staff));
$categories=$repo->saveCategory(null,['name'=>'Exercises','color'=>'#FFF0D3','text_color'=>'#805407'],$manager);
$category=$categories[array_key_last($categories)];foreach($categories as $item)if($item['name']==='Exercises')$category=$item;
$repo->saveCategory($category['id'],['version'=>$category['version'],'name'=>'Exercises','color'=>'#FFF0D3','text_color'=>'#805407','active'=>false],$manager);
$reject(fn()=>$repo->saveCategory(null,['name'=>'meeting','color'=>'#FFFFFF','text_color'=>'#123456'],$manager));
$ics=$repo->ical($staff,'2026-10-01','2026-10-31');
$check(str_contains($ics,'BEGIN:VCALENDAR')&&str_contains($ics,'DTSTART:20261028T220000Z')&&str_contains($ics,'UID:hub-event-'),'Calendar export or Europe/London timezone conversion failed.');
$check(!str_contains($ics,'SUMMARY:Revised briefing'),'Cancelled events leaked into calendar export.');
$unsafe=$repo->save(null,array_replace($base,['title'=>"Title\nEND:VEVENT",'description'=>"A;B,C\nD",'all_day'=>true]),$manager);
$ics=$repo->ical($staff,'2026-10-22','2026-10-22');$check(str_contains($ics,'SUMMARY:Title\\nEND:VEVENT')&&str_contains($ics,'DESCRIPTION:A\\;B\\,C\\nD'),'ICS escaping permits event injection.');
$check(ERCHub\ObserverAccess::routeModule('/tools/event-calendar')==='event_calendar','Navigation module missing.');
$check(!ERCHub\ObserverAccess::allows($observer,'/api/event-calendar','POST'),'Observer gained write routes.');
$observerWriter = array_replace($observer, ['observer_write_modules'=>['event_calendar'],'can_manage_event_calendar'=>true]);
$observerEvent = $repo->save(null,array_replace($base,['title'=>'Observer authored event']),$observerWriter);
$check($observerEvent['title']==='Observer authored event' && $repo->overview($observerWriter,'2026-10-01','2026-10-31')['can_manage'], 'Explicit Calendar writing did not enable its editor.');
$reject(fn()=>$repo->save($observerEvent['id'],['version'=>$observerEvent['version'],'title'=>'Downgraded write'],$observer));
$observerLink = ['version' => $observerEvent['version'], 'linked_rota' => true];
$reject(fn()=>$restricted->linkRota($observerEvent['id'], $observerLink, $observerWriter));
$observerEvent = $repo->linkRota($observerEvent['id'], $observerLink, $observerWriter);
$check($observerEvent['linked_rota'], 'The switch must apply to Observers with explicit Event Calendar Write.');
$observerEvent = $repo->save($observerEvent['id'],['version'=>$observerEvent['version'],'title'=>'Updated by Observer'],$observerWriter);
$observerEvent = $repo->archive($observerEvent['id'],['version'=>$observerEvent['version']],$observerWriter);
$check($observerEvent['deleted_at']!==null,'Explicit Calendar writer could not delete an event.');
// Exercise every flag combination on both INSERT and UPDATE, including turning a Rota link off.
foreach ([false,true] as $allDay) foreach ([false,true] as $linkedRota) {
    $entry=$repo->save(null,array_replace($base,['title'=>'Boolean storage regression','start_date'=>'2031-04-01','end_date'=>'2031-04-01','all_day'=>$allDay,'linked_rota'=>$linkedRota]),$manager);
    $check($entry['all_day']===$allDay&&$entry['linked_rota']===$linkedRota,'Event flag types changed during creation.');
    $entry=$repo->save($entry['id'],['version'=>$entry['version'],'all_day'=>!$allDay,'linked_rota'=>!$linkedRota,'start_time'=>'09:00','end_time'=>'10:00'],$manager);
    $check($entry['all_day']===!$allDay&&$entry['linked_rota']===!$linkedRota,'An unchecked event flag could not be saved on update.');
    $stored=$db->query('SELECT all_day,linked_rota FROM hub_event_calendar_events WHERE id='.(int)$entry['id'])->fetch();
    $check($stored['all_day']===(int)!$allDay&&$stored['linked_rota']===(int)!$linkedRota,'Event flags were not stored as integer 0/1 values.');
    $onRota=array_filter($repo->rotaDays($manager,'2031-04-01','2031-04-01')['2031-04-01']??[],fn(array $item):bool=>$item['id']===$entry['id']);
    $check((bool)$onRota===!$linkedRota,'Turning off an existing Rota link left its calendar event on the Rota.');
}
$auditCount=(int)$db->query('SELECT COUNT(*) FROM rota_audit_log')->fetchColumn();
$standalone=$repo->save(null,array_replace($base,['title'=>'Calendar only without Rota powers','start_date'=>'2031-05-01','end_date'=>'2031-05-01','linked_rota'=>false]),$noRota);
$standalone=$repo->save($standalone['id'],['version'=>$standalone['version'],'title'=>'Updated calendar-only event'],$noRota);
$check($standalone['linked_rota']===false&&$standalone['all_day']===false,'A calendar manager without Rota powers could not save a calendar-only timed event.');
$check($repo->rotaDays($manager,'2031-05-01','2031-05-01')===[]&&(int)$db->query('SELECT COUNT(*) FROM rota_audit_log')->fetchColumn()===$auditCount,'Calendar-only saves changed the Rota.');

$writer = $staff + ['can_write_event_calendar' => true];
$owned = $repo->save(null, array_replace($base, ['title' => 'Writer’s own event', 'linked_rota' => true]), $writer);
$check($owned['can_edit'] && !$repo->detail($event['id'], $writer)['can_edit'], 'Writers can edit only their own events.');
$check($owned['linked_rota'] && $owned['can_link_rota'], 'Calendar Write must be enough to create an event with a Rota link.');
$options = array_column($repo->overview($writer, '2026-10-01', '2026-10-31')['events'], 'can_link_rota', 'id');
$check($options[$owned['id']] && !$options[$event['id']], 'Day Settings must only offer links to events the writer can edit.');
$reject(fn() => $repo->linkRota($event['id'], ['version' => $repo->detail($event['id'], $writer)['version'], 'linked_rota' => true], $writer));
$reject(fn() => $restricted->linkRota($owned['id'], ['version' => $owned['version'], 'linked_rota' => false], $writer));
$reject(fn() => $restricted->save($owned['id'], ['version' => $owned['version'], 'linked_rota' => false], $writer));
$owned = $repo->linkRota($owned['id'], ['version' => $owned['version'], 'linked_rota' => false], $writer);
$check(!$owned['linked_rota'], 'A writer must be able to unlink their own event.');
$owned = $repo->save($owned['id'], ['version' => $owned['version'], 'title' => 'Edited by writer'], $writer);
$check($owned['title'] === 'Edited by writer', 'Writer could not edit their event.');
$reject(fn() => $repo->save($event['id'], ['version' => $repo->detail($event['id'], $writer)['version'], 'title' => 'Unauthorised edit'], $writer));
$reject(fn() => $repo->archive($owned['id'], ['version' => $owned['version']], $writer));
$reject(fn() => $repo->saveCategory(null, ['name' => 'Unauthorised category'], $writer));
$reject(fn() => $restricted->save(null, $base + ['linked_rota' => true], $writer));
$managerRank = array_replace($manager, ['position' => 'Manager']);
$check($repo->overview($managerRank, '2026-10-01', '2026-10-31')['can_link_rota']
    && !$restricted->overview($managerRank, '2026-10-01', '2026-10-31')['can_link_rota']
    && !$restricted->overview($writer, '2026-10-01', '2026-10-31')['can_link_rota']
    && $restricted->overview($manager, '2026-10-01', '2026-10-31')['can_link_rota'],
    'The linking switch must apply to writers and managers and exempt administrators.');
$reject(fn() => $restricted->save(null, $base + ['linked_rota' => true], $managerRank));
$policyEvent = $restricted->save(null, $base + ['linked_rota' => true], $manager);
$unlink = ['version' => $policyEvent['version'], 'linked_rota' => false];
$reject(fn() => $restricted->linkRota($policyEvent['id'], $unlink, $managerRank));
$reject(fn() => $restricted->save($policyEvent['id'], $unlink, $managerRank));
$updated = $restricted->save($policyEvent['id'], ['version' => $policyEvent['version'], 'title' => 'Edited with existing link'], $managerRank);
$check($updated['linked_rota'] && $updated['title'] === 'Edited with existing link', 'Editing an event must preserve its existing link.');
$check(!$restricted->linkRota($updated['id'], ['version' => $updated['version'], 'linked_rota' => false], $manager)['linked_rota'],
    'An administrator could not unlink an event while the manager switch was off.');

$withRotaTitle = $repo->save(null, array_replace($base, [
    'title' => 'Quarterly review with the operations team', 'rota_title' => '  Team briefing  ', 'all_day' => true,
    'start_date' => '2031-06-03', 'end_date' => '2031-06-04', 'repeat_rule' => 'weekly', 'repeat_until' => '2031-06-11',
    'linked_rota' => true,
]), $writer);
$id = $withRotaTitle['id'];
$check($withRotaTitle['rota_title'] === 'Team briefing', 'The separate Rota Title must be saved and trimmed.');
$calendar = $repo->overview($staff, '2031-06-01', '2031-06-15')['events'];
$check(array_column($calendar, 'title') === array_fill(0, 2, $withRotaTitle['title']), 'Rota Title changed the calendar display.');
$days = $repo->rotaDays($calendarOff, '2031-06-01', '2031-06-15');
$check(array_keys($days) === ['2031-06-03', '2031-06-04', '2031-06-10', '2031-06-11']
    && array_column(array_merge(...array_values($days)), 'title') === array_fill(0, 4, 'Team briefing'),
    'Every linked day must use the separate title, including the limited preview.');
$export = $repo->ical($staff, '2031-06-01', '2031-06-15');
$check(str_contains($export, 'SUMMARY:' . $withRotaTitle['title']) && !str_contains($export, 'SUMMARY:Team briefing'), 'Rota Title changed the calendar export.');
$reject(fn() => $restricted->save($id, ['version' => $withRotaTitle['version'], 'rota_title' => null], $writer));
$reject(fn() => $repo->save($id, ['version' => $withRotaTitle['version'], 'rota_title' => '   '], $writer));
$reject(fn() => $repo->save($id, ['version' => $withRotaTitle['version'], 'rota_title' => str_repeat('x', 201)], $writer));
$unlinked = $repo->linkRota($id, ['version' => $withRotaTitle['version'], 'linked_rota' => false], $writer);
$check($unlinked['rota_title'] === 'Team briefing' && $repo->rotaDays($manager, '2031-06-03', '2031-06-03') === [], 'Unlinking must hide the Rota event and keep its saved title.');
$relinked = $repo->linkRota($id, ['version' => $unlinked['version'], 'linked_rota' => true], $writer);
$check($repo->rotaDays($manager, '2031-06-03', '2031-06-03')['2031-06-03'][0]['title'] === 'Team briefing', 'Relinking lost the saved Rota Title.');
$sameTitle = $repo->save($id, ['version' => $relinked['version'], 'rota_title' => null], $writer);
$renamed = $repo->save($id, ['version' => $sameTitle['version'], 'title' => 'Rescheduled quarterly review'], $writer);
$check($renamed['rota_title'] === null
    && $repo->rotaDays($manager, '2031-06-03', '2031-06-03')['2031-06-03'][0]['title'] === $renamed['title'],
    'Same as Event Title must follow later changes to the main title.');

$occurrencesFor = static fn (array $series, string $from, string $to): array => array_values(array_filter(
    $repo->overview($staff, $from, $to)['events'],
    static fn (array $item): bool => $item['id'] === $series['id']
));
$startsFor = static fn (array $series, string $from, string $to): array => array_column($occurrencesFor($series, $from, $to), 'occurrence_start');
$weekendWeekly = $repo->save(null, array_replace($base, [
    'title' => 'Weekend training', 'start_date' => '2026-11-01', 'end_date' => '2026-11-02',
    'repeat_rule' => 'weekly', 'repeat_until' => '2026-11-08', 'repeat_weekend_direction' => 'backward',
    'repeat_weekend_weekday' => 1, 'linked_rota' => true,
]), $manager);
$firstMove = $occurrencesFor($weekendWeekly, '2026-10-26', '2026-10-26')[0] ?? [];
$check($weekendWeekly['first_occurrence_start'] === '2026-10-26' && $weekendWeekly['repeat_weekend_weekday'] === 1
    && ($firstMove['occurrence_end'] ?? null) === '2026-10-27' && $firstMove['start_time'] === '09:00',
    'A backward move must include the previous month, preserve times and move the entire span.');
$check($startsFor($weekendWeekly, '2026-10-01', '2026-11-15') === ['2026-10-26', '2026-11-02'],
    'Every weekly repeat must use its original anchor before moving to the selected weekday.');
$days = $repo->rotaDays($calendarOff, '2026-10-26', '2026-10-27');
$check(array_keys($days) === ['2026-10-26', '2026-10-27'], 'Rota must show the moved event on both of its days.');
$ics = $repo->ical($staff, '2026-10-26', '2026-10-26');
$check(str_contains($ics, 'DTSTART:20261026T090000Z') && str_contains($ics, 'DTEND:20261027T100000Z')
    && str_contains($ics, 'SUMMARY:Weekend training'), 'The export must use the moved dates and original time.');
$weekendAlerts = array_slice($eventAlerts(), -2);
$check(count($weekendAlerts) === 2 && $weekendAlerts[0]['link_url'] === '/tools/event-calendar?date=2026-10-26&event=' . $weekendWeekly['id']
    && str_contains($weekendAlerts[0]['message'], '26 Oct 2026 at 09:00'), 'The creation alert must open the first actual occurrence.');

$monthlyWeekend = $repo->save(null, array_replace($base, [
    'title' => 'End-of-month review', 'start_date' => '2027-01-30', 'end_date' => '2027-01-30', 'all_day' => true,
    'repeat_rule' => 'monthly', 'repeat_until' => '2027-05-30', 'repeat_weekend_direction' => 'forward',
    'repeat_weekend_weekday' => '4',
]), $manager);
$check($startsFor($monthlyWeekend, '2027-02-01', '2027-04-30') === ['2027-02-04', '2027-03-30', '2027-04-30'],
    'Monthly repeat anchors must skip missing dates and leave weekday occurrences in place.');
$check($startsFor($monthlyWeekend, '2027-06-03', '2027-06-03') === ['2027-06-03'],
    'A final weekend occurrence can move past its original repeat-through date.');

$yearlyWeekend = $repo->save(null, array_replace($base, [
    'title' => 'Annual review', 'start_date' => '2026-10-31', 'end_date' => '2026-10-31', 'all_day' => true,
    'repeat_rule' => 'yearly', 'repeat_until' => '2028-10-31', 'repeat_weekend_direction' => 'forward',
]), $manager);
$check($yearlyWeekend['first_occurrence_start'] === '2026-11-02'
    && $startsFor($yearlyWeekend, '2027-11-01', '2027-11-01') === ['2027-11-01']
    && $startsFor($yearlyWeekend, '2028-10-31', '2028-11-06') === ['2028-10-31'],
    'Nearest Weekday forward must pick Monday for weekend anchors and preserve a weekday anniversary.');

$dailyWeekend = $repo->save(null, array_replace($base, [
    'title' => 'Daily checks', 'start_date' => '2026-10-31', 'end_date' => '2026-10-31', 'all_day' => true,
    'repeat_rule' => 'daily', 'repeat_until' => '2026-11-06', 'repeat_weekend_direction' => 'forward',
    'repeat_weekend_weekday' => 5,
]), $manager);
$check($startsFor($dailyWeekend, '2026-11-02', '2026-11-02') === ['2026-11-02'],
    'A weekend move beyond the visible day must not hide a later nominal occurrence on that day.');
$check($startsFor($dailyWeekend, '2026-10-26', '2026-11-08') === ['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'],
    'Colliding daily starts must produce one occurrence per weekday in date order.');
$dailyWeekend = $repo->save($dailyWeekend['id'], ['version' => $dailyWeekend['version'],
    'repeat_weekend_direction' => 'backward', 'repeat_weekend_weekday' => null], $manager);
$check($startsFor($dailyWeekend, '2026-10-30', '2026-11-02') === ['2026-10-30', '2026-11-02'],
    'Nearest Weekday backward must pick Friday, with one occurrence for both weekend days.');
$unchanged = $repo->save($dailyWeekend['id'], ['version' => $dailyWeekend['version'], 'description' => 'An update from an existing client.'], $manager);
$check($unchanged['repeat_weekend_direction'] === 'backward' && $unchanged['repeat_weekend_weekday'] === null,
    'Edits omitting weekend controls must preserve the rule.');
$disabled = $repo->save($dailyWeekend['id'], ['version' => $unchanged['version'], 'repeat_weekend_direction' => null], $manager);
$check($startsFor($disabled, '2026-10-30', '2026-11-02') === ['2026-10-31', '2026-11-01', '2026-11-02'],
    'Turning off the flag must restore the unadjusted recurring dates.');
$nonRepeating = $repo->save($weekendWeekly['id'], ['version' => $weekendWeekly['version'], 'repeat_rule' => 'none'], $manager);
$check($nonRepeating['repeat_weekend_direction'] === null && $nonRepeating['repeat_weekend_weekday'] === null,
    'Turning off repeat must clear its weekend settings.');
$reject(fn () => $repo->save($monthlyWeekend['id'], ['version' => $monthlyWeekend['version'], 'repeat_weekend_direction' => 'sideways'], $manager));
$reject(fn () => $repo->save($monthlyWeekend['id'], ['version' => $monthlyWeekend['version'], 'repeat_weekend_weekday' => 6], $manager));
$movedClockGap = $repo->save(null, array_replace($base, [
    'start_date' => '2026-03-29', 'end_date' => '2026-03-29', 'start_time' => '01:30', 'end_time' => '03:00',
    'repeat_rule' => 'weekly', 'repeat_until' => '2026-04-05', 'repeat_weekend_direction' => 'forward',
]), $manager);
$check($movedClockGap['first_occurrence_start'] === '2026-03-30', 'A moved timed event must use the clock on the scheduled weekday.');

$db->exec("INSERT INTO rota_bank_holidays VALUES ('2027-05-03','Rota Bank Holiday'), ('2027-05-04','Local holiday'), ('2027-05-10','Manual holiday')");
$holidayRule = [
    'title' => 'Bank Holiday checks', 'start_date' => '2027-04-30', 'end_date' => '2027-04-30', 'all_day' => true,
    'repeat_rule' => 'daily', 'repeat_until' => '2027-05-05', 'repeat_weekend_direction' => 'forward',
    'repeat_move_for' => 'bank_holidays',
];
$holidayOnly = $repo->save(null, array_replace($base, $holidayRule), $manager);
$check($startsFor($holidayOnly, '2027-04-30', '2027-05-06') === ['2027-04-30', '2027-05-01', '2027-05-02', '2027-05-05'],
    'Bank Holiday-only repeats must preserve ordinary weekend starts, avoid consecutive holidays and collapse collisions.');
$saturdayRule = array_replace($holidayRule, [
    'title' => 'Saturday handover', 'start_date' => '2027-05-01', 'end_date' => '2027-05-01',
    'repeat_rule' => 'weekly', 'repeat_until' => '2027-05-01', 'linked_rota' => true,
]);
$weekendsOnly = $repo->save(null, array_replace($base, $saturdayRule, ['repeat_move_for' => null]), $manager);
$check($weekendsOnly['first_occurrence_start'] === '2027-05-03', 'An existing weekend-only rule must still use its Monday.');
$bothExclusions = $repo->save(null, array_replace($base, $saturdayRule, [
    'title' => 'Combined holiday handover', 'repeat_move_for' => 'weekends_and_bank_holidays',
]), $manager);
$check($bothExclusions['first_occurrence_start'] === '2027-05-05'
    && $startsFor($bothExclusions, '2027-05-05', '2027-05-05') === ['2027-05-05'],
    'A weekend move with Bank Holidays enabled must skip the blocked Mondays and Tuesdays.');
$check($repo->rotaDays($staff, '2027-05-05', '2027-05-05')['2027-05-05'][0]['id'] === $bothExclusions['id'],
    'The Rota marker must follow the eligible weekday.');
$alerts = array_slice($eventAlerts(), -2);
$check($alerts[0]['link_url'] === '/tools/event-calendar?date=2027-05-05&event=' . $bothExclusions['id'],
    'The notification must open the date used after moving across the Rota holidays.');

$longMove = $repo->save(null, array_replace($base, $saturdayRule, [
    'title' => 'Previous Monday', 'start_date' => '2027-05-15', 'end_date' => '2027-05-15', 'repeat_until' => '2027-05-15',
    'repeat_move_for' => 'weekends_and_bank_holidays', 'repeat_weekend_direction' => 'backward', 'repeat_weekend_weekday' => 1,
]), $manager);
$check($longMove['first_occurrence_start'] === '2027-04-26'
    && $startsFor($longMove, '2027-04-26', '2027-04-26') === ['2027-04-26'],
    'A specific weekday must wait through consecutive blocked weeks, including a move into an earlier month.');
$db->exec("DELETE FROM rota_bank_holidays WHERE holiday_date = '2027-05-04'");
$check($startsFor($bothExclusions, '2027-05-04', '2027-05-04') === ['2027-05-04']
    && $startsFor($bothExclusions, '2027-05-05', '2027-05-05') === [],
    'Removing a Bank Holiday from the Rota must recalculate existing events.');
$reject(fn () => $repo->save($holidayOnly['id'], ['version' => $holidayOnly['version'], 'repeat_move_for' => 'unsupported'], $manager));
$disabled = $repo->save($holidayOnly['id'], ['version' => $holidayOnly['version'], 'repeat_weekend_direction' => null], $manager);
$check($disabled['repeat_move_for'] === null && $startsFor($disabled, '2027-05-03', '2027-05-03') === ['2027-05-03'],
    'Clearing the exclusion settings must return Bank Holiday occurrences to their original dates.');

$monthEndRule = array_replace($base, [
    'title' => 'Monthly on the 31st', 'start_date' => '2027-01-31', 'end_date' => '2027-02-01',
    'repeat_rule' => 'monthly', 'repeat_until' => '2027-05-31',
    'repeat_missing_date_direction' => 'forward', 'linked_rota' => true,
]);
$monthEnd = $repo->save(null, $monthEndRule, $manager);
$movedFebruary = $occurrencesFor($monthEnd, '2027-03-01', '2027-03-01')[0] ?? [];
$check($monthEnd['repeat_weekend_direction'] === null && $monthEnd['repeat_missing_date_direction'] === 'forward'
    && ($movedFebruary['occurrence_start'] ?? null) === '2027-03-01'
    && $movedFebruary['occurrence_end'] === '2027-03-02' && $movedFebruary['start_time'] === '09:00',
    'Moving a missing date forward must keep the event times and duration.');
$check($startsFor($monthEnd, '2027-03-31', '2027-05-31') === ['2027-03-31', '2027-05-01', '2027-05-31'],
    'The series must keep its original day where possible and preserve weekends when only moving missing dates.');
$monthEnd = $repo->save($monthEnd['id'], ['version' => $monthEnd['version'], 'repeat_missing_date_direction' => 'backward'], $manager);
$check($startsFor($monthEnd, '2027-02-28', '2027-05-01') === ['2027-02-28', '2027-03-31', '2027-04-30'],
    'Moving backward must use the last day in each shorter month.');
$reject(fn () => $repo->save($monthEnd['id'], ['version' => $monthEnd['version'], 'repeat_missing_date_direction' => 'sideways'], $manager));
$monthEnd = $repo->save($monthEnd['id'], ['version' => $monthEnd['version'], 'repeat_rule' => 'weekly'], $manager);
$check($monthEnd['repeat_missing_date_direction'] === null, 'Switching to a weekly repeat must clear the missing-date flag.');

$yearlyLeap = $repo->save(null, array_replace($monthEndRule, [
    'start_date' => '2024-02-29', 'end_date' => '2024-02-29', 'repeat_rule' => 'yearly', 'repeat_until' => '2028-02-29',
    'repeat_missing_date_direction' => 'backward', 'all_day' => true, 'linked_rota' => false,
]), $manager);
$check($startsFor($yearlyLeap, '2025-02-28', '2025-03-01') === ['2025-02-28']
    && $startsFor($yearlyLeap, '2028-02-28', '2028-03-01') === ['2028-02-29'],
    'A leap-day series must fall back in a non-leap year and return to 29 February in a leap year.');
$yearlyLeap = $repo->save($yearlyLeap['id'], ['version' => $yearlyLeap['version'], 'repeat_missing_date_direction' => 'forward'], $manager);
$check($startsFor($yearlyLeap, '2025-02-28', '2025-03-01') === ['2025-03-01'], 'A leap-day series must be able to move forward to 1 March.');

$db->exec("INSERT INTO rota_bank_holidays VALUES ('2027-03-01', 'Manual Rota holiday')");
$seriesWithExclusions = $repo->save(null, array_replace($monthEndRule, [
    'title' => 'Month-end review with exclusions', 'repeat_until' => '2027-02-28',
    'repeat_weekend_direction' => 'forward', 'repeat_move_for' => 'weekends_and_bank_holidays',
]), $manager);
$check($startsFor($seriesWithExclusions, '2027-03-01', '2027-03-02') === ['2027-03-02'],
    'Repeat Through at month-end must include the missing date, then apply the Bank Holiday rule.');
$rotaForMove = $repo->rotaDays($staff, '2027-03-02', '2027-03-02')['2027-03-02'] ?? [];
$icsForMove = $repo->ical($staff, '2027-03-02', '2027-03-02');
$check(in_array($seriesWithExclusions['id'], array_column($rotaForMove, 'id'), true)
    && str_contains($icsForMove, 'UID:hub-event-' . $seriesWithExclusions['id'] . '-20270302@erchub.co.uk'),
    'The Rota and export must show the final date after applying both rules.');
$beforeMonthEnd = $repo->save($seriesWithExclusions['id'], ['version' => $seriesWithExclusions['version'], 'repeat_until' => '2027-02-27'], $manager);
$check($startsFor($beforeMonthEnd, '2027-03-01', '2027-03-02') === [], 'A cutoff before the last day of the month must exclude the missing occurrence.');

$series = $repo->save(null, array_replace($base, [
    'title' => 'Weekly checks', 'start_date' => '2032-02-03', 'end_date' => '2032-02-03',
    'repeat_rule' => 'weekly', 'repeat_until' => '2032-02-17',
]), $manager);
$selected = ['occurrence_date' => '2032-02-10', 'occurrence_start' => '2032-02-10'];
$move = ['version' => $series['version'], 'title' => 'Rescheduled check', 'linked_rota' => true, 'rota_title' => 'Team check',
    'start_date' => '2032-04-05', 'end_date' => '2032-04-05'] + $selected;
$reject(fn () => $repo->save($series['id'], $move, $writer));
$reject(fn () => $repo->save($series['id'], array_replace($move, ['occurrence_start' => '2032-02-11']), $manager));
$updated = $repo->save($series['id'], $move, $manager);
$check($updated['title'] === 'Weekly checks' && $updated['version'] === $series['version'] + 1
    && $startsFor($series, '2032-02-01', '2032-02-29') === ['2032-02-03', '2032-02-17'],
    'Editing an occurrence changed the series or left an event on the old day.');
$moved = $repo->detail($series['id'], $staff, $selected['occurrence_date'])['selected_occurrence'];
$check($moved['occurrence_changed'] && $moved['title'] === 'Rescheduled check' && $moved['occurrence_start'] === '2032-04-05'
    && $occurrencesFor($series, '2032-04-01', '2032-04-30')[0]['title'] === $moved['title']
    && $repo->rotaDays($staff, '2032-04-01', '2032-04-30')['2032-04-05'][0]['title'] === 'Team check'
    && str_contains($repo->ical($staff, '2032-04-01', '2032-04-30'), 'SUMMARY:Rescheduled check'),
    'The edited event outside the original series range was missing from the calendar, Rota, export, or detail.');
$deleted = $repo->archive($series['id'], ['version' => $updated['version'], 'occurrence_start' => '2032-04-05'] + $selected, $manager);
$check($deleted['deleted_at'] === null && !$occurrencesFor($series, '2032-04-01', '2032-04-30')
    && !$repo->rotaDays($staff, '2032-04-01', '2032-04-30')
    && $startsFor($series, '2032-02-01', '2032-02-29') === ['2032-02-03', '2032-02-17'],
    'Deleting the edited occurrence did not preserve the remaining dates or remove its Rota link.');

$colliding = $repo->save(null, array_replace($base, [
    'title' => 'Daily checks with weekend moves', 'start_date' => '2026-10-31', 'end_date' => '2026-10-31',
    'repeat_rule' => 'daily', 'repeat_until' => '2026-11-03', 'repeat_weekend_direction' => 'forward',
]), $manager);
$monday = $occurrencesFor($colliding, '2026-11-02', '2026-11-02');
$check(count($monday) === 1 && $monday[0]['occurrence_date'] === '2026-10-31',
    'Colliding slots did not expose one stable occurrence on Monday.');
$repo->archive($colliding['id'], ['version' => $colliding['version'],
    'occurrence_date' => $monday[0]['occurrence_date'], 'occurrence_start' => '2026-11-02'], $manager);
$check($startsFor($colliding, '2026-10-31', '2026-11-03') === ['2026-11-03'],
    'Deleting one displayed occurrence uncovered a duplicate for the same day.');

$strippedRepo = new ERCHub\EventCalendarRepository($db, showRotaBadgesWithoutAccess: false, allowStrippedCalendarAccess: true);
$stripDates = ['2035-04-01', '2035-04-04'];
$baseStrip = array_replace($base, ['start_date' => '2035-04-01', 'end_date' => '2035-04-02', 'start_time' => '20:00', 'end_time' => '00:00']);
$linkedStrip = $repo->save(null, array_replace($baseStrip, ['title' => 'Full private title', 'rota_title' => 'Rota notice', 'linked_rota' => true,
    'repeat_rule' => 'daily', 'repeat_until' => '2035-04-02']), $manager);
$repo->save(null, array_replace($baseStrip, ['title' => 'Same title', 'linked_rota' => true]), $manager);
$repo->save(null, array_replace($baseStrip, ['title' => 'Unlinked event']), $manager);
$repo->save(null, array_replace($baseStrip, ['title' => 'Cancelled link', 'linked_rota' => true, 'status' => 'cancelled']), $manager);
$archivedStrip = $repo->save(null, array_replace($baseStrip, ['title' => 'Archived link', 'linked_rota' => true]), $manager);
$repo->archive($archivedStrip['id'], ['version' => $archivedStrip['version']], $manager);
$strippedData = $strippedRepo->overview($calendarOff, ...$stripDates);
$check($strippedData['stripped'] && !$strippedData['can_write'] && !$strippedData['can_manage'] && !$strippedData['can_link_rota']
    && $strippedData['categories'] === [], 'The stripped calendar must have read-only navigation and no category data.');
$check(array_column($strippedData['events'], 'title') === ['Rota notice', 'Same title', 'Rota notice'], 'The limited calendar must only show active linked events and prefer their Rota Titles.');
$check(array_column($strippedData['events'], 'occurrence_end') === ['2035-04-01', '2035-04-01', '2035-04-02'],
    'Limited occurrences must use the same midnight rule as the Rota.');
foreach ($strippedData['events'] as $row) {
    $check(array_keys($row) === ['id', 'title', 'occurrence_start', 'occurrence_end', 'occurrence_key', 'color', 'text_color'],
        'The limited calendar returned private event data.');
}
$check($strippedRepo->overview($staff, ...$stripDates)['stripped'] === false, 'Read access must still open the full calendar.');
$stripBadges = $strippedRepo->rotaDays($calendarOff, ...$stripDates);
$check(array_column($stripBadges['2035-04-01'], 'title') === ['Rota notice', 'Same title'] && !isset($stripBadges['2035-04-01'][0]['location']),
    'Stripped access must retain the safe badges even when the badges-only switch is off.');
$reject(fn() => $strippedRepo->overview(array_replace($calendarOff, ['disabled_modules' => ['event_calendar', 'rota']]), ...$stripDates));
$reject(fn() => $strippedRepo->overview(array_replace($observer, ['observer_modules' => ['rota']]), ...$stripDates));
$reject(fn() => $strippedRepo->overview($calendarOff, $stripDates[0], $stripDates[1], true));
$reject(fn() => $strippedRepo->detail($linkedStrip['id'], $calendarOff));
$reject(fn() => $strippedRepo->ical($calendarOff, ...$stripDates));
$reject(fn() => $strippedRepo->save(null, $baseStrip, $calendarOff));
echo "Event Calendar: permissions, recurrence moves and exceptions, Rota Titles and links, recovery, export and Observer scope passed.\n";

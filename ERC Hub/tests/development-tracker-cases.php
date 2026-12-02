<?php
declare(strict_types=1);

function developmentCases(PDO $db, ERCHub\DevelopmentTrackerRepository $repo, array $actors): void
{
    $check = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
    $denied = static function (callable $action) use ($check): void {
        $rejected = false;
        try { $action(); } catch (InvalidArgumentException) { $rejected = true; }
        $check($rejected, 'An invalid or unauthorised action was allowed.');
    };
    [$admin, $submitter, $staff, $manager, $observer, $writer] = array_values($actors);
    $check($admin['can_manage_development_tracker'] && $admin['can_submit_development_requests'], 'Administrators need both tracker powers.');
    $check(!$staff['can_manage_development_tracker'] && !$staff['can_submit_development_requests'], 'Ordinary staff unexpectedly have tracker powers.');
    $check(!$submitter['can_manage_development_tracker'] && $submitter['can_submit_development_requests'], 'Submit and manage powers were not separated.');
    $denied(fn () => $repo->overview($staff));
    $denied(fn () => $repo->save(null, ['title'=>'Blocked','description'=>'No access'], $staff));
    $check(ERCHub\DevelopmentTrackerRepository::canView($observer) && !ERCHub\DevelopmentTrackerRepository::canSubmit($observer), 'Observer read-only grant is not read-only.');
    $check(ERCHub\DevelopmentTrackerRepository::canSubmit($writer) && !ERCHub\DevelopmentTrackerRepository::canManage($writer), 'Observer write grant unexpectedly provides manager powers.');
    $denied(fn () => $repo->save(null, ['title'=>'Blocked','description'=>'No access'], $observer));
    $base = ['title'=>'Rota Notes Lose Their Layout','description'=>"First line\nSecond line",'kind'=>'bug','product'=>'hub','priority'=>'high','checklist'=>[['text'=>'Reproduce the Problem'],['text'=>'Fix and Verify']]];
    $e = $repo->save(null, $base, $submitter);
    $denied(fn () => $repo->detail($e['id'], $staff));
    $denied(fn () => $repo->activity($e['id'], $staff));
    $denied(fn () => $repo->overview(array_replace($observer, ['observer_modules' => []])));
    $check($e['version'] === 1 && $e['status'] === 'new' && $e['checklist_total'] === 2 && $e['can_edit'], 'New request defaults are wrong.');
    $check($e['description'] === "First line\nSecond line", 'Plain text line breaks were lost.');
    $check(count($e['activity']['items']) === 1, 'Creation history is missing.');
    $check((int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn() === 2, 'New requests should notify both active managers, not their author.');
    $same = $repo->save($e['id'], ['version'=>$e['version']], $submitter);
    $check($same['version'] === 1 && count($same['activity']['items']) === 1, 'A no-op save created history or a version.');
    $denied(fn () => $repo->save($e['id'], ['version'=>1,'status'=>'done'], $submitter));
    $denied(fn () => $repo->save($e['id'], ['version'=>1,'assigned_to_user_id'=>1], $submitter));
    $denied(fn () => $repo->action($e['id'], 'tick', ['version'=>1,'item_id'=>$e['checklist'][0]['id'],'done'=>true], $submitter));
    $denied(fn () => $repo->save($e['id'], ['version'=>1,'checklist'=>[['text'=>'Already Done','done'=>true]]], $submitter));
    $foreign = $repo->save(null, ['title'=>'Other Request','description'=>'Other Request Body'], $admin);
    $denied(fn () => $repo->save($foreign['id'], ['version'=>1,'title'=>'Hijacked'], $submitter));
    $e = $repo->save($e['id'], ['version'=>1,'assigned_to_user_id'=>1,'target_date'=>'2030-04-20'], $manager);
    $e = $repo->save($e['id'], ['version'=>$e['version'],'title'=>'Clear Shift Notes'], $submitter);
    $check($e['assigned_to_user_id'] === 1 && $e['target_date'] === '2030-04-20', 'A submitter edit silently erased the manager planning.');
    $denied(fn () => $repo->save($e['id'], ['version'=>1,'title'=>'Stale Edit'], $admin));
    $check($repo->detail($e['id'], $admin)['title'] === 'Clear Shift Notes', 'A stale edit overwrote current work.');
    $e = $repo->action($e['id'], 'status', ['version'=>$e['version'],'status'=>'in_progress'], $manager);
    $check(!$repo->detail($e['id'], $submitter)['can_edit'], 'A submitter can edit a request after work has begun.');
    $denied(fn () => $repo->save($e['id'], ['version'=>$e['version'],'title'=>'No Longer Editable'], $submitter));
    $version = $e['version'];
    $e = $repo->action($e['id'], 'comment', ['body'=>'Extra context from the requester.'], $submitter);
    $check($e['version'] === $version && $e['comment_count'] === 1, 'A comment should not invalidate an open edit draft.');
    $check($e['activity']['items'][0]['kind'] === 'comment', 'Comment attribution/history is missing.');
    $denied(fn () => $repo->action($e['id'], 'comment', ['body'=>' '], $submitter));
    $denied(fn () => $repo->action($e['id'], 'tick', ['version'=>$e['version'],'item_id'=>'other-entry','done'=>true], $admin));
    $denied(fn () => $repo->action($e['id'], 'tick', ['version'=>$e['version'],'item_id'=>$e['checklist'][0]['id'],'done'=>'false'], $admin));
    $e = $repo->action($e['id'], 'tick', ['version'=>$e['version'],'item_id'=>$e['checklist'][0]['id'],'done'=>true], $manager);
    $check($e['checklist_done'] === 1, 'Checklist completion was not stored.');
    $e = $repo->action($e['id'], 'status', ['version'=>$e['version'],'status'=>'done'], $manager);
    $check($e['completed_at'] !== null && $e['status'] === 'done', 'Completion date or status was not saved.');
    $check($repo->overview($admin)['total'] === 1, 'Completed requests remain in the open queue.');
    $check($repo->overview($admin, ['scope'=>'done'])['total'] === 1, 'Completed requests cannot be found.');
    $e = $repo->action($e['id'], 'status', ['version'=>$e['version'],'status'=>'in_progress'], $admin);
    $check($e['completed_at'] === null, 'Reopening did not clear the completion date.');
    $denied(fn () => $repo->action($e['id'], 'archive', ['version'=>$e['version']], $submitter));
    $e = $repo->action($e['id'], 'archive', ['version'=>$e['version']], $admin);
    $check($e['archived_at'] !== null && !$e['can_edit'], 'Archive is not read-only.');
    $denied(fn () => $repo->detail($e['id'], $submitter));
    $denied(fn () => $repo->overview($submitter, ['scope'=>'archived']));
    $denied(fn () => $repo->action($e['id'], 'comment', ['body'=>'Archived Comment'], $admin));
    $check($repo->overview($admin, ['scope'=>'archived'])['total'] === 1, 'Archived requests are not recoverable.');
    $e = $repo->action($e['id'], 'restore', ['version'=>$e['version']], $admin);
    $check($e['archived_at'] === null && $e['checklist_done'] === 1 && $e['comment_count'] === 1, 'Restore lost checklist or discussion.');
    foreach ([['title'=>''],['description'=>''],['title'=>str_repeat('a',201)],['kind'=>'unknown'],['product'=>'unknown'],['reference_url'=>'javascript:alert(1)'],['reference_url'=>'//evil.example'],['reference_url'=>'/\\evil.example'],['target_date'=>'2030-02-30'],['assigned_to_user_id'=>3]] as $invalid) {
        $denied(fn () => $repo->save(null, $invalid + ['title'=>'Validation','description'=>'Validation Body'], $admin));
    }
    $check($repo->overview($admin, ['q'=>'%'])['total'] === 0, 'Wildcard search was not escaped.');
    $check($repo->overview($admin, ['q'=>'#'.$e['id']])['total'] === 1, 'Request number search failed.');
    $check($repo->overview($admin, ['scope'=>'assigned'])['total'] === 1, 'Assigned to Me filter failed.');
    $check($repo->overview($submitter, ['scope'=>'mine'])['total'] === 1, 'Raised by Me filter failed.');
    $writerEntry = $repo->save(null, ['title'=>'Observer Request','description'=>'A request from an explicitly authorised Observer.'], $writer);
    $denied(fn () => $repo->action($writerEntry['id'], 'status', ['version'=>1,'status'=>'done'], $writer));
    $repo->action($writerEntry['id'], 'status', ['version'=>1,'status'=>'planned'], $admin);
    $check((int)$db->query('SELECT COUNT(*) FROM hub_notifications WHERE user_id=6')->fetchColumn()===1,'An authorised Observer requester was not notified of progress.');
    for ($i=0;$i<53;$i++) $repo->action($e['id'], 'comment', ['body'=>'Progress Update '.$i], $admin);
    $activity = $repo->detail($e['id'], $admin)['activity'];
    $older = $repo->activity($e['id'], $admin, $activity['before']);
    $check(count($activity['items']) === 50 && $activity['has_more'] && count($older['items']) > 0, 'Older history is inaccessible.');
    $check(max(array_column($older['items'],'id')) < $activity['before'], 'History pagination overlaps.');
    for ($i=0;$i<42;$i++) $repo->save(null, ['title'=>'Queue Item '.$i,'description'=>'Pagination Check'], $admin);
    $page = $repo->overview($admin, ['scope'=>'all','page'=>2]);
    $check(count($page['entries']) > 0 && $page['page'] === 2 && $page['pages'] === 2, 'Request pagination failed.');
    $page1 = $repo->overview($admin, ['scope'=>'all']);
    $check($page1['entries'][0]['id'] > $page1['entries'][1]['id'], 'Latest requests are not first.');
    $check((int) $db->query("SELECT revision FROM hub_live_revisions WHERE channel='development-tracker'")->fetchColumn() > 50, 'Live revision did not follow changes.');
    echo "Development Tracker cases passed: permissions, own edits, planning preservation, version conflicts, checklists, completion, comments, history, notifications, archive/restore, search and pagination.\n";
}

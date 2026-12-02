<?php
declare(strict_types=1);
require __DIR__.'/event-calendar-fixture.php';
$check=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$snapshot=static fn():array=>array_map(static fn(string $table):array=>$db->query('SELECT * FROM '.$table.' ORDER BY 1')->fetchAll(),['hub_event_calendar_events','hub_event_calendar_history','hub_live_revisions','rota_audit_log']);
$reject=static function(Closure $action)use($snapshot,$check,$db):void{$before=$snapshot();try{$action();throw new LogicException('Invalid format accepted.');}catch(InvalidArgumentException){}$check(!$db->inTransaction()&&$before===$snapshot(),'A rejected style partially changed data.');};
$base=['title'=>'Formatted event <script>plain text</script>','description'=>'Plain text stays searchable','category_id'=>2,'start_date'=>'2032-06-15','end_date'=>'2032-06-15','linked_rota'=>true];
$styles=['title'=>['text_color'=>'#a1324b','font_size_px'=>18,'is_bold'=>false,'is_italic'=>true,'is_underline'=>true,'text_align'=>'center'],
    'description'=>['text_color'=>'#123456','font_size_px'=>16,'is_bold'=>true,'is_italic'=>false,'is_underline'=>true,'text_align'=>'right']];
$formatted=$repo->save(null,$base+['text_format'=>$styles],$manager);
$check($formatted['text_format']['title']['text_color']==='#A1324B' && $formatted['text_format']['description']===$styles['description'], 'Separate event formatting did not round-trip safely.');
$formatted=$repo->save($formatted['id'],['version'=>$formatted['version'],'location'=>'Updated without formatting payload'],$manager);
$check($formatted['text_format']['title']['font_size_px']===18 && $formatted['text_format']['description']['text_align']==='right', 'Partial/older saves erased formatting.');
$day=$repo->rotaDays($manager,'2032-06-15','2032-06-15')['2032-06-15'][0];
$check($day['text_format']===$formatted['text_format'] && !isset($day['description']), 'Linked Rota text lost shared formatting or gained unnecessary description content.');
$beforeVersion=$formatted['version'];
$formatted=$repo->save($formatted['id'],['version'=>$beforeVersion,'text_format'=>$formatted['text_format']],$manager);
$check($formatted['version']===$beforeVersion,'Unchanged formatting created spurious history/version changes.');
foreach ([['title'=>['text_color'=>'red;position:fixed']],['title'=>['font_size_px'=>7]],['description'=>['font_size_px'=>33]],['title'=>['font_size_px'=>'14.5']],['title'=>['is_bold'=>['bad']]],['title'=>['text_align'=>'justify']],['title'=>['style'=>'onclick']],['title'=>'<b>HTML</b>'],['unexpected'=>[]],'bad'] as $invalid) {
    $reject(fn()=>$repo->save($formatted['id'],['version'=>$formatted['version'],'text_format'=>$invalid],$manager));
}
$ics=$repo->ical($staff,'2032-06-15','2032-06-15');
$check(str_contains($ics,'DESCRIPTION:Plain text stays searchable')&&!str_contains($ics,'font_size_px'),'Formatted export was no longer plain text.');
$copy=$repo->save(null,array_replace($base,['text_format'=>$formatted['text_format'],'title'=>'Copied format']),$manager);
$check($copy['text_format']===$formatted['text_format'],'Duplicating event fields lost formatting.');
$formatted=$repo->archive($formatted['id'],['version'=>$formatted['version']],$manager);
$formatted=$repo->archive($formatted['id'],['version'=>$formatted['version']],$manager,true);
$check($formatted['text_format']['description']['text_align']==='right','Delete/restore lost styles.');
$formatted=$repo->save($formatted['id'],['version'=>$formatted['version'],'text_format'=>[]],$manager);
$check($formatted['text_format']['title']['font_size_px']===null && $formatted['text_format']['title']['text_color']==='' && !$formatted['text_format']['description']['is_underline'], 'Reset did not restore default formats.');
$db->prepare('UPDATE hub_event_calendar_events SET text_format_json=NULL WHERE id=?')->execute([$formatted['id']]);
$before=$repo->detail($formatted['id'],$manager);
$after=$repo->save($formatted['id'],['version'=>$before['version'],'title'=>$before['title']],$manager);
$check($before['version']===$after['version'],'A legacy event made a spurious style change on an unchanged save.');
echo "Event formatting passed: defaults, separate styles, allowlists, atomic rejection, no-op/legacy saves, partial saves, Rota sync, duplication, recovery, reset and plain-text exports.\n";

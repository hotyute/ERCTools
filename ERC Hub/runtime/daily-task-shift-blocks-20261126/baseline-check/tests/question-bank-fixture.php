<?php
declare(strict_types=1);

set_error_handler(static function(int $severity,string $message,string $file,int $line):never{throw new RuntimeException("$message at $file:$line");});
function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function hub_url(string $path):string{return $path;}
function hub_avatar_style(array $person):string{return '';}
function hub_initials(array $person):string{return 'QA';}

$user=['id'=>1,'username'=>'fixture','display_name'=>'Question editor','position'=>'Administrator','can_manage_tests'=>true];
$questions=[];
foreach(['single','multiple','true_false','text'] as $index=>$type){
    $questions[]=['id'=>$index+1,'question_text'=>'When reviewing an access-control system, which action should the team take to confirm that the agreed response procedure remains suitable?',
        'question_type'=>$type,'category_id'=>1,'category'=>'General','points'=>1,'tags'=>'induction, review','explanation'=>'A retained administrator explanation.',
        'active'=>true,'test_count'=>0,'test_ids'=>[],'display_order'=>($index+1)*10,'updated_at'=>'2026-10-21 12:00:00',
        'options'=>in_array($type,['single','multiple'],true)?array_map(static fn(int $number):array=>['key'=>(string)($number-1),'text'=>"Answer $number: a distinct response for the review scenario."],range(1,$type==='multiple'?12:4)):[],
        'correct_answers'=>match($type){'single'=>['1'],'multiple'=>['0','3'],'true_false'=>['true'],'text'=>['Follow the agreed procedure']}];
}
$adminData=['tests'=>['tests'=>[],'questions'=>$questions,'assignments'=>[],'users'=>[],
    'categories'=>[['id'=>1,'name'=>'General','parent_id'=>null,'depth'=>0,'path'=>'General','total_question_count'=>4]],'integrity_rules'=>[]],
    'leave'=>['year'=>2026,'balances'=>[],'requests'=>[]],'people'=>[],'permissions'=>null];
if(getenv('QUESTION_BANK_CATEGORIES')==='many'){
    $categories=[
        ['id'=>1,'name'=>'General','parent_id'=>null,'depth'=>0,'path'=>'General','total_question_count'=>1],
        ['id'=>2,'name'=>'MTA','parent_id'=>null,'depth'=>0,'path'=>'MTA','total_question_count'=>2],
        ['id'=>3,'name'=>'Physical Barriers to Delay and Discourage','parent_id'=>2,'depth'=>1,'path'=>'MTA / Physical Barriers to Delay and Discourage','total_question_count'=>2],
        ['id'=>4,'name'=>"Martyn's Law",'parent_id'=>null,'depth'=>0,'path'=>"Martyn's Law",'total_question_count'=>1],
    ];
    for($id=5;$id<=65;$id++){
        $parent=$id>=58?$id-1:($id%3===0?2:null);
        $depth=$id>=58?$id-56:($parent===null?0:1);
        $name=$id===65?str_repeat('LongCategoryNameWithoutSpaces',4):"Additional category $id";
        $path=$parent===null?$name:($categories[array_search($parent,array_column($categories,'id'),true)]['path'].' / '.$name);
        $categories[]=['id'=>$id,'name'=>$name,'parent_id'=>$parent,'depth'=>$depth,'path'=>$path,'total_question_count'=>0];
    }
    $adminData['tests']['categories']=$categories;
    foreach($adminData['tests']['questions'] as &$question){
        $question['category_id']=$question['id']<3?3:($question['id']===3?1:4);
    }
    unset($question);
}
$_GET['tab']='questions';
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Question Bank fixture</title></head>
<body data-notifications-live="0" data-session-idle-minutes="0" data-can-edit-site="<?= getenv('QUESTION_BANK_EDITOR')==='0'?'0':'1' ?>">
<template data-site-editor-state><?= e(json_encode(['can_edit'=>getenv('QUESTION_BANK_EDITOR')!=='0'],JSON_THROW_ON_ERROR)) ?></template>
<?php require dirname(__DIR__).'/views/admin.php'; ?>
</body></html>

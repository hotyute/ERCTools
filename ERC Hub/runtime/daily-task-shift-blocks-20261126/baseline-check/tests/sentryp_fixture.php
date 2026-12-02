<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/SenTrypTrackerRepository.php';
$db = new class('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace([' FOR UPDATE','INSERT IGNORE'],['','INSERT OR IGNORE'],$query),$options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT)');
$db->exec("INSERT INTO users VALUES (1,'admin','Administrator'),(2,'staff','Colleague'),(3,'observer','Observer')");
$db->exec('CREATE TABLE hub_portal_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)');
$schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
preg_match_all('/CREATE TABLE IF NOT EXISTS (hub_sentryp_tracker_\w+) \(\n(.*?)\n\) ENGINE=/s',$schema,$tables,PREG_SET_ORDER);
foreach($tables as $table) {
    $columns=[];
    foreach(explode("\n",$table[2]) as $line) {
        $line=trim($line," \t\r\n,");
        if(preg_match('/^(?:INDEX|UNIQUE KEY|CONSTRAINT)/',$line)) continue;
        if(str_starts_with($line,'id ')) $line='id INTEGER PRIMARY KEY AUTOINCREMENT';
        else $line=preg_replace('/ ON UPDATE CURRENT_TIMESTAMP| UNSIGNED/','',$line);
        $columns[]=$line;
    }
    if($table[1]==='hub_sentryp_tracker_entries') $columns[]='UNIQUE(source_key)';
    $db->exec('CREATE TABLE ' . $table[1] . ' (' . implode(',',$columns) . ')');
}
$clockNow = new DateTimeImmutable('2026-10-20 12:00:00',new DateTimeZone('Europe/London'));
$import = dirname(__DIR__) . '/database/imports/sentryp-tracker-2026.json';
$repo = new ERCHub\SenTrypTrackerRepository($db,$import,'Europe/London',static function() use (&$clockNow):DateTimeImmutable{return $clockNow;});
$admin=['id'=>1,'position'=>'Administrator','can_manage_sentryp_tracker'=>true];
$staff=['id'=>2,'position'=>'ERC'];
$observer=['id'=>3,'position'=>'Observer','observer_modules'=>['sentryp_tracker']];
if(getenv('SENTRYP_BROWSER_FIXTURE')==='1' || getenv('SENTRYP_FIXTURE_JSON')==='1') {
    function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    function hub_asset_url(string $asset):string{return '/assets/' . $asset;}
    $user=getenv('SENTRYP_FIXTURE_OBSERVER')==='1' ? $observer : (getenv('SENTRYP_FIXTURE_STAFF')==='1' ? $staff : $admin);
    $trackerData=$repo->overview($user,'2026-10');
    if(getenv('SENTRYP_FIXTURE_JSON')==='1') {
        $all=$repo->overview($user,'all');
        echo json_encode(['overview'=>$trackerData,'all'=>$all,'entries'=>array_map(fn(array $entry):array=>$repo->detail($entry['id'],$user),$all['entries'])],JSON_THROW_ON_ERROR);
        return;
    }
    $liveRevision=1;
    require dirname(__DIR__) . '/views/sentryp-tracker.php';
}

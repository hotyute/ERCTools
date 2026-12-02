<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/SenTrypTripDataRepository.php';
require dirname(__DIR__) . '/src/PermissionRepository.php';
$db = new class('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace([' FOR UPDATE','INSERT IGNORE'],['','INSERT OR IGNORE'],$query),$options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT)');
$db->exec("INSERT INTO users VALUES (1,'admin','Administrator'),(2,'staff','Editor'),(3,'reader','Reader'),(4,'observer','Observer')");
$db->exec('CREATE TABLE hub_portal_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)');
$db->exec('CREATE TABLE hub_position_capabilities (position_name TEXT, capability TEXT)');
$db->exec('CREATE TABLE hub_user_capabilities (user_id INTEGER, capability TEXT, effect TEXT)');
$schema = str_replace("\r\n","\n",file_get_contents(dirname(__DIR__) . '/database/migrations/20261106_sentryp_trip_data.sql'));
preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+) \(\n(.*?)\n\) ENGINE=/s',$schema,$tables,PREG_SET_ORDER);
foreach($tables as $table) {
    $columns=[];
    foreach(explode("\n",$table[2]) as $line) {
        $line=trim($line," \t\r\n,");
        if(preg_match('/^(?:INDEX|UNIQUE KEY|CONSTRAINT)/',$line)) continue;
        $columns[]=str_starts_with($line,'id ') ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : preg_replace('/ ON UPDATE CURRENT_TIMESTAMP| UNSIGNED/','',$line);
    }
    if($table[1]==='hub_sentryp_trip_data_entries') $columns[]='UNIQUE(source_key)';
    $db->exec('CREATE TABLE '.$table[1].' ('.implode(',',$columns).')');
}
$import=dirname(__DIR__).'/database/imports/sentryp-trip-data-lmt-2026.json';
$repo=new ERCHub\SenTrypTripDataRepository($db,$import);
$powers=new ERCHub\PermissionRepository($db);
$admin=['id'=>1,'position'=>'Administrator']; $admin+=$powers->flagsFor($admin);
$reader=['id'=>3,'position'=>'ERC']; $reader+=$powers->flagsFor($reader);
$db->exec("INSERT INTO hub_user_capabilities VALUES (2,'write_sentryp_trip_data','grant')");
$writer=['id'=>2,'position'=>'ERC']; $writer+=$powers->flagsFor($writer);
$observer=['id'=>4,'position'=>'Observer','observer_modules'=>['sentryp_trip_data']];
if (getenv('TRIP_DATA_FIXTURE')) {
    function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    function hub_asset_url(string $asset):string{return '/assets/'.$asset;}
    $actor=match(getenv('TRIP_DATA_ROLE')) {'reader'=>$reader,'writer'=>$writer,'observer'=>$observer,default=>$admin};
    $tripData=$repo->overview($actor); $liveRevision=1;
    if(getenv('TRIP_DATA_FIXTURE')==='json') {
        echo json_encode(['data'=>$tripData,'details'=>array_map(fn(array $entry):array=>$repo->detail($entry['id'],$actor),$tripData['entries'])],JSON_THROW_ON_ERROR);
    } else require dirname(__DIR__).'/views/sentryp-trip-data.php';
}

<?php
declare(strict_types=1);
// Preflight uses connection-private temporary tables. Installed mode seeds only
// the explicitly requested workbook import and verifies its provenance.
if (!in_array($argc,[6,7],true) || !in_array($argv[5], ['--preflight','--installed'],true)) throw new RuntimeException('Usage: verify-sentryp-trip-data.php SRC CONFIG MANIFEST MIGRATION MODE [ADMIN_CONFIG]');
[$script,$source,$configPath,$manifestPath,$migrationPath,$mode]=$argv;
require $source.'/Database.php';
require $source.'/SenTrypTripDataRepository.php';
require $source.'/PermissionRepository.php';
$config=require $configPath;
$connection=$config['database'];
if($mode==='--preflight') {
    // The web account intentionally cannot create tables. Use the deployment
    // account for connection-private tests without changing its grants.
    if($argc!==7) throw new RuntimeException('Preflight requires the deployment database configuration.');
    $server=json_decode(preg_replace('/^\xEF\xBB\xBF/','',file_get_contents($argv[6])),true,32,JSON_THROW_ON_ERROR);
    $parts=[];
    foreach(explode(';',$server['databaseConnectionString']) as $part) {
        if(str_contains($part,'=')) {[$key,$value]=array_map('trim',explode('=',$part,2));$parts[strtoupper($key)]=$value;}
    }
    $connection=['dsn'=>'mysql:host='.$parts['SERVER'].';port='.($parts['PORT']??'3306').';dbname='.$parts['DATABASE'].';charset=utf8mb4','username'=>$parts['UID'],'password'=>$parts['PWD']];
}
$db=(new ERCHub\Database($connection))->pdo();
function ensure(bool $condition,string $message):void {if(!$condition) throw new RuntimeException($message);}
if($mode==='--preflight') {
    $ddl=file_get_contents($migrationPath);
    $ddl=preg_replace('/^\s*CONSTRAINT [^\n]+\n/m','',$ddl);
    $ddl=preg_replace('/,\s*\)/',"\n)",$ddl);
    $ddl=str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE',$ddl);
    foreach(explode(';',$ddl) as $statement) if(trim($statement)!=='') $db->exec($statement);
    $db->exec('CREATE TEMPORARY TABLE hub_portal_settings (setting_key VARCHAR(160) NOT NULL PRIMARY KEY, setting_value LONGTEXT NOT NULL)');
}
$repo=new ERCHub\SenTrypTripDataRepository($db,$manifestPath);
$repo->seed();
$manifest=json_decode(file_get_contents($manifestPath),true,64,JSON_THROW_ON_ERROR);
$counts=[]; $cells=0;
$query=$db->prepare('SELECT * FROM hub_sentryp_trip_data_entries WHERE source_key=?');
foreach($manifest['records'] as $record) {
    $query->execute([$record['source_key']]);$stored=$query->fetch();
    ensure((bool)$stored,'An imported source is missing.');
    ensure(json_decode($stored['source_values_json'],true,64,JSON_THROW_ON_ERROR)===$record['source_values'],'Original source values changed.');
    $cells+=count($record['source_values']);
    $counts[$record['category']]=($counts[$record['category']]??0)+1;
    if($mode==='--preflight') ensure($stored['details']===$record['details'],'Imported details were truncated.');
}
ensure($cells===662 && $counts===$manifest['counts'],'Workbook reconciliation failed.');
ensure((int)$db->query("SELECT COUNT(*) FROM hub_sentryp_trip_data_entries WHERE source_key LIKE 'lmt-20261106:%'")->fetchColumn()===653,'Source count mismatch.');
$actor=$db->query("SELECT id,position FROM users WHERE position='Administrator' AND active=1 ORDER BY id LIMIT 1")->fetch();
ensure((bool)$actor,'An active Administrator is required for permission validation.');
$actor+= (new ERCHub\PermissionRepository($db))->flagsFor($actor);
ensure(ERCHub\SenTrypTripDataRepository::canManage($actor),'Administrator management must be available.');
if($mode==='--preflight') {
    $entry=$repo->save(null,['category'=>'hotels','label'=>'Connection-private test','details'=>'Never persisted in the live directory'],$actor);
    $entry=$repo->archive($entry['id'],['version'=>$entry['version']],$actor);
    $entry=$repo->archive($entry['id'],['version'=>$entry['version']],$actor,true);
    ensure($entry['version']===3 && count($repo->detail($entry['id'],$actor)['history'])===3,'Native MySQL CRUD/history failed.');
}
echo json_encode(['mode'=>$mode,'imported_records'=>653,'source_cells'=>$cells,'sections'=>$counts,'source_sha256'=>ERCHub\SenTrypTripDataRepository::SOURCE_HASH],JSON_THROW_ON_ERROR)."\n";

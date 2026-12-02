<?php
declare(strict_types=1);
if(PHP_OS_FAMILY!=='Linux'||posix_geteuid()!==0||$argc!==4)throw new RuntimeException('Run as root with source, private database config and migration.');
[$script,$source,$configPath,$migration]=$argv;
$config=json_decode(preg_replace('/^\xEF\xBB\xBF/','',file_get_contents($configPath)),true,32,JSON_THROW_ON_ERROR);$credentials=[];
foreach(explode(';',$config['databaseConnectionString'])as$part){if(!str_contains($part,'='))continue;[$key,$value]=array_map('trim',explode('=',$part,2));$credentials[strtoupper($key)]=$value;}
$db=new PDO('mysql:host='.$credentials['SERVER'].';port='.($credentials['PORT']??3306).';dbname='.$credentials['DATABASE'].';charset=utf8mb4',$credentials['UID'],$credentials['PWD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$db->exec("SET time_zone='+00:00'");
if(!class_exists(ZipArchive::class))throw new RuntimeException('PHP ZipArchive is required for personnel document bundles.');
require $source.'/src/PersonalFileRepository.php';
// Every write below targets connection-private temporary tables.
$db->exec('CREATE TEMPORARY TABLE users(id BIGINT UNSIGNED PRIMARY KEY,username VARCHAR(120),display_name VARCHAR(160),position VARCHAR(40),active TINYINT,initials VARCHAR(10),avatar_colour VARCHAR(20))');
$db->exec("INSERT INTO users VALUES(1,'admin','Administrator','Administrator',1,'AD','#123456'),(2,'manager','Manager','Manager',1,'MG','#123456'),(3,'reader','Reader','ERC',1,'RE','#123456'),(4,'employee','Employee','ERC',1,'EE','#123456')");
preg_match_all('/CREATE TABLE IF NOT EXISTS (hub_personnel_\w+) \(\n(.*?)\n\) ENGINE=([^;]+);/s',file_get_contents($migration),$tables,PREG_SET_ORDER);
if(count($tables)!==5)throw new RuntimeException('Incomplete Personal Files schema.');
foreach($tables as$table){$lines=array_filter(explode("\n",$table[2]),static fn($line)=>!preg_match('/^\s*CONSTRAINT /',$line));$body=preg_replace('/,\s*$/','',implode("\n",$lines));$db->exec('CREATE TEMPORARY TABLE '.$table[1]." (\n".$body."\n) ENGINE=".$table[3]);}
$repo=new ERCHub\PersonalFileRepository($db);$admin=['id'=>1,'position'=>'Administrator'];$manager=['id'=>2,'position'=>'Manager','can_manage_personal_files'=>true];$reader=['id'=>3,'position'=>'ERC','can_view_personal_files'=>true];
$file=$repo->saveFile(null,['user_id'=>4,'employee_name'=>'Employee','profile'=>['job_title'=>'Operator']],$admin);$id=(int)$file['id'];
$file=$repo->saveRecord($id,null,['title'=>'Employment Record','body'=>'Before','section_key'=>'employment'],$manager);$record=$file['records'][0];
$file=$repo->saveRecord($id,(int)$record['id'],['revision'=>1,'body'=>'After','reason'=>'Verified Against Original'],$manager);
if(count($repo->versions($id,(int)$record['id'],$reader))!==2)throw new RuntimeException('MySQL version retention failed.');
$file=$repo->saveRecord($id,null,['section_key'=>'health','title'=>'Hidden Health Record','body'=>'Restricted test'],$admin);
if(str_contains(json_encode([$repo->detail($id,$reader),$repo->overview($reader),$repo->export($id,$reader)]),'Hidden Health Record'))throw new RuntimeException('MySQL restricted record filtering failed.');
$file=$repo->checklist($id,'starter',['revision'=>$file['revision']],$admin);$count=count($file['records']);$file=$repo->checklist($id,'starter',['revision'=>$file['revision']],$admin);if(count($file['records'])!==$count)throw new RuntimeException('MySQL checklist duplicated entries.');
$file=$repo->fileAction($id,'archive',['revision'=>$file['revision'],'reason'=>'Test Archive'],$admin);$file=$repo->fileAction($id,'restore',['revision'=>$file['revision'],'reason'=>'Test Restore'],$admin);
try{$repo->saveFile($id,['revision'=>1,'employee_name'=>'Stale'],$admin);throw new LogicException('A stale write succeeded.');}catch(RuntimeException $e){if($e->getCode()!==409)throw $e;}
echo "MySQL Personal Files: schema, native prepared statements, versions, confidentiality, checklists, archive/restore and stale edits passed on temporary tables. No live personnel records changed.\n";

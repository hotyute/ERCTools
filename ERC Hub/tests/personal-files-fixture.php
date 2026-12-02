<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/PersonalFileRepository.php';
require_once dirname(__DIR__).'/src/PermissionRepository.php';
$db=new class(getenv('ERC_PFILE_TEST_DB')?'sqlite:'.getenv('ERC_PFILE_TEST_DB'):'sqlite::memory:') extends PDO {
    public function prepare(string $query,array $options=[]):PDOStatement|false{return parent::prepare(str_replace(' FOR UPDATE','',$query),$options);}
};
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
if(!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn()){
    $db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,username TEXT,display_name TEXT,position TEXT,active INTEGER,initials TEXT,avatar_colour TEXT);
        INSERT INTO users VALUES(1,'admin','Administrator','Administrator',1,'AD','#2F5268'),(2,'manager','File Manager','Manager',1,'FM','#197B64'),(3,'reader','File Reader','ERC',1,'FR','#DEB123'),(4,'employee','Employee Example','ERC',1,'EE','#DB8267'),(5,'former','Former Employee','ERC',0,'FE','#CCCCCC'),(6,'observer','Observer','Observer',1,'OB','#CCCCCC');
        CREATE TABLE hub_position_capabilities(position_name TEXT,capability TEXT);
        CREATE TABLE hub_user_capabilities(user_id INTEGER,capability TEXT,effect TEXT);
        INSERT INTO hub_user_capabilities VALUES(2,'manage_personal_files','grant'),(3,'view_personal_files','grant');
        CREATE TABLE hub_observer_module_access(user_id INTEGER,module_key TEXT)");
    $schema=file_get_contents(dirname(__DIR__).'/database/migrations/20261030-personal-files.sql');preg_match_all('/CREATE TABLE IF NOT EXISTS (hub_personnel_\w+) \(\n(.*?)\n\) ENGINE=/s',$schema,$tables,PREG_SET_ORDER);
    foreach($tables as$table){$columns=[];foreach(explode("\n",$table[2])as$line){$line=trim($line," \t\r\n,");if(preg_match('/^(?:INDEX|CONSTRAINT|UNIQUE KEY)/',$line))continue;$columns[]=str_starts_with($line,'id ')?'id INTEGER PRIMARY KEY AUTOINCREMENT':preg_replace('/ UNSIGNED/','',$line);}$db->exec('CREATE TABLE '.$table[1].'('.implode(',',$columns).')');}
    $db->exec('CREATE UNIQUE INDEX personnel_user ON hub_personnel_files(user_id);CREATE UNIQUE INDEX personnel_template ON hub_personnel_records(file_id,template_key);CREATE UNIQUE INDEX personnel_revision ON hub_personnel_versions(record_id,revision)');
}
$permissions=new ERCHub\PermissionRepository($db);$actors=[];foreach($db->query('SELECT * FROM users')->fetchAll()as$actor)$actors[(int)$actor['id']]=$actor+$permissions->flagsFor($actor);
$storage=getenv('ERC_PFILE_TEST_STORAGE')?:sys_get_temp_dir().'/erc-pfiles-test-'.getmypid();$repo=new ERCHub\PersonalFileRepository($db,$storage);
if(getenv('ERC_PFILE_SEED')==='1'&&!(int)$db->query('SELECT COUNT(*) FROM hub_personnel_files')->fetchColumn()){
    $file=$repo->saveFile(null,['user_id'=>4,'employee_name'=>'Employee Example','employee_number'=>'ERC-004','joined_on'=>'2025-02-10','review_on'=>date('Y-m-d',strtotime('-3 days')),'profile'=>['job_title'=>'Control Room Operator','department'=>'ERC Team','emergency_name'=>'Emergency Contact','emergency_phone'=>'01234 567890']],$actors[1]);
    $repo->saveRecord($file['id'],null,['section_key'=>'appointments','title'=>'Appointed to the ERC Team','body'=>'Day and night shift responsibilities agreed.','event_on'=>'2025-02-10','pinned'=>true,'status'=>'filed'],$actors[1]);
    $repo->saveRecord($file['id'],null,['section_key'=>'training','title'=>'Annual Qualification Renewal','body'=>'Confirm the current certificate and renewal arrangements.','event_on'=>date('Y-m-d'),'due_on'=>date('Y-m-d',strtotime('-2 days')),'expires_on'=>date('Y-m-d',strtotime('+15 days'))],$actors[1]);
    $repo->saveRecord($file['id'],null,['section_key'=>'health','title'=>'Restricted Health Record','body'=>'Private fixture text, restricted.','event_on'=>date('Y-m-d')],$actors[1]);
    $repo->saveFile(null,['user_id'=>5,'employee_name'=>'Former Employee','employment_status'=>'left','joined_on'=>'2020-01-01','left_on'=>'2024-06-30'],$actors[1]);
}

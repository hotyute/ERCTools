<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/EventCalendarRepository.php';
require_once dirname(__DIR__) . '/src/ObserverAccess.php';
require_once dirname(__DIR__) . '/src/NotificationRepository.php';
$db = new class(getenv('ERC_EVENT_TEST_DB') ? 'sqlite:' . getenv('ERC_EVENT_TEST_DB') : 'sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options=[]): PDOStatement|false {
        return parent::prepare(str_replace([' FOR UPDATE', 'UTC_TIMESTAMP()'], ['', 'CURRENT_TIMESTAMP'], $query),$options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn()) {
$db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,username TEXT,display_name TEXT,position TEXT,active INTEGER);
    INSERT INTO users VALUES(1,'manager','Calendar Manager','Administrator',1),(2,'staff','Colleague','ERC',1),
        (3,'observer','Observer','Observer',1),(4,'inactive','Inactive Staff','ERC',0),(5,'second','Second Manager','Manager',1);
    CREATE TABLE hub_notifications(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,type TEXT,title TEXT,
        message TEXT,link_url TEXT,actor_user_id INTEGER,is_read INTEGER DEFAULT 0,read_at TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE hub_live_revisions(channel TEXT PRIMARY KEY,revision INTEGER DEFAULT 0,updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
    INSERT INTO hub_live_revisions(channel,revision) VALUES('event-calendar',0);
    CREATE TABLE rota_bank_holidays(holiday_date TEXT PRIMARY KEY, title TEXT NOT NULL);
    CREATE TABLE rota_audit_log(id INTEGER PRIMARY KEY AUTOINCREMENT,action TEXT,staff_id INTEGER,shift_date TEXT,summary TEXT,actor_user_id INTEGER,actor_username TEXT)");
$schema=file_get_contents(dirname(__DIR__).'/database/schema.sql');
preg_match_all('/CREATE TABLE IF NOT EXISTS (hub_event_calendar_\w+) \(\n(.*?)\n\) ENGINE=/s',$schema,$tables,PREG_SET_ORDER);
foreach($tables as $table){
    $columns=[];
    foreach(explode("\n",$table[2]) as $line){
        $line=trim($line," \t\r\n,");if(preg_match('/^(?:INDEX|UNIQUE KEY|CONSTRAINT)/',$line))continue;
        // Match MySQL strict mode: unchecked booleans must be stored as 0, never an empty string.
        if(preg_match('/^(all_day|linked_rota)\s/',$line,$boolean))$line.=' CHECK ('.$boolean[1].' IN (0,1))';
        $columns[]=str_starts_with($line,'id ')?'id INTEGER PRIMARY KEY AUTOINCREMENT':preg_replace('/ ON UPDATE CURRENT_TIMESTAMP| UNSIGNED/','',$line);
    }
    if($table[1]==='hub_event_calendar_categories')$columns[]='UNIQUE(name)';
    $db->exec('CREATE TABLE '.$table[1].'('.implode(',',$columns).')');
}
$db->exec("INSERT INTO hub_event_calendar_categories(id,name,color,text_color) VALUES
    (1,'General','#E8F4F1','#174F49'),(2,'Meeting','#E7EFFB','#254B7B'),(3,'Training','#F0E9FA','#66438B')");
}
require __DIR__ . '/_repeat-exceptions-schema.php';
$notifications = new ERCHub\NotificationRepository($db);
$repo = new ERCHub\EventCalendarRepository($db, 'Europe/London', $notifications);
$manager=['id'=>1,'username'=>'manager','position'=>'Administrator','can_manage_event_calendar'=>true,'can_edit_rota'=>true];
$staff=['id'=>2,'username'=>'staff','position'=>'ERC'];
$observer=['id'=>3,'username'=>'observer','position'=>'Observer','observer_modules'=>['event_calendar']];
if(getenv('ERC_EVENT_BROWSER_FIXTURE')==='1'){
    if (!(int) $db->query('SELECT COUNT(*) FROM hub_event_calendar_events')->fetchColumn()) {
    $repo->save(null,['title'=>'Team briefing','description'=>'A shared operational briefing.','location'=>'Control room','category_id'=>2,'start_date'=>'2026-10-22','end_date'=>'2026-10-22','all_day'=>false,'start_time'=>'09:00','end_time'=>'09:30','linked_rota'=>true],$manager);
    $repo->save(null,['title'=>'Training session','category_id'=>3,'start_date'=>'2026-10-23','end_date'=>'2026-10-23','repeat_rule'=>'weekly','repeat_until'=>'2026-12-31'], $manager);
    $repo->save(null,['title'=>'Multi-day event','category_id'=>1,'start_date'=>'2026-10-21','end_date'=>'2026-10-24'], $manager);
    $db->exec("INSERT INTO rota_bank_holidays VALUES ('2026-11-02','Holiday from the Rota'), ('2026-10-27','Manual Rota holiday')");
    }
    $user=getenv('ERC_EVENT_OBSERVER')==='1'?$observer:(getenv('ERC_EVENT_STAFF')==='1'?$staff:$manager);
    $calendarData=$repo->overview($user,'2026-09-28','2026-11-08');$calendarData['selected_date']='2026-10-22';$calendarData['today']='2026-10-22';
    if(getenv('ERC_EVENT_FIXTURE_JSON')==='1'){
        echo json_encode(['data'=>$calendarData,'details'=>array_map(fn(array $event):array=>$repo->detail($event['id'],$user),array_values(array_column($calendarData['events'],null,'id')))],JSON_THROW_ON_ERROR);return;
    }
    function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    function hub_url(string $url):string{return $url;}
    $liveRevision=1;require dirname(__DIR__).'/views/event-calendar.php';
}

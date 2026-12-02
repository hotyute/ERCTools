<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/ObserverAccess.php';
require dirname(__DIR__) . '/src/PasswordCredentials.php';
require dirname(__DIR__) . '/src/AccountCreatorRepository.php';

use ERCHub\ObserverAccess;
use ERCHub\AccountCreatorRepository;

$db = new class('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace([' FOR UPDATE', 'INSERT IGNORE'], ['', 'INSERT OR IGNORE'], $query), $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
@$db->sqliteCreateFunction('FIELD', static fn ($needle, ...$values) => array_search($needle, $values, true) + 1);
@$db->sqliteCreateFunction('DATE_FORMAT', static fn ($value, $format) => $value);
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT UNIQUE, display_name TEXT, position TEXT, pod TEXT,
    initials TEXT, avatar_colour TEXT, active INTEGER, password_salt TEXT, password_hash TEXT, password_iterations INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, last_login_at TEXT);
    INSERT INTO users(id,username,display_name,position,active) VALUES(1,'admin','Administrator','Administrator',1);
    CREATE TABLE hub_observer_module_access(user_id INTEGER, module_key TEXT, granted_by_user_id INTEGER, PRIMARY KEY(user_id,module_key));
    CREATE TABLE hub_leave_entitlements(user_id INTEGER,leave_year INTEGER,allowance_days NUMERIC,updated_by_user_id INTEGER);
    CREATE TABLE hub_account_audit(id INTEGER PRIMARY KEY,action TEXT,target_user_id INTEGER,target_username TEXT,display_name TEXT,
    position TEXT,active INTEGER,password_changed INTEGER,observer_modules TEXT,actor_user_id INTEGER,actor_username TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$repo = new AccountCreatorRepository($db);
$access = new ObserverAccess($db);
$admin = ['id'=>1,'username'=>'admin','position'=>'Administrator'];
$check = static function(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$payload = ['username'=>'observer.test','display_name'=>'Observer test','position'=>'Observer','active'=>true,'password'=>'Isolated-test-password',
    'observer_modules'=>array_keys(ObserverAccess::MODULES), 'observer_write_modules'=>array_keys(ObserverAccess::WRITE_SCOPES),
    'observer_message_actions'=>['start','send','edit','delete']];
$created = $repo->create($payload, $admin);
$account = array_values(array_filter($created['accounts'], static fn ($a) => $a['username']==='observer.test'))[0];
$id = $account['id'];
$check(count($account['observer_write_modules'])===count(ObserverAccess::WRITE_SCOPES) && count($created['history'][0]['observer_write_modules'])===count(ObserverAccess::WRITE_SCOPES), 'Full write selection or its audit was lost.');
$check(strlen((string)$db->query('SELECT observer_modules FROM hub_account_audit ORDER BY id DESC LIMIT 1')->fetchColumn())>255, 'The long audit-grant regression was not exercised.');
$passwordBefore = $db->query('SELECT password_hash FROM users WHERE id='.$id)->fetchColumn();
$snapshot = static fn () => [$db->query('SELECT * FROM users ORDER BY id')->fetchAll(), $db->query('SELECT * FROM hub_observer_module_access ORDER BY module_key')->fetchAll(), $db->query('SELECT * FROM hub_account_audit ORDER BY id')->fetchAll()];
$reject = static function(Closure $operation) use ($snapshot,$check,$db): void {
    $before=$snapshot();
    try { $operation(); throw new LogicException('Invalid account permission save accepted.'); } catch (InvalidArgumentException|RuntimeException) {}
    $check(!$db->inTransaction() && $snapshot()===$before, 'Rejected access change partially saved.');
};
$edit=array_replace($payload,['password'=>'']);
foreach ([['observer_write_modules'=>['overview']], ['observer_modules'=>['messages'],'observer_write_modules'=>['rota']],
    ['observer_write_modules'=>['unknown']], ['observer_write_modules'=>[]]] as $invalid) {
    $reject(fn () => $repo->update($id,array_replace($edit,$invalid),$admin));
}
$reject(fn () => $repo->update($id,$edit,['id'=>4,'position'=>'Observer','observer_write_modules'=>array_keys(ObserverAccess::WRITE_SCOPES)]));
$view=array_replace($edit,['observer_write_modules'=>[],'observer_message_actions'=>[]]);
$result=$repo->update($id,$view,$admin);
$check($access->writeModulesForUser($id)===[] && count($access->modulesForUser($id))===count(ObserverAccess::MODULES),'View downgrade retained write actions or lost viewing.');
$check($db->query('SELECT password_hash FROM users WHERE id='.$id)->fetchColumn()===$passwordBefore,'Changing access altered the password.');
// Backwards-compatible legacy messaging payload retains exactly its selected actions.
$legacy=$view; unset($legacy['observer_write_modules']); $legacy['observer_message_actions']=['send','edit'];
$repo->update($id,$legacy,$admin);
$check($access->writeModulesForUser($id)===['messages'] && $access->messageActionsForUser($id)===['send','edit'],'Legacy messaging actions were widened or removed.');
$off=array_replace($view,['observer_modules'=>[]]);
$repo->update($id,$off,$admin);
$check($access->modulesForUser($id)===[] && $access->writeModulesForUser($id)===[] && $access->messageActionsForUser($id)===[],'Off retained stale grants.');
$db->exec("CREATE TRIGGER reject_audit BEFORE INSERT ON hub_account_audit BEGIN SELECT RAISE(ABORT,'Audit save failure'); END");
$before=$snapshot();
try { $repo->update($id,$edit,$admin); throw new LogicException('Unaudited grant accepted.'); } catch (PDOException) {}
$check(!$db->inTransaction() && $snapshot()===$before,'Failed audit did not roll back the access change.');
echo "Observer accounts: per-module writes, legacy messaging, long audits, validation, administrator-only saves, view/off revocation, unchanged passwords and atomic rollback passed.\n";

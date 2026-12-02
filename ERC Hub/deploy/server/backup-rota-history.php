<?php
declare(strict_types=1);
if($argc!==3)throw new RuntimeException('Usage: backup-rota-history.php ADMIN_CONFIG BACKUP_PATH');
[$script,$configPath,$backupPath]=$argv;
$parent=realpath(dirname($backupPath));
if(!$parent||!str_starts_with($parent,'/var/backups/erc-hub/')||$parent!==dirname($backupPath)||file_exists($backupPath)||is_link($backupPath))throw new RuntimeException('Unsafe database backup destination.');
$server=json_decode(preg_replace('/^\xEF\xBB\xBF/','',file_get_contents($configPath)),true,32,JSON_THROW_ON_ERROR);
$parts=[];
foreach(explode(';',$server['databaseConnectionString']) as $part)if(str_contains($part,'=')){[$key,$value]=array_map('trim',explode('=',$part,2));$parts[strtoupper($key)]=$value;}
if(!preg_match('/^[a-zA-Z0-9_]+$/D',$parts['DATABASE']??''))throw new RuntimeException('Invalid database name.');
umask(0077);$output=fopen($backupPath,'xb');
if(!$output)throw new RuntimeException('Could not create a private database backup.');
$environment=getenv();$environment['MYSQL_PWD']=$parts['PWD'];
$command=['/usr/bin/mariadb-dump','--protocol=TCP','--host='.$parts['SERVER'],'--port='.($parts['PORT']??'3306'),'--user='.$parts['UID'],
    '--default-character-set=utf8mb4','--single-transaction','--quick','--skip-comments','--no-tablespaces',$parts['DATABASE']];
$process=proc_open($command,[0=>['file','/dev/null','r'],1=>$output,2=>['pipe','w']],$pipes,null,$environment,['bypass_shell'=>true]);
if(!is_resource($process))throw new RuntimeException('Could not start the database backup.');
$error=stream_get_contents($pipes[2]);fclose($pipes[2]);$status=proc_close($process);fflush($output);fclose($output);
if($status!==0)throw new RuntimeException('Database backup failed: '.trim($error));
$size=filesize($backupPath);if($size<1024)throw new RuntimeException('The database backup is unexpectedly small.');
$dump=file_get_contents($backupPath);
foreach(['rota_entries','rota_staff_assignments','hub_leave_hours_entries'] as $table)if(!str_contains($dump,'CREATE TABLE `'.$table.'`'))throw new RuntimeException('A required table is missing from the database backup.');
echo json_encode(['backup'=>$backupPath,'bytes'=>$size,'sha256'=>hash_file('sha256',$backupPath)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";

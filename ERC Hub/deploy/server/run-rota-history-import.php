<?php
declare(strict_types=1);
if($argc!==5||!in_array($argv[1],['--dry-run','--apply'],true))throw new RuntimeException('Usage: run-rota-history-import.php --dry-run|--apply APP_CONFIG MANIFEST EXPECTED_SHA256');
[$script,$mode,$configPath,$manifestPath,$expected]=$argv;
if(!is_file($manifestPath)||is_link($manifestPath)||!hash_equals($expected,hash_file('sha256',$manifestPath)))throw new RuntimeException('The reviewed manifest file changed.');
require '/var/www/erc/src/Database.php';
require __DIR__.'/RotaHistoryImport.php';
$config=require $configPath;$db=(new ERCHub\Database($config['database']))->pdo();
$manifest=json_decode(file_get_contents($manifestPath),true,128,JSON_THROW_ON_ERROR);
if(($manifest['review_status']??'')!=='approved'||!empty($manifest['unresolved_questions']))throw new RuntimeException('The source ownership review is incomplete; no live import is permitted.');
$report=(new RotaHistoryImport($db))->run($manifest,$mode==='--apply',$expected);
echo json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";

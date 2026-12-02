<?php
require dirname(__DIR__,2).'/tests/rota-history-import-fixture.php';
$manifest=json_decode(file_get_contents($argv[1]??__DIR__.'/review-preview.json'),true,128,JSON_THROW_ON_ERROR);
echo json_encode((new RotaHistoryImport($db))->run($manifest,false,$digest($manifest)),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";

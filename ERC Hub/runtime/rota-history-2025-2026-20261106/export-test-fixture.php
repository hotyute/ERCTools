<?php
require dirname(__DIR__,2).'/tests/rota-history-import-fixture.php';
$manifest['review_status']='test-only';
file_put_contents(__DIR__.'/native-test-fixture.json',json_encode($manifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT)."\n");
echo "Exported an isolated rehearsal fixture; not approved for live application.\n";

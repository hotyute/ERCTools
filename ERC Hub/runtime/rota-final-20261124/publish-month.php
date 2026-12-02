<?php
declare(strict_types=1);

$month = $argv[1] ?? '';
$mode = $argv[2] ?? 'inspect';
if (!preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D', $month) || !in_array($mode, ['inspect', 'publish'], true)) {
    throw new InvalidArgumentException('Specify a rota month and an optional publish action.');
}

putenv('ERC_HUB_CONFIG=/etc/erc-hub/config.php');
require '/var/www/erc/src/bootstrap.php';

$db = hub_db();
$rota = hub_rota();
$lookup = $db->prepare('SELECT status, announcement, published_at FROM rota_months WHERE month_start = ? FOR UPDATE');
$date = $month . '-01';
$db->beginTransaction();
try {
    $lookup->execute([$date]);
    $original = $lookup->fetch();
    if ($original === false) {
        throw new RuntimeException('The selected month has no saved rota.');
    }

    $changed = false;
    if ($mode === 'publish' && ($original['status'] !== 'published' || $original['published_at'] === null)) {
        $rota->saveMonth([
            'month' => $month,
            'status' => 'published',
            'announcement' => $original['announcement'],
        ], ['id' => null, 'username' => 'System']);
        $changed = true;
    }

    $lookup->execute([$date]);
    $record = $lookup->fetch();
    if ($record === false || $record['announcement'] !== $original['announcement']
        || ($mode === 'publish' && ($record['status'] !== 'published' || $record['published_at'] === null))) {
        throw new RuntimeException('The month did not pass its publication checks.');
    }
    $db->commit();
} catch (Throwable $error) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    throw $error;
}

if ($mode === 'publish') {
    $rotaRecord = hub_rota()->month($month)['month_record'];
    if (($rotaRecord['status'] ?? '') !== 'published') {
        throw new RuntimeException('The live Rota month did not return Published.');
    }
}
echo json_encode(['month' => $month, 'status' => $record['status'], 'changed' => $changed], JSON_THROW_ON_ERROR), PHP_EOL;

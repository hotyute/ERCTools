<?php
declare(strict_types=1);
$privateMessageSettings = [
    'message_allow_edit' => getenv('ERC_POLICY_EDIT') === '0' ? '0' : '1',
    'message_allow_delete' => getenv('ERC_POLICY_DELETE') === '0' ? '0' : '1',
    'message_groups_on_approval' => getenv('ERC_GROUPS_ON_APPROVAL') === '1' ? '1' : '0',
];
require __DIR__ . '/attachment-storage-fixture.php';

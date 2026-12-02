<?php
declare(strict_types=1);
ob_start(); require __DIR__ . '/test_log_selection.php'; ob_end_clean();
$check = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$denied = static function (callable $action): void {
    try { $action(); } catch (InvalidArgumentException|RuntimeException) { return; }
    throw new RuntimeException('An unauthorised IT action was accepted.');
};
$reader = ['id' => 3, 'position' => 'ERC', 'read_only_modules' => ['it_faults']];
$writer = ['id' => 2, 'position' => 'ERC'];
$observer = ['id' => 4, 'position' => 'Observer', 'observer_modules' => ['it_faults']];
$allIds = array_column($faults->overview($admin, '2030-04')['faults'], 'id');
foreach ([$reader, $writer, $observer] as $actor) {
    $check(array_column($faults->overview($actor, '2030-04')['faults'], 'id') === $allIds, 'Everyone with module access must see the same active entries.');
    $detail = $faults->detail(14, $actor);
    $check($detail['fault']['id'] === 14 && !$detail['can_manage'], 'Reading a colleague’s entry must not grant editing powers.');
    $check(!isset($detail['assignment_users']), 'IT details must not return owner pickers.');
    $denied(fn () => $faults->update(14, ['priority' => 'critical'], $actor));
    $denied(fn () => $faults->overview($actor, '2030-04', true));
}
foreach ([['id' => 0], ['id' => 3, 'position' => 'ERC', 'disabled_modules' => ['it_faults']], ['id' => 4, 'position' => 'Observer']] as $actor) {
    $denied(fn () => $faults->overview($actor, '2030-04'));
    $denied(fn () => $faults->detail(14, $actor));
}
$denied(fn () => $faults->comment(14, 'Read access cannot comment', $reader));
$denied(fn () => $faults->comment(14, 'Observer View cannot comment', $observer));
$db->exec('CREATE TABLE IF NOT EXISTS hub_position_capabilities (position_name TEXT, capability TEXT)');
$db->exec('CREATE TABLE IF NOT EXISTS hub_user_capabilities (user_id INTEGER, capability TEXT, effect TEXT)');
$db->exec("INSERT INTO hub_it_faults(id,title,description,category,reporter_user_id,assigned_to_user_id,created_at)
    VALUES(201,'Shared Issue','A colleague can add useful information','Issue',3,4,'2026-10-20 10:00:00')");
$faults->comment(201, 'This affects another Pod too', $writer);
$targets = array_map('intval', $db->query("SELECT user_id FROM hub_notifications WHERE type = 'it_fault_comment' AND link_url = '/tools/it-faults#fault-201' ORDER BY user_id")->fetchAll(PDO::FETCH_COLUMN));
$check($targets === [1, 3], 'Comments should notify the reporter and managers, without notifying a legacy assigned owner.');
$legacyOwner = $db->query('SELECT assigned_to_user_id FROM hub_it_faults WHERE id = 201')->fetchColumn();
$faults->update(201, ['status' => 'investigating'], $admin);
$check($db->query('SELECT assigned_to_user_id FROM hub_it_faults WHERE id = 201')->fetchColumn() === $legacyOwner, 'Existing assignment data must be retained rather than erased.');
$before = $db->query('SELECT * FROM hub_it_faults WHERE id = 201')->fetch();
$denied(fn () => $faults->update(201, ['assigned_to_user_id' => 2], $admin));
$denied(fn () => $faults->selection(['action' => 'update', 'entries' => [['id' => 201, 'revision' => (int) $before['revision']]], 'changes' => ['assigned_to_user_id' => 2]], $admin));
$check($db->query('SELECT * FROM hub_it_faults WHERE id = 201')->fetch() === $before, 'Retired owner updates must not change the record.');
$pdf = ERCHub\ReportPdf::itFaultLog($faults->overview($reader, '2026-10'), '6 November 2026');
$check(str_contains($pdf, 'Company IT Log') && str_contains($pdf, 'Entered By') && !str_contains($pdf, '(Owner)'), 'The printable IT summary should show shared scope and entrant attribution, without Owner.');
echo "Shared IT access: everyone’s entries and details, read/write/manage boundaries, module Off, Observer access, retired ownership, comment notifications, preserved legacy data and shared PDF scope passed.\n";

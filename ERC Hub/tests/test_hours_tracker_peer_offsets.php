<?php

declare(strict_types=1);

require __DIR__ . '/test_rota_days_owed.php';
require_once dirname(__DIR__) . '/src/PortalSettingsRepository.php';

use ERCHub\HoursTrackerRepository;
use ERCHub\NotificationRepository;
use ERCHub\PortalSettingsRepository;

$db->exec('CREATE TABLE hub_portal_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL)');
$settings = new PortalSettingsRepository($db);
$tracker = static function () use ($db, $settings, &$clockNow): HoursTrackerRepository {
    return new HoursTrackerRepository($db, new NotificationRepository($db), 'Europe/London',
        static function () use (&$clockNow): DateTimeImmutable { return $clockNow; }, settings: $settings);
};
$db->exec("INSERT INTO users VALUES (71, 'first', 'First Person', 1, 'ERC'),
    (72, 'second', 'Peer', 1, 'ERC'), (73, 'third', 'Peer', 1, 'ERC')");
$db->exec("INSERT INTO rota_staff (id, display_name) VALUES (701, 'First Person'), (702, 'Peer')");
$db->exec("INSERT INTO rota_staff_assignments (id, staff_id, user_id, display_name, is_vacant, starts_on)
    VALUES (701, 701, 71, 'First Person', 0, '2020-01-01'), (702, 702, 72, 'Peer', 0, '2020-01-01')");
$first = ['id' => 71, 'position' => 'ERC'];
$second = ['id' => 72, 'position' => 'ERC'];
$today = $clockNow->format('Y-m-d');
$tomorrow = $clockNow->modify('+1 day')->format('Y-m-d');
$later = $clockNow->modify('+2 days')->format('Y-m-d');
$change = static fn (HoursTrackerRepository $repository, int $creditor, ?int $debtor, int $minutes, string $date): array =>
    $repository->adjust($admin, ['creditor_user_id' => $creditor, 'debtor_user_id' => $debtor,
        'direction' => $minutes < 0 ? 'remove' : 'add', 'minutes' => abs($minutes),
        'occurred_on' => $date, 'reason' => 'Peer offset regression']);
$payment = static fn (HoursTrackerRepository $repository, array $person, int $colleague, int $minutes, string $date): array =>
    $repository->create($person, ['relationship' => 'colleague_owes_me', 'counterparty_id' => $colleague,
        'entry_type' => 'repaid', 'minutes' => $minutes, 'occurred_on' => $date, 'note' => 'Peer repayment']);

$offset = $tracker();
$change($offset, 71, 72, 900, $today);
$change($offset, 72, 71, 720, $today);
$change($offset, 71, 73, 90, $today);
$change($offset, 73, 71, -30, $today);
$change($offset, 71, null, 75, $today);
$pairRows = static function (HoursTrackerRepository $repository) use ($admin): array {
    return array_values(array_filter($repository->overview($admin)['all_balances'], static fn (array $row): bool =>
        in_array($row['creditor_user_id'], [71, 72], true) && in_array($row['debtor_user_id'], [71, 72], true)));
};
$pair = $pairRows($offset);
$check(count($pair) === 1 && $pair[0]['creditor_user_id'] === 71 && $pair[0]['minutes'] === 180,
    '15h against 12h must leave one 3h balance in All Balances.');
$mine = $offset->overview($first);
$theirs = $offset->overview($second);
$check($mine['offset_peer_balances'] && $mine['owed_to_me_minutes'] === 375 && $mine['i_owe_minutes'] === 0
    && $theirs['owed_to_me_minutes'] === 0 && $theirs['i_owe_minutes'] === 180,
    'Personal totals must agree on the offset, preserve company hours, and keep same-name peers separate.');
$check(count($mine['entries']) === 5, 'Offsetting totals removed original entries from history.');

$db->exec("INSERT INTO hub_portal_settings VALUES ('hours_tracker_offset_peer_balances', '0')");
$gross = $tracker();
$check(!$gross->overview($first)['offset_peer_balances']
    && array_column($pairRows($gross), 'minutes') === [900, 720], 'Turning offsets off must restore both directions.');
$grossOnlyRepayment = $payment($gross, $first, 72, 181, $today);
$db->exec("UPDATE hub_portal_settings SET setting_value = '1'");
$offset = $tracker();
$rejects(fn () => $offset->review($grossOnlyRepayment['id'], 'approved', '', $admin),
    'Review must recheck the net balance of a repayment submitted when the setting was off.');
$gross->withdraw($grossOnlyRepayment['id'], $first);
$opposingPending = $payment($gross, $second, 71, 180, $today);
$rejects(fn () => $payment($offset, $first, 72, 181, $today), 'A pending opposite repayment funded another repayment.');
$gross->withdraw($opposingPending['id'], $second);

$reserved = $payment($offset, $first, 72, 60, $tomorrow);
$offset->review($reserved['id'], 'approved', '', $admin);
$change($offset, 72, 71, 240, $later);
$rota->saveEntry($cell($tomorrow, 'D', 701), $admin);
$held = ['pending_confirmation' => true] + $cell($tomorrow, 'D', 702);
$rota->saveEntry($held, $admin);
$rotaHours = $offset->rotaHours(702, $tomorrow, $admin, 'rota_shift');
$offset->saveRotaHours(['direction' => 'add'] + $payload($rotaHours, 720, 71), $admin, 'rota_shift');
$option = static function () use ($offset, $tomorrow, $admin): array {
    return array_values(array_filter($offset->rotaHours(701, $tomorrow, $admin, 'rota_shift')['options'],
        static fn (array $row): bool => $row['debtor_user_id'] === 72))[0];
};
$check($option()['balance_minutes'] === 120 && $option()['available_minutes'] === 120,
    'The Rota projection must net both directions and omit held hours.');
$rejects(fn () => $payment($offset, $first, 72, 121, $today), 'An earlier repayment spent hours reserved for tomorrow.');
$repayment = $payment($offset, $first, 72, 120, $today);
$offset->review($repayment['id'], 'approved', '', $admin);
$check($pairRows($offset)[0]['minutes'] === 60, 'A future opposite credit affected today’s balance.');

$clockNow = $clockNow->modify('+1 day');
$check($pairRows($offset) === [] && $offset->overview($second)['balances'] === [],
    'Equal effective amounts must settle the pair while the opposing Rota credit is held.');
$rota->saveEntry(['pending_confirmation' => false] + $cell($tomorrow, 'D', 702), $admin);
$check($pairRows($offset)[0]['creditor_user_id'] === 72 && $pairRows($offset)[0]['minutes'] === 720
    && $option()['balance_minutes'] === -720, 'Confirmation must reverse the net debt once, including signed Rota projections.');
$clockNow = $clockNow->modify('+1 day');
$check($pairRows($offset)[0]['minutes'] === 960, 'The scheduled opposing credit must offset on its effective date.');

$beforeToggle = $db->query('SELECT * FROM hub_leave_hours_entries ORDER BY id')->fetchAll();
$db->exec("UPDATE hub_portal_settings SET setting_value = '0'");
$check(array_column($pairRows($tracker()), 'minutes') === [1680, 720]
    && $db->query('SELECT * FROM hub_leave_hours_entries ORDER BY id')->fetchAll() === $beforeToggle,
    'Toggling must change the calculation without rewriting the ledger.');
echo "Peer offsets passed: both perspectives, independent company and namesake balances, approvals, repayments, Rota holds and effective dates.\n";

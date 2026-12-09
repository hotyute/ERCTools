<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/NotificationRepository.php';
require dirname(__DIR__) . '/src/HoursTrackerRepository.php';

use ERCHub\HoursTrackerRepository;
use ERCHub\NotificationRepository;

$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace([' FOR UPDATE', '<=>', 'NOW()', 'UTC_TIMESTAMP()', 'staff.is_temporary = 0 OR ? = 1'],
            ['', 'IS', 'CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP', 'staff.is_temporary = 0 OR CAST(? AS INTEGER) = 1'], $query);
        if (str_contains($query, 'ON DUPLICATE KEY UPDATE')) {
            $key = str_contains($query, 'INSERT INTO hub_live_revisions') ? 'channel' : 'staff_id, shift_date';
            $query = str_replace('ON DUPLICATE KEY UPDATE', 'ON CONFLICT(' . $key . ') DO UPDATE SET', $query);
            $query = preg_replace('/VALUES\((\w+)\)/', 'excluded.$1', $query);
        }
        return parent::prepare($query, $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
@$db->sqliteCreateFunction('DATE_FORMAT', static function (?string $value, string $format): ?string {
    return $value === null ? null : (new DateTimeImmutable($value))->format(strtr($format,
        ['%Y' => 'Y', '%m' => 'm', '%d' => 'd', '%H' => 'H', '%i' => 'i', '%s' => 's', 'T' => '\\T', 'Z' => '\\Z']));
}, 2);
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, active INTEGER, position TEXT)");
$db->exec("INSERT INTO users VALUES (1, 'admin', 'Admin', 1, 'Administrator'),
                              (2, 'alice', 'Alice', 1, 'ERC'),
                              (3, 'bob', 'Bob', 1, 'ERC')");
$db->exec("CREATE TABLE hub_leave_hours_entries (
    id INTEGER PRIMARY KEY AUTOINCREMENT, creditor_user_id INTEGER, debtor_user_id INTEGER,
    entry_type TEXT, minutes INTEGER, occurred_on TEXT, note TEXT, status TEXT DEFAULT 'pending',
    submitted_by_user_id INTEGER, reviewed_by_user_id INTEGER, reviewed_at TEXT, review_note TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
[$approvalSchema, $backfillHoursApprovals] = explode(';', file_get_contents(dirname(__DIR__) . '/database/migrations/20261119-hours-approval-audit.sql'), 3);
$approvalSchema = preg_replace('/^    INDEX[^\r\n]*\R/m', '', $approvalSchema);
$approvalSchema = preg_replace('/\) ENGINE=.*$/m', ')', $approvalSchema);
$approvalSchema = str_replace('BIGINT UNSIGNED', 'INTEGER', $approvalSchema);
$db->exec($approvalSchema);
$backfillHoursApprovals = str_replace('ON DUPLICATE KEY UPDATE hours_entry_id = VALUES(hours_entry_id)', 'ON CONFLICT(hours_entry_id) DO NOTHING', $backfillHoursApprovals);
$db->exec("CREATE TABLE hub_notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, type TEXT, title TEXT,
    message TEXT, link_url TEXT, actor_user_id INTEGER
)");
$db->exec("CREATE TABLE hub_leave_hours_cancellations (
    hours_entry_id INTEGER PRIMARY KEY, cancelled_by_user_id INTEGER NOT NULL,
    cancelled_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
)");
$db->exec("CREATE TABLE rota_staff (id INTEGER PRIMARY KEY, display_name TEXT, active INTEGER DEFAULT 1, is_temporary INTEGER DEFAULT 0)");
$db->exec("CREATE TABLE rota_staff_assignments (id INTEGER PRIMARY KEY, staff_id INTEGER, user_id INTEGER,
    display_name TEXT, team_label TEXT DEFAULT 'ERC team', is_vacant INTEGER DEFAULT 0, starts_on TEXT, ends_on TEXT)");
$db->exec("CREATE TABLE rota_shift_types (id INTEGER PRIMARY KEY, code TEXT, name TEXT, rota_effect TEXT,
    color TEXT, text_color TEXT, sort_order INTEGER DEFAULT 0, active INTEGER DEFAULT 1)");
$db->exec("CREATE TABLE rota_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, staff_id INTEGER, shift_date TEXT, shift_type_id INTEGER,
    display_code TEXT, text_size_px INTEGER, wrap_text INTEGER NOT NULL DEFAULT 1, work_start_time TEXT, work_end_time TEXT, work_shift_type TEXT,
    note TEXT, confirmed INTEGER DEFAULT 0, extra_duty INTEGER DEFAULT 0,
    shift_swap INTEGER DEFAULT 0, pattern_changed INTEGER DEFAULT 0, pending_confirmation INTEGER DEFAULT 0,
    updated_by_user_id INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(staff_id, shift_date))");
$approvalLinksSchema = file_get_contents(dirname(__DIR__) . '/database/migrations/20261209-hours-approval-rota-links.sql');
$approvalLinksSchema = preg_replace('/^    INDEX[^\r\n]*\R/m', '', $approvalLinksSchema);
$approvalLinksSchema = preg_replace('/\) ENGINE=.*$/m', ');', $approvalLinksSchema);
$db->exec(str_replace('BIGINT UNSIGNED', 'INTEGER', $approvalLinksSchema));
$approvalTypesSchema = file_get_contents(dirname(__DIR__) . '/database/migrations/20261209-hours-approval-rota-types.sql');
$db->exec(str_replace('ADD COLUMN IF NOT EXISTS', 'ADD COLUMN', $approvalTypesSchema));
require __DIR__ . '/_rota-shift-swap-links-schema.php';
$db->exec("CREATE TABLE rota_cell_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, staff_id INTEGER, shift_date TEXT, content TEXT,
    text_color TEXT, font_size_px INTEGER, is_bold INTEGER DEFAULT 0, is_italic INTEGER DEFAULT 0, is_underline INTEGER DEFAULT 0,
    text_align TEXT DEFAULT 'center', updated_by_user_id INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(staff_id, shift_date))");
$db->exec("CREATE TABLE rota_private_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, staff_id INTEGER, shift_date TEXT, content TEXT,
    created_by_user_id INTEGER, updated_by_user_id INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(staff_id, shift_date))");
$db->exec("CREATE TABLE rota_private_note_replies (id INTEGER PRIMARY KEY AUTOINCREMENT, note_id INTEGER, user_id INTEGER,
    content TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(note_id) REFERENCES rota_private_notes(id) ON DELETE CASCADE)");
$db->exec("CREATE TABLE rota_private_note_reads (note_id INTEGER, user_id INTEGER, last_read_reply_id INTEGER DEFAULT 0,
    read_at TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(note_id, user_id),
    FOREIGN KEY(note_id) REFERENCES rota_private_notes(id) ON DELETE CASCADE)");
$db->exec("CREATE TABLE rota_audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, action TEXT, staff_id INTEGER,
    shift_date TEXT, summary TEXT, actor_user_id INTEGER, actor_username TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$db->exec("CREATE TABLE hub_rota_hours_deductions (id INTEGER PRIMARY KEY AUTOINCREMENT, staff_id INTEGER,
    shift_date TEXT, entry_type TEXT DEFAULT 'rota_do', hours_entry_id INTEGER UNIQUE)");
$repo = new HoursTrackerRepository($db, new NotificationRepository($db), 'Europe/London');
$admin = ['id' => 1, 'position' => 'Administrator'];
$alice = ['id' => 2, 'position' => 'ERC'];
$today = (new DateTimeImmutable('today', new DateTimeZone('Europe/London')))->format('Y-m-d');

$claim = $repo->create($alice, [
    'relationship' => 'colleague_owes_me', 'counterparty_id' => 3,
    'entry_type' => 'earned', 'minutes' => 120,
    'occurred_on' => $today, 'note' => 'Covered Bob',
]);
$repo->review($claim['id'], 'approved', '', $admin);

$adminNotificationCount = (int) $db->query('SELECT COUNT(*) FROM hub_notifications WHERE user_id = 1')->fetchColumn();
$ownClaim = $repo->create($admin, [
    'relationship' => 'company_owes_me', 'entry_type' => 'earned', 'minutes' => 90,
    'occurred_on' => $today, 'note' => 'Administrator cover',
]);
$ownApproval = $repo->review($ownClaim['id'], 'approved', '', $admin);
if ($ownApproval['status'] !== 'approved' || $ownApproval['reviewed_by_user_id'] !== 1) {
    throw new RuntimeException('An Administrator could not approve their own hours entry.');
}
if ((int) $db->query('SELECT COUNT(*) FROM hub_notifications WHERE user_id = 1')->fetchColumn() !== $adminNotificationCount) {
    throw new RuntimeException('Self-approval generated a notification to the approving Administrator.');
}

foreach ([['add', 30], ['remove', 45]] as [$direction, $minutes]) {
    $record = $repo->adjust($admin, [
        'creditor_user_id' => 2, 'debtor_user_id' => 3, 'direction' => $direction,
        'minutes' => $minutes, 'occurred_on' => $today, 'reason' => 'Corrected timesheet',
    ]);
    if ($record['status'] !== 'approved' || $record['reviewed_by_user_id'] !== 1
        || $record['entry_type'] !== ($direction === 'add' ? 'adjust_add' : 'adjust_remove')) {
        throw new RuntimeException('An Administrator adjustment was not immediately approved and audited.');
    }
}
$aliceHours = $repo->overview($alice);
if ($aliceHours['owed_to_me_minutes'] !== 105 || count($aliceHours['entries']) !== 3) {
    throw new RuntimeException('The approved corrections did not update the participant balance and history.');
}
$adminHours = $repo->overview($admin);
$aliceBobBalance = array_values(array_filter($adminHours['admin_balances'],
    static fn (array $row): bool => $row['creditor_user_id'] === 2 && $row['debtor_user_id'] === 3));
if (count($adminHours['adjustments']) !== 2 || count($aliceBobBalance) !== 1 || $aliceBobBalance[0]['minutes'] !== 105) {
    throw new RuntimeException('The Administrator adjustment audit trail or balance is incorrect.');
}
$repo->adjust($admin, ['creditor_user_id' => 2, 'debtor_user_id' => 3, 'direction' => 'remove',
    'minutes' => 106, 'occurred_on' => $today, 'reason' => 'Reverse the debt by one minute']);
if ($repo->overview($alice)['i_owe_minutes'] !== 1 || $repo->overview(['id' => 3, 'position' => 'ERC'])['owed_to_me_minutes'] !== 1) {
    throw new RuntimeException('A negative adjustment did not reverse who owes whom.');
}
$repo->adjust($admin, ['creditor_user_id' => 2, 'debtor_user_id' => 3, 'direction' => 'add',
    'minutes' => 106, 'occurred_on' => $today, 'reason' => 'Restore the baseline after the signed-balance check']);
try {
    $repo->adjust($alice, [
        'creditor_user_id' => 2, 'debtor_user_id' => null, 'direction' => 'add',
        'minutes' => 60, 'occurred_on' => $today, 'reason' => 'Unauthorised',
    ]);
    throw new RuntimeException('A non-Administrator adjusted tracked hours.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'A non-Administrator adjusted tracked hours.') throw $error;
}

echo "Hours Tracker adjustment checks passed.\n";

<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/ColourProfilePreferencesRepository.php';

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

$canManage = getenv('COUNTRY_CAN_MANAGE') !== '0';
$observerFixture = getenv('COUNTRY_OBSERVER') === '1';
$user = ['id' => $canManage ? 1 : 2, 'position' => $observerFixture ? 'Observer' : ($canManage ? 'Administrator' : 'ERC')];
$countryView = getenv('COUNTRY_VIEW') ?: ($canManage ? 'manage' : 'mine');
$countryColours = ['colours' => array_replace(ERCHub\ColourProfilePreferencesRepository::sections()['countries']['defaults'],
    json_decode(getenv('COUNTRY_COLOURS') ?: '{}', true, 512, JSON_THROW_ON_ERROR))];
$liveRevision = 1;
$component = [
    'updated_on' => '2026-09-01', 'submitted' => false, 'signed_off' => false, 'changes_requested' => false,
    'signed_off_on' => null, 'review_note' => null, 'changes_note' => null, 'actioned_on' => null,
    'legacy_staff_checked' => false, 'due_on' => '2026-12-01', 'status' => 'updated',
];
$country = [
    'id' => 1, 'name' => 'Afghanistan', 'staff_id' => 1, 'assignee_user_id' => 2, 'legacy_owner_name' => 'xxx',
    'owner_name' => 'Jon', 'owner_label' => 'Jon', 'cycle_months' => 3, 'set_code' => 'A', 'active' => true,
    'components' => ['local_intel' => $component, 'embassy' => $component, 'country_intel' => $component],
];
$countryData = [
    'countries' => [
        $country,
        array_replace($country, ['id' => 2, 'name' => 'Albania']),
        array_replace($country, ['id' => 3, 'name' => 'Algeria']),
        array_replace($country, ['id' => 4, 'name' => 'Andorra', 'cycle_months' => 6, 'set_code' => 'B']),
        array_replace($country, ['id' => 5, 'name' => 'Argentina', 'staff_id' => 2, 'assignee_user_id' => 3, 'owner_name' => 'Mick', 'owner_label' => 'Mick', 'cycle_months' => null, 'set_code' => 'N']),
    ],
    'stats' => ['countries' => 5, 'overdue' => 0, 'due_soon' => 0, 'awaiting_review' => 0, 'unassigned' => 0],
    'users' => [
        ['id' => 1, 'display_name' => 'Administrator', 'username' => 'admin'],
        ['id' => 2, 'display_name' => 'Jon', 'username' => 'jon'],
        ['id' => 3, 'display_name' => 'Mick', 'username' => 'mick'],
    ],
    'staff' => [
        ['id' => 1, 'name' => 'Jon', 'user_id' => 2, 'account_name' => 'Jon', 'country_count' => 4],
        ['id' => 2, 'name' => 'Mick', 'user_id' => 3, 'account_name' => 'Mick', 'country_count' => 1],
    ],
    'sets' => [
        ['code' => 'A', 'name' => '3-month updates', 'sort_order' => 10],
        ['code' => 'B', 'name' => '6-month updates', 'sort_order' => 20],
    ],
    'source_conflicts' => [], 'can_manage' => $canManage, 'manage' => $canManage && $countryView !== 'mine',
];
if ($countryView === 'all') {
    $countryData['countries'] = array_map(static fn (array $row): array => array_intersect_key($row,
        array_flip(['id', 'name', 'owner_label', 'set_code'])), $countryData['countries']);
    foreach (['stats', 'users', 'staff', 'source_conflicts'] as $key) $countryData[$key] = [];
    $countryData['manage'] = false;
    $countryData['directory'] = true;
} elseif (!$canManage) {
    $countryData['countries'] = array_values(array_filter($countryData['countries'], static fn (array $row): bool => $row['assignee_user_id'] === $user['id']));
}
require dirname(__DIR__) . '/views/countries.php';

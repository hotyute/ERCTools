<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/HubIcon.php';

require_once __DIR__ . '/ObserverAccess.php';
require_once __DIR__ . '/PermissionRepository.php';

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/** Read-only, permission-scoped text search. No shared index of private content. */
final class HubSearchRepository
{
    private const PAGE_SIZE = 8;
    private readonly DateTimeZone $timezone;

    public function __construct(private readonly PDO $db, string $timezone = 'Europe/London')
    {
        $this->timezone = new DateTimeZone($timezone);
    }

    public function search(mixed $query, array $actor, mixed $group = '', mixed $before = '', bool $schemaOnly = false): array
    {
        if ((int) ($actor['id'] ?? 0) < 1) throw new InvalidArgumentException('Sign in before searching the Hub.');
        if (!is_string($query) || !is_string($group) || !is_string($before) || str_contains($query, "\0")) {
            throw new InvalidArgumentException('Enter a text search.');
        }
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
        if (mb_strlen($query) > 120) throw new InvalidArgumentException('Keep the search within 120 characters.');
        if (mb_strlen($query) < 2) return ['user_id' => (int) $actor['id'], 'query' => $query, 'groups' => []];
        $tokens = preg_split('/\s+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY);
        if (count($tokens) > 12) throw new InvalidArgumentException('Use up to twelve search words.');
        $groups = [];
        foreach ($this->sources($actor) as $key => $source) {
            if ($group !== '' && $group !== $key) continue;
            if (!ObserverAccess::allows($actor, $source['path'], 'GET')) continue;
            if (!PermissionRepository::allowsRankAccess($actor, $source['path'])) continue;
            $parameters = $source['parameters'] ?? [];
            $where = [$source['where'] ?? '1 = 1'];
            foreach ($tokens as $token) {
                $matches = [];
                foreach (array_unique([$source['title'], $source['text'], $this->db->quote($key . ' ' . $source['label']), ...($source['fields'] ?? [])]) as $field) {
                    $matches[] = "LOWER(COALESCE($field, '')) LIKE ? ESCAPE '!'";
                    $parameters[] = '%' . strtr($token, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                }
                $where[] = '(' . implode(' OR ', $matches) . ')';
            }
            if ($before !== '') {
                $pattern = $source['cursor_pattern'] ?? (!empty($source['date_key']) ? '/^\d{4}-\d{2}-\d{2}$/D' : '/^[1-9]\d{0,18}$/D');
                if ($group === '' || !preg_match($pattern, $before)) {
                    throw new InvalidArgumentException('Choose a valid search result page.');
                }
                $where[] = $source['key'] . ' < ?';
                $parameters[] = $before;
            }
            $extras = '';
            foreach ($source['extra'] ?? [] as $name => $expression) $extras .= ", $expression AS $name";
            $statement = $this->db->prepare("SELECT {$source['key']} AS id, {$source['title']} AS title,
                    {$source['text']} AS content, " . ($source['stamp'] ?? 'NULL') . " AS stamp$extras
                FROM {$source['from']} WHERE " . implode(' AND ', array_map(static fn (string $clause): string => "($clause)", $where))
                . " ORDER BY {$source['key']} DESC LIMIT " . ($schemaOnly ? 0 : self::PAGE_SIZE + 1));
            foreach ($parameters as $index => $value) $statement->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            $statement->execute();
            $rows = $statement->fetchAll();
            $more = count($rows) > self::PAGE_SIZE;
            $rows = array_slice($rows, 0, self::PAGE_SIZE);
            if (!$rows) continue;
            $groups[] = ['key' => $key, 'label' => $source['label'], 'more' => $more,
                'before' => (string) $rows[array_key_last($rows)]['id'],
                'items' => array_map(fn (array $row): array => [
                    'key' => $key . ':' . $row['id'], 'title' => mb_strimwidth($this->plain($row['title'] ?: $source['label']), 0, 150, '…'),
                    'excerpt' => $this->excerpt($row['content'], $tokens), 'url' => $this->resultUrl($key, $row, $actor),
                    'icon' => $source['icon'],
                ], $rows)];
        }
        return ['user_id' => (int) $actor['id'], 'query' => $query, 'groups' => $groups];
    }

    /** Exercise the same native SQL during publishing, without reading content. */
    public function validateSchema(): void
    {
        $viewer = ['id' => 2147483647, 'position' => 'ERC'];
        $this->search('schema', $viewer, '', '', true);
        $manager = ['id' => 2147483647, 'position' => 'Administrator'];
        foreach (['can_manage_school_reports', 'can_manage_it_faults', 'can_manage_training', 'can_manage_tests',
            'can_manage_countries', 'can_manage_appraisals', 'can_review_leave', 'can_edit_rota', 'can_manage_development_tracker'] as $power) $manager[$power] = true;
        $this->search('schema', $manager, '', '', true);
    }

    private function sources(array $actor): array
    {
        $id = (int) $actor['id'];
        $observer = ($actor['position'] ?? '') === 'Observer';
        $manager = static fn (string $power): bool => !$observer && !empty($actor[$power]);
        $owner = "COALESCE(NULLIF(u.display_name, ''), u.username, 'Former user')";
        $datedStaff = 'LEFT JOIN rota_staff_assignments a ON a.id = (SELECT current_assignment.id FROM rota_staff_assignments current_assignment
            WHERE current_assignment.staff_id = rs.id AND current_assignment.starts_on <= re.shift_date
              AND (current_assignment.ends_on IS NULL OR current_assignment.ends_on >= re.shift_date)
            ORDER BY current_assignment.starts_on DESC, current_assignment.id DESC LIMIT 1)';
        $sources = [
            'notices' => ['label' => 'Notice Board', 'path' => '/tools/notice-board', 'icon' => HubIcon::moduleName('notice-board'), 'key' => 'n.id',
                'from' => 'hub_notice_posts n', 'title' => 'n.title', 'text' => 'n.body', 'fields' => ['n.category', 'n.priority'],
                'where' => "n.status = 'published'", 'stamp' => 'n.created_at'],
            'notice_replies' => ['label' => 'Notice replies', 'path' => '/tools/notice-board', 'icon' => 'arrow-bend-up-left', 'key' => 'r.id',
                'from' => 'hub_notice_replies r JOIN hub_notice_posts n ON n.id = r.notice_id', 'title' => 'n.title', 'text' => 'r.body',
                'where' => "n.status = 'published' AND n.kind = 'standard'", 'stamp' => 'n.created_at', 'extra' => ['notice_id' => 'n.id']],
            'messages' => ['label' => 'Your private messages', 'path' => '/messages', 'icon' => HubIcon::moduleName('messages'), 'key' => 'm.id',
                'from' => 'hub_private_messages m JOIN hub_message_participants me ON me.conversation_id = m.conversation_id
                    JOIN hub_message_conversations c ON c.id = m.conversation_id
                    LEFT JOIN users u ON u.id = (SELECT MIN(peer.user_id) FROM hub_message_participants peer
                        WHERE peer.conversation_id = m.conversation_id AND peer.user_id <> me.user_id AND peer.left_at IS NULL)
                    LEFT JOIN hub_private_message_images image ON image.message_id = m.id',
                'title' => "COALESCE(c.group_name, $owner)", 'text' => "CONCAT_WS(' ', m.body, image.original_name)",
                'where' => 'me.user_id = ? AND me.left_at IS NULL AND m.deleted_at IS NULL AND m.id > COALESCE(me.cleared_through_message_id, 0)
                    AND m.id > COALESCE(me.deleted_through_message_id, 0)', 'parameters' => [$id], 'stamp' => 'm.created_at',
                'extra' => ['conversation_id' => 'm.conversation_id']],
            'reports' => ['label' => 'Reports', 'path' => '/tools/reports', 'icon' => HubIcon::moduleName('school-reports'), 'key' => 'r.id',
                'from' => 'hub_school_reports r', 'title' => "COALESCE(NULLIF(r.incident_title, ''), r.country)",
                'text' => "CONCAT_WS(' ', r.incident_report, r.schools_json, r.updates_json)",
                'fields' => ['r.country', 'r.category_code', 'r.incident_date', 'r.primary_incident_type', 'r.source_name'],
                'where' => $manager('can_manage_school_reports') ? '1 = 1' : ($observer ? "r.status = 'published'" : "(r.status = 'published' OR (r.status = 'draft' AND r.created_by_user_id = ?))"),
                'parameters' => !$observer && !$manager('can_manage_school_reports') ? [$id] : [], 'stamp' => 'r.incident_date'],
            'calls' => ['label' => 'Call Log', 'path' => '/tools/call-log', 'icon' => HubIcon::moduleName('call-log'), 'key' => 'c.id',
                'from' => 'hub_call_logs c LEFT JOIN users u ON u.id = c.created_by_user_id', 'title' => 'c.subject',
                'text' => "CONCAT_WS(' ', c.message, c.caller_name, c.caller_number, c.organisation, c.outcome)",
                'fields' => ['c.category', 'c.caller_email', $owner, 'c.received_at'], 'where'=>'c.deleted_at IS NULL', 'stamp' => 'c.received_at'],
            'it_faults' => ['label' => 'IT Log', 'path' => '/tools/it-faults', 'icon' => HubIcon::moduleName('it-faults'), 'key' => 'f.id',
                'from' => 'hub_it_faults f', 'title' => 'f.title', 'text' => "CONCAT_WS(' ', f.description, f.resolution_note)",
                'fields' => ['f.category', 'f.component', 'f.asset_name', 'f.location', 'f.source_reporter_name'],
                'where' => 'f.deleted_at IS NULL', 'stamp' => 'f.created_at'],
            'reading' => ['label' => 'Your Reading List', 'path' => '/resources/training', 'icon' => HubIcon::moduleName('training'), 'key' => 'a.id',
                'from' => 'hub_training_assignments a JOIN hub_training_items i ON i.id = a.item_id JOIN hub_training_staff s ON s.id = a.staff_id',
                'title' => 'i.title', 'text' => "CONCAT_WS(' ', i.category, i.edition, i.url)",
                'where' => 'a.user_id = ? AND s.deleted_at IS NULL AND s.archived_at IS NULL AND a.active = 1 AND i.active = 1', 'parameters' => [$id]],
            'tests' => ['label' => 'Your tests', 'path' => '/tests', 'icon' => HubIcon::moduleName('test-centre'), 'key' => 'a.id',
                'from' => 'hub_test_assignments a JOIN hub_tests t ON t.id = a.test_id', 'title' => 't.title',
                'text' => 't.description', 'where' => "a.user_id = ? AND a.status <> 'revoked'", 'parameters' => [$id]],
            'countries' => ['label' => 'Countries', 'path' => '/tools/countries', 'icon' => HubIcon::moduleName('countries'), 'key' => 'c.id',
                'from' => 'hub_countries c LEFT JOIN hub_country_staff s ON s.id = c.staff_id', 'title' => 'c.name',
                'text' => "CONCAT_WS(' ', c.set_code, s.name, (SELECT GROUP_CONCAT(CONCAT_WS(' ', cc.review_note, cc.changes_note), ' ') FROM hub_country_components cc WHERE cc.country_id = c.id))",
                'where' => 'c.active = 1' . ($manager('can_manage_countries') || $observer ? '' : ' AND c.assignee_user_id = ?'),
                'parameters' => $manager('can_manage_countries') || $observer ? [] : [$id]],
            'sentryp_tracker' => ['label' => 'SenTryp Tracker', 'path' => '/tools/sentryp/tracker', 'icon' => HubIcon::moduleName('sentryp-tracker'), 'key' => 's.id',
                'from' => 'hub_sentryp_tracker_entries s', 'title' => "COALESCE(s.school_name, s.group_name)",
                'text' => "CONCAT_WS(' ', s.group_name, s.destination, s.country, s.notes)",
                'where' => 's.deleted_at IS NULL', 'stamp' => 's.start_date'],
            'sentryp_trip_data' => ['label' => 'SenTryp Trip Data', 'path' => '/tools/sentryp/trip-data', 'icon' => HubIcon::moduleName('sentryp-trip-data'), 'key' => 's.id',
                'from' => 'hub_sentryp_trip_data_entries s', 'title' => 's.label',
                'text' => "CONCAT_WS(' ', s.category, s.subcategory, s.country, s.details, s.phone, s.email, s.address, s.notes)",
                'where' => 's.deleted_at IS NULL', 'stamp' => 's.updated_at'],
            'event_calendar' => ['label' => 'Event Calendar', 'path' => '/tools/event-calendar', 'icon' => HubIcon::moduleName('event-calendar'), 'key' => 'e.id',
                'from' => 'hub_event_calendar_events e', 'title' => 'e.title', 'text' => "CONCAT_WS(' ',e.description,e.location)",
                'where' => 'e.deleted_at IS NULL', 'stamp' => 'e.start_date'],
            'templates' => ['label' => 'Templates', 'path' => '/tools/templates', 'icon' => HubIcon::moduleName('wording-templates'), 'key' => 't.id',
                'from' => 'hub_wording_templates t', 'title' => 't.title', 'text' => 't.content', 'fields' => ['t.purpose', 't.category', 't.tags_json'],
                'where' => "t.status = 'active'"],
            'brew_fund' => ['label' => 'Brew Fund ledger', 'path' => '/tools/brew-fund', 'icon' => HubIcon::moduleName('brew-fund'), 'key' => 'b.id',
                'from' => 'hub_brew_fund_entries b', 'title' => 'b.description',
                'text' => "CONCAT_WS(' ', b.notes, b.person_name, b.vendor, b.receipt_reference)", 'fields' => ['b.category', 'b.scenario'], 'stamp' => 'b.occurred_at'],
            'threat_levels' => ['label' => 'Threat Level Log', 'path' => '/logs/threat-levels', 'icon' => HubIcon::moduleName('threat-level-log'), 'key' => 't.id',
                'from' => 'hub_threat_level_checks t', 'title' => "CONCAT_WS(' ', t.check_date, t.shift, t.checker_initials)", 'text' => 't.note',
                'fields' => ['t.national_level', 't.ni_level'], 'stamp' => 't.check_date'],
            'people' => ['label' => 'Team', 'path' => '/team', 'icon' => HubIcon::moduleName('team'), 'key' => 'u.id', 'from' => 'users u',
                'title' => $owner, 'text' => "CONCAT_WS(' ', u.username, u.initials, u.position)", 'where' => 'u.active = 1'],
            'appraisals' => ['label' => 'Appraisals', 'path' => '/resources/appraisals', 'icon' => HubIcon::moduleName('appraisals'), 'key' => 'a.id', 'from' => 'hub_appraisals a',
                'title' => "CONCAT_WS(' ', a.subject_name, a.period_start, a.period_end)", 'text' => "CONCAT_WS(' ', a.summary, a.achievements, a.development_needs)",
                'where' => $manager('can_manage_appraisals') ? '1 = 1' : "a.subject_user_id = ? AND a.status IN ('shared', 'acknowledged', 'finalised')",
                'parameters' => $manager('can_manage_appraisals') ? [] : [$id], 'stamp' => 'a.period_end'],
            'leave' => ['label' => 'Leave requests', 'path' => '/leave', 'icon' => HubIcon::moduleName('leave'), 'key' => 'r.id',
                'from' => 'hub_leave_requests r JOIN users u ON u.id = r.user_id', 'title' => "CONCAT_WS(' ', $owner, r.start_date, r.end_date)",
                'text' => "CONCAT_WS(' ', r.reason, r.supervisor_note)", 'where' => $manager('can_review_leave') ? '1 = 1' : 'r.user_id = ?',
                'parameters' => $manager('can_review_leave') ? [] : [$id], 'stamp' => 'r.start_date', 'extra' => ['user_id' => 'r.user_id', 'leave_year' => 'r.leave_year']],
            'hours' => ['label' => 'Your tracked hours', 'path' => '/leave', 'icon' => HubIcon::moduleName('hours-tracker'), 'key' => 'h.id',
                'from' => 'hub_leave_hours_entries h JOIN users u ON u.id = h.creditor_user_id LEFT JOIN users d ON d.id = h.debtor_user_id',
                'title' => "CONCAT_WS(' · ', $owner, COALESCE(NULLIF(d.display_name, ''), d.username, 'Company'))", 'text' => 'h.note',
                'where' => '(h.creditor_user_id = ? OR h.debtor_user_id = ?)', 'parameters' => [$id, $id], 'stamp' => 'h.occurred_on'],
            'rota_shifts' => ['label' => 'Rota shifts', 'path' => '/rota', 'icon' => HubIcon::moduleName('rota'), 'key' => 're.id',
                'from' => "rota_entries re JOIN rota_staff rs ON rs.id = re.staff_id JOIN rota_shift_types st ON st.id = re.shift_type_id $datedStaff",
                'title' => "CONCAT_WS(' · ', COALESCE(a.display_name, rs.display_name), re.shift_date, re.display_code)", 'text' => 're.note',
                'fields' => ['st.name', 'st.code'], 'where' => 'rs.active = 1', 'stamp' => 're.shift_date', 'extra' => ['staff_id' => 're.staff_id']],
            'rota_days' => ['label' => 'Rota day details', 'path' => '/rota', 'icon' => HubIcon::moduleName('rota'), 'key' => 'n.shift_date', 'date_key' => true,
                'from' => 'rota_day_notes n', 'title' => "CONCAT_WS(' ', 'Day details', n.shift_date)", 'text' => 'n.note', 'stamp' => 'n.shift_date'],
            'rota_notes' => ['label' => 'Rota supplementary notes', 'path' => '/rota', 'icon' => 'note-pencil', 'key' => "CONCAT(n.shift_date, ':', n.row_id)",
                'cursor_pattern' => '/^\d{4}-\d{2}-\d{2}:[1-9]\d{0,18}$/D',
                'from' => 'rota_supplementary_day_notes n JOIN rota_day_note_rows r ON r.id = n.row_id',
                'title' => "CONCAT_WS(' · ', r.display_name, n.shift_date)", 'text' => 'n.note', 'stamp' => 'n.shift_date'],
            'rota_cell_notes' => ['label' => 'Rota text notes', 'path' => '/rota', 'icon' => 'note-pencil', 'key' => 'n.id',
                'from' => 'rota_cell_notes n JOIN rota_staff rs ON rs.id = n.staff_id', 'title' => "CONCAT_WS(' · ', rs.display_name, n.shift_date)",
                'text' => 'n.content', 'where' => 'rs.active = 1', 'stamp' => 'n.shift_date', 'extra' => ['staff_id' => 'n.staff_id']],
        ];
        if (!$observer) {
            $sources['rota_private_notes'] = ['label' => 'Private Rota notes', 'path' => '/rota', 'icon' => 'lock-key', 'key' => 'n.id',
                'from' => 'rota_private_notes n JOIN rota_staff rs ON rs.id = n.staff_id', 'title' => "CONCAT_WS(' · ', 'Private note', n.shift_date)",
                'text' => 'n.content', 'where' => 'rs.active = 1' . ($manager('can_edit_rota') ? '' : ' AND EXISTS (SELECT 1 FROM rota_staff_assignments a
                    WHERE a.staff_id=n.staff_id AND a.user_id=? AND a.is_vacant=0 AND a.starts_on<=n.shift_date AND (a.ends_on IS NULL OR a.ends_on>=n.shift_date)
                    AND a.id=(SELECT current_assignment.id FROM rota_staff_assignments current_assignment WHERE current_assignment.staff_id=n.staff_id
                        AND current_assignment.starts_on<=n.shift_date AND (current_assignment.ends_on IS NULL OR current_assignment.ends_on>=n.shift_date)
                        ORDER BY current_assignment.starts_on DESC,current_assignment.id DESC LIMIT 1))'),
                'parameters' => $manager('can_edit_rota') ? [] : [$id], 'stamp' => 'n.shift_date', 'extra' => ['staff_id' => 'n.staff_id']];
        }
        if ($manager('can_manage_training')) $sources['reading_catalogue'] = ['label' => 'Reading List catalogue', 'path' => '/admin/training',
            'icon' => HubIcon::moduleName('training'), 'key' => 'i.id', 'from' => 'hub_training_items i', 'title' => 'i.title', 'text' => "CONCAT_WS(' ', i.category, i.edition, i.url)"];
        if ($manager('can_manage_tests')) {
            $sources['test_library'] = ['label' => 'Test library', 'path' => '/admin', 'icon' => HubIcon::moduleName('test-centre'), 'key' => 't.id',
                'from' => 'hub_tests t', 'title' => 't.title', 'text' => "CONCAT_WS(' ', t.description, t.instructions)"];
            $sources['questions'] = ['label' => 'Question bank', 'path' => '/admin', 'icon' => HubIcon::moduleName('admin-questions'), 'key' => 'q.id',
                'from' => 'hub_question_bank q', 'title' => 'q.question_text', 'text' => "CONCAT_WS(' ', q.category, q.tags)"];
        }
        if (($actor['position'] ?? '') === 'Administrator') {
            $sources['reminders'] = ['label' => 'Reminders', 'path' => '/admin/reminders', 'icon' => HubIcon::moduleName('admin-reminders'), 'key' => 'r.id',
                'from' => 'hub_custom_notification_schedules r', 'title' => 'r.title', 'text' => "CONCAT_WS(' ', r.message, r.source_label)"];
            $sources['hours_audit'] = ['label' => 'Hours Tracker audit', 'path' => '/leave', 'icon' => HubIcon::moduleName('hours-tracker'), 'key' => 'a.id',
                'from' => 'rota_audit_log a', 'title' => "CONCAT_WS(' ', a.actor_username, a.shift_date)", 'text' => 'a.summary',
                'where' => "a.action IN ('rota_hours_credited','rota_hours_deducted','rota_hours_cancelled')", 'stamp' => 'a.shift_date'];
        }
        if (!empty($actor['can_view_development_tracker']) || !empty($actor['can_submit_development_requests']) || !empty($actor['can_manage_development_tracker'])
            || ($observer && in_array('development_tracker', $actor['observer_modules'] ?? [], true))) {
            $sources['development_tracker'] = ['label' => 'Development Tracker', 'path' => '/tools/development-tracker', 'icon' => HubIcon::moduleName('development-tracker'), 'key' => 'd.id',
                'from' => 'hub_development_entries d', 'title' => 'd.title', 'text' => "CONCAT_WS(' ',d.description,d.expected_result,d.affected_area)",
                'fields' => ['d.product','d.kind','d.status'], 'where' => 'd.archived_at IS NULL', 'stamp' => 'd.created_at'];
        }
        return $sources;
    }

    private function resultUrl(string $source, array $row, array $actor): string
    {
        $id = (int) $row['id'];
        $month = $row['stamp'] ? (new DateTimeImmutable((string) $row['stamp'], new DateTimeZone('UTC')))->setTimezone($this->timezone)->format('Y-m') : '';
        $date = substr((string) ($row['stamp'] ?? ''), 0, 10);
        $find = '_find=' . rawurlencode($source . ':' . $row['id']);
        return match ($source) {
            'notices', 'notice_replies' => '/tools/notice-board?month=' . $month . '&period=all&' . $find . '#notice-' . ($row['notice_id'] ?? $id),
            'messages' => '/messages?conversation=' . $row['conversation_id'] . '&' . $find,
            'reports' => '/tools/reports/' . $id,
            'calls' => '/tools/call-log?month=' . $month . '#call-' . $id,
            'it_faults' => '/tools/it-faults?month=' . $month . '#fault-' . $id,
            'appraisals' => '/resources/appraisals?year=' . substr($date, 0, 4) . '#appraisal-' . $id,
            'leave' => ((int) $row['user_id'] === (int) $actor['id'] ? '/leave?year=' : '/admin?tab=leave&year=') . $row['leave_year'] . '&' . $find,
            'hours', 'hours_audit' => '/leave?hours=1&' . $find,
            'rota_shifts', 'rota_days', 'rota_notes', 'rota_cell_notes', 'rota_private_notes' => '/rota?month=' . $month . '&focus_date=' . $date
                . (isset($row['staff_id']) ? '&focus_staff=' . $row['staff_id'] : '') . ($source === 'rota_private_notes' ? '&private_note=' . $id : '') . '&' . $find,
            'brew_fund' => '/tools/brew-fund?activity=' . $month . '&' . $find,
            'threat_levels' => '/logs/threat-levels?month=' . $month . '&' . $find,
            'reading_catalogue' => '/admin/training?' . $find,
            'test_library' => '/admin?tab=tests&' . $find,
            'questions' => '/admin?tab=questions&' . $find,
            'reminders' => '/admin/reminders?' . $find,
            'countries' => '/tools/countries?' . (!empty($actor['can_manage_countries']) && ($actor['position'] ?? '') !== 'Observer' ? 'manage=1&' : '') . $find,
            'reading' => '/resources/training?' . $find,
            'tests' => '/tests?' . $find,
            'sentryp_tracker' => '/tools/sentryp/tracker?month=all&' . $find,
            'sentryp_trip_data' => '/tools/sentryp/trip-data?entry=' . $id . '&' . $find,
            'event_calendar' => '/tools/event-calendar?date=' . substr((string) $row['stamp'],0,10) . '&event=' . $id . '&' . $find,
            'development_tracker' => '/tools/development-tracker?entry=' . $id . '&' . $find,
            'templates' => '/tools/templates?' . $find,
            'people' => '/team?' . $find,
        };
    }

    private function plain(mixed $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }

    private function excerpt(mixed $text, array $tokens): string
    {
        $text = $this->plain($text);
        $offset = 0;
        foreach ($tokens as $token) {
            $found = mb_stripos($text, $token);
            if ($found !== false) { $offset = max(0, $found - 45); break; }
        }
        return ($offset ? '…' : '') . mb_substr($text, $offset, 190) . (mb_strlen($text) > $offset + 190 ? '…' : '');
    }
}

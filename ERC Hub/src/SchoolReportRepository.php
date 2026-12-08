<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/** Structured incident reports and live UK school monthly summaries. */
final class SchoolReportRepository
{
    private const AI_SOURCE = '(?:(?:www\.)?(?:chatgpt(?:\.com)?|(?:chat\.)?openai(?:\.com)?'
        . '|claude(?:\.ai)?|anthropic(?:\.com)?|perplexity(?:[\h_-]+ai|\.ai)?'
        . '|(?:google[\h_-]+)?gemini(?:\.google\.com)?|(?:microsoft[\h_-]+)?copilot(?:\.microsoft\.com)?'
        . '|grok(?:\.com)?|x\.ai|(?:chat\.)?deepseek(?:\.com)?|meta[\h.-]+ai'
        . '|(?:chat\.)?mistral(?:\.ai)?|le\h+chat|poe(?:\.com)?|you\.com'
        . '|qwen(?:\.ai|\.com)?|kimi(?:\.com)?|genspark(?:\.ai)?|phind(?:\.com)?|ai[\h_-]+assistant))';

    public const LOCKDOWN_TYPES = [
        'partial' => 'Partial lockdown',
        'precautionary' => 'Precautionary lockdown',
        'lockdown' => 'Lockdown',
        'evacuation' => 'Evacuation',
    ];

    public const INCIDENT_TYPES = [
        'shooting' => 'Shooting',
        'bombing' => 'Bombing',
        'stabbing' => 'Stabbing',
        'fighting' => 'Fighting',
        'siege' => 'Siege',
        'vehicle_weapon' => 'Vehicle used as a weapon',
        'malicious_email' => 'Malicious email',
        'misc' => 'Miscellaneous',
    ];

    public const SCHOOL_PHASES = [
        'primary' => 'Primary (5-11)',
        'secondary' => 'Secondary (11-16)',
        'further' => 'Further education (16-18)',
        'higher' => 'Higher education (18+)',
    ];

    public static function printSourceLabel(array $report): string
    {
        $name = trim((string) ($report['source_name'] ?? ''));
        if ($name !== '' && !preg_match('#^(?:https?://|www\.)\S+$#iD', $name)) return $name;
        return $name !== '' || !empty($report['source_url']) ? 'External source' : 'Not recorded';
    }

    /** Remove AI referrals without changing the publisher URL or other parameters. */
    public static function cleanSourceLink(string $url): string
    {
        [$destination, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$path, $query] = array_pad(explode('?', $destination, 2), 2, null);
        if ($query === null) return $url;
        // Filter raw pairs so repeated parameters, their order and their encoding are preserved.
        $pairs = explode('&', $query);
        $kept = array_filter($pairs, static function (string $pair): bool {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            return strcasecmp(urldecode($key), 'utm_source') !== 0 || !self::isAiSource(urldecode($value));
        });
        if ($kept === $pairs) return $url;
        $query = implode('&', $kept);
        return $path . ($query !== '' ? '?' . $query : '') . ($fragment !== null ? '#' . $fragment : '');
    }

    private static function isAiSource(string $value): bool
    {
        return preg_match('~^' . self::AI_SOURCE . '$~iuD', rtrim(trim($value), '.')) === 1;
    }

    public static function narrativeParagraphs(string $text): array
    {
        return preg_split('/\R(?:[ \t]*\R)+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private readonly DateTimeZone $timezone;

    public function __construct(private readonly PDO $db, string $timezone = 'Europe/London')
    {
        $this->timezone = new DateTimeZone($timezone);
    }

    public function categories(): array
    {
        $rows = $this->db->query('SELECT code, name, region, school_related FROM hub_report_categories ORDER BY sort_order, code')->fetchAll();
        return array_map(static fn (array $row): array => [
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'region' => (string) $row['region'],
            'school_related' => (bool) $row['school_related'],
        ], $rows);
    }

    public function saveCategories(array $entries, array $actor): array
    {
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new InvalidArgumentException('Only administrators can manage report categories.');
        }
        if (!array_is_list($entries) || count($entries) < 3 || count($entries) > 30) {
            throw new InvalidArgumentException('Keep between 3 and 30 report categories.');
        }
        $existing = array_column($this->categories(), null, 'code');
        $seenCodes = [];
        $seenNames = [];
        $clean = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) throw new InvalidArgumentException('A report category is invalid.');
            $code = trim((string) ($entry['code'] ?? ''));
            $name = $this->plain($entry['name'] ?? '', 80);
            $region = (string) ($entry['region'] ?? 'general');
            if ($name === '') throw new InvalidArgumentException('Every report category needs a name.');
            if (!in_array($region, ['uk', 'non_uk', 'general'], true)) throw new InvalidArgumentException('Choose a valid category area.');
            if ($code !== '' && !isset($existing[$code])) throw new InvalidArgumentException('An unknown report category was submitted.');
            if (isset($existing[$code]) && in_array($code, ['uk', 'non_uk', 'general'], true)) $region = $existing[$code]['region'];
            if ($code === '') $code = 'custom_' . bin2hex(random_bytes(8));
            $key = mb_strtolower($name);
            if (isset($seenCodes[$code]) || isset($seenNames[$key])) throw new InvalidArgumentException('Report category names must be unique.');
            $seenCodes[$code] = true;
            $seenNames[$key] = true;
            $schoolRelated = filter_var($entry['school_related'] ?? false, FILTER_VALIDATE_BOOL);
            $clean[] = compact('code', 'name', 'region', 'schoolRelated');
        }
        if (!isset($seenCodes['uk'], $seenCodes['non_uk'], $seenCodes['general'])) {
            throw new InvalidArgumentException('UK, Non-UK and General incidents must remain available.');
        }
        $this->db->beginTransaction();
        try {
            $insert = $this->db->prepare('INSERT INTO hub_report_categories (code, name, region, school_related, sort_order) VALUES (?, ?, ?, ?, ?)');
            $update = $this->db->prepare('UPDATE hub_report_categories SET name = ?, region = ?, school_related = ?, sort_order = ? WHERE code = ?');
            foreach ($clean as $order => $category) {
                if (isset($existing[$category['code']])) {
                    if ($existing[$category['code']]['school_related'] !== $category['schoolRelated']
                        || $existing[$category['code']]['region'] !== $category['region']) {
                        $used = $this->db->prepare('SELECT COUNT(*) FROM hub_school_reports WHERE category_code = ?');
                        $used->execute([$category['code']]);
                        if ((int) $used->fetchColumn() > 0) {
                            throw new InvalidArgumentException('Move reports out of a category before changing its school-specific setting.');
                        }
                    }
                    $update->execute([$category['name'], $category['region'], $category['schoolRelated'] ? 1 : 0, $order, $category['code']]);
                } else {
                    $insert->execute([$category['code'], $category['name'], $category['region'], $category['schoolRelated'] ? 1 : 0, $order]);
                }
            }
            foreach ($existing as $code => $_category) {
                if (isset($seenCodes[$code])) continue;
                $used = $this->db->prepare('SELECT COUNT(*) FROM hub_school_reports WHERE category_code = ?');
                $used->execute([$code]);
                if ((int) $used->fetchColumn() > 0) {
                    throw new InvalidArgumentException('Move reports out of a category before deleting it.');
                }
                $delete = $this->db->prepare('DELETE FROM hub_report_categories WHERE code = ?');
                $delete->execute([$code]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return $this->categories();
    }

    public function overview(array $actor, string $month = '', string $region = 'all', string $view = 'active', string $category = 'all', string $search = ''): array
    {
        [$month, $start, $end] = $this->monthWindow($month);
        if (!in_array($region, ['all', 'uk', 'non_uk', 'general'], true)) $region = 'all';
        $categories = $this->categories();
        if ($category !== 'all' && !in_array($category, array_column($categories, 'code'), true)) $category = 'all';
        $canCreate = (int) ($actor['id'] ?? 0) > 0 && ObserverAccess::canWriteModule($actor, 'school_reports');
        $canManage = $canCreate && !empty($actor['can_manage_school_reports']);
        if (!$canManage || !in_array($view, ['active', 'archived'], true)) $view = 'active';
        $statusFilter = $canManage
            ? ($view === 'archived' ? "= 'archived'" : "<> 'archived'")
            : ($canCreate ? "= 'published' OR (r.status = 'draft' AND r.created_by_user_id = ?)" : "= 'published'");
        $sql = "SELECT r.*, c.name AS category_name, c.school_related,
                       CASE WHEN r.legacy_source_key IS NOT NULL AND r.updated_by_user_id IS NULL THEN 'Archive import'
                            ELSE COALESCE(NULLIF(u.display_name, ''), u.username, 'Former user') END AS editor_name
                FROM hub_school_reports r
                LEFT JOIN hub_report_categories c ON c.code = r.category_code
                LEFT JOIN users u ON u.id = r.updated_by_user_id
                WHERE r.incident_date >= ? AND r.incident_date < ?
                  AND (r.status " . $statusFilter . ')';
        $params = [$start, $end];
        if ($canCreate && !$canManage) $params[] = (int) $actor['id'];
        if ($region !== 'all') {
            $sql .= ' AND r.region = ?';
            $params[] = $region;
        }
        if ($category !== 'all') {
            $sql .= ' AND r.category_code = ?';
            $params[] = $category;
        }
        $sql .= ' ORDER BY r.incident_date DESC, r.id DESC';
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        $reports = array_map([$this, 'normaliseRow'], $statement->fetchAll());
        $term = mb_strtolower(trim($search));
        if ($term !== '') {
            $reports = array_values(array_filter($reports, static fn (array $report): bool =>
                str_contains(self::registerSearchText($report), $term)
            ));
        }
        $stats = ['total' => count($reports), 'uk' => 0, 'non_uk' => 0, 'general' => 0, 'schools' => 0, 'drafts' => 0];
        foreach ($reports as $report) {
            $stats[$report['region']]++;
            if ($report['school_related']) $stats['schools'] += count($report['schools']);
            if ($report['status'] === 'draft') $stats['drafts']++;
        }
        foreach ($reports as &$report) {
            $report['can_edit'] = $this->canEdit($report, $actor);
        }
        unset($report);
        return compact('month', 'region', 'view', 'category', 'categories', 'reports', 'stats') + [
            'can_manage' => $canManage,
            'can_create' => $canCreate,
            'lockdown_types' => self::LOCKDOWN_TYPES,
            'incident_types' => self::INCIDENT_TYPES,
            'school_phases' => self::SCHOOL_PHASES,
        ];
    }

    public static function registerSearchText(array $report): string
    {
        return mb_strtolower(implode(' ', [
            $report['incident_title'], $report['source_name'], $report['country'], $report['category_name'],
            implode(' ', array_column($report['schools'], 'name')),
            implode(' ', array_column($report['schools'], 'address')),
        ]));
    }

    public function detail(int $id, array $actor): array
    {
        $statement = $this->db->prepare(
            "SELECT r.*, rc.name AS category_name, rc.school_related,
                    CASE WHEN r.legacy_source_key IS NOT NULL THEN 'Archive import'
                         ELSE COALESCE(NULLIF(c.display_name, ''), c.username, 'Former user') END AS creator_name,
                    CASE WHEN r.legacy_source_key IS NOT NULL AND r.updated_by_user_id IS NULL THEN 'Archive import'
                         ELSE COALESCE(NULLIF(u.display_name, ''), u.username, 'Former user') END AS editor_name
             FROM hub_school_reports r
             LEFT JOIN hub_report_categories rc ON rc.code = r.category_code
             LEFT JOIN users c ON c.id = r.created_by_user_id
             LEFT JOIN users u ON u.id = r.updated_by_user_id
             WHERE r.id = ?"
        );
        $statement->execute([$id]);
        $row = $statement->fetch();
        if (!$row || (($row['status'] ?? '') !== 'published' && !$this->canEdit($row, $actor))) {
            throw new InvalidArgumentException('This report is not available.');
        }
        $report = $this->normaliseRow($row);
        $report['can_edit'] = $this->canEdit($row, $actor);
        if (($actor['position'] ?? '') !== 'Observer' && !empty($actor['can_manage_school_reports'])) {
            $history = $this->db->prepare(
                "SELECT v.version_no, v.created_at,
                        COALESCE(NULLIF(u.display_name, ''), u.username, 'Archive import') AS editor_name
                 FROM hub_school_report_versions v
                 LEFT JOIN users u ON u.id = v.editor_user_id
                 WHERE v.report_id = ? ORDER BY v.version_no DESC LIMIT 30"
            );
            $history->execute([$id]);
            $report['history'] = array_map(static fn (array $entry): array => [
                'version' => (int) $entry['version_no'],
                'edited_at' => (string) $entry['created_at'],
                'editor_name' => (string) $entry['editor_name'],
            ], $history->fetchAll());
        }
        return $report;
    }

    public function save(?int $id, array $payload, array $actor): array
    {
        if ((int) ($actor['id'] ?? 0) <= 0 || !ObserverAccess::canWriteModule($actor, 'school_reports')) {
            throw new InvalidArgumentException('You do not have permission to create reports.');
        }
        $data = $this->validate($payload);
        $canManage = !empty($actor['can_manage_school_reports']);
        if (!$canManage && $data['status'] === 'archived') {
            throw new InvalidArgumentException('You do not have permission to archive reports.');
        }
        $this->db->beginTransaction();
        try {
            if ($id !== null) {
                $current = $this->db->prepare('SELECT version_no, status, created_by_user_id FROM hub_school_reports WHERE id = ? FOR UPDATE');
                $current->execute([$id]);
                $existing = $current->fetch();
                if (!$existing) throw new InvalidArgumentException('This report could not be found.');
                if (!$this->canEdit($existing, $actor)) {
                    throw new InvalidArgumentException('You do not have permission to edit this report.');
                }
                $version = (int) $existing['version_no'];
                $expectedVersion = filter_var($payload['version'] ?? null, FILTER_VALIDATE_INT);
                if ($expectedVersion === false || $expectedVersion !== $version) {
                    throw new InvalidArgumentException('This report changed since you opened it. Reload before saving to avoid overwriting someone else.');
                }
                if (!$canManage && $existing['status'] === 'published' && $data['status'] !== 'published') {
                    throw new InvalidArgumentException('Save changes to this report as published.');
                }
                $version = (int) $version + 1;
                $data['version_no'] = $version;
                $data['updated_by_user_id'] = (int) $actor['id'];
                $updates = implode(', ', array_map(static fn (string $key): string => $key . ' = ?', array_keys($data)));
                $statement = $this->db->prepare('UPDATE hub_school_reports SET ' . $updates . ' WHERE id = ?');
                $statement->execute([...array_values($data), $id]);
            } else {
                $data['version_no'] = 1;
                $data['created_by_user_id'] = (int) $actor['id'];
                $data['updated_by_user_id'] = (int) $actor['id'];
                $columns = array_keys($data);
                $statement = $this->db->prepare('INSERT INTO hub_school_reports (' . implode(', ', $columns)
                    . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
                $statement->execute(array_values($data));
                $id = (int) $this->db->lastInsertId();
                $version = 1;
            }
            $snapshot = $this->db->prepare('SELECT * FROM hub_school_reports WHERE id = ?');
            $snapshot->execute([$id]);
            $row = $snapshot->fetch();
            if (!$row) throw new RuntimeException('The saved report could not be read.');
            $versionStatement = $this->db->prepare(
                'INSERT INTO hub_school_report_versions (report_id, version_no, snapshot_json, editor_user_id) VALUES (?, ?, ?, ?)'
            );
            $versionStatement->execute([
                $id, $version,
                json_encode($this->normaliseRow($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                (int) $actor['id'],
            ]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return $this->detail((int) $id, $actor);
    }

    public function monthlyUkSummary(string $month): array
    {
        [$month, $start, $end] = $this->monthWindow($month);
        $statement = $this->db->prepare(
            "SELECT r.*, c.name AS category_name, c.school_related,
                    CASE WHEN r.legacy_source_key IS NOT NULL AND r.updated_by_user_id IS NULL THEN 'Archive import'
                         ELSE COALESCE(NULLIF(u.display_name, ''), u.username, 'Former user') END AS editor_name
             FROM hub_school_reports r
             LEFT JOIN hub_report_categories c ON c.code = r.category_code
             LEFT JOIN users u ON u.id = r.updated_by_user_id
             WHERE r.region = 'uk' AND r.status = 'published'
               AND c.school_related = 1
               AND r.incident_date >= ? AND r.incident_date < ?
             ORDER BY r.incident_date, r.id"
        );
        $statement->execute([$start, $end]);
        $reports = array_map([$this, 'normaliseRow'], $statement->fetchAll());
        $stats = [
            'reports' => count($reports), 'schools' => 0, 'injured' => 0, 'dead' => 0,
            'lockdowns' => array_fill_keys(array_keys(self::LOCKDOWN_TYPES), 0),
            'incidents' => array_fill_keys(array_keys(self::INCIDENT_TYPES), 0),
            'primary_incidents' => array_fill_keys(array_keys(self::INCIDENT_TYPES), 0) + ['unclassified' => 0],
            'school_phases' => array_fill_keys(array_keys(self::SCHOOL_PHASES), 0) + ['unclassified' => 0],
            'dates' => [],
        ];
        $schoolList = [];
        foreach ($reports as $report) {
            $stats['schools'] += count($report['schools']);
            $stats['injured'] += $report['casualties_injured'];
            $stats['dead'] += $report['casualties_dead'];
            if (isset($stats['lockdowns'][$report['lockdown_type']])) $stats['lockdowns'][$report['lockdown_type']]++;
            foreach ($report['incident_types'] as $type) $stats['incidents'][$type]++;
            $primaryType = $report['primary_incident_type'];
            if ($primaryType === '' && count($report['incident_types']) === 1) $primaryType = $report['incident_types'][0];
            $stats['primary_incidents'][isset(self::INCIDENT_TYPES[$primaryType]) ? $primaryType : 'unclassified']++;
            $stats['school_phases'][isset(self::SCHOOL_PHASES[$report['school_phase']]) ? $report['school_phase'] : 'unclassified']++;
            foreach ($report['schools'] as $school) {
                $schoolList[] = [
                    'report_id' => $report['id'],
                    'incident_date' => $report['incident_date'],
                    'name' => $school['name'],
                    'address' => $school['address'],
                ];
            }
            $stats['dates'][$report['incident_date']] = ($stats['dates'][$report['incident_date']] ?? 0) + 1;
        }
        $label = DateTimeImmutable::createFromFormat('!Y-m', $month, $this->timezone)->format('F Y');
        return compact('month', 'label', 'reports', 'stats', 'schoolList');
    }

    private function validate(array $payload): array
    {
        $categoryCode = (string) ($payload['category_code'] ?? 'uk');
        $category = null;
        foreach ($this->categories() as $candidate) {
            if ($candidate['code'] === $categoryCode) $category = $candidate;
        }
        if ($category === null) throw new InvalidArgumentException('Choose a valid report category.');
        $isSchool = $category['school_related'];
        $region = $category['region'];
        $date = trim((string) ($payload['incident_date'] ?? ''));
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->timezone);
        if (!$parsed || $parsed->format('Y-m-d') !== $date || $date < '2000-01-01'
            || $parsed > (new DateTimeImmutable('today', $this->timezone))) {
            throw new InvalidArgumentException('Choose a valid incident date, not later than today.');
        }
        $status = (string) ($payload['status'] ?? 'draft');
        if (!in_array($status, ['draft', 'published', 'archived'], true)) {
            throw new InvalidArgumentException('Choose Draft, Published or Archived.');
        }
        $country = $region === 'uk' ? 'United Kingdom' : $this->plain($payload['country'] ?? '', 100);
        if ($region === 'non_uk' && $country === '') throw new InvalidArgumentException('Enter the country for a Non-UK report.');
        $lockdown = (string) ($payload['lockdown_type'] ?? '');
        if ($lockdown !== '' && !isset(self::LOCKDOWN_TYPES[$lockdown])) {
            throw new InvalidArgumentException('Choose a valid lockdown classification.');
        }
        $incidentTypes = $payload['incident_types'] ?? [];
        if (!is_array($incidentTypes) || !array_is_list($incidentTypes)) {
            throw new InvalidArgumentException('Choose the incident classifications.');
        }
        $incidentTypes = array_values(array_unique($incidentTypes));
        foreach ($incidentTypes as $type) {
            if (!is_string($type) || !isset(self::INCIDENT_TYPES[$type])) {
                throw new InvalidArgumentException('An incident classification is invalid.');
            }
        }
        $primaryIncidentType = (string) ($payload['primary_incident_type'] ?? '');
        if ($primaryIncidentType !== '' && !in_array($primaryIncidentType, $incidentTypes, true)) {
            throw new InvalidArgumentException('The primary chart category must be one of the selected incident classifications.');
        }
        $schoolPhase = (string) ($payload['school_phase'] ?? '');
        if ($schoolPhase !== '' && !isset(self::SCHOOL_PHASES[$schoolPhase])) {
            throw new InvalidArgumentException('Choose a valid school phase.');
        }
        $rawSchools = $payload['schools'] ?? [];
        if (!is_array($rawSchools) || !array_is_list($rawSchools) || count($rawSchools) > 100) {
            throw new InvalidArgumentException('Add no more than 100 addresses.');
        }
        $schools = [];
        foreach ($rawSchools as $school) {
            if (!is_array($school)) throw new InvalidArgumentException('A school address is invalid.');
            $name = $this->plain($school['name'] ?? '', 255);
            $address = $this->plain($school['address'] ?? '', 1500);
            if ($name === '' && $address === '') continue;
            if ($status === 'published' && ($address === '' || ($isSchool && $name === ''))) {
                throw new InvalidArgumentException($isSchool
                    ? 'Each published school needs a name and address.'
                    : 'Each published location needs an address.');
            }
            $schools[] = ['name' => $name, 'address' => $address];
        }
        $rawUpdates = $payload['updates'] ?? [];
        if (!is_array($rawUpdates) || !array_is_list($rawUpdates) || count($rawUpdates) > 100) {
            throw new InvalidArgumentException('Add no more than 100 incident updates.');
        }
        $updates = [];
        foreach ($rawUpdates as $update) {
            if (!is_array($update)) throw new InvalidArgumentException('An incident update is invalid.');
            $body = $this->plain($update['body'] ?? '', 5000);
            $when = $this->plain($update['when'] ?? '', 120);
            if ($body === '' && $when === '') continue;
            if ($body === '') throw new InvalidArgumentException('An incident update needs text.');
            $updates[] = ['when' => $when, 'body' => $body];
        }
        $sourceUrl = $this->plain($payload['source_url'] ?? '', 1000);
        if ($sourceUrl !== '' && (!filter_var($sourceUrl, FILTER_VALIDATE_URL)
            || !in_array(strtolower((string) parse_url($sourceUrl, PHP_URL_SCHEME)), ['http', 'https'], true))) {
            throw new InvalidArgumentException('Enter an http or https source link.');
        }
        $data = [
            'category_code' => $categoryCode,
            'region' => $region,
            'country' => $country,
            'incident_date' => $date,
            'source_name' => $this->plain($payload['source_name'] ?? '', 255),
            'source_url' => self::cleanSourceLink($sourceUrl),
            'incident_title' => $this->plain($payload['incident_title'] ?? '', 255),
            'local_time' => $this->plain($payload['local_time'] ?? '', 80),
            'uk_time' => $this->plain($payload['uk_time'] ?? '', 80),
            'source_date_time' => $this->plain($payload['source_date_time'] ?? '', 120),
            'lockdown_type' => $lockdown,
            'primary_incident_type' => $primaryIncidentType,
            'school_phase' => $isSchool ? $schoolPhase : '',
            'incident_types_json' => json_encode($incidentTypes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'schools_json' => json_encode($schools, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'casualties_amount' => $this->number($payload['casualties_amount'] ?? 0),
            'casualties_injured' => $this->number($payload['casualties_injured'] ?? 0),
            'casualties_dead' => $this->number($payload['casualties_dead'] ?? 0),
            'police_reported' => $this->plain($payload['police_reported'] ?? '', 120),
            'police_arrived' => $this->plain($payload['police_arrived'] ?? '', 120),
            'incident_report' => $this->plain($payload['incident_report'] ?? '', 30000),
            'updates_json' => json_encode($updates, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'status' => $status,
        ];
        if ($status === 'published' && ($data['source_name'] === '' || $data['incident_title'] === ''
            || ($isSchool && $data['lockdown_type'] === '') || $schools === [] || $data['incident_report'] === '')) {
            throw new InvalidArgumentException($isSchool
                ? 'To publish, add a source, incident, lockdown type, school address and incident report.'
                : 'To publish, add a source, incident, location address and incident report.');
        }
        return $data;
    }

    private function normaliseRow(array $row): array
    {
        $row['source_url'] = self::cleanSourceLink((string) $row['source_url']);
        $row['id'] = (int) $row['id'];
        $row['version'] = (int) $row['version_no'];
        $row['casualties_amount'] = (int) $row['casualties_amount'];
        $row['casualties_injured'] = (int) $row['casualties_injured'];
        $row['casualties_dead'] = (int) $row['casualties_dead'];
        $row['schools'] = json_decode((string) $row['schools_json'], true) ?: [];
        $row['updates'] = json_decode((string) $row['updates_json'], true) ?: [];
        $row['incident_types'] = json_decode((string) $row['incident_types_json'], true) ?: [];
        $row['category_code'] = (string) ($row['category_code'] ?? 'uk');
        $row['category_name'] = (string) ($row['category_name'] ?? match ($row['category_code']) {
            'uk' => 'UK Schools', 'non_uk' => 'Non-UK Schools', 'general' => 'General incidents', default => $row['category_code'],
        });
        $row['school_related'] = isset($row['school_related']) ? (bool) $row['school_related'] : in_array($row['category_code'], ['uk', 'non_uk'], true);
        unset($row['schools_json'], $row['updates_json'], $row['incident_types_json'], $row['version_no']);
        return $row;
    }

    private function canEdit(array $report, array $actor): bool
    {
        if ((int) ($actor['id'] ?? 0) <= 0 || !ObserverAccess::canWriteModule($actor, 'school_reports')) return false;
        if (!empty($actor['can_manage_school_reports'])) return true;
        return in_array($report['status'] ?? '', ['draft', 'published'], true)
            && (int) ($report['created_by_user_id'] ?? 0) === (int) ($actor['id'] ?? 0);
    }

    private function monthWindow(string $month): array
    {
        $month = trim($month);
        $date = DateTimeImmutable::createFromFormat('!Y-m', $month, $this->timezone);
        if (!$date || $date->format('Y-m') !== $month) {
            $date = new DateTimeImmutable('first day of this month', $this->timezone);
            $month = $date->format('Y-m');
        }
        return [$month, $date->format('Y-m-d'), $date->modify('+1 month')->format('Y-m-d')];
    }

    private function plain(mixed $value, int $maximum): string
    {
        if (!is_scalar($value)) throw new InvalidArgumentException('A report field is invalid.');
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $value));
        if (mb_strlen($text) > $maximum) throw new InvalidArgumentException('A report field is too long.');
        return $text;
    }

    private function number(mixed $value): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT);
        if ($number === false || $number < 0 || $number > 100000) {
            throw new InvalidArgumentException('Casualty figures must be whole numbers from 0 to 100,000.');
        }
        return $number;
    }
}

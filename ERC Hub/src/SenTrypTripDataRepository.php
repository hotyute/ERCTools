<?php
declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class SenTrypTripDataRepository
{
    public const CATEGORIES = ['hotels' => 'Hotels', 'agents' => 'Agents', 'travel' => 'Travel', 'coaches' => 'Coaches', 'experts' => 'Experts', 'venues' => 'Venues'];
    public const FIELDS = ['category' => 'Section', 'subcategory' => 'Type', 'country' => 'Country', 'label' => 'Name / Label',
        'details' => 'Details', 'phone' => 'Phone', 'email' => 'Email', 'website' => 'Website', 'address' => 'Address', 'notes' => 'Notes'];
    public const IMPORT_KEY = 'sentryp_trip_data_lmt_20261106_v1';
    public const SOURCE_HASH = 'd956dbcd631a19a00540e968cf6d30bcce3381b6d61699fcf2b31af3fd195792';
    private bool $seeded = false;

    public function __construct(private readonly PDO $db, private readonly string $importPath) {}

    public static function canManage(array $actor): bool
    {
        return ($actor['position'] ?? '') !== 'Observer' && !empty($actor['can_manage_sentryp_trip_data'])
            && ObserverAccess::canWriteModule($actor, 'sentryp_trip_data');
    }

    public static function canWrite(array $actor): bool
    {
        return ObserverAccess::canWriteModule($actor, 'sentryp_trip_data')
            && (self::canManage($actor) || !empty($actor['can_write_sentryp_trip_data']) || ($actor['position'] ?? '') === 'Observer');
    }

    public function overview(array $actor, bool $deleted = false): array
    {
        $this->assertView($actor);
        if ($deleted && !self::canManage($actor)) throw new InvalidArgumentException('Trip Data management power is required to view deleted entries.');
        $this->seed();
        $rows = $this->db->query('SELECT id, category, subcategory, country, label, details, phone, email, website, address, notes,
            version, source_sheet, source_cell, source_group, import_warnings_json, created_at, updated_at, deleted_at
            FROM hub_sentryp_trip_data_entries WHERE deleted_at IS ' . ($deleted ? 'NOT ' : '') . 'NULL ORDER BY country, label, id')->fetchAll();
        $entries = array_map([$this, 'normalise'], $rows);
        $counts = array_fill_keys(array_keys(self::CATEGORIES), 0);
        foreach ($entries as $entry) $counts[$entry['category']]++;
        $countries = array_values(array_unique(array_filter(array_column($entries, 'country'))));
        natcasesort($countries);
        return ['entries' => $entries, 'categories' => self::CATEGORIES, 'counts' => $counts, 'countries' => array_values($countries),
            'total' => count($entries), 'deleted' => $deleted, 'can_write' => self::canWrite($actor), 'can_manage' => self::canManage($actor)];
    }

    public function detail(int $id, array $actor): array
    {
        $this->assertView($actor); $this->seed();
        $entry = $this->row($id);
        if ($entry['deleted_at'] !== null && !self::canManage($actor)) throw new InvalidArgumentException('This Trip Data entry is no longer available.');
        $query = $this->db->prepare("SELECT e.id, e.action, e.changes_json, e.created_at,
            COALESCE(NULLIF(u.display_name, ''), u.username, 'Spreadsheet Import') AS actor_name
            FROM hub_sentryp_trip_data_events e LEFT JOIN users u ON u.id = e.actor_user_id
            WHERE e.entry_id = ? ORDER BY e.id DESC LIMIT 50");
        $query->execute([$id]);
        $history = $query->fetchAll();
        foreach ($history as &$event) { $event['changes'] = json_decode($event['changes_json'], true, 32, JSON_THROW_ON_ERROR); unset($event['changes_json']); }
        unset($event);
        return ['entry' => $this->normalise($entry), 'history' => $history,
            'can_write' => self::canWrite($actor), 'can_manage' => self::canManage($actor)];
    }

    public function save(?int $id, array $payload, array $actor): array
    {
        $this->assertView($actor);
        if (!self::canWrite($actor)) throw new InvalidArgumentException('Trip Data Write or Manage power is required to add or edit entries.');
        $this->seed();
        $this->db->beginTransaction();
        try {
            $old = $id === null ? null : $this->row($id, true);
            if ($old) { $this->assertVersion($old, $payload); if ($old['deleted_at'] !== null) throw new InvalidArgumentException('Restore this entry before editing it.'); }
            $values = $this->validate($payload);
            $changes = [];
            foreach ($values as $field => $value) if (!$old || ($old[$field] ?? null) !== $value) $changes[$field] = ['before' => $old[$field] ?? null, 'after' => $value];
            if ($old && !$changes) { $this->db->commit(); return $this->normalise($old); }
            if ($old) {
                $sets = implode(', ', array_map(static fn (string $field): string => $field . ' = ?', array_keys($values)));
                $this->db->prepare('UPDATE hub_sentryp_trip_data_entries SET ' . $sets . ', updated_by_user_id = ?, updated_at = CURRENT_TIMESTAMP, version = version + 1 WHERE id = ?')
                    ->execute([...array_values($values), (int) $actor['id'], $id]);
            } else {
                $columns = implode(', ', array_keys($values));
                $this->db->prepare('INSERT INTO hub_sentryp_trip_data_entries (' . $columns . ', created_by_user_id, updated_by_user_id) VALUES (' . implode(',', array_fill(0, count($values) + 2, '?')) . ')')
                    ->execute([...array_values($values), (int) $actor['id'], (int) $actor['id']]);
                $id = (int) $this->db->lastInsertId();
            }
            $this->event($id, $old ? 'edited' : 'created', $changes, (int) $actor['id']);
            $this->db->commit();
        } catch (Throwable $error) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $error; }
        return $this->normalise($this->row($id));
    }

    public function archive(int $id, array $payload, array $actor, bool $restore = false): array
    {
        $this->assertView($actor);
        if (!self::canManage($actor)) throw new InvalidArgumentException('Trip Data Manage power is required to delete or restore entries.');
        $this->seed();
        $this->db->beginTransaction();
        try {
            $old = $this->row($id, true); $this->assertVersion($old, $payload);
            if (($old['deleted_at'] === null) === $restore) { $this->db->commit(); return $this->normalise($old); }
            $this->db->prepare('UPDATE hub_sentryp_trip_data_entries SET deleted_at = ' . ($restore ? 'NULL' : 'CURRENT_TIMESTAMP') . ', deleted_by_user_id = ?, updated_by_user_id = ?, updated_at = CURRENT_TIMESTAMP, version = version + 1 WHERE id = ?')
                ->execute([$restore ? null : (int) $actor['id'], (int) $actor['id'], $id]);
            $this->event($id, $restore ? 'restored' : 'deleted', [], (int) $actor['id']);
            $this->db->commit();
        } catch (Throwable $error) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $error; }
        return $this->normalise($this->row($id));
    }

    public function seed(): void
    {
        if ($this->seeded || !is_file($this->importPath)) return;
        $check = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ?');
        $check->execute([self::IMPORT_KEY]);
        if ($check->fetchColumn()) { $this->seeded = true; return; }
        $manifest = json_decode((string) file_get_contents($this->importPath), true, 64, JSON_THROW_ON_ERROR);
        if (($manifest['import_key'] ?? '') !== self::IMPORT_KEY || ($manifest['source_sha256'] ?? '') !== self::SOURCE_HASH
            || ($manifest['expected_records'] ?? 0) !== 653 || count($manifest['records'] ?? []) !== 653) throw new RuntimeException('The Trip Data workbook import is incomplete.');
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT IGNORE INTO hub_portal_settings (setting_key, setting_value) VALUES (?, ?)')->execute([self::IMPORT_KEY, '']);
            $lock = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE');
            $lock->execute([self::IMPORT_KEY]);
            if ($lock->fetchColumn()) { $this->db->commit(); $this->seeded = true; return; }
            $columns = implode(', ', array_keys(self::FIELDS));
            $insert = $this->db->prepare('INSERT INTO hub_sentryp_trip_data_entries (' . $columns . ', source_key, source_sheet, source_cell, source_group, source_values_json, import_warnings_json) VALUES (' . implode(',', array_fill(0, count(self::FIELDS) + 6, '?')) . ')');
            $existing = $this->db->prepare('SELECT id FROM hub_sentryp_trip_data_entries WHERE source_key = ?');
            $keys = [];
            foreach ($manifest['records'] as $record) {
                $key = (string) ($record['source_key'] ?? '');
                if (!str_starts_with($key, 'lmt-20261106:') || isset($keys[$key])) throw new RuntimeException('Trip Data import contains an invalid or repeated source.');
                $keys[$key] = true;
                $existing->execute([$key]);
                if ($existing->fetchColumn()) continue; // Preserve subsequent edits and intentional deletions.
                $values = $this->validate($record);
                $insert->execute([...array_values($values), $key, $record['source_sheet'], $record['source_cell'], $record['source_group'],
                    json_encode($record['source_values'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), json_encode($record['warnings'], JSON_THROW_ON_ERROR)]);
                $this->event((int) $this->db->lastInsertId(), 'imported', ['source' => $record['source_sheet'] . ' · ' . $record['source_cell']], null);
            }
            $this->db->prepare('UPDATE hub_portal_settings SET setting_value = ? WHERE setting_key = ?')
                ->execute([json_encode(['records' => 653, 'sha256' => self::SOURCE_HASH], JSON_THROW_ON_ERROR), self::IMPORT_KEY]);
            $this->db->commit(); $this->seeded = true;
        } catch (Throwable $error) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $error; }
    }

    private function row(int $id, bool $lock = false): array
    {
        $query = $this->db->prepare('SELECT * FROM hub_sentryp_trip_data_entries WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$id]); $row = $query->fetch();
        if (!$row) throw new InvalidArgumentException('This Trip Data entry is no longer available.');
        return $row;
    }

    private function normalise(array $row): array
    {
        $row['id'] = (int) $row['id']; $row['version'] = (int) $row['version'];
        $row['warnings'] = json_decode($row['import_warnings_json'] ?? '[]', true, 16, JSON_THROW_ON_ERROR);
        unset($row['import_warnings_json'], $row['source_values_json'], $row['source_key']);
        return $row;
    }

    private function validate(array $payload): array
    {
        $limits = ['category' => 32, 'subcategory' => 120, 'country' => 120, 'label' => 180, 'details' => 20000,
            'phone' => 120, 'email' => 254, 'website' => 1500, 'address' => 1500, 'notes' => 5000];
        $values = [];
        foreach ($limits as $field => $limit) {
            $value = $payload[$field] ?? '';
            if (!is_string($value) || str_contains($value, "\0") || mb_strlen($value) > $limit) throw new InvalidArgumentException(self::FIELDS[$field] . ' must be text of up to ' . $limit . ' characters.');
            $value = trim($value); $values[$field] = $value === '' && !in_array($field, ['category', 'label', 'details'], true) ? null : $value;
        }
        if (!isset(self::CATEGORIES[$values['category']]) || $values['label'] === '') throw new InvalidArgumentException('Choose a section and enter a name or label.');
        if ($values['email'] !== null && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email address.');
        if ($values['website'] !== null) {
            $url = parse_url($values['website']);
            if (!filter_var($values['website'], FILTER_VALIDATE_URL) || !in_array(strtolower($url['scheme'] ?? ''), ['https', 'http'], true)
                || empty($url['host']) || isset($url['user']) || isset($url['pass'])) throw new InvalidArgumentException('Enter a full http or https website address.');
        }
        return $values;
    }

    private function assertVersion(array $old, array $payload): void
    {
        $version = filter_var($payload['version'] ?? null, FILTER_VALIDATE_INT);
        if ($version === false || $version !== (int) $old['version']) throw new InvalidArgumentException('This entry has changed. Reopen it to load the latest version before saving.');
    }

    private function assertView(array $actor): void
    {
        if ((int) ($actor['id'] ?? 0) < 1 || in_array('sentryp_trip_data', $actor['disabled_modules'] ?? [], true)
            || !ObserverAccess::allows($actor, '/tools/sentryp/trip-data', 'GET')) throw new InvalidArgumentException('You do not have access to SenTryp Trip Data.');
    }

    private function event(int $id, string $action, array $changes, ?int $actor): void
    {
        $this->db->prepare('INSERT INTO hub_sentryp_trip_data_events (entry_id, actor_user_id, action, changes_json) VALUES (?, ?, ?, ?)')
            ->execute([$id, $actor, $action, json_encode((object) $changes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }
}

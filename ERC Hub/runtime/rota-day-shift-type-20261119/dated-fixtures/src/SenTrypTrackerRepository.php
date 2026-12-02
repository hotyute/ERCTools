<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/** Shared trip register and access checks for stored tracking links. */
final class SenTrypTrackerRepository
{
    public const DETAIL_FIELDS = [
        'outbound_date' => 'Leaving date', 'outbound_time' => 'Leaving time',
        'outbound_airport' => 'Leaving airport', 'outbound_flight' => 'Outbound flight',
        'outbound_arrival' => 'Arrival at destination airport', 'accommodation' => 'Accommodation',
        'return_date' => 'Return travel date', 'return_time' => 'Return departure time',
        'return_airport' => 'Return airport', 'return_flight' => 'Return flight',
        'return_arrival' => 'Return arrival time', 'eta_school' => 'ETA at school',
        'location_contacts' => 'Contacts at location', 'location_phones' => 'Location phone numbers',
        'school_emergency' => 'School emergency / out-of-hours plan', 'school_contacts' => 'Key school contacts',
    ];
    private const FIELDS = ['group_name', 'school_name', 'destination', 'country', 'start_date', 'start_time',
        'end_date', 'end_time', 'finished', 'tracking_url', 'leader_name', 'leader_email', 'leader_phone',
        'staff_count', 'student_count', 'details_json', 'notes'];
    private const CONTACT_LIMITS = ['title' => 240, 'name' => 240, 'phone' => 100, 'email' => 255];
    private bool $seeded = false;
    private readonly DateTimeZone $timezone;

    public function __construct(private readonly PDO $db, private readonly string $importPath,
        string $timezone = 'Europe/London', private readonly ?Closure $clock = null)
    {
        $this->timezone = new DateTimeZone($timezone);
    }

    public static function canManage(array $actor): bool
    {
        return ($actor['position'] ?? '') !== 'Observer' && !empty($actor['can_manage_sentryp_tracker']);
    }

    public function overview(array $actor, string $month = '', bool $archived = false): array
    {
        $this->assertView($actor);
        if ($archived && !ObserverAccess::canWriteModule($actor, 'sentryp_tracker')) $this->assertManage($actor);
        $this->seed();
        $month = $month === '' ? $this->now()->format('Y-m') : $month;
        if ($month !== 'all' && (!preg_match('/^\d{4}-\d{2}$/D', $month)
            || !($date = DateTimeImmutable::createFromFormat('!Y-m', $month, $this->timezone)) || $date->format('Y-m') !== $month)) {
            throw new InvalidArgumentException('Choose a valid month or All dates.');
        }
        $query = 'SELECT * FROM hub_sentryp_tracker_entries WHERE deleted_at IS ' . ($archived ? 'NOT ' : '') . 'NULL';
        $parameters = [];
        if ($archived && !self::canManage($actor)) {
            $query .= ' AND created_by_user_id = ?';
            $parameters[] = (int) $actor['id'];
        }
        if ($month !== 'all') {
            $first = new DateTimeImmutable($month . '-01', $this->timezone);
            $query .= ' AND start_date < ? AND end_date >= ?';
            array_push($parameters, $first->modify('+1 month')->format('Y-m-d'), $first->format('Y-m-d'));
        }
        $statement = $this->db->prepare($query . ' ORDER BY start_date DESC, start_time DESC, id DESC');
        $statement->execute($parameters);
        $entries = array_map(fn (array $row): array => $this->forActor($row, $actor, false), $statement->fetchAll());
        $stats = ['total' => count($entries), 'in_progress' => 0, 'upcoming' => 0, 'to_close' => 0, 'finished' => 0];
        foreach ($entries as $entry) if (isset($stats[$entry['state']])) $stats[$entry['state']]++;
        return ['month' => $month, 'now' => $this->now()->format(DateTimeImmutable::ATOM),
            'timezone' => $this->timezone->getName(), 'entries' => $entries, 'stats' => $stats,
            'can_edit' => ObserverAccess::canWriteModule($actor, 'sentryp_tracker'), 'can_manage' => self::canManage($actor),
            'archived' => $archived, 'detail_fields' => self::DETAIL_FIELDS,
            'codes' => $this->db->query('SELECT code, description, version FROM hub_sentryp_tracker_codes WHERE active = 1 ORDER BY code')->fetchAll()];
    }

    public function detail(int $id, array $actor): array
    {
        $row = $this->visibleTrip($id, $actor);
        $entry = $this->forActor($row, $actor);
        $events = $this->db->prepare("SELECT e.id, e.action, e.summary, e.created_at,
            COALESCE(NULLIF(u.display_name, ''), u.username, 'Spreadsheet import') AS actor_name
            FROM hub_sentryp_tracker_events e LEFT JOIN users u ON u.id = e.actor_user_id
            WHERE e.entry_id = ? ORDER BY e.id DESC LIMIT 30");
        $events->execute([$id]);
        $entry['history'] = $events->fetchAll();
        return $entry;
    }

    public function trackingLink(int $id, array $actor): array
    {
        $row = $this->visibleTrip($id, $actor);
        return [
            'url' => $row['tracking_url'],
            'version' => (int) $row['version'],
            'current' => $row['deleted_at'] === null && !$row['finished']
                && $row['end_date'] >= $this->now()->format('Y-m-d'),
        ];
    }

    private function visibleTrip(int $id, array $actor): array
    {
        $this->assertView($actor);
        $this->seed();
        $statement = $this->db->prepare('SELECT * FROM hub_sentryp_tracker_entries WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        if (!$row || ($row['deleted_at'] !== null && !self::canManage($actor) && !$this->owns($row, $actor))) {
            throw new InvalidArgumentException('This tracker entry is not available.');
        }
        return $row;
    }

    public function save(?int $id, array $payload, array $actor): array
    {
        return $this->write($id, $payload, $actor, 'save');
    }

    public function archive(int $id, array $payload, array $actor, bool $restore = false): array
    {
        if ($restore) $this->assertManage($actor);
        return $this->write($id, $payload, $actor, $restore ? 'restore' : 'archive');
    }

    private function write(?int $id, array $payload, array $actor, string $operation): array
    {
        $this->assertView($actor);
        if (!ObserverAccess::canWriteModule($actor, 'sentryp_tracker')) throw new InvalidArgumentException('Observer access to SenTryp Tracker is read-only.');
        $this->seed();
        $this->db->beginTransaction();
        try {
            $before = null;
            if ($id !== null) {
                $query = $this->db->prepare('SELECT * FROM hub_sentryp_tracker_entries WHERE id = ? FOR UPDATE');
                $query->execute([$id]);
                $before = $query->fetch();
                if (!$before || filter_var($payload['version'] ?? null, FILTER_VALIDATE_INT) !== (int) $before['version']) {
                    throw new InvalidArgumentException('This trip changed since you opened it. Reload its details before saving. Your draft has not been saved.');
                }
                if (!self::canManage($actor) && !$this->owns($before, $actor)) {
                    throw new InvalidArgumentException('You can only change tracker entries that you created.');
                }
                if (($operation === 'restore') !== ($before['deleted_at'] !== null)) {
                    throw new InvalidArgumentException($before['deleted_at'] !== null ? 'Restore this archived trip before editing it.' : 'This trip is not archived.');
                }
            }
            $actorId = (int) $actor['id'];
            if ($operation !== 'save') {
                $this->db->prepare('UPDATE hub_sentryp_tracker_entries SET deleted_at = ' . ($operation === 'restore' ? 'NULL' : 'CURRENT_TIMESTAMP')
                    . ', version = version + 1, updated_by_user_id = ? WHERE id = ?')->execute([$actorId, $id]);
                $this->event($id, $operation === 'restore' ? 'restored' : 'archived', $operation === 'restore' ? 'Trip restored' : 'Trip archived', [], $actorId);
            } else {
                $previous = $before ? $this->normalise($before) : [];
                $legacyEditor = array_intersect_key($payload, ['leader_name' => true, 'leader_phone' => true, 'leader_email' => true]) !== [];
                $values = $this->validate(array_replace($previous, $payload), $legacyEditor);
                $changes = [];
                $priorValues = $before ? $this->validate($previous) : null;
                foreach (self::FIELDS as $field) if (!$before || ($priorValues[$field] ?? null) !== ($values[$field] ?? null)) $changes[] = $field;
                if ($id === null) {
                    $fields = implode(', ', self::FIELDS);
                    $this->db->prepare("INSERT INTO hub_sentryp_tracker_entries ($fields, created_by_user_id, updated_by_user_id) VALUES ("
                        . implode(',', array_fill(0, count(self::FIELDS) + 2, '?')) . ')')
                        ->execute([...array_values($values), $actorId, $actorId]);
                    $id = (int) $this->db->lastInsertId();
                } elseif ($changes !== []) {
                    $this->db->prepare('UPDATE hub_sentryp_tracker_entries SET ' . implode(', ', array_map(static fn (string $field): string => $field . ' = ?', self::FIELDS))
                        . ', version = version + 1, updated_by_user_id = ? WHERE id = ?')->execute([...array_values($values), $actorId, $id]);
                }
                if ($changes !== []) {
                    $action = !$before ? 'created' : ($changes === ['finished'] ? ($values['finished'] ? 'finished' : 'reopened') : 'updated');
                    $this->event($id, $action, !$before ? 'Trip added' : ($action === 'finished' ? 'Marked finished' : ($action === 'reopened' ? 'Trip reopened' : 'Updated trip details')),
                        ['fields' => $changes, 'before' => $before ? array_intersect_key($before, $values) : null, 'after' => $values], $actorId);
                }
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        return $this->detail($id, $actor);
    }

    public function saveCode(string $code, array $payload, array $actor, bool $remove = false): void
    {
        $this->assertManage($actor);
        $this->seed();
        $code = strtoupper(trim($code));
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{0,15}$/D', $code)) throw new InvalidArgumentException('Use a short code of up to 16 letters, digits, underscores or dashes.');
        $description = $this->string($payload['description'] ?? '', 500, 'Code description');
        if (!$remove && !$description) throw new InvalidArgumentException('Add a description for this code.');
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT * FROM hub_sentryp_tracker_codes WHERE code = ? FOR UPDATE');
            $statement->execute([$code]);
            $old = $statement->fetch();
            if ($old && filter_var($payload['version'] ?? null, FILTER_VALIDATE_INT) !== (int) $old['version']) throw new InvalidArgumentException('This code has changed. Reopen the abbreviations before saving.');
            if ($remove && !$old) throw new InvalidArgumentException('This abbreviation no longer exists.');
            if ($old) $this->db->prepare('UPDATE hub_sentryp_tracker_codes SET description = ?, active = ?, version = version + 1 WHERE code = ?')
                ->execute([$remove ? $old['description'] : $description, $remove ? 0 : 1, $code]);
            else $this->db->prepare('INSERT INTO hub_sentryp_tracker_codes (code, description) VALUES (?, ?)')->execute([$code, $description]);
            $this->event(null, 'code_updated', ($remove ? 'Removed abbreviation ' : 'Saved abbreviation ') . $code, ['before' => $old ?: null, 'description' => $description], (int) $actor['id']);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function validate(array $input, bool $includeLegacyLeader = false): array
    {
        $values = [];
        $limits = ['group_name' => 240, 'school_name' => 240, 'destination' => 500, 'country' => 160,
            'leader_name' => 240, 'leader_email' => 255, 'leader_phone' => 100, 'notes' => 6000];
        foreach (self::FIELDS as $key) {
            if (isset($limits[$key])) $values[$key] = $this->string($input[$key] ?? null, $limits[$key], str_replace('_', ' ', $key));
            elseif (in_array($key, ['start_date', 'end_date'], true)) {
                $date = $this->string($input[$key] ?? null, 10, $key);
                $parsed = $date ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->timezone) : false;
                if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('Choose valid start and return dates.');
                $values[$key] = $date;
            } elseif (in_array($key, ['start_time', 'end_time'], true)) {
                $values[$key] = $this->time($input[$key] ?? null, str_replace('_', ' ', $key));
            } elseif ($key === 'finished') {
                if (!in_array($input[$key] ?? false, [true, false, 0, 1, '0', '1'], true)) throw new InvalidArgumentException('Choose a valid Finished state.');
                $values[$key] = empty($input[$key]) ? 0 : 1;
            } elseif (in_array($key, ['staff_count', 'student_count'], true)) {
                $values[$key] = $this->headcount($input[$key] ?? null, str_replace('_', ' ', $key));
            } elseif ($key === 'tracking_url') {
                $url = $this->string($input[$key] ?? null, 1500, 'Tracking link');
                if ($url !== null) {
                    $parts = parse_url($url);
                    if (!filter_var($url, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? '') !== 'https'
                        || strtolower($parts['host'] ?? '') !== 'trip.sentryp.com' || isset($parts['user']) || isset($parts['pass'])
                        || (isset($parts['port']) && $parts['port'] !== 443)) throw new InvalidArgumentException('Use a secure trip.sentryp.com tracking link.');
                }
                $values[$key] = $url;
            } elseif ($key === 'details_json') {
                $details = $input['details'] ?? [];
                if (!is_array($details) || array_diff(array_keys($details), array_keys(self::DETAIL_FIELDS))) throw new InvalidArgumentException('Choose valid travel-detail fields.');
                $clean = [];
                foreach (self::DETAIL_FIELDS as $field => $label) if (($value = $this->string($details[$field] ?? null, 2000, $label)) !== null) $clean[$field] = $value;
                $contacts = $this->validateContacts(array_key_exists('contacts', $input) ? $input['contacts'] : []);
                $clean['team'] = [
                    'contacts' => $includeLegacyLeader ? $this->withTeamLeader($contacts, $values) : $contacts,
                    'boys_count' => $this->headcount($input['boys_count'] ?? null, 'number of boys'),
                    'girls_count' => $this->headcount($input['girls_count'] ?? null, 'number of girls'),
                ];
                $values[$key] = json_encode((object) $clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
        }
        if (!$values['school_name'] && !$values['group_name']) throw new InvalidArgumentException('Enter a school, party or group name.');
        if ($values['end_date'] < $values['start_date'] || ($values['end_date'] === $values['start_date'] && $values['start_time'] && $values['end_time'] && $values['end_time'] < $values['start_time'])) {
            throw new InvalidArgumentException('The return date and time cannot be before the start.');
        }
        if ($values['leader_email'] !== null && !filter_var($values['leader_email'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid team-leader email, or leave it blank.');
        return $values;
    }

    private function validateContacts(mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows)) throw new InvalidArgumentException('Enter contacts as a list.');
        $contacts = [];
        foreach ($rows as $index => $row) {
            $label = 'Contact ' . ($index + 1);
            if (!is_array($row)) throw new InvalidArgumentException($label . ' is invalid.');
            $contact = [];
            foreach (self::CONTACT_LIMITS as $field => $limit) {
                $contact[$field] = $this->string($row[$field] ?? null, $limit, "$label $field");
            }
            if (!array_filter($contact, static fn (?string $value): bool => $value !== null)) continue;
            if ($contact['email'] !== null && !filter_var($contact['email'], FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException("Enter a valid email for $label, or leave it blank.");
            }

            $outOfHours = $row['out_of_hours'] ?? false;
            $allDay = $row['all_day'] ?? false;
            if (!is_bool($outOfHours) || !is_bool($allDay)) throw new InvalidArgumentException("Choose valid availability for $label.");
            $allDay = $outOfHours && $allDay;
            $from = $to = null;
            if ($outOfHours && !$allDay) {
                $from = $this->time($row['from_time'] ?? null, "$label From");
                $to = $this->time($row['to_time'] ?? null, "$label To");
                if ($from === null || $to === null || $from === $to) {
                    throw new InvalidArgumentException("Enter two different Out of Hours times for $label, or select All Day.");
                }
            }
            $contacts[] = $contact + ['out_of_hours' => $outOfHours, 'all_day' => $allDay, 'from_time' => $from, 'to_time' => $to];
        }
        return $contacts;
    }

    private function withTeamLeader(array $contacts, array $trip): array
    {
        $name = $trip['leader_name'] ?? null;
        $phone = $trip['leader_phone'] ?? null;
        $email = $trip['leader_email'] ?? null;
        if ($name === null && $phone === null && $email === null) return $contacts;

        foreach ($contacts as $contact) {
            if (($contact['name'] ?? null) === $name && ($contact['phone'] ?? null) === $phone && ($contact['email'] ?? null) === $email) {
                return $contacts;
            }
        }
        return [[
            'title' => 'Team Leader', 'name' => $name, 'phone' => $phone, 'email' => $email,
            'out_of_hours' => false, 'all_day' => false, 'from_time' => null, 'to_time' => null,
        ], ...$contacts];
    }

    private function normalise(array $row, bool $detail = true): array
    {
        $row['id'] = (int) $row['id']; $row['version'] = (int) $row['version']; $row['finished'] = (bool) $row['finished'];
        foreach (['start_time', 'end_time'] as $key) if ($row[$key] !== null) $row[$key] = substr($row[$key], 0, 5);
        foreach (['staff_count', 'student_count'] as $key) $row[$key] = $row[$key] === null ? null : (int) $row[$key];
        $now = $this->now()->format('Y-m-d H:i');
        $row['state'] = $row['finished'] ? 'finished' : ($now < $row['start_date'] . ' ' . ($row['start_time'] ?? '00:00') ? 'upcoming'
            : ($now > $row['end_date'] . ' ' . ($row['end_time'] ?? '23:59') ? 'to_close' : 'in_progress'));
        $row['title'] = $row['school_name'] ?: $row['group_name'];
        $row['details'] = json_decode($row['details_json'] ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        if ($detail) {
            // A saved team owns its contact list, including an explicitly empty list.
            $team = $row['details']['team'] ?? null;
            $row['contacts'] = $team['contacts'] ?? $this->withTeamLeader($row['details']['contacts'] ?? [], $row);
            $row['boys_count'] = $team['boys_count'] ?? null;
            $row['girls_count'] = $team['girls_count'] ?? null;
        }
        unset($row['details']['team'], $row['details']['contacts']);
        $row['warnings'] = json_decode($row['import_warnings_json'] ?? '[]', true, 32, JSON_THROW_ON_ERROR);
        unset($row['source_values_json'], $row['details_json'], $row['import_warnings_json']);
        if (!$detail) foreach (['details','notes','leader_email','leader_phone'] as $field) unset($row[$field]);
        return $row;
    }

    private function owns(array $row, array $actor): bool
    {
        return ObserverAccess::canWriteModule($actor, 'sentryp_tracker') && (int) ($actor['id'] ?? 0) > 0
            && (int) ($row['created_by_user_id'] ?? 0) === (int) $actor['id'];
    }

    private function forActor(array $row, array $actor, bool $detail = true): array
    {
        $entry = $this->normalise($row, $detail);
        $entry['can_edit'] = $row['deleted_at'] === null && (self::canManage($actor) || $this->owns($row, $actor));
        $entry['can_archive'] = $entry['can_edit'];
        $entry['can_restore'] = $row['deleted_at'] !== null && self::canManage($actor);
        return $entry;
    }

    private function seed(): void
    {
        if ($this->seeded || !is_file($this->importPath)) return;
        $key = 'sentryp_tracker_2026_v1';
        $check = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ?');
        $check->execute([$key]);
        if ($check->fetchColumn()) { $this->seeded = true; return; }
        $manifest = json_decode((string) file_get_contents($this->importPath), true, 64, JSON_THROW_ON_ERROR);
        if (($manifest['import_key'] ?? '') !== $key || count($manifest['rows'] ?? []) !== 58 || ($manifest['expected_rows'] ?? 0) !== 58
            || ($manifest['source_sha256'] ?? '') !== '89e8869d29d9e9a8f391627dd7406730613e212b9800f27ef47654760c2ebaa1') throw new RuntimeException('The SenTryp source import is incomplete.');
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT IGNORE INTO hub_portal_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, '']);
            $lock = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE');
            $lock->execute([$key]);
            if ($lock->fetchColumn()) { $this->db->commit(); $this->seeded = true; return; }
            $fields = implode(', ', self::FIELDS);
            $insert = $this->db->prepare("INSERT INTO hub_sentryp_tracker_entries ($fields, source_key, source_sheet, source_row, source_values_json, import_warnings_json) VALUES ("
                . implode(',', array_fill(0, count(self::FIELDS) + 5, '?')) . ')');
            foreach ($manifest['rows'] as $row) {
                $values = $this->validate($row, includeLegacyLeader: true);
                $insert->execute([...array_values($values), $row['source_key'], $row['source_sheet'], $row['source_row'],
                    json_encode($row['source_values'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), json_encode($row['warnings'], JSON_THROW_ON_ERROR)]);
                $this->event((int) $this->db->lastInsertId(), 'imported', 'Imported from ' . trim($row['source_sheet']) . ', row ' . $row['source_row'], [], null);
            }
            $codes = $this->db->prepare('INSERT IGNORE INTO hub_sentryp_tracker_codes (code, description) VALUES (?, ?)');
            foreach ($manifest['reference_codes'] as $code) $codes->execute([$code['code'], $code['description']]);
            $this->db->prepare('UPDATE hub_portal_settings SET setting_value = ? WHERE setting_key = ?')
                ->execute([json_encode(['rows'=>58,'sha256'=>$manifest['source_sha256']], JSON_THROW_ON_ERROR), $key]);
            $this->db->commit(); $this->seeded = true;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function event(?int $id, string $action, string $summary, array $changes, ?int $actorId): void
    {
        $this->db->prepare('INSERT INTO hub_sentryp_tracker_events (entry_id, actor_user_id, action, summary, changes_json) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $actorId, $action, $summary, json_encode((object) $changes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }

    private function assertView(array $actor): void
    {
        if ((int) ($actor['id'] ?? 0) < 1 || (($actor['position'] ?? '') === 'Observer' && !in_array('sentryp_tracker', $actor['observer_modules'] ?? [], true))) {
            throw new InvalidArgumentException('You do not have access to SenTryp Tracker.');
        }
    }

    private function assertManage(array $actor): void
    {
        $this->assertView($actor);
        if (!self::canManage($actor)) throw new InvalidArgumentException('You do not have permission to manage SenTryp Tracker.');
    }

    private function string(mixed $value, int $limit, string $label): ?string
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || str_contains($value, "\0") || mb_strlen($value) > $limit) throw new InvalidArgumentException($label . ' must be text of up to ' . $limit . ' characters.');
        return trim($value) === '' ? null : trim($value);
    }

    private function time(mixed $value, string $label): ?string
    {
        $time = $this->string($value, 8, $label);
        if ($time === null) return null;
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::00)?$/D', $time)) {
            throw new InvalidArgumentException("Enter a valid time for $label.");
        }
        return substr($time, 0, 5);
    }

    private function headcount(mixed $value, string $label): ?int
    {
        if ($value === null || $value === '') return null;
        $number = filter_var($value, FILTER_VALIDATE_INT);
        if ($number === false || $number < 0 || $number > 100000) {
            throw new InvalidArgumentException("Enter a valid $label, or leave it blank.");
        }
        return $number;
    }

    private function now(): DateTimeImmutable
    {
        return ($this->clock ? ($this->clock)() : new DateTimeImmutable('now', $this->timezone))->setTimezone($this->timezone);
    }
}

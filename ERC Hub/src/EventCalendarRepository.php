<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';
require_once __DIR__ . '/TextFormatting.php';
require_once __DIR__ . '/RepeatSchedule.php';
require_once __DIR__ . '/RepeatExceptions.php';

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Throwable;

/** One event record drives the calendar, its recurrences and the linked Rota days. */
final class EventCalendarRepository
{
    private const FIELDS = ['title', 'rota_title', 'description', 'location', 'category_id', 'start_date', 'end_date',
        'start_time', 'end_time', 'all_day', 'status', 'repeat_rule', 'repeat_until', 'repeat_weekend_direction',
        'repeat_weekend_weekday', 'repeat_move_for', 'repeat_missing_date_direction', 'linked_rota', 'text_format_json'];
    private readonly DateTimeZone $timezone;
    private readonly RepeatSchedule $repeatSchedule;
    private readonly RepeatExceptions $exceptions;

    public function __construct(
        private readonly PDO $db,
        string $timezone = 'Europe/London',
        private readonly ?NotificationRepository $notifications = null,
        private readonly bool $showRotaBadgesWithoutAccess = true,
        private readonly bool $allowWriterRotaLinks = true,
        private readonly bool $allowStrippedCalendarAccess = false
    ) {
        $this->timezone = new DateTimeZone($timezone);
        $this->repeatSchedule = new RepeatSchedule($this->timezone);
        $this->exceptions = new RepeatExceptions($db, RepeatExceptions::CALENDAR);
    }

    public static function canView(array $actor): bool
    {
        return (int) ($actor['id'] ?? 0) > 0 && !in_array('event_calendar', $actor['disabled_modules'] ?? [], true)
            && (($actor['position'] ?? '') !== 'Observer'
            || in_array('event_calendar', $actor['observer_modules'] ?? [], true));
    }

    private static function canViewRota(array $actor): bool
    {
        return !in_array('rota', $actor['disabled_modules'] ?? [], true)
            && ObserverAccess::allows($actor, '/rota', 'GET');
    }

    public function canViewStripped(array $actor): bool
    {
        return $this->allowStrippedCalendarAccess && (int) ($actor['id'] ?? 0) > 0
            && in_array('event_calendar', $actor['disabled_modules'] ?? [], true) && self::canViewRota($actor);
    }

    /** Exact routes for browsing the stripped calendar while the full module is Off. */
    public static function isStrippedReadRequest(string $path, string $method, array $query): bool
    {
        if ($method !== 'GET') return false;
        return match ($path) {
            '/tools/event-calendar' => true,
            '/api/event-calendar' => ($query['deleted'] ?? '') !== '1',
            '/api/live/revision', '/api/live/stream' => ($query['channel'] ?? '') === 'event-calendar',
            default => false,
        };
    }

    public static function canManage(array $actor): bool
    {
        return self::canView($actor) && ObserverAccess::canWriteModule($actor, 'event_calendar') && !empty($actor['can_manage_event_calendar']);
    }

    public static function canWrite(array $actor): bool
    {
        return self::canManage($actor) || (self::canView($actor)
            && ObserverAccess::canWriteModule($actor, 'event_calendar') && !empty($actor['can_write_event_calendar']));
    }

    private function canLinkRota(array $actor): bool
    {
        return self::canWrite($actor)
            && (($actor['position'] ?? '') === 'Administrator' || $this->allowWriterRotaLinks);
    }

    private static function canEditEvent(array $event, array $actor): bool
    {
        return $event['deleted_at'] === null && (self::canManage($actor)
            || ((int) $event['created_by_user_id'] === (int) $actor['id'] && self::canWrite($actor)));
    }

    public function overview(array $actor, string $from, string $to, bool $deleted = false): array
    {
        $stripped = $this->canViewStripped($actor);
        if (!$stripped) $this->assertView($actor);
        [$first, $last] = $this->range($from, $to);
        if ($deleted) $this->assertManage($actor);
        $bankHolidays = $this->bankHolidays();
        $canLinkRota = $this->canLinkRota($actor);
        $occurrences = [];
        if ($stripped) {
            foreach ($this->linkedOccurrences($first, $last, $bankHolidays) as $occurrence) {
                $end = $this->lastRotaDay($occurrence);
                if ($end < $from) continue;
                $occurrences[] = [
                    'id' => $occurrence['id'], 'title' => self::rotaTitle($occurrence),
                    'occurrence_start' => $occurrence['occurrence_start'], 'occurrence_end' => $end,
                    'occurrence_key' => $occurrence['occurrence_key'],
                    'color' => $occurrence['color'], 'text_color' => $occurrence['text_color'],
                ];
            }
        } else {
            $records = $this->records($first, $last, $deleted, $bankHolidays);
            $exceptions = $this->exceptionsFor($records);
            foreach ($records as $event) {
                $event['can_link_rota'] = $canLinkRota && self::canEditEvent($event, $actor);
                array_push($occurrences, ...$this->occurrences($event, $first, $last, $bankHolidays, $exceptions[RepeatExceptions::key($event['id'])] ?? []));
            }
        }
        usort($occurrences, static fn (array $a, array $b): int => [$a['occurrence_start'], !($a['all_day'] ?? true), $a['start_time'] ?? null, $a['id']]
            <=> [$b['occurrence_start'], !($b['all_day'] ?? true), $b['start_time'] ?? null, $b['id']]);
        return ['from' => $from, 'to' => $to, 'timezone' => $this->timezone->getName(),
            'today' => (new DateTimeImmutable('now', $this->timezone))->format('Y-m-d'),
            'events' => $occurrences, 'categories' => $stripped ? [] : $this->categories(), 'deleted' => $deleted,
            'stripped' => $stripped,
            'can_manage' => self::canManage($actor), 'can_write' => self::canWrite($actor),
            'can_link_rota' => $canLinkRota, 'can_view_rota' => self::canViewRota($actor)];
    }

    /** Read linked occurrences without copying event text into Rota notes. */
    public function rotaDays(array $actor, string $from, string $to): array
    {
        $canOpenCalendar = self::canView($actor);
        $showLimitedPreview = $this->showRotaBadgesWithoutAccess && (int) ($actor['id'] ?? 0) > 0
            && in_array('event_calendar', $actor['disabled_modules'] ?? [], true);
        if (!$canOpenCalendar && !$showLimitedPreview && !$this->canViewStripped($actor)) return [];
        $fields = array_flip([
            'id', 'title', 'category_name', 'color', 'text_color', 'start_time', 'end_time',
            'all_day', 'status', 'occurrence_start', 'occurrence_end', 'occurrence_key', 'repeat_rule', 'text_format',
        ]);
        if ($canOpenCalendar) $fields += ['location' => true, 'occurrence_date' => true];
        [$first, $last] = $this->range($from, $to);
        $bankHolidays = $this->bankHolidays();
        $days = [];
        foreach ($this->linkedOccurrences($first, $last, $bankHolidays) as $occurrence) {
            $occurrence['title'] = self::rotaTitle($occurrence);
            $start = max($from, $occurrence['occurrence_start']);
            $end = min($to, $this->lastRotaDay($occurrence));
            for ($day = $this->date($start); $day->format('Y-m-d') <= $end; $day = $day->modify('+1 day')) {
                $days[$day->format('Y-m-d')][] = array_intersect_key($occurrence, $fields);
            }
        }
        return $days;
    }

    private function linkedOccurrences(DateTimeImmutable $first, DateTimeImmutable $last, array $bankHolidays): iterable
    {
        $records = $this->records($first, $last, false, $bankHolidays, true);
        $exceptions = $this->exceptionsFor($records);
        foreach ($records as $event) {
            foreach ($this->occurrences($event, $first, $last, $bankHolidays, $exceptions[RepeatExceptions::key($event['id'])] ?? []) as $occurrence) {
                if ($occurrence['linked_rota'] && $occurrence['status'] !== 'cancelled') yield $occurrence;
            }
        }
    }

    private function exceptionsFor(array $events): array
    {
        $series = [];
        foreach ($events as $event) if ($event['repeat_rule'] !== 'none') $series[] = [$event['id'], ''];
        return $this->exceptions->forSeries($series);
    }

    private static function rotaTitle(array $event): string
    {
        $title = trim($event['rota_title'] ?? '');
        return $title === '' ? $event['title'] : $title;
    }

    private function lastRotaDay(array $occurrence): string
    {
        $end = $occurrence['occurrence_end'];
        // A timed event ending at midnight does not occupy the following day.
        return !$occurrence['all_day'] && $occurrence['end_time'] === '00:00'
            ? $this->date($end)->modify('-1 day')->format('Y-m-d') : $end;
    }

    public function rotaBankHolidaysChanged(array $actor): void
    {
        $linked = $this->db->query('SELECT MAX(CASE WHEN deleted_at IS NULL THEN linked_rota ELSE 0 END)
            FROM hub_event_calendar_events WHERE repeat_move_for IS NOT NULL')->fetchColumn();
        if ($linked !== null && $linked !== false) {
            $this->changed($actor, (bool) $linked, 'Bank Holiday dates updated');
        }
    }

    public function detail(int $id, array $actor, mixed $occurrence = null): array
    {
        $this->assertView($actor);
        $query = $this->db->prepare($this->select() . ' WHERE e.id = ?');
        $query->execute([$id]);
        $row = $query->fetch();
        if (!$row || ($row['deleted_at'] !== null && !self::canManage($actor))) throw new InvalidArgumentException('This event is not available.');
        $event = $this->normalise($row);
        $exceptions = $event['repeat_rule'] === 'none' ? [] : $this->exceptions->forOne($id);
        $event['first_occurrence_start'] = $this->firstOccurrenceStart($event, $exceptions);
        if ($occurrence !== null && $event['deleted_at'] === null) {
            $selected = $this->findOccurrence($event, $occurrence, $exceptions);
            if ($selected === null) throw new InvalidArgumentException('This occurrence has changed. Refresh the calendar and open it again.');
            $event['selected_occurrence'] = $this->occurrenceView($event, $selected);
        }
        $event['can_edit'] = self::canEditEvent($event, $actor);
        $event['can_link_rota'] = $event['can_edit'] && $this->canLinkRota($actor);
        $query = $this->db->prepare("SELECT h.action, h.summary, h.created_at,
            COALESCE(NULLIF(u.display_name, ''), u.username, 'Former account') AS actor_name
            FROM hub_event_calendar_history h LEFT JOIN users u ON u.id = h.actor_user_id
            WHERE h.event_id = ? ORDER BY h.id DESC LIMIT 40");
        $query->execute([$id]);
        $event['history'] = $query->fetchAll();
        return $event;
    }

    public function save(?int $id, array $input, array $actor): array
    {
        return $this->write($id, $input, $actor, 'save');
    }

    public function archive(int $id, array $input, array $actor, bool $restore = false): array
    {
        return $this->write($id, $input, $actor, $restore ? 'restore' : 'delete');
    }

    public function linkRota(int $id, array $input, array $actor): array
    {
        if (!$this->canLinkRota($actor)) throw new InvalidArgumentException('You do not have permission to link or unlink events on the Rota.');
        return $this->write($id, $input, $actor, 'link');
    }

    private function write(?int $id, array $input, array $actor, string $action): array
    {
        $editsEvent = $action === 'save' || $action === 'link';
        if (!$editsEvent) $this->assertManage($actor);
        elseif (!self::canWrite($actor)) throw new InvalidArgumentException('Event Calendar write access is required.');
        $this->db->beginTransaction();
        try {
            $before = null;
            $savedOccurrence = null;
            $exceptions = [];
            if ($id !== null) {
                $query = $this->db->prepare('SELECT * FROM hub_event_calendar_events WHERE id = ? FOR UPDATE');
                $query->execute([$id]);
                $before = $query->fetch();
                if (!$before || filter_var($input['version'] ?? null, FILTER_VALIDATE_INT) !== (int) $before['version']) {
                    throw new InvalidArgumentException('This event has changed. Reopen it before saving; your changes have not been applied.');
                }
                if (($action === 'restore') !== ($before['deleted_at'] !== null)) throw new InvalidArgumentException('This event is deleted. Restore it before making changes.');
                if ($editsEvent && !self::canEditEvent($before, $actor)) {
                    throw new InvalidArgumentException('You can only edit events you created.');
                }
                if ($before['repeat_rule'] !== 'none') $exceptions = $this->exceptions->forOne($id);
            }
            $summary = '';
            $changes = [];
            if (array_key_exists('occurrence_date', $input)) {
                if (!$before || !in_array($action, ['save', 'delete'], true)) {
                    throw new InvalidArgumentException('Choose an occurrence of a repeating event.');
                }
                $savedOccurrence = $this->writeOccurrence($this->normalise($before), $input, $actor, $action, $exceptions);
            } elseif (in_array($action, ['delete', 'restore'], true)) {
                $this->db->prepare('UPDATE hub_event_calendar_events SET deleted_at = ' . ($action === 'restore' ? 'NULL' : 'CURRENT_TIMESTAMP')
                    . ', version = version + 1, updated_by_user_id = ? WHERE id = ?')->execute([$actor['id'], $id]);
                $summary = $action === 'restore' ? 'Event restored' : 'Event deleted (recoverable)';
            } else {
                $prior = $before ? $this->normalise($before) : [];
                $updates = $action === 'link' ? ['linked_rota' => $input['linked_rota'] ?? null] : $input;
                $values = $this->validatedChanges($prior, $updates, $actor);
                foreach (self::FIELDS as $field) if (!$before || ($prior[$field] ?? null) !== $values[$field]) $changes[$field] = ['before' => $prior[$field] ?? null, 'after' => $values[$field]];
                // PDO otherwise sends false as an empty string, which strict MySQL rejects for TINYINT flags.
                // Keep booleans in the API/history, and convert them only at the database boundary.
                $parameters = array_map(static fn (mixed $value): mixed => is_bool($value) ? (int) $value : $value, array_values($values));
                if (!$before) {
                    $this->db->prepare('INSERT INTO hub_event_calendar_events (' . implode(',', self::FIELDS)
                        . ', created_by_user_id, updated_by_user_id) VALUES (' . implode(',', array_fill(0, count(self::FIELDS) + 2, '?')) . ')')
                        ->execute([...$parameters, $actor['id'], $actor['id']]);
                    $id = (int) $this->db->lastInsertId();
                    if ($values['status'] !== 'cancelled') {
                        $this->notifyNewEvent($id, $values, (int) $actor['id']);
                    }
                } elseif ($changes) {
                    $this->db->prepare('UPDATE hub_event_calendar_events SET ' . implode(',', array_map(static fn (string $field): string => $field . ' = ?', self::FIELDS))
                        . ', version = version + 1, updated_by_user_id = ? WHERE id = ?')->execute([...$parameters, $actor['id'], $id]);
                    if ($values['repeat_rule'] === 'none' && $exceptions !== []) $this->exceptions->remove($id, '');
                }
                if ($changes) $summary = !$before ? 'Event created' : ($action === 'link' ? ($values['linked_rota'] ? 'Linked to Rota Day Settings' : 'Unlinked from Rota Day Settings') : 'Event updated');
            }
            if ($summary !== '') {
                $this->history($id, $action, $summary, $changes, $actor);
                $linked = (bool) ($before['linked_rota'] ?? false) || (bool) ($values['linked_rota'] ?? false);
                foreach ($exceptions as $exception) $linked = $linked || !empty($exception['fields']['linked_rota']);
                $record = $values ?? $before;
                $this->changed($actor, $linked, $summary . ': ' . ($record['rota_title'] ?? $record['title']));
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        return $this->detail($id, $actor, $savedOccurrence);
    }

    private function validatedChanges(array $prior, array $updates, array $actor): array
    {
        $values = $this->validate(array_replace($prior, $updates));
        $priorRotaTitle = $prior['rota_title'] ?? null;
        $values['rota_title'] = $priorRotaTitle;
        if ($values['linked_rota'] && array_key_exists('rota_title', $updates)) {
            $values['rota_title'] = $updates['rota_title'] === null ? null : $this->text($updates['rota_title'], 200, 'Rota Title');
            if ($values['rota_title'] === '') throw new InvalidArgumentException('Enter a Rota Title or select Same as Event Title.');
        }
        if (!$this->canLinkRota($actor)) {
            if ($values['linked_rota'] !== (bool) ($prior['linked_rota'] ?? false)) {
                throw new InvalidArgumentException('You do not have permission to link or unlink events on the Rota.');
            }
            if ($values['rota_title'] !== $priorRotaTitle) throw new InvalidArgumentException('You do not have permission to change the Rota Title.');
        }
        return $values;
    }

    private function writeOccurrence(array $event, array $input, array $actor, string $action, array $exceptions): ?string
    {
        $occurrence = $this->findOccurrence($event, $input['occurrence_date'], $exceptions);
        if ($occurrence === null || (isset($input['occurrence_start']) && $occurrence[0]->format('Y-m-d') !== $input['occurrence_start'])) {
            throw new InvalidArgumentException('This occurrence has changed. Refresh the calendar and open it again.');
        }
        [$start, $end, $originals] = $occurrence;
        $prior = $this->occurrenceView($event, $occurrence);
        $from = $start->format('Y-m-d');
        $to = $end->format('Y-m-d');
        $values = null;
        if ($action === 'save') {
            $prior['start_date'] = $from;
            $prior['end_date'] = $to;
            $values = $this->validatedChanges($prior, ['repeat_rule' => 'none'] + $input, $actor);
            $values = array_diff_key($values, array_flip(RepeatSchedule::FIELDS));
        }
        $this->exceptions->replace($event['id'], '', $originals, $values['start_date'] ?? $from, $values['end_date'] ?? $to, $values);
        $this->db->prepare('UPDATE hub_event_calendar_events SET version = version + 1, updated_by_user_id = ? WHERE id = ?')
            ->execute([$actor['id'], $event['id']]);
        $summary = 'Occurrence on ' . $from . ($values === null ? ' deleted' : ' updated');
        $this->history($event['id'], $values === null ? 'occurrence_deleted' : 'occurrence_updated', $summary,
            ['occurrence_date' => $originals[0], 'start_date' => ['before' => $from, 'after' => $values['start_date'] ?? null]], $actor);
        $this->changed($actor, $prior['linked_rota'] || !empty($values['linked_rota']), $summary . ': ' . ($prior['rota_title'] ?? $prior['title']));
        return $values === null ? null : $originals[0];
    }

    public function saveCategory(?int $id, array $input, array $actor): array
    {
        $this->assertManage($actor);
        $name = $this->text($input['name'] ?? '', 80, 'Category name');
        if ($name === '') throw new InvalidArgumentException('Enter a category name.');
        $color = strtoupper($this->text($input['color'] ?? '', 7, 'Background colour'));
        $text = strtoupper($this->text($input['text_color'] ?? '', 7, 'Text colour'));
        if (!preg_match('/^#[0-9A-F]{6}$/D', $color) || !preg_match('/^#[0-9A-F]{6}$/D', $text)) throw new InvalidArgumentException('Choose valid category colours.');
        $active = $this->boolean($input['active'] ?? true);
        $this->db->beginTransaction();
        try {
            if ($id !== null) {
                $q = $this->db->prepare('SELECT * FROM hub_event_calendar_categories WHERE id = ? FOR UPDATE');
                $q->execute([$id]); $old = $q->fetch();
                if (!$old || (int) $old['version'] !== filter_var($input['version'] ?? null, FILTER_VALIDATE_INT)) throw new InvalidArgumentException('This category changed. Reopen Categories before saving.');
            }
            $q = $this->db->prepare('SELECT id FROM hub_event_calendar_categories WHERE LOWER(name) = LOWER(?) AND id <> ?');
            $q->execute([$name, $id ?? 0]);
            if ($q->fetch()) throw new InvalidArgumentException('A category with that name already exists.');
            if ($id === null) {
                $this->db->prepare('INSERT INTO hub_event_calendar_categories (name,color,text_color,active) VALUES (?,?,?,?)')->execute([$name,$color,$text,(int) $active]);
                $id = (int) $this->db->lastInsertId();
            } else $this->db->prepare('UPDATE hub_event_calendar_categories SET name=?,color=?,text_color=?,active=?,version=version+1 WHERE id=?')->execute([$name,$color,$text,(int) $active,$id]);
            $this->history(null, 'category', 'Category saved: ' . $name, ['id' => $id, 'active' => $active], $actor);
            $this->changed($actor, true, 'Calendar category updated: ' . $name);
            $this->db->commit();
        } catch (Throwable $error) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $error; }
        return $this->categories();
    }

    public function categories(): array
    {
        return array_map(static function (array $row): array {
            $row['id'] = (int) $row['id']; $row['version'] = (int) $row['version']; $row['active'] = (bool) $row['active']; return $row;
        }, $this->db->query('SELECT * FROM hub_event_calendar_categories ORDER BY name, id')->fetchAll());
    }

    public function ical(array $actor, string $from, string $to): string
    {
        $this->assertView($actor);
        $data = $this->overview($actor, $from, $to);
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//AG Lockdown//ERC Hub Events//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH'];
        $escape = static fn (string $s): string => str_replace(["\\", "\r", "\n", ';', ','], ["\\\\", '', '\\n', '\\;', '\\,'], $s);
        foreach ($data['events'] as $event) {
            if ($event['status'] === 'cancelled') continue;
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:hub-event-' . $event['occurrence_key'] . '@erchub.co.uk';
            $lines[] = 'DTSTAMP:' . gmdate('Ymd\THis\Z');
            if ($event['all_day']) {
                $lines[] = 'DTSTART;VALUE=DATE:' . str_replace('-', '', $event['occurrence_start']);
                $lines[] = 'DTEND;VALUE=DATE:' . $this->date($event['occurrence_end'])->modify('+1 day')->format('Ymd');
            } else foreach (['DTSTART'=>['occurrence_start','start_time'], 'DTEND'=>['occurrence_end','end_time']] as $key=>[$date,$time]) {
                $lines[] = $key . ':' . (new DateTimeImmutable($event[$date] . ' ' . $event[$time], $this->timezone))->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
            }
            $lines[] = 'SUMMARY:' . $escape($event['title']);
            $lines[] = 'DESCRIPTION:' . $escape($event['description']);
            $lines[] = 'LOCATION:' . $escape($event['location']);
            $lines[] = 'STATUS:' . strtoupper($event['status']);
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';
        $folded = [];
        foreach ($lines as $line) {
            while (strlen($line) > 73) { $part = mb_strcut($line, 0, 73, 'UTF-8'); $folded[] = $part; $line = ' ' . substr($line, strlen($part)); }
            $folded[] = $line;
        }
        return implode("\r\n", $folded) . "\r\n";
    }

    public function occurrences(array $event, DateTimeImmutable $from, DateTimeImmutable $to, ?array $bankHolidays = null,
        ?array $exceptions = null): array
    {
        $anchor = $this->date($event['start_date']);
        $endOfAnchor = $this->date($event['end_date']);
        $holidays = ($event['repeat_move_for'] ?? null) === null ? [] : ($bankHolidays ?? $this->bankHolidays());
        $exceptions ??= $event['repeat_rule'] === 'none' ? [] : $this->exceptions->forOne((int) $event['id']);
        $result = [];
        foreach ($this->repeatSchedule->occurrences($event, $anchor, $endOfAnchor, $from, $to, $holidays, $exceptions) as $occurrence) {
            if ($this->validClockTimes($event, $occurrence)) $result[] = $this->occurrenceView($event, $occurrence);
        }
        return $result;
    }

    private function findOccurrence(array $event, mixed $original, array $exceptions): ?array
    {
        $holidays = $event['repeat_move_for'] === null ? [] : $this->bankHolidays();
        $occurrence = $this->repeatSchedule->findOccurrence($event, $this->date($event['start_date']),
            $this->date($event['end_date']), $original, $holidays, $exceptions);
        return $occurrence !== null && $this->validClockTimes($event, $occurrence) ? $occurrence : null;
    }

    private function validClockTimes(array $event, array $occurrence): bool
    {
        [$start, $end, , $replacement] = $occurrence;
        $event = $replacement ?? $event;
        return $event['all_day'] || ($this->clockTimeExists($start, $event['start_time']) && $this->clockTimeExists($end, $event['end_time']));
    }

    private function occurrenceView(array $event, array $occurrence): array
    {
        [$start, $end, $originals, $replacement] = $occurrence;
        if ($replacement !== null) {
            if ($replacement['category_id'] !== $event['category_id']) {
                $query = $this->db->prepare('SELECT name, color, text_color FROM hub_event_calendar_categories WHERE id = ?');
                $query->execute([$replacement['category_id']]);
                $category = $query->fetch() ?: [];
                $event['category_name'] = $category['name'] ?? 'Uncategorised';
                $event['color'] = $category['color'] ?? '#E8F4F1';
                $event['text_color'] = $category['text_color'] ?? '#174F49';
            }
            $event = $this->normalise(array_replace($event, $replacement));
        }
        $key = $replacement === null ? $start->format('Ymd') : str_replace('-', '', $originals[0]) . '-edited';
        return $event + ['occurrence_start' => $start->format('Y-m-d'), 'occurrence_end' => $end->format('Y-m-d'),
            'occurrence_date' => $event['repeat_rule'] === 'none' ? null : $originals[0],
            'occurrence_changed' => $replacement !== null, 'occurrence_key' => $event['id'] . '-' . $key];
    }

    private function bankHolidays(): array
    {
        return RepeatSchedule::bankHolidays($this->db);
    }

    private function clockTimeExists(DateTimeImmutable $day, ?string $time): bool
    {
        if ($time === null) return false;
        $wall = $day->format('Y-m-d') . ' ' . $time;
        return (new DateTimeImmutable($wall, $this->timezone))->format('Y-m-d H:i') === $wall;
    }

    private function firstOccurrenceStart(array $event, array $exceptions = []): ?string
    {
        if ($exceptions !== []) {
            $first = $this->occurrences($event, $this->date('2000-01-01'), $this->date('2199-12-31'), null, $exceptions)[0] ?? null;
            return $first['occurrence_start'] ?? null;
        }
        if ($event['repeat_rule'] === 'none' || $event['repeat_weekend_direction'] === null) return $event['start_date'];

        $anchor = $this->date($event['start_date']);
        $weekday = $event['repeat_weekend_weekday'];
        $holidays = $event['repeat_move_for'] === null ? [] : $this->bankHolidays();
        $from = RepeatSchedule::eligibleWeekday($anchor, false, $weekday, $holidays);
        $to = RepeatSchedule::eligibleWeekday($anchor, true, $weekday, $holidays);
        $first = $this->occurrences($event, $from, $to, $holidays)[0] ?? null;
        if ($first === null) {
            // The first move can leave the supported calendar range.
            $until = RepeatSchedule::eligibleWeekday($this->date($event['repeat_until']), true, $weekday, $holidays);
            $first = $this->occurrences($event, $from, $until, $holidays)[0] ?? null;
        }
        return $first['occurrence_start'] ?? null;
    }

    private function records(DateTimeImmutable $from, DateTimeImmutable $to, bool $deleted, array $holidays, bool $linked = false): array
    {
        $query = $this->db->prepare($this->select() . ' WHERE e.deleted_at IS ' . ($deleted ? 'NOT ' : '') . 'NULL AND ('
            . ' (e.start_date <= ? AND (e.end_date >= ? OR e.repeat_until >= ?)' . ($linked ? ' AND e.linked_rota = 1' : '') . ")
            OR EXISTS (SELECT 1 FROM hub_repeat_exceptions ex WHERE ex.scope_key = 'event_calendar' AND ex.series_id = e.id
                AND ex.series_anchor = '' AND ex.starts_on <= ? AND ex.ends_on >= ?)) ORDER BY e.start_date, e.id");
        [$earliestRepeat, $latestRepeat] = RepeatSchedule::queryBounds($from, $to, 366, $holidays);
        $query->execute([$latestRepeat, $from->format('Y-m-d'), $earliestRepeat, $to->format('Y-m-d'), $from->format('Y-m-d')]);
        return array_map($this->normalise(...), $query->fetchAll());
    }

    private function select(): string
    {
        return "SELECT e.*, COALESCE(c.name,'Uncategorised') AS category_name, COALESCE(c.color,'#E8F4F1') AS color,
            COALESCE(c.text_color,'#174F49') AS text_color, COALESCE(NULLIF(u.display_name,''),u.username,'Former account') AS creator_name
            FROM hub_event_calendar_events e LEFT JOIN hub_event_calendar_categories c ON c.id=e.category_id LEFT JOIN users u ON u.id=e.created_by_user_id";
    }

    private function normalise(array $row): array
    {
        foreach (['id','version'] as $key) $row[$key] = (int) $row[$key];
        foreach (['category_id','created_by_user_id','updated_by_user_id'] as $key) $row[$key] = isset($row[$key]) ? (int) $row[$key] : null;
        foreach (['all_day','linked_rota'] as $key) $row[$key] = (bool) $row[$key];
        foreach (['start_time','end_time'] as $key) $row[$key] = $row[$key] === null ? null : substr($row[$key], 0, 5);
        $row['repeat_weekend_direction'] = $row['repeat_weekend_direction'] ?? null;
        $row['repeat_weekend_weekday'] = isset($row['repeat_weekend_weekday']) ? (int) $row['repeat_weekend_weekday'] : null;
        $row['repeat_move_for'] = $row['repeat_move_for'] ?? null;
        $row['repeat_missing_date_direction'] = $row['repeat_missing_date_direction'] ?? null;
        $row['text_format'] = TextFormatting::eventStyles(empty($row['text_format_json']) ? [] : json_decode($row['text_format_json'], true, 8, JSON_THROW_ON_ERROR));
        // Canonical values make no-op and pre-formatting records compare equally.
        $row['text_format_json'] = json_encode($row['text_format'], JSON_THROW_ON_ERROR);
        return $row;
    }

    private function validate(array $input): array
    {
        $values = [];
        $values['title'] = $this->text($input['title'] ?? '', 200, 'Event title');
        if ($values['title'] === '') throw new InvalidArgumentException('Enter an event title.');
        $values['description'] = $this->text($input['description'] ?? '', 10000, 'Description');
        $values['location'] = $this->text($input['location'] ?? '', 300, 'Location');
        $category = $input['category_id'] ?? null;
        $values['category_id'] = $category === '' || $category === null ? null : filter_var($category, FILTER_VALIDATE_INT);
        if ($values['category_id'] !== null) {
            $q = $this->db->prepare('SELECT id FROM hub_event_calendar_categories WHERE id = ?'); $q->execute([$values['category_id']]);
            if (!$values['category_id'] || !$q->fetch()) throw new InvalidArgumentException('Choose an available category.');
        }
        $start = $this->date($input['start_date'] ?? '');
        $end = $this->date($input['end_date'] ?? '');
        $values['start_date'] = $start->format('Y-m-d');
        $values['end_date'] = $end->format('Y-m-d');
        $span = $start->diff($end);
        if ($span->invert || $span->days > 366) throw new InvalidArgumentException('The end date must be on or after the start, within one year.');
        $values['all_day'] = $this->boolean($input['all_day'] ?? true);
        foreach (['start_time','end_time'] as $key) {
            $time = $this->text($input[$key] ?? '', 8, 'Event time');
            if (!$values['all_day'] && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) throw new InvalidArgumentException('Choose start and end times, or select All day.');
            $values[$key] = $values['all_day'] ? null : $time;
        }
        $values['status'] = $this->text($input['status'] ?? 'confirmed', 20, 'Status');
        if (!in_array($values['status'], ['confirmed','tentative','cancelled'], true)) throw new InvalidArgumentException('Choose a valid event status.');
        $values += $this->repeatSchedule->validate($input, $start, $end);
        if (!$values['all_day']) {
            if (isset($values['repeat_weekend_direction'])) {
                $holidays = $values['repeat_move_for'] === null ? [] : $this->bankHolidays();
                $start = RepeatSchedule::adjustedStart($start, $values, $holidays);
                $end = $start->modify('+' . $span->days . ' days');
            }
            if (!$this->clockTimeExists($start, $values['start_time']) || !$this->clockTimeExists($end, $values['end_time'])) {
                throw new InvalidArgumentException('That clock time does not exist during the daylight-saving change. Choose another time.');
            }
            if ($span->days === 0 && $values['end_time'] <= $values['start_time']) throw new InvalidArgumentException('The event must end after it starts.');
        }
        $values['linked_rota'] = $this->boolean($input['linked_rota'] ?? false);
        $values['text_format_json'] = json_encode(TextFormatting::eventStyles($input['text_format'] ?? []), JSON_THROW_ON_ERROR);
        // Stable order for inserts, updates and comparisons.
        return array_replace(array_fill_keys(self::FIELDS, null), $values);
    }

    private function notifyNewEvent(int $eventId, array $event, int $actorId): void
    {
        if ($this->notifications === null) return;
        $firstDate = $this->firstOccurrenceStart($event + ['id' => $eventId]);
        if ($firstDate === null) return;
        // Observer accounts use a separate layout without a notifications inbox.
        $recipients = $this->db->prepare("SELECT id FROM users WHERE active = 1 AND position <> 'Observer' AND id <> ? ORDER BY id");
        $recipients->execute([$actorId]);
        $link = '/tools/event-calendar?' . http_build_query(['date' => $firstDate, 'event' => $eventId]);
        $when = $this->date($firstDate)->format('D j M Y');
        if (!$event['all_day']) $when .= ' at ' . $event['start_time'];
        foreach ($recipients->fetchAll(PDO::FETCH_COLUMN) as $recipientId) {
            $this->notifications->create(
                (int) $recipientId,
                'event_calendar_created',
                'New Calendar Event',
                $event['title'] . ' · ' . $when,
                $link,
                $actorId
            );
        }
    }

    private function changed(array $actor, bool $rota, string $summary): void
    {
        $this->db->prepare("UPDATE hub_live_revisions SET revision=revision+1, updated_at=CURRENT_TIMESTAMP WHERE channel='event-calendar'")->execute();
        if ($rota) $this->db->prepare('INSERT INTO rota_audit_log (action,staff_id,shift_date,summary,actor_user_id,actor_username) VALUES (?,NULL,NULL,?,?,?)')
            ->execute(['calendar_event_updated', mb_substr($summary,0,500), $actor['id'], $actor['username'] ?? '']);
    }

    private function history(?int $id, string $action, string $summary, array $changes, array $actor): void
    {
        $this->db->prepare('INSERT INTO hub_event_calendar_history (event_id,actor_user_id,action,summary,changes_json) VALUES (?,?,?,?,?)')
            ->execute([$id,$actor['id'],$action,$summary,json_encode($changes,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
    }

    private function range(string $from, string $to): array
    {
        $first = $this->date($from); $last = $this->date($to);
        $span = $first->diff($last);
        if ($span->invert || $span->days > 93) throw new InvalidArgumentException('Choose a calendar range of up to 94 days.');
        return [$first,$last];
    }

    private function date(mixed $value): DateTimeImmutable
    {
        return $this->repeatSchedule->date($value);
    }

    private function text(mixed $value, int $limit, string $label): string
    {
        if ($value === null) return '';
        if (!is_string($value) || str_contains($value,"\0") || mb_strlen($value) > $limit) throw new InvalidArgumentException($label . ' must be text, up to ' . $limit . ' characters.');
        return trim($value);
    }

    private function boolean(mixed $value): bool
    {
        if (!in_array($value,[true,false,0,1,'0','1'],true)) throw new InvalidArgumentException('Choose a valid on/off setting.');
        return (bool) $value;
    }

    private function assertView(array $actor): void
    {
        if (!self::canView($actor)) throw new InvalidArgumentException('You do not have access to the Event Calendar.');
    }

    private function assertManage(array $actor): void
    {
        $this->assertView($actor);
        if (!self::canManage($actor)) throw new InvalidArgumentException('Manage Event Calendar permission is required.');
    }
}

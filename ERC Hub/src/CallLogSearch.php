<?php
declare(strict_types=1);

namespace ERCHub;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** One filter definition for the register, live reloads, API and printed reports. */
final class CallLogSearch
{
    public const FIELDS = [
        'caller_name' => 'Caller Name', 'caller_number' => 'Phone Number',
        'organisation' => 'Organisation', 'caller_email' => 'Email',
        'subject' => 'Subject', 'message' => 'Details & Timeline Notes',
        'outcome' => 'Outcome', 'entered_by' => 'Entered By',
        'owner' => 'Follow-up Owner', 'reference' => 'Call Reference / ID',
    ];

    public static function context(array $input, array $month, DateTimeZone $zone): array
    {
        $read = static function (string $key) use ($input): string {
            if (!isset($input[$key])) return '';
            if (!is_string($input[$key]) || mb_strlen($input[$key]) > 250) throw new InvalidArgumentException('Check the Call Log search filters.');
            return trim($input[$key]);
        };
        $period = $read('call_period') ?: 'month';
        if (!in_array($period, ['month', 'all', 'range'], true)) throw new InvalidArgumentException('Choose a valid Call Log search period.');
        $query = $period !== 'month' ? ['call_period' => $period] : [];
        $clauses = []; $params = []; $chips = [];
        $label = $period === 'all' ? 'All Time' : $month['label'];
        if ($period === 'month') {
            $clauses = ['c.received_at >= ?', 'c.received_at < ?'];
            $params = [$month['start_utc'], $month['end_utc']];
        } elseif ($period === 'range') {
            $dates = [];
            foreach (['from', 'to'] as $bound) {
                $raw = $read('call_' . $bound);
                if ($raw === '') continue;
                $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $raw, $zone);
                if (!$date || $date->format('Y-m-d\TH:i') !== $raw) throw new InvalidArgumentException('Choose valid search dates and times.');
                $dates[$bound] = $date; $query['call_' . $bound] = $raw;
                $clauses[] = 'c.received_at ' . ($bound === 'from' ? '>= ?' : '< ?');
                $params[] = ($bound === 'to' ? $date->modify('+1 minute') : $date)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
            if (!$dates || isset($dates['from'], $dates['to']) && $dates['to'] < $dates['from']) throw new InvalidArgumentException('Choose a start or end date, with the end after the start.');
            $label = isset($dates['from'], $dates['to']) ? $dates['from']->format('j M Y, H:i') . ' – ' . $dates['to']->format('j M Y, H:i')
                : (isset($dates['from']) ? 'From ' . $dates['from']->format('j M Y, H:i') : 'Through ' . $dates['to']->format('j M Y, H:i'));
        }
        if ($period !== 'month') $chips[] = ['label' => 'Period', 'value' => $label];
        foreach (self::FIELDS as $field => $title) {
            $value = $read('find_' . $field);
            if ($value === '') continue;
            $query['find_' . $field] = $value;
            $chips[] = ['label' => $title, 'value' => $value];
            if ($field === 'reference') {
                if (!preg_match('/^(?:CALL-(\d{2})(\d{2})-)?(\d{1,18})$/iD', $value, $match)) throw new InvalidArgumentException('Enter a full call reference or numeric call ID.');
                $clauses[] = 'c.id = ?'; $params[] = (int) $match[3];
                if ($match[1] !== '') {
                    if ((int) $match[2] < 1 || (int) $match[2] > 12) throw new InvalidArgumentException('Check the month in the call reference.');
                    $referenceStart = new DateTimeImmutable('20' . $match[1] . '-' . $match[2] . '-01 00:00:00', $zone);
                    $clauses[] = 'c.received_at >= ? AND c.received_at < ?';
                    $params[] = $referenceStart->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                    $params[] = $referenceStart->modify('+1 month')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                }
                continue;
            }
            $expression = match ($field) {
                'entered_by' => "COALESCE(NULLIF(creator.display_name, ''), creator.username, IF(c.legacy_source_key IS NULL, 'Former user', 'Spreadsheet import'))",
                'owner' => "COALESCE(NULLIF(assignee.display_name, ''), assignee.username, '')",
                default => 'c.' . $field,
            };
            if ($field === 'caller_number') {
                foreach ([' ', '-', '(', ')', '+', '.'] as $part) $expression = "REPLACE($expression, '$part', '')";
                $value = str_replace([' ', '-', '(', ')', '+', '.'], '', $value);
                if ($value === '') throw new InvalidArgumentException('Enter digits or an extension to search by phone number.');
            }
            $like = '%' . strtr(mb_strtolower($value), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $condition = "LOWER(COALESCE($expression, '')) LIKE ? ESCAPE '!'";
            $params[] = $like;
            if ($field === 'message') {
                $condition = "($condition OR EXISTS (SELECT 1 FROM hub_call_log_events search_event WHERE search_event.call_id = c.id AND LOWER(search_event.message) LIKE ? ESCAPE '!'))";
                $params[] = $like;
            }
            $clauses[] = $condition;
        }
        foreach (['status' => 'Status', 'category' => 'Category', 'priority' => 'Priority'] as $field => $title) {
            $value = $read('find_' . $field);
            if ($value === '') continue;
            if ($field === 'status' && !in_array($value, ['open', 'follow_up', 'waiting', 'completed'], true)) throw new InvalidArgumentException('Choose a valid call status.');
            $query['find_' . $field] = $value;
            $chips[] = ['label' => $title, 'value' => $value];
            $clauses[] = 'c.' . $field . ' = ?'; $params[] = $value;
        }
        return ['query' => $query, 'period' => $period, 'label' => $label, 'chips' => $chips,
            'active' => (bool) $query, 'where' => $clauses ? implode(' AND ', $clauses) : '1 = 1', 'params' => $params];
    }
}

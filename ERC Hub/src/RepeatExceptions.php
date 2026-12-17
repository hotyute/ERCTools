<?php

declare(strict_types=1);

namespace ERCHub;

use PDO;

final class RepeatExceptions
{
    public const CALENDAR = 'event_calendar';
    public const ROTA_DAY_NOTES = 'rota_day_notes';

    public function __construct(private readonly PDO $db, private readonly string $scope)
    {
    }

    public static function key(int $id, string $anchor = ''): string
    {
        return "$id:$anchor";
    }

    /** Load exceptions for visible series in batches, including suppressed dates. */
    public function forSeries(array $series): array
    {
        $result = [];
        foreach (array_chunk($series, 200) as $batch) {
            $matches = implode(' OR ', array_fill(0, count($batch), '(series_id = ? AND series_anchor = ?)'));
            $query = $this->db->prepare("SELECT series_id, series_anchor, occurrence_date, starts_on, ends_on, replacement_json
                FROM hub_repeat_exceptions WHERE scope_key = ? AND ($matches)");
            $query->execute([$this->scope, ...array_merge(...$batch)]);
            foreach ($query->fetchAll() as $row) {
                $result[self::key((int) $row['series_id'], $row['series_anchor'])][$row['occurrence_date']] = [
                    'starts_on' => $row['starts_on'],
                    'ends_on' => $row['ends_on'],
                    'fields' => $row['replacement_json'] === null ? null : json_decode($row['replacement_json'], true, 16, JSON_THROW_ON_ERROR),
                ];
            }
        }
        return $result;
    }

    public function forOne(int $id, string $anchor = ''): array
    {
        return $this->forSeries([[$id, $anchor]])[self::key($id, $anchor)] ?? [];
    }

    /** The caller locks the series. Several scheduled dates can share one displayed occurrence. */
    public function replace(int $id, string $anchor, array $dates, string $startsOn, string $endsOn, ?array $fields): void
    {
        $parameters = [$this->scope, $id, $anchor];
        $marks = implode(',', array_fill(0, count($dates), '?'));
        $this->db->prepare("DELETE FROM hub_repeat_exceptions WHERE scope_key = ? AND series_id = ? AND series_anchor = ? AND occurrence_date IN ($marks)")
            ->execute([...$parameters, ...$dates]);
        $insert = $this->db->prepare('INSERT INTO hub_repeat_exceptions
            (scope_key, series_id, series_anchor, occurrence_date, starts_on, ends_on, replacement_json) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($dates as $index => $date) {
            $replacement = $index === 0 && $fields !== null;
            $insert->execute([...$parameters, $date, $replacement ? $startsOn : null, $replacement ? $endsOn : null,
                $replacement ? json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null]);
        }
    }

    public function remove(int $id, ?string $anchor = null): void
    {
        $sql = 'DELETE FROM hub_repeat_exceptions WHERE scope_key = ? AND series_id = ?';
        $params = [$this->scope, $id];
        if ($anchor !== null) {
            $sql .= ' AND series_anchor = ?';
            $params[] = $anchor;
        }
        $this->db->prepare($sql)->execute($params);
    }
}

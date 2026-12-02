<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use Throwable;

final class SopRepository
{
    public const TOPICS = [
        'operations' => 'Operations',
        'systems' => 'Systems & Access',
        'setup' => 'Setup & Recovery',
    ];

    public function __construct(private readonly PDO $db)
    {
    }

    public function catalogue(bool $includeArchived = false): array
    {
        $where = $includeArchived ? '' : ' WHERE archived_at IS NULL';
        $rows = $this->db->query(
            'SELECT id, topic, title, summary, deck_id, slide_id, archived_at FROM hub_sop_procedures'
            . $where . ' ORDER BY COALESCE(sort_order, id), id'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $source = 'https://docs.google.com/presentation/d/' . $row['deck_id'] . '/';
            $slide = $row['slide_id'];
            $target = $slide === null ? '' : '?slide=' . $slide . '#slide=' . $slide;
            $row['id'] = (int) $row['id'];
            $row['url'] = $source . 'edit' . $target;
            $row['preview_url'] = $source . 'preview' . $target;
            unset($row['deck_id'], $row['slide_id']);
        }
        unset($row);
        return $rows;
    }

    public function save(?int $id, array $input, bool $allowArchived = true): void
    {
        $title = self::field($input, 'title');
        $summary = self::field($input, 'summary');
        $topic = self::field($input, 'topic');
        if ($title === '' || mb_strlen($title) > 160) {
            throw new InvalidArgumentException('Enter a title of up to 160 characters.');
        }
        if (mb_strlen($summary) > 500) {
            throw new InvalidArgumentException('Keep the summary to 500 characters or fewer.');
        }
        if (!array_key_exists($topic, self::TOPICS)) {
            throw new InvalidArgumentException('Choose a topic for this procedure.');
        }
        [$deck, $slide] = self::parseSlideLink(self::field($input, 'url'));
        $values = [$topic, $title, $summary, $deck, $slide];
        if ($id === null) {
            $this->db->prepare(
                'INSERT INTO hub_sop_procedures (topic, title, summary, deck_id, slide_id) VALUES (?, ?, ?, ?, ?)'
            )->execute($values);
            return;
        }

        $update = $this->db->prepare(
            'UPDATE hub_sop_procedures SET topic = ?, title = ?, summary = ?, deck_id = ?, slide_id = ? WHERE id = ?'
            . ($allowArchived ? '' : ' AND archived_at IS NULL')
        );
        $update->execute([...$values, $id]);
        if ($update->rowCount() === 0) {
            if (!$allowArchived) {
                $active = $this->db->prepare('SELECT id FROM hub_sop_procedures WHERE id = ? AND archived_at IS NULL');
                $active->execute([$id]);
                if (!$active->fetchColumn()) throw new InvalidArgumentException('Choose an active procedure.');
            } else {
                $this->requireProcedure($id);
            }
        }
    }

    public function setArchived(int $id, bool $archived): void
    {
        $value = $archived ? 'COALESCE(archived_at, CURRENT_TIMESTAMP)' : 'NULL';
        $update = $this->db->prepare("UPDATE hub_sop_procedures SET archived_at = $value WHERE id = ?");
        $update->execute([$id]);
        if ($update->rowCount() === 0) $this->requireProcedure($id);
    }

    public function move(int $id, int $direction): void
    {
        $this->db->beginTransaction();
        try {
            $rows = $this->db->query(
                'SELECT id, COALESCE(sort_order, id) AS rank_key FROM hub_sop_procedures
                 WHERE archived_at IS NULL ORDER BY rank_key, id FOR UPDATE'
            )->fetchAll(PDO::FETCH_ASSOC);
            $index = array_search($id, array_map('intval', array_column($rows, 'id')), true);
            if ($index === false) {
                throw new InvalidArgumentException('Only active procedures can be reordered.');
            }
            $neighbour = $rows[$index + $direction] ?? null;
            if ($neighbour !== null) {
                $update = $this->db->prepare('UPDATE hub_sop_procedures SET sort_order = ? WHERE id = ?');
                $update->execute([$neighbour['rank_key'], $id]);
                $update->execute([$rows[$index]['rank_key'], $neighbour['id']]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function requireProcedure(int $id): void
    {
        $find = $this->db->prepare('SELECT 1 FROM hub_sop_procedures WHERE id = ?');
        $find->execute([$id]);
        if (!$find->fetchColumn()) {
            throw new InvalidArgumentException('This procedure could not be found.');
        }
    }

    private static function field(array $input, string $name): string
    {
        return is_string($input[$name] ?? null) ? trim($input[$name]) : '';
    }

    private static function parseSlideLink(string $url): array
    {
        $parts = parse_url($url);
        if (strlen($url) > 2048 || ($parts['scheme'] ?? null) !== 'https'
            || strcasecmp($parts['host'] ?? '', 'docs.google.com') !== 0
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || !preg_match('#^/presentation/(?:u/\d+/)?d/([A-Za-z0-9_-]{10,128})(?:/(?:edit|view|preview|present))?/?$#D', $parts['path'] ?? '', $matches)) {
            throw new InvalidArgumentException('Enter a Google Slides sharing link from docs.google.com.');
        }
        parse_str($parts['query'] ?? '', $query);
        parse_str($parts['fragment'] ?? '', $fragment);
        $slide = $fragment['slide'] ?? $query['slide'] ?? null;
        if ($slide !== null && (!is_string($slide) || !preg_match('/^[A-Za-z0-9_.-]{1,100}$/D', $slide))) {
            throw new InvalidArgumentException('The slide in that link could not be read. Copy the link from Google Slides again.');
        }
        return [$matches[1], $slide];
    }
}

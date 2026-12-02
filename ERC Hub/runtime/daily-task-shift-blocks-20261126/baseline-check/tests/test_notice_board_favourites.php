<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/NotificationRepository.php';
require dirname(__DIR__) . '/src/NoticeBoardRepository.php';

use ERCHub\NoticeBoardRepository;
use ERCHub\NotificationRepository;

$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query), $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE hub_notice_posts (id INTEGER PRIMARY KEY, kind TEXT NOT NULL, status TEXT NOT NULL)');
$db->exec('CREATE TABLE hub_notice_favourites (notice_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (notice_id, user_id))');
$db->exec("INSERT INTO hub_notice_posts (id, kind, status) VALUES (1, 'standard', 'published'), (2, 'sticky', 'published'), (3, 'standard', 'archived')");
$repo = new NoticeBoardRepository($db, new NotificationRepository($db));

if (!$repo->setFavourite(1, 7, true) || !$repo->setFavourite(1, 7, true)
    || !$repo->setFavourite(1, 8, true)) {
    throw new RuntimeException('Saving a notice favourite failed.');
}
if ((int) $db->query('SELECT COUNT(*) FROM hub_notice_favourites')->fetchColumn() !== 2) {
    throw new RuntimeException('Repeated favourites should be idempotent and personal.');
}
$repo->setFavourite(1, 7, false);
if ((int) $db->query('SELECT user_id FROM hub_notice_favourites')->fetchColumn() !== 8) {
    throw new RuntimeException('Removing one account’s favourite affected another account.');
}
foreach ([2, 3, 99] as $id) {
    try {
        $repo->setFavourite($id, 7, true);
        throw new RuntimeException('An unavailable notice was favourited.');
    } catch (InvalidArgumentException) {
        // Sticky, archived and missing notices cannot be bookmarked as standard posts.
    }
}

echo "Notice Board favourites checks passed.\n";

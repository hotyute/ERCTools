<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/NotificationRepository.php';
require dirname(__DIR__) . '/src/NoticeBoardRepository.php';

use ERCHub\NoticeBoardRepository;
use ERCHub\NotificationRepository;

$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query);
        $query = str_replace(' FOR UPDATE', '', $query);
        return parent::prepare($query, $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE hub_notice_taxonomy (id INTEGER PRIMARY KEY, config_json TEXT NOT NULL, updated_by_user_id INTEGER)');
$db->exec('CREATE TABLE hub_notice_posts (id INTEGER PRIMARY KEY, category TEXT NOT NULL)');
$db->exec('CREATE TABLE hub_site_edit_audit (action TEXT, target_key TEXT, previous_value TEXT, new_value TEXT, actor_user_id INTEGER, actor_username TEXT)');
$db->exec("INSERT INTO hub_notice_posts (id, category) VALUES (1, 'General'), (2, 'Safety'), (3, 'Operations')");

$notices = new NoticeBoardRepository($db, new NotificationRepository($db));
$before = $notices->taxonomy();
if (count($before['categories']) !== 6 || count($before['priorities']) !== 3) {
    throw new RuntimeException('Notice Board defaults are incomplete.');
}
$categories = array_values(array_filter($before['categories'], static fn (array $item): bool => $item['name'] !== 'Safety'));
foreach ($categories as &$category) {
    $category['original_name'] = $category['name'];
    if ($category['name'] === 'General') $category['name'] = 'Company';
}
unset($category);
$operations = $categories[1];
array_splice($categories, 1, 1);
array_unshift($categories, $operations);
$priorities = $before['priorities'];
$priorities[2]['name'] = 'Critical';
$priorities[2]['background'] = '#8B1C68';
$priorities[2]['text'] = '#FFFFFF';
$priorities[2]['accent'] = '#9E3582';
$actor = ['id' => 7, 'username' => 'admin', 'can_manage_notices' => true];
$after = $notices->saveTaxonomy([
    'expected_version' => $before['version'], 'categories' => $categories, 'priorities' => $priorities,
], $actor);
$postedCategories = $db->query('SELECT category FROM hub_notice_posts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
if ($postedCategories !== ['Company', 'Operations', 'Operations']) {
    throw new RuntimeException('Renamed or removed categories did not preserve and reassign existing notices.');
}
if ($after['categories'][0]['name'] !== 'Operations' || $after['priorities'][2]['name'] !== 'Critical'
    || $after['priorities'][2]['background'] !== '#8B1C68') {
    throw new RuntimeException('Notice Board taxonomy settings were not persisted.');
}
if ((int) $db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn() !== 1) {
    throw new RuntimeException('The taxonomy change was not audited once.');
}
try {
    $notices->saveTaxonomy(['expected_version' => $before['version'], 'categories' => $categories, 'priorities' => $priorities], $actor);
    throw new RuntimeException('A stale settings save was accepted.');
} catch (InvalidArgumentException $error) {
    if (!str_contains($error->getMessage(), 'changed while you were editing')) throw $error;
}
try {
    $notices->saveTaxonomy(['expected_version' => $after['version'], 'categories' => $categories, 'priorities' => $priorities], ['id' => 8]);
    throw new RuntimeException('An unauthorised settings save was accepted.');
} catch (InvalidArgumentException $error) {
    if (!str_contains($error->getMessage(), 'permission')) throw $error;
}

echo "Notice Board taxonomy checks passed.\n";

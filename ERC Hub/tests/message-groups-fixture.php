<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server') exit(1);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/assets/')) return false;
define('ERC_MESSAGE_REPOSITORY_TEST_LIBRARY', true);
require __DIR__ . '/test_private_message_recipients.php';
$file = getenv('ERC_GROUP_TEST_DB');
if (!$file) throw new RuntimeException('An isolated test database is required.');
$db = new MessageTestDatabase('sqlite:' . $file);
$db->exec("UPDATE users SET position = 'Administrator' WHERE id = 1");
$db->exec('CREATE TABLE IF NOT EXISTS fixture_group_policy (id INTEGER PRIMARY KEY, enabled INTEGER)');
$db->exec('INSERT OR IGNORE INTO fixture_group_policy VALUES (1, ' . (getenv('ERC_GROUP_APPROVAL') === '1' ? '1' : '0') . ')');
$repo = new ERCHub\MessageRepository($db, new ERCHub\NotificationRepository($db), ['groups_on_approval' => (bool) $db->query('SELECT enabled FROM fixture_group_policy WHERE id = 1')->fetchColumn()]);
$id = (int) ($_SERVER['HTTP_X_TEST_USER'] ?? 1);
$user = $db->query('SELECT * FROM users WHERE id = ' . $id)->fetch();
if (!$user) throw new RuntimeException('Unknown test user.');
$user['observer_modules'] = ['messages'];
$user['observer_message_actions'] = [];
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$input = $post ? (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') ? $_POST : json_decode(file_get_contents('php://input'), true)) : [];
if (str_starts_with($path, '/api/')) {
    header('Content-Type: application/json');
    try {
        if ($path === '/api/test/groups-on-approval' && $post && $id === 1) {
            $db->prepare('UPDATE fixture_group_policy SET enabled = ? WHERE id = 1')->execute([!empty($input['enabled']) ? 1 : 0]);
            echo json_encode(['ok'=>true]);
            return;
        }
        $result = match (true) {
            $path === '/api/messages/presence' => ['data'=>[]],
            $path === '/api/messages/admin/groups' && !$post => ['data'=>$repo->groupsForAdmin($user)],
            preg_match('#^/api/messages/admin/groups/(\d+)$#', $path, $m) === 1 && $post => $repo->moderateGroup((int)$m[1], $input, $user),
            preg_match('#^/api/messages/group-requests/(\d+)/(approve|reject)$#', $path, $m) === 1 => $repo->reviewGroupRequest((int)$m[1], $m[2], $user),
            $path === '/api/messages' && !$post => ['data'=>$repo->overview($id, $user['position'] !== 'Observer')],
            $path === '/api/messages' && $post => ($input['mode'] ?? '') === 'group'
                ? $repo->startGroup($id, $input['recipient_user_ids'], $input['group_name'], $input['message'], $user)
                : $repo->startMany($id, $input['recipient_user_ids'], $input['message'], $user),
            preg_match('#^/api/messages/(\d+)/group$#', $path, $m) === 1 => $repo->updateGroup((int)$m[1], $id, $input, $user),
            preg_match('#^/api/messages/(\d+)/selection/(forward|delete)$#', $path, $m) === 1 => $repo->applySelection((int)$m[1], $m[2], $input, $user),
            preg_match('#^/api/messages/(\d+)/messages/(\d+)/edit$#', $path, $m) === 1 => $repo->editMessage((int)$m[1], (int)$m[2], $id, $input['message']),
            preg_match('#^/api/messages/(\d+)/messages/(\d+)/delete$#', $path, $m) === 1 => $repo->deleteMessage((int)$m[1], (int)$m[2], $id),
            preg_match('#^/api/messages/(\d+)/messages/(\d+)/like$#', $path, $m) === 1 => $repo->setLike((int)$m[1], (int)$m[2], $id, (bool)$input['liked']),
            preg_match('#^/api/messages/(\d+)/messages/(\d+)/forward$#', $path, $m) === 1 => $repo->forward((int)$m[1], (int)$m[2], $id, $input['recipient_user_ids'], $input['conversation_ids'], $user),
            preg_match('#^/api/messages/(\d+)/read$#', $path, $m) === 1 => $repo->markRead((int)$m[1], $id),
            preg_match('#^/api/messages/(\d+)/typing$#', $path, $m) === 1 => $repo->setTyping((int)$m[1], $id, (bool)$input['is_typing']),
            preg_match('#^/api/messages/(\d+)/presence$#', $path, $m) === 1 => $repo->setViewing((int)$m[1], $id, (bool)$input['is_viewing']),
            preg_match('#^/api/messages/(\d+)$#', $path, $m) === 1 => $post
                ? $repo->reply((int)$m[1], $id, $input['message'], (int)($input['reply_to_message_id'] ?? 0) ?: null, $user)
                : ['data'=>$repo->conversation((int)$m[1],$id)],
            default => throw new InvalidArgumentException('Unknown test endpoint: ' . $path),
        };
        echo json_encode(['ok'=>true]+$result);
    } catch (Throwable $e) { http_response_code(422); echo json_encode(['ok'=>false,'error'=>$e->getMessage()]); }
    return;
}
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $v): string { return $v; }
function hub_avatar_style(array $person): string { return ''; }
function hub_initials(array $person): string { return strtoupper(substr($person['display_name'] ?? 'T',0,2)); }
$messageData = $repo->overview($id, $user['position'] !== 'Observer');
$initialConversationId = (int) ($_GET['conversation'] ?? 0);
$messageLiveChannel = 'messages-'.$id;
$liveRevision = 1;
?><!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/app.css"></head><body>
<?php require dirname(__DIR__) . '/views/messages.php'; ?>
<script src="/assets/app.js"></script><script src="/assets/link-previews.js"></script><script src="/assets/messages.js"></script></body></html>

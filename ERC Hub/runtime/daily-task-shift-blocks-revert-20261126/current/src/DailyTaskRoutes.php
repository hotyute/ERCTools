<?php

declare(strict_types=1);

function hub_daily_task_api(string $path, string $method, array $actor): never
{
    try {
        $tasks = hub_daily_tasks();
        if ($path === '/api/daily-tasks' && $method === 'GET') {
            $data = $tasks->board($actor, $_GET['date'] ?? null, $_GET['view'] ?? 'mine', $_GET['layout'] ?? 'day');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if ($method === 'POST') {
            $input = hub_json_input();
            if ($path === '/api/daily-tasks/complete') {
                $tasks->complete($input, $actor);
                hub_json(['ok' => true]);
            }
            if ($path === '/api/daily-tasks/skip') {
                $tasks->skip($input, $actor);
                hub_json(['ok' => true]);
            }
            if ($path === '/api/daily-tasks/shift-blocks/reassign') {
                $tasks->reassignBlockTask($input, $actor);
                hub_json(['ok' => true]);
            }
            if ($path === '/api/daily-tasks/tasks/assign') {
                $tasks->assignTasks($input, $actor);
                hub_json(['ok' => true], 201);
            }
            if (preg_match('#^/api/daily-tasks/tasks(?:/([1-9]\d*))?$#D', $path, $match)) {
                $id = isset($match[1]) ? (int) $match[1] : null;
                $tasks->saveTask($id, $input, $actor);
                hub_json(['ok' => true], $id === null ? 201 : 200);
            }
            if (preg_match('#^/api/daily-tasks/tasks/([1-9]\d*)/cancel$#D', $path, $match)) {
                $tasks->cancelTask((int) $match[1], $input, $actor);
                hub_json(['ok' => true]);
            }
            if (preg_match('#^/api/daily-tasks/tasks/([1-9]\d*)/discrepancy$#D', $path, $match)) {
                $tasks->flagDiscrepancy((int) $match[1], $input, $actor);
                hub_json(['ok' => true]);
            }
            if (preg_match('#^/api/daily-tasks/rules(?:/([1-9]\d*))?$#D', $path, $match)) {
                $id = isset($match[1]) ? (int) $match[1] : null;
                $tasks->saveRule($id, $input, $actor);
                hub_json(['ok' => true], $id === null ? 201 : 200);
            }
            if (preg_match('#^/api/daily-tasks/rules/([1-9]\d*)/stop$#D', $path, $match)) {
                $tasks->stopRule((int) $match[1], $input, $actor);
                hub_json(['ok' => true]);
            }
        }
        hub_json(['ok' => false, 'error' => 'Daily Tasks route not found.'], 404);
    } catch (RuntimeException $error) {
        if (in_array($error->getCode(), [403, 404, 409], true)) {
            hub_json(['ok' => false, 'error' => $error->getMessage()], $error->getCode());
        }
        if ((string) $error->getCode() === '40001') {
            hub_json(['ok' => false, 'error' => 'The shift changed while saving. Refresh and try again.'], 409);
        }
        throw $error;
    }
}

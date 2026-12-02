<?php
declare(strict_types=1);

// Black-box API regression checks against a disposable server and database.
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "This PHP interpreter needs pdo_sqlite. Use the Compose test command from README.\n");
    exit(1);
}
$directory = sys_get_temp_dir() . '/project-desk-test-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$socket) {
    throw new RuntimeException($errstr);
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$base = 'http://' . $address;
$environment = getenv();
$environment['DB_PATH'] = $directory . '/test.sqlite';
$environment['SEED_NOW'] = '2026-11-11T08:00:00Z';
$process = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/../router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $directory . '/server.log', 'a'], 2 => ['file', $directory . '/server.log', 'a']],
    $pipes, dirname(__DIR__, 2), $environment);
if (!is_resource($process)) {
    throw new RuntimeException('Cannot start test server');
}
fclose($pipes[0]);
$count = 0;
$exitStatus = 0;

function request(string $method, string $path, mixed $body = null, int $user = 1): array
{
    global $base;
    $options = ['http' => [
        'method' => $method, 'ignore_errors' => true, 'timeout' => 5,
        'header' => "Content-Type: application/json\r\nX-Demo-User: $user\r\n",
    ]];
    if ($body !== null) {
        $options['http']['content'] = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR);
    }
    $raw = file_get_contents($base . $path, false, stream_context_create($options));
    preg_match('/\s(\d{3})\s/', $http_response_header[0], $match);
    return [(int) $match[1], json_decode($raw, true, 512, JSON_THROW_ON_ERROR)];
}

function check(bool $condition, string $message): void
{
    global $count;
    ++$count;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

try {
    $ready = false;
    for ($attempt = 0; $attempt < 50; ++$attempt) {
        if (@file_get_contents($base . '/api/health') !== false) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    check($ready, 'server starts with fresh SQLite');
    [$status, $response] = request('GET', '/api/context');
    check($status === 200 && $response['data']['user']['id'] === 1, 'default persona is Anna');
    check($response['data']['seeded_at'] === '2026-11-11T08:00:00Z', 'seed clock can be reproduced');
    [$status, $response] = request('GET', '/api/projects');
    check($status === 200 && array_column($response['data'], 'id') === [1, 2, 3, 4], 'Anna sees only her projects');
    check($response['data'][3]['archived'] === true, 'archive marker is boolean');
    [$status, $response] = request('GET', '/api/projects', null, 2);
    check(array_column($response['data'], 'id') === [1, 2, 4], 'Boris has different membership');
    [$status, $response] = request('GET', '/api/projects', null, 3);
    check(array_column($response['data'], 'id') === [1, 3, 5], 'Vera can see her separate project');
    check(request('GET', '/api/projects', null, 999)[0] === 401, 'unknown persona rejected');
    check(request('GET', '/api/projects/5/tasks')[0] === 404, 'hidden project is not disclosed');
    check(request('GET', '/api/tasks/11')[0] === 404, 'hidden task is not disclosed');
    check(request('PATCH', '/api/tasks/11', ['title' => 'Forbidden', 'version' => 1])[0] === 404, 'hidden task cannot be edited');
    check(request('POST', '/api/tasks/11/comments', ['body' => 'Forbidden'])[0] === 404, 'hidden task cannot receive comments');
    check(request('POST', '/api/projects/5/tasks', ['title' => 'Forbidden'])[0] === 404, 'hidden project cannot receive tasks');
    [$status, $response] = request('GET', '/api/tasks/1');
    check($status === 200 && count($response['data']['comments']) === 2, 'task detail includes discussion');
    check($response['data']['due_at'] === '2026-11-12T08:00:00Z', 'deadline relative to initial seed');
    check(request('POST', '/api/projects/4/tasks', ['title' => 'No'])[0] === 409, 'archive rejects task creation');
    check(request('PATCH', '/api/tasks/10', ['title' => 'No', 'version' => 1])[0] === 409, 'archive rejects task edits');
    [$status, $archivedBefore] = request('GET', '/api/tasks/10');
    check($status === 200 && count($archivedBefore['data']['comments']) === 1, 'archived task discussion is readable');
    check(request('POST', '/api/tasks/10/comments', ['body' => 'No'])[0] === 409, 'archive rejects comments');
    [$status, $archivedAfter] = request('GET', '/api/tasks/10');
    check(count($archivedAfter['data']['comments']) === count($archivedBefore['data']['comments']), 'archived project gains no comment');
    check(request('POST', '/api/projects/1/tasks', ['title' => '  '])[0] === 422, 'empty title rejected');
    check(request('POST', '/api/projects/2/tasks', ['title' => 'Bad member', 'assignee_id' => 3])[0] === 422, 'assignee must be a project member');
    check(request('POST', '/api/projects/1/tasks', ['title' => 'Bad date', 'due_at' => '2026-02-31T00:00:00Z'])[0] === 422, 'impossible date rejected');
    check(request('POST', '/api/projects/1/tasks', ['title' => 'Bad status', 'status' => 'unknown'])[0] === 422, 'invalid status rejected');
    check(request('POST', '/api/projects/1/tasks', ['title' => 'Extra field', 'project_id' => 5])[0] === 422, 'cannot move task through extra field');
    check(request('POST', '/api/projects/1/tasks', '{broken')[0] === 400, 'malformed JSON returns 400');
    check(request('POST', '/api/projects/1/tasks', '[]')[0] === 400, 'body must be an object');
    check(request('POST', '/api/projects/1/tasks', str_repeat('x', 33000))[0] === 413, 'oversized body rejected');

    // Attention summary: one list across the user's active projects.
    $byId = static function (array $items): array {
        $map = [];
        foreach ($items as $item) {
            $map[$item['task_id']] = $item;
        }
        return $map;
    };
    check(request('GET', '/api/attention', null, 999)[0] === 401, 'attention rejects unknown persona');
    [$status, $summary] = request('GET', '/api/attention');
    $ids = array_column($summary['data'], 'task_id');
    check($status === 200 && array_diff(array_column($summary['data'], 'project_id'), [1, 2, 3]) === [], 'Anna attention covers only her active projects');
    check(in_array(1, $ids, true) && in_array(7, $ids, true), 'attention lists blocked and unassigned tasks');
    check(!in_array(3, $ids, true) && !in_array(9, $ids, true), 'done tasks are not in attention');
    check(!in_array(10, $ids, true), 'archived project tasks are not in attention');
    check(!in_array(11, $ids, true), 'foreign project tasks are not disclosed');
    check(count($ids) === count(array_unique($ids)), 'each task appears exactly once');
    $items = $byId($summary['data']);
    check($items[5]['reasons'] === ['blocked', 'overdue'], 'blocked overdue task has both reasons only');
    check($items[7]['reasons'] === ['unassigned'], 'task without assignee and due date has unassigned only');
    $blockedSeen = false;
    $ordering = true;
    foreach ($summary['data'] as $item) {
        if (!in_array('blocked', $item['reasons'], true)) {
            $blockedSeen = true;
        } elseif ($blockedSeen) {
            $ordering = false;
        }
    }
    check($ordering, 'blocked items come before the rest');
    [, $again] = request('GET', '/api/attention');
    check(array_column($again['data'], 'task_id') === $ids, 'attention order is deterministic');
    check($items[1]['last_comment']['body'] === 'Клиент может прислать пример завтра утром.', 'attention keeps latest comment body');
    check($items[1]['last_comment']['author'] === 'Вера · аналитик', 'attention keeps latest comment author');
    check($items[1]['last_comment']['created_at'] === '2026-11-11T04:00:00Z', 'attention keeps latest comment time');
    [, $withoutComment] = request('POST', '/api/projects/2/tasks', ['title' => 'Без обсуждения', 'status' => 'blocked', 'assignee_id' => 2]);
    [, $noComment] = request('GET', '/api/attention');
    check(isset($byId($noComment['data'])[$withoutComment['data']['id']]), 'new blocked task appears in attention');
    check($byId($noComment['data'])[$withoutComment['data']['id']]['last_comment'] === null, 'task without comments has null last_comment');
    [, $beforeAttention] = request('GET', '/api/tasks/5');
    request('GET', '/api/attention');
    [, $afterAttention] = request('GET', '/api/tasks/5');
    check($afterAttention['data']['version'] === $beforeAttention['data']['version']
        && $afterAttention['data']['updated_at'] === $beforeAttention['data']['updated_at'], 'attention does not change task version or updated_at');
    check(request('POST', '/api/tasks/5/comments', ['body' => 'Новый ответ по доступу'], 2)[0] === 201, 'new comment for attention is stored');
    [, $refreshed] = request('GET', '/api/attention');
    $refreshedItems = $byId($refreshed['data']);
    check($refreshedItems[5]['last_comment']['body'] === 'Новый ответ по доступу'
        && $refreshedItems[5]['last_comment']['author'] === 'Борис · разработчик', 'attention reflects a new comment');
    check($refreshedItems[5]['reasons'] === ['blocked', 'overdue'], 'new comment leaves task reasons unchanged');
    [, $veraSummary] = request('GET', '/api/attention', null, 3);
    $veraIteration = array_column($veraSummary['data'], 'task_id');
    check(in_array(11, $veraIteration, true) && !in_array(5, $veraIteration, true), 'Vera sees her project tasks, not project 2');

    [$status, $response] = request('POST', '/api/projects/1/tasks', [
        'title' => 'Проверка сохранения', 'description' => 'Текст с <b>разметкой</b>',
        'assignee_id' => 2, 'due_at' => '2026-12-01T09:30:00Z',
    ]);
    $task = $response['data'];
    check($status === 201 && $task['id'] > 12 && $task['status'] === 'open', 'create task with defaults');
    check(request('PATCH', '/api/tasks/' . $task['id'], ['title' => 'New'])[0] === 422, 'edit requires version');
    [$status, $response] = request('PATCH', '/api/tasks/' . $task['id'], ['status' => 'done', 'assignee_id' => null, 'due_at' => null, 'version' => 1]);
    check($status === 200 && $response['data']['version'] === 2 && $response['data']['due_at'] === null, 'edit fields and increment version');
    check(request('PATCH', '/api/tasks/' . $task['id'], ['title' => 'Stale', 'version' => 1])[0] === 409, 'stale write does not overwrite newer data');
    check(request('POST', '/api/tasks/' . $task['id'] . '/comments', ['body' => ' '])[0] === 422, 'empty comment rejected');
    [$status, $beforeComment] = request('GET', '/api/tasks/' . $task['id']);
    check(request('POST', '/api/tasks/' . $task['id'] . '/comments', ['body' => str_repeat('x', 5001)])[0] === 422, 'overlong comment rejected');
    [$status, $afterReject] = request('GET', '/api/tasks/' . $task['id']);
    check(count($afterReject['data']['comments']) === count($beforeComment['data']['comments']), 'rejected comment is not stored');
    check(request('POST', '/api/tasks/1/comments', ['body' => '  ' . str_repeat('x', 5000) . '  '])[0] === 201, 'comment limit counts trimmed bytes');
    [$status, $response] = request('POST', '/api/tasks/' . $task['id'] . '/comments', ['body' => '<script>window.pwned=1</script>'], 2);
    check($status === 201 && $response['data']['author'] === 'Борис · разработчик', 'comment records acting user');
    [$status, $response] = request('GET', '/api/tasks/' . $task['id']);
    check($response['data']['status'] === 'done' && count($response['data']['comments']) === 1, 'changes persist across requests');
    check($response['data']['comments'][0]['body'] === '<script>window.pwned=1</script>', 'comment content retained as plain data');
    check($response['data']['version'] === $beforeComment['data']['version'] && $response['data']['updated_at'] === $beforeComment['data']['updated_at'], 'comment leaves task version untouched');
    [$status, $response] = request('GET', '/api/projects/1/tasks');
    check(count($response['data']) === 6, 'initialization does not duplicate or reset data');
    check(request('GET', '/api/tasks/9999')[0] === 404, 'missing task returns 404');
    check(request('GET', '/api/unknown')[0] === 404, 'unknown route returns 404');
    echo "PASS: $count API checks\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL . file_get_contents($directory . '/server.log'));
    $exitStatus = 1;
} finally {
    proc_terminate($process);
    proc_close($process);
    foreach (glob($directory . '/*') as $file) {
        unlink($file);
    }
    rmdir($directory);
}

exit($exitStatus);

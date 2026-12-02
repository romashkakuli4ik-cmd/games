<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Если открыть ссылку в браузере — покажет, что сервер работает
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['status' => 'ok', 'message' => 'Snake server is running!']);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!$data || empty($data['id'])) {
    http_response_code(400);
    echo json_encode(['error' => 'Bad request']);
    exit;
}

$room = preg_replace('/[^a-zA-Z0-9_-]/', '', $data['room'] ?? 'main');
if ($room === '') $room = 'main';

$id = preg_replace('/[^a-zA-Z0-9_-]/', '', $data['id']);
$now = microtime(true);
$gridSize = 34;

$file = sys_get_temp_dir() . '/snake_arena_' . $room . '.json';
$fp = fopen($file, 'c+');
if (!$fp) {
    http_response_code(500);
    echo json_encode(['error' => 'Storage error']);
    exit;
}

flock($fp, LOCK_EX);
$content = stream_get_contents($fp);
$state = $content ? json_decode($content, true) : null;

if (!is_array($state)) {
    $state = ['players' => [], 'foods' => [], 'bonuses' => [], 'kills' => []];
}

// Удаляем вышедших игроков (> 4 сек без запросов) и старые события
foreach ($state['players'] as $pid => $p) {
    if ($now - ($p['ts'] ?? 0) > 4.0) {
        unset($state['players'][$pid]);
    }
}
$state['bonuses'] = array_values(array_filter($state['bonuses'], function ($b) use ($now) {
    return ($b[3] ?? 0) > $now;
}));
$state['kills'] = array_values(array_filter($state['kills'], function ($k) use ($now) {
    return ($now - ($k['ts'] ?? 0)) < 3.0;
}));

// Обновляем данные текущего игрока
$state['players'][$id] = [
    'name'     => mb_substr(trim($data['name'] ?? 'Игрок'), 0, 12),
    'alive'    => !empty($data['alive']),
    'snake'    => $data['snake'] ?? [],
    'dir'      => $data['dir'] ?? ['x' => 1, 'y' => 0],
    'score'    => (int)($data['score'] ?? 0),
    'shield'   => !empty($data['shield']),
    'ghost'    => !empty($data['ghost']),
    'interval' => (int)($data['interval'] ?? 86),
    'ts'       => $now
];

// Обрабатываем события от игрока (съел еду, взял бонус, подрезал соперника)
$events = $data['events'] ?? [];
foreach ($events as $ev) {
    $type = $ev['t'] ?? '';
    if ($type === 'eat_food') {
        $ex = (int)($ev['x'] ?? -1);
        $ey = (int)($ev['y'] ?? -1);
        $state['foods'] = array_values(array_filter($state['foods'], function ($f) use ($ex, $ey) {
            return !($f[0] === $ex && $f[1] === $ey);
        }));
    } elseif ($type === 'eat_bonus') {
        $bx = (int)($ev['x'] ?? -1);
        $by = (int)($ev['y'] ?? -1);
        $state['bonuses'] = array_values(array_filter($state['bonuses'], function ($b) use ($bx, $by) {
            return !($b[0] === $bx && $b[1] === $by);
        }));
    } elseif ($type === 'spawn_food' && !empty($ev['items'])) {
        foreach ($ev['items'] as $item) {
            if (count($state['foods']) < 15) {
                $state['foods'][] = [(int)$item[0], (int)$item[1]];
            }
        }
    } elseif ($type === 'spawn_bonus' && !empty($ev['items'])) {
        foreach ($ev['items'] as $item) {
            if (count($state['bonuses']) < 6) {
                $remSec = max(1.0, ((int)($item[3] ?? 10000)) / 1000.0);
                $state['bonuses'][] = [(int)$item[0], (int)$item[1], (string)$item[2], $now + $remSec];
            }
        }
    } elseif ($type === 'kill' && !empty($ev['target'])) {
        $state['kills'][] = ['target' => (string)$ev['target'], 'from' => $id, 'ts' => $now];
    }
}

// Сервер сам поддерживает минимум 5 единиц еды на сетке
while (count($state['foods']) < 5) {
    $rx = random_int(1, $gridSize - 2);
    $ry = random_int(1, $gridSize - 2);
    $state['foods'][] = [$rx, $ry];
}

// Забираем фраги, адресованные этому игроку
$myKills = [];
$remainingKills = [];
foreach ($state['kills'] as $k) {
    if ($k['target'] === $id) {
        $myKills[] = $k['from'];
    } else {
        $remainingKills[] = $k;
    }
}
$state['kills'] = $remainingKills;

// Сохраняем состояние комнаты
ftruncate($fp, 0);
rewind($fp);
fwrite($fp, json_encode($state));
fflush($fp);
flock($fp, LOCK_UN);
fclose($fp);

// Формируем ответ для приложения
$otherPlayers = [];
foreach ($state['players'] as $pid => $p) {
    if ($pid !== $id) {
        unset($p['ts']);
        $otherPlayers[$pid] = $p;
    }
}

$outBonuses = [];
foreach ($state['bonuses'] as $b) {
    $remMs = max(500, (int)round(($b[3] - $now) * 1000));
    $outBonuses[] = [$b[0], $b[1], $b[2], $remMs];
}

echo json_encode([
    'ok'      => true,
    'players' => $otherPlayers,
    'foods'   => $state['foods'],
    'bonuses' => $outBonuses,
    'kills'   => $myKills
]);

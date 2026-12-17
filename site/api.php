<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

security_headers();
$user = current_user();
if (!$user) json_out(['error' => 'login'], 401);
if ((int)$user['must_change_password'] === 1) json_out(['error' => 'password'], 403);

$uid = (int)$user['id'];
$pdo = db();
$a = (string)($_GET['a'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($a === 'init') {
        $qs = $pdo->query('SELECT id, topic_id, text, answer_a, answer_b, answer_c, answer_d FROM questions ORDER BY id')->fetchAll();
        $st = $pdo->prepare('SELECT question_id, box, last_wrong, seen_count FROM progress WHERE user_id = ?');
        $st->execute([$uid]);
        $prog = [];
        foreach ($st as $r) $prog[$r['question_id']] = ['b' => (int)$r['box'], 'w' => (bool)$r['last_wrong'], 'c' => (int)$r['seen_count']];
        $topics = [];
        foreach (TOPICS as $id => [$name, $from, $to]) $topics[] = ['id' => $id, 'name' => $name, 'from' => $from, 'to' => $to];
        json_out([
            'questions' => array_map(fn($q) => ['n' => (int)$q['id'], 't' => (int)$q['topic_id'], 'q' => $q['text'],
                'a' => [$q['answer_a'], $q['answer_b'], $q['answer_c'], $q['answer_d']]], $qs),
            'topics'   => $topics,
            'progress' => (object)$prog,
            'csrf'     => csrf_token(),
        ]);
    }
    if ($a === 'exams') {
        $st = $pdo->prepare('SELECT id, total, correct, finished_at FROM exams WHERE user_id = ? ORDER BY finished_at DESC LIMIT 20');
        $st->execute([$uid]);
        json_out(['exams' => array_map(fn($e) => [
            'id' => (int)$e['id'], 'total' => (int)$e['total'], 'correct' => (int)$e['correct'],
            'at' => gmdate('c', strtotime($e['finished_at'] . ' UTC'))], $st->fetchAll())]);
    }
    json_out(['error' => 'unknown'], 400);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'method'], 405);
csrf_check($_SERVER['HTTP_X_CSRF'] ?? null);
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];

$valid = fn($n) => is_int($n) && $n >= 1 && $n <= 999;
$letter = fn($c) => is_string($c) && in_array($c, ['A', 'B', 'C', 'D'], true) ? $c : null;

function record(PDO $pdo, int $uid, int $n, ?string $chosen, string $mode, ?int $examId): array
{
    $ok = $chosen === 'A' ? 1 : 0;
    $pdo->prepare('INSERT INTO answers (user_id, question_id, chosen, correct, mode, exam_id) VALUES (?,?,?,?,?,?)')
        ->execute([$uid, $n, $chosen, $ok, $mode, $examId]);
    $pdo->prepare('INSERT INTO progress (user_id, question_id, box, last_wrong, seen_count, correct_count, wrong_count)
        VALUES (?, ?, ?, ?, 1, ?, ?)
        ON DUPLICATE KEY UPDATE box = IF(?, LEAST(box + 1, 5), 0), last_wrong = ?,
          seen_count = seen_count + 1, correct_count = correct_count + ?, wrong_count = wrong_count + ?')
        ->execute([$uid, $n, $ok, 1 - $ok, $ok, 1 - $ok, $ok, 1 - $ok, $ok, 1 - $ok]);
    $st = $pdo->prepare('SELECT box, last_wrong, seen_count FROM progress WHERE user_id = ? AND question_id = ?');
    $st->execute([$uid, $n]);
    $r = $st->fetch();
    return ['b' => (int)$r['box'], 'w' => (bool)$r['last_wrong'], 'c' => (int)$r['seen_count']];
}

try {
    if ($a === 'answer') {
        $n = $in['n'] ?? null;
        $mode = in_array($in['mode'] ?? '', ['practice', 'cards'], true) ? $in['mode'] : null;
        if (!$valid($n) || !$mode || $letter($in['chosen'] ?? null) === null) json_out(['error' => 'input'], 400);
        $pdo->beginTransaction();
        $p = record($pdo, $uid, $n, $in['chosen'], $mode, null);
        $pdo->commit();
        json_out(['ok' => true, 'p' => $p]);
    }

    if ($a === 'exam') {
        $items = $in['items'] ?? null;
        if (!is_array($items) || !$items || count($items) > 300) json_out(['error' => 'input'], 400);
        foreach ($items as $it) if (!$valid($it['n'] ?? null)) json_out(['error' => 'input'], 400);
        $correct = count(array_filter($items, fn($it) => ($it['chosen'] ?? null) === 'A'));
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO exams (user_id, total, correct) VALUES (?,?,?)')->execute([$uid, count($items), $correct]);
        $examId = (int)$pdo->lastInsertId();
        $prog = [];
        foreach ($items as $it) $prog[$it['n']] = record($pdo, $uid, $it['n'], $letter($it['chosen'] ?? null), 'exam', $examId);
        $pdo->commit();
        json_out(['ok' => true, 'total' => count($items), 'correct' => $correct, 'progress' => (object)$prog]);
    }

    if ($a === 'reset') {
        $pdo->prepare('DELETE FROM progress WHERE user_id = ?')->execute([$uid]);
        json_out(['ok' => true]);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('BZF api: ' . $e->getMessage());
    json_out(['error' => 'server'], 500);
}

json_out(['error' => 'unknown'], 400);

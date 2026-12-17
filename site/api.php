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

const UUID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
const OFFICIAL_COUNT = 100;   // Prüfungssimulation: 100 Fragen
const OFFICIAL_PASS  = 75;    // bestanden ab 75 richtigen Antworten
const OFFICIAL_SECONDS = 3600; // 60 Minuten

function progress_row(PDO $pdo, int $uid, int $n): array
{
    $st = $pdo->prepare('SELECT box, last_wrong, seen_count FROM progress WHERE user_id = ? AND question_id = ?');
    $st->execute([$uid, $n]);
    $r = $st->fetch() ?: ['box' => 0, 'last_wrong' => 0, 'seen_count' => 0];
    return ['b' => (int)$r['box'], 'w' => (bool)$r['last_wrong'], 'c' => (int)$r['seen_count']];
}

/**
 * Speichert eine Antwort und aktualisiert den Lernstand.
 * Liefert false, wenn die Event-ID schon gespeichert war (wiederholte Übertragung) – dann ändert sich nichts.
 */
function record(PDO $pdo, int $uid, int $n, ?string $chosen, string $mode, ?int $examId, ?string $eventId): bool
{
    $ok = $chosen === 'A' ? 1 : 0;
    try {
        $pdo->prepare('INSERT INTO answers (event_id, user_id, question_id, chosen, correct, mode, exam_id) VALUES (?,?,?,?,?,?,?)')
            ->execute([$eventId, $uid, $n, $chosen, $ok, $mode, $examId]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000' && $eventId !== null) return false; // Duplikat
        throw $e;
    }
    $pdo->prepare('INSERT INTO progress (user_id, question_id, box, last_wrong, seen_count, correct_count, wrong_count)
        VALUES (?, ?, ?, ?, 1, ?, ?)
        ON DUPLICATE KEY UPDATE box = IF(?, LEAST(box + 1, 5), 0), last_wrong = ?,
          seen_count = seen_count + 1, correct_count = correct_count + ?, wrong_count = wrong_count + ?')
        ->execute([$uid, $n, $ok, 1 - $ok, $ok, 1 - $ok, $ok, 1 - $ok, $ok, 1 - $ok]);
    return true;
}

function question_ids(PDO $pdo): array
{
    return array_flip(array_map('intval', $pdo->query('SELECT id FROM questions')->fetchAll(PDO::FETCH_COLUMN)));
}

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
            'user'      => $uid,
            'questions' => array_map(fn($q) => ['n' => (int)$q['id'], 't' => (int)$q['topic_id'], 'q' => $q['text'],
                'a' => [$q['answer_a'], $q['answer_b'], $q['answer_c'], $q['answer_d']]], $qs),
            'topics'    => $topics,
            'progress'  => (object)$prog,
            'official'  => ['count' => OFFICIAL_COUNT, 'pass' => OFFICIAL_PASS, 'seconds' => OFFICIAL_SECONDS],
            'csrf'      => csrf_token(),
        ]);
    }
    if ($a === 'exams') {
        $st = $pdo->prepare('SELECT id, kind, total, correct, passed, duration_s, finished_at FROM exams WHERE user_id = ? ORDER BY finished_at DESC, id DESC LIMIT 20');
        $st->execute([$uid]);
        json_out(['exams' => array_map(fn($e) => [
            'id' => (int)$e['id'], 'kind' => $e['kind'], 'total' => (int)$e['total'], 'correct' => (int)$e['correct'],
            'passed' => $e['passed'] === null ? null : (bool)$e['passed'],
            'duration' => $e['duration_s'] === null ? null : (int)$e['duration_s'],
            'at' => gmdate('c', strtotime($e['finished_at'] . ' UTC'))], $st->fetchAll())]);
    }
    json_out(['error' => 'unknown'], 400);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'method'], 405);
csrf_check($_SERVER['HTTP_X_CSRF'] ?? null);
$raw = (string)file_get_contents('php://input', false, null, 0, 200000);
$in = json_decode($raw, true);
if (!is_array($in)) json_out(['error' => 'input'], 400);

$letter = fn($c) => is_string($c) && in_array($c, ['A', 'B', 'C', 'D'], true) ? $c : null;

try {
    // Mehrere Antworten aus der Warteschlange des Browsers (Üben, Karteikarten)
    if ($a === 'answers') {
        $items = $in['items'] ?? null;
        if (!is_array($items) || !$items || count($items) > 100) json_out(['error' => 'input'], 400);
        $ids = question_ids($pdo);
        foreach ($items as $it) {
            if (!is_array($it) || !is_int($it['n'] ?? null) || !isset($ids[$it['n']])
                || !in_array($it['mode'] ?? '', ['practice', 'cards'], true)
                || $letter($it['chosen'] ?? null) === null
                || !is_string($it['id'] ?? null) || !preg_match(UUID_RE, $it['id'])) json_out(['error' => 'input'], 400);
        }
        $pdo->beginTransaction();
        $saved = [];
        foreach ($items as $it) {
            record($pdo, $uid, $it['n'], $it['chosen'], $it['mode'], null, $it['id']);
            $saved[] = $it['id']; // auch Duplikate gelten als gespeichert
        }
        $pdo->commit();
        $prog = [];
        foreach (array_unique(array_column($items, 'n')) as $n) $prog[$n] = progress_row($pdo, $uid, $n);
        json_out(['ok' => true, 'saved' => $saved, 'progress' => (object)$prog]);
    }

    if ($a === 'exam') {
        $items = $in['items'] ?? null;
        $clientId = $in['id'] ?? null;
        $kind = ($in['kind'] ?? '') === 'official' ? 'official' : 'custom';
        if (!is_string($clientId) || !preg_match(UUID_RE, $clientId)) json_out(['error' => 'input'], 400);

        // Bereits abgegeben (z. B. Antwort ging verloren, Browser sendet erneut)? Dann gespeichertes Ergebnis zurückgeben.
        $st = $pdo->prepare('SELECT id, total, correct, passed FROM exams WHERE user_id = ? AND client_id = ?');
        $st->execute([$uid, $clientId]);
        if ($ex = $st->fetch()) {
            json_out(['ok' => true, 'duplicate' => true, 'total' => (int)$ex['total'], 'correct' => (int)$ex['correct'],
                'passed' => $ex['passed'] === null ? null : (bool)$ex['passed'], 'progress' => new stdClass()]);
        }

        $ids = question_ids($pdo);
        if (!is_array($items) || !$items || count($items) > count($ids)) json_out(['error' => 'input'], 400);
        if ($kind === 'official' && count($items) !== OFFICIAL_COUNT) json_out(['error' => 'input'], 400);
        $seen = [];
        foreach ($items as $it) {
            $n = $it['n'] ?? null;
            if (!is_int($n) || !isset($ids[$n]) || isset($seen[$n])) json_out(['error' => 'input'], 400);
            if (($it['chosen'] ?? null) !== null && $letter($it['chosen']) === null) json_out(['error' => 'input'], 400);
            $seen[$n] = true;
        }
        $started = is_int($in['started'] ?? null) ? intdiv($in['started'], 1000) : null;
        if ($started !== null && ($started > time() + 60 || $started < time() - 7 * 86400)) $started = null;
        $duration = $started !== null ? max(0, time() - $started) : null;

        // Unbeantwortete Fragen zählen als falsch
        $correct = count(array_filter($items, fn($it) => ($it['chosen'] ?? null) === 'A'));
        $passed = $kind === 'official' ? (int)($correct >= OFFICIAL_PASS) : null;

        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO exams (user_id, client_id, kind, total, correct, started_at, duration_s, passed) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$uid, $clientId, $kind, count($items), $correct,
                $started !== null ? gmdate('Y-m-d H:i:s', $started) : null, $duration, $passed]);
        $examId = (int)$pdo->lastInsertId();
        foreach ($items as $it) record($pdo, $uid, $it['n'], $letter($it['chosen'] ?? null), 'exam', $examId, null);
        $pdo->commit();

        $prog = [];
        foreach (array_keys($seen) as $n) $prog[$n] = progress_row($pdo, $uid, $n);
        json_out(['ok' => true, 'total' => count($items), 'correct' => $correct,
            'passed' => $passed === null ? null : (bool)$passed, 'progress' => (object)$prog]);
    }

    if ($a === 'reset') {
        $pdo->prepare('DELETE FROM progress WHERE user_id = ?')->execute([$uid]);
        json_out(['ok' => true]);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('BZF api: ' . $e->getMessage());
    // Parallel doppelt abgegebene Prüfung: Browser soll erneut senden und bekommt dann das gespeicherte Ergebnis
    if ($e instanceof PDOException && $e->getCode() === '23000' && $a === 'exam') json_out(['error' => 'retry'], 409);
    json_out(['error' => 'server'], 500);
}

json_out(['error' => 'unknown'], 400);

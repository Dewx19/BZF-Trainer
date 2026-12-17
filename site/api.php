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
const OFFICIAL_COUNT = 100;    // Prüfungssimulation: 100 Fragen
const OFFICIAL_PASS  = 75;     // bestanden ab 75 richtigen Antworten
const OFFICIAL_SECONDS = 3600; // 60 Minuten

// Wiederholungsabstände je Stufe in Sekunden (Stufe 0 = sofort fällig). Muss zu INTERVALS in app.js passen.
const INTERVALS = [0, 600, 86400, 3 * 86400, 7 * 86400, 14 * 86400];
const INTERVAL_SQL = 'CASE box WHEN 0 THEN 0 WHEN 1 THEN 600 WHEN 2 THEN 86400 WHEN 3 THEN 259200 WHEN 4 THEN 604800 ELSE 1209600 END';

/** Aktuelle Lernstand-Version des Benutzers (wird beim Zurücksetzen erhöht). */
function progress_version(PDO $pdo, int $uid): int
{
    $st = $pdo->prepare('SELECT progress_version FROM users WHERE id = ?');
    $st->execute([$uid]);
    return (int)$st->fetchColumn();
}

function progress_rows(PDO $pdo, int $uid, ?array $only = null): array
{
    if ($only === []) return [];
    $sql = 'SELECT question_id, box, last_wrong, seen_count, UNIX_TIMESTAMP(due_at) AS due FROM progress WHERE user_id = ?';
    $args = [$uid];
    if ($only !== null) {
        $sql .= ' AND question_id IN (' . implode(',', array_fill(0, count($only), '?')) . ')';
        $args = array_merge($args, array_values($only));
    }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $out = [];
    foreach ($st as $r) $out[$r['question_id']] = ['b' => (int)$r['box'], 'w' => (bool)$r['last_wrong'], 'c' => (int)$r['seen_count'],
        'd' => $r['due'] === null ? null : (int)$r['due']];
    // Fragen ohne Eintrag (z. B. nach Reset) ausdrücklich als "neu" melden, damit der Browser alte Werte verwirft
    if ($only !== null) foreach ($only as $n) $out[$n] ??= ['b' => 0, 'w' => false, 'c' => 0, 'd' => null];
    return $out;
}

/**
 * Speichert eine Antwort. Den Lernstand ändert sie nur, wenn $apply gesetzt ist
 * (nicht bei Antworten aus der Zeit vor einem Lernstand-Reset).
 * Liefert false, wenn die Event-ID schon gespeichert war (wiederholte Übertragung) – dann ändert sich nichts.
 */
function record(PDO $pdo, int $uid, int $n, ?string $chosen, string $mode, ?int $examId, ?string $eventId, int $pv, bool $apply): bool
{
    $ok = $chosen === 'A' ? 1 : 0;
    try {
        $pdo->prepare('INSERT INTO answers (event_id, user_id, question_id, chosen, correct, mode, exam_id, progress_version, applied) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$eventId, $uid, $n, $chosen, $ok, $mode, $examId, $pv, $apply ? 1 : 0]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000' && $eventId !== null) return false; // Duplikat
        throw $e;
    }
    if (!$apply) return true;
    // Spaced Repetition: Richtig und fällig → eine Stufe höher, nächster Termin nach dem Abstand der neuen Stufe.
    // Richtig, aber vorzeitig wiederholt → Stufe und Termin bleiben. Falsch → Stufe 0, sofort wieder fällig.
    // Die Zuweisungen laufen von links nach rechts: due_at prüft noch den alten Termin und nutzt die neue Stufe.
    $pdo->prepare('INSERT INTO progress (user_id, question_id, box, last_wrong, seen_count, correct_count, wrong_count, last_reviewed_at, due_at)
        VALUES (?, ?, ?, ?, 1, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? SECOND)
        ON DUPLICATE KEY UPDATE
          box = IF(?, IF(due_at IS NULL OR due_at <= UTC_TIMESTAMP(), LEAST(box + 1, 5), box), 0),
          due_at = IF(? AND due_at > UTC_TIMESTAMP(), due_at, UTC_TIMESTAMP() + INTERVAL (' . INTERVAL_SQL . ') SECOND),
          last_wrong = ?, last_reviewed_at = UTC_TIMESTAMP(),
          seen_count = seen_count + 1, correct_count = correct_count + ?, wrong_count = wrong_count + ?')
        ->execute([$uid, $n, $ok, 1 - $ok, $ok, 1 - $ok, INTERVALS[$ok],
                   $ok, $ok, 1 - $ok, $ok, 1 - $ok]);
    return true;
}

function question_ids(PDO $pdo): array
{
    return array_flip(array_map('intval', $pdo->query('SELECT id FROM questions')->fetchAll(PDO::FETCH_COLUMN)));
}

/** Version aus dem Browser: fehlt sie (Antworten aus v1.1), gilt die aktuelle. */
function client_pv($v, int $current): int
{
    return is_int($v) && $v > 0 ? $v : $current;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($a === 'init') {
        $qs = $pdo->query('SELECT id, topic_id, text, answer_a, answer_b, answer_c, answer_d FROM questions ORDER BY id')->fetchAll();
        $topics = [];
        foreach (TOPICS as $id => [$name, $from, $to]) $topics[] = ['id' => $id, 'name' => $name, 'from' => $from, 'to' => $to];
        json_out([
            'user'      => $uid,
            'questions' => array_map(fn($q) => ['n' => (int)$q['id'], 't' => (int)$q['topic_id'], 'q' => $q['text'],
                'a' => [$q['answer_a'], $q['answer_b'], $q['answer_c'], $q['answer_d']]], $qs),
            'topics'    => $topics,
            'progress'  => (object)progress_rows($pdo, $uid),
            'pv'        => progress_version($pdo, $uid),
            'now'       => time(),
            'intervals' => INTERVALS,
            'official'  => ['count' => OFFICIAL_COUNT, 'pass' => OFFICIAL_PASS, 'seconds' => OFFICIAL_SECONDS],
            'csrf'      => csrf_token(),
        ]);
    }
    // Aktueller Lernstand (und frischer CSRF-Token), z. B. nach doppelter Prüfungsabgabe oder abgelaufenem Token
    if ($a === 'progress') {
        json_out(['progress' => (object)progress_rows($pdo, $uid), 'pv' => progress_version($pdo, $uid), 'now' => time(), 'csrf' => csrf_token()]);
    }
    // Statistik: Trefferquote getrennt nach Modus (gesamt und letzte 30 Tage), häufigste Fehler
    if ($a === 'stats') {
        $st = $pdo->prepare("SELECT mode, COUNT(*) AS n, SUM(correct) AS c,
              SUM(answered_at > UTC_TIMESTAMP() - INTERVAL 30 DAY) AS n30,
              SUM(correct AND answered_at > UTC_TIMESTAMP() - INTERVAL 30 DAY) AS c30
            FROM answers WHERE user_id = ? GROUP BY mode");
        $st->execute([$uid]);
        $modes = [];
        foreach ($st as $r) $modes[$r['mode']] = ['n' => (int)$r['n'], 'c' => (int)$r['c'], 'n30' => (int)$r['n30'], 'c30' => (int)$r['c30']];
        $st = $pdo->prepare('SELECT question_id AS n, wrong_count AS w, seen_count AS s FROM progress
            WHERE user_id = ? AND wrong_count > 0 ORDER BY wrong_count DESC, wrong_count / seen_count DESC LIMIT 10');
        $st->execute([$uid]);
        $top = array_map(fn($r) => ['n' => (int)$r['n'], 'w' => (int)$r['w'], 's' => (int)$r['s']], $st->fetchAll());
        $st = $pdo->prepare('SELECT COUNT(DISTINCT DATE(answered_at)) FROM answers WHERE user_id = ? AND answered_at > UTC_TIMESTAMP() - INTERVAL 30 DAY');
        $st->execute([$uid]);
        json_out(['modes' => (object)$modes, 'top_wrong' => $top, 'days30' => (int)$st->fetchColumn()]);
    }
    // Verlauf einer Frage: die letzten 20 eigenen Antworten
    if ($a === 'history') {
        $n = filter_var($_GET['n'] ?? null, FILTER_VALIDATE_INT);
        if (!$n || !isset(question_ids($pdo)[$n])) json_out(['error' => 'input'], 400);
        $st = $pdo->prepare('SELECT chosen, correct, mode, applied, answered_at FROM answers
            WHERE user_id = ? AND question_id = ? ORDER BY answered_at DESC, id DESC LIMIT 20');
        $st->execute([$uid, $n]);
        json_out(['n' => $n, 'answers' => array_map(fn($r) => [
            'chosen' => $r['chosen'], 'ok' => (bool)$r['correct'], 'mode' => $r['mode'], 'applied' => (bool)$r['applied'],
            'at' => gmdate('c', strtotime($r['answered_at'] . ' UTC'))], $st->fetchAll())]);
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
if (!csrf_valid($_SERVER['HTTP_X_CSRF'] ?? null)) json_out(['error' => 'csrf'], 403);
$raw = (string)file_get_contents('php://input', false, null, 0, 200000);
$in = json_decode($raw, true);
if (!is_array($in)) json_out(['error' => 'input'], 400);

$letter = fn($c) => is_string($c) && in_array($c, ['A', 'B', 'C', 'D'], true) ? $c : null;

try {
    // Antworten aus der Warteschlange des Browsers (Üben, Karteikarten).
    // Jede Antwort wird einzeln geprüft: Ungültige werden als "rejected" gemeldet und blockieren die übrigen nicht.
    if ($a === 'answers') {
        $items = $in['items'] ?? null;
        if (!is_array($items) || !$items || count($items) > 100) json_out(['error' => 'input'], 400);
        $ids = question_ids($pdo);
        $pvNow = progress_version($pdo, $uid);
        $saved = []; $rejected = []; $stale = 0; $touched = [];
        $pdo->beginTransaction();
        foreach ($items as $it) {
            $eid = is_array($it) && is_string($it['id'] ?? null) && preg_match(UUID_RE, $it['id']) ? $it['id'] : null;
            $valid = $eid && is_int($it['n'] ?? null) && isset($ids[$it['n']])
                && in_array($it['mode'] ?? '', ['practice', 'cards'], true) && $letter($it['chosen'] ?? null) !== null;
            if (!$valid) { if ($eid) $rejected[] = $eid; continue; }
            $pv = client_pv($it['pv'] ?? null, $pvNow);
            $apply = $pv === $pvNow;
            if (!$apply) $stale++;
            record($pdo, $uid, $it['n'], $it['chosen'], $it['mode'], null, $eid, $pv, $apply);
            $saved[] = $eid; // auch Duplikate gelten als gespeichert
            $touched[$it['n']] = $it['n'];
        }
        $pdo->commit();
        json_out(['ok' => true, 'saved' => $saved, 'rejected' => $rejected, 'stale' => $stale, 'pv' => $pvNow,
                  'progress' => (object)progress_rows($pdo, $uid, array_values($touched))]);
    }

    if ($a === 'exam') {
        $items = $in['items'] ?? null;
        $clientId = $in['id'] ?? null;
        $kind = ($in['kind'] ?? '') === 'official' ? 'official' : 'custom';
        if (!is_string($clientId) || !preg_match(UUID_RE, $clientId)) json_out(['error' => 'input'], 400);

        // Bereits abgegeben (z. B. Antwort ging verloren, Browser sendet erneut)? Dann gespeichertes Ergebnis
        // und den aktuellen Lernstand der betroffenen Fragen zurückgeben.
        $st = $pdo->prepare('SELECT id, total, correct, passed FROM exams WHERE user_id = ? AND client_id = ?');
        $st->execute([$uid, $clientId]);
        if ($ex = $st->fetch()) {
            $q = $pdo->prepare('SELECT question_id FROM answers WHERE exam_id = ?');
            $q->execute([$ex['id']]);
            $ns = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            json_out(['ok' => true, 'duplicate' => true, 'total' => (int)$ex['total'], 'correct' => (int)$ex['correct'],
                'passed' => $ex['passed'] === null ? null : (bool)$ex['passed'],
                'progress' => (object)progress_rows($pdo, $uid, $ns), 'pv' => progress_version($pdo, $uid)]);
        }

        $ids = question_ids($pdo);
        if (!is_array($items) || !$items || count($items) > count($ids)) json_out(['error' => 'input'], 400);
        if ($kind === 'official' && count($items) !== OFFICIAL_COUNT) json_out(['error' => 'input'], 400);
        $seen = [];
        foreach ($items as $it) {
            $n = $it['n'] ?? null;
            if (!is_int($n) || !isset($ids[$n]) || isset($seen[$n])) json_out(['error' => 'input'], 400);
            if (($it['chosen'] ?? null) !== null && $letter($it['chosen']) === null) json_out(['error' => 'input'], 400);
            $seen[$n] = $n;
        }
        $started = is_int($in['started'] ?? null) ? intdiv($in['started'], 1000) : null;
        if ($started !== null && ($started > time() + 60 || $started < time() - 7 * 86400)) $started = null;
        $duration = $started !== null ? max(0, time() - $started) : null;
        $pvNow = progress_version($pdo, $uid);
        $pv = client_pv($in['pv'] ?? null, $pvNow);

        // Unbeantwortete Fragen zählen als falsch
        $correct = count(array_filter($items, fn($it) => ($it['chosen'] ?? null) === 'A'));
        $passed = $kind === 'official' ? (int)($correct >= OFFICIAL_PASS) : null;

        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO exams (user_id, client_id, kind, total, correct, started_at, duration_s, passed) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$uid, $clientId, $kind, count($items), $correct,
                $started !== null ? gmdate('Y-m-d H:i:s', $started) : null, $duration, $passed]);
        $examId = (int)$pdo->lastInsertId();
        foreach ($items as $it) record($pdo, $uid, $it['n'], $letter($it['chosen'] ?? null), 'exam', $examId, null, $pv, $pv === $pvNow);
        $pdo->commit();

        json_out(['ok' => true, 'total' => count($items), 'correct' => $correct,
            'passed' => $passed === null ? null : (bool)$passed, 'stale' => $pv !== $pvNow,
            'progress' => (object)progress_rows($pdo, $uid, array_values($seen)), 'pv' => $pvNow]);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('BZF api: ' . $e->getMessage());
    // Parallel doppelt abgegebene Prüfung: Browser soll erneut senden und bekommt dann das gespeicherte Ergebnis
    if ($e instanceof PDOException && $e->getCode() === '23000' && $a === 'exam') json_out(['error' => 'retry'], 409);
    json_out(['error' => 'server'], 500);
}

json_out(['error' => 'unknown'], 400);

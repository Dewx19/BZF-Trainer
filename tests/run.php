<?php
declare(strict_types=1);
/*
 * Funktionstests für den BZF-Trainer – ohne Composer/PHPUnit.
 * Läuft gegen eine laufende Instanz (PHP-Server + MySQL/MariaDB):
 *
 *   BASE_URL=http://127.0.0.1:8000 MIGRATE_TOKEN=… ADMIN_USER=… ADMIN_PASS=… php tests/run.php
 *
 * Erwartet eine leere Datenbank (die Tests legen Admin und Testbenutzer an).
 */

$BASE  = rtrim(getenv('BASE_URL') ?: 'http://127.0.0.1:8000', '/');
$TOKEN = getenv('MIGRATE_TOKEN') ?: '';
$ADMIN = getenv('ADMIN_USER') ?: 'admin';
$APASS = getenv('ADMIN_PASS') ?: '';

$fails = 0; $count = 0;
function ok(bool $cond, string $name): void {
    global $fails, $count; $count++;
    echo ($cond ? "  ✓ " : "  ✗ ") . $name . PHP_EOL;
    if (!$cond) $fails++;
}
function section(string $s): void { echo PHP_EOL . $s . PHP_EOL; }

/** Minimaler HTTP-Client mit eigenem Cookie-Speicher (= ein Browser). */
final class Client {
    private string $jar;
    public string $csrf = '';
    public function __construct(private string $base) { $this->jar = tempnam(sys_get_temp_dir(), 'bzfc'); }
    public function req(string $method, string $path, $body = null, array $headers = []): array {
        $ch = curl_init($this->base . '/' . ltrim($path, '/'));
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30,
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
        $raw = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $head = substr($raw, 0, $hs); $text = substr($raw, $hs);
        preg_match('/^Location:\s*(\S+)/mi', $head, $m);
        if (preg_match('/name="csrf" value="([0-9a-f]+)"/', $text, $c)) $this->csrf = $c[1];
        return ['code' => $code, 'head' => $head, 'body' => $text, 'loc' => $m[1] ?? '', 'json' => json_decode($text, true)];
    }
    public function get(string $p): array { return $this->req('GET', $p); }
    public function form(string $p, array $data): array { return $this->req('POST', $p, $data + ['csrf' => $this->csrf]); }
    public function api(string $a, array $data, ?string $csrf = null): array {
        return $this->req('POST', 'api.php?a=' . $a, json_encode($data), ['Content-Type: application/json', 'X-CSRF: ' . ($csrf ?? $this->csrf)]);
    }
    public function login(string $u, string $p): array { $this->get('login.php'); return $this->form('login.php', ['username' => $u, 'password' => $p]); }
    public function init(): array { $r = $this->get('api.php?a=init'); if (isset($r['json']['csrf'])) $this->csrf = $r['json']['csrf']; return $r; }
}
/** Direkter DB-Zugriff (nur für Zeitsprünge im Test): nutzt dieselbe config.php wie die App. */
function testdb(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = require __DIR__ . '/../site/includes/config.php';
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['db_host'], $c['db_port'] ?? 3306, $c['db_name']),
        $c['db_user'], $c['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}
/** Simuliert, dass die Wiederholung einer Frage fällig geworden ist. */
function make_due(string $user, int $n): void {
    testdb()->prepare('UPDATE progress p JOIN users u ON u.id = p.user_id SET p.due_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE u.username = ? AND p.question_id = ?')
        ->execute([$user, $n]);
}
function uuid(): string { $b = random_bytes(16); $b[6] = chr(ord($b[6]) & 0x0f | 0x40); $b[8] = chr(ord($b[8]) & 0x3f | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)); }

// ---------------------------------------------------------------------------
section('Fragenkatalog');
$qs = json_decode((string)file_get_contents(__DIR__ . '/../site/includes/data/questions.json'), true);
ok(is_array($qs) && count($qs) === 261, '261 Fragen');
ok(array_column($qs, 'n') === range(1, 261), 'Nummern 1–261 lückenlos und eindeutig');
ok(count(array_filter($qs, fn($q) => trim($q['q']) !== '' && count($q['a']) === 4 && count(array_filter($q['a'], fn($a) => trim($a) !== '')) === 4)) === 261, 'jede Frage mit Text und vier Antworten');
// Stichproben gegen den Originalkatalog der BNetzA (2024): richtige Antwort ist immer A
$ref = [1 => 'ITU', 15 => 'CTR', 29 => 'Missweisender Kurs zur Station', 117 => 'Pflichtmeldepunkt', 143 => 'A 7700',
        148 => 'A 7600', 153 => '117,975 MHz – 137,000 MHz', 253 => '180°', 256 => 'Nordöstlich der Station', 261 => null];
foreach ($ref as $n => $a) if ($a !== null) ok($qs[$n - 1]['a'][0] === $a, "Frage $n: richtige Antwort „{$a}“");
ok(str_starts_with($qs[260]['a'][0], 'Der Auswertung und Anzeige von Satellitensignalen'), 'Frage 261: richtige Antwort');
ok(hash_file('sha256', __DIR__ . '/../site/includes/data/questions.json') === trim((string)file_get_contents(__DIR__ . '/catalog.sha256')),
   'Katalogdatei unverändert gegenüber geprüfter Referenz (tests/catalog.sha256)');

// ---------------------------------------------------------------------------
section('Migration');
$anon = new Client($BASE);
ok($anon->req('POST', 'migrate.php', '', ['X-Migrate-Token: falsch'])['code'] === 404, 'falscher Token → 404');
ok($anon->get('migrate.php')['code'] === 404, 'GET → 404');
$m = $anon->req('POST', 'migrate.php', '', ['X-Migrate-Token: ' . $TOKEN]);
ok($m['code'] === 200 && ($m['json']['ok'] ?? false), 'Migration auf leerer Datenbank');
$m2 = $anon->req('POST', 'migrate.php', '', ['X-Migrate-Token: ' . $TOKEN]);
ok($m2['code'] === 200 && ($m2['json']['ok'] ?? false), 'zweiter Lauf ohne Fehler (idempotent)');
ok(!str_contains(implode(' ', $m2['json']['log'] ?? []), 'Admin-Benutzer angelegt'), 'Admin wird nur einmal angelegt');

// ---------------------------------------------------------------------------
section('Sicherheits-Header und Zugriff ohne Login');
$r = $anon->get('login.php');
ok($r['code'] === 200, 'Login-Seite erreichbar');
ok(stripos($r['head'], 'Cache-Control: no-store') !== false, 'Cache-Control: no-store');
ok(stripos($r['head'], "base-uri 'none'") !== false && stripos($r['head'], "object-src 'none'") !== false, 'CSP mit base-uri und object-src');
ok(stripos($r['head'], 'Permissions-Policy') !== false, 'Permissions-Policy gesetzt');
ok(stripos($r['body'], 'fonts.googleapis') === false, 'keine externen Schriften (Google Fonts)');
ok($anon->get('api.php?a=init')['code'] === 401, 'API ohne Login → 401');
ok(str_ends_with($anon->get('app.php')['loc'], 'login.php'), 'Trainer ohne Login → Weiterleitung zum Login');
ok(str_ends_with($anon->get('admin.php')['loc'], 'login.php'), 'Admin ohne Login → Weiterleitung zum Login');

// ---------------------------------------------------------------------------
section('Login und erzwungener Passwortwechsel');
$a = new Client($BASE);
$r = $a->login($ADMIN, 'falsch');
ok($r['code'] === 200 && str_contains($r['body'], 'falsch'), 'falsches Passwort abgelehnt');
$r = $a->form('login.php', ['username' => $ADMIN, 'password' => $APASS]);
ok(str_ends_with($r['loc'], 'app.php'), 'Login mit Startpasswort');
ok(str_ends_with($a->get('app.php')['loc'], 'account.php'), 'Trainer gesperrt bis zum Passwortwechsel');
ok($a->get('api.php?a=init')['code'] === 403, 'API gesperrt bis zum Passwortwechsel');
$a->get('account.php');
$r = $a->form('account.php', ['action' => 'password', 'old' => $APASS, 'new' => 'kurz', 'repeat' => 'kurz']);
ok(str_contains($r['body'], 'mindestens 10 Zeichen'), 'zu kurzes Passwort abgelehnt');
$ADMIN_PW = 'Admin-Test-Passwort-1';
$r = $a->form('account.php', ['action' => 'password', 'old' => $APASS, 'new' => $ADMIN_PW, 'repeat' => $ADMIN_PW]);
ok(str_ends_with($r['loc'], 'app.php'), 'Passwort geändert');
$i = $a->init();
ok($i['code'] === 200 && count($i['json']['questions'] ?? []) === 261, 'API liefert 261 Fragen');

// ---------------------------------------------------------------------------
section('CSRF');
$r = $a->api('answers', ['items' => []], 'falsch');
ok($r['code'] === 403 && ($r['json']['error'] ?? '') === 'csrf', 'API-POST mit falschem Token → 403 mit Fehlercode „csrf“ (JSON)');
ok($a->req('POST', 'api.php?a=answers', '{}', ['Content-Type: application/json'])['code'] === 403, 'API-POST ohne Token → 403');
$a->get('account.php'); $tok = $a->csrf; $a->csrf = 'falsch';
ok($a->form('account.php', ['action' => 'logout_others'])['code'] === 403, 'Formular mit falschem Token → 403');
$a->csrf = $tok; $a->init();

// ---------------------------------------------------------------------------
section('Lernstand und Idempotenz');
$ev = uuid();
$r = $a->api('answers', ['items' => [['id' => $ev, 'n' => 5, 'chosen' => 'A', 'mode' => 'practice']]]);
ok($r['code'] === 200 && ($r['json']['progress']['5']['b'] ?? null) === 1, 'richtige Antwort → Stufe 1');
$r = $a->api('answers', ['items' => [['id' => $ev, 'n' => 5, 'chosen' => 'A', 'mode' => 'practice']]]);
ok($r['code'] === 200 && in_array($ev, $r['json']['saved'] ?? [], true), 'wiederholte Übertragung wird bestätigt');
ok(($r['json']['progress']['5']['b'] ?? null) === 1 && ($r['json']['progress']['5']['c'] ?? null) === 1, 'wiederholte Übertragung zählt nicht doppelt');
$ans = fn(int $n, string $c, string $mode = 'practice') => $a->api('answers', ['items' => [['id' => uuid(), 'n' => $n, 'chosen' => $c, 'mode' => $mode]]])['json']['progress'][(string)$n] ?? [];

section('Spaced Repetition');
$p1 = $ans(5, 'A');   // erste Antwort wurde oben schon gegeben (Stufe 1) – jetzt vorzeitig wiederholt
$d1 = $p1['d'] ?? 0;
ok(($p1['b'] ?? null) === 1, 'vorzeitig wiederholt (nicht fällig) → Stufe bleibt 1');
ok($d1 > time() + 500 && $d1 <= time() + 610, 'Stufe 1 → nächste Wiederholung nach 10 Minuten');
make_due($ADMIN, 5);
$p2 = $ans(5, 'A', 'cards');
ok(($p2['b'] ?? null) === 2 && abs(($p2['d'] ?? 0) - (time() + 86400)) < 15, 'fällig und richtig → Stufe 2, nächste Wiederholung nach 1 Tag');
make_due($ADMIN, 5);
$p3 = $ans(5, 'A');
ok(($p3['b'] ?? null) === 3 && abs(($p3['d'] ?? 0) - (time() + 3 * 86400)) < 15, 'Stufe 3 (sicher) → nach 3 Tagen');
make_due($ADMIN, 5); $ans(5, 'A'); make_due($ADMIN, 5); $ans(5, 'A'); make_due($ADMIN, 5);
$p5 = $ans(5, 'A');
ok(($p5['b'] ?? null) === 5 && abs(($p5['d'] ?? 0) - (time() + 14 * 86400)) < 15, 'Stufe 5 → nach 14 Tagen (Höchststufe)');
make_due($ADMIN, 5);
ok(($ans(5, 'A')['b'] ?? null) === 5, 'Stufe 5 bleibt Höchststufe');
$init = $a->init()['json'];
ok(abs(($init['now'] ?? 0) - time()) < 5 && ($init['intervals'] ?? []) === [0, 600, 86400, 259200, 604800, 1209600], 'API liefert Serverzeit und Abstände');
$r = $a->api('answers', ['items' => [['id' => uuid(), 'n' => 5, 'chosen' => 'C', 'mode' => 'practice']]]);
ok(($r['json']['progress']['5']['b'] ?? null) === 0 && ($r['json']['progress']['5']['w'] ?? null) === true, 'falsche Antwort → zurück auf Stufe 0, als falsch markiert');
ok(($r['json']['progress']['5']['d'] ?? PHP_INT_MAX) <= time() + 1, 'falsche Antwort → sofort wieder fällig');
$r = $a->api('answers', ['items' => [['id' => uuid(), 'n' => 5, 'chosen' => 'A', 'mode' => 'practice']]]);
ok(($r['json']['progress']['5']['b'] ?? null) === 1, 'nach Fehler wieder bei Stufe 1 beginnen');

section('Statistik und Verlauf');
$st = $a->get('api.php?a=stats')['json'];
ok(($st['modes']['practice']['n'] ?? 0) >= 6 && ($st['modes']['cards']['n'] ?? 0) === 1, 'Statistik getrennt nach Üben und Karteikarten');
ok(($st['modes']['cards']['c'] ?? null) === 1 && ($st['modes']['practice']['n'] ?? 0) - ($st['modes']['practice']['c'] ?? 0) === 1, 'Trefferzahlen je Lernart stimmen');
ok(($st['top_wrong'][0]['n'] ?? null) === 5 && ($st['top_wrong'][0]['w'] ?? null) === 1, 'häufigste Fehler enthalten Frage 5');
ok(($st['days30'] ?? 0) === 1, 'Lerntage der letzten 30 Tage');
$h = $a->get('api.php?a=history&n=5')['json'];
ok(count($h['answers'] ?? []) >= 8 && ($h['answers'][0]['ok'] ?? null) === true && ($h['answers'][1]['chosen'] ?? '') === 'C', 'Verlauf je Frage, neueste zuerst, mit gewählter Antwort');
ok($a->get('api.php?a=history&n=9999')['code'] === 400, 'Verlauf für unbekannte Frage → 400');
$rej = function (array $item, string $name) use ($a) {
    $item['id'] ??= uuid();
    $r = $a->api('answers', ['items' => [$item]]);
    $ok = $r['code'] === 200 && ($r['json']['saved'] ?? null) === [];
    if (preg_match('/^[0-9a-f-]{36}$/', $item['id'])) $ok = $ok && in_array($item['id'], $r['json']['rejected'] ?? [], true);
    ok($ok, $name);
};
$rej(['n' => 999, 'chosen' => 'A', 'mode' => 'practice'], 'unbekannte Fragennummer wird abgelehnt');
$rej(['n' => 5, 'chosen' => 'E', 'mode' => 'practice'], 'ungültige Antwort wird abgelehnt');
$rej(['id' => 'keine-uuid', 'n' => 5, 'chosen' => 'A', 'mode' => 'practice'], 'ungültige Event-ID wird nicht gespeichert');
$rej(['n' => 5, 'chosen' => 'A', 'mode' => 'exam'], 'Modus „exam“ nur über Prüfungsabgabe');
ok($a->api('answers', ['items' => 'kaputt'])['code'] === 400, 'kaputte Anfrage insgesamt → 400');

// ---------------------------------------------------------------------------
section('Prüfung');
$items = fn(int $c, int $correct) => array_map(fn($n) => ['n' => $n, 'chosen' => $n <= $correct ? 'A' : ($n % 2 ? 'B' : null)], range(1, $c));
ok($a->api('exam', ['id' => uuid(), 'kind' => 'custom', 'items' => [['n' => 1, 'chosen' => 'A'], ['n' => 1, 'chosen' => 'A']]])['code'] === 400, 'doppelte Frage → 400');
ok($a->api('exam', ['id' => uuid(), 'kind' => 'official', 'items' => $items(99, 99)])['code'] === 400, 'Simulation mit 99 statt 100 Fragen → 400');
ok($a->api('exam', ['id' => uuid(), 'kind' => 'custom', 'items' => [['n' => 1000, 'chosen' => 'A']]])['code'] === 400, 'unbekannte Frage in Prüfung → 400');
$id = uuid();
$r = $a->api('exam', ['id' => $id, 'kind' => 'official', 'started' => (time() - 1800) * 1000, 'items' => $items(100, 74)]);
ok($r['code'] === 200 && $r['json']['correct'] === 74 && $r['json']['passed'] === false, '74 von 100 → nicht bestanden (unbeantwortet = falsch)');
$r = $a->api('exam', ['id' => uuid(), 'kind' => 'official', 'items' => $items(100, 75)]);
ok($r['code'] === 200 && $r['json']['passed'] === true, '75 von 100 → bestanden');
$r = $a->api('exam', ['id' => $id, 'kind' => 'official', 'items' => $items(100, 100)]);
ok($r['code'] === 200 && ($r['json']['duplicate'] ?? false) && $r['json']['correct'] === 74, 'erneute Abgabe derselben Prüfung liefert gespeichertes Ergebnis');
$e = $a->get('api.php?a=exams')['json']['exams'] ?? [];
ok(count($e) === 2, 'genau zwei Prüfungen gespeichert (keine Doppelabgabe)');
ok(($e[1]['duration'] ?? 0) >= 1790 && ($e[1]['duration'] ?? 0) <= 1900, 'Prüfungsdauer gespeichert');

// ---------------------------------------------------------------------------
section('Benutzerverwaltung und Rechte');
$a->get('admin.php');
$r = $a->form('admin.php', ['action' => 'create', 'username' => 'schueler', 'display_name' => 'Test Schüler', 'role' => 'user']);
preg_match('/<code class="pw">([^<]+)<\/code>/', $r['body'], $pw);
ok(isset($pw[1]) && strlen($pw[1]) >= 12, 'Benutzer angelegt, Startpasswort angezeigt');
ok(stripos($r['head'], 'no-store') !== false, 'Seite mit Startpasswort wird nicht zwischengespeichert');
$s = new Client($BASE);
$s->login('schueler', $pw[1] ?? '');
$s->get('account.php');
$SPW = 'Schueler-Passwort-1';
$s->form('account.php', ['action' => 'password', 'old' => $pw[1] ?? '', 'new' => $SPW, 'repeat' => $SPW]);
ok($s->init()['code'] === 200, 'Schüler kann nach Passwortwechsel lernen');
ok($s->get('admin.php')['code'] === 403, 'Schüler hat keinen Zugriff auf die Benutzerverwaltung');
ok(($s->get('api.php?a=exams')['json']['exams'] ?? null) === [], 'Schüler sieht keine fremden Prüfungen');
ok((array)($s->get('api.php?a=stats')['json']['modes'] ?? ['x']) === [] && ($s->get('api.php?a=history&n=5')['json']['answers'] ?? null) === [],
   'Schüler sieht keine fremde Statistik und keinen fremden Verlauf');

// ---------------------------------------------------------------------------
section('Session-Invalidierung');
$s2 = new Client($BASE);
$s2->login('schueler', $SPW);
ok($s2->init()['code'] === 200, 'zweites Gerät angemeldet');
$s->get('account.php');
$s->form('account.php', ['action' => 'password', 'old' => $SPW, 'new' => $SPW . 'x', 'repeat' => $SPW . 'x']);
ok($s2->get('api.php?a=init')['code'] === 401, 'Passwortwechsel meldet das andere Gerät ab');
ok($s->init()['code'] === 200, 'eigene Sitzung bleibt nach Passwortwechsel gültig');
$s3 = new Client($BASE);
$s3->login('schueler', $SPW . 'x');
$s->get('account.php'); $s->form('account.php', ['action' => 'logout_others']);
ok($s3->get('api.php?a=init')['code'] === 401, '„Auf allen anderen Geräten abmelden“ wirkt');
// Admin setzt Passwort zurück → Schüler-Sitzung endet sofort
$a->get('admin.php');
$users = $a->get('admin.php')['body'];
preg_match_all('/<strong>([^<]+)<\/strong>.*?name="action" value="reset_pw">\s*<input type="hidden" name="id" value="(\d+)"/s', $users, $mm, PREG_SET_ORDER);
$sid = null; foreach ($mm as $row) if ($row[1] === 'schueler') $sid = $row[2];
ok($sid !== null, 'Schüler in der Benutzerliste gefunden');
$a->form('admin.php', ['action' => 'reset_pw', 'id' => $sid]);
ok($s->get('api.php?a=init')['code'] === 401, 'Passwort-Reset durch Admin beendet alle Sitzungen des Benutzers');
ok($a->init()['code'] === 200, 'Admin bleibt angemeldet');

// ---------------------------------------------------------------------------
section('Version 1.2: Teilfehler, Lernstand-Reset, Doppelabgabe, Sperren');
$a->init();
$good = uuid(); $bad = uuid();
$r = $a->api('answers', ['items' => [
    ['id' => $bad, 'n' => 9999, 'chosen' => 'A', 'mode' => 'practice'],
    ['id' => $good, 'n' => 20, 'chosen' => 'A', 'mode' => 'practice']]]);
ok($r['code'] === 200 && in_array($good, $r['json']['saved'] ?? [], true) && in_array($bad, $r['json']['rejected'] ?? [], true),
   'ungültige Antwort im Stapel wird einzeln abgelehnt, gültige wird gespeichert');
$pv = $a->init()['json']['pv'] ?? 0;
ok($pv >= 1, 'API liefert Lernstand-Version');
$a->get('account.php'); $a->form('account.php', ['action' => 'reset_progress']);
$i = $a->init();
ok(($i['json']['pv'] ?? 0) === $pv + 1 && (array)($i['json']['progress'] ?? []) === [], 'Reset erhöht Lernstand-Version und leert den Lernstand');
$r = $a->api('answers', ['items' => [['id' => uuid(), 'n' => 30, 'chosen' => 'A', 'mode' => 'practice', 'pv' => $pv]]]);
ok($r['code'] === 200 && ($r['json']['stale'] ?? 0) === 1 && ($r['json']['progress']['30']['b'] ?? -1) === 0,
   'nachgereichte Antwort aus der Zeit vor dem Reset ändert den Lernstand nicht');
$r = $a->api('answers', ['items' => [['id' => uuid(), 'n' => 30, 'chosen' => 'A', 'mode' => 'practice', 'pv' => $pv + 1]]]);
ok(($r['json']['progress']['30']['b'] ?? -1) === 1, 'Antwort mit aktueller Version zählt');
$eid = uuid();
$a->api('exam', ['id' => $eid, 'kind' => 'custom', 'items' => [['n' => 40, 'chosen' => 'A'], ['n' => 41, 'chosen' => 'B']]]);
$r = $a->api('exam', ['id' => $eid, 'kind' => 'custom', 'items' => [['n' => 40, 'chosen' => 'A'], ['n' => 41, 'chosen' => 'B']]]);
ok(($r['json']['duplicate'] ?? false) && ($r['json']['progress']['40']['b'] ?? 0) === 1 && ($r['json']['progress']['41']['w'] ?? false) === true,
   'doppelte Prüfungsabgabe liefert aktuellen Lernstand der Fragen mit');
// Sperren und Entsperren: alte Sitzung darf danach nicht wieder gültig werden
$a->get('admin.php');
$r = $a->form('admin.php', ['action' => 'reset_pw', 'id' => $sid]);
preg_match('/<code class="pw">([^<]+)<\/code>/', $r['body'], $pw2);
$s4 = new Client($BASE);
$s4->login('schueler', $pw2[1] ?? '');
$s4->get('account.php');
$s4->form('account.php', ['action' => 'password', 'old' => $pw2[1] ?? '', 'new' => 'Schueler-Neu-2026', 'repeat' => 'Schueler-Neu-2026']);
ok($s4->init()['code'] === 200, 'Schüler wieder angemeldet');
$a->get('admin.php'); $a->form('admin.php', ['action' => 'toggle', 'id' => $sid]); // sperren
$a->get('admin.php'); $a->form('admin.php', ['action' => 'toggle', 'id' => $sid]); // entsperren, ohne dass der Schüler dazwischen etwas tut
ok($s4->get('api.php?a=init')['code'] === 401, 'nach Sperren und Entsperren ist die alte Sitzung ungültig');

// ---------------------------------------------------------------------------
section('Admin-Notizen');
$NOTE = 'GEHEIM-NOTIZ Prüfung am 12.03., Flugschule Nord <b>x</b>';
$a->get('admin.php');
$r = $a->form('admin.php', ['action' => 'note', 'id' => $sid, 'note' => $NOTE]);
ok(str_contains($r['body'], 'Notiz gespeichert'), 'Admin speichert Notiz');
ok(str_contains($r['body'], htmlspecialchars($NOTE, ENT_QUOTES)) && !str_contains($r['body'], '<b>x</b>'), 'Notiz in der Benutzerübersicht sichtbar und HTML-geschützt');
ok(str_contains($r['body'], 'von ' . $ADMIN), 'Notiz zeigt, wer sie zuletzt geändert hat');
$sn = new Client($BASE);
$sn->login('schueler', 'Schueler-Neu-2026');
$seen = '';
foreach (['app.php', 'account.php', 'api.php?a=init', 'api.php?a=progress', 'api.php?a=stats', 'api.php?a=exams', 'api.php?a=history&n=5'] as $u) $seen .= $sn->get($u)['body'];
ok($sn->get('api.php?a=init')['code'] === 200 && !str_contains($seen, 'GEHEIM-NOTIZ'), 'Benutzer sieht die Notiz auf keiner Seite und in keiner API-Antwort');
$sn->get('account.php');
$r = $sn->form('admin.php', ['action' => 'note', 'id' => $sid, 'note' => 'selbst geändert']);
ok($r['code'] === 403, 'Benutzer kann Notizen nicht ändern (403)');
ok(str_contains($a->get('admin.php')['body'], 'GEHEIM-NOTIZ'), 'Notiz danach unverändert');
$r = $a->form('admin.php', ['action' => 'note', 'id' => $sid, 'note' => str_repeat('x', 2001)]);
ok(str_contains($r['body'], 'zu lang') && str_contains($r['body'], 'GEHEIM-NOTIZ'), 'zu lange Notiz abgelehnt, alte bleibt');
$a->get('admin.php');
$r = $a->form('admin.php', ['action' => 'note', 'id' => $sid, 'note' => '  ']);
ok(str_contains($r['body'], 'Notiz gelöscht') && !str_contains($r['body'], 'GEHEIM-NOTIZ'), 'leere Notiz löscht sie');
$a->get('admin.php'); $a->form('admin.php', ['action' => 'note', 'id' => $sid, 'note' => 'bleibt bis zum Löschen']);
$a->get('admin.php');
$a->form('admin.php', ['action' => 'create', 'username' => 'wegwerf', 'display_name' => '', 'role' => 'user']);
preg_match_all('/<strong>([^<]+)<\/strong>.*?name="action" value="reset_pw">\s*<input type="hidden" name="id" value="(\d+)"/s', $a->get('admin.php')['body'], $mm, PREG_SET_ORDER);
$wid = null; foreach ($mm as $row) if ($row[1] === 'wegwerf') $wid = $row[2];
$a->get('admin.php'); $a->form('admin.php', ['action' => 'note', 'id' => $wid, 'note' => 'temp']);
$a->get('admin.php'); $a->form('admin.php', ['action' => 'delete', 'id' => $wid]);
ok((int)testdb()->query('SELECT COUNT(*) FROM user_notes n LEFT JOIN users u ON u.id = n.user_id WHERE u.id IS NULL')->fetchColumn() === 0
   && (int)testdb()->query('SELECT COUNT(*) FROM user_notes')->fetchColumn() === 1, 'Benutzer löschen löscht seine Notiz mit');

// ---------------------------------------------------------------------------
section('Login-Sperre');
$x = new Client($BASE);
for ($k = 0; $k < 5; $k++) $x->login('schueler', 'falsch' . $k);
$r = $x->login('schueler', 'irgendwas');
ok(str_contains($r['body'], 'Zu viele Fehlversuche'), 'nach 5 Fehlversuchen von dieser IP gesperrt');
$r = $x->login($ADMIN, $ADMIN_PW);
ok(str_ends_with($r['loc'], 'app.php'), 'anderer Benutzer von derselben IP nicht betroffen');

echo PHP_EOL . ($fails ? "FEHLGESCHLAGEN: $fails von $count Tests" : "Alle $count Tests bestanden") . PHP_EOL;
exit($fails ? 1 : 0);

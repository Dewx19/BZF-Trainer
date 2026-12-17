<?php
declare(strict_types=1);

// Gemeinsamer Einstieg: Konfiguration, Datenbank, Session, Hilfsfunktionen.
// config.php wird beim Deploy aus den GitHub-Secrets erzeugt und nie eingecheckt.

$cfgFile = __DIR__ . '/config.php';
if (!is_file($cfgFile)) {
    http_response_code(500);
    exit('Konfiguration fehlt (includes/config.php). Bitte über GitHub Actions deployen oder config.example.php kopieren.');
}
$CFG = require $cfgFile;
$CFG += ['https_only' => true, 'db_port' => 3306, 'timezone' => 'Europe/Berlin'];
// Datenbank speichert UTC; Datumsangaben auf den Seiten (date()) in deutscher Zeit
date_default_timezone_set($CFG['timezone']);

const SESSION_IDLE_SECONDS     = 60 * 60;       // 60 Minuten ohne Aktivität
const SESSION_ABSOLUTE_SECONDS = 24 * 60 * 60;  // spätestens nach 24 Stunden neu anmelden

const TOPICS = [
    1  => ['Rechtsgrundlagen & Zeugnisse', 1, 11],
    2  => ['Begriffe, Abkürzungen, Q-Gruppen', 12, 33],
    3  => ['Meldungsarten & Rangfolge', 34, 43],
    4  => ['Übermittlung & Rufzeichen', 44, 63],
    5  => ['Redewendungen & Anrufe', 64, 92],
    6  => ['Hörbereitschaft, Funktest, Wiederholen', 93, 111],
    7  => ['Standort-, Start-, Landemeldungen', 112, 121],
    8  => ['Wetter (Bewölkung, CAVOK, ATIS, SIGMET)', 122, 135],
    9  => ['Not, Dringlichkeit, Funkausfall', 136, 152],
    10 => ['Funktechnik & Frequenzen', 153, 163],
    11 => ['Flugsicherung & Maßeinheiten', 164, 175],
    12 => ['Luftverkehrsregeln & Signale', 176, 206],
    13 => ['Luftraum, Sichtflug, Ausrüstung', 207, 232],
    14 => ['Funknavigation (VOR, NDB, Peilung, GPS)', 233, 261],
];

function db(): PDO
{
    static $pdo = null;
    global $CFG;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $CFG['db_host'], (int)$CFG['db_port'], $CFG['db_name']);
        $pdo = new PDO($dsn, $CFG['db_user'], $CFG['db_pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}

/** Pfad der Anwendung, z. B. "/BZF-Trainer/" – Cookies gelten nur dort. */
function base_path(): string
{
    $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
    return rtrim($dir, '/') . '/';
}

function start_session(): void
{
    global $CFG;
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name('bzf_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => base_path(),
        // Produktion: Cookie nur über HTTPS. Für lokale Tests kann https_only=false gesetzt werden.
        'secure'   => $CFG['https_only'] ? true : $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string)SESSION_IDLE_SECONDS);
    session_start();
}

/** Nach erfolgreichem Login: neue Session-ID, Zeitstempel und Session-Version setzen. */
function establish_session(int $uid, int $version): void
{
    start_session();
    session_regenerate_id(true);
    $_SESSION = [
        'uid'     => $uid,
        'ver'     => $version,
        'created' => time(),
        'seen'    => time(),
        'csrf'    => bin2hex(random_bytes(32)),
    ];
}

function destroy_session(): void
{
    start_session();
    $_SESSION = [];
    $p = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
    session_destroy();
}

/**
 * Erhöht die Session-Version eines Benutzers. Damit werden alle anderen Sessions ungültig.
 * Ist $keepCurrent gesetzt, bleibt die laufende Session (des Benutzers selbst) gültig.
 */
function bump_session_version(int $uid, bool $keepCurrent): void
{
    db()->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ?')->execute([$uid]);
    if ($keepCurrent) keep_own_session($uid);
}

/**
 * Nach einer Änderung, die session_version im selben UPDATE erhöht hat (atomar mit Passwort, Status usw.):
 * Betrifft die Änderung den angemeldeten Benutzer selbst, bleibt seine laufende Session gültig.
 */
function keep_own_session(int $uid): void
{
    if ((int)($_SESSION['uid'] ?? 0) !== $uid) return;
    $st = db()->prepare('SELECT session_version FROM users WHERE id = ?');
    $st->execute([$uid]);
    session_regenerate_id(true);
    $_SESSION['ver'] = (int)$st->fetchColumn();
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function csrf_valid(?string $token): bool
{
    start_session();
    return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

function csrf_check(?string $token): void
{
    if (!csrf_valid($token)) {
        http_response_code(403);
        exit('Ungültige Anfrage (CSRF). Bitte Seite neu laden.');
    }
}

function current_user(): ?array
{
    static $user = false;
    if ($user !== false) return $user;
    start_session();
    $user = null;
    if (empty($_SESSION['uid'])) return null;

    $now = time();
    $expired = ($now - (int)($_SESSION['seen'] ?? 0)) > SESSION_IDLE_SECONDS
            || ($now - (int)($_SESSION['created'] ?? 0)) > SESSION_ABSOLUTE_SECONDS;

    $st = db()->prepare('SELECT id, username, display_name, role, active, must_change_password, session_version FROM users WHERE id = ?');
    $st->execute([$_SESSION['uid']]);
    $u = $st->fetch();

    if ($expired || !$u || (int)$u['active'] !== 1 || (int)$u['session_version'] !== (int)($_SESSION['ver'] ?? -1)) {
        destroy_session();
        return null;
    }
    $_SESSION['seen'] = $now;
    $user = $u;
    return $user;
}

function require_login(bool $allowPwChange = false): array
{
    $u = current_user();
    if (!$u) { header('Location: login.php'); exit; }
    if (!$allowPwChange && (int)$u['must_change_password'] === 1) { header('Location: account.php'); exit; }
    return $u;
}

function require_admin(): array
{
    $u = require_login();
    if ($u['role'] !== 'admin') { http_response_code(403); exit('Kein Zugriff.'); }
    return $u;
}

function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    // Seiten enthalten persönliche Daten (Lernstand, Startpasswörter) – nie zwischenspeichern
    header('Cache-Control: no-store, max-age=0');
    header('Pragma: no-cache');
    header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; font-src 'self'; img-src 'self' data:; script-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");
}

function page_head(string $title, ?array $user = null): void
{
    security_headers();
    $nav = '';
    if ($user) {
        $name = h($user['display_name'] ?: $user['username']);
        $admin = $user['role'] === 'admin' ? '<a href="admin.php">Benutzer</a>' : '';
        $nav = '<div class="usr"><a href="app.php">Trainer</a>' . $admin
             . '<a href="account.php">' . $name . '</a>'
             . '<form method="post" action="logout.php"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><button>Abmelden</button></form></div>';
    }
    echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . h($title) . '</title>'
       . '<link rel="stylesheet" href="assets/style.css?v=4">'
       . '</head><body>'
       . '<header class="top"><div class="wrap topin"><a class="brand" href="app.php">BZF Prüfungstrainer</a>' . $nav . '</div></header>';
}

function page_foot(): void
{
    echo '<footer class="wrap foot-note">BZF Prüfungstrainer · erstellt von Patrick Brandt · Fragen: Katalog der Bundesnetzagentur, gültig ab 01.05.2024</footer></body></html>';
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

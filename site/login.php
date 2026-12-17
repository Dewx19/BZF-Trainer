<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

if (current_user()) { header('Location: app.php'); exit; }

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check($_POST['csrf'] ?? null);
    // Eingaben begrenzen (bcrypt nutzt ohnehin nur 72 Byte; lange Eingaben kosten nur Rechenzeit)
    $username = mb_substr(trim((string)($_POST['username'] ?? '')), 0, 64);
    $password = substr((string)($_POST['password'] ?? ''), 0, 1024);
    $ip = client_ip();
    $pdo = db();

    // Versuche je IP und je Benutzername nacheinander abarbeiten, damit parallele Anfragen die Sperren
    // nicht umgehen. Feste Reihenfolge (erst IP, dann Benutzer) vermeidet gegenseitiges Blockieren.
    $locks = ['bzf_login_ip_' . md5($ip), 'bzf_login_u_' . md5(mb_strtolower($username))];
    $held = [];
    $getLock = $pdo->prepare('SELECT GET_LOCK(?, 10)');
    foreach ($locks as $l) {
        $getLock->execute([$l]);
        if ((int)$getLock->fetchColumn() !== 1) break; // Timeout oder Fehler
        $held[] = $l;
    }
    $releaseLocks = function () use ($pdo, &$held) {
        foreach (array_reverse($held) as $l) $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$l]);
        $held = [];
    };

    if (count($held) !== count($locks)) {
        $releaseLocks();
        $error = 'Gerade laufen sehr viele Anmeldeversuche. Bitte in einem Moment erneut versuchen.';
    } else {

    // Sperren in 15 Minuten:
    //  - 5 Fehlversuche für diesen Benutzer von dieser IP (Fremde können dich so nicht aussperren)
    //  - 50 Fehlversuche für diesen Benutzer insgesamt (verteilte Angriffe)
    //  - 20 Fehlversuche von dieser IP für beliebige Benutzer
    $st = $pdo->prepare('SELECT
        SUM(username = ? AND ip = ?) AS by_user_ip, SUM(username = ?) AS by_user, SUM(ip = ?) AS by_ip
        FROM login_attempts WHERE success = 0 AND attempted_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE AND (username = ? OR ip = ?)');
    $st->execute([$username, $ip, $username, $ip, $username, $ip]);
    $c = $st->fetch();

    if ((int)$c['by_user_ip'] >= 5 || (int)$c['by_user'] >= 50 || (int)$c['by_ip'] >= 20) {
        $releaseLocks();
        $error = 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.';
    } else {
        $st = $pdo->prepare('SELECT id, password_hash, active, session_version FROM users WHERE username = ?');
        $st->execute([$username]);
        $u = $st->fetch();
        // Immer ein Hash prüfen, damit die Antwortzeit nichts über existierende Namen verrät
        $hash = $u['password_hash'] ?? '$2y$10$nR7QyYNVBC9URA0tIqnpfe5/JpJR5X0KgQQj94n/OuZvTSYXcVhKG';
        $ok = password_verify($password, $hash) && $u && (int)$u['active'] === 1;

        $pdo->prepare('INSERT INTO login_attempts (username, ip, success) VALUES (?,?,?)')
            ->execute([$username, $ip, $ok ? 1 : 0]);
        if (!$ok) usleep(random_int(400000, 900000)); // bremst automatisiertes Durchprobieren
        $releaseLocks();

        if ($ok) {
            if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $u['id']]);
            }
            $pdo->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$u['id']]);
            establish_session((int)$u['id'], (int)$u['session_version']);
            header('Location: app.php');
            exit;
        }
        $error = 'Benutzername oder Passwort falsch.';
    }
    } // Ende: Locks erhalten
}

page_head('Anmelden – BZF Prüfungstrainer');
?>
<main class="login">
  <section class="login-art" aria-hidden="true">
    <svg viewBox="0 0 400 400">
      <circle cx="200" cy="200" r="150" fill="none" stroke="currentColor" stroke-width="10" stroke-dasharray="40 22"/>
      <circle cx="200" cy="200" r="96" fill="none" stroke="currentColor" stroke-width="3" opacity=".6"/>
      <path d="M200 30v340M30 200h340" stroke="currentColor" stroke-width="3" opacity=".5"/>
      <path d="M200 138l52 94H148z" fill="currentColor"/>
    </svg>
    <p>261 Fragen · BZF I &amp; BZF II · Katalog 2024</p>
  </section>
  <section class="login-box">
    <h1>Anmelden</h1>
    <p class="muted">Melde dich an, um weiterzulernen. Dein Lernstand wird auf dem Server gespeichert und ist auf jedem Gerät verfügbar.</p>
    <?php if ($error): ?><p class="alert" role="alert"><?= h($error) ?></p><?php endif; ?>
    <form method="post" action="login.php" class="form">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <label for="username">Benutzername</label>
      <input id="username" name="username" autocomplete="username" required autofocus value="<?= h($username) ?>">
      <label for="password">Passwort</label>
      <input id="password" name="password" type="password" autocomplete="current-password" required>
      <button class="btn" type="submit">Anmelden</button>
    </form>
    <p class="muted small">Noch keinen Zugang? Den legt dir der Administrator an.</p>
  </section>
</main>
<?php page_foot();

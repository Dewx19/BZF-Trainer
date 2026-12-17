<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$user = require_login(true);
$must = (int)$user['must_change_password'] === 1;
$msg = ''; $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check($_POST['csrf'] ?? null);
    $pdo = db();
    $action = $_POST['action'] ?? '';

    if ($action === 'name') {
        $name = trim((string)($_POST['display_name'] ?? ''));
        $pdo->prepare('UPDATE users SET display_name = ? WHERE id = ?')
            ->execute([$name !== '' ? mb_substr($name, 0, 100) : null, $user['id']]);
        header('Location: account.php?ok=name'); exit;
    }

    if ($action === 'password') {
        $old = (string)($_POST['old'] ?? '');
        $new = (string)($_POST['new'] ?? '');
        $rep = (string)($_POST['repeat'] ?? '');
        $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $st->execute([$user['id']]);
        if (!password_verify($old, (string)$st->fetchColumn())) $err = 'Das aktuelle Passwort stimmt nicht.';
        elseif (mb_strlen($new) < 10) $err = 'Das neue Passwort muss mindestens 10 Zeichen lang sein.';
        elseif ($new !== $rep) $err = 'Die beiden neuen Passwörter stimmen nicht überein.';
        elseif ($new === $old) $err = 'Bitte ein anderes Passwort als bisher wählen.';
        else {
            // Passwort und Session-Version in einem Schritt: alle anderen Sessions (z. B. ein gestohlenes Cookie)
            // werden ungültig, die eigene bleibt bestehen
            $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 0, session_version = session_version + 1 WHERE id = ?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
            keep_own_session((int)$user['id']);
            header('Location: ' . ($must ? 'app.php' : 'account.php?ok=pw')); exit;
        }
    }

    if ($action === 'logout_others') {
        bump_session_version((int)$user['id'], true);
        header('Location: account.php?ok=others'); exit;
    }

    if ($action === 'reset_progress') {
        // Neue Lernstand-Version: Antworten, die andere Geräte noch aus der Zeit vor dem Reset nachreichen,
        // werden gespeichert, verändern den neuen Lernstand aber nicht
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET progress_version = progress_version + 1 WHERE id = ?')->execute([$user['id']]);
        $pdo->prepare('DELETE FROM progress WHERE user_id = ?')->execute([$user['id']]);
        $pdo->commit();
        header('Location: account.php?ok=reset'); exit;
    }
}

$ok = $_GET['ok'] ?? '';
if ($ok === 'name') $msg = 'Anzeigename gespeichert.';
if ($ok === 'pw') $msg = 'Passwort geändert. Alle anderen Geräte wurden abgemeldet.';
if ($ok === 'others') $msg = 'Alle anderen Geräte wurden abgemeldet.';
if ($ok === 'reset') $msg = 'Lernstand zurückgesetzt.';

$st = db()->prepare('SELECT COUNT(*) AS total, COALESCE(SUM(correct),0) AS correct, MAX(finished_at) AS last FROM exams WHERE user_id = ?');
$st->execute([$user['id']]);
$ex = $st->fetch();

page_head('Konto – BZF Prüfungstrainer', $must ? null : $user);
?>
<main class="wrap page">
  <h1>Konto</h1>
  <?php if ($must): ?><p class="alert info">Bitte lege zuerst ein eigenes Passwort fest.</p><?php endif; ?>
  <?php if ($msg): ?><p class="alert ok"><?= h($msg) ?></p><?php endif; ?>
  <?php if ($err): ?><p class="alert" role="alert"><?= h($err) ?></p><?php endif; ?>

  <div class="grid2">
    <form method="post" class="panel form">
      <h2>Passwort ändern</h2>
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="action" value="password">
      <label for="old">Aktuelles Passwort</label>
      <input id="old" name="old" type="password" autocomplete="current-password" required>
      <label for="new">Neues Passwort (mind. 10 Zeichen)</label>
      <input id="new" name="new" type="password" autocomplete="new-password" minlength="10" required>
      <label for="repeat">Neues Passwort wiederholen</label>
      <input id="repeat" name="repeat" type="password" autocomplete="new-password" minlength="10" required>
      <button class="btn" type="submit">Passwort speichern</button>
    </form>

    <?php if (!$must): ?>
    <div>
      <form method="post" class="panel form">
        <h2>Anzeigename</h2>
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="name">
        <label for="display_name">Name</label>
        <input id="display_name" name="display_name" maxlength="100" value="<?= h($user['display_name']) ?>">
        <button class="btn" type="submit">Speichern</button>
      </form>
      <div class="panel">
        <h2>Probeprüfungen</h2>
        <p><?= (int)$ex['total'] ?> abgelegt<?= $ex['last'] ? ', zuletzt am ' . h(date('d.m.Y', strtotime($ex['last'] . ' UTC'))) : '' ?>.</p>
        <form method="post" data-confirm="Wirklich den gesamten Lernstand löschen? Das lässt sich nicht rückgängig machen.">
          <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
          <input type="hidden" name="action" value="reset_progress">
          <button class="btn alt" type="submit">Lernstand zurücksetzen</button>
        </form>
      </div>
      <div class="panel">
        <h2>Sitzungen</h2>
        <p class="muted">Du wirst nach 60 Minuten ohne Aktivität und spätestens nach 24 Stunden automatisch abgemeldet.</p>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
          <input type="hidden" name="action" value="logout_others">
          <button class="btn alt" type="submit">Auf allen anderen Geräten abmelden</button>
        </form>
      </div>
    </div>
    <?php endif; ?>
  </div>
</main>
<script src="assets/forms.js?v=1"></script>
<?php page_foot();

<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$me = require_admin();
$pdo = db();
$msg = ''; $err = ''; $tempPw = null;

function gen_password(): string
{
    $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $s = '';
    for ($i = 0; $i < 14; $i++) $s .= $chars[random_int(0, strlen($chars) - 1)];
    return $s;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check($_POST['csrf'] ?? null);
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($action === 'create') {
        $username = trim((string)($_POST['username'] ?? ''));
        $display = trim((string)($_POST['display_name'] ?? ''));
        $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'user';
        if (!preg_match('/^[A-Za-z0-9._@-]{3,64}$/', $username)) {
            $err = 'Benutzername: 3–64 Zeichen, nur Buchstaben, Ziffern und . _ @ -';
        } else {
            $st = $pdo->prepare('SELECT 1 FROM users WHERE username = ?');
            $st->execute([$username]);
            if ($st->fetch()) $err = 'Diesen Benutzernamen gibt es schon.';
            else {
                $tempPw = gen_password();
                $pdo->prepare('INSERT INTO users (username, display_name, password_hash, role, must_change_password) VALUES (?,?,?,?,1)')
                    ->execute([$username, $display !== '' ? $display : null, password_hash($tempPw, PASSWORD_DEFAULT), $role]);
                $msg = "Benutzer „{$username}“ angelegt.";
            }
        }
    } elseif ($id > 0 && $id === (int)$me['id'] && in_array($action, ['toggle', 'delete', 'role'], true)) {
        $err = 'Das eigene Konto kann hier nicht gesperrt, gelöscht oder herabgestuft werden.';
    } elseif ($action === 'reset_pw' && $id > 0) {
        $tempPw = gen_password();
        // Passwort und Session-Version atomar: alle Sessions dieses Benutzers enden (z. B. bei kompromittiertem Konto)
        $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 1, session_version = session_version + 1 WHERE id = ?')
            ->execute([password_hash($tempPw, PASSWORD_DEFAULT), $id]);
        keep_own_session($id);
        $msg = 'Neues Startpasswort erzeugt, alle Sitzungen des Benutzers beendet.';
    } elseif ($action === 'toggle' && $id > 0) {
        // Mit der Session-Version: Eine alte Sitzung wird nach dem Entsperren nicht wieder gültig
        $pdo->prepare('UPDATE users SET active = 1 - active, session_version = session_version + 1 WHERE id = ?')->execute([$id]);
        $msg = 'Status geändert, alle Sitzungen des Benutzers beendet.';
    } elseif ($action === 'role' && $id > 0) {
        // Rolle und Session-Version atomar: neue Rechte gelten erst nach erneutem Login
        $pdo->prepare("UPDATE users SET role = IF(role = 'admin', 'user', 'admin'), session_version = session_version + 1 WHERE id = ?")->execute([$id]);
        $msg = 'Rolle geändert, der Benutzer muss sich neu anmelden.';
    } elseif ($action === 'delete' && $id > 0) {
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        $msg = 'Benutzer gelöscht.';
    }
    if ($tempPw !== null && $id > 0) {
        $st = $pdo->prepare('SELECT username FROM users WHERE id = ?');
        $st->execute([$id]);
        $msg .= ' Benutzer: ' . $st->fetchColumn();
    }
}

$users = $pdo->query("SELECT u.id, u.username, u.display_name, u.role, u.active, u.must_change_password,
        u.created_at, u.last_login_at,
        (SELECT COUNT(*) FROM progress p WHERE p.user_id = u.id AND p.box >= 3) AS sure,
        (SELECT COUNT(*) FROM exams e WHERE e.user_id = u.id) AS exams
    FROM users u ORDER BY u.username")->fetchAll();

$fmt = fn(?string $d) => $d ? date('d.m.Y H:i', strtotime($d . ' UTC')) : '–';

page_head('Benutzer – BZF Prüfungstrainer', $me);
?>
<main class="wrap page">
  <h1>Benutzer</h1>
  <?php if ($msg): ?><p class="alert ok"><?= h($msg) ?></p><?php endif; ?>
  <?php if ($tempPw): ?>
    <p class="alert info">Startpasswort (wird nur jetzt angezeigt, beim ersten Login muss es geändert werden):
      <code class="pw"><?= h($tempPw) ?></code></p>
  <?php endif; ?>
  <?php if ($err): ?><p class="alert" role="alert"><?= h($err) ?></p><?php endif; ?>

  <form method="post" class="panel form inline">
    <h2>Neuer Benutzer</h2>
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="create">
    <div class="fields">
      <div><label for="username">Benutzername</label><input id="username" name="username" required pattern="[A-Za-z0-9._@\-]{3,64}"></div>
      <div><label for="display_name">Anzeigename</label><input id="display_name" name="display_name" maxlength="100"></div>
      <div><label for="role">Rolle</label><select id="role" name="role"><option value="user">Benutzer</option><option value="admin">Administrator</option></select></div>
    </div>
    <button class="btn" type="submit">Anlegen und Startpasswort erzeugen</button>
  </form>

  <div class="scroll panel">
    <table class="stack">
      <thead><tr><th>Benutzer</th><th>Rolle</th><th>Status</th><th>Sicher</th><th>Prüfungen</th><th>Letzter Login</th><th>Aktionen</th></tr></thead>
      <tbody>
      <?php foreach ($users as $u): $self = (int)$u['id'] === (int)$me['id']; ?>
        <tr>
          <td><strong><?= h($u['username']) ?></strong><?= $u['display_name'] ? '<br><span class="muted">' . h($u['display_name']) . '</span>' : '' ?></td>
          <td><?= $u['role'] === 'admin' ? 'Administrator' : 'Benutzer' ?></td>
          <td><?= (int)$u['active'] ? ((int)$u['must_change_password'] ? 'Startpasswort' : 'aktiv') : '<span class="bad">gesperrt</span>' ?></td>
          <td><?= (int)$u['sure'] ?> / 261</td>
          <td><?= (int)$u['exams'] ?></td>
          <td><?= h($fmt($u['last_login_at'])) ?></td>
          <td class="acts">
            <?php foreach ([['reset_pw', 'Passwort zurücksetzen', false]] + ($self ? [] : [1 => ['toggle', (int)$u['active'] ? 'Sperren' : 'Entsperren', false], 2 => ['role', $u['role'] === 'admin' ? 'Zum Benutzer' : 'Zum Admin', false], 3 => ['delete', 'Löschen', true]]) as [$act, $label, $danger]): ?>
              <form method="post"<?= $danger || $act === 'reset_pw' ? ' data-confirm="1"' : '' ?>>
                <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="<?= $act ?>">
                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                <button class="mini<?= $danger ? ' danger' : '' ?>" type="submit"><?= h($label) ?></button>
              </form>
            <?php endforeach; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</main>
<script src="assets/forms.js?v=1"></script>
<script src="assets/stack.js?v=1"></script>
<?php page_foot();

<?php
declare(strict_types=1);
// Wird vom Deploy-Workflow per POST mit dem Header "X-Migrate-Token" aufgerufen.
// Legt Tabellen an, spielt den Fragenkatalog ein und erzeugt den ersten Admin.
// Mehrfaches Ausführen ist unbedenklich.

require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$token = (string)($_SERVER['HTTP_X_MIGRATE_TOKEN'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST'
    || empty($CFG['migrate_token']) || strlen($CFG['migrate_token']) < 24
    || !hash_equals($CFG['migrate_token'], $token)) {
    http_response_code(404);
    exit('{"error":"not found"}');
}

$log = [];
try {
    $pdo = db();
    // Nie zwei Migrationen gleichzeitig (z. B. zwei Deploys kurz nacheinander)
    if ((int)$pdo->query("SELECT GET_LOCK('bzf_migrate', 30)")->fetchColumn() !== 1) {
        http_response_code(409);
        exit('{"ok":false,"error":"Eine andere Migration läuft gerade."}');
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(100) NOT NULL PRIMARY KEY,
        applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

    $done = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    $files = glob(__DIR__ . '/includes/migrations/*.sql');
    sort($files);
    foreach ($files as $f) {
        $v = basename($f, '.sql');
        if (in_array($v, $done, true)) continue;
        $sql = preg_replace('/^\s*--.*$/m', '', (string)file_get_contents($f));
        // DDL wird in MySQL/MariaDB sofort festgeschrieben (impliziter Commit). Bricht eine Migration
        // mittendrin ab, sind frühere Schritte schon angewendet. Damit ein erneuter Lauf trotzdem durchgeht,
        // gelten "existiert bereits"/"existiert nicht" als erledigter Schritt.
        $skippable = [
            1050, // Tabelle existiert bereits
            1060, // Spalte existiert bereits
            1061, // Index existiert bereits
            1091, // zu löschende Spalte/Index existiert nicht
            1826, // Fremdschlüssel existiert bereits
        ];
        $skipped = 0;
        foreach (preg_split('/;\s*(\r?\n|$)/', $sql) as $stmt) {
            if (trim($stmt) === '') continue;
            try {
                $pdo->exec($stmt);
            } catch (PDOException $e) {
                if (!in_array((int)($e->errorInfo[1] ?? 0), $skippable, true)) throw $e;
                $skipped++;
            }
        }
        $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$v]);
        $log[] = "Migration $v angewendet" . ($skipped ? " ($skipped Schritte waren bereits vorhanden)" : '');
    }

    // Themenbereiche und Fragen (Upsert, damit Katalogkorrekturen übernommen werden)
    $pdo->beginTransaction();
    $st = $pdo->prepare('INSERT INTO topics (id, name, first_no, last_no) VALUES (?,?,?,?)
        ON DUPLICATE KEY UPDATE name=VALUES(name), first_no=VALUES(first_no), last_no=VALUES(last_no)');
    foreach (TOPICS as $id => [$name, $a, $b]) $st->execute([$id, $name, $a, $b]);

    $qs = json_decode((string)file_get_contents(__DIR__ . '/includes/data/questions.json'), true, 512, JSON_THROW_ON_ERROR);
    $st = $pdo->prepare('INSERT INTO questions (id, catalog, topic_id, text, answer_a, answer_b, answer_c, answer_d)
        VALUES (?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE catalog=VALUES(catalog), topic_id=VALUES(topic_id), text=VALUES(text),
          answer_a=VALUES(answer_a), answer_b=VALUES(answer_b), answer_c=VALUES(answer_c), answer_d=VALUES(answer_d)');
    foreach ($qs as $q) {
        $topic = 0;
        foreach (TOPICS as $id => [, $a, $b]) if ($q['n'] >= $a && $q['n'] <= $b) $topic = $id;
        $st->execute([$q['n'], '2024', $topic, $q['q'], $q['a'][0], $q['a'][1], $q['a'][2], $q['a'][3]]);
    }
    $pdo->commit();
    $log[] = count($qs) . ' Fragen eingespielt';

    // Erster Admin, nur wenn die Benutzertabelle leer ist
    $users = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($users === 0 && !empty($CFG['admin_user']) && !empty($CFG['admin_pass'])) {
        $pdo->prepare('INSERT INTO users (username, display_name, password_hash, role, must_change_password) VALUES (?,?,?,?,1)')
            ->execute([$CFG['admin_user'], $CFG['admin_user'], password_hash($CFG['admin_pass'], PASSWORD_DEFAULT), 'admin']);
        $log[] = 'Admin-Benutzer angelegt (Passwortwechsel beim ersten Login)';
    }

    // Login-Protokoll nach 90 Tagen aufräumen
    $pdo->exec('DELETE FROM login_attempts WHERE attempted_at < UTC_TIMESTAMP() - INTERVAL 90 DAY');

    // Versionen der Produktivumgebung, damit die CI-Testmatrix dazu passt
    $env = ['php' => PHP_VERSION, 'db' => (string)$pdo->query('SELECT VERSION()')->fetchColumn()];
    echo json_encode(['ok' => true, 'log' => $log, 'env' => $env], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    // Details nur ins Server-Log; nach außen nur eine Referenz zum Nachschlagen
    $ref = bin2hex(random_bytes(4));
    error_log("BZF migrate [$ref]: " . $e->getMessage());
    echo json_encode(['ok' => false, 'log' => $log, 'error' => "Migration fehlgeschlagen, Details im PHP-Fehlerlog unter Referenz $ref"], JSON_UNESCAPED_UNICODE);
} finally {
    if (isset($pdo)) $pdo->query("SELECT RELEASE_LOCK('bzf_migrate')");
}

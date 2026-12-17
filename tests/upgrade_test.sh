#!/usr/bin/env bash
# Upgrade-Test: Datenbank im Stand von Version 1.0 mit Daten → aktuelle Migrationen.
# Prüft außerdem, dass eine mittendrin abgebrochene Migration beim nächsten Lauf durchgeht (NEW-03).
#
# Erwartet: laufenden PHP-Server der aktuellen Version unter $BASE_URL, leere Datenbank $DB_NAME,
# MySQL-Client-Aufruf in $MYSQL (z. B. "mysql -h127.0.0.1 -uroot -proot"), $MIGRATE_TOKEN.
# Hinterlässt eine leere Datenbank.
set -euo pipefail
cd "$(dirname "$0")/.."

: "${BASE_URL:?}" "${MIGRATE_TOKEN:?}" "${DB_NAME:?}" "${MYSQL:?}"
sql() { $MYSQL "$DB_NAME" -N -e "$1"; }
fails=0
ok() { if [ "$1" = "$2" ]; then echo "  ✓ $3"; else echo "  ✗ $3 (erwartet '$2', erhalten '$1')"; fails=$((fails+1)); fi; }
migrate() { curl -s -X POST -H "X-Migrate-Token: $MIGRATE_TOKEN" "$1/migrate.php"; }

echo; echo "Upgrade von Version 1.0"
# Kopie der App, die nur die Migration von Version 1.0 kennt
OLD=$(mktemp -d)
cp -r site/. "$OLD/"
find "$OLD/includes/migrations" -name '*.sql' ! -name '001_*' -delete
php -S 127.0.0.1:8001 -t "$OLD" > /tmp/old-server.log 2>&1 &
OLDPID=$!
trap 'kill $OLDPID 2>/dev/null || true; rm -rf "$OLD"' EXIT
for i in $(seq 1 20); do curl -fsS -o /dev/null http://127.0.0.1:8001/login.php 2>/dev/null && break; sleep 0.3; done

r=$(migrate http://127.0.0.1:8001)
ok "$(echo "$r" | grep -c '001_init angewendet')" 1 "Datenbank im Stand 1.0 angelegt"
uid=$(sql "SELECT id FROM users LIMIT 1")
sql "INSERT INTO progress (user_id, question_id, box, seen_count, correct_count) VALUES ($uid, 10, 2, 2, 2)"
sql "INSERT INTO exams (user_id, total, correct) VALUES ($uid, 30, 20)"
sql "INSERT INTO answers (user_id, question_id, chosen, correct, mode) VALUES ($uid, 10, 'A', 1, 'practice')"

r=$(migrate "$BASE_URL")
echo "    $r"
ok "$(sql "SELECT COUNT(*) FROM schema_migrations")" "$(ls site/includes/migrations/*.sql | wc -l | tr -d ' ')" "alle Migrationen angewendet"
ok "$(sql "SELECT box FROM progress WHERE user_id=$uid AND question_id=10")" 2 "bestehender Lernstand erhalten"
ok "$(sql "SELECT CONCAT(total,'/',correct,'/',kind) FROM exams WHERE user_id=$uid")" "30/20/custom" "bestehende Prüfung erhalten (Art: frei)"
ok "$(sql "SELECT CONCAT(session_version,'/',progress_version) FROM users WHERE id=$uid")" "1/1" "neue Spalten mit Standardwerten"
ok "$(sql "SELECT applied FROM answers WHERE user_id=$uid")" 1 "bestehende Antworten gelten als angewendet"
ok "$(sql "SELECT TIMESTAMPDIFF(HOUR, updated_at, due_at) BETWEEN 23 AND 25 FROM progress WHERE user_id=$uid AND question_id=10")" 1 "Fälligkeit bestehender Lernstände aus Stufe abgeleitet (Stufe 2 → 1 Tag)"

echo; echo "Abgebrochene Migration wiederholen"
# Zustand nach einem Abbruch mitten in 003: erste Spalte schon da, Rest fehlt, nicht als angewendet markiert
sql "ALTER TABLE answers DROP COLUMN applied"
sql "DELETE FROM schema_migrations WHERE version LIKE '003%'"
r=$(migrate "$BASE_URL")
echo "    $r"
ok "$(echo "$r" | grep -c '"ok":true')" 1 "erneuter Lauf erfolgreich"
ok "$(echo "$r" | grep -c 'bereits vorhanden')" 1 "bereits vorhandene Schritte erkannt und übersprungen"
ok "$(sql "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$DB_NAME' AND TABLE_NAME='answers' AND COLUMN_NAME='applied'")" 1 "fehlender Schritt nachgeholt"

# Aufräumen für die Funktionstests
$MYSQL -e "DROP DATABASE \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\`;"

echo
if [ $fails -gt 0 ]; then echo "FEHLGESCHLAGEN: $fails Upgrade-Tests"; exit 1; fi
echo "Alle Upgrade-Tests bestanden"

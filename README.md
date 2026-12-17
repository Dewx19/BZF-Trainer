# BZF Prüfungstrainer

Web-App zum Lernen der 261 Kenntnisfragen für das **BZF I / BZF II** (Fragenkatalog der Bundesnetzagentur, gültig ab 01.05.2024).

Erstellt von **Patrick Brandt**. Live: https://gabriel19.de/BZF-Trainer/

## Funktionen

- **Login** mit Benutzerverwaltung (kein offenes Registrieren – Konten legt ein Administrator an, Startpasswort muss beim ersten Login geändert werden)
- **Admin-Notizen** je Benutzer (bis 2.000 Zeichen) in der Benutzerübersicht, mit letzter Änderung und Autor – für den Benutzer selbst nie sichtbar
- **Üben** in sechs Modi:
  - **Lernplan** (Standard, Spaced Repetition): fällige Wiederholungen, gewichtet nach Stufe; neue Fragen mischen sich ein (im Mittel jede vierte), auch wenn viele Fragen fällig sind
  - **Adaptiv**: alle Fragen möglich, Gewicht 6 − Stufe (Stufe 0 sechsmal so oft wie Stufe 5)
  - **Zufällig**: alle Fragen gleich wahrscheinlich
  - **Kompletter Durchlauf**: jede Frage des Bereichs genau einmal in zufälliger Reihenfolge, Stand bleibt über Neuladen erhalten
  - **Nur unsichere** (Stufe 0–2, gewichtet) und **Fehlertraining** (zuletzt falsch)
  - Die letzten 20 gezeigten Fragen werden nicht wiederholt (bleibt über Neuladen erhalten); Modus und Themenbereich werden gemerkt
- **Spaced Repetition: Richtig zur fälligen Zeit → eine Stufe höher, nächste Wiederholung nach 10 Minuten, 1, 3, 7 bzw. 14 Tagen; ab Stufe 3 gilt eine Frage als sicher. Falsch → Stufe 0, sofort wieder fällig. Vorzeitiges Wiederholen ist möglich, hebt die Stufe aber nicht an. Daneben freies Üben, nur unsichere oder nur zuletzt falsche Fragen.
- **Karteikarten** zum Selbstabfragen, mit Modus Adaptiv, Zufällig, Unsichere oder Fehlertraining (in der Statistik getrennt als `cards` gespeichert)
- **Prüfungssimulation**: 100 zufällige Fragen, 60 Minuten, bestanden ab 75 richtigen Antworten, unbeantwortet = falsch, Fragenübersicht mit Markierungen, automatische Abgabe bei Zeitablauf, läuft nach Neuladen weiter
- **Freier Test** mit 20–261 Fragen ohne Zeitlimit
- **Lernstand**: Prüfungsbereitschaft (Faustregel: ≥ 90 % der Fragen sicher, ≤ 5 offene Fehler, letzte 3 Simulationen bestanden mit Ø ≥ 85 %), Vorschau der Wiederholungen für 7 Tage, Trefferquote getrennt nach Üben, Prüfungen und Karteikarten, häufigste Fehler, Fortschritt je Themenbereich, Prüfungsverlauf
- **Katalog** mit Suche (`#12` findet genau Frage 12), eigener Stufe, Fälligkeit und Antwortverlauf je Frage
- Lernstand liegt in der Datenbank. Antworten, die wegen Verbindungsproblemen nicht übertragen wurden, bleiben im Browser (IndexedDB, ein Datensatz je Antwort, auch über mehrere Tabs) gespeichert und werden automatisch nachgereicht – auch nach Neustart des Browsers. Jede Antwort hat eine eindeutige ID und zählt nur einmal. Kann der Browser nichts dauerhaft speichern, erscheint eine Warnung.
- Lernstand zurücksetzen wirkt auf allen Geräten: Antworten, die ein Gerät noch aus der Zeit davor nachreicht, landen nur in der Historie.

Das Prüfungsformat (100 Fragen / 60 Minuten / 75 richtig) entspricht verbreiteten Beschreibungen der BZF-Theorieprüfung; verbindlich sind die Vorgaben der Bundesnetzagentur.

## Technik

- PHP **8.2 oder neuer** (produktiv: 8.4), Erweiterungen `pdo_mysql`, `mbstring`
- MariaDB **10.6+** (empfohlen 10.11 LTS oder 11.8 LTS) oder MySQL **8.0+** (empfohlen 8.4 LTS)
- Apache 2.4 mit `.htaccess` (`mod_rewrite`, `mod_authz_core`)
- Keine Abhängigkeiten: kein Composer, kein npm, kein Build-Schritt. Schriften (B612, SIL Open Font License) liegen lokal in `assets/fonts/` – es werden keine Daten an Google o. ä. übertragen.

```
site/                     ← wird auf den Webspace hochgeladen (= Document Root der App)
  index.php               Weiterleitung zu Login oder Trainer
  login.php / logout.php
  app.php                 Trainer-Oberfläche (assets/app.js, queue.js, select.js)
  api.php                 JSON-API (Fragen, Antworten, Prüfungen)
  account.php             Passwort, Anzeigename, andere Geräte abmelden, Lernstand zurücksetzen
  admin.php               Benutzerverwaltung (nur Admins)
  migrate.php             Datenbank-Migration (nur per POST mit Token)
  .htaccess               nur HTTPS, keine Verzeichnislisten
  assets/                 CSS, JavaScript, Schriften
  includes/               per .htaccess gesperrt
    bootstrap.php         Konfiguration, DB, Session, CSRF, Header
    config.php            wird beim Deploy aus den Secrets erzeugt (nicht im Repo)
    migrations/           SQL-Migrationen (001_…, 002_…)
    data/questions.json   Fragenkatalog 2024
tests/
  run.php                 Funktionstests gegen die API (101 Prüfungen)
  browser_test.py         Browser-Tests mit Playwright (Offline, mehrere Tabs, Neuladen, Prüfung, Durchlauf)
  select_test.js          Tests der Fragenauswahl mit Node (Verteilung, Wiederholungsschutz, Lernplan, Durchlauf)
  upgrade_test.sh         Upgrade einer Datenbank aus Version 1.0, abgebrochene Migration
  catalog.sha256          Prüfsumme des geprüften Fragenkatalogs
```

**Hinweis zum Webroot:** Der FTP-Zugang zeigt direkt auf das Verzeichnis der App, interne Dateien liegen deshalb in `includes/` und sind per `.htaccess` gesperrt. Der Deploy prüft nach jedem Upload automatisch, dass `includes/` von außen nicht abrufbar ist. Kann der Document Root beim Hoster auf einen Unterordner gelegt werden, wäre eine Struktur mit `includes/` außerhalb des Webroots noch robuster.

## Sicherheit

- Passwörter mit `password_hash()` (bcrypt), automatisches Rehashing
- Prepared Statements, HTML-Escaping, CSRF-Token für alle Formulare und API-Aufrufe
- Content-Security-Policy ohne externe Quellen, `Permissions-Policy`, `Cache-Control: no-store`
- Session-Cookie nur über HTTPS, `HttpOnly`, `SameSite=Lax`, auf den App-Pfad beschränkt
- Abmeldung nach 60 Minuten Inaktivität, spätestens nach 24 Stunden
- **Session-Versionierung:** Passwortwechsel, Passwort-Reset durch einen Admin und „Auf allen anderen Geräten abmelden“ beenden alle anderen Sitzungen sofort; Rollenwechsel erfordert neuen Login
- Login-Sperre für 15 Minuten nach 5 Fehlversuchen je Benutzer und IP, 50 je Benutzer gesamt oder 20 je IP; Versuche je Benutzer werden serialisiert, Fehlversuche verzögert
- `migrate.php` nur per POST mit Token (Vergleich mit `hash_equals`), serialisiert per Datenbanksperre, Fehlerdetails nur im Server-Log

## Datenbank

| Tabelle | Inhalt |
|---|---|
| `users` | Benutzer, Passwort-Hash, Rolle `user`/`admin`, aktiv, Passwortwechsel-Pflicht, `session_version`, `progress_version` |
| `topics` | 14 Themenbereiche mit Fragenbereich |
| `questions` | 261 Fragen, Antworten A–D (A ist laut Katalog immer richtig) |
| `progress` | Lernstand je Benutzer und Frage: Stufe 0–5, zuletzt falsch, Zähler, letzte Wiederholung, nächste Fälligkeit (`due_at`) |
| `answers` | jede Antwort mit Modus (Üben/Karteikarte/Prüfung), eindeutiger `event_id`, Lernstand-Version und ob sie in den Lernstand eingeflossen ist (`applied`) |
| `exams` | Prüfungen mit `client_id` (keine Doppelabgabe), Art (Simulation/frei), Dauer, bestanden |
| `user_notes` | Admin-Notiz je Benutzer, letzte Änderung und Autor; eigene Tabelle, nur `admin.php` greift darauf zu; wird mit dem Benutzer gelöscht |
| `login_attempts` | Login-Versuche für die Sperre, werden nach 90 Tagen gelöscht |
| `schema_migrations` | bereits angewendete Migrationen |

Neue Migrationen als `site/includes/migrations/006_….sql` ablegen; sie werden beim nächsten Deploy automatisch angewendet. Bricht eine Migration mittendrin ab, geht der nächste Lauf trotzdem durch: Schritte, deren Tabelle, Spalte oder Index schon existiert, werden übersprungen. Jede Migration sollte daher aus einzelnen `CREATE TABLE IF NOT EXISTS`/`ALTER TABLE … ADD …`-Schritten bestehen.

## Tests

- **`tests/run.php`** (ohne Bibliotheken): Fragenkatalog (Vollständigkeit, Stichproben, Prüfsumme), Migration, Sicherheits-Header, Login und Passwortwechsel, CSRF, Lernstand und Idempotenz, Teilfehler im Stapel, Lernstand-Reset mit veralteten Antworten, Prüfungsvalidierung und Bestehensgrenze, doppelte Abgabe, Rechte, Session-Invalidierung (auch nach Sperren/Entsperren), Login-Sperre.
- **`tests/browser_test.py`** (Playwright): Offline-Antworten aus zwei Tabs, Browser-Neustart, Reset auf anderem Gerät, Schließen während der Prüfungsabgabe, Prüfungssimulation mit Timer und automatischer Abgabe.
- **`tests/select_test.js`** (Node, ohne Bibliotheken, fester Zufalls-Startwert): alle 261 Fragen erreichbar, Anteile je Stufe wie berechnet, Gleichverteilung im Zufallsmodus, keine Wiederholung innerhalb von 20 Fragen, Lernplan mischt neue Fragen ein, Durchlauf ohne Doppelte.
- **`tests/upgrade_test.sh`**: Datenbank aus Version 1.0 mit Daten aktualisieren; mittendrin abgebrochene Migration wiederholen.

Die CI testet drei Kombinationen: PHP 8.4 + MariaDB 10.11 (wie der Webspace, inkl. Browser-Tests), PHP 8.3 + MySQL 8.4, PHP 8.5 + MariaDB 11.8. Die Migration gibt die Versionen der Produktivumgebung im Deploy-Log aus (`env`), damit die Matrix passend gehalten werden kann.

Für die Spaced-Repetition-Tests verschiebt `tests/run.php` Fälligkeiten direkt in der Datenbank (gleiche `config.php` wie die App).

Der Fragenkatalog wurde am 17.12.2026 einmalig vollständig gegen das PDF der Bundesnetzagentur abgeglichen: alle 261 Fragen und 1.044 Antworten stimmen wörtlich überein, Antwort A ist jeweils die erste im Original.

```bash
cp site/includes/config.example.php site/includes/config.php   # Zugangsdaten eintragen, 'https_only' => false
php -S 127.0.0.1:8000 -t site
export BASE_URL=http://127.0.0.1:8000 MIGRATE_TOKEN=… ADMIN_USER=admin ADMIN_PASS=… DB_NAME=… MYSQL="mysql -uroot -p…"
bash tests/upgrade_test.sh && php tests/run.php && ADMIN_PW=Admin-Test-Passwort-1 python3 tests/browser_test.py
```

Die Tests erwarten eine leere Datenbank.

## Deployment (GitHub Actions)

Workflow `Test und Deploy`:

1. **Tests** in drei Kombinationen aus PHP und Datenbank (auch bei Pull Requests)
2. nur wenn alle Tests grün sind und auf `main`: `config.php` aus den Secrets erzeugen
3. Upload von `site/` per **FTPS** (TLS erzwungen; akzeptiert wird nur das bekannte Zertifikat des Hosters per Fingerabdruck, da es nicht auf den FTP-Hostnamen ausgestellt ist)
4. `migrate.php` aufrufen (läuft auf dem Webspace selbst, `DB_HOST` meist `localhost`)
5. **Health-Check**: Login erreichbar, API gesperrt, `includes/` nicht abrufbar, http → https, `no-store`

**Repository-Secrets** (Settings → Secrets and variables → Actions → Secrets)

| Name | Inhalt |
|---|---|
| `SFTP_HOST` | FTP-Server des Hosters (Name historisch, genutzt wird FTPS) |
| `SFTP_USER` | FTP-Benutzer |
| `SFTP_PASS` | FTP-Passwort |
| `DB_HOST` | Datenbank-Host aus Sicht des Webspace, meist `localhost` |
| `DB_NAME` | Datenbankname |
| `DB_USER` | Datenbankbenutzer |
| `DB_PASS` | Datenbankpasswort |
| `MIGRATE_TOKEN` | Zufallswert, mind. 24 Zeichen (`openssl rand -hex 32`) |
| `ADMIN_USER` / `ADMIN_PASS` | erster Admin; nur nötig, solange die Benutzertabelle leer ist |

**Repository-Variablen**

| Name | Beispiel |
|---|---|
| `SFTP_DIR` | `/` |
| `APP_URL` | `https://gabriel19.de/BZF-Trainer/` (muss `https://` sein) |
| `FTP_PORT` | `21` (optional) |
| `FTP_CERT_FINGERPRINT` | neuer SHA1-Fingerabdruck, falls der Hoster sein Zertifikat erneuert (optional) |
| `DB_PORT` | `3306` (optional) |

**Grenzen:** Der Upload ersetzt die Dateien direkt in der laufenden Anwendung; für wenige Sekunden können alte und neue Dateien gemischt sein. Ein Rollback erfolgt durch Zurücksetzen des Commits und erneuten Deploy. Migrationen werden nur vorwärts angewendet.

## Bewusste Entscheidungen

- **NEW-05 – accepted by design:** Das Zeitlimit der Prüfungssimulation wird nur im Browser durchgesetzt, und die richtigen Antworten sind im Browser vorhanden. Der BZF-Trainer ist ein Lernwerkzeug, kein manipulationssicheres Prüfungssystem.
- Keine Repository-Lizenz.

## Datenschutz

Gespeichert werden Benutzername, Anzeigename, Passwort-Hash, Lernhistorie, Prüfungsergebnisse, Admin-Notizen zum Benutzer sowie IP-Adressen bei Login-Versuchen (90 Tage). Externe Dienste werden nicht eingebunden. Wird die App anderen Personen zur Verfügung gestellt, sind eine Datenschutzerklärung und ein Löschkonzept nötig (Benutzer löschen entfernt alle zugehörigen Daten).

## Hinweis

Verbindlich ist nur der von der Bundesnetzagentur herausgegebene Fragen- und Antwortenkatalog in seiner aktuellen Fassung.

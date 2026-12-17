# BZF Prüfungstrainer

Web-App zum Lernen der 261 Kenntnisfragen für das **BZF I / BZF II** (Fragenkatalog der Bundesnetzagentur, gültig ab 01.05.2024).

Erstellt von **Patrick Brandt**. Live: https://gabriel19.de/BZF-Trainer/

## Funktionen

- **Login** mit Benutzerverwaltung (kein offenes Registrieren – Konten legt ein Administrator an, Startpasswort muss beim ersten Login geändert werden)
- **Üben** mit gemischten Antworten; unsichere Fragen kommen häufiger (Karteikasten-Prinzip, ab 3× richtig in Folge = sicher)
- **Karteikarten** zum Selbstabfragen (in der Statistik getrennt als Modus `cards` gespeichert)
- **Prüfungssimulation**: 100 zufällige Fragen, 60 Minuten, bestanden ab 75 richtigen Antworten, unbeantwortet = falsch, Fragenübersicht mit Markierungen, automatische Abgabe bei Zeitablauf, läuft nach Neuladen weiter
- **Freier Test** mit 20–261 Fragen ohne Zeitlimit
- **Lernstand** je Themenbereich und Verlauf der Prüfungen
- **Katalog** mit Suche
- Lernstand liegt in der Datenbank. Antworten, die wegen Verbindungsproblemen nicht übertragen wurden, bleiben im Browser gespeichert und werden automatisch nachgereicht – auch nach Neustart des Browsers. Jede Antwort hat eine eindeutige ID und zählt nur einmal.

Das Prüfungsformat (100 Fragen / 60 Minuten / 75 richtig) entspricht verbreiteten Beschreibungen der BZF-Theorieprüfung; verbindlich sind die Vorgaben der Bundesnetzagentur.

## Technik

- PHP **8.2 oder neuer** (empfohlen 8.3/8.4), Erweiterungen `pdo_mysql`, `mbstring`
- MariaDB **10.6+** (empfohlen 10.11 LTS oder 11.8 LTS) oder MySQL **8.0+** (empfohlen 8.4 LTS)
- Apache 2.4 mit `.htaccess` (`mod_rewrite`, `mod_authz_core`)
- Keine Abhängigkeiten: kein Composer, kein npm, kein Build-Schritt. Schriften (B612, SIL Open Font License) liegen lokal in `assets/fonts/` – es werden keine Daten an Google o. ä. übertragen.

```
site/                     ← wird auf den Webspace hochgeladen (= Document Root der App)
  index.php               Weiterleitung zu Login oder Trainer
  login.php / logout.php
  app.php                 Trainer-Oberfläche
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
  run.php                 Funktionstests (68 Prüfungen)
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
| `users` | Benutzer, Passwort-Hash, Rolle `user`/`admin`, aktiv, Passwortwechsel-Pflicht, `session_version` |
| `topics` | 14 Themenbereiche mit Fragenbereich |
| `questions` | 261 Fragen, Antworten A–D (A ist laut Katalog immer richtig) |
| `progress` | Lernstand je Benutzer und Frage: Stufe 0–5, zuletzt falsch, Zähler |
| `answers` | jede Antwort mit Modus (Üben/Karteikarte/Prüfung) und eindeutiger `event_id` |
| `exams` | Prüfungen mit `client_id` (keine Doppelabgabe), Art (Simulation/frei), Dauer, bestanden |
| `login_attempts` | Login-Versuche für die Sperre, werden nach 90 Tagen gelöscht |
| `schema_migrations` | bereits angewendete Migrationen |

Neue Migrationen als `site/includes/migrations/003_….sql` ablegen; sie werden beim nächsten Deploy automatisch angewendet.

## Tests

`tests/run.php` prüft ohne zusätzliche Bibliotheken gegen eine laufende Instanz: Fragenkatalog (Vollständigkeit, Stichproben gegen das Original, Prüfsumme), Migration (leer und wiederholt), Sicherheits-Header, Login und Passwortwechsel, CSRF, Lernstand und Idempotenz, Prüfungsvalidierung und Bestehensgrenze, Rechte, Session-Invalidierung und Login-Sperre.

```bash
cp site/includes/config.example.php site/includes/config.php   # Zugangsdaten eintragen, 'https_only' => false
php -S 127.0.0.1:8000 -t site
BASE_URL=http://127.0.0.1:8000 MIGRATE_TOKEN=… ADMIN_USER=admin ADMIN_PASS=… php tests/run.php
```

Die Tests erwarten eine leere Datenbank.

## Deployment (GitHub Actions)

Workflow `Test und Deploy`:

1. **Tests** gegen MariaDB 11.8 (auch bei Pull Requests)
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

## Datenschutz

Gespeichert werden Benutzername, Anzeigename, Passwort-Hash, Lernhistorie, Prüfungsergebnisse sowie IP-Adressen bei Login-Versuchen (90 Tage). Externe Dienste werden nicht eingebunden. Wird die App anderen Personen zur Verfügung gestellt, sind eine Datenschutzerklärung und ein Löschkonzept nötig (Benutzer löschen entfernt alle zugehörigen Daten).

## Hinweis

Verbindlich ist nur der von der Bundesnetzagentur herausgegebene Fragen- und Antwortenkatalog in seiner aktuellen Fassung.

# BZF Prüfungstrainer

Web-App zum Lernen der 261 Kenntnisfragen für das **BZF I / BZF II** (Fragenkatalog der Bundesnetzagentur, gültig ab 01.05.2024).

Erstellt von **Patrick Brandt**.

## Funktionen

- **Login** mit Benutzerverwaltung (kein offenes Registrieren – Konten legt ein Administrator an)
- **Üben** mit gemischten Antworten; unsichere Fragen kommen häufiger (Karteikasten-Prinzip, ab 3× richtig in Folge = sicher)
- **Karteikarten** zum Selbstabfragen
- **Probeprüfung** mit 20–261 Fragen, Auswertung und Fehlerliste
- **Lernstand** je Themenbereich und Verlauf der Probeprüfungen
- **Katalog** mit Suche
- Lernstand liegt in der Datenbank und ist auf jedem Gerät verfügbar

## Technik

- PHP 8.1+ (keine Abhängigkeiten, kein Composer)
- MySQL 5.7+ oder MariaDB 10.3+
- Läuft auf normalem Webspace (Apache, `.htaccess` schützt `includes/`)

```
site/                 ← wird auf den Webspace hochgeladen
  index.php           Weiterleitung zu Login oder Trainer
  login.php / logout.php
  app.php             Trainer-Oberfläche
  api.php             JSON-API (Fragen, Antworten, Prüfungen)
  account.php         Passwort, Anzeigename, Lernstand zurücksetzen
  admin.php           Benutzerverwaltung (nur Admins)
  migrate.php         Datenbank-Migration (nur mit Token)
  assets/             CSS und JavaScript
  includes/
    bootstrap.php     Konfiguration, DB, Session, CSRF, Hilfsfunktionen
    config.php        wird beim Deploy aus den Secrets erzeugt (nicht im Repo)
    migrations/       SQL-Migrationen (001_init.sql …)
    data/questions.json  Fragenkatalog 2024
```

## Datenbank

| Tabelle | Inhalt |
|---|---|
| `users` | Benutzer, Passwort-Hash (bcrypt), Rolle `user`/`admin`, aktiv, Passwortwechsel-Pflicht |
| `topics` | 14 Themenbereiche mit Fragenbereich |
| `questions` | 261 Fragen, Antworten A–D (A ist laut Katalog immer richtig) |
| `progress` | Lernstand je Benutzer und Frage: Stufe 0–5, zuletzt falsch, Zähler |
| `answers` | Protokoll jeder Antwort (Modus Üben/Karteikarte/Prüfung) |
| `exams` | abgeschlossene Probeprüfungen mit Ergebnis |
| `login_attempts` | Login-Versuche für die Sperre (5 Fehlversuche/15 min je Benutzer) |
| `schema_migrations` | bereits angewendete Migrationen |

Neue Migrationen als `site/includes/migrations/002_….sql` ablegen; sie werden beim nächsten Deploy automatisch angewendet.

## Deployment (GitHub Actions)

Bei jedem Push auf `main` prüft der Workflow die PHP-Syntax, erzeugt `includes/config.php` aus den Secrets, lädt `site/` per SFTP hoch und ruft danach `migrate.php` auf. Die Migration läuft also **auf dem Webspace selbst** – die Datenbank muss nicht aus dem Internet erreichbar sein (`DB_HOST` ist meist `localhost`).

**Repository-Secrets** (Settings → Secrets and variables → Actions → Secrets)

| Name | Inhalt |
|---|---|
| `SFTP_HOST` | Hostname/IP des Webspace |
| `SFTP_USER` | SFTP-Benutzer |
| `SFTP_PASS` | SFTP-Passwort |
| `DB_HOST` | Datenbank-Host aus Sicht des Webspace, meist `localhost` |
| `DB_NAME` | Datenbankname |
| `DB_USER` | Datenbankbenutzer |
| `DB_PASS` | Datenbankpasswort |
| `MIGRATE_TOKEN` | langer Zufallswert (mind. 24 Zeichen), schützt `migrate.php` |
| `ADMIN_USER` | Benutzername des ersten Admins |
| `ADMIN_PASS` | Startpasswort des ersten Admins (muss beim ersten Login geändert werden) |

**Repository-Variablen** (… → Variables)

| Name | Beispiel |
|---|---|
| `SFTP_DIR` | `/bzf` |
| `APP_URL` | `https://example.de/bzf` |
| `SFTP_PORT` | `22` (optional) |
| `DB_PORT` | `3306` (optional) |

Ein Token erzeugen, z. B.: `openssl rand -hex 32`

Der erste Admin wird nur angelegt, solange die Benutzertabelle leer ist. Danach können `ADMIN_USER`/`ADMIN_PASS` gelöscht werden.

## Lokal testen

```bash
cp site/includes/config.example.php site/includes/config.php   # Zugangsdaten eintragen
php -S localhost:8000 -t site
curl -X POST -H "X-Migrate-Token: <token>" http://localhost:8000/migrate.php
```

## Hinweis

Verbindlich ist nur der von der Bundesnetzagentur herausgegebene Fragen- und Antwortenkatalog in seiner aktuellen Fassung.

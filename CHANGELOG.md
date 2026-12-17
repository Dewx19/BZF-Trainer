# Changelog

## 1.1 – 17.12.2026

Umsetzung des Code-Audits vom 17.12.2026.

### Sicherheit
- Session-Versionierung: Passwortwechsel, Admin-Reset und „Auf allen anderen Geräten abmelden“ beenden alle anderen Sitzungen (SEC-01)
- Session-Timeout 60 Minuten Inaktivität / 24 Stunden absolut, Cookie auf App-Pfad beschränkt und nur über HTTPS (SEC-03)
- `Cache-Control: no-store`, `Permissions-Policy`, CSP mit `base-uri 'none'` und `object-src 'none'` (SEC-03/04)
- Login-Sperre je Benutzer+IP statt nur je Benutzer, serialisierte Versuche, Längenbegrenzung, Verzögerung (SEC-05)
- Strenge Validierung von Prüfungsabgaben: nur existierende Fragen, keine Duplikate, Simulation genau 100 Fragen (SEC-06)
- Migration: Datenbanksperre, keine internen Fehlermeldungen nach außen (SEC-07)
- Schriften lokal statt Google Fonts

### Zuverlässigkeit
- Jede Antwort mit eindeutiger Event-ID, Server zählt sie nur einmal (BUG-02)
- Warteschlange im Browser (localStorage) übersteht Neuladen und Browser-Neustart (BUG-01)
- Prüfungsabgabe mit festem Status, keine Änderungen während des Speicherns, wiederholbar bei Fehlern, keine Doppelabgabe (BUG-03)
- Serverstand überschreibt lokalen Stand nur für Fragen ohne ausstehende Antworten (BUG-04)

### Neu
- Prüfungssimulation: 100 Fragen, 60 Minuten, Bestehensgrenze 75, Fragenübersicht, Markierungen, Fortsetzen nach Neuladen (FUNC-01)
- Funktionstests (68 Prüfungen) und CI mit MariaDB; Deploy nur nach grünen Tests (QA-01)
- Health-Check nach jedem Deploy, `APP_URL` muss HTTPS sein, Workflow-Rechte auf `contents: read` begrenzt (OPS)
- README: FTPS statt SFTP, aktuelle Mindestversionen (DOC-01, OPS-02)

## 1.0 – 17.12.2026
- Erste Version: Login, Benutzerverwaltung, Üben, Karteikarten, Probeprüfung, Lernstand, Katalog, FTPS-Deploy

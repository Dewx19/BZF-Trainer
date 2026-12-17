# Changelog

## 1.5 – 17.12.2026

### Neu
- **Admin-Notizen** zu jedem Benutzer in der Benutzerübersicht (bis 2.000 Zeichen, mit Zeitpunkt und Autor der letzten Änderung; leere Notiz löscht sie). Eigene Tabelle `user_notes` (Migration 005), nur `admin.php` liest sie – nicht in Konto, Trainer oder API. Wird mit dem Benutzer gelöscht.
- 9 Tests: Sichtbarkeit nur für Admins, kein Zugriff für Benutzer (weder lesend noch schreibend), HTML-Schutz, Längengrenze, Löschen

### Behoben
- Zeitangaben in Benutzerverwaltung und Konto wurden in UTC statt deutscher Zeit angezeigt (neue Einstellung `timezone`, Standard Europe/Berlin)
- Trennlinie unter der Spalte „Aktionen“ in der Benutzertabelle


## 1.4 – 17.12.2026

NEW-13 – Zu restriktive Fragenauswahl im Lernmodus.

### Behoben
- Die Auswahl ließ nur Fragen der niedrigsten und der nächsthöheren Stufe zu (`box <= min + 1`); im Audit-Beispiel waren dadurch nur 35 von 261 Fragen erreichbar – auch bei „Alle Fragen dieses Bereichs“, „Nur unsichere“, Fehlertraining und Karteikarten
- Lernplan wählte nur unter den fünf am längsten fälligen Fragen und zeigte keine neuen Fragen, solange etwas fällig war
- Wiederholungsschutz von 8 auf 20 Fragen erhöht und über Neuladen erhalten

### Neu
- Auswahl als eigenes, getestetes Modul `assets/select.js`
- Modi: Lernplan, Adaptiv (Gewicht 6 − Stufe), Zufällig, Kompletter Durchlauf (jede Frage einmal, Fortschritt gespeichert), Nur unsichere, Fehlertraining; Karteikarten mit eigener Modus-Auswahl
- Gewählter Modus und Themenbereich werden gemerkt
- 18 Auswahl-Tests (Node) in der CI, 5 neue Browser-Tests


## 1.3 – 17.12.2026

Re-Audit P3.

### Neu
- **Spaced Repetition:** Lernplan mit fälligen Wiederholungen und neuen Fragen; Abstände 10 Minuten, 1, 3, 7, 14 Tage; Aufstieg nur bei fälliger Wiederholung, Fehler → Stufe 0 (Migration 004, bestehende Lernstände werden umgerechnet)
- **Prüfungsbereitschaft** aus drei nachvollziehbaren Kriterien (Katalog gefestigt, offene Fehler, letzte Simulationen)
- Vorschau der Wiederholungen für die nächsten 7 Tage
- **Trefferquote getrennt nach Lernart** (Üben, Prüfungen, Karteikarten), gesamt und 30 Tage, Lerntage
- **Häufigste Fehler** mit Sprung in den Katalog
- **Verlauf je Frage** im Katalog (Datum, Lernart, gewählte falsche Antwort, nicht gewertete Antworten vor einem Reset); Suche `#12`
- Fünf Lernstufen in der Anzeige statt drei

### Betrieb
- Produktion auf PHP 8.4 umgestellt; CI-Matrix: PHP 8.4 + MariaDB 10.11 (wie produktiv, mit Browser-Tests), PHP 8.3 + MySQL 8.4, PHP 8.5 + MariaDB 11.8
- Tests: 92 Funktions-, 22 Browser-, 10 Upgrade-Prüfungen


## 1.2 – 17.12.2026

Umsetzung des Re-Audits vom 17.12.2026 (P1 und P2).

### Datenintegrität
- Warteschlange in IndexedDB mit einem Datensatz je Antwort: mehrere Tabs überschreiben sich nicht mehr; Senden per Web Locks nur aus einem Tab; Anzeige in anderen Tabs per BroadcastChannel (NEW-01)
- Lernstand-Version: Zurücksetzen wirkt geräteübergreifend, alte nachgereichte Antworten ändern den neuen Lernstand nicht (NEW-02)
- Migrationen wiederholbar: bereits vorhandene Tabellen/Spalten/Indizes werden übersprungen (NEW-03)
- Sichtbare Warnung, wenn der Browser Antworten oder die laufende Prüfung nicht speichern kann; Warnung beim Schließen (NEW-04)
- Zustand „wird gespeichert“ der Prüfung wird gesichert und nach Neustart mit identischem Stand erneut gesendet (NEW-06)
- Doppelte Prüfungsabgabe liefert den aktuellen Lernstand (NEW-07)

### Sicherheit und Robustheit
- Login: Rückgabewert von `GET_LOCK` geprüft, zusätzliche Sperre je IP, Locks werden immer freigegeben (NEW-08)
- Sperren/Entsperren, Passwort-Reset, Passwortwechsel und Rollenwechsel erhöhen die Session-Version im selben UPDATE (NEW-09)
- API prüft Antworten einzeln (`rejected` statt Ablehnung des ganzen Stapels); Browser unterscheidet Netzwerkfehler, 400, 401, CSRF, 409/429/5xx und wartet mit wachsendem Abstand (NEW-10)
- CSRF-Fehler der API als JSON; Browser holt einen frischen Token und wiederholt einmal

### Tests und CI
- Browser-Tests mit Playwright (NEW-11), Upgrade-Test von Version 1.0, Testmatrix PHP 8.2/8.3/8.4 mit MariaDB 10.11 (wie produktiv)/11.8 und MySQL 8.4, PHP-Version fest gesetzt (NEW-12)
- Fragenkatalog einmalig vollständig gegen das BNetzA-PDF abgeglichen
- `actions/checkout@v5`

### Accepted by design
- NEW-05: Prüfungszeit wird nur im Browser durchgesetzt – der Trainer ist kein manipulationssicheres Prüfungssystem.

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

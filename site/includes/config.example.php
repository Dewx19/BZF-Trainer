<?php
// Vorlage für lokale Tests. Auf dem Webspace erzeugt der GitHub-Workflow
// includes/config.php aus den Repository-Secrets. config.php niemals committen.
return [
    'db_host' => 'localhost',
    'db_port' => 3306,
    'db_name' => 'bzf_trainer',
    'db_user' => 'bzf',
    'db_pass' => 'change-me',
    // Langer Zufallswert; schützt migrate.php
    'migrate_token' => 'change-me-to-a-long-random-string',
    // Erster Admin, wird nur angelegt, wenn noch kein Benutzer existiert
    'admin_user' => 'admin',
    'admin_pass' => 'change-me',
    // true = Session-Cookie nur über HTTPS (Produktion). Für lokale Tests über http auf false setzen.
    'https_only' => true,
    // Zeitzone für Datumsangaben auf den Seiten (die Datenbank speichert UTC)
    'timezone' => 'Europe/Berlin',
];

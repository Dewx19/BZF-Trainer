-- Version 1.2: Lernstand-Version
-- Wird beim Zurücksetzen des Lernstands erhöht. Antworten, die ein Gerät noch mit der alten Version
-- nachreicht (z. B. offline gegeben), landen in der Historie, ändern aber den neuen Lernstand nicht.
ALTER TABLE users ADD COLUMN progress_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER session_version;
ALTER TABLE answers ADD COLUMN progress_version INT UNSIGNED NULL AFTER exam_id;
ALTER TABLE answers ADD COLUMN applied TINYINT(1) NOT NULL DEFAULT 1 AFTER progress_version;

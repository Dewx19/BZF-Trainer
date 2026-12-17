-- Version 1.1: Session-Versionierung, idempotente Antworten, Prüfungsmodus

-- Wird bei Passwortwechsel/-reset erhöht und macht alle anderen Sessions ungültig
ALTER TABLE users ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER must_change_password;

-- Eindeutige ID je Antwort vom Browser: Wiederholte Übertragungen zählen nicht doppelt
ALTER TABLE answers ADD COLUMN event_id CHAR(36) NULL AFTER id;
ALTER TABLE answers ADD UNIQUE KEY uq_answers_event (user_id, event_id);

-- Prüfungen: eindeutige Client-ID (keine doppelte Abgabe), Art, Dauer, bestanden
ALTER TABLE exams ADD COLUMN client_id CHAR(36) NULL AFTER user_id;
ALTER TABLE exams ADD COLUMN kind ENUM('custom','official') NOT NULL DEFAULT 'custom' AFTER client_id;
ALTER TABLE exams ADD COLUMN started_at DATETIME NULL AFTER correct;
ALTER TABLE exams ADD COLUMN duration_s INT UNSIGNED NULL AFTER started_at;
ALTER TABLE exams ADD COLUMN passed TINYINT(1) NULL AFTER duration_s;
ALTER TABLE exams ADD UNIQUE KEY uq_exams_client (user_id, client_id);

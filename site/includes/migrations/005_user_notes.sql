-- Version 1.5: Admin-Notizen zu Benutzern
-- Eigene Tabelle, damit Notizen nie zusammen mit Benutzerdaten (Login, Konto, API) gelesen werden.
-- Nur admin.php liest und schreibt sie. Wird ein Benutzer gelöscht, wird auch seine Notiz gelöscht.
CREATE TABLE IF NOT EXISTS user_notes (
  user_id    INT UNSIGNED NOT NULL,
  note       TEXT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_notes_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_notes_author FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

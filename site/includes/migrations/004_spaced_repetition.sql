-- Version 1.3: zeitbasierte Wiederholung (Spaced Repetition)
-- Nach einer richtigen Antwort wird eine Frage erst nach einem Abstand wieder fällig, der mit der Stufe wächst:
-- Stufe 1 → 10 Minuten, 2 → 1 Tag, 3 → 3 Tage, 4 → 7 Tage, 5 → 14 Tage. Falsch → Stufe 0, sofort fällig.
-- Eine Stufe steigt nur, wenn die Frage fällig war; vorzeitiges Wiederholen ändert die Stufe nicht.
ALTER TABLE progress ADD COLUMN last_reviewed_at DATETIME NULL AFTER wrong_count;
ALTER TABLE progress ADD COLUMN due_at DATETIME NULL AFTER last_reviewed_at;
ALTER TABLE progress ADD KEY ix_progress_due (user_id, due_at);

-- Bestehende Lernstände: Fälligkeit aus Stufe und letzter Änderung ableiten
UPDATE progress SET last_reviewed_at = updated_at,
  due_at = updated_at + INTERVAL (CASE box WHEN 0 THEN 0 WHEN 1 THEN 600 WHEN 2 THEN 86400 WHEN 3 THEN 259200 WHEN 4 THEN 604800 ELSE 1209600 END) SECOND
  WHERE due_at IS NULL;

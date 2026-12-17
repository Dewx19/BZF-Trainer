-- BZF-Trainer: Grundschema (MySQL 5.7+ / MariaDB 10.3+)

CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(64)  NOT NULL,
  display_name  VARCHAR(100) NULL,
  password_hash VARCHAR(255) NOT NULL,
  role          ENUM('user','admin') NOT NULL DEFAULT 'user',
  active        TINYINT(1)   NOT NULL DEFAULT 1,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS topics (
  id       TINYINT UNSIGNED NOT NULL,
  name     VARCHAR(100) NOT NULL,
  first_no SMALLINT UNSIGNED NOT NULL,
  last_no  SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fragenkatalog. Die richtige Antwort ist laut Katalog immer A.
CREATE TABLE IF NOT EXISTS questions (
  id        SMALLINT UNSIGNED NOT NULL,          -- Fragennummer im Katalog
  catalog   VARCHAR(20) NOT NULL DEFAULT '2024',
  topic_id  TINYINT UNSIGNED NOT NULL,
  text      TEXT NOT NULL,
  answer_a  TEXT NOT NULL,
  answer_b  TEXT NOT NULL,
  answer_c  TEXT NOT NULL,
  answer_d  TEXT NOT NULL,
  PRIMARY KEY (id),
  KEY ix_questions_topic (topic_id),
  CONSTRAINT fk_questions_topic FOREIGN KEY (topic_id) REFERENCES topics (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lernstand je Benutzer und Frage (Karteikasten-Prinzip, Stufe 0-5, ab 3 = sicher)
CREATE TABLE IF NOT EXISTS progress (
  user_id       INT UNSIGNED NOT NULL,
  question_id   SMALLINT UNSIGNED NOT NULL,
  box           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_wrong    TINYINT(1) NOT NULL DEFAULT 0,
  seen_count    INT UNSIGNED NOT NULL DEFAULT 0,
  correct_count INT UNSIGNED NOT NULL DEFAULT 0,
  wrong_count   INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, question_id),
  CONSTRAINT fk_progress_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_progress_question FOREIGN KEY (question_id) REFERENCES questions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exams (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  total       SMALLINT UNSIGNED NOT NULL,
  correct     SMALLINT UNSIGNED NOT NULL,
  finished_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_exams_user (user_id, finished_at),
  CONSTRAINT fk_exams_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Protokoll jeder beantworteten Frage (für Statistik und Verlauf)
CREATE TABLE IF NOT EXISTS answers (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  question_id SMALLINT UNSIGNED NOT NULL,
  chosen      CHAR(1) NULL,            -- A-D, NULL = nicht beantwortet (Prüfung)
  correct     TINYINT(1) NOT NULL,
  mode        ENUM('practice','cards','exam') NOT NULL,
  exam_id     INT UNSIGNED NULL,
  answered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_answers_user (user_id, answered_at),
  KEY ix_answers_question (question_id),
  CONSTRAINT fk_answers_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_answers_question FOREIGN KEY (question_id) REFERENCES questions (id),
  CONSTRAINT fk_answers_exam FOREIGN KEY (exam_id) REFERENCES exams (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fehlgeschlagene/erfolgreiche Logins für die Sperre bei zu vielen Fehlversuchen
CREATE TABLE IF NOT EXISTS login_attempts (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username   VARCHAR(64) NOT NULL,
  ip         VARCHAR(45) NOT NULL,
  success    TINYINT(1) NOT NULL,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_login_user (username, attempted_at),
  KEY ix_login_ip (ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

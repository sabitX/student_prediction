-- 023: lecturer tools: office hours, targeted / pinned / expiring
-- announcements, and locked (submitted) class marks.
CREATE TABLE IF NOT EXISTS lecturer_office_hours (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  weekday TINYINT NOT NULL,          -- 1 = Monday ... 7 = Sunday
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  KEY idx_office_hours_user (user_id, weekday),
  CONSTRAINT office_hours_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE subject_announcements
  ADD COLUMN IF NOT EXISTS audience ENUM('all','at_risk','selected') NOT NULL DEFAULT 'all',
  ADD COLUMN IF NOT EXISTS is_pinned TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS expires_on DATE NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS subject_announcement_recipients (
  announcement_id INT NOT NULL,
  student_id INT NOT NULL,
  PRIMARY KEY (announcement_id, student_id),
  KEY idx_ann_recipient_student (student_id),
  CONSTRAINT ann_recipient_ann_fk FOREIGN KEY (announcement_id) REFERENCES subject_announcements(id) ON DELETE CASCADE,
  CONSTRAINT ann_recipient_student_fk FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS class_marks_locks (
  subject_id INT NOT NULL,
  semester_id INT NOT NULL,
  locked_by INT NULL,
  locked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (subject_id, semester_id),
  CONSTRAINT marks_lock_subject_fk FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
  CONSTRAINT marks_lock_semester_fk FOREIGN KEY (semester_id) REFERENCES semesters(id) ON DELETE CASCADE,
  CONSTRAINT marks_lock_user_fk FOREIGN KEY (locked_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

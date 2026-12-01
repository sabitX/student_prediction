-- 021: student contact details, marks emails, session feedback and
-- subject announcements.
--
-- 1. students: a phone number and a personal email the student keeps up to
--    date themselves (student/profile.php), and whether they want an email
--    when a lecturer posts or changes their marks (on by default).
-- 2. mentorship_sessions: the lecturer's notes from a session, and the
--    student's rating (1 to 5) and comment once it is completed.
-- 3. subject_announcements: short notices a lecturer posts to everyone in
--    one class (a subject in one semester), shown on the student dashboard,
--    the subject page and in the notification bell.
-- 4. notifications.type gains 'announcement'.
--
-- Safe to run again.

-- ── 1. Contact details and email settings ──────────────────────────────
ALTER TABLE students
    ADD COLUMN IF NOT EXISTS phone varchar(20) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS personal_email varchar(100) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS email_marks tinyint(1) NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS contact_updated_at datetime DEFAULT NULL;

-- ── 2. Session notes and feedback ──────────────────────────────────────
ALTER TABLE mentorship_sessions
    ADD COLUMN IF NOT EXISTS mentor_notes varchar(1000) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS rating tinyint(4) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS feedback varchar(500) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS feedback_at datetime DEFAULT NULL;

ALTER TABLE mentorship_sessions DROP CONSTRAINT IF EXISTS chk_session_rating;
ALTER TABLE mentorship_sessions ADD CONSTRAINT chk_session_rating CHECK (rating IS NULL OR rating BETWEEN 1 AND 5);

-- ── 3. Subject announcements ───────────────────────────────────────────
-- author_id is NULL once the lecturer's account is deleted; author_name
-- keeps who wrote it.
CREATE TABLE IF NOT EXISTS subject_announcements (
    id int(11) NOT NULL AUTO_INCREMENT,
    subject_id int(11) NOT NULL,
    semester_id int(11) NOT NULL,
    author_id int(11) DEFAULT NULL,
    author_name varchar(100) NOT NULL,
    title varchar(120) NOT NULL,
    body varchar(1000) NOT NULL,
    created_at timestamp NOT NULL DEFAULT current_timestamp(),
    updated_at datetime DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_announcements_class (subject_id, semester_id, created_at),
    KEY idx_announcements_semester (semester_id, created_at),
    KEY idx_announcements_author (author_id),
    CONSTRAINT announcements_subject_fk FOREIGN KEY (subject_id) REFERENCES subjects (id) ON DELETE CASCADE,
    CONSTRAINT announcements_semester_fk FOREIGN KEY (semester_id) REFERENCES semesters (id) ON DELETE CASCADE,
    CONSTRAINT announcements_author_fk FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 4. Notification type ───────────────────────────────────────────────
ALTER TABLE notifications MODIFY type enum('marks','warning','mentoring','enrolment','teaching','account','support','security','system','announcement') NOT NULL;

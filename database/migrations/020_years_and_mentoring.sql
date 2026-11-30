-- 020: years of study up to 10, and lecturers as the only mentors.
--
-- 1. Year of study: Year 1 to Year 10 (was 1 to 3), for students and for
--    student account requests.
-- 2. Students book mentoring sessions with lecturers only (any lecturer;
--    the one teaching the subject is recommended); peer mentoring
--    (students mentoring students) is removed:
--    - open requests to a student mentor are declined, and the student who
--      asked is told so in the notification bell;
--    - the database accepts only a lecturer as a session's mentor;
--    - students.is_mentor (the admin's "peer mentor" flag) is dropped.
--    Past sessions with a peer mentor stay in the history unchanged.
--
-- Run as the database owner (it replaces two triggers). Safe to run again.

-- ── 1. Years 1 to 10 ────────────────────────────────────────────────────
ALTER TABLE students DROP CONSTRAINT IF EXISTS chk_students_year;
ALTER TABLE students ADD CONSTRAINT chk_students_year CHECK (year_of_study BETWEEN 1 AND 10);

ALTER TABLE account_requests DROP CONSTRAINT IF EXISTS chk_account_request_role;
ALTER TABLE account_requests ADD CONSTRAINT chk_account_request_role CHECK (
    (role = 'lecturer' AND department IS NOT NULL)
 OR (role = 'student' AND student_id IS NOT NULL AND course IS NOT NULL AND year_of_study BETWEEN 1 AND 10)
);

-- ── 2. Lecturers only ──────────────────────────────────────────────────
-- Tell each student whose open request was with a peer mentor, then decline it.
INSERT INTO notifications (user_id, type, title, body, link, group_key)
SELECT s.user_id, 'mentoring',
       CONCAT('Mentoring session declined (', sub.subject_code, ')'),
       CONCAT('Mentoring is now with lecturers only, so your session with ', ms.mentor_name, ' on ',
              DATE_FORMAT(ms.session_date, '%a %e %b %Y, %l:%i %p'), ' was declined. You can book any lecturer instead.'),
       'student/mentorship.php', CONCAT('ms:', ms.session_id)
FROM mentorship_sessions ms
JOIN users m ON m.id = ms.mentor_id AND m.role = 'student'
JOIN students s ON s.id = ms.mentee_id
JOIN subjects sub ON sub.id = ms.subject_id
WHERE ms.status IN ('Pending', 'Approved');

UPDATE mentorship_sessions ms
JOIN users m ON m.id = ms.mentor_id AND m.role = 'student'
SET ms.status = 'Declined'
WHERE ms.status IN ('Pending', 'Approved');

-- A session's mentor must be a lecturer. Checked only when the mentor is set
-- or changed, so status updates on old peer-mentor sessions still work.
DROP TRIGGER IF EXISTS mentorship_mentor_bi;
DROP TRIGGER IF EXISTS mentorship_mentor_bu;

DELIMITER $$

CREATE TRIGGER mentorship_mentor_bi BEFORE INSERT ON mentorship_sessions FOR EACH ROW
BEGIN
    IF NEW.mentor_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM users u WHERE u.id = NEW.mentor_id AND u.role = 'lecturer'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Mentor must be a lecturer';
    END IF;
END$$

CREATE TRIGGER mentorship_mentor_bu BEFORE UPDATE ON mentorship_sessions FOR EACH ROW
BEGIN
    IF NEW.mentor_id IS NOT NULL AND NOT (NEW.mentor_id <=> OLD.mentor_id) AND NOT EXISTS (
        SELECT 1 FROM users u WHERE u.id = NEW.mentor_id AND u.role = 'lecturer'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Mentor must be a lecturer';
    END IF;
END$$

DELIMITER ;

-- The triggers above no longer read it, so it can go.
ALTER TABLE students DROP COLUMN IF EXISTS is_mentor;

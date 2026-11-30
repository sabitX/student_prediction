-- ── 019 One current intake per level ────────────────────────────────────
-- Run once, after 018, as MySQL root (changes keys and moves data). Back
-- up first. Safe to run again: it does nothing once semesters have a level.
--
-- Until now one semester was active for everyone. Diploma, Bachelor and
-- Postgraduate students start in different intakes (January, June,
-- September ...), so each semester now belongs to one level, and each
-- level has its own active semester (at most one per level).
--
-- Existing semesters are split, one copy per level, keeping the name,
-- dates and active flag:
--   • every enrolment (and with it its marks and early-warning notice)
--     moves to the copy for its student's level: Diploma → Diploma,
--     Degree → Bachelor, Masters and PhD → Postgraduate;
--   • lecturer assignments, assessment weights and CQI actions are copied
--     to every level's copy, so nothing a class relied on is lost;
--   • a semester gets a copy for each level that has enrolments in it; the
--     active one (and any semester with no enrolments) for all three.
-- The originals are then removed. Results don't change: they are
-- calculated from each enrolment's marks.

SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS spts_019_intakes;

DELIMITER $$

CREATE PROCEDURE spts_019_intakes()
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'semesters' AND COLUMN_NAME = 'level_group') THEN

        ALTER TABLE semesters
            ADD COLUMN level_group ENUM('Diploma','Bachelor','Postgraduate') NULL AFTER semester_name,
            ADD COLUMN split_from INT NULL,
            DROP INDEX uniq_one_active;

        -- Which level copies each existing semester gets.
        DROP TABLE IF EXISTS _spts_019_split;
        CREATE TABLE _spts_019_split (
            old_id      INT NOT NULL,
            level_group ENUM('Diploma','Bachelor','Postgraduate') NOT NULL,
            new_id      INT NULL,
            PRIMARY KEY (old_id, level_group)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;   -- as the real tables; server defaults differ

        INSERT IGNORE INTO _spts_019_split (old_id, level_group)
            SELECT DISTINCT e.semester_id,
                   CASE c.academic_level WHEN 'Diploma' THEN 'Diploma' WHEN 'Degree' THEN 'Bachelor' ELSE 'Postgraduate' END
            FROM student_enrollments e
            JOIN students st ON st.id = e.student_id
            JOIN courses c ON c.id = st.course_id;

        INSERT IGNORE INTO _spts_019_split (old_id, level_group)
            SELECT s.id, l.lv
            FROM semesters s
            CROSS JOIN (SELECT 'Diploma' AS lv UNION ALL SELECT 'Bachelor' UNION ALL SELECT 'Postgraduate') l
            WHERE s.is_active = 1
               OR NOT EXISTS (SELECT 1 FROM student_enrollments e WHERE e.semester_id = s.id);

        INSERT INTO semesters (semester_name, level_group, start_date, end_date, is_active, created_at, split_from)
            SELECT s.semester_name, sp.level_group, s.start_date, s.end_date, s.is_active, s.created_at, s.id
            FROM _spts_019_split sp JOIN semesters s ON s.id = sp.old_id;

        UPDATE _spts_019_split sp
            JOIN semesters s ON s.split_from = sp.old_id AND s.level_group = sp.level_group
            SET sp.new_id = s.id;

        -- Enrolments follow their student's level (marks and notices hang off the enrolment).
        UPDATE student_enrollments e
            JOIN students st ON st.id = e.student_id
            JOIN courses c ON c.id = st.course_id
            JOIN _spts_019_split sp ON sp.old_id = e.semester_id
             AND sp.level_group = CASE c.academic_level WHEN 'Diploma' THEN 'Diploma' WHEN 'Degree' THEN 'Bachelor' ELSE 'Postgraduate' END
            SET e.semester_id = sp.new_id;

        -- Lecturers: a copy per level. Rows of deleted lecturers (user_id
        -- NULL, history only) can't be copied (trigger), so they move to the
        -- level whose students took the subject, else to the first copy.
        INSERT INTO lecturer_subjects (user_id, subject_id, semester_id)
            SELECT ls.user_id, ls.subject_id, sp.new_id
            FROM lecturer_subjects ls JOIN _spts_019_split sp ON sp.old_id = ls.semester_id
            WHERE ls.user_id IS NOT NULL;
        UPDATE lecturer_subjects ls
            JOIN _spts_019_split sp ON sp.old_id = ls.semester_id
            JOIN student_enrollments e ON e.semester_id = sp.new_id AND e.subject_id = ls.subject_id
            SET ls.semester_id = sp.new_id
            WHERE ls.user_id IS NULL;
        UPDATE lecturer_subjects ls
            JOIN (SELECT old_id, MIN(new_id) AS new_id FROM _spts_019_split GROUP BY old_id) sp ON sp.old_id = ls.semester_id
            SET ls.semester_id = sp.new_id
            WHERE ls.user_id IS NULL;

        INSERT INTO assessment_weights (subject_id, semester_id, weight_assignment, weight_midterm, weight_final_exam, weight_attendance)
            SELECT w.subject_id, sp.new_id, w.weight_assignment, w.weight_midterm, w.weight_final_exam, w.weight_attendance
            FROM assessment_weights w JOIN _spts_019_split sp ON sp.old_id = w.semester_id;

        INSERT INTO cqi_actions (clo_id, semester_id, attainment_pct, root_cause, remedial_plan, logged_by, created_at)
            SELECT q.clo_id, sp.new_id, q.attainment_pct, q.root_cause, q.remedial_plan, q.logged_by, q.created_at
            FROM cqi_actions q JOIN _spts_019_split sp ON sp.old_id = q.semester_id;
        DELETE FROM cqi_actions WHERE semester_id IN (SELECT old_id FROM _spts_019_split);

        -- The originals: lecturer_subjects and assessment_weights rows go with
        -- them (ON DELETE CASCADE); enrolments and CQI have already moved.
        DELETE FROM semesters WHERE id IN (SELECT old_id FROM _spts_019_split);

        ALTER TABLE semesters
            MODIFY level_group ENUM('Diploma','Bachelor','Postgraduate') NOT NULL,
            DROP COLUMN split_from,
            ADD UNIQUE KEY uniq_one_active_per_level (level_group, active_flag),
            ADD KEY idx_semesters_level (level_group, start_date);

        DROP TABLE _spts_019_split;
    END IF;
END$$

DELIMITER ;

CALL spts_019_intakes();
DROP PROCEDURE spts_019_intakes;

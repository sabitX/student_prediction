<?php
// ── Lecturer tools (migration 023) ──────────────────────────────────────
// Class rosters with results for any semester a lecturer taught, which
// students a lecturer may look at, submitted (locked) class marks, and
// mentoring office hours.
require_once __DIR__ . '/grading.php';

const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

// A class this lecturer teaches or taught (any semester), or null.
function lecturer_any_class($conn, $lecturer_id, $subject_id, $semester_id) {
    $stmt = mysqli_prepare($conn,
        "SELECT sub.id AS subject_id, sub.subject_code, sub.subject_name, sub.credit_hours, sub.is_archived, sem.id AS semester_id, sem.semester_name,
                sem.level_group, sem.is_active, sem.start_date, sem.end_date,
                (SELECT COUNT(*) FROM student_enrollments e WHERE e.subject_id = sub.id AND e.semester_id = sem.id) AS students
         FROM lecturer_subjects ls JOIN subjects sub ON sub.id = ls.subject_id JOIN semesters sem ON sem.id = ls.semester_id
         WHERE ls.user_id = ? AND ls.subject_id = ? AND ls.semester_id = ?");
    mysqli_stmt_bind_param($stmt, "iii", $lecturer_id, $subject_id, $semester_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if ($row) {
        $row['subject_id'] = (int)$row['subject_id'];
        $row['semester_id'] = (int)$row['semester_id'];
        $row['students'] = (int)$row['students'];
    }
    return $row ?: null;
}

// Every class this lecturer taught in a semester that is not active now.
function lecturer_past_classes($conn, $lecturer_id) {
    $stmt = mysqli_prepare($conn,
        "SELECT sub.id AS subject_id, sub.subject_code, sub.subject_name, sem.id AS semester_id, sem.semester_name, sem.level_group, sem.start_date,
                COUNT(DISTINCT e.id) AS students, ROUND(AVG(pr.total_score), 1) AS avg_total,
                ROUND(100 * SUM(pr.result_status IN ('Excellent','Pass')) / NULLIF(COUNT(pr.total_score), 0)) AS pass_rate
         FROM lecturer_subjects ls JOIN subjects sub ON sub.id = ls.subject_id JOIN semesters sem ON sem.id = ls.semester_id AND sem.is_active = 0
         LEFT JOIN student_enrollments e ON e.subject_id = ls.subject_id AND e.semester_id = ls.semester_id
         LEFT JOIN predictions pr ON pr.student_id = e.student_id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
         WHERE ls.user_id = ?
         GROUP BY sub.id, sem.id ORDER BY sem.start_date DESC, sub.subject_code");
    mysqli_stmt_bind_param($stmt, "i", $lecturer_id);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}

// One class's students with their marks, total and status (null until all four marks are in).
function class_result_rows($conn, $subject_id, $semester_id) {
    $stmt = mysqli_prepare($conn,
        "SELECT s.id AS std_db_id, s.student_id, u.full_name, u.email, c.academic_level,
                p.assignment, p.midterm, p.final_exam, p.attendance, pr.total_score, pr.result_status
         FROM student_enrollments e JOIN students s ON s.id = e.student_id JOIN users u ON u.id = s.user_id
         LEFT JOIN courses c ON c.id = s.course_id
         LEFT JOIN performance p ON p.enrollment_id = e.id
         LEFT JOIN predictions pr ON pr.student_id = e.student_id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
         WHERE e.subject_id = ? AND e.semester_id = ? ORDER BY u.full_name");
    mysqli_stmt_bind_param($stmt, "ii", $subject_id, $semester_id);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}

// Summary of class_result_rows(): counts, completion, averages, score bands.
function class_summary(array $rows) {
    $sum = ['students' => count($rows), 'complete' => 0, 'Excellent' => 0, 'Pass' => 0, 'At Risk' => 0, 'Fail' => 0,
            'avg' => ['assignment' => null, 'midterm' => null, 'final_exam' => null, 'attendance' => null],
            'avg_total' => null, 'pass_rate' => null, 'bands' => array_fill_keys(['0-49', '50-59', '60-69', '70-79', '80-100'], 0)];
    $totals = [];
    foreach (array_keys($sum['avg']) as $k) {
        $vals = array_filter(array_column($rows, $k), fn($v) => $v !== null);
        $sum['avg'][$k] = $vals ? round(array_sum($vals) / count($vals), 1) : null;
    }
    foreach ($rows as $r) {
        if ($r['result_status'] === null) continue;
        $sum['complete']++;
        $sum[$r['result_status']]++;
        $t = (float)$r['total_score'];
        $totals[] = $t;
        $band = $t >= 80 ? '80-100' : ($t >= 70 ? '70-79' : ($t >= 60 ? '60-69' : ($t >= 50 ? '50-59' : '0-49')));
        $sum['bands'][$band]++;
    }
    if ($totals) {
        $sum['avg_total'] = round(array_sum($totals) / count($totals), 1);
        $sum['pass_rate'] = (int)round(100 * ($sum['Excellent'] + $sum['Pass']) / count($totals));
    }
    return $sum;
}

// A student this lecturer teaches or taught (any semester), or null.
function lecturer_student($conn, $lecturer_id, $student_db_id) {
    $stmt = mysqli_prepare($conn,
        "SELECT s.id, s.student_id, c.course_name AS programme, c.academic_level, s.year_of_study, s.phone, u.full_name, u.email
         FROM students s JOIN users u ON u.id = s.user_id LEFT JOIN courses c ON c.id = s.course_id
         WHERE s.id = ? AND EXISTS (SELECT 1 FROM student_enrollments e JOIN lecturer_subjects ls
                                    ON ls.subject_id = e.subject_id AND ls.semester_id = e.semester_id
                                    WHERE e.student_id = s.id AND ls.user_id = ?)");
    mysqli_stmt_bind_param($stmt, "ii", $student_db_id, $lecturer_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

// ── Submitted (locked) marks ───────────────────────────────────────────
function marks_lock($conn, $subject_id, $semester_id) {
    try {
        $stmt = mysqli_prepare($conn, "SELECT l.locked_at, u.full_name AS locked_by_name FROM class_marks_locks l
                                       LEFT JOIN users u ON u.id = l.locked_by WHERE l.subject_id = ? AND l.semester_id = ?");
        mysqli_stmt_bind_param($stmt, "ii", $subject_id, $semester_id);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        return $row ?: null;
    } catch (mysqli_sql_exception $e) {
        error_log('SPTS marks lock: ' . $e->getMessage());   // migration 023 not run yet
        return null;
    }
}

function marks_set_lock($conn, $subject_id, $semester_id, $user_id, $locked) {
    if ($locked) {
        $stmt = mysqli_prepare($conn, "INSERT IGNORE INTO class_marks_locks (subject_id, semester_id, locked_by) VALUES (?, ?, ?)");
        mysqli_stmt_bind_param($stmt, "iii", $subject_id, $semester_id, $user_id);
    } else {
        $stmt = mysqli_prepare($conn, "DELETE FROM class_marks_locks WHERE subject_id = ? AND semester_id = ?");
        mysqli_stmt_bind_param($stmt, "ii", $subject_id, $semester_id);
    }
    mysqli_stmt_execute($stmt);
    $changed = mysqli_stmt_affected_rows($stmt) > 0;
    mysqli_stmt_close($stmt);
    return $changed;
}

// ── Office hours ───────────────────────────────────────────────────────
function office_hours($conn, $user_id) {
    try {
        $stmt = mysqli_prepare($conn, "SELECT id, weekday, TIME_FORMAT(start_time, '%H:%i') AS start_time, TIME_FORMAT(end_time, '%H:%i') AS end_time
                                       FROM lecturer_office_hours WHERE user_id = ? ORDER BY weekday, start_time");
        mysqli_stmt_bind_param($stmt, "i", $user_id);
        mysqli_stmt_execute($stmt);
        $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
        mysqli_stmt_close($stmt);
        return $rows;
    } catch (mysqli_sql_exception $e) {
        return [];
    }
}

function office_hours_text(array $hours) {
    return implode(', ', array_map(fn($h) => substr(WEEKDAYS[$h['weekday']], 0, 3) . ' ' . $h['start_time'] . '–' . $h['end_time'], $hours));
}

// True when the lecturer set no office hours, or $when falls inside one.
function within_office_hours(array $hours, DateTime $when) {
    if (!$hours) return true;
    $day = (int)$when->format('N');
    $time = $when->format('H:i');
    foreach ($hours as $h) {
        if ((int)$h['weekday'] === $day && $time >= $h['start_time'] && $time < $h['end_time']) return true;
    }
    return false;
}
?>

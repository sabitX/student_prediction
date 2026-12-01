<?php
// ── Intakes: one current semester per level ─────────────────────────────
// Each semester belongs to one level (migration 019): Diploma, Bachelor or
// Postgraduate, since each starts its intakes (January, June, September
// ...) on its own calendar. Each level has at most one active semester,
// managed in admin/manage_semesters.php.
//
// A class is a subject taught in one semester, so it always has exactly
// one level. Students see their own level's active semester; lecturers
// and admins work with every active semester at once.

// level_group => label shown on screen.
const LEVEL_GROUPS = [
    'Diploma'      => 'Diploma / Advanced Diploma',
    'Bachelor'     => 'Bachelor',
    'Postgraduate' => 'Postgraduate',
];

// courses.academic_level → level_group.
function level_group_for($academic_level) {
    return match ($academic_level) {
        'Diploma' => 'Diploma',
        'Degree'  => 'Bachelor',
        default   => 'Postgraduate',   // Masters, PhD
    };
}

// The same mapping in SQL, for a courses table aliased $alias.
function level_group_sql($alias = 'c') {
    return "CASE $alias.academic_level WHEN 'Diploma' THEN 'Diploma' WHEN 'Degree' THEN 'Bachelor' ELSE 'Postgraduate' END";
}

// "c.academic_level IN ('Masters','PhD')": the programmes of one level, as
// a condition on a courses table aliased $alias. Built from this fixed
// list, never from input. (Comparing level_group_sql() with a bound value
// fails on MariaDB with "Illegal mix of collations".)
function level_group_where($level_group, $alias = 'c') {
    $levels = array_filter(['Diploma', 'Degree', 'Masters', 'PhD'], fn($lv) => level_group_for($lv) === $level_group);
    return "$alias.academic_level IN ('" . implode("','", $levels ?: ['none']) . "')";
}

function level_label($level_group) {
    return LEVEL_GROUPS[$level_group] ?? $level_group;
}

// Every active semester, keyed by level_group (levels without one are
// missing). Read once per request; call with $refresh after changing them.
function active_semesters($conn, $refresh = false) {
    static $cache = null;
    if ($cache === null || $refresh) {
        $cache = [];
        $result = mysqli_query($conn, "SELECT id, semester_name, level_group, start_date, end_date FROM semesters
                                       WHERE is_active = 1 ORDER BY FIELD(level_group, 'Diploma', 'Bachelor', 'Postgraduate')");
        while ($row = mysqli_fetch_assoc($result)) {
            $row['id'] = (int)$row['id'];
            $cache[$row['level_group']] = $row;
        }
    }
    return $cache;
}

function active_semester_ids($conn) {
    return array_column(active_semesters($conn), 'id');
}

// "1,2,3" for SQL "IN (...)" — ints only, never user input; "0" when none.
function active_semester_id_list($conn) {
    return implode(',', array_map('intval', active_semester_ids($conn))) ?: '0';
}

function active_semester_for_level($conn, $level_group) {
    return active_semesters($conn)[$level_group] ?? null;
}

// The semester row if $semester_id is one of the active ones, else null.
function active_semester_by_id($conn, $semester_id) {
    foreach (active_semesters($conn) as $sem) {
        if ($sem['id'] === (int)$semester_id) return $sem;
    }
    return null;
}

// True once a semester's last day (end_date) is before today. An active
// semester stays active after it ends until an admin sets the next intake
// active, so pages warn about it instead of switching on their own.
function semester_has_ended(array $sem) {
    return ($sem['end_date'] ?? '9999-12-31') < date('Y-m-d');
}

// Active semesters whose end date has passed, keyed by level_group.
function ended_active_semesters($conn) {
    return array_filter(active_semesters($conn), 'semester_has_ended');
}

// "September 2026 · Bachelor"
function semester_label(array $sem) {
    return $sem['semester_name'] . ' · ' . level_label($sem['level_group']);
}

// A student's level (from their programme), by students.id.
function student_level_group($conn, $student_db_id) {
    $stmt = mysqli_prepare($conn, "SELECT c.academic_level FROM students s JOIN courses c ON c.id = s.course_id WHERE s.id = ?");
    mysqli_stmt_bind_param($stmt, "i", $student_db_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ? level_group_for($row['academic_level']) : null;
}

// The current semester for this student's level, or null.
function student_active_semester($conn, $student_db_id) {
    $level = student_level_group($conn, $student_db_id);
    return $level ? active_semester_for_level($conn, $level) : null;
}

// One line for the sidebar / page headers: the student's own intake, or
// every level's for staff.
function current_intake_summary($conn, $student_db_id = null) {
    if ($student_db_id !== null) {
        $sem = student_active_semester($conn, $student_db_id);
        return $sem ? $sem['semester_name'] : 'No current intake';
    }
    $active = active_semesters($conn);
    if (!$active) return 'No active intake';
    $names = array_unique(array_column($active, 'semester_name'));
    return count($names) === 1 && count($active) === count(LEVEL_GROUPS) ? reset($names) : null;   // null: differs per level
}

// A lecturer's classes this term: subjects they teach in an active
// semester, with the level and how many students are enrolled.
// $with_students_only leaves out classes nobody is enrolled in.
function lecturer_classes($conn, $lecturer_id, $with_students_only = false) {
    $ids = active_semester_id_list($conn);
    $stmt = mysqli_prepare($conn,
        "SELECT sub.id AS subject_id, sub.subject_code, sub.subject_name, sem.id AS semester_id, sem.semester_name, sem.level_group,
                (SELECT COUNT(*) FROM student_enrollments e WHERE e.subject_id = sub.id AND e.semester_id = sem.id) AS students
         FROM lecturer_subjects ls
         JOIN subjects sub ON sub.id = ls.subject_id AND sub.is_archived = 0
         JOIN semesters sem ON sem.id = ls.semester_id AND sem.id IN ($ids)
         WHERE ls.user_id = ?
         ORDER BY sub.subject_code, FIELD(sem.level_group, 'Diploma', 'Bachelor', 'Postgraduate')");
    mysqli_stmt_bind_param($stmt, "i", $lecturer_id);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    foreach ($rows as &$r) {
        $r['subject_id']  = (int)$r['subject_id'];
        $r['semester_id'] = (int)$r['semester_id'];
        $r['students']    = (int)$r['students'];
    }
    unset($r);
    return $with_students_only ? array_values(array_filter($rows, fn($r) => $r['students'] > 0)) : $rows;
}

// The class ($subject_id in $semester_id) if this lecturer teaches it in an
// active semester, else null. Pages use this instead of trusting the ids.
function lecturer_class($conn, $lecturer_id, $subject_id, $semester_id) {
    foreach (lecturer_classes($conn, $lecturer_id) as $c) {
        if ($c['subject_id'] === (int)$subject_id && $c['semester_id'] === (int)$semester_id) return $c;
    }
    return null;
}

// "<subject>-<semester>", the value pickers and links use for a class.
function class_key(array $c) {
    return $c['subject_id'] . '-' . $c['semester_id'];
}

// The class asked for in the URL, among $classes: ?class=<subject>-<semester>
// or ?subject_id=…[&semester_id=…] (subject only: its class with students,
// else its first). Nothing asked for: the first class with students, else
// the first. Returns null when there are no classes, and false when the
// one asked for isn't among them (not this lecturer's, or not current).
function pick_class(array $classes, array $query) {
    $sub = $sem = 0;
    if (is_string($query['class'] ?? null) && preg_match('/^(\d+)-(\d+)$/', $query['class'], $m)) {
        [$sub, $sem] = [(int)$m[1], (int)$m[2]];
    } elseif (isset($query['subject_id'])) {
        [$sub, $sem] = [(int)$query['subject_id'], (int)($query['semester_id'] ?? 0)];
    }
    $matches = array_values(array_filter($classes, fn($c) =>
        $sub === 0 || ($c['subject_id'] === $sub && ($sem === 0 || $c['semester_id'] === $sem))));
    if (!$matches) {
        return $sub === 0 ? null : false;
    }
    foreach ($matches as $c) {
        if ($c['students'] > 0) return $c;
    }
    return $matches[0];
}

// "EC2301 · Bachelor" — short name of a class for lists and headings.
function class_label(array $c, $with_name = false) {
    return $c['subject_code'] . ($with_name ? ' ' . $c['subject_name'] : '') . ' · ' . level_label($c['level_group']);
}
?>

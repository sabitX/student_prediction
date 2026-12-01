<?php
// ── Admin dashboard: things waiting for an administrator ────────────────
// One list of what needs doing now, each with a link to the page where it
// is done. Empty when everything is in order. Needs semester.php,
// support.php and mailer.php loaded.
//
// Each item: ['tone' => 'bad'|'warn'|'info', 'icon' => bootstrap icon,
//             'text' => plain text, 'link' => page, 'action' => link label]

function admin_todo_items($conn) {
    $items  = [];
    $active = active_semesters($conn);
    $ids    = active_semester_id_list($conn);
    $count  = fn($sql) => (int)mysqli_fetch_row(mysqli_query($conn, $sql))[0];

    // Intakes: a level with no current semester, or one whose dates are over.
    foreach (LEVEL_GROUPS as $level => $label) {
        $sem = $active[$level] ?? null;
        if (!$sem) {
            $items[] = ['tone' => 'bad', 'icon' => 'calendar-x', 'text' => "$label has no active semester, so its students see no current subjects.",
                        'link' => 'manage_semesters.php?level=' . urlencode($level), 'action' => 'Set one active'];
        } elseif (semester_has_ended($sem)) {
            $items[] = ['tone' => 'warn', 'icon' => 'calendar-x', 'text' => "$label: {$sem['semester_name']} ended on " . date('j M Y', strtotime($sem['end_date'])) . " but is still the active semester.",
                        'link' => 'manage_semesters.php?level=' . urlencode($level), 'action' => 'Start the next intake'];
        }
    }

    $n = $count("SELECT COUNT(*) FROM account_requests WHERE status = 'Pending'");
    if ($n) {
        $items[] = ['tone' => 'warn', 'icon' => 'person-plus', 'text' => "$n account request" . ($n === 1 ? ' is' : 's are') . ' waiting for approval.',
                    'link' => 'account_requests.php', 'action' => 'Review'];
    }

    $n = $count("SELECT COUNT(*) FROM support_requests WHERE status = 'Open'");
    if ($n) {
        $items[] = ['tone' => 'warn', 'icon' => 'life-preserver', 'text' => "$n support request" . ($n === 1 ? ' has' : 's have') . ' not been picked up yet.',
                    'link' => 'support_requests.php', 'action' => 'Open'];
    }

    // Classes with students but nobody to teach them (or enter their marks).
    $n = $count("SELECT COUNT(*) FROM (SELECT DISTINCT e.subject_id, e.semester_id FROM student_enrollments e
                 JOIN subjects sub ON sub.id = e.subject_id AND sub.is_archived = 0
                 LEFT JOIN lecturer_subjects ls ON ls.subject_id = e.subject_id AND ls.semester_id = e.semester_id AND ls.user_id IS NOT NULL
                 WHERE e.semester_id IN ($ids) AND ls.subject_id IS NULL) x");
    if ($n) {
        $items[] = ['tone' => 'bad', 'icon' => 'person-workspace', 'text' => "$n class" . ($n === 1 ? ' has' : 'es have') . ' students but no lecturer this semester.',
                    'link' => 'manage_subjects.php', 'action' => 'Assign lecturers'];
    }

    // Students in a level with a current intake but no subjects in it.
    $levels_with_intake = array_keys($active);
    if ($levels_with_intake) {
        $where = '(' . implode(' OR ', array_map(fn($lv) => level_group_where($lv), $levels_with_intake)) . ')';
        $n = $count("SELECT COUNT(*) FROM students s JOIN courses c ON c.id = s.course_id
                     WHERE $where AND NOT EXISTS (SELECT 1 FROM student_enrollments e WHERE e.student_id = s.id AND e.semester_id IN ($ids))");
        if ($n) {
            $items[] = ['tone' => 'info', 'icon' => 'journal-plus', 'text' => "$n student" . ($n === 1 ? ' is' : 's are') . ' not enrolled in any subject this semester.',
                        'link' => 'manage_enrollments.php', 'action' => 'Enrol'];
        }
    }

    if (!mail_is_configured()) {
        $items[] = ['tone' => 'info', 'icon' => 'envelope-exclamation', 'text' => "Email isn't set up, so passwords and warnings can't be emailed.",
                    'link' => '#email-status', 'action' => 'See Email'];
    }
    return $items;
}
?>

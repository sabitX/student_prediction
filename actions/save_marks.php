<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';
require '../includes/marks.php';
require_once '../includes/lecturer_tools.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['save_all'])) {
    header("Location: ../lecturer/enter_marks.php");
    exit();
}

if (!csrf_verify()) {
    header("Location: ../lecturer/enter_marks.php?save_error=1");
    exit();
}

$user_id = (int)$_SESSION['user_id'];

// ── AUTHORIZATION: never trust the hidden subject / semester fields —
// the class must be one this lecturer teaches, in a level's active
// semester, and not archived (lecturer_classes()). ──────────────────────
$subject = pick_class(lecturer_classes($conn, $user_id),
                      ['subject_id' => (int)($_POST['subject_id'] ?? 0), 'semester_id' => (int)($_POST['semester_id'] ?? 0)]);
if (!$subject) {
    header("Location: ../lecturer/lecturer_dashboard.php");
    exit();
}
$subject_id  = $subject['subject_id'];
$semester_id = $subject['semester_id'];
$back        = "../lecturer/enter_marks.php?class=" . class_key($subject);
if (marks_lock($conn, $subject_id, $semester_id)) {
    set_page_notice('denied', "This class's final marks were submitted and are locked. Ask the admin office to unlock them.");
    header("Location: $back");
    exit();
}

// ── Re-fetch the roster server-side — only students actually enrolled in
// this subject for the active semester are ever processed. ──────────────
$stmt_roster = mysqli_prepare($conn, "SELECT s.id AS std_db_id, s.student_id
                                      FROM student_enrollments e JOIN students s ON s.id = e.student_id
                                      WHERE e.subject_id = ? AND e.semester_id = ?
                                      ORDER BY s.id");
mysqli_stmt_bind_param($stmt_roster, "ii", $subject_id, $semester_id);
mysqli_stmt_execute($stmt_roster);
$roster = mysqli_fetch_all(mysqli_stmt_get_result($stmt_roster), MYSQLI_ASSOC);
mysqli_stmt_close($stmt_roster);

$ctx = [
    'user_id'      => $user_id,
    'user_name'    => $_SESSION['full_name'],
    'source'       => 'Manual Mark Entry',
    'subject_code' => $subject['subject_code'],
];

$saved_count   = 0;
$skipped_count = 0;
$saved_ids     = [];   // students.id whose marks changed: they get an email

mysqli_begin_transaction($conn);
try {
    foreach ($roster as $student) {
        $std_db_id = (int)$student['std_db_id'];

        // This student's row wasn't part of the submitted grid at all — skip.
        if (!isset($_POST["assignment_$std_db_id"])) {
            continue;
        }

        $raw = [];
        foreach (MARK_FIELDS as $key => $label) {
            $raw[$key] = $_POST["{$key}_$std_db_id"] ?? '';
        }

        // Any invalid value skips the whole row so nothing half-valid is stored.
        [$marks, $errors] = parse_mark_set($raw);
        if (!empty($errors)) {
            $skipped_count++;
            continue;
        }

        $ctx['student_code'] = $student['student_id'];
        $all_blank = !array_filter($marks, fn($v) => $v !== null);
        if ($all_blank) {
            // The grid is pre-filled, so an all-blank row means either "no
            // marks yet" (skip — never create an empty row) or the lecturer
            // deliberately cleared existing marks (save, and it's audited).
            $stmt_has = mysqli_prepare($conn, "SELECT 1 FROM performance p JOIN student_enrollments e ON e.id = p.enrollment_id WHERE e.student_id = ? AND e.subject_id = ? AND e.semester_id = ?");
            mysqli_stmt_bind_param($stmt_has, "iii", $std_db_id, $subject_id, $semester_id);
            mysqli_stmt_execute($stmt_has);
            $has_marks = mysqli_num_rows(mysqli_stmt_get_result($stmt_has)) > 0;
            mysqli_stmt_close($stmt_has);
            if (!$has_marks) {
                continue;
            }
        }

        if (save_student_marks($conn, $std_db_id, $subject_id, $semester_id, $marks, $ctx) === 'saved') {
            $saved_count++;
            $saved_ids[] = $std_db_id;
        }
    }
    mysqli_commit($conn);
} catch (mysqli_sql_exception $e) {
    mysqli_rollback($conn);
    error_log('save_marks failed: ' . $e->getMessage());
    header("Location: $back&save_error=1");
    exit();
}

header("Location: $back&saved=" . $saved_count . "&skipped=" . $skipped_count);

// Email the students whose marks changed (includes/marks_mail.php), after
// the lecturer's page is on its way.
if ($saved_ids) {
    require '../includes/marks_mail.php';
    if (mail_is_configured()) {
        respond_then_continue();
        send_marks_emails($conn, $saved_ids, $subject_id, $semester_id, $ctx['user_name']);
    }
}
exit();

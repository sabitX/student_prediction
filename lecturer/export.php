<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/semester.php';
require '../includes/audit.php';
require '../includes/export.php';

// ── Result sheet (CSV) for one of this lecturer's classes ───────────────
// The class's enrolled students with their marks so far, total, status and
// remark. Only a class this lecturer teaches in a current semester
// (?class=<subject>-<semester>, or ?subject_id= for its class with students).

$user_id = (int)$_SESSION['user_id'];
$subject = isset($_GET['class']) || isset($_GET['subject_id']) ? pick_class(lecturer_classes($conn, $user_id), $_GET) : null;

if (!$subject) {
    set_page_notice('denied', "You can only download results for a subject you teach this semester.");
    header("Location: enter_marks.php");
    exit();
}

$semester_name = $subject['semester_name'];
$level_name    = level_label($subject['level_group']);
audit_log($conn, 'Results exported', "Subject: {$subject['subject_code']} | $level_name | Semester: $semester_name");
csv_download("{$subject['subject_code']}_{$subject['level_group']}_{$semester_name}_results.csv", EXPORT_RESULT_HEADER,
             export_result_rows($conn, $subject['semester_id'], $subject['subject_id']));
?>

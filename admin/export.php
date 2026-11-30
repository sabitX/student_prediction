<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/semester.php';
require '../includes/audit.php';
require '../includes/export.php';

// ── Admin CSV downloads for one semester ────────────────────────────────
//   ?type=results  every enrolment: marks, weights, total, status, remark
//   ?type=at_risk  final results At Risk / Fail, plus early warnings for
//                  students whose final exam isn't marked yet
// &semester_id= picks one semester; without it, every level's active
// semester goes into one file (the Programme column shows each level).

$type        = ($_GET['type'] ?? '') === 'at_risk' ? 'at_risk' : 'results';
$semester_id = (int)($_GET['semester_id'] ?? 0);

if ($semester_id === 0) {
    $rows = [];
    foreach (active_semesters($conn) as $sem) {
        $rows = array_merge($rows, $type === 'at_risk' ? export_at_risk_rows($conn, $sem['id']) : export_result_rows($conn, $sem['id']));
    }
    $names = implode(', ', array_map('semester_label', active_semesters($conn))) ?: 'none active';
    audit_log($conn, $type === 'at_risk' ? 'At-risk list exported' : 'Results exported', ($type === 'at_risk' ? '' : 'All subjects | ') . "Current intakes: $names");
    csv_download('current_intakes_' . ($type === 'at_risk' ? 'at_risk' : 'results') . '.csv',
                 $type === 'at_risk' ? EXPORT_AT_RISK_HEADER : EXPORT_RESULT_HEADER, $rows);
}

$stmt = mysqli_prepare($conn, "SELECT semester_name, level_group FROM semesters WHERE id = ?");
mysqli_stmt_bind_param($stmt, "i", $semester_id);
mysqli_stmt_execute($stmt);
$semester = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

if (!$semester) {
    set_page_notice('denied', "That semester doesn't exist.");
    header("Location: manage_semesters.php");
    exit();
}

$name = $semester['semester_name'] . ' ' . $semester['level_group'];
if ($type === 'at_risk') {
    audit_log($conn, 'At-risk list exported', "Semester: $name");
    csv_download("{$name}_at_risk.csv", EXPORT_AT_RISK_HEADER, export_at_risk_rows($conn, $semester_id));
}
audit_log($conn, 'Results exported', "All subjects | Semester: $name");
csv_download("{$name}_results.csv", EXPORT_RESULT_HEADER, export_result_rows($conn, $semester_id));
?>

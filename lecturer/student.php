<?php
// ── One student, as their lecturer sees them ────────────────────────────
// Read-only: their marks in the subjects this lecturer teaches or taught
// them, current early warnings in those subjects, and mentoring sessions
// with this lecturer. Only a student the lecturer has taught.
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/semester.php';
require '../includes/early_warning.php';
require '../includes/lecturer_tools.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'lecturer') {
    header("Location: ../auth/login.php");
    exit();
}
$user_id = (int)$_SESSION['user_id'];
$student = lecturer_student($conn, $user_id, (int)($_GET['id'] ?? 0));
if (!$student) {
    set_page_notice('denied', "You can only view students you teach.");
    header("Location: my_classes.php");
    exit();
}
$sid = (int)$student['id'];

// Marks in this lecturer's classes, newest semester first.
$stmt = mysqli_prepare($conn,
    "SELECT sub.id AS subject_id, sub.subject_code, sub.subject_name, sem.id AS semester_id, sem.semester_name, sem.is_active,
            p.assignment, p.midterm, p.final_exam, p.attendance, pr.total_score, pr.result_status
     FROM student_enrollments e
     JOIN lecturer_subjects ls ON ls.subject_id = e.subject_id AND ls.semester_id = e.semester_id AND ls.user_id = ?
     JOIN subjects sub ON sub.id = e.subject_id JOIN semesters sem ON sem.id = e.semester_id
     LEFT JOIN performance p ON p.enrollment_id = e.id
     LEFT JOIN predictions pr ON pr.student_id = e.student_id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
     WHERE e.student_id = ? ORDER BY sem.start_date DESC, sub.subject_code");
mysqli_stmt_bind_param($stmt, "ii", $user_id, $sid);
mysqli_stmt_execute($stmt);
$marks = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

// Current early warnings in this lecturer's subjects.
$warnings = [];
foreach (active_semesters($conn) as $sem) {
    foreach (early_warnings($conn, $sem['id'], 'lecturer', $user_id) as $ew) {
        if ((int)$ew['student_id'] === $sid && !$ew['analysis']['final_marked'] && $ew['analysis']['level'] !== 'ok') $warnings[] = $ew;
    }
}

// Mentoring sessions with this lecturer.
$stmt = mysqli_prepare($conn,
    "SELECT ms.session_date, ms.status, ms.rating, sub.subject_code FROM mentorship_sessions ms JOIN subjects sub ON sub.id = ms.subject_id
     WHERE ms.mentee_id = ? AND ms.mentor_id = ? ORDER BY ms.session_date DESC LIMIT 20");
mysqli_stmt_bind_param($stmt, "ii", $sid, $user_id);
mysqli_stmt_execute($stmt);
$sessions = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

$fmt = fn($v) => $v === null ? '—' : rtrim(rtrim(number_format((float)$v, 2), '0'), '.');
$page_title      = $student['full_name'];
$page_h1_shown   = true;
require '../includes/page_start.php';
?>
        <div class="page-header">
            <div>
                <h1><?php echo h($student['full_name']); ?></h1>
                <p><?php echo h($student['student_id']); ?> · <?php echo h($student['programme'] ?? ''); ?> · Year <?php echo (int)$student['year_of_study']; ?></p>
            </div>
            <a href="mailto:<?php echo h($student['email']); ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-envelope me-1"></i><?php echo h($student['email']); ?></a>
        </div>

        <?php if ($warnings): ?>
        <div class="dashboard-card">
            <div class="card-header-title"><i class="bi bi-exclamation-triangle text-warning"></i>Early warnings now</div>
            <?php foreach ($warnings as $ew): $a = $ew['analysis']; ?>
                <div class="mb-3">
                    <span class="<?php echo risk_badge_class($a['level']); ?>"><?php echo h(risk_label($a['level'])); ?></span>
                    <strong class="ms-1"><?php echo h($ew['subject_code']); ?></strong>
                    · projected <?php echo h(ew_pct($a['projected'])); ?>
                    · <?php echo $ew['notified_at'] ? 'emailed ' . date('j M Y', strtotime($ew['notified_at'])) : 'not emailed yet'; ?>
                    <?php echo render_risk_reasons($a['reasons']); ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="dashboard-card">
            <div class="card-header-title"><i class="bi bi-journal-text text-primary"></i>Marks in your subjects</div>
            <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light"><tr><th>Subject</th><th>Semester</th><th class="text-center">Assignment</th><th class="text-center">Midterm</th>
                    <th class="text-center">Final</th><th class="text-center">Attendance</th><th class="text-center">Total</th><th class="text-center">Status</th></tr></thead>
                <tbody>
                <?php foreach ($marks as $m): ?>
                    <tr>
                        <td><a href="class_report.php?subject_id=<?php echo (int)$m['subject_id']; ?>&amp;semester_id=<?php echo (int)$m['semester_id']; ?>"><?php echo h($m['subject_code']); ?></a> <?php echo h($m['subject_name']); ?></td>
                        <td><?php echo h($m['semester_name']); ?><?php echo $m['is_active'] ? ' <span class="badge bg-success">current</span>' : ''; ?></td>
                        <?php foreach (['assignment', 'midterm', 'final_exam', 'attendance', 'total_score'] as $k): ?>
                            <td class="text-center"><?php echo $fmt($m[$k]); ?></td>
                        <?php endforeach; ?>
                        <td class="text-center"><?php echo $m['result_status'] ? '<span class="' . status_badge_class($m['result_status']) . '">' . h($m['result_status']) . '</span>' : '<span class="text-muted">Pending</span>'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>

        <div class="dashboard-card">
            <div class="card-header-title"><i class="bi bi-people text-primary"></i>Mentoring with you</div>
            <?php if (!$sessions): ?>
                <div class="empty-state"><i class="bi bi-calendar"></i><p class="mb-0">No mentoring sessions with you yet.</p></div>
            <?php else: ?>
            <ul class="list-unstyled mb-0">
                <?php foreach ($sessions as $ms): ?>
                    <li class="mb-1"><?php echo date('j M Y, g:i A', strtotime($ms['session_date'])); ?> · <?php echo h($ms['subject_code']); ?> ·
                        <strong><?php echo h($ms['status']); ?></strong><?php echo $ms['rating'] ? ' · rated ' . (int)$ms['rating'] . '/5' : ''; ?></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
<?php require '../includes/page_end.php'; ?>

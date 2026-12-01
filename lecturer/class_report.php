<?php
// ── Class report: one class's results with charts, printable for the exam
// board, for any semester this lecturer taught it. A current class's marks
// can be submitted here (locked); after that only an admin can unlock them.
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';
require '../includes/lecturer_tools.php';
require_once '../includes/audit.php';
require_once '../includes/notifications.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'lecturer') {
    header("Location: ../auth/login.php");
    exit();
}
$user_id = (int)$_SESSION['user_id'];
[$sub_id, $sem_id] = is_string($_GET['class'] ?? null) && preg_match('/^(\d+)-(\d+)$/', $_GET['class'], $m)
    ? [(int)$m[1], (int)$m[2]] : [(int)($_GET['subject_id'] ?? 0), (int)($_GET['semester_id'] ?? 0)];
$class = lecturer_any_class($conn, $user_id, $sub_id, $sem_id);
if (!$class) {
    set_page_notice('denied', "You can only view reports for classes you teach or taught.");
    header("Location: my_classes.php");
    exit();
}
$self = 'class_report.php?subject_id=' . $class['subject_id'] . '&semester_id=' . $class['semester_id'];
$is_current = (bool)lecturer_class($conn, $user_id, $class['subject_id'], $class['semester_id']);
$rows = class_result_rows($conn, $class['subject_id'], $class['semester_id']);
$sum  = class_summary($rows);
$lock = marks_lock($conn, $class['subject_id'], $class['semester_id']);

// ── Submit final marks (lock) ───────────────────────────────────────────
if (isset($_POST['submit_marks']) && csrf_verify()) {
    if (!$is_current) {
        $_SESSION['report_flash'] = [false, "Only a current class's marks can be submitted."];
    } elseif ($sum['complete'] < $sum['students']) {
        $_SESSION['report_flash'] = [false, "Every student needs all four marks before you submit. " . ($sum['students'] - $sum['complete']) . " still to enter."];
    } elseif (marks_set_lock($conn, $class['subject_id'], $class['semester_id'], $user_id, true)) {
        $label = "{$class['subject_code']} · " . level_label($class['level_group']) . " · {$class['semester_name']}";
        audit_log($conn, 'Marks submitted', $label);
        notify_role($conn, 'admin', 'marks', "Final marks submitted: {$class['subject_code']}", "{$_SESSION['full_name']} submitted the final marks for $label.",
                    'admin/reports.php', null);
        $_SESSION['report_flash'] = [true, "Final marks submitted. They are now locked; ask the admin office if a mark needs changing."];
    }
    header("Location: $self");
    exit();
}
$flash = $_SESSION['report_flash'] ?? null;
unset($_SESSION['report_flash']);

$fmt = fn($v) => $v === null ? '—' : rtrim(rtrim(number_format((float)$v, 2), '0'), '.');
$page_title    = 'Class Report';
$page_h1_shown = true;
$page_own_alerts = true;
$page_styles   = <<<'CSS'
        .chart-box { position: relative; height: 240px; }
        .print-only { display: none; }
        @media print {
            .print-only { display: block; }
            .no-print, .site-footer, footer { display: none !important; }
            .dashboard-card { box-shadow: none !important; break-inside: avoid; }
        }
CSS;
require '../includes/page_start.php';
?>
        <?php if ($flash): ?>
            <div class="alert <?php echo $flash[0] ? 'alert-success' : 'alert-danger'; ?> py-2 mb-4 no-print" role="status"><?php echo h($flash[1]); ?></div>
        <?php endif; ?>
        <div class="page-header">
            <div>
                <h1><?php echo h($class['subject_code'] . ' ' . $class['subject_name']); ?></h1>
                <p><?php echo h(level_label($class['level_group'])); ?> · <?php echo h($class['semester_name']); ?> · <?php echo $sum['students']; ?> students
                   <?php if ($lock): ?> · <span class="badge bg-secondary"><i class="bi bi-lock-fill"></i> Marks submitted <?php echo date('j M Y', strtotime($lock['locked_at'])); ?></span><?php endif; ?></p>
            </div>
            <div class="d-flex gap-2 flex-wrap no-print">
                <a href="my_classes.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>My Classes</a>
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print / PDF</button>
                <?php if ($is_current && !$lock): ?>
                <form method="POST" class="m-0" onsubmit="return confirm('Submit the final marks for this class? They will be locked, and only the admin office can unlock them.');">
                    <?php echo csrf_field(); ?>
                    <button type="submit" name="submit_marks" class="btn btn-sm btn-primary-custom" <?php echo $sum['complete'] < $sum['students'] || !$sum['students'] ? 'disabled title="Enter all marks first"' : ''; ?>>
                        <i class="bi bi-lock me-1"></i>Submit final marks</button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="row g-3 mb-4">
            <?php foreach ([['Marks complete', $sum['complete'] . ' / ' . $sum['students']], ['Class average', $sum['avg_total'] ?? '–'],
                            ['Pass rate', $sum['pass_rate'] !== null ? $sum['pass_rate'] . '%' : '–'], ['At risk / Fail', $sum['At Risk'] . ' / ' . $sum['Fail']]] as [$label, $val]): ?>
            <div class="col-6 col-lg-3"><div class="stat-card"><h3 class="text-blue"><?php echo h((string)$val); ?></h3><p><?php echo h($label); ?></p></div></div>
            <?php endforeach; ?>
        </div>

        <?php if ($sum['students']): ?>
        <div class="row g-4 mb-2">
            <div class="col-lg-4"><div class="dashboard-card"><div class="card-header-title">Results</div><div class="chart-box"><canvas id="chStatus" aria-label="Students by result"></canvas></div></div></div>
            <div class="col-lg-4"><div class="dashboard-card"><div class="card-header-title">Average per assessment (%)</div><div class="chart-box"><canvas id="chParts" aria-label="Average mark per assessment"></canvas></div></div></div>
            <div class="col-lg-4"><div class="dashboard-card"><div class="card-header-title">Total score bands</div><div class="chart-box"><canvas id="chBands" aria-label="Students per total score band"></canvas></div></div></div>
        </div>
        <?php endif; ?>

        <div class="dashboard-card">
            <div class="card-header-title"><i class="bi bi-table text-primary"></i>Result sheet</div>
            <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light"><tr><th>#</th><th>Student ID</th><th>Name</th><th class="text-center">Assignment</th><th class="text-center">Midterm</th>
                    <th class="text-center">Final</th><th class="text-center">Attendance</th><th class="text-center">Total</th><th class="text-center">Status</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $i => $r): ?>
                    <tr>
                        <td><?php echo $i + 1; ?></td>
                        <td><a href="student.php?id=<?php echo (int)$r['std_db_id']; ?>"><?php echo h($r['student_id']); ?></a></td>
                        <td><?php echo h($r['full_name']); ?></td>
                        <?php foreach (['assignment', 'midterm', 'final_exam', 'attendance', 'total_score'] as $k): ?>
                            <td class="text-center"><?php echo $fmt($r[$k]); ?></td>
                        <?php endforeach; ?>
                        <td class="text-center"><?php echo $r['result_status'] ? '<span class="' . status_badge_class($r['result_status']) . '">' . h($r['result_status']) . '</span>' : 'Pending'; ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($sum['students']): ?>
                    <tr class="fw-bold"><td colspan="3">Class average</td>
                        <?php foreach ($sum['avg'] as $v): ?><td class="text-center"><?php echo $fmt($v); ?></td><?php endforeach; ?>
                        <td class="text-center"><?php echo $fmt($sum['avg_total']); ?></td><td></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
            </div>
            <div class="print-only mt-5">
                <p>Lecturer: <?php echo h($_SESSION['full_name']); ?></p>
                <p class="mt-5">Signature: ______________________________ &nbsp;&nbsp; Date: ________________</p>
            </div>
        </div>
<?php
ob_start();
if ($sum['students']): ?>
<script src="../assets/vendor/chartjs/chart.umd.min.js"></script>
<script>
(function () {
    const dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    Chart.defaults.color = dark ? '#CBD5E1' : '#334155';
    const opts = { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } };
    new Chart(document.getElementById('chStatus'), { type: 'doughnut',
        data: { labels: ['Excellent', 'Pass', 'At Risk', 'Fail', 'Pending'],
                datasets: [{ data: <?php echo json_encode([$sum['Excellent'], $sum['Pass'], $sum['At Risk'], $sum['Fail'], $sum['students'] - $sum['complete']]); ?>,
                             backgroundColor: ['#10B981', '#3B82F6', '#F59E0B', '#EF4444', '#94A3B8'] }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } } });
    new Chart(document.getElementById('chParts'), { type: 'bar',
        data: { labels: ['Assignment', 'Midterm', 'Final', 'Attendance'],
                datasets: [{ data: <?php echo json_encode(array_values($sum['avg'])); ?>, backgroundColor: '#0D7377' }] },
        options: Object.assign({}, opts, { scales: { y: { min: 0, max: 100 } } }) });
    new Chart(document.getElementById('chBands'), { type: 'bar',
        data: { labels: <?php echo json_encode(array_keys($sum['bands'])); ?>,
                datasets: [{ data: <?php echo json_encode(array_values($sum['bands'])); ?>, backgroundColor: ['#EF4444', '#F59E0B', '#3B82F6', '#3B82F6', '#10B981'] }] },
        options: Object.assign({}, opts, { scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }) });
})();
</script>
<?php endif;
$page_scripts = ob_get_clean();
require '../includes/page_end.php'; ?>

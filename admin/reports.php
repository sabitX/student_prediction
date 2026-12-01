<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/semester.php';
require '../includes/grading.php';
require '../includes/audit.php';
require '../includes/export.php';
require '../includes/csrf.php';
require_once '../includes/lecturer_tools.php';

// Unlock a class's submitted marks so its lecturer can change them.
if (isset($_POST['unlock_marks']) && csrf_verify() && preg_match('/^(\d+)-(\d+)$/', (string)$_POST['unlock_marks'], $um)) {
    if (marks_set_lock($conn, (int)$um[1], (int)$um[2], 0, false)) {
        audit_log($conn, 'Marks unlocked', "Subject id {$um[1]} | Semester id {$um[2]}");
        set_page_notice('success', 'Marks unlocked. The lecturer can change them again.');
    }
    header('Location: reports.php');
    exit();
}

// ── Reports: one row per class (a subject in one semester) ──────────────
// Marks-entry progress (how many enrolled students have all four marks),
// results (Excellent / Pass / At Risk / Fail), average total and pass
// rate, plus the class's lecturer(s). Default: every level's active
// semester; any semester can be picked. ?csv=1 downloads the same table.

$semesters = mysqli_fetch_all(mysqli_query($conn, "SELECT id, semester_name, level_group, is_active FROM semesters ORDER BY start_date DESC, id DESC"), MYSQLI_ASSOC);
$sem_ids   = array_map('intval', array_column($semesters, 'id'));
$picked    = (int)($_GET['semester_id'] ?? 0);
$picked    = in_array($picked, $sem_ids, true) ? $picked : 0;
$ids       = $picked ? [$picked] : array_map('intval', active_semester_ids($conn));

$classes = [];
if ($ids) {
    $in = implode(',', $ids);
    $classes = mysqli_fetch_all(mysqli_query($conn, "SELECT sem.id AS semester_id, sem.semester_name, sem.level_group, sub.id AS subject_id, sub.subject_code, sub.subject_name,
            COUNT(e.id) AS enrolled,
            SUM(p.enrollment_id IS NOT NULL) AS started,
            SUM(p.assignment IS NOT NULL AND p.midterm IS NOT NULL AND p.final_exam IS NOT NULL AND p.attendance IS NOT NULL) AS complete,
            SUM(pr.result_status = 'Excellent') AS excellent, SUM(pr.result_status = 'Pass') AS pass,
            SUM(pr.result_status = 'At Risk') AS at_risk, SUM(pr.result_status = 'Fail') AS fail,
            ROUND(AVG(pr.total_score), 1) AS avg_total,
            (SELECT GROUP_CONCAT(COALESCE(lu.full_name, ls.former_lecturer_name) ORDER BY lu.full_name SEPARATOR ', ')
               FROM lecturer_subjects ls LEFT JOIN users lu ON lu.id = ls.user_id
               WHERE ls.subject_id = sub.id AND ls.semester_id = sem.id) AS lecturers
        FROM student_enrollments e
        JOIN semesters sem ON sem.id = e.semester_id
        JOIN subjects sub ON sub.id = e.subject_id
        LEFT JOIN performance p ON p.enrollment_id = e.id
        LEFT JOIN predictions pr ON pr.student_id = e.student_id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
        WHERE e.semester_id IN ($in)
        GROUP BY sem.id, sub.id
        ORDER BY sem.level_group, (SUM(p.assignment IS NOT NULL AND p.midterm IS NOT NULL AND p.final_exam IS NOT NULL AND p.attendance IS NOT NULL) / COUNT(e.id)), sub.subject_code"), MYSQLI_ASSOC);
}

$sum = ['enrolled' => 0, 'complete' => 0, 'graded' => 0, 'passed' => 0, 'fail' => 0, 'at_risk' => 0];
foreach ($classes as &$c) {
    $c['graded']   = (int)$c['excellent'] + (int)$c['pass'] + (int)$c['at_risk'] + (int)$c['fail'];
    $c['pct_done'] = $c['enrolled'] ? (int)round(100 * $c['complete'] / $c['enrolled']) : 0;
    $c['pass_rate'] = $c['graded'] ? (int)round(100 * ($c['excellent'] + $c['pass']) / $c['graded']) : null;
    $sum['enrolled'] += $c['enrolled'];
    $sum['complete'] += $c['complete'];
    $sum['graded']   += $c['graded'];
    $sum['passed']   += $c['excellent'] + $c['pass'];
    $sum['fail']     += $c['fail'];
    $sum['at_risk']  += $c['at_risk'];
}
unset($c);

if (($_GET['csv'] ?? '') === '1') {
    audit_log($conn, 'Report exported', 'Class report | ' . ($picked ? 'Semester id ' . $picked : 'Current intakes'));
    csv_download('class_report.csv',
        ['Level', 'Semester', 'Subject code', 'Subject', 'Lecturer(s)', 'Enrolled', 'All marks entered', 'Marks entered %', 'Excellent', 'Pass', 'At Risk', 'Fail', 'Average total', 'Pass rate %'],
        array_map(fn($c) => [$c['level_group'], $c['semester_name'], $c['subject_code'], $c['subject_name'], $c['lecturers'] ?? '', $c['enrolled'], $c['complete'], $c['pct_done'],
                             $c['excellent'], $c['pass'], $c['at_risk'], $c['fail'], $c['avg_total'] ?? '', $c['pass_rate'] ?? ''], $classes));
}

$page_title = 'Reports';
$page_h1_shown = true;
require '../includes/page_start.php';
$q = $picked ? 'semester_id=' . $picked . '&' : '';
?>
        <div class="page-header">
            <div>
                <h1><i class="bi bi-bar-chart-line me-2"></i>Reports</h1>
                <p>Every class: how far marks entry has got, results so far, average total and pass rate. Classes with the least marks entered are listed first.</p>
            </div>
        </div>

        <div class="dashboard-card">
            <form method="GET" class="row g-2 align-items-end mb-4">
                <div class="col-md-5">
                    <label class="form-label" for="semester_id">Semester</label>
                    <select name="semester_id" id="semester_id" class="form-select form-select-sm">
                        <option value="0">Current intakes (every level's active semester)</option>
                        <?php foreach ($semesters as $s): ?>
                            <option value="<?php echo (int)$s['id']; ?>" <?php echo $picked === (int)$s['id'] ? 'selected' : ''; ?>><?php echo h(level_label($s['level_group']) . ': ' . $s['semester_name'] . ($s['is_active'] ? ' (active)' : '')); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2"><button type="submit" class="btn btn-sm btn-primary-custom w-100">Show</button></div>
                <div class="col-md-5 text-md-end">
                    <a class="btn btn-sm btn-outline-secondary" href="?<?php echo $q; ?>csv=1"><i class="bi bi-download me-1"></i>This report (CSV)</a>
                    <a class="btn btn-sm btn-outline-secondary" href="export.php?type=results<?php echo $picked ? '&semester_id=' . $picked : ''; ?>"><i class="bi bi-download me-1"></i>All marks (CSV)</a>
                    <a class="btn btn-sm btn-outline-secondary" href="export.php?type=at_risk<?php echo $picked ? '&semester_id=' . $picked : ''; ?>"><i class="bi bi-download me-1"></i>At risk (CSV)</a>
                </div>
            </form>

            <div class="row g-3 mb-4">
                <?php foreach ([['Classes', count($classes)], ['Marks entered', $sum['enrolled'] ? round(100 * $sum['complete'] / $sum['enrolled']) . '%' : '–'],
                                ['Pass rate', $sum['graded'] ? round(100 * $sum['passed'] / $sum['graded']) . '%' : '–'], ['At risk or failing', $sum['at_risk'] + $sum['fail']]] as [$label, $val]): ?>
                <div class="col-6 col-lg-3"><div class="stat-card"><h2><?php echo h((string)$val); ?></h2><p><?php echo h($label); ?></p></div></div>
                <?php endforeach; ?>
            </div>

            <?php if ($classes): ?>
            <div class="table-responsive">
                <table class="table mb-0" style="font-size:0.86rem;">
                    <thead class="table-custom-header"><tr><th>Class</th><th>Lecturer</th><th>Marks entered</th><th class="text-center">Excellent</th><th class="text-center">Pass</th><th class="text-center">At Risk</th><th class="text-center">Fail</th><th class="text-center">Average</th><th class="text-center">Pass rate</th></tr></thead>
                    <tbody>
                    <?php foreach ($classes as $c): ?>
                        <tr>
                            <td><a href="subject_outcomes.php?id=<?php echo (int)$c['subject_id']; ?>"><?php echo h($c['subject_code']); ?></a> <?php echo h($c['subject_name']); ?>
                                <span class="d-block text-muted small"><?php echo h(level_label($c['level_group']) . ' · ' . $c['semester_name']); ?></span></td>
                            <td><?php echo $c['lecturers'] ? h($c['lecturers']) : '<span class="badge bg-warning text-dark">No lecturer</span>'; ?></td>
                            <td class="text-nowrap">
                                <?php echo (int)$c['complete']; ?> of <?php echo (int)$c['enrolled']; ?> (<?php echo $c['pct_done']; ?>%)
                                <?php if ($lk = marks_lock($conn, (int)$c['subject_id'], (int)$c['semester_id'])): ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Unlock these marks so the lecturer can change them?');"><?php echo csrf_field(); ?>
                                        <span class="badge bg-secondary" title="Submitted by <?php echo h($lk['locked_by_name'] ?? ''); ?>"><i class="bi bi-lock-fill"></i> Submitted</span>
                                        <button type="submit" name="unlock_marks" value="<?php echo (int)$c['subject_id'] . '-' . (int)$c['semester_id']; ?>" class="btn btn-link btn-sm p-0 ms-1">Unlock</button>
                                    </form>
                                <?php endif; ?>
                                <div class="progress entry-progress mt-1" role="img" aria-label="<?php echo $c['pct_done']; ?>% of marks entered"><div class="progress-bar <?php echo $c['pct_done'] >= 100 ? 'bg-success' : ($c['pct_done'] >= 50 ? 'bg-info' : 'bg-warning'); ?>" style="width:<?php echo $c['pct_done']; ?>%"></div></div>
                            </td>
                            <td class="text-center"><?php echo (int)$c['excellent']; ?></td>
                            <td class="text-center"><?php echo (int)$c['pass']; ?></td>
                            <td class="text-center"><?php echo (int)$c['at_risk']; ?></td>
                            <td class="text-center"><?php echo (int)$c['fail']; ?></td>
                            <td class="text-center"><?php echo $c['avg_total'] !== null ? h($c['avg_total']) : '–'; ?></td>
                            <td class="text-center"><?php echo $c['pass_rate'] !== null ? $c['pass_rate'] . '%' : '–'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
                <div class="empty-state"><i class="bi bi-bar-chart"></i>No enrolments in this semester yet.</div>
            <?php endif; ?>
        </div>
<?php require '../includes/page_end.php'; ?>

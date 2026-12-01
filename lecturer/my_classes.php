<?php
// ── My Classes: every class this lecturer teaches now, with marks-entry
// progress and results at a glance, then earlier semesters' classes. ─────
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/semester.php';
require '../includes/lecturer_tools.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'lecturer') {
    header("Location: ../auth/login.php");
    exit();
}
$user_id = (int)$_SESSION['user_id'];
$current = lecturer_classes($conn, $user_id);
foreach ($current as &$c) {
    $c['sum']  = class_summary(class_result_rows($conn, $c['subject_id'], $c['semester_id']));
    $c['lock'] = marks_lock($conn, $c['subject_id'], $c['semester_id']);
}
unset($c);
$past = lecturer_past_classes($conn, $user_id);

$page_title    = 'My Classes';
$page_h1_shown = true;
$page_styles   = <<<'CSS'
        .class-card { height: 100%; }
        .class-card .meta { font-size: 0.85rem; }
        .class-card .figures { display: flex; flex-wrap: wrap; gap: 6px 16px; font-size: 0.85rem; margin: 10px 0; }
CSS;
require '../includes/page_start.php';
?>
        <div class="page-header">
            <div>
                <h1>My Classes</h1>
                <p>Your classes this semester: how far marks entry has got, and how each class is doing.</p>
            </div>
        </div>

        <?php if (!$current): ?>
            <div class="dashboard-card"><div class="empty-state"><i class="bi bi-journal-x"></i><p class="mb-0">You have no classes in a current semester. The admin office assigns subjects.</p></div></div>
        <?php endif; ?>
        <div class="row g-4 mb-4">
            <?php foreach ($current as $c): $s = $c['sum']; $pct = $s['students'] ? (int)round(100 * $s['complete'] / $s['students']) : 0; $key = h(class_key($c)); ?>
            <div class="col-md-6 col-xl-4">
                <div class="dashboard-card class-card mb-0">
                    <div class="card-header-title mb-1"><i class="bi bi-journal-bookmark text-primary"></i><?php echo h($c['subject_code']); ?>
                        <?php if ($c['lock']): ?><span class="badge bg-secondary ms-2" title="Marks submitted"><i class="bi bi-lock-fill"></i> Submitted</span><?php endif; ?>
                    </div>
                    <div class="meta text-muted"><?php echo h($c['subject_name']); ?> · <?php echo h(level_label($c['level_group'])); ?> · <?php echo h($c['semester_name']); ?></div>
                    <div class="mt-3 small">Marks entered: <strong><?php echo $s['complete']; ?> of <?php echo $s['students']; ?></strong> students</div>
                    <div class="progress mt-1" style="height:8px;" role="progressbar" aria-label="Marks entered" aria-valuenow="<?php echo $pct; ?>" aria-valuemin="0" aria-valuemax="100">
                        <div class="progress-bar <?php echo $pct === 100 ? 'bg-success' : ''; ?>" style="width: <?php echo $pct; ?>%"></div>
                    </div>
                    <div class="figures">
                        <span>Average: <strong><?php echo $s['avg_total'] ?? '–'; ?></strong></span>
                        <span>Pass rate: <strong><?php echo $s['pass_rate'] !== null ? $s['pass_rate'] . '%' : '–'; ?></strong></span>
                        <span class="text-warning-emphasis">At risk: <strong><?php echo $s['At Risk']; ?></strong></span>
                        <span class="text-danger">Fail: <strong><?php echo $s['Fail']; ?></strong></span>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-sm btn-primary-custom" href="enter_marks.php?class=<?php echo $key; ?>"><i class="bi bi-pencil-square me-1"></i>Marks</a>
                        <a class="btn btn-sm btn-outline-secondary" href="class_report.php?class=<?php echo $key; ?>"><i class="bi bi-bar-chart me-1"></i>Report</a>
                        <a class="btn btn-sm btn-outline-secondary" href="export.php?class=<?php echo $key; ?>"><i class="bi bi-download me-1"></i>CSV</a>
                        <a class="btn btn-sm btn-outline-secondary" href="announcements.php?class=<?php echo $key; ?>"><i class="bi bi-megaphone me-1"></i>Announce</a>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="dashboard-card">
            <div class="card-header-title"><i class="bi bi-archive text-primary"></i>Past semesters</div>
            <?php if (!$past): ?>
                <div class="empty-state"><i class="bi bi-archive"></i><p class="mb-0">No classes from earlier semesters yet.</p></div>
            <?php else: ?>
            <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light"><tr><th>Semester</th><th>Subject</th><th>Level</th><th class="text-center">Students</th><th class="text-center">Average</th><th class="text-center">Pass rate</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($past as $p): ?>
                    <tr>
                        <td><?php echo h($p['semester_name']); ?></td>
                        <td><?php echo h($p['subject_code'] . ' ' . $p['subject_name']); ?></td>
                        <td><?php echo h(level_label($p['level_group'])); ?></td>
                        <td class="text-center"><?php echo (int)$p['students']; ?></td>
                        <td class="text-center"><?php echo $p['avg_total'] ?? '–'; ?></td>
                        <td class="text-center"><?php echo $p['pass_rate'] !== null ? (int)$p['pass_rate'] . '%' : '–'; ?></td>
                        <td><a href="class_report.php?subject_id=<?php echo (int)$p['subject_id']; ?>&amp;semester_id=<?php echo (int)$p['semester_id']; ?>">Report</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
<?php require '../includes/page_end.php'; ?>

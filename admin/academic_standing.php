<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/semester.php';
require '../includes/grading.php';
require '../includes/progress.php';
require '../includes/academic_level.php';
require '../includes/audit.php';
require '../includes/export.php';

// ── Academic standing ───────────────────────────────────────────────────
// Every student's CGPA and latest-semester GPA, worked out the same way as
// the transcript (includes/progress.php: graded subjects only, credit
// weighted), and a standing:
//   Dean's List  latest semester GPA 3.50 or more with no subject failed
//   Good         CGPA 2.00 or more
//   Probation    CGPA below 2.00
//   No results   nothing graded yet
const STANDING_DEANS = 3.50;
const STANDING_MIN   = 2.00;
const STANDINGS = ['deans' => "Dean's List", 'good' => 'Good standing', 'probation' => 'Probation', 'none' => 'No results yet'];
const STANDING_BADGES = ['deans' => 'badge-status badge-status-excellent', 'good' => 'badge-status badge-status-pass', 'probation' => 'badge-status badge-status-fail', 'none' => 'badge-status badge-status-pending'];

$rows = mysqli_fetch_all(mysqli_query($conn, "SELECT s.id, s.student_id, u.full_name, c.course_name, c.academic_level, s.year_of_study,
        e.semester_id, sem.semester_name, sub.credit_hours, pr.total_score, pr.result_status
    FROM students s
    JOIN users u ON u.id = s.user_id
    JOIN courses c ON c.id = s.course_id
    LEFT JOIN student_enrollments e ON e.student_id = s.id
    LEFT JOIN semesters sem ON sem.id = e.semester_id
    LEFT JOIN subjects sub ON sub.id = e.subject_id
    LEFT JOIN predictions pr ON pr.student_id = e.student_id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
    ORDER BY s.id, sem.start_date, sem.id"), MYSQLI_ASSOC);

$students = [];
foreach ($rows as $r) {
    $sid = (int)$r['id'];
    $students[$sid] ??= ['id' => $sid, 'student_id' => $r['student_id'], 'name' => $r['full_name'], 'course' => $r['course_name'],
                         'level' => level_group_for($r['academic_level']), 'year' => $r['year_of_study'], 'sems' => [], 'credits' => 0.0, 'points' => 0.0];
    if ($r['total_score'] === null) continue;
    $st = &$students[$sid];
    $cr = (float)$r['credit_hours'];
    $gp = grade_from_score((float)$r['total_score'])[1];
    $st['credits'] += $cr;
    $st['points']  += $gp * $cr;
    $st['sems'][(int)$r['semester_id']] ??= ['name' => $r['semester_name'], 'credits' => 0.0, 'points' => 0.0, 'failed' => 0];
    $st['sems'][(int)$r['semester_id']]['credits'] += $cr;
    $st['sems'][(int)$r['semester_id']]['points']  += $gp * $cr;
    $st['sems'][(int)$r['semester_id']]['failed']  += $r['result_status'] === 'Fail' ? 1 : 0;
    unset($st);
}

$counts = array_fill_keys(array_keys(STANDINGS), 0);
foreach ($students as &$st) {
    $st['cgpa'] = $st['credits'] > 0 ? round($st['points'] / $st['credits'], 2) : null;
    $last = $st['sems'] ? end($st['sems']) : null;
    $st['gpa'] = $last && $last['credits'] > 0 ? round($last['points'] / $last['credits'], 2) : null;
    $st['last_sem'] = $last['name'] ?? null;
    $st['standing'] = $st['cgpa'] === null ? 'none'
        : ($st['cgpa'] < STANDING_MIN ? 'probation'
        : ($st['gpa'] >= STANDING_DEANS && !$last['failed'] ? 'deans' : 'good'));
    $counts[$st['standing']]++;
}
unset($st);

$f_standing = isset(STANDINGS[$_GET['standing'] ?? '']) ? $_GET['standing'] : '';
$f_level    = isset(LEVEL_GROUPS[$_GET['level'] ?? '']) ? $_GET['level'] : '';
$list = array_filter($students, fn($s) => ($f_standing === '' || $s['standing'] === $f_standing) && ($f_level === '' || $s['level'] === $f_level));
// Lowest CGPA first, so students needing help are at the top.
usort($list, fn($a, $b) => [$a['cgpa'] === null, $a['cgpa'], $a['name']] <=> [$b['cgpa'] === null, $b['cgpa'], $b['name']]);

if (($_GET['csv'] ?? '') === '1') {
    audit_log($conn, 'Report exported', 'Academic standing' . ($f_standing ? ' | ' . STANDINGS[$f_standing] : '') . ($f_level ? ' | ' . $f_level : ''));
    csv_download('academic_standing.csv', ['Student ID', 'Name', 'Programme', 'Level', 'Year', 'Latest semester', 'Latest GPA', 'CGPA', 'Credits graded', 'Standing'],
        array_map(fn($s) => [$s['student_id'], $s['name'], $s['course'], $s['level'], $s['year'], $s['last_sem'] ?? '', $s['gpa'] ?? '', $s['cgpa'] ?? '', $s['credits'], STANDINGS[$s['standing']]], $list));
}

$page_title = 'Academic Standing';
$page_h1_shown = true;
require '../includes/page_start.php';
?>
        <div class="page-header">
            <div>
                <h1><i class="bi bi-mortarboard me-2"></i>Academic Standing</h1>
                <p>CGPA and latest-semester GPA for every student, worked out as on the transcript. Dean's List: latest GPA <?php echo number_format(STANDING_DEANS, 2); ?>+ with nothing failed. Probation: CGPA below <?php echo number_format(STANDING_MIN, 2); ?>.</p>
            </div>
        </div>

        <div class="row g-3 mb-4">
            <?php foreach (STANDINGS as $k => $label): ?>
            <div class="col-6 col-lg-3">
                <a class="stat-card stat-card-link" href="?standing=<?php echo $k; ?>"><h2><?php echo $counts[$k]; ?></h2><p><?php echo h($label); ?></p></a>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="dashboard-card">
            <form method="GET" class="row g-2 align-items-end mb-4">
                <div class="col-md-4">
                    <label class="form-label" for="standing">Standing</label>
                    <select name="standing" id="standing" class="form-select form-select-sm">
                        <option value="">All</option>
                        <?php foreach (STANDINGS as $k => $v): ?><option value="<?php echo $k; ?>" <?php echo $f_standing === $k ? 'selected' : ''; ?>><?php echo h($v); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="level">Level</label>
                    <select name="level" id="level" class="form-select form-select-sm">
                        <option value="">All</option>
                        <?php foreach (LEVEL_GROUPS as $k => $v): ?><option value="<?php echo h($k); ?>" <?php echo $f_level === $k ? 'selected' : ''; ?>><?php echo h($v); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2"><button type="submit" class="btn btn-sm btn-primary-custom w-100">Filter</button></div>
                <div class="col-md-3 text-md-end">
                    <a class="btn btn-sm btn-outline-secondary" href="?<?php echo h(http_build_query(['standing' => $f_standing, 'level' => $f_level, 'csv' => 1])); ?>"><i class="bi bi-download me-1"></i>Download CSV</a>
                </div>
            </form>

            <?php if ($list): ?>
            <div class="table-responsive">
                <table class="table mb-0" style="font-size:0.88rem;">
                    <thead class="table-custom-header"><tr><th>Student</th><th>Programme</th><th class="text-center">Latest GPA</th><th class="text-center">CGPA</th><th>Standing</th></tr></thead>
                    <tbody>
                    <?php foreach ($list as $s): ?>
                        <tr>
                            <td><a href="view_student.php?id=<?php echo $s['id']; ?>"><?php echo h($s['name']); ?></a><span class="d-block text-muted small"><?php echo h($s['student_id']); ?></span></td>
                            <td><?php echo h($s['course']); ?><span class="d-block text-muted small"><?php echo h(level_label($s['level'])); ?> · Year <?php echo (int)$s['year']; ?></span></td>
                            <td class="text-center"><?php echo $s['gpa'] !== null ? number_format($s['gpa'], 2) . '<span class="d-block text-muted small">' . h($s['last_sem']) . '</span>' : '–'; ?></td>
                            <td class="text-center fw-semibold"><?php echo $s['cgpa'] !== null ? number_format($s['cgpa'], 2) : '–'; ?></td>
                            <td><span class="<?php echo STANDING_BADGES[$s['standing']]; ?>"><?php echo h(STANDINGS[$s['standing']]); ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
                <div class="empty-state"><i class="bi bi-mortarboard"></i>No students match.</div>
            <?php endif; ?>
        </div>
<?php require '../includes/page_end.php'; ?>

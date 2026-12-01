<?php
// ── A student's progress across semesters ───────────────────────────────
// GPA per semester and cumulative GPA (CGPA), the same rules as the
// transcript, plus the average total and pass/fail counts. Shown as a
// trend on the student dashboard and on the admin's View Student page.
//
// GPA = Σ(grade point × credit hours) ÷ Σ(credit hours of graded subjects).
// A subject without all four marks is "Grades Pending": it is left out of
// the GPA, never counted as 0.

require_once __DIR__ . '/grading.php';

// The transcript's letter grades: [lowest total, letter, grade point],
// best first. D+ and D (40–49) earn grade points that count towards GPA,
// although their status band is Fail: that is Nilai's grading scale,
// intended, not an error. The What-If Calculator reads the same list.
const GRADE_SCALE = [
    [90, 'A+', 4.00], [80, 'A', 4.00], [75, 'A-', 3.70], [70, 'B+', 3.50], [65, 'B', 3.00],
    [60, 'B-', 2.75], [55, 'C+', 2.50], [50, 'C', 2.00], [45, 'D+', 1.50], [40, 'D', 1.00], [0, 'F', 0.00],
];

// Letter grade and grade point for a total (transcript scale).
function grade_from_score($score) {
    foreach (GRADE_SCALE as [$min, $letter, $points]) {
        if ($score >= $min) return [$letter, $points];
    }
    return ['F', 0.00];
}

// Grades worth aiming for in "what do I need in the final exam?": A+ down
// to C (the lowest grade above Fail).
const TARGET_GRADES_MIN = 50;

// The final exam score each grade needs, once the other three marks are
// in. $marks: component => mark (final_exam ignored), $weights: fractions.
// Returns [['grade', 'points', 'min_total', 'status', 'needed', 'state']]
// where state is 'secured' (reached whatever the final), 'reachable'
// (needed is the lowest final exam mark, rounded up to one decimal) or
// 'out_of_reach' (more than 100 needed). null if a coursework mark is missing.
function final_exam_targets(array $marks, array $weights) {
    $points = 0.0;
    foreach (['assignment', 'midterm', 'attendance'] as $c) {
        if (($marks[$c] ?? null) === null || $marks[$c] === '') return null;
        $points += (float)$marks[$c] * $weights[$c];
    }
    $out = [];
    foreach (GRADE_SCALE as [$min, $letter, $gp]) {
        if ($min < TARGET_GRADES_MIN) break;
        $needed = ($min - $points) / $weights['final_exam'];
        $state  = $needed <= 0 ? 'secured' : ($needed > 100 ? 'out_of_reach' : 'reachable');
        $out[] = ['grade' => $letter, 'points' => $gp, 'min_total' => $min, 'status' => result_status($min),
                  'needed' => $state === 'reachable' ? ceil(round($needed * 10, 6)) / 10 : null, 'state' => $state];
    }
    return $out;
}

// The targets as a small table (student subject page; the What-If
// Calculator draws the same table in JavaScript).
function render_final_targets(array $targets) {
    ?>
    <div class="table-responsive">
    <table class="table table-sm mb-0 grade-targets table-scroll">
        <thead><tr><th>Grade</th><th>Total</th><th class="text-end">Final exam needed</th></tr></thead>
        <tbody>
        <?php foreach ($targets as $t): ?>
            <tr class="<?php echo $t['min_total'] == PASS_MARK ? 'is-pass-mark' : ''; ?>">
                <td><strong><?php echo h($t['grade']); ?></strong> <span class="text-muted small"><?php echo number_format($t['points'], 2); ?></span>
                    <?php if ($t['min_total'] == PASS_MARK): ?><span class="target-text-pass">Pass mark</span><?php endif; ?></td>
                <td><?php echo (int)$t['min_total']; ?>%+</td>
                <td class="text-end">
                    <?php if ($t['state'] === 'secured'): ?><span class="target-text-ok"><i class="bi bi-check-circle-fill me-1"></i>Already reached</span>
                    <?php elseif ($t['state'] === 'out_of_reach'): ?><span class="target-text-no">Out of reach</span>
                    <?php else: ?><strong><?php echo rtrim(rtrim(number_format($t['needed'], 1), '0'), '.'); ?>%</strong><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php
}

// One entry per semester the student was enrolled in, oldest first:
// ['semester_id', 'name', 'enrolled', 'graded', 'passed', 'failed',
//  'credits', 'gpa', 'cgpa', 'avg_score', 'subjects'] (gpa/cgpa/avg_score
// null until something is graded). 'subjects' lists each subject with its
// lecturer that semester (a deleted lecturer's name is kept, migration 017).
function student_semester_history($conn, $student_db_id) {
    $stmt = mysqli_prepare($conn, "SELECT sem.id AS semester_id, sem.semester_name, sub.subject_code, sub.subject_name, sub.credit_hours,
                                          pr.total_score, pr.result_status, COALESCE(lu.full_name, ls.former_lecturer_name) AS lecturer
                                   FROM student_enrollments e
                                   JOIN semesters sem ON sem.id = e.semester_id
                                   JOIN subjects sub ON sub.id = e.subject_id
                                   LEFT JOIN predictions pr ON pr.student_id = e.student_id
                                        AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
                                   LEFT JOIN lecturer_subjects ls ON ls.subject_id = e.subject_id AND ls.semester_id = e.semester_id
                                   LEFT JOIN users lu ON lu.id = ls.user_id
                                   WHERE e.student_id = ?
                                   ORDER BY sem.start_date, sem.id, sub.subject_code");
    mysqli_stmt_bind_param($stmt, "i", $student_db_id);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    $history = [];
    foreach ($rows as $r) {
        $sid = (int)$r['semester_id'];
        $history[$sid] ??= ['semester_id' => $sid, 'name' => $r['semester_name'], 'enrolled' => 0, 'graded' => 0,
                            'passed' => 0, 'failed' => 0, 'credits' => 0.0, 'points' => 0.0, 'score_sum' => 0.0, 'subjects' => []];
        $h = &$history[$sid];
        $h['enrolled']++;
        $h['subjects'][] = [
            'code'     => $r['subject_code'],
            'name'     => $r['subject_name'],
            'lecturer' => $r['lecturer'],
            'credits'  => (float)$r['credit_hours'],
            'total'    => $r['total_score'] === null ? null : (float)$r['total_score'],
            'grade'    => $r['total_score'] === null ? null : grade_from_score((float)$r['total_score'])[0],
            'status'   => $r['result_status'],
        ];
        if ($r['total_score'] !== null) {
            $credits = (float)$r['credit_hours'];
            $h['graded']++;
            $h['credits']   += $credits;
            $h['points']    += grade_from_score((float)$r['total_score'])[1] * $credits;
            $h['score_sum'] += (float)$r['total_score'];
            $h[$r['result_status'] === 'Fail' ? 'failed' : 'passed']++;
        }
        unset($h);
    }

    $cum_credits = $cum_points = 0.0;
    foreach ($history as &$h) {
        $cum_credits += $h['credits'];
        $cum_points  += $h['points'];
        $h['gpa']       = $h['credits'] > 0 ? round($h['points'] / $h['credits'], 2) : null;
        $h['cgpa']      = $cum_credits > 0 ? round($cum_points / $cum_credits, 2) : null;
        $h['avg_score'] = $h['graded'] > 0 ? round($h['score_sum'] / $h['graded'], 2) : null;
        unset($h['points'], $h['score_sum']);
    }
    unset($h);
    return array_values($history);
}

// "▲ 0.25" / "▼ 0.10" / "—" against the previous graded semester.
function progress_change_html($current, $previous) {
    if ($current === null || $previous === null) {
        return '<span class="text-muted">—</span>';
    }
    $diff = round($current - $previous, 2);
    if ($diff == 0) {
        return '<span class="text-muted">no change</span>';
    }
    return $diff > 0
        ? '<span class="text-success fw-semibold"><i class="bi bi-arrow-up-short"></i>' . number_format($diff, 2) . '</span>'
        : '<span class="text-danger fw-semibold"><i class="bi bi-arrow-down-short"></i>' . number_format(abs($diff), 2) . '</span>';
}

// The progress card: a GPA/CGPA trend chart (once two semesters have
// grades) and a table of every semester. $canvas_id must be unique on
// the page; call progress_chart_script() later with the same id.
function render_progress_card(array $history, $canvas_id, $title = 'Progress Across Semesters') {
    $graded = array_values(array_filter($history, fn($h) => $h['gpa'] !== null));
    ?>
    <div class="dashboard-card">
        <div class="card-header-title"><i class="bi bi-graph-up-arrow text-primary"></i><?php echo h($title); ?></div>
        <?php if (!$history): ?>
            <div class="empty-state"><i class="bi bi-graph-up"></i>No enrolments yet.</div>
        <?php else: ?>
        <div class="row g-4">
            <div class="<?php echo count($graded) >= 2 ? 'col-lg-7' : 'd-none'; ?>">
                <div style="position:relative; height:260px;">
                    <canvas id="<?php echo h($canvas_id); ?>" role="img" aria-label="GPA and cumulative GPA for each semester"></canvas>
                </div>
            </div>
            <div class="<?php echo count($graded) >= 2 ? 'col-lg-5' : 'col-12'; ?>">
                <div class="table-responsive">
                    <table class="table table-sm mb-0" style="font-size:0.84rem;">
                        <thead><tr><th>Semester</th><th class="text-center">Graded</th><th class="text-end">Average</th><th class="text-end">GPA</th><th class="text-end">CGPA</th></tr></thead>
                        <tbody>
                        <?php $prev = null; foreach ($history as $h): ?>
                            <tr>
                                <td><?php echo h($h['name']); ?><?php if ($h['failed']): ?> <span class="badge-status badge-status-fail ms-1" title="Subjects failed"><?php echo (int)$h['failed']; ?> failed</span><?php endif; ?></td>
                                <td class="text-center"><?php echo (int)$h['graded']; ?>/<?php echo (int)$h['enrolled']; ?></td>
                                <td class="text-end"><?php echo $h['avg_score'] === null ? '—' : number_format($h['avg_score'], 1) . '%'; ?></td>
                                <td class="text-end"><strong><?php echo $h['gpa'] === null ? '—' : number_format($h['gpa'], 2); ?></strong>
                                    <div class="text-nowrap" style="font-size:0.72rem;"><?php echo progress_change_html($h['gpa'], $prev); ?></div></td>
                                <td class="text-end"><?php echo $h['cgpa'] === null ? '—' : number_format($h['cgpa'], 2); ?></td>
                            </tr>
                        <?php if ($h['gpa'] !== null) $prev = $h['gpa']; endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="text-muted mb-0 mt-2" style="font-size:0.75rem;">
                    <?php echo count($graded) >= 2
                        ? 'GPA uses graded subjects only, weighted by credit hours; CGPA is cumulative.'
                        : 'A trend chart appears once two semesters have grades. GPA uses graded subjects only, weighted by credit hours.'; ?>
                </p>
            </div>
        </div>

        <?php // Each semester's subjects, lecturer and result; the newest semester open. ?>
        <h3 class="progress-subjects-title">Subjects by semester</h3>
        <?php foreach (array_reverse($history) as $i => $h): ?>
        <details class="progress-semester"<?php echo $i === 0 ? ' open' : ''; ?>>
            <summary>
                <span class="fw-semibold"><?php echo h($h['name']); ?></span>
                <span class="progress-semester-meta"><?php echo (int)$h['enrolled']; ?> subject<?php echo $h['enrolled'] == 1 ? '' : 's'; ?>
                    · GPA <?php echo $h['gpa'] === null ? '—' : number_format($h['gpa'], 2); ?>
                    · <?php echo (int)$h['passed']; ?> passed<?php echo $h['failed'] ? ', ' . (int)$h['failed'] . ' failed' : ''; ?></span>
            </summary>
            <div class="table-responsive">
                <table class="table table-sm mb-0" style="font-size:0.84rem;">
                    <thead><tr><th>Subject</th><th>Lecturer</th><th class="text-center">Credits</th><th class="text-end">Total</th><th class="text-center">Grade</th><th class="text-end">Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($h['subjects'] as $s): ?>
                        <tr>
                            <td><strong><?php echo h($s['code']); ?></strong> <?php echo h($s['name']); ?></td>
                            <td><?php echo $s['lecturer'] !== null ? h($s['lecturer']) : 'Not assigned'; ?></td>
                            <td class="text-center"><?php echo h(rtrim(rtrim(number_format($s['credits'], 1), '0'), '.')); ?></td>
                            <td class="text-end"><?php echo $s['total'] === null ? '—' : number_format($s['total'], 1) . '%'; ?></td>
                            <td class="text-center"><?php echo $s['grade'] === null ? '—' : h($s['grade']); ?></td>
                            <td class="text-end"><span class="<?php echo status_badge_class($s['status']); ?>"><?php echo h($s['status'] ?? 'Pending'); ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php
}

// Chart.js line chart for render_progress_card() (Chart.js must be loaded).
function progress_chart_script(array $history, $canvas_id) {
    $graded = array_values(array_filter($history, fn($h) => $h['gpa'] !== null));
    if (count($graded) < 2) {
        return '';
    }
    $data = json_encode([
        'labels' => array_column($graded, 'name'),
        'gpa'    => array_column($graded, 'gpa'),
        'cgpa'   => array_column($graded, 'cgpa'),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $id = json_encode($canvas_id, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return <<<HTML
<script>
(function () {
    const d = $data;
    function draw() {
    const old = Chart.getChart($id); if (old) old.destroy();
    const dark  = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    const muted = dark ? '#94A3B8' : '#64748B';
    const grid  = dark ? '#334155' : '#E2E8F0';
    const teal  = dark ? '#3CC8CD' : '#0D7377';
    const navy  = dark ? '#CBD5E1' : '#1A3A5C';
    new Chart(document.getElementById($id), {
        type: 'line',
        data: { labels: d.labels, datasets: [
            { label: 'GPA', data: d.gpa, borderColor: teal, backgroundColor: teal + '22', fill: true, tension: 0.25, pointRadius: 4, borderWidth: 2 },
            { label: 'CGPA', data: d.cgpa, borderColor: navy, borderDash: [5, 4], tension: 0.25, pointRadius: 3, borderWidth: 2, fill: false }
        ] },
        options: {
            responsive: true, maintainAspectRatio: false,
            scales: {
                y: { min: 0, max: 4, ticks: { stepSize: 1, color: muted }, grid: { color: grid } },
                x: { ticks: { color: muted }, grid: { display: false } }
            },
            plugins: {
                legend: { position: 'bottom', labels: { color: muted, usePointStyle: true, font: { size: 11 } } },
                tooltip: { callbacks: { label: c => ' ' + c.dataset.label + ': ' + c.raw.toFixed(2) } }
            }
        }
    });
    }
    draw();
    sptsOnThemeChange(function () { Chart.defaults.animation = false; draw(); });
})();
</script>
HTML;
}
?>

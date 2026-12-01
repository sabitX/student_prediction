<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/semester.php';
require '../includes/grading.php';
require '../includes/early_warning.php';
require '../includes/obe.php';

$user_id = $_SESSION['user_id'];

$full_name  = $_SESSION['full_name'];
$first_name = explode(' ', trim($full_name))[0];
$initials   = strtoupper(substr($first_name, 0, 1) . substr(explode(' ', trim($full_name))[1] ?? '', 0, 1));

// ── SECURE QUERY: Fetch Student Profile ───────────────────────────────
$stmt_student = mysqli_prepare($conn, "SELECT s.*, c.course_name AS course, c.academic_level, u.full_name, u.email
                                       FROM students s
                                       JOIN courses c ON c.id = s.course_id
                                       JOIN users u ON s.user_id = u.id
                                       WHERE s.user_id = ?");
mysqli_stmt_bind_param($stmt_student, "i", $user_id);
mysqli_stmt_execute($stmt_student);
$student = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_student));
mysqli_stmt_close($stmt_student);

if (!$student) {
    require '../includes/no_student_profile.php';
    exit();
}
$student_db_id = $student['id'];

// ── SECURE QUERY: This semester's subjects and results ────────────────
// Every subject the student is enrolled in for the active semester, with
// whatever marks exist so far (a subject with no marks yet shows Pending).
// The current semester of this student's level (each level has its own intake).
$my_semester     = student_active_semester($conn, $student_db_id);
$semester_id     = $my_semester ? $my_semester['id'] : 0;
$active_semester = h($my_semester ? $my_semester['semester_name'] : 'No current intake');
$stmt_perf = mysqli_prepare($conn, "SELECT sub.id AS subject_id, sub.subject_name, sub.subject_code,
                                     p.assignment, p.midterm, p.final_exam, p.attendance,
                                     pr.result_status, pr.total_score, " . WEIGHTS_COLS . "
                                     FROM student_enrollments e
                                     JOIN subjects sub ON e.subject_id = sub.id
                                     " . WEIGHTS_JOIN . "
                                     LEFT JOIN performance p ON p.enrollment_id = e.id
                                     LEFT JOIN predictions pr ON pr.student_id = e.student_id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
                                     WHERE e.student_id = ? AND e.semester_id = ?
                                     ORDER BY sub.subject_code");
mysqli_stmt_bind_param($stmt_perf, "ii", $student_db_id, $semester_id);
mysqli_stmt_execute($stmt_perf);
$rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt_perf), MYSQLI_ASSOC);
mysqli_stmt_close($stmt_perf);

// This semester: subjects taken, and how many are finished and passed
// (a result exists only once all four marks are in).
$total_subjects = count($rows);
$passed_now     = count(array_filter($rows, fn($r) => $r['total_score'] !== null && $r['result_status'] !== 'Fail'));

// Mid-semester outlook: subjects with some marks but no final exam yet
// (includes/early_warning.php), keyed by subject.
$outlook = [];
foreach (early_warnings($conn, $semester_id, 'student', $student_db_id) as $ew) {
    if (!$ew['analysis']['final_marked']) {
        $outlook[(int)$ew['subject_id']] = $ew;
    }
}

// Learning outcomes of this semester's subjects, and cumulative PLO
// attainment for the radar chart (includes/obe.php).
$outcomes = obe_subject_outcomes($conn, array_column($rows, 'subject_id'));

// GPA and CGPA for every semester so far (includes/progress.php).
require '../includes/progress.php';
$history = student_semester_history($conn, $student_db_id);
$plo_attainment = obe_student_plo($conn, $student_db_id);
$plo_has_data   = count(array_filter(array_column($plo_attainment, 'score'), fn($s) => $s !== null)) > 0;

// Summary boxes: CGPA so far, credits earned (passed subjects, every
// semester), and the next mentoring session.
$graded_history = array_values(array_filter($history, fn($h) => $h['cgpa'] !== null));
$cgpa           = $graded_history ? $graded_history[count($graded_history) - 1]['cgpa'] : null;
$credits_earned = 0.0;
foreach ($history as $h) {
    foreach ($h['subjects'] as $s) {
        if ($s['total'] !== null && $s['status'] !== 'Fail') $credits_earned += $s['credits'];
    }
}

// Subjects to get help with now, and the next booked session (includes/student_help.php).
require '../includes/student_help.php';
$attention    = student_attention($conn, $student_db_id, $semester_id);
$next_session = student_next_session($conn, $student_db_id);

// The latest announcements from this semester's lecturers (includes/announcements.php).
require '../includes/announcements.php';
const DASHBOARD_ANNOUNCEMENTS = 4;
$announcements = student_announcements($conn, $student_db_id, $semester_id, DASHBOARD_ANNOUNCEMENTS + 1);
$more_announcements = count($announcements) > DASHBOARD_ANNOUNCEMENTS;
$announcements = array_slice($announcements, 0, DASHBOARD_ANNOUNCEMENTS);

// Marks a subject is still waiting for, by name.
const COMPONENT_NAMES = ['assignment' => 'Assignment', 'midterm' => 'Midterm', 'final_exam' => 'Final exam', 'attendance' => 'Attendance'];

// Mark cell: "Not marked yet" when that component hasn't been assessed.
function mark_cell($v) {
    return $v === null ? '<span class="not-marked">Not marked yet</span>' : h(rtrim(rtrim($v, '0'), '.')) . '%';
}
?>
<?php
// Shared head, topbar and sidebar (includes/page_start.php); only this
// page's own CSS is here.
$page_title      = 'Student Dashboard';
$page_own_alerts = true;   // this page places its own messages
$page_styles     = <<<'CSS'
        .container {
            position: relative;
            z-index: 100; /* Ensure form sits above watermark */
        }

        /* ── Dashboard Cards ────────────────────────────────────────────── */
        .dashboard-card {
            background: #fff;
            border-radius: 12px;
            padding: 24px;
            box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border);
            height: 100%;
        }

        .card-header-title {
            font-size: 1.05rem;
            font-weight: 700;
            color: #1A3A5C;
            margin-bottom: 18px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        /* ── Stat Cards ─────────────────────────────────────────────────── */
        .stat-card {
            background: #fff;
            border-radius: 12px;
            padding: 20px;
            text-align: center;
            box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border);
            height: 100%;
        }


        .icon-wrap {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.3rem;
        }

        .stat-of { font-size: 1rem; font-weight: 700; color: #55606B; }
        .stat-sub { font-size: 0.75rem; color: #55606B; margin-top: 2px; }
        a.stat-card-link { text-decoration: none; transition: border-color 0.15s; }
        a.stat-card-link:hover { border-color: #0D7377; }
        .waiting-for { font-size: 0.72rem; color: #55606B; margin-top: 4px; }
        .subject-link { color: #1A3A5C; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; }
        .subject-link .bi { font-size: 0.75rem; color: #0D7377; transition: transform 0.15s; }
        .subject-link:hover { color: #0D7377; text-decoration: underline; }
        .subject-link:hover .bi { transform: translateX(2px); }
        [data-bs-theme="dark"] .subject-link { color: #E2E8F0 !important; }
        [data-bs-theme="dark"] .subject-link .bi, [data-bs-theme="dark"] .subject-link:hover { color: #5FD4D8 !important; }
        [data-bs-theme="dark"] .stat-of, [data-bs-theme="dark"] .stat-sub,
        [data-bs-theme="dark"] .waiting-for { color: #A8B3C2 !important; }
        .stat-value {
            font-size: 1.6rem;
            font-weight: 800;
            color: #1A3A5C;
            margin: 12px 0 2px;
            line-height: 1;
        }

        .stat-label {
            font-size: 0.82rem;
            color: #6C757D;
            font-weight: 500;
            margin: 0;
        }

        .table > tbody > tr > td {
            vertical-align: middle;
            font-size: 0.88rem;
            color: #334155;
            padding: 16px 12px;
            border-color: #F1F5F9;
        }

        .progress-bar { transition: width 1.2s ease-in-out; }
        /* Shared rules this page does not use (keeps its original look). */
        .dashboard-card { margin-bottom: 0; }
CSS;
require '../includes/page_start.php';
?>
    <div class="container mb-5" style="max-width:100%; margin-left:0;">

    <?php if ($attention): ?>
    <!-- Needs your attention: at-risk and failed subjects, with one-click help -->
    <section class="mb-4" aria-label="Needs your attention">
        <?php render_student_attention($attention); ?>
    </section>
    <?php endif; ?>

    <!-- Profile + Summary Row -->
    <div class="row g-4 mb-4">
        <!-- Profile Card -->
        <div class="col-md-5">
            <div class="dashboard-card">
                <div class="card-header-title">
                    <i class="bi bi-person-badge text-primary"></i>
                    My Academic Profile
                </div>
                <div class="d-flex flex-column gap-2" style="font-size:0.9rem; color:#475569;">
                    <div class="d-flex justify-content-between border-bottom pb-2">
                        <span class="text-muted">Student ID</span>
                        <span class="fw-semibold" style="color:#1A3A5C;"><?php echo h($student['student_id']); ?></span>
                    </div>
                    <div class="d-flex justify-content-between border-bottom pb-2 pt-1">
                        <span class="text-muted">Programme</span>
                        <span class="fw-semibold text-end" style="color:#1A3A5C;"><?php echo h($student['course']); ?></span>
                    </div>
                    <div class="d-flex justify-content-between border-bottom pb-2 pt-1">
                        <span class="text-muted">Year of Study</span>
                        <span class="fw-semibold" style="color:#1A3A5C;">Year <?php echo h($student['year_of_study']); ?></span>
                    </div>
                    <div class="d-flex justify-content-between pt-1">
                        <span class="text-muted">Email Address</span>
                        <span class="fw-semibold" style="color:#1A3A5C;"><?php echo h($student['email']); ?></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Stat Cards: CGPA, credits, this semester, next mentoring -->
        <div class="col-md-7">
            <div class="row g-3 h-100">
                <div class="col-6 col-sm-3">
                    <div class="stat-card d-flex flex-column align-items-center justify-content-center">
                        <div class="icon-wrap" style="background:#E0F4F4; color:#0D7377;">
                            <i class="bi bi-mortarboard-fill"></i>
                        </div>
                        <div class="stat-value"><?php echo $cgpa === null ? '—' : number_format($cgpa, 2); ?></div>
                        <div class="stat-label">CGPA</div>
                    </div>
                </div>
                <div class="col-6 col-sm-3">
                    <div class="stat-card d-flex flex-column align-items-center justify-content-center">
                        <div class="icon-wrap" style="background:#EAF4FB; color:#2563EB;">
                            <i class="bi bi-award-fill"></i>
                        </div>
                        <div class="stat-value"><?php echo rtrim(rtrim(number_format($credits_earned, 1), '0'), '.'); ?></div>
                        <div class="stat-label">Credits earned</div>
                    </div>
                </div>
                <div class="col-6 col-sm-3">
                    <div class="stat-card d-flex flex-column align-items-center justify-content-center">
                        <div class="icon-wrap" style="background:#FFF8E1; color:#B45309;">
                            <i class="bi bi-journal-check"></i>
                        </div>
                        <div class="stat-value"><?php echo $passed_now; ?> <span class="stat-of">/ <?php echo $total_subjects; ?></span></div>
                        <div class="stat-label">Passed this semester</div>
                    </div>
                </div>
                <div class="col-6 col-sm-3">
                    <a class="stat-card stat-card-link d-flex flex-column align-items-center justify-content-center" href="mentorship.php">
                        <div class="icon-wrap" style="background:#F1ECFB; color:#6D28D9;">
                            <i class="bi bi-calendar-event-fill"></i>
                        </div>
                        <?php if ($next_session): $ns_time = strtotime($next_session['session_date']); ?>
                            <div class="stat-value"><?php echo date('j M', $ns_time); ?></div>
                            <div class="stat-label">Next mentoring, <?php echo date('g:i A', $ns_time); ?></div>
                            <div class="stat-sub"><?php echo h($next_session['subject_code']); ?> · <?php echo h($next_session['status']); ?></div>
                        <?php else: ?>
                            <div class="stat-value">—</div>
                            <div class="stat-label">No mentoring booked</div>
                            <div class="stat-sub">Book a lecturer</div>
                        <?php endif; ?>
                    </a>
                </div>
            </div>
        </div>
    </div>

    <!-- This semester's results (first: what students check most) -->
    <div class="mb-4">
    <div class="dashboard-card p-0 overflow-hidden">
        <div class="p-4 border-bottom">
            <div class="card-header-title mb-0">
                <i class="bi bi-clipboard-data text-primary"></i>
                My Results This Semester — <?php echo $active_semester; ?>
            </div>
        </div>

        <?php if (count($rows) > 0): ?>
        <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead class="table-custom-header">
                <tr>
                    <th class="ps-4">Subject</th>
                    <th class="text-center">Assignment</th>
                    <th class="text-center">Midterm</th>
                    <th class="text-center">Final Exam</th>
                    <th class="text-center">Attendance</th>
                    <th style="min-width:180px;">Total Score</th>
                    <th class="text-center pe-4">Result</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row):
                    $has_score = $row['total_score'] !== null;
                    $score  = (float)$row['total_score'];
                    $status = $row['result_status'] ?? 'Pending';
                    
                    // Soft status badge and muted bar colour (includes/grading.php)
                    $badge     = status_badge_class($status);
                    $bar_color = status_hex_color($status);
                ?>
                <tr>
                    <td class="ps-4">
                        <a class="subject-link" href="subject.php?id=<?php echo (int)$row['subject_id']; ?>" title="Open <?php echo h($row['subject_code']); ?>: marks, what's still to come, outcomes and announcements">
                            <strong><?php echo h($row['subject_code']); ?></strong><i class="bi bi-chevron-right" aria-hidden="true"></i></a><br>
                        <span class="text-muted" style="font-size:0.8rem;"><?php echo h($row['subject_name']); ?></span>
                        <div>
                        <?php foreach ($outcomes[(int)$row['subject_id']] ?? [] as $clo):
                            $clo_score = obe_clo_score($row, $clo);
                            if ($clo_score === null) {
                                [$pill, $mark, $state] = [status_badge_class(null), '', 'not assessed yet'];
                            } elseif ($clo_score >= $clo['threshold']) {
                                [$pill, $mark, $state] = [status_badge_class('Excellent'), ' ✓', 'attained (' . ew_pct($clo_score) . ')'];
                            } else {
                                [$pill, $mark, $state] = [status_badge_class('At Risk'), ' ✗', 'not attained (' . ew_pct($clo_score) . ', needs ' . ew_pct($clo['threshold']) . ')'];
                            }
                        ?>
                            <span class="<?php echo $pill; ?> clo-pill" title="<?php echo h(obe_clo_label($clo) . ' — ' . $state); ?>"><?php echo h($clo['clo_code'] . $mark); ?></span>
                        <?php endforeach; ?>
                        </div>
                    </td>
                    <?php $row_weights = row_weights($row);
                    foreach (['assignment', 'midterm', 'final_exam', 'attendance'] as $component): ?>
                    <td class="text-center">
                        <?php echo mark_cell($row[$component]); ?>
                        <div class="text-muted" style="font-size:0.7rem;" title="Weight of this component in <?php echo h($row['subject_code']); ?>">×<?php echo weight_pct($row_weights[$component]); ?></div>
                    </td>
                    <?php endforeach; ?>
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <div class="progress flex-grow-1" style="height:10px; border-radius:6px; background:#F1F5F9;">
                                <div class="progress-bar"
                                     role="progressbar"
                                     data-width="<?php echo min($score, 100); ?>"
                                     style="width:0%; background:<?php echo $bar_color; ?>; border-radius:6px;">
                                </div>
                            </div>
                            <span class="fw-bold" style="min-width:48px; color:#1A3A5C; font-size:0.9rem;">
                                <?php echo $has_score ? number_format($score,1).'%' : '—'; ?>
                            </span>
                        </div>
                    </td>
                    <td class="text-center pe-4">
                        <span class="<?php echo $badge; ?>">
                            <?php echo h($status); ?>
                        </span>
                        <?php if (!$has_score && isset($outlook[(int)$row['subject_id']])):
                            $a = $outlook[(int)$row['subject_id']]['analysis']; ?>
                            <div class="text-muted mt-1" style="font-size:0.72rem;">Projected <?php echo ew_pct($a['projected']); ?></div>
                        <?php endif; ?>
                        <?php if (!$has_score):
                            $waiting = array_keys(array_filter(COMPONENT_NAMES, fn($n, $c) => $row[$c] === null, ARRAY_FILTER_USE_BOTH)); ?>
                            <div class="waiting-for">Waiting for: <?php echo h(implode(', ', array_map(fn($c) => COMPONENT_NAMES[$c], $waiting))); ?></div>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <p class="px-4 py-3 mb-0 border-top" style="font-size:0.78rem; color:#55606B;">
            Select a subject code to open its page: every mark and weight, what's still to come, and the final exam mark each grade needs.
            <?php if ($outcomes): ?><strong>CLO chips</strong> are the course outcomes each subject tests: ✓ attained, ✗ not attained yet. Point at a chip (or tap and hold) for its details.<?php endif; ?>
        </p>
        <?php else: ?>
            <div class="p-4">
                <div class="alert alert-info d-flex align-items-center gap-2 m-0" style="background:#EAF4FB; border-color:#BAE6FD; color:#0369A1;">
                    <i class="bi bi-info-circle-fill"></i>
                    You are not enrolled in any subjects for <?php echo $active_semester; ?> yet. Contact the admin office if this is wrong.
                </div>
            </div>
        <?php endif; ?>
    </div>
    </div>
    <!-- Announcements from this semester's lecturers -->
    <div class="mb-4">
        <div class="dashboard-card" id="announcements">
            <div class="card-header-title"><i class="bi bi-megaphone text-primary"></i>Announcements</div>
            <?php if ($announcements): ?>
                <?php render_announcements($announcements); ?>
                <?php if ($more_announcements): ?>
                    <p class="mb-0 mt-3" style="font-size:0.82rem;">Older announcements are on each subject's page.</p>
                <?php endif; ?>
            <?php else: ?>
                <p class="text-muted mb-0" style="font-size:0.88rem;">No announcements from your lecturers this semester yet. When they post one, it shows here and in the bell.</p>
            <?php endif; ?>
        </div>
    </div>

    <!-- Progress across semesters -->
    <div class="mb-4"><?php render_progress_card($history, 'progressChart', 'My Progress Across Semesters'); ?></div>

    <!-- Learning outcomes + mid-semester outlook -->
    <div class="row g-4 mb-4">
        <div class="col-lg-5">
            <div class="dashboard-card">
                <div class="card-header-title">
                    <i class="bi bi-bullseye text-primary"></i>
                    Skills You're Building
                </div>
                <?php if ($plo_has_data): ?>
                    <div style="position:relative; height:280px;">
                        <canvas id="ploRadar" aria-label="Programme learning outcome attainment chart" role="img"></canvas>
                    </div>
                    <div class="d-flex flex-wrap mt-2" style="font-size:0.78rem; column-gap:14px; color:#475569;">
                        <?php foreach ($plo_attainment as $plo): ?>
                            <span><strong><?php echo h($plo['plo_code']); ?></strong> <?php echo h($plo['plo_title']); ?></span>
                        <?php endforeach; ?>
                    </div>
                    <p class="text-muted mb-0 mt-2" style="font-size:0.78rem;">
                        Your programme builds these four skills (Programme Learning Outcomes, or PLOs). Each subject tests parts of them, called course outcomes (CLOs).
                        Your score for a skill is your average on those parts, across all semesters. Reach the dashed line to attain it.
                    </p>
                <?php else: ?>
                    <div class="empty-state">
                        <i class="bi bi-bullseye"></i>
                        <p class="mb-0" style="font-size:0.88rem;">Your outcome attainment appears once your lecturers have entered marks.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-lg-7">
            <div class="dashboard-card">
                <div class="card-header-title">
                    <i class="bi bi-binoculars text-primary"></i>
                    Mid-Semester Outlook
                </div>
                <?php if ($outlook): ?>
                    <p class="text-muted" style="font-size:0.8rem;">
                        Projected from the marks you have so far, before the final exam. Not an official result.
                    </p>
                    <?php foreach ($outlook as $ew): $a = $ew['analysis']; ?>
                    <div class="border-top pt-3 mt-3">
                        <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">
                            <div>
                                <strong style="color:#1A3A5C;"><?php echo h($ew['subject_code']); ?></strong>
                                <span class="text-muted" style="font-size:0.82rem;"><?php echo h($ew['subject_name']); ?></span>
                            </div>
                            <span class="<?php echo risk_badge_class($a['level']); ?>"><?php echo risk_label($a['level']); ?></span>
                        </div>
                        <div class="d-flex flex-wrap gap-3 mt-1" style="font-size:0.84rem; color:#475569;">
                            <span>Projected total: <strong><?php echo ew_pct($a['projected']); ?></strong>
                                (<span class="<?php echo status_badge_class($a['projected_status']); ?>"><?php echo h($a['projected_status']); ?></span>)</span>
                            <?php if ($a['min_final'] !== null): ?>
                                <span>Final exam needed to pass:
                                    <strong><?php echo $a['min_final'] > 100 ? 'over 100%' : ew_pct($a['min_final']); ?></strong></span>
                            <?php endif; ?>
                        </div>
                        <?php echo render_risk_reasons($a['reasons']); ?>
                    </div>
                    <?php endforeach; ?>
                    <?php if (array_filter($outlook, fn($ew) => $ew['analysis']['level'] !== 'ok')): ?>
                    <a href="mentorship.php" class="btn btn-sm btn-primary-custom mt-3"><i class="bi bi-people me-1"></i>Book a mentorship session</a>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="empty-state">
                        <i class="bi bi-binoculars"></i>
                        <p class="mb-0" style="font-size:0.88rem;">No subjects are waiting on a final exam with marks so far. Your outlook appears here once coursework marks are entered.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>


    </div>
<?php
// Modals and page scripts: page_end.php prints them after Bootstrap.
ob_start();
?>
<?php require '../includes/onboarding.php'; ?>
<?php $progress_script = progress_chart_script($history, 'progressChart'); ?>
<?php if ($plo_has_data || $progress_script): ?>
<script src="../assets/vendor/chartjs/chart.umd.min.js"></script>
<?php echo $progress_script; ?>
<?php endif; ?>
<?php if ($plo_has_data): ?>
<script>
(function () {
    function draw() {
    const old = Chart.getChart('ploRadar'); if (old) old.destroy();
    const dark  = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    const muted = dark ? '#94A3B8' : '#64748B';
    const grid  = dark ? '#334155' : '#E2E8F0';
    const teal  = dark ? '#3CC8CD' : '#0D7377';
    Chart.defaults.font.family = "'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif";
    const plos = <?php echo json_encode(array_values(array_map(fn($p) => [
        'code'   => $p['plo_code'],
        'title'  => $p['plo_code'] . ' ' . $p['plo_title'],
        'score'  => $p['score'],
        'target' => (float)$p['target_threshold'],
    ], $plo_attainment)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    new Chart(document.getElementById('ploRadar'), {
        type: 'radar',
        data: {
            labels: plos.map(p => p.code),
            datasets: [
                { label: 'My score', data: plos.map(p => p.score), borderColor: teal, backgroundColor: teal + '33', pointBackgroundColor: teal, borderWidth: 2, spanGaps: true },
                { label: 'Target', data: plos.map(p => p.target), borderColor: muted, borderDash: [5, 4], borderWidth: 1.5, pointRadius: 0, fill: false }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: { r: { min: 0, max: 100, ticks: { stepSize: 25, color: muted, backdropColor: 'transparent', font: { size: 10 } },
                           grid: { color: grid }, angleLines: { color: grid }, pointLabels: { color: muted, font: { size: 12, weight: '600' } } } },
            plugins: {
                legend: { position: 'bottom', labels: { color: muted, usePointStyle: true, font: { size: 11 } } },
                tooltip: { callbacks: {
                    title: items => plos[items[0].dataIndex].title,
                    label: c => ` ${c.dataset.label}: ${c.raw === null ? 'not assessed yet' : c.raw + '%'}` } }
            }
        }
    });
    }
    draw();
    sptsOnThemeChange(function () { Chart.defaults.animation = false; draw(); });
})();
</script>
<?php endif; ?>
<script>
window.addEventListener('load', () => {
    document.querySelectorAll('.progress-bar[data-width]').forEach(bar => {
        const target = bar.getAttribute('data-width');
        setTimeout(() => { bar.style.width = target + '%'; }, 200);
    });
});
</script>
<?php $page_scripts = ob_get_clean(); require '../includes/page_end.php'; ?>

<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/grading.php';
require '../includes/semester.php';

if (!isset($_SESSION['user_id']) or$_SESSION['role'] != 'admin') {
    header("Location: ../auth/login.php");
    exit();
}

$full_name  = $_SESSION['full_name'];
$first_name = explode(' ', trim($full_name))[0];
$initials   = strtoupper(substr($first_name, 0, 1) . substr(explode(' ', trim($full_name))[1] ?? '', 0, 1));
$active_semester = h(current_intake_summary($conn) ?? implode(' · ', array_map('semester_label', active_semesters($conn))));

// Results are per semester, so the dashboard shows the active semester.
// Every level's current intake together. $active_ids is ints from the
// DB ("0" when none), safe to inline below.
$active_ids = active_semester_id_list($conn);

// ── Email check: sends a test message to the signed-in admin ────────────
require '../includes/csrf.php';
require '../includes/mailer.php';
require '../includes/audit.php';
require_once '../includes/flash.php';
$flash   = flash_take();
$success = $flash['success'] ?? '';
$error   = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_test_email'])) {
    if (!csrf_verify()) {
        $error = "Your session expired or the request could not be verified. Please try again.";
    } else {
        $stmt = mysqli_prepare($conn, "SELECT email FROM users WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $_SESSION['user_id']);
        mysqli_stmt_execute($stmt);
        $me = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (send_test_mail($me['email'], $full_name)) {
            audit_log($conn, 'Email test', "Sent to {$me['email']} | OK");
            $success = "Test email sent to {$me['email']}. If it doesn't arrive in a few minutes, check the spam folder.";
        } else {
            audit_log($conn, 'Email test', "Sent to {$me['email']} | Failed: " . mail_last_error());
            $error = "The test email could not be sent. " . mail_last_error();
        }
    }
}
redirect_after_success($success, $error, [], 'admin_dashboard.php#email-status');
// The last test, for the Email card (the audit log keeps the current month).
$last_mail_test = mysqli_fetch_assoc(mysqli_query($conn, "SELECT details, created_at FROM audit_logs WHERE action = 'Email test' ORDER BY id DESC LIMIT 1"));

// ── Summary figures, all for the current intakes ────────────────────────
// Students: every student; how many have subjects this semester.
// Classes: subjects with students this semester, out of the subjects offered.
// Results: enrolments with a result so far, out of all enrolments.
$total_students    = (int)mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM students"))[0];
$students_enrolled = (int)mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(DISTINCT student_id) FROM student_enrollments WHERE semester_id IN ($active_ids)"))[0];
$total_subjects    = (int)mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM subjects WHERE is_archived = 0"))[0];
$subjects_running  = (int)mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(DISTINCT e.subject_id) FROM student_enrollments e JOIN subjects sub ON sub.id = e.subject_id AND sub.is_archived = 0 WHERE e.semester_id IN ($active_ids)"))[0];
$total_enrolments  = (int)mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM student_enrollments WHERE semester_id IN ($active_ids)"))[0];
$total_assessments = (int)mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM predictions WHERE semester_id IN ($active_ids)"))[0];

require '../includes/admin_todo.php';

// "Current intake: September 2026 (every level), ended 30 Nov 2026." —
// semesters sharing a name are listed once, with the levels they cover.
function dashboard_intake_line(array $active) {
    if (!$active) return 'No level has an active semester. Figures below are empty until one is set active.';
    $groups = [];
    foreach ($active as $sem) {
        $key = $sem['semester_name'] . '|' . (semester_has_ended($sem) ? $sem['end_date'] : '');
        $groups[$key]['name'] = $sem['semester_name'];
        $groups[$key]['ended'] = semester_has_ended($sem) ? $sem['end_date'] : null;
        $groups[$key]['levels'][] = $sem['level_group'];
    }
    $parts = array_map(fn($g) => $g['name'] . ' (' . (count($g['levels']) === count(LEVEL_GROUPS) && count($active) === count(LEVEL_GROUPS) ? 'every level' : implode(', ', $g['levels'])) . ')'
        . ($g['ended'] ? ', ended ' . date('j M Y', strtotime($g['ended'])) : ''), array_values($groups));
    return (count($active) === 1 && count($parts) === 1 ? 'Current intake: ' : 'Current intakes: ') . implode('; ', $parts) . '. Figures below are for ' . (count($active) === 1 ? 'this semester.' : 'these semesters.');
}

$status_counts = ['Excellent' => 0, 'Pass' => 0, 'At Risk' => 0, 'Fail' => 0];
$res_status = mysqli_query($conn, "SELECT result_status, COUNT(*) AS total FROM predictions WHERE semester_id IN ($active_ids) GROUP BY result_status");
while ($row = mysqli_fetch_assoc($res_status)) {
    $status_counts[$row['result_status']] = (int)$row['total'];
}
$excellent = $status_counts['Excellent'];
$pass      = $status_counts['Pass'];
$at_risk   = $status_counts['At Risk'];
$fail      = $status_counts['Fail'];

$subject_chart = mysqli_query($conn, "SELECT sub.subject_name, AVG(pr.total_score) as avg_score
                                       FROM predictions pr
                                       JOIN subjects sub ON pr.subject_id = sub.id AND sub.is_archived = 0
                                       WHERE pr.semester_id IN ($active_ids)
                                       GROUP BY pr.subject_id
                                       ORDER BY sub.subject_code");
$subject_labels = [];
$subject_scores = [];
$subject_statuses = [];   // coloured in the chart script (light/dark palette)
while ($row = mysqli_fetch_assoc($subject_chart)) {
    $subject_labels[] = $row['subject_name'];
    $avg = round($row['avg_score'], 2);
    $subject_scores[] = $avg;
    $subject_statuses[] = result_status($avg);
}

// Support requests still waiting for an admin (admin/support_requests.php).
require '../includes/support.php';
$todo = admin_todo_items($conn);
$support_counts = array_fill_keys(SUPPORT_STATUSES, 0);
foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT status, COUNT(*) AS c FROM support_requests GROUP BY status"), MYSQLI_ASSOC) as $row) {
    $support_counts[$row['status']] = (int)$row['c'];
}
$support_recent = mysqli_fetch_all(mysqli_query($conn, "SELECT id, reference_no, full_name, role, category, status, created_at
                                                         FROM support_requests WHERE status <> 'Resolved'
                                                         ORDER BY FIELD(status, 'Open', 'In Progress'), created_at DESC LIMIT 5"), MYSQLI_ASSOC);

// Programme Learning Outcome attainment across all active subjects this
// semester, and the CLOs that missed their class target (includes/obe.php).
require '../includes/obe.php';
$plo_institution = obe_institution_plo($conn, active_semester_ids($conn));
$plo_has_data    = array_sum(array_column($plo_institution, 'results')) > 0;
$cqi_list = [];
const CQI_SHOWN = 6;   // the rest open with "Show all"
foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, subject_code FROM subjects WHERE is_archived = 0 ORDER BY subject_code"), MYSQLI_ASSOC) as $sub) {
    foreach (active_semesters($conn) as $sem) {
        foreach (obe_cohort_clo($conn, (int)$sub['id'], $sem['id']) as $clo) {
            if ($clo['cqi_required']) {
                $cqi_list[] = ['subject_code' => $sub['subject_code'], 'level' => level_label($sem['level_group']), 'subject_id' => (int)$sub['id']] + $clo;
            }
        }
    }
}

usort($cqi_list, fn($a, $b) => [$a['cqi'] ? 1 : 0, $a['pct']] <=> [$b['cqi'] ? 1 : 0, $b['pct']]);

// Per-student summary for the active semester, one page at a time (see
// includes/pagination.php). Subqueries (not two LEFT JOINs) so the counts
// and averages aren't multiplied by each other.
require '../includes/pagination.php';
$list   = list_params();
$filter = "FROM students s JOIN users u ON s.user_id = u.id JOIN courses c ON c.id = s.course_id";
$types  = '';
$params = [];
if ($list['q'] !== '') {
    $filter .= " WHERE (u.full_name LIKE ? OR s.student_id LIKE ?)";
    $types   = 'ss';
    $params  = array_fill(0, 2, like_pattern($list['q']));
}

$stmt = mysqli_prepare($conn, "SELECT COUNT(*) AS n $filter");
if ($params) mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$roster_total = (int)mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['n'];
mysqli_stmt_close($stmt);
$list = list_clamp($list, $roster_total);

$stmt = mysqli_prepare($conn, "SELECT s.id as std_db_id, s.student_id, u.full_name, c.course_name AS course, s.year_of_study,
                                      (SELECT COUNT(*) FROM student_enrollments e WHERE e.student_id = s.id AND e.semester_id IN ($active_ids)) AS subjects_entered,
                                      (SELECT AVG(pr.total_score) FROM predictions pr WHERE pr.student_id = s.id AND pr.semester_id IN ($active_ids)) AS avg_score
                               $filter
                               ORDER BY u.full_name
                               LIMIT ? OFFSET ?");
mysqli_stmt_bind_param($stmt, "{$types}ii", ...[...$params, $list['limit'], $list['offset']]);
mysqli_stmt_execute($stmt);
$students_query = mysqli_stmt_get_result($stmt);
mysqli_stmt_close($stmt);
?>
<?php
// Shared head, topbar and sidebar (includes/page_start.php); only this
// page's own CSS is here.
$page_title      = 'Admin Dashboard';
$page_h1_shown   = true;   // the page header shows the <h1>
$page_own_alerts = true;   // this page places its own messages
$page_styles     = <<<'CSS'
        .container {
            position: relative;
            z-index: 100; /* Ensure form sits above watermark */
        }

        /* ── Dashboard Cards & Stat Blocks ──────────────────────────────── */
        .dashboard-card {
            background: #fff;
            border-radius: 16px;
            padding: 28px;
            box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border);
            height: 100%;
        }

        .stat-card {
            background: #fff;
            border-radius: 16px;
            padding: 22px 24px;
            box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border);
            height: 100%;
            position: relative;
            overflow: hidden;
            
        }
        .stat-card h2 { font-size: 2.1rem; font-weight: 800; color: #1A3A5C; margin: 6px 0 2px; line-height: 1; letter-spacing: -0.5px; }
        .stat-card p  { margin: 0; font-size: 0.82rem; color: #64748B; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; }

        .stat-card-link { display: block; text-decoration: none; transition: border-color 0.15s, box-shadow 0.15s; }
        .stat-card-link:hover { border-color: #0D7377; box-shadow: 0 6px 18px rgba(13,115,119,0.12); }
        .stat-card-link:focus-visible { outline: 3px solid rgba(13,115,119,0.45); outline-offset: 2px; }
        .stat-card .stat-text-sub { display: block; margin-top: 6px; padding-right: 52px; font-size: 0.8rem; color: #55606B; position: relative; z-index: 1; }

        /* To Do: one row per thing waiting, tinted by how urgent it is. */
        .todo-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
        .todo-item { display: flex; align-items: center; gap: 12px; padding: 10px 12px; border-radius: 10px; border: 1px solid #E5E9F0; border-left-width: 4px; font-size: 0.88rem; }
        .todo-item .todo-text { flex: 1; color: #334155; }
        .todo-item .todo-text-icon { font-size: 1.1rem; }
        .todo-bad  { border-left-color: #B42318; } .todo-bad .todo-text-icon  { color: #B42318; }
        .todo-warn { border-left-color: #B45309; } .todo-warn .todo-text-icon { color: #B45309; }
        .todo-info { border-left-color: #2563EB; } .todo-info .todo-text-icon { color: #2563EB; }
        [data-bs-theme="dark"] .todo-item { border-color: #334155; }
        [data-bs-theme="dark"] .todo-bad  { border-left-color: #F87171 !important; } [data-bs-theme="dark"] .todo-bad .todo-text-icon  { color: #F87171 !important; }
        [data-bs-theme="dark"] .todo-warn { border-left-color: #FBBF24 !important; } [data-bs-theme="dark"] .todo-warn .todo-text-icon { color: #FBBF24 !important; }
        [data-bs-theme="dark"] .todo-info { border-left-color: #60A5FA !important; } [data-bs-theme="dark"] .todo-info .todo-text-icon { color: #60A5FA !important; }
        [data-bs-theme="dark"] .stat-card .stat-text-sub { color: #A8B3C2 !important; }
        @media (max-width: 575.98px) { .stat-card .stat-text-sub { padding-right: 0; } .stat-card .bg-icon { font-size: 3.2rem; opacity: 0.1; } .todo-item { flex-wrap: wrap; } .todo-item .todo-text { flex-basis: calc(100% - 32px); } }

        .stat-card .stat-text-fail { color: #B42318; }
        [data-bs-theme="dark"] .stat-card .stat-text-fail { color: #F87171 !important; }
        .email-facts { display: grid; grid-template-columns: auto 1fr; gap: 4px 12px; margin: 0; font-size: 0.84rem; }
        .email-facts dt { font-weight: 600; color: #55606B; }
        .email-facts dd { margin: 0; }

        .stat-card .bg-icon {
            position: absolute; right: -12px; bottom: -12px;
            font-size: 5rem; opacity: 0.16; line-height: 1;
        }

        /* ── Tables ─────────────────────────────────────────────────────── */
        .table-custom-header th {
            background: #1A3A5C !important;
            color: #ffffff !important;
            font-weight: 600;
            font-size: 0.82rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-bottom: none;
            padding: 16px 12px;
            vertical-align: middle;
        }
        .table > tbody > tr > td {
            vertical-align: middle;
            font-size: 0.88rem;
            color: #334155;
            padding: 16px 12px;
            border-color: #F8FAFC;
        }
        /* Shared rules this page does not use (keeps its original look). */
        .dashboard-card { margin-bottom: 0; }
CSS;
require '../includes/page_start.php';
?>
    <div class="container mb-5" style="max-width:100%; margin-left:0;">

    <div class="page-header flex-wrap">
        <div>
            <h1><i class="bi bi-speedometer2 me-2"></i>Admin Dashboard</h1>
            <p><?php echo h(dashboard_intake_line(active_semesters($conn))); ?></p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="export.php?type=results" class="btn btn-sm btn-outline-secondary"><i class="bi bi-download me-1"></i>Results CSV</a>
            <a href="export.php?type=at_risk" class="btn btn-sm btn-outline-secondary"><i class="bi bi-exclamation-triangle me-1"></i>At-risk list CSV</a>
        </div>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-ok py-2 mb-4"><i class="bi bi-check-circle-fill me-2"></i><?php echo h($success); ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-bad py-2 mb-4"><i class="bi bi-exclamation-circle-fill me-2"></i><?php echo h($error); ?></div>
    <?php endif; ?>

    <!-- Summary Cards: each opens the page behind its figure -->
    <div class="row g-4 mb-4">
        <div class="col-sm-6 col-xl-3">
            <a href="manage_students.php" class="stat-card stat-card-link">
                <p>Students</p>
                <h2><?php echo $total_students; ?></h2>
                <span class="stat-text-sub"><?php echo $students_enrolled; ?> taking subjects this semester</span>
                <div class="bg-icon" style="color:#2563EB;"><i class="bi bi-people-fill"></i></div>
            </a>
        </div>
        <div class="col-sm-6 col-xl-3">
            <a href="manage_subjects.php" class="stat-card stat-card-link">
                <p>Subjects Running</p>
                <h2><?php echo $subjects_running; ?></h2>
                <span class="stat-text-sub">of <?php echo $total_subjects; ?> subjects offered have students</span>
                <div class="bg-icon" style="color:#0D7377;"><i class="bi bi-journal-code"></i></div>
            </a>
        </div>
        <div class="col-sm-6 col-xl-3">
            <a href="manage_enrollments.php" class="stat-card stat-card-link">
                <p>Results In</p>
                <h2><?php echo $total_assessments; ?></h2>
                <span class="stat-text-sub">of <?php echo $total_enrolments; ?> enrolments have marks</span>
                <div class="bg-icon" style="color:#D4A017;"><i class="bi bi-calculator-fill"></i></div>
            </a>
        </div>
        <div class="col-sm-6 col-xl-3">
            <a href="export.php?type=at_risk" class="stat-card stat-card-link">
                <p class="stat-text-fail">Failing Results</p>
                <h2 class="stat-text-fail"><?php echo $fail; ?></h2>
                <span class="stat-text-sub"><?php echo $at_risk; ?> more at risk · download the list</span>
                <div class="bg-icon" style="color:#DC2626;"><i class="bi bi-x-octagon-fill"></i></div>
            </a>
        </div>
    </div>

    <!-- To do, and the email check -->
    <div class="row g-4 mb-4">
        <div class="col-lg-8">
            <div class="dashboard-card">
                <div class="card-header-title">
                    <i class="bi bi-list-check text-primary"></i>To Do
                    <?php if ($todo): ?><span class="badge rounded-pill bg-secondary ms-1"><?php echo count($todo); ?></span><?php endif; ?>
                </div>
                <?php if ($todo): ?>
                    <ul class="todo-list">
                        <?php foreach ($todo as $item): ?>
                            <li class="todo-item todo-<?php echo h($item['tone']); ?>">
                                <i class="bi bi-<?php echo h($item['icon']); ?> todo-text-icon" aria-hidden="true"></i>
                                <span class="todo-text"><?php echo h($item['text']); ?></span>
                                <a href="<?php echo h($item['link']); ?>" class="btn btn-sm btn-outline-secondary text-nowrap"><?php echo h($item['action']); ?></a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <div class="empty-state py-3"><i class="bi bi-check2-circle"></i><p class="mb-0" style="font-size:0.88rem;">Nothing needs your attention right now.</p></div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="dashboard-card" id="email-status">
                <div class="card-header-title"><i class="bi bi-envelope-check text-primary"></i>Email</div>
                <?php if ($mail_cfg = mail_settings_summary()): ?>
                    <p class="mb-2" style="font-size:0.88rem;"><span class="badge-status badge-status-pass">Set up</span></p>
                    <dl class="email-facts">
                        <dt>Server</dt><dd><?php echo h($mail_cfg['server']); ?> · <?php echo h($mail_cfg['security']); ?></dd>
                        <dt>Sends as</dt><dd class="text-break"><?php echo h($mail_cfg['from']); ?></dd>
                        <dt>Last test</dt><dd>
                            <?php if ($last_mail_test):
                                $test_ok = str_ends_with($last_mail_test['details'], '| OK'); ?>
                                <span class="<?php echo $test_ok ? 'text-success' : 'text-danger'; ?>"><i class="bi bi-<?php echo $test_ok ? 'check-circle' : 'x-circle'; ?> me-1"></i><?php echo $test_ok ? 'Sent' : 'Failed'; ?></span>
                                <span class="text-muted">· <?php echo date('j M Y, g:i A', strtotime($last_mail_test['created_at'])); ?></span>
                            <?php else: ?><span class="text-muted">None this month</span><?php endif; ?>
                        </dd>
                    </dl>
                    <form method="POST" class="mt-3">
                        <?php echo csrf_field(); ?>
                        <button type="submit" name="send_test_email" class="btn btn-sm btn-primary-custom"><i class="bi bi-send me-1"></i>Send a test email to me</button>
                    </form>
                <?php else: ?>
                    <p class="mb-2" style="font-size:0.88rem;"><span class="badge-status badge-status-fail">Not set up</span></p>
                    <p class="text-muted mb-0" style="font-size:0.84rem;">Temporary passwords are shown on screen instead of emailed, and marks emails, early warnings and the monthly audit archive aren't sent. Add the MAIL_* settings to config/env.php (see env.example.php).</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <!-- Support Requests -->
    <div class="dashboard-card mb-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div class="card-header-title mb-0">
                <i class="bi bi-life-preserver text-primary"></i>Support Requests
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center" style="font-size:0.82rem;">
                <span class="badge <?php echo support_status_class('Open'); ?>"><?php echo $support_counts['Open']; ?> Open</span>
                <span class="badge <?php echo support_status_class('In Progress'); ?>"><?php echo $support_counts['In Progress']; ?> In Progress</span>
                <a href="support_requests.php" class="btn btn-sm btn-outline-secondary">View all</a>
            </div>
        </div>
        <?php if ($support_recent): ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0" style="font-size:0.85rem;">
                    <tbody>
                    <?php foreach ($support_recent as $sr): ?>
                        <tr>
                            <td style="padding:10px 8px;"><a href="support_requests.php?id=<?php echo (int)$sr['id']; ?>" class="fw-bold text-decoration-none"><?php echo h($sr['reference_no']); ?></a></td>
                            <td style="padding:10px 8px;"><?php echo h($sr['full_name']); ?> <span class="text-muted small">(<?php echo h(ucfirst($sr['role'])); ?>)</span></td>
                            <td style="padding:10px 8px;"><?php echo h(support_category_label($sr['category'])); ?></td>
                            <td style="padding:10px 8px;"><span class="badge <?php echo support_status_class($sr['status']); ?>"><?php echo h($sr['status']); ?></span></td>
                            <td class="text-end text-muted small text-nowrap" style="padding:10px 8px;"><?php echo date('d M Y, h:i A', strtotime($sr['created_at'])); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p class="text-muted mb-0" style="font-size:0.88rem;"><i class="bi bi-check2-circle me-1"></i>No open support requests.</p>
        <?php endif; ?>
    </div>

    <!-- Charts Row -->
    <div class="row g-4 mb-4">
        <div class="col-md-4">
            <div class="dashboard-card">
                <div class="card-header-title">
                    <i class="bi bi-pie-chart-fill text-primary"></i>Academic Standing Distribution
                </div>
                <?php if ($total_assessments > 0): ?>
                    <!-- FIX: Added relative wrapper for Chart.js maintainAspectRatio constraint -->
                    <div style="position: relative; height: 260px; width: 100%;">
                        <canvas id="pieChart"></canvas>
                    </div>
                <?php else: ?>
                    <div class="alert alert-info mt-3" style="font-size:0.88rem; background:#F8FAFC; border:none;">No assessment data yet.</div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-md-8">
            <div class="dashboard-card">
                <div class="card-header-title">
                    <i class="bi bi-bar-chart-fill text-primary"></i>Department Subject Averages
                </div>
                <?php if (count($subject_labels) > 0): ?>
                    <!-- FIX: Added relative wrapper for Chart.js maintainAspectRatio constraint -->
                    <div style="position: relative; height: 260px; width: 100%;">
                        <canvas id="barChart"></canvas>
                    </div>
                <?php else: ?>
                    <div class="alert alert-info mt-3" style="font-size:0.88rem; background:#F8FAFC; border:none;">No subject score data yet.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Outcome-Based Education -->
    <div class="row g-4 mb-4">
        <div class="col-md-7">
            <div class="dashboard-card">
                <div class="card-header-title">
                    <i class="bi bi-mortarboard-fill text-primary"></i>Programme Learning Outcome Attainment
                </div>
                <?php if ($plo_has_data): ?>
                    <div style="position: relative; height: 260px; width: 100%;">
                        <canvas id="ploChart" role="img" aria-label="Share of student results attaining each programme learning outcome"></canvas>
                    </div>
                    <p class="text-muted mb-0 mt-2" style="font-size:0.78rem;">
                        <?php echo implode(' · ', array_map(fn($p) => '<strong>' . h($p['plo_code']) . '</strong> ' . h($p['plo_title']), $plo_institution)); ?><br>
                        Share of student CLO results this semester that reached each PLO's target. The marker is the class KPI.
                    </p>
                <?php else: ?>
                    <div class="alert alert-info mt-3" style="font-size:0.88rem; background:#F8FAFC; border:none;">No outcome data yet.</div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-md-5">
            <div class="dashboard-card">
                <div class="card-header-title">
                    <i class="bi bi-arrow-repeat text-primary"></i>CLOs Below Target (CQI)
                </div>
                <?php if ($cqi_list): ?>
                    <p class="text-muted mb-2" style="font-size:0.8rem;"><?php echo count($cqi_list); ?> CLO<?php echo count($cqi_list) === 1 ? '' : 's'; ?> below the class target this semester<?php $cqi_open = count(array_filter($cqi_list, fn($c) => !$c['cqi'])); echo $cqi_open ? ", $cqi_open without an improvement action yet" : ''; ?>.</p>
                    <table class="table mb-0" style="font-size:0.84rem;">
                        <tbody>
                        <?php foreach ($cqi_list as $i => $clo): ?>
                            <tr<?php echo $i >= CQI_SHOWN ? ' class="cqi-more" hidden' : ''; ?>>
                                <td style="padding:10px 8px;">
                                    <a href="subject_outcomes.php?id=<?php echo $clo['subject_id']; ?>" class="fw-bold text-decoration-none"><?php echo h($clo['subject_code'] . ' ' . $clo['clo_code']); ?></a>
                                    <span class="text-muted d-block" style="font-size:0.75rem;"><?php echo h($clo['level'] . ' · ' . $clo['plo_code']); ?></span>
                                </td>
                                <td class="text-end" style="padding:10px 8px;">
                                    <span class="<?php echo status_badge_class('Fail'); ?>"><?php echo number_format($clo['pct'], 0); ?>% / <?php echo number_format($clo['kpi'], 0); ?>%</span>
                                </td>
                                <td class="text-end" style="padding:10px 8px; font-size:0.75rem; white-space:nowrap;">
                                    <?php echo $clo['cqi'] ? '<span class="text-success"><i class="bi bi-check2-circle"></i> Action logged</span>' : '<span class="text-muted">No action yet</span>'; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php if (count($cqi_list) > CQI_SHOWN): ?>
                        <button type="button" class="btn btn-sm btn-outline-secondary mt-3" id="cqiToggle" aria-expanded="false"
                                data-more="Show all <?php echo count($cqi_list); ?>" data-less="Show fewer">Show all <?php echo count($cqi_list); ?></button>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="empty-state">
                        <i class="bi bi-check2-circle"></i>
                        <p class="mb-0" style="font-size:0.88rem;">Every assessed CLO meets its class target this semester.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Students Table -->
    <div class="dashboard-card p-0 overflow-hidden mb-5">
        <div class="p-4 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div class="card-header-title mb-0">
                <i class="bi bi-list-columns-reverse text-primary"></i>Current Student Roster
            </div>
            <!-- Typing filters this page; Enter searches every student. -->
            <form method="GET" style="width: 280px;" role="search">
                <div class="input-group">
                    <span class="input-group-text bg-light border-0" style="color:#94A3B8;"><i class="bi bi-search"></i></span>
                    <input type="search" name="q" id="studentSearch" value="<?php echo h($list['q']); ?>" aria-label="Search students" class="form-control bg-light border-0" placeholder="Search by name or ID..." style="font-size:0.88rem; box-shadow:none;">
                </div>
            </form>
        </div>
        <?php if ($roster_total === 0): ?>
            <div class="empty-state p-4 text-center text-muted">
                <?php echo $list['q'] !== '' ? 'No students match "' . h($list['q']) . '". <a href="admin_dashboard.php">Show all</a>' : 'No students yet.'; ?>
            </div>
        <?php endif; ?>
        <div class="table-responsive">
        <table class="table table-hover mb-0" id="studentTable">
            <thead class="table-custom-header">
                <tr>
                    <th class="ps-4">Student ID</th>
                    <th>Full Name</th>
                    <th>Course</th>
                    <th>Year</th>
                    <th class="text-center">Subjects</th>
                    <th>Avg Score</th>
                    <th class="text-center pe-4">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php while ($row = mysqli_fetch_assoc($students_query)): ?>
                <tr>
                    <td class="ps-4 fw-bold" style="color:#1A3A5C; font-size:0.85rem;"><?php echo h($row['student_id']); ?></td>
                    <td class="fw-semibold text-dark"><?php echo h($row['full_name']); ?></td>
                    <td><span class="text-muted" style="font-size:0.82rem;"><?php echo h($row['course']); ?></span></td>
                    <td><span class="badge" style="background:#F1F5F9; color:#475569;">Year <?php echo $row['year_of_study']; ?></span></td>
                    <td class="text-center fw-medium text-muted"><?php echo $row['subjects_entered']; ?></td>
                    <td>
                        <?php
                        $avg =$row['avg_score'];
                        $badge = status_badge_class(result_status($avg));
                        echo $avg !== null
                            ? '<span class="'.$badge.'">'.number_format($avg,2).'%</span>'
                            : '<span class="'.status_badge_class(null).'">Pending</span>';
                        ?>
                    </td>
                    <td class="text-center pe-4">
                        <a href="view_student.php?id=<?php echo $row['std_db_id']; ?>"
                           class="btn btn-sm px-3 py-1 rounded-2 text-white" style="background:#0D7377; color:#FFFFFF; font-size:0.75rem; font-weight:600; letter-spacing:0.3px;">
                           <i class="bi bi-eye me-1"></i>View Profile
                        </a>
                    </td>
                </tr>
                <?php endwhile; ?>
            </tbody>
        </table>
        </div>
        <?php render_pagination($list, $roster_total); ?>
    </div>

    </div>
<?php
// Modals and page scripts: page_end.php prints them after Bootstrap.
ob_start();
?>
<script src="../assets/vendor/chartjs/chart.umd.min.js"></script>
<script>
// Drawn in the current theme's colours; redrawn when the theme changes
// (assets/js/theme-toggle.js), so switching needs no page reload.
function sptsDrawDashboardCharts() {
['pieChart', 'barChart', 'ploChart'].forEach(id => { const old = Chart.getChart(id); if (old) old.destroy(); });
const sptsDark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
const sptsHeadingColor = sptsDark ? '#E2E8F0' : '#1A3A5C';
const sptsMutedColor   = sptsDark ? '#94A3B8' : '#64748B';
const sptsGridColor    = sptsDark ? '#263447' : '#F1F5F9';
const sptsCardColor    = sptsDark ? '#1E293B' : '#FFFFFF';
// Charts may draw before the Inter web font loads: give a fallback so
// labels never drop to the browser's serif default.
Chart.defaults.font.family = "'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif";
// Muted status palette (includes/grading.php), lighter in dark mode.
const sptsStatusColors = sptsDark
    ? <?php echo json_encode(status_palette(true)); ?>
    : <?php echo json_encode(status_palette(false)); ?>;

// Doughnut chart with center total
<?php if ($total_assessments > 0): ?>
const pieCtx = document.getElementById('pieChart').getContext('2d');
const totalAssessments = <?php echo $total_assessments; ?>;

const centerTextPlugin = {
    id: 'centerText',
    beforeDraw(chart) {
        const { width, height, ctx } = chart;
        ctx.restore();
        ctx.font = 'bold 28px Inter, sans-serif';
        ctx.fillStyle = sptsHeadingColor;
        ctx.textBaseline = 'middle';
        ctx.textAlign = 'center';
        ctx.fillText(totalAssessments, width / 2, height / 2 - 10);
        ctx.font = '500 12px Inter, sans-serif';
        ctx.fillStyle = sptsMutedColor;
        ctx.fillText('Records', width / 2, height / 2 + 14);
        ctx.save();
    }
};

new Chart(pieCtx, {
    type: 'doughnut',
    data: {
        labels: ['Excellent', 'Pass', 'At Risk', 'Fail'],
        datasets: [{
            data: [<?php echo $excellent; ?>, <?php echo$pass; ?>, <?php echo $at_risk; ?>, <?php echo$fail; ?>],
            backgroundColor: ['Excellent', 'Pass', 'At Risk', 'Fail'].map(s => sptsStatusColors[s]),
            // Thin gaps in the card colour separate the segments.
            borderWidth: 2,
            borderColor: sptsCardColor,
            hoverOffset: 4
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '78%',   // a slimmer ring
        plugins: { legend: { position: 'bottom', labels: { color: sptsMutedColor, font: { size: 11 }, padding: 20, usePointStyle: true } } }
    },
    plugins: [centerTextPlugin]
});
<?php endif; ?>

// Smart color-coded bar chart
<?php if (count($subject_labels) > 0): ?>
const barCtx = document.getElementById('barChart').getContext('2d');
new Chart(barCtx, {
    type: 'bar',
    data: {
        labels: <?php echo json_encode($subject_labels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        datasets: [{
            label: 'Average Score (%)',
            data: <?php echo json_encode($subject_scores, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            backgroundColor: <?php echo json_encode($subject_statuses, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>.map(s => sptsStatusColors[s]),
            borderRadius: 6,
            borderWidth: 0,
            barThickness: 60
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: {
            y: {
                beginAtZero: true, max: 100,
                ticks: { callback: val => val + '%', font: { size: 11 }, color: sptsMutedColor },
                grid: { color: sptsGridColor, drawBorder: false }
            },
            x: {
                grid: { display: false },
                ticks: { font: { size: 11 }, color: sptsMutedColor }
            }
        },
        plugins: {
            legend: { display: false },
            tooltip: {
                backgroundColor: '#1E293B',
                padding: 12,
                callbacks: {
                    label: ctx => ` ${ctx.parsed.y}% — ${
                        ctx.parsed.y >= 80 ? 'Excellent' :
                        ctx.parsed.y >= 60 ? 'Pass' :
                        ctx.parsed.y >= 50 ? 'At Risk' : 'Fail'
                    }`
                }
            }
        }
    }
});
<?php endif; ?>

// PLO attainment vs class KPI
<?php if ($plo_has_data): ?>
const plos = <?php echo json_encode(array_values(array_map(fn($p) => [
    'code'  => $p['plo_code'],
    'title' => $p['plo_code'] . ' ' . $p['plo_title'],
    'pct'   => $p['pct'],
    'kpi'   => (float)$p['cohort_kpi_pct'],
    'n'     => $p['results'],
], $plo_institution)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
new Chart(document.getElementById('ploChart'), {
    data: {
        labels: plos.map(p => p.code),
        datasets: [
            { type: 'bar', label: 'Attained', data: plos.map(p => p.pct),
              backgroundColor: plos.map(p => p.pct !== null && p.pct >= p.kpi ? sptsStatusColors['Excellent'] : sptsStatusColors['Fail']),
              borderRadius: 6, maxBarThickness: 48 },
            { type: 'line', label: 'Class KPI', data: plos.map(p => p.kpi), showLine: false,
              pointStyle: 'line', pointRadius: 22, pointBorderWidth: 3, borderColor: sptsHeadingColor, backgroundColor: sptsHeadingColor }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: {
            y: { beginAtZero: true, max: 100, ticks: { callback: v => v + '%', font: { size: 11 }, color: sptsMutedColor }, grid: { color: sptsGridColor } },
            x: { grid: { display: false }, ticks: { font: { size: 11 }, color: sptsMutedColor } }
        },
        plugins: {
            legend: { position: 'bottom', labels: { color: sptsMutedColor, usePointStyle: true, font: { size: 11 } } },
            tooltip: { callbacks: { title: items => plos[items[0].dataIndex].title,
                                    label: c => c.dataset.type === 'line' ? ` KPI: ${c.raw}%`
                : ` ${c.raw === null ? 'not assessed' : c.raw + '%'} of ${plos[c.dataIndex].n} results` } }
        }
    }
});
<?php endif; ?>
}
sptsDrawDashboardCharts();
sptsOnThemeChange(function () { Chart.defaults.animation = false; sptsDrawDashboardCharts(); });

// CQI list: the first rows show; the button opens the rest.
const cqiToggle = document.getElementById('cqiToggle');
if (cqiToggle) cqiToggle.addEventListener('click', function () {
    const open = this.getAttribute('aria-expanded') !== 'true';
    document.querySelectorAll('.cqi-more').forEach(r => { r.hidden = !open; });
    this.setAttribute('aria-expanded', open ? 'true' : 'false');
    this.textContent = open ? this.dataset.less : this.dataset.more;
});

// Client-side student search
document.getElementById('studentSearch').addEventListener('input', function () {
    const q = this.value.toLowerCase();
    document.querySelectorAll('#studentTable tbody tr').forEach(row => {
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
});
</script>
<?php $page_scripts = ob_get_clean(); require '../includes/page_end.php'; ?>

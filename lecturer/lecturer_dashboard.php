<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';

if (!isset($_SESSION['user_id']) or $_SESSION['role'] != 'lecturer') {
    header("Location: ../auth/login.php");
    exit();
}

$user_id    = $_SESSION['user_id'];
$full_name  = $_SESSION['full_name'];
$first_name = explode(' ', trim($full_name))[0];
$initials   = strtoupper(substr($first_name, 0, 1) . substr(explode(' ', trim($full_name))[1] ?? '', 0, 1));
// Each level has its own current intake; the header shows them all.
$active_semester = h(current_intake_summary($conn) ?? implode(' · ', array_map('semester_label', active_semesters($conn))));

require '../includes/mentorship.php';
require '../includes/marks.php';
require '../includes/early_warning.php';
require_once '../includes/mailer.php';
require_once '../includes/audit.php';
require '../includes/obe.php';

$active_ids = active_semester_id_list($conn);   // ints, for IN (...)

// ── Intake filter (header): every level's current intake by default, or
// one semester (intake) picked from the list, current or earlier. ────────
$all_semesters = mysqli_fetch_all(mysqli_query($conn, "SELECT id, semester_name, level_group, is_active FROM semesters
    ORDER BY FIELD(level_group, 'Diploma', 'Bachelor', 'Postgraduate'), is_active DESC, start_date DESC"), MYSQLI_ASSOC);
$chosen = null;
foreach ($all_semesters as $sem) {
    if ((int)$sem['id'] === (int)($_GET['intake'] ?? 0)) $chosen = $sem;
}
$scope_ids = $chosen ? (string)(int)$chosen['id'] : $active_ids;   // ints, for IN (...)

// ── SECURE POST: CQI ACTION for a CLO that missed its target ───────────────
// obe_save_cqi() checks the CLO belongs to one of this lecturer's subjects
// in that semester and recalculates the attainment itself. The semester
// must be a current one.
if (isset($_POST['log_cqi']) && csrf_verify()) {
    $cqi_semester = active_semester_by_id($conn, (int)($_POST['semester_id'] ?? 0));
    [$ok, $msg] = obe_save_cqi($conn, (int)$user_id, (int)($_POST['clo_id'] ?? 0), $cqi_semester ? $cqi_semester['id'] : 0,
                               is_string($_POST['root_cause'] ?? null) ? $_POST['root_cause'] : '',
                               is_string($_POST['remedial_plan'] ?? null) ? $_POST['remedial_plan'] : '');
    $_SESSION['dashboard_flash'] = ['ok' => $ok, 'msg' => $msg];
    header("Location: lecturer_dashboard.php#outcomes");
    exit();
}

// ── SECURE POST: MENTORSHIP SESSION ACTIONS (CSRF-token protected) ─────────
// Rules (valid status transitions, clash check, future dates) live in
// includes/mentorship.php and only touch this lecturer's own sessions.
if (isset($_POST['session_action']) && isset($_POST['sid']) && csrf_verify()) {
    $session_action = is_string($_POST['session_action']) ? $_POST['session_action'] : '';
    [$ok, $msg] = mentor_session_action($conn, (int)$user_id, (int)$_POST['sid'], $session_action,
                                        is_string($_POST['new_date'] ?? null) ? $_POST['new_date'] : '',
                                        is_string($_POST['mentor_notes'] ?? null) ? $_POST['mentor_notes'] : '');
    $_SESSION['dashboard_flash'] = ['ok' => $ok, 'msg' => $msg];
    header("Location: lecturer_dashboard.php" . (in_array($session_action, ['complete', 'notes'], true) ? '#completed-sessions' : '#mentorship'));
    exit();
}
$flash = $_SESSION['dashboard_flash'] ?? null;
unset($_SESSION['dashboard_flash']);

// ── Stats scoped to THIS lecturer's classes in the current semesters (each
// level's active one) — the same rosters Enter Marks shows.
$stmt_stats = mysqli_prepare($conn,
    "SELECT COUNT(DISTINCT e.student_id) AS students,
            SUM(pr.result_status = 'Excellent') AS excellent,
            SUM(pr.result_status = 'Pass')      AS pass,
            SUM(pr.result_status = 'At Risk')   AS at_risk,
            SUM(pr.result_status = 'Fail')      AS fail
     FROM lecturer_subjects ls
     JOIN subjects sub ON sub.id = ls.subject_id AND sub.is_archived = 0
     JOIN student_enrollments e ON e.subject_id = ls.subject_id AND e.semester_id = ls.semester_id AND e.semester_id IN ($scope_ids)
     LEFT JOIN predictions pr ON pr.student_id = e.student_id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
     WHERE ls.user_id = ?");
mysqli_stmt_bind_param($stmt_stats, "i", $user_id);
mysqli_stmt_execute($stmt_stats);
$st = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_stats));
mysqli_stmt_close($stmt_stats);

$total_students = (int)$st['students'];
$excellent      = (int)$st['excellent'];
$pass           = (int)$st['pass'];
$at_risk        = (int)$st['at_risk'];
$fail           = (int)$st['fail'];

// ── SECURE QUERY: MENTORSHIP DATA ───────────────────────────────────────────
$stmt_pending = mysqli_prepare($conn,
    "SELECT ms.*, sub.subject_name, sub.subject_code,
             u.full_name as mentee_name, s.student_id as mentee_student_id
     FROM mentorship_sessions ms
     JOIN subjects sub ON ms.subject_id = sub.id
     JOIN students s ON ms.mentee_id = s.id
     JOIN users u ON s.user_id = u.id
     WHERE ms.mentor_id = ? AND ms.status = 'Pending'
     ORDER BY ms.created_at DESC");
mysqli_stmt_bind_param($stmt_pending, "i", $user_id);
mysqli_stmt_execute($stmt_pending);
$pending_sessions = mysqli_stmt_get_result($stmt_pending);
$pending_count = mysqli_num_rows($pending_sessions);
mysqli_stmt_close($stmt_pending);

$stmt_appr = mysqli_prepare($conn,
    "SELECT ms.*, sub.subject_name, sub.subject_code,
             u.full_name as mentee_name, s.student_id as mentee_student_id
     FROM mentorship_sessions ms
     JOIN subjects sub ON ms.subject_id = sub.id
     JOIN students s ON ms.mentee_id = s.id
     JOIN users u ON s.user_id = u.id
     WHERE ms.mentor_id = ? AND ms.status = 'Approved'
     ORDER BY ms.session_date ASC");
mysqli_stmt_bind_param($stmt_appr, "i", $user_id);
mysqli_stmt_execute($stmt_appr);
$approved_sessions = mysqli_stmt_get_result($stmt_appr);
mysqli_stmt_close($stmt_appr);

// Sessions completed in the last COMPLETED_DAYS days, with my notes and the
// student's rating (includes/mentorship.php), and my average rating overall.
const COMPLETED_DAYS = 90;
$stmt_done = mysqli_prepare($conn,
    "SELECT ms.session_id, ms.session_date, ms.mentor_notes, ms.rating, ms.feedback, sub.subject_code, sub.subject_name,
            u.full_name AS mentee_name, s.student_id AS mentee_student_id
     FROM mentorship_sessions ms
     JOIN subjects sub ON ms.subject_id = sub.id
     JOIN students s ON ms.mentee_id = s.id
     JOIN users u ON s.user_id = u.id
     WHERE ms.mentor_id = ? AND ms.status = 'Completed' AND ms.session_date >= NOW() - INTERVAL " . COMPLETED_DAYS . " DAY
     ORDER BY ms.session_date DESC LIMIT 20");
mysqli_stmt_bind_param($stmt_done, "i", $user_id);
mysqli_stmt_execute($stmt_done);
$completed_sessions = mysqli_fetch_all(mysqli_stmt_get_result($stmt_done), MYSQLI_ASSOC);
mysqli_stmt_close($stmt_done);
$stmt_avg = mysqli_prepare($conn, "SELECT AVG(rating) AS avg_rating, COUNT(rating) AS ratings FROM mentorship_sessions WHERE mentor_id = ? AND status = 'Completed'");
mysqli_stmt_bind_param($stmt_avg, "i", $user_id);
mysqli_stmt_execute($stmt_avg);
$my_rating = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_avg));
mysqli_stmt_close($stmt_avg);

// ── Mid-semester early-warning roster: my students whose final exam isn't
// marked yet and whose marks so far raise a flag, most serious first.
// One list across every current semester (each level's intake).
$roster = [];
foreach (active_semesters($conn) as $sem) {
    foreach (early_warnings($conn, $sem['id'], 'lecturer', $user_id) as $ew) {
        if (!$ew['analysis']['final_marked'] && $ew['analysis']['level'] !== 'ok') {
            $roster[] = $ew + ['level_group' => $sem['level_group'], 'semester_name' => $sem['semester_name']];
        }
    }
}
usort($roster, fn($x, $y) => [$x['analysis']['level'] !== 'critical', $x['analysis']['projected']]
                         <=> [$y['analysis']['level'] !== 'critical', $y['analysis']['projected']]);

// ── SECURE POST: email flagged students (includes/early_warning.php) ──────
// Only students on this lecturer's own roster above can be emailed: the
// posted enrolment is looked up in it, never trusted. "Email all" sends to
// students not yet told (or now more serious), at most EW_EMAIL_BATCH per
// click so the page never times out on a large class.
const EW_EMAIL_BATCH = 15;
if ((isset($_POST['ew_notify']) || isset($_POST['ew_notify_all'])) && csrf_verify()) {
    if (!mail_is_configured()) {
        $_SESSION['dashboard_flash'] = ['ok' => false, 'msg' => "Email isn't set up on this server, so nothing was sent."];
    } else {
        $by_enrolment = array_column($roster, null, 'enrollment_id');
        if (isset($_POST['ew_notify'])) {
            $targets = isset($by_enrolment[(int)$_POST['ew_notify']]) ? [$by_enrolment[(int)$_POST['ew_notify']]] : [];
        } else {
            $targets = array_values(array_filter($roster, 'ew_needs_notice'));
        }
        $left_over = max(0, count($targets) - EW_EMAIL_BATCH);
        $targets   = array_slice($targets, 0, EW_EMAIL_BATCH);
        $sent = $failed = [];
        foreach ($targets as $ew) {
            if (ew_send_notice($conn, $ew, (int)$user_id, $full_name, $ew['semester_name'])) {
                $sent[] = "{$ew['full_name']} ({$ew['subject_code']})";
            } else {
                $failed[] = $ew['full_name'];
            }
        }
        if ($sent) {
            audit_log($conn, 'Early warning emailed', implode('; ', $sent));
        }
        if (!$targets) {
            $msg = isset($_POST['ew_notify']) ? "That student isn't on your early-warning list any more." : "Everyone flagged has already been emailed.";
        } else {
            $msg = count($sent) . " early-warning email" . (count($sent) === 1 ? '' : 's') . " sent."
                 . ($failed ? " Could not send to: " . implode(', ', $failed) . "." : '')
                 . ($left_over ? " $left_over more still to email — click Email all again." : '');
        }
        $_SESSION['dashboard_flash'] = ['ok' => $sent && !$failed, 'msg' => $msg];
    }
    header("Location: lecturer_dashboard.php#early-warnings");
    exit();
}
$ew_unsent = count(array_filter($roster, 'ew_needs_notice'));
// The list shown follows the intake filter (emailing above always checks
// the full current list). Early warnings only exist for current intakes.
if ($chosen) {
    $roster = array_values(array_filter($roster, fn($ew) => (int)$ew['semester_id'] === (int)$chosen['id']));
    $ew_unsent = count(array_filter($roster, 'ew_needs_notice'));
}

// ── CLO attainment per class this semester, with CQI flags ─────────────────
// Classes with students only: a class nobody is enrolled in has nothing to show.
if ($chosen) {
    // Any semester, current or earlier: this lecturer's classes in it.
    $stmt = mysqli_prepare($conn, "SELECT sub.id AS subject_id, sub.subject_code, sub.subject_name, sem.id AS semester_id, sem.semester_name, sem.level_group,
                                          (SELECT COUNT(*) FROM student_enrollments e WHERE e.subject_id = sub.id AND e.semester_id = sem.id) AS students
                                   FROM lecturer_subjects ls JOIN subjects sub ON sub.id = ls.subject_id JOIN semesters sem ON sem.id = ls.semester_id
                                   WHERE ls.user_id = ? AND ls.semester_id = ? ORDER BY sub.subject_code");
    $chosen_id = (int)$chosen['id'];
    mysqli_stmt_bind_param($stmt, "ii", $user_id, $chosen_id);
    mysqli_stmt_execute($stmt);
    $my_subjects = array_values(array_filter(mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC), fn($c) => $c['students'] > 0));
    mysqli_stmt_close($stmt);
} else {
    $my_subjects = lecturer_classes($conn, (int)$user_id, true);
}
foreach ($my_subjects as &$sub) {
    $sub['clos'] = obe_cohort_clo($conn, $sub['subject_id'], $sub['semester_id']);
}
unset($sub);
$cqi_open = 0;
foreach ($my_subjects as $sub) {
    foreach ($sub['clos'] as $clo) {
        if ($clo['cqi_required'] && !$clo['cqi']) $cqi_open++;
    }
}
?>
<?php
// Shared head, topbar and sidebar (includes/page_start.php); only this
// page's own CSS is here.
$page_title      = 'Lecturer Dashboard';
$page_h1_shown = true;  // the page header shows the <h1>
$page_own_alerts = true;   // this page places its own messages
$page_styles     = <<<'CSS'
        body {
            font-family: 'Inter', system-ui, sans-serif;
            background: #E6E8E2;
            color: #1A1A2E;
            margin: 0;
            padding: 0;
            overflow-x: hidden;
        }

        .container {
            position: relative;
            z-index: 100; /* Ensure form sits above watermark */
        }

        /* Page Header */
        .page-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 24px; }

        .badge-semester { background: #0D7377; color: white; padding: 8px 16px; border-radius: 6px; font-weight: 600; font-size: 0.85rem; display: flex; align-items: center; gap: 8px; }
        .intake-filter { display: flex; align-items: center; gap: 8px; }
        .intake-filter label { color: #0D7377; font-size: 1.05rem; margin: 0; }
        .intake-filter .form-select { min-width: 230px; border-color: #0D7377; font-weight: 600; color: #1A3A5C; }
        [data-bs-theme="dark"] .intake-filter label { color: #5FD4D8 !important; }

        /* Stat Cards */
        .stat-card { background: white; border-radius: 12px; padding: 20px; box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border); display: flex; flex-direction: column; justify-content: center; height: 100%; position: relative; overflow: hidden; }
        .stat-card h3 { font-size: 1.8rem; font-weight: 700; margin: 0 0 4px; line-height: 1; }
        .stat-card p { font-size: 0.8rem; font-weight: 600; color: #1A3A5C; margin: 0; text-transform: uppercase; }
        .stat-card small { font-size: 0.75rem; color: #64748B; }

        .border-blue { border-left: 5px solid #3B82F6; }
        .border-green { border-left: 5px solid #10B981; }
        .border-yellow { border-left: 5px solid #F59E0B; }
        .border-red { border-left: 5px solid #EF4444; }


        /* Dashboard Cards */
        .dashboard-card { background: white; border-radius: 16px; padding: 28px; box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border); margin-bottom: 24px; }

        /* Action Buttons */
        .btn-action { font-size: 0.75rem; font-weight: 600; padding: 4px 12px; border-radius: 6px; border: none; transition: all 0.2s; }
        .btn-approve { background: #ECFDF5; color: #059669; border: 1px solid #A7F3D0; }
        .btn-approve:hover { background: #D1FAE5; }
        .btn-complete { background: #E0F2FE; color: #0369A1; border: 1px solid #BAE6FD; }
        .btn-complete:hover { background: #BAE6FD; }
        .btn-decline { background: #FEF2F2; color: #DC2626; border: 1px solid #FECACA; }
        .btn-decline:hover { background: #FEE2E2; }
        /* Shared rules this page does not use (keeps its original look). */
        .page-header { gap: normal; }
        .table > tbody > tr > td { vertical-align: inherit; font-size: inherit; color: var(--bs-table-color-state, var(--bs-table-color-type, var(--bs-table-color))); padding: .5rem .5rem; border-color: inherit; }
        .form-label { font-size: inherit; font-weight: inherit; color: inherit; }
CSS;
require '../includes/page_start.php';
?>

        <?php if ($flash): ?>
            <div class="alert <?php echo $flash['ok'] ? 'alert-success' : 'alert-danger'; ?> py-2 mb-4" style="font-size:0.88rem; border-radius:8px;">
                <?php echo h($flash['msg']); ?>
            </div>
        <?php endif; ?>

        <div class="page-header">
            <div>
                <h1>Lecturer Overview</h1>
                <p>Welcome back, <?php echo h($full_name); ?>. Monitor student standing and session requests.</p>
            </div>
            <form method="GET" class="intake-filter" role="search" aria-label="Intake">
                <label for="intakeFilter"><i class="bi bi-calendar3"></i><span class="visually-hidden">Intake</span></label>
                <select name="intake" id="intakeFilter" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All current intakes</option>
                    <?php $open_group = null; foreach ($all_semesters as $sem): ?>
                        <?php if ($sem['level_group'] !== $open_group): ?>
                            <?php echo $open_group !== null ? '</optgroup>' : ''; $open_group = $sem['level_group']; ?>
                            <optgroup label="<?php echo h(level_label($sem['level_group'])); ?>">
                        <?php endif; ?>
                        <option value="<?php echo (int)$sem['id']; ?>" <?php echo $chosen && (int)$chosen['id'] === (int)$sem['id'] ? 'selected' : ''; ?>>
                            <?php echo h(semester_label($sem) . ($sem['is_active'] ? ' (current)' : '')); ?>
                        </option>
                    <?php endforeach; echo $open_group !== null ? '</optgroup>' : ''; ?>
                </select>
                <noscript><button type="submit" class="btn btn-sm btn-primary-custom">Show</button></noscript>
            </form>
        </div>

        <?php if ($total_students === 0): ?>
            <div class="alert alert-bad py-3 mb-4 d-flex align-items-center gap-2" role="status">
                <i class="bi bi-inbox fs-5"></i>
                <div><strong>No data. Please request admin.</strong>
                    <span class="d-block small"><?php echo $chosen
                        ? 'You have no enrolled students in ' . h(semester_label($chosen)) . '.'
                        : 'You have no enrolled students in any current intake.'; ?>
                    The admin office assigns subjects and enrols students — use <a href="contact_admin.php">Support</a> (at the bottom of every page).</span></div>
            </div>
        <?php endif; ?>

        <!-- Stat Cards -->
        <div class="row g-4 mb-4">
            <div class="col-md-3">
                <div class="stat-card border-blue">
                    <h3 class="text-blue"><?php echo $total_students; ?></h3>
                    <p>Total Students</p>
                    <small><?php echo $chosen ? 'enrolled in ' . h(semester_label($chosen)) : 'enrolled in your current classes'; ?></small>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card border-green">
                    <h3 class="text-green"><?php echo $excellent + $pass; ?></h3>
                    <p>Passing Students</p>
                    <small>on track</small>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card border-yellow">
                    <h3 class="text-yellow"><?php echo $at_risk; ?></h3>
                    <p>At Risk</p>
                    <small>needs attention<?php echo $roster ? ' · + ' . count($roster) . ' early warning' . (count($roster) == 1 ? '' : 's') : ''; ?></small>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card border-red">
                    <h3 class="text-red"><?php echo $fail; ?></h3>
                    <p>Failing</p>
                    <small>critical standing</small>
                </div>
            </div>
        </div>

        <!-- Mid-Semester Early-Warning Roster -->
        <div class="dashboard-card" id="early-warnings">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                <div class="card-header-title">
                    <i class="bi bi-binoculars text-primary"></i>Mid-Semester Early Warnings
                    <?php if ($roster): ?>
                        <span class="badge bg-warning text-dark ms-2" style="font-size:0.75rem;"><?php echo count($roster); ?> flagged</span>
                    <?php endif; ?>
                </div>
                <?php if ($roster && mail_is_configured()): ?>
                    <form method="POST" onsubmit="return confirm(<?php echo h(json_encode("Email an early warning to $ew_unsent student" . ($ew_unsent === 1 ? '' : 's') . " who haven't been told yet (or whose risk is now critical)?")); ?>);">
                        <?php echo csrf_field(); ?>
                        <button type="submit" name="ew_notify_all" value="1" class="btn btn-sm btn-primary-custom" <?php echo $ew_unsent ? '' : 'disabled'; ?>>
                            <i class="bi bi-envelope me-1"></i>Email all not yet told (<?php echo $ew_unsent; ?>)
                        </button>
                    </form>
                <?php endif; ?>
            </div>
            <p class="text-muted" style="font-size:0.82rem; margin-top:-8px;">
                Students whose final exam isn't marked yet and whose marks so far point to trouble.
                Projections blend the coursework marked so far with the student's earlier results
                (or the class average for new students).
                <?php if ($roster && !mail_is_configured()): ?>
                    <br><i class="bi bi-envelope-exclamation me-1"></i>Email isn't set up on this server, so warnings can't be emailed; students still see them on their dashboard.
                <?php endif; ?>
            </p>
            <?php if ($roster): ?>
            <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" style="font-size:0.86rem;">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Student</th>
                        <th>Subject</th>
                        <th class="text-center">Asg / Mid / Att</th>
                        <th class="text-center">Projected</th>
                        <th class="text-center">Final needed</th>
                        <th>Why</th>
                        <th class="text-center">Student told</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($roster as $ew): $a = $ew['analysis']; ?>
                    <tr>
                        <td class="ps-3">
                            <strong style="color:#1A3A5C;"><?php echo h($ew['full_name']); ?></strong><br>
                            <span class="text-muted" style="font-size:0.75rem;"><?php echo h($ew['student_code']); ?></span>
                        </td>
                        <td><strong><?php echo h($ew['subject_code']); ?></strong><br><span class="text-muted small"><?php echo h(level_label($ew['level_group'])); ?></span></td>
                        <td class="text-center text-nowrap">
                            <?php echo implode(' / ', array_map(fn($k) => $ew[$k] === null ? '—' : h(ew_pct($ew[$k])), ['assignment', 'midterm', 'attendance'])); ?>
                        </td>
                        <td class="text-center">
                            <strong><?php echo ew_pct($a['projected']); ?></strong><br>
                            <span class="<?php echo risk_badge_class($a['level']); ?>"><?php echo risk_label($a['level']); ?></span>
                        </td>
                        <td class="text-center"><?php echo $a['min_final'] === null ? '—' : ($a['min_final'] > 100 ? 'over 100%' : ew_pct($a['min_final'])); ?></td>
                        <td style="min-width:260px;"><?php echo render_risk_reasons($a['reasons']); ?></td>
                        <td class="text-center text-nowrap" style="font-size:0.78rem;">
                            <?php if ($ew['notified_at']): ?>
                                <span class="text-success" title="Emailed at the <?php echo h($ew['notified_level']); ?> level"><i class="bi bi-envelope-check me-1"></i><?php echo date('d M', strtotime($ew['notified_at'])); ?></span><br>
                            <?php else: ?>
                                <span class="text-muted">Not yet</span><br>
                            <?php endif; ?>
                            <?php if (mail_is_configured()): ?>
                            <form method="POST" class="d-inline">
                                <?php echo csrf_field(); ?>
                                <button type="submit" name="ew_notify" value="<?php echo (int)$ew['enrollment_id']; ?>" class="btn btn-link btn-sm p-0" style="font-size:0.78rem;"
                                        onclick="return confirm(<?php echo h(json_encode('Email this early warning to ' . $ew['full_name'] . ' (' . $ew['email'] . ')?')); ?>);">
                                    <?php echo $ew['notified_at'] ? 'Email again' : 'Email'; ?>
                                </button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <i class="bi bi-binoculars"></i>
                <p class="mb-0">No early warnings — every student with marks so far is on track, or their final exam is already marked.</p>
            </div>
            <?php endif; ?>
        </div>

        <!-- CLO Attainment & CQI -->
        <div class="dashboard-card" id="outcomes">
            <div class="card-header-title">
                <i class="bi bi-diagram-3 text-primary"></i>Learning Outcome Attainment &amp; CQI
                <?php if ($cqi_open > 0): ?>
                    <span class="badge bg-danger ms-2" style="font-size:0.75rem;"><?php echo $cqi_open; ?> need a CQI action</span>
                <?php endif; ?>
            </div>
            <p class="text-muted" style="font-size:0.82rem; margin-top:-8px;">
                Share of assessed students who reached each CLO's target this semester. Below the class target (KPI),
                the CLO needs a Continuous Quality Improvement action.
            </p>
            <?php if (!$my_subjects): ?>
            <div class="empty-state"><i class="bi bi-journal"></i><p class="mb-0">No subjects are assigned to you.</p></div>
            <?php endif; ?>
            <?php foreach ($my_subjects as $sub): ?>
            <h6 class="fw-bold mt-3 mb-2" style="color:#1A3A5C;"><?php echo h($sub['subject_code']); ?> <span class="text-muted fw-normal" style="font-size:0.85rem;"><?php echo h($sub['subject_name'] . ' · ' . semester_label($sub)); ?></span></h6>
            <div class="table-responsive mb-2">
            <table class="table align-middle mb-0" style="font-size:0.85rem;">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">CLO</th>
                        <th>Assessed by</th>
                        <th class="text-center">Attained</th>
                        <th class="text-center">KPI</th>
                        <th class="text-center">Status</th>
                        <th class="text-center pe-3">CQI</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sub['clos'] as $clo): ?>
                    <tr>
                        <td class="ps-3" title="<?php echo h(obe_clo_label($clo)); ?>">
                            <strong><?php echo h($clo['clo_code']); ?></strong>
                            <span class="text-muted" style="font-size:0.75rem;"><?php echo h($clo['bloom_level'] . ' · ' . $clo['plo_code']); ?></span><br>
                            <span class="text-muted" style="font-size:0.78rem;"><?php echo h($clo['clo_description']); ?></span>
                        </td>
                        <td style="font-size:0.8rem;"><?php echo $clo['components'] ? h(implode(', ', array_map(fn($c) => MARK_FIELDS[$c], $clo['components']))) : '<span class="text-muted">Nothing</span>'; ?></td>
                        <td class="text-center text-nowrap">
                            <?php if ($clo['pct'] === null): ?>—<?php else: ?>
                                <strong><?php echo number_format($clo['pct'], 0); ?>%</strong>
                                <span class="text-muted" style="font-size:0.75rem;">(<?php echo $clo['attained']; ?>/<?php echo $clo['assessed']; ?>)</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center"><?php echo number_format($clo['kpi'], 0); ?>%</td>
                        <td class="text-center">
                            <?php if ($clo['pct'] === null): ?>
                                <span class="<?php echo status_badge_class(null); ?>">Not assessed</span>
                            <?php elseif ($clo['cqi_required']): ?>
                                <span class="<?php echo status_badge_class('Fail'); ?>">CQI required</span>
                            <?php else: ?>
                                <span class="<?php echo status_badge_class('Excellent'); ?>">Meets KPI</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center pe-3">
                            <?php if ($clo['cqi']): ?>
                                <span class="d-block text-muted" style="font-size:0.72rem;" title="<?php echo h('Root cause: ' . $clo['cqi']['root_cause'] . "\nPlan: " . $clo['cqi']['remedial_plan']); ?>">
                                    <i class="bi bi-check2-circle"></i> Logged <?php echo date('d M', strtotime($clo['cqi']['updated_at'])); ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($clo['pct'] !== null && ($clo['cqi_required'] || $clo['cqi']) && active_semester_by_id($conn, $sub['semester_id'])): // CQI is recorded for current intakes only ?>
                            <button type="button" class="btn btn-action btn-complete" data-bs-toggle="modal" data-bs-target="#cqiModal"
                                    data-clo="<?php echo (int)$clo['id']; ?>" data-semester="<?php echo (int)$sub['semester_id']; ?>"
                                    data-title="<?php echo h(class_label($sub) . ' ' . $clo['clo_code'] . ' — ' . number_format($clo['pct'], 0) . '% attained (KPI ' . number_format($clo['kpi'], 0) . '%)'); ?>"
                                    data-cause="<?php echo h($clo['cqi']['root_cause'] ?? ''); ?>"
                                    data-plan="<?php echo h($clo['cqi']['remedial_plan'] ?? ''); ?>">
                                <i class="bi bi-pencil-square me-1"></i><?php echo $clo['cqi'] ? 'Edit' : 'Log action'; ?>
                            </button>
                            <?php elseif ($clo['pct'] !== null): ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- Mentorship Session Requests -->
        <div class="dashboard-card" id="mentorship">
            <div class="card-header-title">
                <i class="bi bi-calendar-check text-primary"></i>Mentorship Sessions
                <?php if ($pending_count > 0): ?>
                    <span class="badge bg-warning text-dark ms-2" style="font-size:0.75rem;"><?php echo $pending_count; ?> Pending</span>
                <?php endif; ?>
            </div>

            <h6 class="fw-bold mb-3" style="font-size:0.82rem; color:#64748B; text-transform:uppercase; letter-spacing:0.5px;">Requires Action</h6>
            <?php if ($pending_count > 0): ?>
            <div class="table-responsive mb-4">
            <table class="table table-hover align-middle mb-0" style="font-size:0.88rem;">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Student</th>
                        <th>Subject</th>
                        <th>Requested Date & Time</th>
                        <th>Notes</th>
                        <th class="text-center pe-3">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($req = mysqli_fetch_assoc($pending_sessions)): ?>
                    <tr>
                        <td class="ps-3 border-start border-warning border-3">
                            <strong style="color:#1A3A5C;"><?php echo h($req['mentee_name']); ?></strong><br>
                            <span class="text-muted" style="font-size:0.75rem;"><?php echo h($req['mentee_student_id']); ?></span>
                        </td>
                        <td><strong><?php echo h($req['subject_code']); ?></strong><br><span class="text-muted" style="font-size:0.75rem;"><?php echo h($req['subject_name']); ?></span></td>
                        <td><i class="bi bi-clock me-1 text-muted"></i><?php echo date('d M Y, h:i A', strtotime($req['session_date'])); ?></td>
                        <td style="max-width:200px; font-size:0.8rem; color:#64748B;">
                            <?php echo $req['meeting_notes'] ? h($req['meeting_notes']) : '—'; ?>
                        </td>
                        <td class="text-center pe-3">
                            <form method="POST" class="d-inline">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="sid" value="<?php echo $req['session_id']; ?>">
                                <input type="hidden" name="session_action" value="approve">
                                <button type="submit" class="btn btn-action btn-approve me-1"><i class="bi bi-check-lg me-1"></i>Approve</button>
                            </form>
                            <button type="button" class="btn btn-action btn-complete me-1" data-bs-toggle="modal" data-bs-target="#rescheduleModal"
                                    data-sid="<?php echo (int)$req['session_id']; ?>" data-student="<?php echo h($req['mentee_name']); ?>">
                                <i class="bi bi-calendar-range me-1"></i>Reschedule
                            </button>
                            <form method="POST" class="d-inline" onsubmit="return confirm('Decline this session request?');">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="sid" value="<?php echo $req['session_id']; ?>">
                                <input type="hidden" name="session_action" value="decline">
                                <button type="submit" class="btn btn-action btn-decline"><i class="bi bi-x-lg me-1"></i>Decline</button>
                            </form>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php else: ?>
            <div class="empty-state mb-4">
                <i class="bi bi-calendar2-check"></i>
                <p class="mb-0">No pending session requests.</p>
            </div>
            <?php endif; ?>

            <h6 class="fw-bold mb-3" style="font-size:0.82rem; color:#64748B; text-transform:uppercase; letter-spacing:0.5px;">Upcoming Approved Sessions</h6>
            <?php if (mysqli_num_rows($approved_sessions) > 0): ?>
            <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" style="font-size:0.88rem;">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Student</th>
                        <th>Subject</th>
                        <th>Date & Time</th>
                        <th>Notes</th>
                        <th class="text-center pe-3">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($sess = mysqli_fetch_assoc($approved_sessions)): ?>
                    <tr>
                        <td class="ps-3 border-start border-success border-3">
                            <strong style="color:#1A3A5C;"><?php echo h($sess['mentee_name']); ?></strong><br>
                            <span class="text-muted" style="font-size:0.75rem;"><?php echo h($sess['mentee_student_id']); ?></span>
                        </td>
                        <td><strong><?php echo h($sess['subject_code']); ?></strong><br><span class="text-muted" style="font-size:0.75rem;"><?php echo h($sess['subject_name']); ?></span></td>
                        <td><i class="bi bi-calendar2-event me-1 text-muted"></i><?php echo date('d M Y, h:i A', strtotime($sess['session_date'])); ?></td>
                        <td style="max-width:200px; font-size:0.8rem; color:#64748B;">
                            <?php echo $sess['meeting_notes'] ? h($sess['meeting_notes']) : '—'; ?>
                        </td>
                        <td class="text-center pe-3 text-nowrap">
                            <button type="button" class="btn btn-action btn-complete me-1" data-bs-toggle="modal" data-bs-target="#rescheduleModal"
                                    data-sid="<?php echo (int)$sess['session_id']; ?>" data-student="<?php echo h($sess['mentee_name']); ?>">
                                <i class="bi bi-calendar-range me-1"></i>Reschedule
                            </button>
                            <form method="POST" class="d-inline" onsubmit="return confirm('Cancel this approved session? The student will see it as declined.');">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="sid" value="<?php echo $sess['session_id']; ?>">
                                <input type="hidden" name="session_action" value="decline">
                                <button type="submit" class="btn btn-action btn-decline me-1"><i class="bi bi-x-lg me-1"></i>Cancel</button>
                            </form>
                            <?php if (strtotime($sess['session_date']) <= time()): ?>
                            <button type="button" class="btn btn-action btn-complete" data-bs-toggle="modal" data-bs-target="#notesModal"
                                    data-sid="<?php echo (int)$sess['session_id']; ?>" data-action="complete" data-notes=""
                                    data-title="<?php echo h('Complete the session with ' . $sess['mentee_name'] . ' (' . $sess['subject_code'] . ', ' . date('d M Y', strtotime($sess['session_date'])) . ')'); ?>">
                                <i class="bi bi-check2-all me-1"></i>Complete
                            </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <i class="bi bi-calendar"></i>
                <p class="mb-0">No upcoming approved sessions.</p>
            </div>
            <?php endif; ?>

            <div class="d-flex justify-content-between align-items-baseline flex-wrap gap-2 mt-4 mb-3" id="completed-sessions" style="scroll-margin-top:76px;">
                <h6 class="fw-bold mb-0" style="font-size:0.82rem; color:#64748B; text-transform:uppercase; letter-spacing:0.5px;">Recently Completed</h6>
                <?php if ((int)$my_rating['ratings'] > 0): ?>
                    <span class="small text-muted">Your average rating: <?php echo rating_stars_html(round($my_rating['avg_rating'])); ?>
                        <strong><?php echo number_format($my_rating['avg_rating'], 1); ?></strong> from <?php echo (int)$my_rating['ratings']; ?> rating<?php echo $my_rating['ratings'] == 1 ? '' : 's'; ?></span>
                <?php endif; ?>
            </div>
            <?php if ($completed_sessions): ?>
            <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" style="font-size:0.88rem;">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Student</th>
                        <th>Subject</th>
                        <th>Date</th>
                        <th>Your notes</th>
                        <th class="pe-3">Student's feedback</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($completed_sessions as $done): ?>
                    <tr>
                        <td class="ps-3">
                            <strong style="color:#1A3A5C;"><?php echo h($done['mentee_name']); ?></strong><br>
                            <span class="text-muted" style="font-size:0.75rem;"><?php echo h($done['mentee_student_id']); ?></span>
                        </td>
                        <td><strong><?php echo h($done['subject_code']); ?></strong><br><span class="text-muted" style="font-size:0.75rem;"><?php echo h($done['subject_name']); ?></span></td>
                        <td class="text-nowrap"><?php echo date('d M Y', strtotime($done['session_date'])); ?></td>
                        <td style="max-width:260px; font-size:0.8rem;">
                            <?php if ($done['mentor_notes']): ?>
                                <span class="d-block text-break" style="color:#475569; white-space:pre-line;"><?php echo h($done['mentor_notes']); ?></span>
                            <?php else: ?>
                                <span class="text-muted">No notes yet.</span>
                            <?php endif; ?>
                            <button type="button" class="btn btn-link btn-sm p-0" style="font-size:0.78rem;" data-bs-toggle="modal" data-bs-target="#notesModal"
                                    data-sid="<?php echo (int)$done['session_id']; ?>" data-action="notes" data-notes="<?php echo h($done['mentor_notes'] ?? ''); ?>"
                                    data-title="<?php echo h('Notes for ' . $done['mentee_name'] . ' (' . $done['subject_code'] . ', ' . date('d M Y', strtotime($done['session_date'])) . ')'); ?>">
                                <?php echo $done['mentor_notes'] ? 'Edit notes' : 'Add notes'; ?>
                            </button>
                        </td>
                        <td class="pe-3" style="max-width:260px; font-size:0.8rem;">
                            <?php if ($done['rating'] !== null): ?>
                                <?php echo rating_stars_html($done['rating']); ?>
                                <?php if ($done['feedback']): ?><span class="d-block text-break mt-1" style="color:#475569;">"<?php echo h($done['feedback']); ?>"</span><?php endif; ?>
                            <?php else: ?>
                                <span class="text-muted">Not rated yet</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <i class="bi bi-check2-all"></i>
                <p class="mb-0">No sessions completed in the last <?php echo COMPLETED_DAYS; ?> days.</p>
            </div>
            <?php endif; ?>
        </div>

<?php
// Modals and page scripts: page_end.php prints them after Bootstrap.
ob_start();
?>
<!-- Reschedule Modal -->
<div class="modal fade" id="rescheduleModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:12px; border:none;">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" style="color:#1A3A5C;"><i class="bi bi-calendar-range me-2"></i>Reschedule Session</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="sid" id="reschedule_sid">
                <input type="hidden" name="session_action" value="reschedule">
                <div class="modal-body">
                    <p class="small text-muted">New time for <strong id="reschedule_student"></strong>. The session will be approved at this time.</p>
                    <label class="form-label fw-semibold" for="reschedule_date">New Date & Time</label>
                    <input type="datetime-local" name="new_date" id="reschedule_date" class="form-control" required min="<?php echo date('Y-m-d\TH:i'); ?>">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save New Time</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Session notes: when completing a session, or later -->
<div class="modal fade" id="notesModal" tabindex="-1" aria-labelledby="notesModalTitle">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:12px; border:none;">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="notesModalTitle" style="color:#1A3A5C;"><i class="bi bi-journal-text me-2"></i><span id="notes_heading">Session notes</span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="sid" id="notes_sid">
                <input type="hidden" name="session_action" id="notes_action">
                <div class="modal-body">
                    <p class="small text-muted" id="notes_title"></p>
                    <label class="form-label fw-semibold" for="notes_text">Notes for the student <span class="text-muted fw-normal">(optional)</span></label>
                    <textarea name="mentor_notes" id="notes_text" class="form-control" rows="5" maxlength="<?php echo MENTOR_NOTES_MAX; ?>"
                              placeholder="e.g. We went through normalisation up to 3NF. Practise questions 4 to 7 from the tutorial sheet before the final."></textarea>
                    <small class="text-muted d-block mt-1">The student reads these on their Mentorship page. Up to <?php echo MENTOR_NOTES_MAX; ?> characters.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="notes_submit">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- CQI Action Modal -->
<div class="modal fade" id="cqiModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:12px; border:none;">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" style="color:#1A3A5C;"><i class="bi bi-arrow-repeat me-2"></i>CQI Action</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="clo_id" id="cqi_clo">
                <input type="hidden" name="semester_id" id="cqi_semester">
                <div class="modal-body">
                    <p class="small text-muted" id="cqi_title"></p>
                    <label class="form-label fw-semibold" for="cqi_cause">Root cause</label>
                    <textarea name="root_cause" id="cqi_cause" class="form-control mb-3" rows="3" required maxlength="<?php echo CQI_TEXT_MAX; ?>"
                              placeholder="e.g. Midterm questions on normalisation were answered poorly; topic was covered in one lecture."></textarea>
                    <label class="form-label fw-semibold" for="cqi_plan">Remedial plan</label>
                    <textarea name="remedial_plan" id="cqi_plan" class="form-control" rows="3" required maxlength="<?php echo CQI_TEXT_MAX; ?>"
                              placeholder="e.g. Extra tutorial in week 9 and a practice quiz before the final exam."></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="log_cqi" class="btn btn-primary">Save Action</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require '../includes/onboarding.php'; ?>
<script>
document.getElementById('rescheduleModal').addEventListener('show.bs.modal', function (e) {
    document.getElementById('reschedule_sid').value = e.relatedTarget.dataset.sid;
    document.getElementById('reschedule_student').textContent = e.relatedTarget.dataset.student;
});
document.getElementById('notesModal').addEventListener('show.bs.modal', function (e) {
    const d = e.relatedTarget.dataset;
    const completing = d.action === 'complete';
    document.getElementById('notes_sid').value          = d.sid;
    document.getElementById('notes_action').value       = d.action;
    document.getElementById('notes_text').value         = d.notes;
    document.getElementById('notes_title').textContent  = d.title;
    document.getElementById('notes_heading').textContent = completing ? 'Complete session' : 'Session notes';
    document.getElementById('notes_submit').textContent  = completing ? 'Mark as completed' : 'Save notes';
});
document.getElementById('cqiModal').addEventListener('show.bs.modal', function (e) {
    const d = e.relatedTarget.dataset;
    document.getElementById('cqi_clo').value         = d.clo;
    document.getElementById('cqi_semester').value    = d.semester;
    document.getElementById('cqi_title').textContent = d.title;
    document.getElementById('cqi_cause').value       = d.cause;
    document.getElementById('cqi_plan').value        = d.plan;
});
</script>
<?php $page_scripts = ob_get_clean(); require '../includes/page_end.php'; ?>

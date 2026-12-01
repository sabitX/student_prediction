<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/semester.php';
require '../includes/grading.php';
require '../includes/early_warning.php';
require '../includes/obe.php';

$user_id =$_SESSION['user_id'];

$full_name  = $_SESSION['full_name'];
$first_name = explode(' ', trim($full_name))[0];
$initials   = strtoupper(substr($first_name, 0, 1) . substr(explode(' ', trim($full_name))[1] ?? '', 0, 1));

// ── SECURE QUERY: Fetch Student ID & Name ──────────────────────────────
$stmt_student = mysqli_prepare($conn, "SELECT s.id, u.full_name FROM students s JOIN users u ON s.user_id = u.id WHERE s.user_id = ?");
mysqli_stmt_bind_param($stmt_student, "i", $user_id);
mysqli_stmt_execute($stmt_student);
$student = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_student));
if (!$student) {
    require '../includes/no_student_profile.php';
    exit();
}
$student_db_id =$student['id'];
$student_name  =$student['full_name'];
mysqli_stmt_close($stmt_student);

// Only the student's own active (non-archived) subjects this semester.
// The current semester of this student's level (each level has its own intake).
$my_semester     = student_active_semester($conn, $student_db_id);
$semester_id     = $my_semester ? $my_semester['id'] : 0;
$active_semester = h($my_semester ? $my_semester['semester_name'] : 'No current intake');
$stmt_subs = mysqli_prepare($conn, "SELECT sub.id, sub.subject_code, sub.subject_name
                                    FROM student_enrollments e JOIN subjects sub ON sub.id = e.subject_id
                                    WHERE e.student_id = ? AND e.semester_id = ? AND sub.is_archived = 0
                                    ORDER BY sub.subject_name");
mysqli_stmt_bind_param($stmt_subs, "ii", $student_db_id, $semester_id);
mysqli_stmt_execute($stmt_subs);
$subjects = mysqli_stmt_get_result($stmt_subs);
mysqli_stmt_close($stmt_subs);

// ── CGPA goal planner: graded credits and grade points so far (the
// transcript's rules, includes/progress.php), and the credits of subjects
// not graded yet this semester as the default "still to come".
// The same totals for this semester alone give the What-If's "your GPA
// and CGPA with this grade".
require '../includes/progress.php';
$plan_credits = $plan_points = $plan_next_ungraded = $plan_sem_credits = $plan_sem_points = 0.0;
foreach (student_semester_history($conn, $student_db_id) as $h) {
    $this_semester = (int)$h['semester_id'] === (int)$semester_id;
    foreach ($h['subjects'] as $s) {
        if ($s['total'] !== null) {
            $gp = grade_from_score($s['total'])[1] * $s['credits'];
            $plan_credits += $s['credits'];
            $plan_points  += $gp;
            if ($this_semester) {
                $plan_sem_credits += $s['credits'];
                $plan_sem_points  += $gp;
            }
        } elseif ($this_semester) {
            $plan_next_ungraded += $s['credits'];
        }
    }
}
$plan_next_credits = $plan_next_ungraded > 0 ? $plan_next_ungraded : 12;

// ── SECURE AJAX: Fetch existing marks for selected subject ─────────────
// The final exam is the value being "what-if"-ed, unless it is already
// marked: then the subject is finished and shown as its official result.
if (isset($_GET['get_marks']) && isset($_GET['subject_id'])) {
    $subject_id = (int)$_GET['subject_id'];

    $stmt_ajax = mysqli_prepare($conn, "SELECT p.assignment, p.midterm, p.attendance, p.final_exam FROM performance p JOIN student_enrollments e ON e.id = p.enrollment_id
                                         WHERE e.student_id = ? AND e.subject_id = ? AND e.semester_id = ?");
    mysqli_stmt_bind_param($stmt_ajax, "iii", $student_db_id, $subject_id, $semester_id);
    mysqli_stmt_execute($stmt_ajax);
    $marks = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_ajax));
    mysqli_stmt_close($stmt_ajax);

    // Once the final exam is marked the subject is finished: the page shows
    // the official result instead of letting a "what if" contradict it.
    $stmt_off = mysqli_prepare($conn, "SELECT pr.total_score, pr.result_status, sub.credit_hours FROM subjects sub
                                       LEFT JOIN predictions pr ON pr.subject_id = sub.id AND pr.student_id = ? AND pr.semester_id = ?
                                       WHERE sub.id = ?");
    mysqli_stmt_bind_param($stmt_off, "iii", $student_db_id, $semester_id, $subject_id);
    mysqli_stmt_execute($stmt_off);
    $official = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_off));
    mysqli_stmt_close($stmt_off);
    $credits  = $official ? (float)$official['credit_hours'] : null;
    if (!$official || $official['total_score'] === null) {
        $official = null;
    }

    // The subject's learning outcomes, so the page can show how a
    // hypothetical final exam score moves each one (includes/obe.php).
    $clos = [];
    foreach (obe_subject_outcomes($conn, [$subject_id])[$subject_id] ?? [] as $clo) {
        $clos[] = [
            'code'       => $clo['clo_code'],
            'label'      => obe_clo_label($clo),
            'plo'        => $clo['plo_code'] . ' ' . $clo['plo_title'],
            'components' => $clo['components'],
            'threshold'  => $clo['threshold'],
        ];
    }

    header('Content-Type: application/json');
    // This subject's weights this semester, so the calculator matches the official total.
    echo json_encode(($marks ?: ['assignment' => '', 'midterm' => '', 'attendance' => '', 'final_exam' => ''])
                     + ['clos' => $clos, 'weights' => assessment_weights($conn, $subject_id, $semester_id),
                        'official_total'  => $official ? number_format((float)$official['total_score'], 1) : null,
                        'official_score'  => $official ? (float)$official['total_score'] : null,
                        'official_status' => $official['result_status'] ?? null,
                        'credits'         => $credits]);
    exit();
}
?>
<?php
// Shared head, topbar and sidebar (includes/page_start.php); only this
// page's own CSS is here.
$page_title      = 'What-If Calculator';
$page_own_alerts = true;   // this page places its own messages
$page_styles     = <<<'CSS'
        .container { position: relative; z-index: 100; }

        /* ── Dashboard Cards & Tables ───────────────────────────────────── */
        .dashboard-card {
            background: #fff;
            border-radius: 12px;
            padding: 24px;
            box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border);
            /* Removed height: 100% to fix the stretching bug */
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

        .table-custom-header th {
            background: #1A3A5C !important;
            color: #ffffff !important;
            font-weight: 600;
            font-size: 0.82rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-bottom: none;
            padding: 12px;
            vertical-align: middle;
        }

        /* ── Forms & Calculator ─────────────────────────────────────────── */
        .form-label { font-size: 0.88rem; color: #1A3A5C; }

        .form-control, .form-select {
            background: #F8FAFC;
            border: 1px solid #E2E8F0;
            font-size: 0.9rem;
        }

        .form-control:focus, .form-select:focus {
            box-shadow: 0 0 0 3px rgba(13,115,119,0.15);
            border-color: #0D7377;
            background: #fff;
        }

        .input-target {
            border: 2px solid #0D7377 !important;
            background: #fff !important;
        }

        .locked-field {
            background: #F0FDF4 !important;
            border-color: #059669 !important;
            color: #065F46 !important;
            font-weight: 600;
        }
        .locked-label { color: #047857; font-size: 0.75rem; font-weight: 600; }
        .goal-result { font-size: 0.9rem; line-height: 1.5; padding: 12px 14px; border-radius: 10px; border: 1px solid #E2E8F0; background: #F8FAFC; color: #334155; }
        .goal-result.goal-ok   { background: #EAF4F4; border-color: #CDE5E5; color: #134E4A; }
        .goal-result.goal-hard { background: #FBF0DC; border-color: #F0DDB4; color: #6B4206; }
        [data-bs-theme="dark"] .goal-result { background: #16202E; border-color: #334155; color: #CBD5E1; }
        [data-bs-theme="dark"] .goal-result.goal-ok   { background: #0E2A2C; border-color: #1E5457; color: #A5E4E6; }
        [data-bs-theme="dark"] .goal-result.goal-hard { background: #2A2110; border-color: #5C4515; color: #F3D08A; }
        /* Shared rules this page does not use (keeps its original look). */
        .dashboard-card { margin-bottom: 0; }
        .form-label { font-weight: 400; }
        .table > tbody > tr > td { vertical-align: inherit; font-size: inherit; color: var(--bs-table-color-state, var(--bs-table-color-type, var(--bs-table-color))); padding: .5rem .5rem; border-color: inherit; }
CSS;
require '../includes/page_start.php';
?>
    <div class="container mb-5" style="max-width:100%; margin-left:0;">
<div class="row g-4">

    <!-- Left: Calculator Form -->
    <div class="col-md-7">
    <div class="dashboard-card">
        <div class="card-header-title">
            <i class="bi bi-calculator text-primary"></i>What-If Score Calculator
        </div>
        <p class="text-muted mb-4" style="font-size:0.88rem;">
            Select a subject and the system will pre-fill your existing marks.
            Enter a hypothetical Final Exam score to see your projected result.
            <strong style="color:#1A3A5C;">Nothing is saved.</strong>
        </p>

        <div class="mb-4">
            <label class="form-label fw-semibold" for="subject_select">Subject</label>
            <select id="subject_select" class="form-select" onchange="loadExistingMarks(this.value)">
                <option value="">-- Select Subject --</option>
                <?php while ($sub = mysqli_fetch_assoc($subjects)): ?>
                    <option value="<?php echo $sub['id']; ?>">
                        <?php echo h($sub['subject_code']) . ' — ' . h($sub['subject_name']); ?>
                    </option>
                <?php endwhile; ?>
            </select>
            <small class="text-muted mt-1 d-block" style="font-size: 0.78rem;">
                <i class="bi bi-lightning-fill text-warning"></i>
                Selecting a subject auto-fills your existing marks from the database.
            </small>
        </div>

        <div class="row g-4 mb-4">
            <div class="col-6">
                <label class="form-label fw-semibold" for="c_assignment">
                    Assignment <span class="weight-tag text-teal" data-component="assignment" style="font-size:0.75rem;"></span>
                    <span class="locked-label ms-1" id="label_assignment" style="display:none;">
                        <i class="bi bi-lock-fill"></i> Database
                    </span>
                </label>
                <input type="number" id="c_assignment" class="form-control"
                       min="0" max="100" step="0.01"
                       placeholder="0 – 100" oninput="calcWhatIf()">
            </div>
            <div class="col-6">
                <label class="form-label fw-semibold" for="c_midterm">
                    Midterm <span class="weight-tag text-teal" data-component="midterm" style="font-size:0.75rem;"></span>
                    <span class="locked-label ms-1" id="label_midterm" style="display:none;">
                        <i class="bi bi-lock-fill"></i> Database
                    </span>
                </label>
                <input type="number" id="c_midterm" class="form-control"
                       min="0" max="100" step="0.01"
                       placeholder="0 – 100" oninput="calcWhatIf()">
            </div>
            <div class="col-6">
                <label class="form-label fw-semibold" for="c_final" style="color:#0D7377;">
                    Final Exam <span class="weight-tag text-teal" data-component="final_exam" style="font-size:0.75rem;"></span>
                    <span class="locked-label ms-1" id="label_final" style="display:none;">
                        <i class="bi bi-lock-fill"></i> Database
                    </span>
                </label>
                <input type="number" id="c_final" class="form-control input-target"
                       min="0" max="100" step="0.01"
                       placeholder="Hypothetical score" oninput="calcWhatIf()">
                <small style="color:#0D7377; font-size:0.75rem; font-weight:600; display:block;" class="mt-1" id="final-hint">
                    <i class="bi bi-pencil-fill me-1"></i>Type target score here
                </small>
            </div>
            <div class="col-6">
                <label class="form-label fw-semibold" for="c_attendance">
                    Attendance <span class="weight-tag text-teal" data-component="attendance" style="font-size:0.75rem;"></span>
                    <span class="locked-label ms-1" id="label_attendance" style="display:none;">
                        <i class="bi bi-lock-fill"></i> Database
                    </span>
                </label>
                <input type="number" id="c_attendance" class="form-control"
                       min="0" max="100" step="0.01"
                       placeholder="0 – 100" oninput="calcWhatIf()">
            </div>
        </div>

        <div id="finished-note" class="alert py-2 mb-4" role="status" style="display:none; font-size:0.88rem; background:#EAF4F4; border:1px solid #CDE5E5; color:#134E4A; border-radius:8px;">
            <i class="bi bi-patch-check-fill me-1"></i><span id="finished-text"></span>
        </div>

        <div id="be-warning" class="alert py-2 mb-4" style="display:none; font-size:0.88rem; background:#F9E5E5; border:1px solid #EECACA; color:#9B2C2C; border-radius:8px;">
            <i class="bi bi-exclamation-octagon-fill me-1"></i>
            Attendance is below <?php echo ATTENDANCE_BAR; ?>%. You may be <strong>barred from the final exam (BE)</strong>,
            whatever your other marks — speak to your lecturer now.
        </div>

        <div class="card border-0 p-3 mb-4" id="need-final-card" style="background:#F8FAFC; border-radius:10px;">
            <h6 class="fw-bold mb-1" style="color:#1A3A5C;">
                <i class="bi bi-bullseye me-1 text-primary"></i>
                What do I need in the final exam?
            </h6>
            <p class="text-muted mb-2" style="font-size:0.83rem;" id="targets-help">
                Fill in Assignment, Midterm and Attendance to see the final exam mark each grade needs.
            </p>
            <div id="targets-box" style="display:none;">
                <div class="table-responsive">
                    <table class="table table-sm mb-0 grade-targets table-scroll">
                        <thead><tr><th>Grade</th><th>Total</th><th class="text-end">Final exam needed</th></tr></thead>
                        <tbody id="targets-body"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="p-3 rounded" style="background:#F1F5F9;">
            <small class="text-muted d-block" style="line-height: 1.6;">
                <strong style="color:#1A3A5C;">Scoring Formula:</strong><br>
                <span id="formula-text"></span><br>
                <span style="color:#146C43;">≥80 Excellent</span> &nbsp;|&nbsp;
                <span style="color:#2563EB;">≥60 Pass</span> &nbsp;|&nbsp;
                <span style="color:#A84D08;">≥50 At Risk</span> &nbsp;|&nbsp;
                <span style="color:#B91C1C;">&lt;50 Fail</span>
            </small>
        </div>
    </div>

    <!-- CGPA goal planner: what GPA the next results need for a target CGPA -->
    <div class="dashboard-card mt-4" id="goal-planner">
        <div class="card-header-title">
            <i class="bi bi-flag text-primary"></i>CGPA Goal Planner
        </div>
        <p class="text-muted mb-3" style="font-size:0.88rem;">
            <?php if ($plan_credits > 0): ?>
                Your CGPA now is <strong style="color:#1A3A5C;"><?php echo number_format($plan_points / $plan_credits, 2); ?></strong>
                over <?php echo rtrim(rtrim(number_format($plan_credits, 1), '0'), '.'); ?> graded credit hours.
            <?php else: ?>
                You have no graded subjects yet, so your first results set your CGPA.
            <?php endif; ?>
            See what GPA your next results need to reach a target.
        </p>
        <div class="row g-3">
            <div class="col-6">
                <label class="form-label fw-semibold" for="goal_cgpa">Target CGPA</label>
                <input type="number" id="goal_cgpa" class="form-control" min="0" max="4" step="0.01"
                       value="<?php echo $plan_credits > 0 ? number_format(min(4, $plan_points / $plan_credits), 2, '.', '') : '3.00'; ?>" oninput="planGoal()">
            </div>
            <div class="col-6">
                <label class="form-label fw-semibold" for="goal_credits">Credit hours still to come</label>
                <input type="number" id="goal_credits" class="form-control" min="1" max="200" step="0.5"
                       value="<?php echo rtrim(rtrim(number_format($plan_next_credits, 1, '.', ''), '0'), '.'); ?>" oninput="planGoal()">
            </div>
        </div>
        <small class="text-muted d-block mt-1" style="font-size:0.75rem;">
            <?php echo $plan_next_ungraded > 0 ? 'Filled in with the credit hours of your subjects not graded yet this semester.' : 'A typical semester is about 12 credit hours.'; ?>
        </small>
        <div class="goal-result mt-3" id="goal-result" role="status"></div>
    </div>
    </div>

    <!-- Right: Live Result Card -->
    <div class="col-md-5">
        <div class="dashboard-card d-flex flex-column mb-4">
            <div class="card-header-title justify-content-center mb-4">
                <i class="bi bi-graph-up text-primary"></i>Projected Result
            </div>

            <div id="result-empty" class="text-center py-5 text-muted my-auto">
                <i class="bi bi-calculator" style="font-size:3.5rem; opacity:0.2;"></i>
                <p class="mt-3 mb-0">Enter marks on the left to see<br>your projected result here.</p>
            </div>

            <div id="result-box" style="display:none;">
                <div class="text-center mb-4">
                    <p class="text-muted mb-1 fw-semibold" style="font-size:0.85rem;">Projected Total Score</p>
                    <p id="result-score" class="fw-bold display-3 mb-0" style="color:#1A3A5C;">0%</p>
                </div>

                <div class="progress mb-4" style="height:14px; border-radius:10px; background:#F1F5F9;">
                    <div id="result-bar" class="progress-bar fw-bold"
                         style="width:0%; font-size:0.75rem; transition: width 0.5s ease, background 0.4s ease; border-radius:10px;">
                    </div>
                </div>

                <div class="text-center mb-3">
                    <span id="result-badge" class="badge px-4 py-2"
                          style="border-radius:30px; font-size:1.1rem; font-weight:600;">—</span>
                </div>
                <div id="grade-effect" class="goal-result mb-3" role="status" style="display:none;"></div>

                <div id="result-advice-box" class="alert py-2 text-center mb-4"
                     style="font-size:0.88rem; border-radius:8px;">
                    <span id="result-advice"></span>
                </div>

                <div class="card border-0 p-3 mt-auto" style="background:#F8FAFC; border-radius:10px;">
                    <small class="fw-bold mb-2 d-block" style="color:#1A3A5C;">Score Breakdown</small>
                    <div class="row text-center g-2" style="font-size:0.82rem;">
                        <div class="col-3 border-end">
                            <div class="text-muted mb-1">Assign.</div>
                            <div class="fw-bold" style="color:#1A3A5C;" id="b_assignment">—</div>
                        </div>
                        <div class="col-3 border-end">
                            <div class="text-muted mb-1">Midterm</div>
                            <div class="fw-bold" style="color:#1A3A5C;" id="b_midterm">—</div>
                        </div>
                        <div class="col-3 border-end">
                            <div class="text-muted mb-1">Final</div>
                            <div class="fw-bold" style="color:#1A3A5C;" id="b_final">—</div>
                        </div>
                        <div class="col-3">
                            <div class="text-muted mb-1">Attend.</div>
                            <div class="fw-bold" style="color:#1A3A5C;" id="b_attendance">—</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Learning outcome impact -->
        <div class="dashboard-card mb-4" id="clo-card" style="display:none;">
            <div class="card-header-title mb-2">
                <i class="bi bi-diagram-3 text-primary"></i>Learning Outcome Impact
            </div>
            <p class="text-muted mb-3" style="font-size:0.8rem;">
                How these marks score on each course learning outcome (CLO). A CLO is attained at its target score.
            </p>
            <div id="clo-list"></div>
        </div>

        <!-- Official Results -->
        <div class="dashboard-card p-0 overflow-hidden">
            <div class="p-4 border-bottom">
                <div class="card-header-title mb-1">
                    <i class="bi bi-clipboard-check text-primary"></i>My Official Results
                </div>
                <p class="text-muted mb-0" style="font-size:0.82rem;">
                    Entered by your lecturer. Read-only.
                </p>
            </div>

            <?php
            // ── SECURE QUERY: Fetch Official Results ───────────────────────
            $stmt_off = mysqli_prepare($conn,
                "SELECT p.*, sub.subject_name, sub.subject_code, pr.total_score, pr.result_status
                 FROM performance p
                 JOIN student_enrollments e ON e.id = p.enrollment_id
                 JOIN subjects sub ON e.subject_id = sub.id
                 LEFT JOIN predictions pr ON pr.student_id = e.student_id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
                 WHERE e.student_id = ? AND e.semester_id = ?");
            mysqli_stmt_bind_param($stmt_off, "ii", $student_db_id, $semester_id);
            mysqli_stmt_execute($stmt_off);
            $official = mysqli_stmt_get_result($stmt_off);

            if (mysqli_num_rows($official) > 0): ?>
            <div class="table-responsive">
            <table class="table mb-0 align-middle" style="font-size:0.85rem;">
                <thead class="table-custom-header">
                    <tr>
                        <th class="ps-4">Subject</th>
                        <th class="text-center">Total</th>
                        <th class="text-center pe-4">Result</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($row = mysqli_fetch_assoc($official)):
                        $status =$row['result_status'] ?? 'Pending';
                        $badge = status_badge_class($status);
                    ?>
                    <tr>
                        <td class="ps-4 py-3 border-bottom-0">
                            <strong style="color:#1A3A5C;"><?php echo h($row['subject_code']); ?></strong>
                        </td>
                        <td class="text-center fw-bold border-bottom-0" style="color:#1A3A5C;">
                            <?php echo $row['total_score'] !== null ? number_format($row['total_score'],1).'%' : '—'; ?>
                        </td>
                        <td class="text-center pe-4 border-bottom-0">
                            <span class="<?php echo $badge; ?>">
                                <?php echo h($status); ?>
                            </span>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php else: ?>
                <div class="p-4 text-center text-muted" style="font-size:0.85rem;">
                    No official marks recorded yet.
                </div>
            <?php endif;
            mysqli_stmt_close($stmt_off);
            ?>
        </div>
    </div>

</div>
</div>

    </div>
<?php
// Modals and page scripts: page_end.php prints them after Bootstrap.
ob_start();
?>
<!-- Warning Modal -->
<div class="modal fade" id="alertModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0" style="border-radius:12px; overflow:hidden;">
            <div class="modal-header border-0" id="modal-header">
                <h5 class="modal-title fw-bold">⚠️ Warning</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center p-4">
                <div id="modal-icon" style="font-size:3.5rem; line-height:1;" class="mb-3"></div>
                <p id="modal-message" class="fs-6 fw-semibold text-dark mb-0"></p>
            </div>
            <div class="modal-footer border-0 justify-content-center pb-4">
                <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal" style="border-radius:8px;">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
function loadExistingMarks(subjectId) {
    const aField = document.getElementById('c_assignment');
    const mField = document.getElementById('c_midterm');
    const tField = document.getElementById('c_attendance');
    const fField = document.getElementById('c_final');

    [aField, mField, tField, fField].forEach(f => {
        f.value = '';
        f.classList.remove('locked-field');
        f.readOnly = false;
    });
    ['label_assignment','label_midterm','label_attendance','label_final'].forEach(id => {
        document.getElementById(id).style.display = 'none';
    });
    document.getElementById('finished-note').style.display = 'none';
    document.getElementById('final-hint').style.display = 'block';
    document.getElementById('need-final-card').style.display = '';
    subjectClos = [];
    subjectInfo = null;
    setWeights(DEFAULT_WEIGHTS);
    calcWhatIf();

    if (!subjectId) return;

    fetch(`predict.php?get_marks=1&subject_id=${subjectId}`)
        .then(r => r.json())
        .then(data => {
            subjectClos = data.clos || [];
            subjectInfo = { credits: data.credits, officialScore: data.official_score };
            setWeights(data.weights || DEFAULT_WEIGHTS);
            if (data.assignment !== '' && data.assignment !== null) {
                aField.value = data.assignment;
                aField.classList.add('locked-field');
                aField.readOnly = true;
                document.getElementById('label_assignment').style.display = 'inline';
            }
            if (data.midterm !== '' && data.midterm !== null) {
                mField.value = data.midterm;
                mField.classList.add('locked-field');
                mField.readOnly = true;
                document.getElementById('label_midterm').style.display = 'inline';
            }
            if (data.attendance !== '' && data.attendance !== null) {
                tField.value = data.attendance;
                tField.classList.add('locked-field');
                tField.readOnly = true;
                document.getElementById('label_attendance').style.display = 'inline';
            }
            // Final exam already marked: the subject is finished. Show its
            // official result; there is nothing left to "what if".
            if (data.final_exam !== '' && data.final_exam !== null && data.final_exam !== undefined) {
                fField.value = data.final_exam;
                fField.classList.add('locked-field');
                fField.readOnly = true;
                document.getElementById('label_final').style.display = 'inline';
                document.getElementById('final-hint').style.display = 'none';
                document.getElementById('need-final-card').style.display = 'none';
                document.getElementById('finished-text').textContent = data.official_total !== null
                    ? `This subject is finished: your official total is ${data.official_total}% (${data.official_status}). The calculator shows how it was worked out; nothing here can change it.`
                    : 'Your final exam is already marked, so this subject is finished.';
                document.getElementById('finished-note').style.display = 'block';
            }
            calcWhatIf();
        });
}

// The selected subject's CLOs (from includes/obe.php via get_marks).
let subjectClos = [];
// Weights of the selected subject this semester (defaults until one is chosen).
const DEFAULT_WEIGHTS = <?php echo json_encode(MARK_WEIGHTS); ?>;
let weights = DEFAULT_WEIGHTS;
const pct = w => (Math.round(w * 10000) / 100) + '%';
function setWeights(w) {
    weights = w;
    document.querySelectorAll('.weight-tag').forEach(el => el.textContent = '(×' + pct(w[el.dataset.component]) + ')');
    document.getElementById('formula-text').textContent =
        `Assignment×${pct(w.assignment)} + Midterm×${pct(w.midterm)} + Final Exam×${pct(w.final_exam)} + Attendance×${pct(w.attendance)}`;
}
document.addEventListener('DOMContentLoaded', () => setWeights(weights));
const ATTENDANCE_BAR = <?php echo (int)ATTENDANCE_BAR; ?>;

// Each CLO's score is the weighted average of the components mapped to it;
// a CLO is shown as "not assessed" until all of them have a value.
function renderClos(values) {
    const card = document.getElementById('clo-card');
    const list = document.getElementById('clo-list');
    list.replaceChildren();
    card.style.display = subjectClos.length ? 'block' : 'none';
    const dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    subjectClos.forEach(clo => {
        let sum = 0, weight = 0, complete = clo.components.length > 0;
        clo.components.forEach(c => {
            if (values[c] === '') { complete = false; return; }
            sum += parseFloat(values[c]) * weights[c];
            weight += weights[c];
        });
        const score = complete ? sum / weight : null;
        const attained = score !== null && score >= clo.threshold;

        const row = document.createElement('div');
        row.className = 'mb-3';
        row.title = clo.label;
        const head = document.createElement('div');
        head.className = 'd-flex justify-content-between';
        head.style.fontSize = '0.82rem';
        const name = document.createElement('span');
        name.innerHTML = '<strong></strong> <span class="text-muted"></span>';
        name.children[0].textContent = clo.code;
        name.children[1].textContent = '· ' + clo.plo;
        const state = document.createElement('span');
        state.className = 'badge-status clo-pill badge-status-' + (score === null ? 'pending' : attained ? 'excellent' : 'risk');
        state.textContent = score === null ? 'Not assessed' : `${score.toFixed(1)}% ${attained ? '✓' : '✗'}`;
        head.append(name, state);

        const bar = document.createElement('div');
        bar.className = 'progress mt-1';
        bar.style.cssText = 'height:6px; position:relative;';
        const fill = document.createElement('div');
        fill.className = 'progress-bar';
        fill.style.width = (score === null ? 0 : Math.min(score, 100)) + '%';
        fill.style.background = attained ? (dark ? '#4FA67E' : '#2F7D5B') : (dark ? '#D2A24E' : '#B8862E');
        const mark = document.createElement('div');
        mark.style.cssText = `position:absolute; top:0; bottom:0; width:2px; left:${clo.threshold}%; background:${dark ? '#E2E8F0' : '#1A3A5C'};`;
        bar.append(fill, mark);
        row.append(head, bar);
        list.append(row);
    });
}

// ── CGPA goal planner ──────────────────────────────────────────────────
// Needed GPA = (target × (credits so far + credits to come) − points so far)
//              ÷ credits to come, on the transcript's 4.00 scale.
const PLAN_CREDITS = <?php echo json_encode($plan_credits); ?>;
const PLAN_POINTS  = <?php echo json_encode($plan_points); ?>;
// The transcript's grades, best first: [lowest total, letter, grade point]
// (GRADE_SCALE in includes/progress.php).
const GRADE_SCALE = <?php echo json_encode(GRADE_SCALE); ?>;
const TARGET_GRADES_MIN = <?php echo (int)TARGET_GRADES_MIN; ?>;
const PASS_MARK = <?php echo (int)PASS_MARK; ?>;
const SEM_CREDITS = <?php echo json_encode($plan_sem_credits); ?>;
const SEM_POINTS  = <?php echo json_encode($plan_sem_points); ?>;
function gradeFor(total) {
    const t = Math.round(total * 100) / 100;   // the database rounds totals to 2 decimals
    return GRADE_SCALE.find(g => t >= g[0]) || GRADE_SCALE[GRADE_SCALE.length - 1];
}
// Lowest grade (and score) that earns at least a given grade point.
const GRADE_STEPS = GRADE_SCALE.filter(g => g[2] > 0).map(g => [g[1], g[2], g[0]]).reverse();
// The selected subject's credit hours and official result (from get_marks).
let subjectInfo = null;
function planGoal() {
    const out = document.getElementById('goal-result');
    const target = parseFloat(document.getElementById('goal_cgpa').value);
    const credits = parseFloat(document.getElementById('goal_credits').value);
    out.className = 'goal-result mt-3';
    if (isNaN(target) || target < 0 || target > 4 || isNaN(credits) || credits <= 0) {
        out.textContent = 'Enter a target CGPA from 0.00 to 4.00 and the credit hours still to come.';
        return;
    }
    const need = (target * (PLAN_CREDITS + credits) - PLAN_POINTS) / credits;
    if (need > 4) {
        const best = (PLAN_POINTS + 4 * credits) / (PLAN_CREDITS + credits);
        out.classList.add('goal-hard');
        out.textContent = `A CGPA of ${target.toFixed(2)} isn't reachable over the next ${credits} credit hours: even a perfect 4.00 GPA would bring it to ${best.toFixed(2)}. Try a lower target or more credit hours.`;
    } else if (need <= 0) {
        out.classList.add('goal-ok');
        out.textContent = `You'll stay at a CGPA of ${target.toFixed(2)} or above whatever your next ${credits} credit hours bring.`;
    } else {
        const step = GRADE_STEPS.find(g => g[1] >= need - 0.0001) || GRADE_STEPS[GRADE_STEPS.length - 1];
        out.classList.add('goal-ok');
        out.innerHTML = '';
        const strong = document.createElement('strong');
        strong.textContent = `GPA ${need.toFixed(2)}`;
        out.append('You need a ', strong, ` over the next ${credits} credit hours: about ${step[0]} (${step[2]}% or more) in each subject.`);
    }
}
document.addEventListener('DOMContentLoaded', planGoal);

// The CLO list picks colours for the theme when drawn: redraw on a switch.
if (window.sptsOnThemeChange) sptsOnThemeChange(function () {
    const v = id => document.getElementById(id).value;
    renderClos({ assignment: v('c_assignment'), midterm: v('c_midterm'), final_exam: v('c_final'), attendance: v('c_attendance') });
});

// Final exam needed for each grade from A+ down to C, with the other
// three marks as entered (final_exam_targets() in includes/progress.php).
function renderTargets(aVal, mVal, tVal) {
    const box = document.getElementById('targets-box');
    const help = document.getElementById('targets-help');
    if (aVal === '' || mVal === '' || tVal === '') {
        box.style.display = 'none';
        help.textContent = 'Fill in Assignment, Midterm and Attendance to see the final exam mark each grade needs.';
        return;
    }
    const points = parseFloat(aVal) * weights.assignment + parseFloat(mVal) * weights.midterm + parseFloat(tVal) * weights.attendance;
    const body = document.getElementById('targets-body');
    body.replaceChildren();
    GRADE_SCALE.filter(g => g[0] >= TARGET_GRADES_MIN).forEach(([min, letter, gp]) => {
        const needed = (min - points) / weights.final_exam;
        const tr = document.createElement('tr');
        if (min === PASS_MARK) tr.className = 'is-pass-mark';
        const g = document.createElement('td');
        g.innerHTML = '<strong></strong> <span class="text-muted small"></span>';
        g.children[0].textContent = letter;
        g.children[1].textContent = gp.toFixed(2);
        if (min === PASS_MARK) {
            const pm = document.createElement('span');
            pm.className = 'target-text-pass';
            pm.textContent = 'Pass mark';
            g.append(pm);
        }
        const tot = document.createElement('td');
        tot.textContent = min + '%+';
        const need = document.createElement('td');
        need.className = 'text-end';
        if (needed <= 0) {
            need.innerHTML = '<span class="target-text-ok"><i class="bi bi-check-circle-fill me-1"></i>Already reached</span>';
        } else if (needed > 100) {
            need.innerHTML = '<span class="target-text-no">Out of reach</span>';
        } else {
            const strong = document.createElement('strong');
            strong.textContent = (Math.ceil(Math.round(needed * 1e7) / 1e6) / 10).toString() + '%';
            need.append(strong);
        }
        tr.append(g, tot, need);
        body.append(tr);
    });
    help.textContent = 'With the marks above, you need at least this in the final exam:';
    box.style.display = 'block';
}

// The grade a total earns, and what it would do to this semester's GPA and
// your CGPA (graded subjects only, as on the transcript).
function renderGradeEffect(total) {
    const out = document.getElementById('grade-effect');
    if (total === null) {
        out.style.display = 'none';
        return;
    }
    const [, letter, gp] = gradeFor(total);
    out.replaceChildren();
    const strong = document.createElement('strong');
    strong.textContent = `Grade ${letter}`;
    out.append(strong, ` · ${gp.toFixed(2)} grade points`);
    if (subjectInfo && subjectInfo.credits) {
        const c = subjectInfo.credits;
        let semC = SEM_CREDITS, semP = SEM_POINTS, allC = PLAN_CREDITS, allP = PLAN_POINTS;
        if (subjectInfo.officialScore !== null) {   // already graded: replace its grade, don't add it twice
            const old = gradeFor(subjectInfo.officialScore)[2] * c;
            semC -= c; semP -= old; allC -= c; allP -= old;
        }
        semC += c; semP += gp * c; allC += c; allP += gp * c;
        const line = document.createElement('div');
        line.className = 'mt-1';
        line.style.fontSize = '0.84rem';
        line.textContent = (subjectInfo.officialScore !== null ? 'Your semester GPA is ' : 'With this grade, your semester GPA would be ')
            + `${(semP / semC).toFixed(2)} and your CGPA ${(allP / allC).toFixed(2)} (graded subjects only).`;
        out.append(line);
    }
    out.style.display = 'block';
}

// Opened from a subject page (predict.php?subject=ID): pick that subject.
document.addEventListener('DOMContentLoaded', () => {
    const wanted = new URLSearchParams(location.search).get('subject');
    const select = document.getElementById('subject_select');
    if (wanted && [...select.options].some(o => o.value === wanted)) {
        select.value = wanted;
        loadExistingMarks(wanted);
    }
});

function calcWhatIf() {
    const aVal = document.getElementById('c_assignment').value;
    const mVal = document.getElementById('c_midterm').value;
    const fVal = document.getElementById('c_final').value;
    const tVal = document.getElementById('c_attendance').value;

    renderClos({ assignment: aVal, midterm: mVal, final_exam: fVal, attendance: tVal });
    document.getElementById('be-warning').style.display =
        (tVal !== '' && parseFloat(tVal) < ATTENDANCE_BAR) ? 'block' : 'none';

    const a = parseFloat(aVal) || 0;
    const m = parseFloat(mVal) || 0;
    const f = parseFloat(fVal) || 0;
    const t = parseFloat(tVal) || 0;

    const anyFilled = aVal !== '' || mVal !== '' || fVal !== '' || tVal !== '';
    const resultBox  = document.getElementById('result-box');
    const emptyBox   = document.getElementById('result-empty');

    if (!anyFilled) {
        resultBox.style.display = 'none';
        emptyBox.style.display  = 'block';
        renderTargets(aVal, mVal, tVal);
        return;
    }

    resultBox.style.display = 'block';
    emptyBox.style.display  = 'none';

    const total = (a * weights.assignment) + (m * weights.midterm) + (f * weights.final_exam) + (t * weights.attendance);

    let status = '—', color = '#64748B', advice = '',
        adviceClass = 'alert-secondary', badgeText = 'text-white';

    if (total >= 80) {
        status = 'Excellent'; color = '#198754';
        advice = '🌟 Outstanding! You are on track for distinction.';
        adviceClass = 'alert-success border-success';
    } else if (total >= 60) {
        status = 'Pass'; color = '#2563EB';
        advice = '✅ You are on track to pass this subject.';
        adviceClass = 'alert-primary border-primary';
    } else if (total >= 50) {
        status = 'At Risk'; color = '#F59E0B';
        advice = `⚠️ You are At Risk. Focus on your Final Exam — it carries ${pct(weights.final_exam)}.`;
        adviceClass = 'alert-warning border-warning'; badgeText = 'text-dark';
    } else if (total > 0) {
        status = 'Fail'; color = '#DC2626';
        advice = '❌ Projected Fail. Speak to your lecturer for support.';
        adviceClass = 'alert-danger border-danger text-danger';
    }

    document.getElementById('result-score').textContent    = total.toFixed(2) + '%';
    document.getElementById('result-bar').style.width      = Math.min(total, 100) + '%';
    document.getElementById('result-bar').style.background = color;
    document.getElementById('result-bar').textContent      = total.toFixed(1) + '%';

    const badge = document.getElementById('result-badge');
    badge.textContent      = status;
    badge.className        = `badge fs-5 px-4 py-2 ${badgeText}`;
    badge.style.background = color;

    // A finished subject (final exam marked) shows its result, not a prediction.
    if (document.getElementById('c_final').readOnly && status !== '—') {
        advice = `Final result: ${status}. This subject is finished.`;
    }

    const advBox = document.getElementById('result-advice-box');
    advBox.className = `alert py-2 text-center mb-3 ${adviceClass}`;
    document.getElementById('result-advice').textContent = advice;

    document.getElementById('b_assignment').textContent = a > 0 ? (a*weights.assignment).toFixed(1) : '—';
    document.getElementById('b_midterm').textContent    = m > 0 ? (m*weights.midterm).toFixed(1) : '—';
    document.getElementById('b_final').textContent      = f > 0 ? (f*weights.final_exam).toFixed(1) : '—';
    document.getElementById('b_attendance').textContent = t > 0 ? (t*weights.attendance).toFixed(1) : '—';

    renderTargets(aVal, mVal, tVal);
    const allFilled = aVal !== '' && mVal !== '' && fVal !== '' && tVal !== '';
    renderGradeEffect(allFilled ? total : null);
    if (allFilled && total < 60) {
        const isAtRisk = total >= 50;
        const header   = document.getElementById('modal-header');
        const icon     = document.getElementById('modal-icon');
        const message  = document.getElementById('modal-message');

        header.className    = isAtRisk ? 'modal-header bg-warning border-0' : 'modal-header bg-danger text-white border-0';
        icon.textContent    = isAtRisk ? '⚠️' : '❌';
        message.textContent = isAtRisk
            ? `You are At Risk! Focus on your Final Exam — it carries ${pct(weights.final_exam)} of your grade.`
            : 'You are projected to Fail. Speak to your lecturer for academic support.';

        if (!window.lastStatus || window.lastStatus !== status) {
            new bootstrap.Modal(document.getElementById('alertModal')).show();
            window.lastStatus = status;
        }
    } else {
        window.lastStatus = status;
    }
}
</script>
<?php $page_scripts = ob_get_clean(); require '../includes/page_end.php'; ?>

<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';
require_once '../includes/lecturer_tools.php';
require '../includes/academic_level.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'lecturer') {
    header("Location: ../auth/login.php");
    exit();
}

$user_id    = $_SESSION['user_id'];
$full_name  = $_SESSION['full_name'];
$first_name = explode(' ', trim($full_name))[0];
$initials   = strtoupper(substr($first_name, 0, 1) . substr(explode(' ', trim($full_name))[1] ?? '', 0, 1));
require '../includes/marks.php';

// ── AUTHORIZATION: only this lecturer's classes (a subject they teach in
// a level's active semester). Ids from the URL are never trusted directly.
$my_subjects = lecturer_classes($conn, (int)$user_id);
$sub_info = pick_class($my_subjects, $_GET);
if ($sub_info === false) {
    // Asked for a class this lecturer doesn't teach — bounce them out.
    header("Location: lecturer_dashboard.php");
    exit();
}
$selected_subject_id  = $sub_info ? $sub_info['subject_id'] : 0;
$semester_id          = $sub_info ? $sub_info['semester_id'] : 0;
$active_semester      = h($sub_info ? semester_label($sub_info) : 'No current class');
$no_subjects_assigned = ($sub_info === null);
$marks_locked = $sub_info ? marks_lock($conn, $selected_subject_id, $semester_id) : null;
$students_data = [];
$student_count = 0;
$stats = ['Excellent' => 0, 'Pass' => 0, 'At Risk' => 0, 'Fail' => 0];
$exc_pct = $risk_pct = $fail_pct = 0;
$level_counts = ['Diploma' => 0, 'Degree' => 0, 'Masters' => 0, 'PhD' => 0];

if (!$no_subjects_assigned) {
    // Only students enrolled in this subject for the active semester.
    $stmt_grid = mysqli_prepare($conn,
        "SELECT s.id as std_db_id, s.student_id, c.academic_level, u.full_name,
                 p.assignment, p.midterm, p.final_exam, p.attendance,
                 pr.total_score, pr.result_status
         FROM student_enrollments e
         JOIN students s ON s.id = e.student_id
         JOIN courses c ON c.id = s.course_id
         JOIN users u ON s.user_id = u.id
         LEFT JOIN performance p ON p.enrollment_id = e.id
         LEFT JOIN predictions pr ON pr.student_id = s.id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
         WHERE e.subject_id = ? AND e.semester_id = ?
         ORDER BY u.full_name");
    mysqli_stmt_bind_param($stmt_grid, "ii", $selected_subject_id, $semester_id);
    mysqli_stmt_execute($stmt_grid);
    $all_students = mysqli_stmt_get_result($stmt_grid);
    $student_count = mysqli_num_rows($all_students);
    mysqli_stmt_close($stmt_grid);

    // Calculate Stats for the Top Cards
    while ($row = mysqli_fetch_assoc($all_students)) {
        if ($row['result_status']) {
            $stats[$row['result_status']]++;
        }
        if (isset($level_counts[$row['academic_level']])) {
            $level_counts[$row['academic_level']]++;
        }
        $students_data[] = $row;
    }

    $exc_pct = $student_count > 0 ? round(($stats['Excellent'] / $student_count) * 100, 1) : 0;
    $risk_pct = $student_count > 0 ? round(($stats['At Risk'] / $student_count) * 100, 1) : 0;
    $fail_pct = $student_count > 0 ? round(($stats['Fail'] / $student_count) * 100, 1) : 0;
}

// Input value for a stored mark: blank when not assessed, no trailing ".00".
function mark_input_value($v) {
    return $v === null ? '' : format_mark($v);
}
?>
<?php
// Shared head, topbar and sidebar (includes/page_start.php); only this
// page's own CSS is here.
$page_title      = 'Enter Marks';
$page_h1_shown = true;  // the page header shows the <h1>
$topbar_label    = 'Lecturer Dashboard';
$page_own_alerts = true;   // this page places its own messages
$page_styles     = <<<'CSS'
        body { font-family: 'Inter', system-ui, sans-serif; background: #E6E8E2; margin: 0; padding: 0; overflow-x: hidden; }

        .container {
            position: relative;
            z-index: 100; /* Ensure form sits above watermark */
        }
        
        /* Header */
        .page-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 24px; }
        
        .badge-semester { background: #0D7377; color: white; padding: 8px 16px; border-radius: 6px; font-weight: 600; font-size: 0.85rem; display: flex; align-items: center; gap: 8px; }

        /* Phones: the class picker gets its own full-width line. */
        @media (max-width: 575.98px) {
            .page-header > .d-flex { width: 100%; }
            .page-header form:has(#subjectPicker) { flex: 1 1 100%; }
        }

        /* Stat Cards */
        .stat-card { background: white; border-radius: 8px; padding: 20px; box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border); display: flex; flex-direction: column; justify-content: center; }
        .stat-card h3 { font-size: 1.8rem; font-weight: 700; margin: 0 0 4px; line-height: 1; }
        .stat-card p { font-size: 0.8rem; font-weight: 600; color: #1A3A5C; margin: 0; text-transform: uppercase; }
        .stat-card small { font-size: 0.75rem; color: #64748B; }
        
        .border-blue { border-left: 5px solid #3B82F6; }
        .border-green { border-left: 5px solid #10B981; }
        .border-yellow { border-left: 5px solid #F59E0B; }
        .border-red { border-left: 5px solid #EF4444; }


        /* Academic-level filter tabs (compact toggle group, not stat cards) */
        .level-filter-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            background: #EEF2F6;
            padding: 6px;
            border-radius: 10px;
        }
        .level-filter-btn {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            background: transparent;
            border: none;
            padding: 8px 14px;
            border-radius: 7px;
            font-size: 0.83rem;
            font-weight: 600;
            color: #64748B;
            cursor: pointer;
            transition: all 0.15s ease;
            white-space: nowrap;
        }
        .level-filter-btn i { font-size: 0.95rem; color: #0D7377; transition: color 0.15s ease; }
        .level-filter-btn:hover { background: rgba(13,115,119,0.08); color: #1A3A5C; }
        .level-filter-btn.active { background: #0D7377; color: #fff; box-shadow: 0 2px 10px rgba(13,115,119,0.25); }
        .level-filter-btn.active i { color: #fff; }
        .filter-count {
            background: rgba(100,116,139,0.14);
            color: #475569;
            font-size: 0.72rem;
            font-weight: 700;
            padding: 1px 8px;
            border-radius: 20px;
            min-width: 20px;
            text-align: center;
        }
        .level-filter-btn.active .filter-count { background: rgba(255,255,255,0.25); color: #fff; }

        /* Table Area */
        .table-container { background: white; border-radius: 12px; box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border); overflow: hidden; margin-top: 24px; padding: 20px; }
        .table-toolbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        
        .table-custom { width: 100%; border-collapse: separate; border-spacing: 0; }
        .table-custom th { background: #1A3A5C; color: white; padding: 12px 16px; font-weight: 600; font-size: 0.8rem; text-align: left; }
        .table-custom th:first-child { border-radius: 8px 0 0 8px; }
        .table-custom th:last-child { border-radius: 0 8px 8px 0; }
        
        .table-custom td { padding: 16px; border-bottom: 1px solid #F1F5F9; vertical-align: middle; font-size: 0.88rem; color: #334155; }
        .table-custom tr:last-child td { border-bottom: none; }
        
        /* Inputs & Badges */
        .mark-input { width: 70px; padding: 6px; border: 1px solid #E2E8F0; border-radius: 6px; text-align: center; font-size: 0.85rem; color: #64748B; transition: border-color 0.2s, box-shadow 0.2s; }
        .mark-input:focus { border-color: #0D7377; color: #1A3A5C; font-weight: 600; }

        .student-id { color: #0D7377; font-weight: 500; text-decoration: none; }
        .student-name { font-weight: 600; color: #1E293B; }

        /* ── Color-agnostic status pills ──────────────────────────────────
           Each status now carries a distinct icon shape (check / triangle /
           x / dash) so standing is legible even without color perception,
           and text colors were darkened for AA contrast against their pill
           background instead of relying on hue alone. */
        .status-pill { padding: 4px 12px; border-radius: 20px; font-size: 0.75rem; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; gap: 5px; text-align: center; min-width: 90px; }
        .status-pill i { font-size: 0.85rem; line-height: 1; }
        /* Same soft palette as the .badge-status-* badges in app.css. */
        .pill-exc  { background: #E3F2EA; color: #1D6B46; border: 1px solid #C4E3D1; }
        .pill-pass { background: #E5EEF8; color: #1F4F86; border: 1px solid #C9DAEE; }
        .pill-risk { background: #FBF0DC; color: #8A5508; border: 1px solid #F0DDB4; }
        .pill-fail { background: #F9E5E5; color: #9B2C2C; border: 1px solid #EECACA; }
        .pill-none { background: #EEF2F6; color: #475569; border: 1px solid #DCE3EB; }
        [data-bs-theme="dark"] .pill-exc  { background: #12301F; color: #8FD3AE; border-color: #1E4D33; }
        [data-bs-theme="dark"] .pill-pass { background: #142640; color: #9EC2EC; border-color: #213D63; }
        [data-bs-theme="dark"] .pill-risk { background: #33260D; color: #E8C27A; border-color: #4F3A13; }
        [data-bs-theme="dark"] .pill-fail { background: #361717; color: #F0A3A3; border-color: #552323; }
        [data-bs-theme="dark"] .pill-none { background: #1E293B; color: #CBD5E1; border-color: #334155; }

        .btn-save { background: #0D7377; color: white; padding: 8px 20px; border-radius: 6px; font-weight: 600; font-size: 0.85rem; border: none; transition: background 0.2s; }
        .btn-save:hover { background: #0a5e62; }

        /* ── Keyboard focus visibility (motor-disability support) ──────────
           Tab order already follows DOM order row-by-row, left-to-right
           (Assignment → Midterm → Final Exam → Attendance, then next
           student) since this is a plain <table> with no tabindex or CSS
           `order` overrides — so a strong focus ring is enough to make that
           order visible to keyboard-only users. Combining :focus with
           :focus-visible keeps the ring working even in browsers that
           don't support :focus-visible yet. */
        .mark-input:focus,
        .mark-input:focus-visible,
        .level-filter-btn:focus,
        .level-filter-btn:focus-visible,
        .btn-save:focus,
        .btn-save:focus-visible {
            outline: 3px solid #0D7377;
            outline-offset: 2px;
            box-shadow: 0 0 0 3px rgba(13, 115, 119, 0.25);
        }
CSS;
require '../includes/page_start.php';
?>

            <?php if (isset($_GET['saved'])): ?>
                <?php $skipped = (int)($_GET['skipped'] ?? 0); ?>
                <div class="alert py-2 mb-3" style="background:#F0FDF4; border:1px solid #BBF7D0; color:#166534; font-size:0.88rem; border-radius:8px;">
                    <i class="bi bi-check-circle-fill me-2 text-success"></i>
                    <?php echo (int)$_GET['saved']; ?> student record(s) saved successfully.
                    <?php if ($skipped > 0): ?>
                        <?php echo $skipped; ?> row(s) skipped due to invalid marks (each mark must be a number from 0 to 100, or left blank).
                    <?php endif; ?>
                </div>
            <?php elseif (isset($_GET['save_error'])): ?>
                <div class="alert py-2 mb-3" style="background:#FEF2F2; border:1px solid #FECACA; color:#991B1B; font-size:0.88rem; border-radius:8px;">
                    <i class="bi bi-exclamation-circle-fill me-2 text-danger"></i>
                    <?php if ($_GET['save_error'] === 'nosemester'): ?>
                        No semester is active, so marks can't be saved. Ask an administrator to activate a semester.
                    <?php else: ?>
                        Failed to save marks due to an unexpected error. Nothing was changed — please try again.
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="page-header">
                <div>
                    <h1>Mark Entry Grid</h1>
                    <p>
                        <?php if ($no_subjects_assigned): ?>
                            No subjects assigned yet
                        <?php else: ?>
                            <?php echo h($sub_info['subject_code']); ?> — <?php echo h($sub_info['subject_name']); ?> &nbsp;|&nbsp; <?php echo h(level_label($sub_info['level_group'])); ?> &nbsp;|&nbsp; <?php echo $student_count; ?> students
                            <br><span style="font-size:0.82rem;" title="Set by the administrator for this subject this semester"><i class="bi bi-sliders me-1"></i>Weights: <?php echo h(weights_label(assessment_weights($conn, $selected_subject_id, $semester_id))); ?></span>
                        <?php endif; ?>
                    </p>
                </div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <?php if (count($my_subjects) > 1): ?>
                        <form method="GET" class="m-0">
                            <label for="subjectPicker" class="visually-hidden">Class</label>
                            <select name="class" id="subjectPicker" class="form-select form-select-sm" onchange="this.form.submit()">
                                <?php
                                $picker_groups = [];
                                foreach ($my_subjects as $sub) { $picker_groups[$sub['level_group']][] = $sub; }
                                foreach ($picker_groups as $picker_level => $picker_subs): ?>
                                    <optgroup label="<?php echo h(level_label($picker_level)); ?>">
                                    <?php foreach ($picker_subs as $sub): ?>
                                        <option value="<?php echo h(class_key($sub)); ?>" <?php echo class_key($sub) === class_key($sub_info) ? 'selected' : ''; ?>>
                                            <?php echo h($sub['subject_code'] . ' ' . $sub['subject_name'] . ' (' . $sub['students'] . ')'); ?>
                                        </option>
                                    <?php endforeach; ?>
                                    </optgroup>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    <?php endif; ?>
                    <?php if (!$no_subjects_assigned): ?>
                        <a href="export.php?class=<?php echo h(class_key($sub_info)); ?>" class="btn btn-sm btn-outline-secondary" title="Marks, totals and statuses for this subject this semester">
                            <i class="bi bi-download me-1"></i>Results CSV
                        </a>
                    <?php endif; ?>
                    <div class="badge-semester">
                        <i class="bi bi-calendar3"></i> <?php echo $active_semester; ?>
                    </div>
                </div>
            </div>

            <?php if ($no_subjects_assigned): ?>
            <div class="table-container text-center" style="padding: 60px 20px; color: #64748B;">
                <i class="bi bi-journal-x" style="font-size: 2.5rem; opacity: 0.3; display: block; margin-bottom: 12px;"></i>
                <p class="mb-0">You have no subjects assigned yet. Contact an administrator to be assigned to a subject.</p>
            </div>
            <?php else: ?>

            <!-- Stat Cards -->
            <div class="row g-4 mb-4">
                <div class="col-md-3">
                    <div class="stat-card border-blue">
                        <h3 class="text-blue"><?php echo $student_count; ?></h3>
                        <p>Total Students</p>
                        <small>enrolled</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="stat-card border-green">
                        <h3 class="text-green"><?php echo $stats['Excellent']; ?></h3>
                        <p>Excellent</p>
                        <small><?php echo $exc_pct; ?>%</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="stat-card border-yellow">
                        <h3 class="text-yellow"><?php echo $stats['At Risk']; ?></h3>
                        <p>At Risk</p>
                        <small><?php echo $risk_pct; ?>%</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="stat-card border-red">
                        <h3 class="text-red"><?php echo $stats['Fail']; ?></h3>
                        <p>Fail</p>
                        <small><?php echo $fail_pct; ?>%</small>
                    </div>
                </div>
            </div>

            <?php if ($student_count === 0): ?>
            <div class="alert alert-info">No <?php echo h(level_label($sub_info['level_group'])); ?> students are enrolled in this subject for <?php echo h($sub_info['semester_name']); ?> yet. An administrator can enrol students from <strong>Enrolments</strong>.</div>
            <?php endif; ?>

            <p class="text-muted small mb-2"><i class="bi bi-info-circle me-1"></i>Leave a mark blank if it hasn't been assessed yet. The total and status appear once all four marks are entered.</p>

            <!-- Table Container -->
            <form method="POST" action="../actions/save_marks.php" class="table-container">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="subject_id" value="<?php echo $selected_subject_id; ?>">
                <input type="hidden" name="semester_id" value="<?php echo $semester_id; ?>">

                <!-- Academic-level filter tabs — toggle to instantly filter the roster below, no reload -->
                <?php // A class holds one level's students; only Postgraduate mixes two (Master's and PhD), so the filter shows only then. ?>
                <?php if (count(array_filter($level_counts)) > 1): ?>
                <div class="level-filter-bar mb-3" id="flashCards" role="tablist">
                    <button type="button" class="level-filter-btn active" data-filter="all" role="tab" aria-selected="true">
                        <i class="bi bi-mortarboard-fill"></i>All Students
                        <span class="filter-count"><?php echo $student_count; ?></span>
                    </button>
                    <?php foreach (['Diploma' => 'Diploma', 'Degree' => "Bachelor's Degree", 'Masters' => "Master's", 'PhD' => 'PhD'] as $lvl => $lvl_label): if (!$level_counts[$lvl]) continue; ?>
                    <button type="button" class="level-filter-btn" data-filter="<?php echo $lvl; ?>" role="tab" aria-selected="false">
                        <i class="bi bi-mortarboard-fill"></i><?php echo h($lvl_label); ?>
                        <span class="filter-count"><?php echo $level_counts[$lvl]; ?></span>
                    </button>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <div class="table-toolbar">
                    <div style="color: #64748B; font-size: 0.9rem; font-weight: 500;">
                        <i class="bi bi-journal-code me-2"></i><?php echo h($sub_info['subject_code']); ?> — <?php echo h($sub_info['subject_name']); ?> · <?php echo h(level_label($sub_info['level_group'])); ?>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <label class="visually-hidden" for="gridSearch">Find a student</label>
                        <input type="search" id="gridSearch" class="form-control form-control-sm" style="width:190px;" placeholder="Find name or ID">
                        <label class="visually-hidden" for="gridSort">Sort by</label>
                        <select id="gridSort" class="form-select form-select-sm" style="width:auto;">
                            <option value="name">Sort: name</option><option value="total-desc">Total, high to low</option>
                            <option value="total-asc">Total, low to high</option><option value="status">Status (worst first)</option>
                        </select>
                        <span id="changedCount" class="small text-warning-emphasis fw-semibold" aria-live="polite"></span>
                        <?php if ($marks_locked): ?>
                            <span class="badge bg-secondary p-2"><i class="bi bi-lock-fill me-1"></i>Final marks submitted <?php echo date('j M Y', strtotime($marks_locked['locked_at'])); ?>. Ask the admin office to unlock.</span>
                        <?php else: ?>
                        <button type="submit" name="save_all" class="btn-save">
                            <i class="bi bi-save2 me-2"></i>Save All Marks
                        </button>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table-custom">
                        <thead>
                            <tr>
                                <th style="width: 40px;">#</th>
                                <th>Student ID</th>
                                <th>Name</th>
                                <th class="text-center">Assignment</th>
                                <th class="text-center">Midterm</th>
                                <th class="text-center">Final Exam</th>
                                <th class="text-center">Attendance</th>
                                <th class="text-center">Total</th>
                                <th class="text-center">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $i = 1;
                            foreach ($students_data as $row):
                                $a = mark_input_value($row['assignment']);
                                $m = mark_input_value($row['midterm']);
                                $f = mark_input_value($row['final_exam']);
                                $t = mark_input_value($row['attendance']);
                                $total  = $row['total_score'] ?? '';
                                $status = $row['result_status'] ?? '';

                                // Escaped once per row and reused across all four
                                // aria-labels below (WCAG: every input needs an
                                // accessible name a screen reader can announce).
                                $student_name_esc = h($row['full_name']);

                                $pill_class = match($status) {
                                    'Excellent' => 'pill-exc',
                                    'Pass'      => 'pill-pass',
                                    'At Risk'   => 'pill-risk',
                                    'Fail'      => 'pill-fail',
                                    default     => 'pill-none'
                                };
                                // Icon per status so standing is never conveyed by
                                // color/background alone (colour-blind support).
                                $pill_icon = match($status) {
                                    'Excellent' => 'bi-check-circle-fill',
                                    'Pass'      => 'bi-check-circle',
                                    'At Risk'   => 'bi-exclamation-triangle-fill',
                                    'Fail'      => 'bi-x-circle-fill',
                                    default     => 'bi-dash-circle'
                                };
                            ?>
                            <tr data-level="<?php echo h($row['academic_level']); ?>" data-name="<?php echo h(mb_strtolower($row['full_name'] . ' ' . $row['student_id'])); ?>">
                                <td><?php echo $i++; ?></td>
                                <td><a href="student.php?id=<?php echo (int)$row['std_db_id']; ?>" class="student-id" title="Open this student's page"><?php echo h($row['student_id']); ?></a></td>
                                <td class="student-name"><?php echo $student_name_esc; ?></td>
                                <td class="text-center">
                                    <input type="text" inputmode="decimal" name="assignment_<?php echo $row['std_db_id']; ?>" class="mark-input" value="<?php echo h($a); ?>" aria-label="Enter Assignment mark for <?php echo $student_name_esc; ?>"> <span style="color:#64748B; font-size:0.78rem;">%</span>
                                </td>
                                <td class="text-center">
                                    <input type="text" inputmode="decimal" name="midterm_<?php echo $row['std_db_id']; ?>" class="mark-input" value="<?php echo h($m); ?>" aria-label="Enter Midterm mark for <?php echo $student_name_esc; ?>"> <span style="color:#64748B; font-size:0.78rem;">%</span>
                                </td>
                                <td class="text-center">
                                    <input type="text" inputmode="decimal" name="final_exam_<?php echo $row['std_db_id']; ?>" class="mark-input" value="<?php echo h($f); ?>" aria-label="Enter Final Exam mark for <?php echo $student_name_esc; ?>"> <span style="color:#64748B; font-size:0.78rem;">%</span>
                                </td>
                                <td class="text-center">
                                    <input type="text" inputmode="decimal" name="attendance_<?php echo $row['std_db_id']; ?>" class="mark-input" value="<?php echo h($t); ?>" aria-label="Enter Attendance mark for <?php echo $student_name_esc; ?>"> <span style="color:#64748B; font-size:0.78rem;">%</span>
                                </td>
                                <td class="text-center fw-bold row-total" style="color: #1A3A5C;">
                                    <?php echo $total !== '' ? number_format((float)$total,1).'%' : '—'; ?>
                                </td>
                                <td class="text-center">
                                    <span class="status-pill row-status <?php echo $pill_class; ?>">
                                        <i class="bi <?php echo $pill_icon; ?>" aria-hidden="true"></i>
                                        <?php echo $status ? h($status) : 'Pending'; ?>
                                    </span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <tr id="noLevelMatch" style="display:none;">
                                <td colspan="9" class="text-center" style="padding: 30px; color: #64748B;">
                                    <i class="bi bi-inbox me-2"></i>No students in this category.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </form>
            <?php endif; ?>
<?php
// Modals and page scripts: page_end.php prints them after Bootstrap.
ob_start();
?>
    <script>
    // Live total and status, unsaved-changes warning, Enter moves down,
    // search and sort. Same weights and bands as the server.
    (function () {
        const W = <?php echo json_encode($sub_info ? assessment_weights($conn, $selected_subject_id, $semester_id) : MARK_WEIGHTS); ?>;
        const LOCKED = <?php echo $marks_locked ? 'true' : 'false'; ?>;
        const form = document.querySelector('form[action*="save_marks"]') || document.querySelector('.mark-input')?.form;
        if (!form) return;
        const tbody = form.querySelector('tbody');
        const parts = ['assignment', 'midterm', 'final_exam', 'attendance'];
        const pills = { 'Excellent': ['pill-exc', 'bi-check-circle-fill'], 'Pass': ['pill-pass', 'bi-check-circle'],
                        'At Risk': ['pill-risk', 'bi-exclamation-triangle-fill'], 'Fail': ['pill-fail', 'bi-x-circle-fill'] };
        const rows = Array.from(tbody.querySelectorAll('tr[data-level]'));
        rows.forEach((r, i) => r.dataset.order = i);

        function recalc(row) {
            const vals = parts.map(p => row.querySelector('input[name^="' + p + '_"]').value.trim());
            const nums = vals.map(Number);
            const totalCell = row.querySelector('.row-total'), pill = row.querySelector('.row-status');
            let status = null, total = null;
            if (vals.every(v => v !== '') && nums.every(n => !isNaN(n) && n >= 0 && n <= 100)) {
                total = Math.round(parts.reduce((s, p, i) => s + nums[i] * W[p], 0) * 100) / 100;
                status = total >= 80 ? 'Excellent' : total >= 60 ? 'Pass' : total >= 50 ? 'At Risk' : 'Fail';
            }
            row.dataset.total = total === null ? -1 : total;
            row.dataset.status = status ? ['Fail', 'At Risk', 'Pass', 'Excellent'].indexOf(status) : 9;
            if (totalCell) totalCell.textContent = total === null ? '—' : total.toFixed(1) + '%';
            if (pill) {
                const cls = status ? pills[status] : ['pill-none', 'bi-dash-circle'];
                pill.className = 'status-pill row-status ' + cls[0];
                pill.innerHTML = '<i class="bi ' + cls[1] + '" aria-hidden="true"></i> ' + (status || 'Pending');
            }
        }

        let changed = new Set();
        const counter = document.getElementById('changedCount');
        rows.forEach(row => {
            recalc(row);
            row.querySelectorAll('.mark-input').forEach(inp => {
                inp.dataset.saved = inp.value;
                if (LOCKED) { inp.readOnly = true; inp.title = 'Final marks submitted: locked'; }
                inp.addEventListener('input', () => {
                    recalc(row);
                    const dirty = Array.from(row.querySelectorAll('.mark-input')).some(i => i.value !== i.dataset.saved);
                    dirty ? changed.add(row) : changed.delete(row);
                    counter.textContent = changed.size ? changed.size + ' student' + (changed.size === 1 ? '' : 's') + ' changed, not saved' : '';
                });
                // Enter: same mark, next visible student (like a spreadsheet)
                inp.addEventListener('keydown', e => {
                    if (e.key !== 'Enter') return;
                    e.preventDefault();
                    const col = parts.find(p => inp.name.startsWith(p + '_'));
                    let next = row.nextElementSibling;
                    while (next && (next.style.display === 'none' || !next.dataset.level)) next = next.nextElementSibling;
                    const target = next && next.querySelector('input[name^="' + col + '_"]');
                    if (target) { target.focus(); target.select(); }
                });
            });
        });
        let submitting = false;
        form.addEventListener('submit', () => { submitting = true; });
        window.addEventListener('beforeunload', e => {
            if (changed.size && !submitting) { e.preventDefault(); e.returnValue = ''; }
        });

        // Search and sort
        const search = document.getElementById('gridSearch'), sort = document.getElementById('gridSort');
        search && search.addEventListener('input', () => {
            const q = search.value.trim().toLowerCase();
            rows.forEach(r => r.classList.toggle('d-none', q !== '' && !r.dataset.name.includes(q)));
        });
        sort && sort.addEventListener('change', () => {
            const key = sort.value;
            const sorted = rows.slice().sort((a, b) =>
                key === 'total-desc' ? b.dataset.total - a.dataset.total :
                key === 'total-asc'  ? (a.dataset.total < 0) - (b.dataset.total < 0) || a.dataset.total - b.dataset.total :
                key === 'status'     ? a.dataset.status - b.dataset.status || a.dataset.order - b.dataset.order :
                a.dataset.order - b.dataset.order);
            const tail = document.getElementById('noLevelMatch');
            sorted.forEach(r => tbody.insertBefore(r, tail));
        });
    })();

    // Academic-level filter tabs — purely client-side visibility toggling.
    // Rows (and the mark inputs inside them) stay in the DOM at all times,
    // so switching tabs back and forth never loses anything the lecturer
    // has typed; only display:none is toggled, which does not remove a
    // field's value or exclude it from the form submission.
    (function () {
        const tabs = document.querySelectorAll('#flashCards .level-filter-btn');
        const noMatchRow = document.getElementById('noLevelMatch');

        function applyFilter(filter) {
            let visibleCount = 0;
            document.querySelectorAll('tr[data-level]').forEach(function (row) {
                const show = (filter === 'all') || (row.dataset.level === filter);
                row.style.display = show ? '' : 'none';
                if (show) visibleCount++;
            });
            if (noMatchRow) {
                noMatchRow.style.display = visibleCount === 0 ? '' : 'none';
            }
        }

        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                tabs.forEach(function (t) {
                    t.classList.remove('active');
                    t.setAttribute('aria-selected', 'false');
                });
                tab.classList.add('active');
                tab.setAttribute('aria-selected', 'true');
                applyFilter(tab.dataset.filter);
            });
        });
    })();
    </script>
<?php $page_scripts = ob_get_clean(); require '../includes/page_end.php'; ?>

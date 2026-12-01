<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/audit.php';
require '../includes/csrf.php';
require '../includes/semester.php';
require '../includes/notifications.php';

// ── Intakes per level ───────────────────────────────────────────────────
// Diploma, Bachelor and Postgraduate each keep their own list of
// semesters (intakes such as January, June, September) and at most one
// active one (migration 019). A tab per level; each semester can be
// edited (name, dates), made the level's active one, deactivated, or
// deleted while it has no enrolments or marks.

$error   = "";
require_once '../includes/flash.php';
$flash   = flash_take();
$success = $flash['success'] ?? "";

$level = is_string($_GET['level'] ?? null) && isset(LEVEL_GROUPS[$_GET['level']]) ? $_GET['level'] : 'Diploma';

// Accepts a YYYY-MM-DD string from an <input type="date">.
function valid_date($d) {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}

function semester_row($conn, $id) {
    $stmt = mysqli_prepare($conn, "SELECT * FROM semesters WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row;
}

// Name, dates and uniqueness within the level. Returns an error or ''.
function semester_form_error($conn, $name, $start, $end, $level, $except_id = 0) {
    if ($name === '' || !valid_date($start) || !valid_date($end)) {
        return "Semester name, start date and end date are required.";
    }
    if (mb_strlen($name) > 50) {
        return "Semester name is too long (max 50 characters).";
    }
    if ($end <= $start) {
        return "The end date must be after the start date.";
    }
    $stmt = mysqli_prepare($conn, "SELECT id FROM semesters WHERE semester_name = ? AND level_group = ? AND id <> ?");
    mysqli_stmt_bind_param($stmt, "ssi", $name, $level, $except_id);
    mysqli_stmt_execute($stmt);
    $dupe = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
    mysqli_stmt_close($stmt);
    return $dupe ? level_label($level) . " already has a semester called \"$name\"." : '';
}

// Users whose students are in this level, for notifications.
function level_student_user_ids($conn, $level) {
    $stmt = mysqli_prepare($conn, "SELECT s.user_id FROM students s JOIN courses c ON c.id = s.course_id WHERE " . level_group_where($level));
    mysqli_stmt_execute($stmt);
    $ids = array_column(mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC), 'user_id');
    mysqli_stmt_close($stmt);
    return $ids;
}

// ── Start next intake (wizard): add the semester and make it active in
// one step. The new row is created here, then the request continues into
// the normal "make active" branch below (lecturer assignments and weights
// carry over, everyone is notified).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['start_intake']) && csrf_verify()) {
    $name  = trim(post_string('semester_name'));
    $start = post_string('start_date');
    $end   = post_string('end_date');
    $level = isset(LEVEL_GROUPS[post_string('level_group')]) ? post_string('level_group') : $level;
    $error = semester_form_error($conn, $name, $start, $end, $level);
    if ($error === '') {
        $stmt = mysqli_prepare($conn, "INSERT INTO semesters (semester_name, level_group, start_date, end_date, is_active) VALUES (?, ?, ?, ?, 0)");
        mysqli_stmt_bind_param($stmt, "ssss", $name, $level, $start, $end);
        mysqli_stmt_execute($stmt);
        $new_id = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);
        audit_log($conn, 'Semester added', level_label($level) . ": $name ($start to $end) via Start next intake");
        $_POST['activate_id'] = $new_id;
    }   // on error no branch below matches, so $error is shown
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $error = "Your session expired or the request could not be verified. Please try again.";

    // ── Add a semester to a level ──────────────────────────────────────
    } elseif (isset($_POST['add_semester'])) {
        $name  = trim(post_string('semester_name'));
        $start = post_string('start_date');
        $end   = post_string('end_date');
        $level = isset(LEVEL_GROUPS[post_string('level_group')]) ? post_string('level_group') : $level;

        $error = semester_form_error($conn, $name, $start, $end, $level);
        if ($error === '') {
            $stmt = mysqli_prepare($conn, "INSERT INTO semesters (semester_name, level_group, start_date, end_date, is_active) VALUES (?, ?, ?, ?, 0)");
            mysqli_stmt_bind_param($stmt, "ssss", $name, $level, $start, $end);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            audit_log($conn, 'Semester added', level_label($level) . ": $name ($start to $end)");
            $success = level_label($level) . " semester \"$name\" added. Set it active when the intake starts.";
        }

    // ── Edit a semester's name and dates ───────────────────────────────
    } elseif (isset($_POST['edit_id'])) {
        $sem   = semester_row($conn, (int)$_POST['edit_id']);
        $name  = trim(post_string('semester_name'));
        $start = post_string('start_date');
        $end   = post_string('end_date');
        if (!$sem) {
            $error = "Semester not found.";
        } else {
            $level = $sem['level_group'];
            $error = semester_form_error($conn, $name, $start, $end, $level, (int)$sem['id']);
            if ($error === '') {
                $stmt = mysqli_prepare($conn, "UPDATE semesters SET semester_name = ?, start_date = ?, end_date = ? WHERE id = ?");
                mysqli_stmt_bind_param($stmt, "sssi", $name, $start, $end, $sem['id']);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                audit_log($conn, 'Semester edited', level_label($level) . ": {$sem['semester_name']} ({$sem['start_date']} to {$sem['end_date']})"
                    . " → $name ($start to $end)");
                $success = "Semester \"$name\" updated.";
            }
        }

    // ── Make a semester its level's active one ─────────────────────────
    } elseif (isset($_POST['activate_id'])) {
        $sem = semester_row($conn, (int)$_POST['activate_id']);
        if (!$sem) {
            $error = "Semester not found.";
        } elseif ($sem['is_active']) {
            $error = "That semester is already active.";
        } else {
            $id       = (int)$sem['id'];
            $level    = $sem['level_group'];
            $sem_name = $sem['semester_name'];
            $prev     = active_semester_for_level($conn, $level);
            $prev_id  = $prev ? $prev['id'] : 0;
            if (!$prev) {
                // The level had no active semester: carry over from its latest one.
                $stmt = mysqli_prepare($conn, "SELECT id FROM semesters WHERE level_group = ? AND id <> ? ORDER BY start_date DESC LIMIT 1");
                mysqli_stmt_bind_param($stmt, "si", $level, $id);
                mysqli_stmt_execute($stmt);
                $prev_id = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['id'] ?? 0);
                mysqli_stmt_close($stmt);
            }

            mysqli_begin_transaction($conn);
            $stmt = mysqli_prepare($conn, "UPDATE semesters SET is_active = 0 WHERE level_group = ?");
            mysqli_stmt_bind_param($stmt, "s", $level);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            $stmt = mysqli_prepare($conn, "UPDATE semesters SET is_active = 1 WHERE id = ?");
            mysqli_stmt_bind_param($stmt, "i", $id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            // Lecturers are assigned per semester. A semester with no
            // assignments yet starts with the level's previous semester's,
            // so lecturers keep their subjects until an admin changes them.
            // Rows whose lecturer was deleted (user_id NULL, migration 017)
            // are history only and aren't carried over.
            $copied = 0;
            $has_any = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lecturer_subjects WHERE semester_id = $id"))[0] > 0;
            if (!$has_any && $prev_id > 0) {
                $stmt = mysqli_prepare($conn, "INSERT INTO lecturer_subjects (user_id, subject_id, semester_id)
                                               SELECT user_id, subject_id, ? FROM lecturer_subjects WHERE semester_id = ? AND user_id IS NOT NULL");
                mysqli_stmt_bind_param($stmt, "ii", $id, $prev_id);
                mysqli_stmt_execute($stmt);
                $copied = mysqli_stmt_affected_rows($stmt);
                mysqli_stmt_close($stmt);
            }
            // Assessment weights carry over the same way, but only to subjects
            // with no weights and no marks yet in this semester, so going
            // back to an earlier semester never changes its results.
            $weights_copied = 0;
            if ($prev_id > 0) {
                $stmt = mysqli_prepare($conn, "INSERT IGNORE INTO assessment_weights (subject_id, semester_id, weight_assignment, weight_midterm, weight_final_exam, weight_attendance)
                                               SELECT w.subject_id, ?, w.weight_assignment, w.weight_midterm, w.weight_final_exam, w.weight_attendance
                                               FROM assessment_weights w
                                               WHERE w.semester_id = ?
                                                 AND NOT EXISTS (SELECT 1 FROM performance p JOIN student_enrollments e ON e.id = p.enrollment_id
                                                                 WHERE e.subject_id = w.subject_id AND e.semester_id = ?)");
                mysqli_stmt_bind_param($stmt, "iii", $id, $prev_id, $id);
                mysqli_stmt_execute($stmt);
                $weights_copied = mysqli_stmt_affected_rows($stmt);
                mysqli_stmt_close($stmt);
            }
            $level_name = level_label($level);
            audit_log($conn, 'Active semester changed', "$level_name: $sem_name" . ($copied ? " | Lecturer assignments carried over: $copied" : '')
                . ($weights_copied ? " | Assessment weights carried over: $weights_copied" : ''));

            notify_users($conn, level_student_user_ids($conn, $level), 'system', "$sem_name has started",
                "Your dashboard now shows your subjects and marks for $sem_name. Earlier semesters stay on your transcript.",
                'student/student_dashboard.php', "semester:$level");
            notify_role($conn, 'lecturer', 'system', "$level_name: $sem_name has started",
                "$level_name classes now use $sem_name for marks, enrolments and early warnings. Your subjects are under Enter Marks.",
                'lecturer/lecturer_dashboard.php', "semester:$level");
            notify_role($conn, 'admin', 'system', "$level_name: $sem_name is now active",
                "{$_SESSION['full_name']} made $sem_name the active $level_name semester." . ($copied ? " $copied lecturer assignment(s) carried over." : ''),
                'admin/manage_semesters.php?level=' . $level, "semester:$level", (int)$_SESSION['user_id']);
            mysqli_commit($conn);
            active_semesters($conn, true);

            $success = "$sem_name is now the active $level_name semester. $level_name marks, enrolments and dashboards use it; earlier semesters stay on students' transcripts."
                     . ($copied ? " $copied lecturer assignment" . ($copied == 1 ? '' : 's') . " carried over — change them under Subjects." : '');
        }

    // ── Deactivate: the level has no current intake until another is set ─
    } elseif (isset($_POST['deactivate_id'])) {
        $sem = semester_row($conn, (int)$_POST['deactivate_id']);
        if (!$sem || !$sem['is_active']) {
            $error = "That semester isn't active.";
        } else {
            $level = $sem['level_group'];
            $stmt = mysqli_prepare($conn, "UPDATE semesters SET is_active = 0 WHERE id = ?");
            mysqli_stmt_bind_param($stmt, "i", $sem['id']);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            audit_log($conn, 'Semester deactivated', level_label($level) . ": {$sem['semester_name']}");
            notify_role($conn, 'admin', 'system', level_label($level) . ": no active semester",
                "{$_SESSION['full_name']} deactivated {$sem['semester_name']}. " . level_label($level) . " has no current intake until another semester is set active.",
                'admin/manage_semesters.php?level=' . $level, "semester:$level", (int)$_SESSION['user_id']);
            $success = "{$sem['semester_name']} deactivated. " . level_label($level) . " has no current intake until you set another semester active; its marks and enrolments are kept.";
        }

    // ── Delete a semester that has no academic data ─────────────────────
    } elseif (isset($_POST['delete_id'])) {
        $id = (int)$_POST['delete_id'];
        $stmt = mysqli_prepare($conn, "SELECT semester_name, level_group, is_active,
                    (SELECT COUNT(*) FROM performance p JOIN student_enrollments e ON e.id = p.enrollment_id WHERE e.semester_id = s.id) +
                    (SELECT COUNT(*) FROM student_enrollments WHERE semester_id = s.id) AS used
                FROM semesters s WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $id);
        mysqli_stmt_execute($stmt);
        $sem = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$sem) {
            $error = "Semester not found.";
        } elseif ($sem['is_active']) {
            $error = "An active semester can't be deleted. Deactivate it first.";
        } elseif ($sem['used'] > 0) {
            $error = "This semester has enrolments or marks, so it can't be deleted.";
        } else {
            $level = $sem['level_group'];
            $stmt = mysqli_prepare($conn, "DELETE FROM semesters WHERE id = ?");
            mysqli_stmt_bind_param($stmt, "i", $id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            audit_log($conn, 'Semester deleted', level_label($level) . ": {$sem['semester_name']}");
            $success = "Semester deleted.";
        }
    }
}

// Back to the tab of the level that was changed.
redirect_after_success($success, $error, [], 'manage_semesters.php?level=' . urlencode($level));

$active = active_semesters($conn);
$stmt = mysqli_prepare($conn, "SELECT s.*,
        (SELECT COUNT(*) FROM student_enrollments e WHERE e.semester_id = s.id) AS enrolments,
        (SELECT COUNT(*) FROM performance p JOIN student_enrollments pe ON pe.id = p.enrollment_id WHERE pe.semester_id = s.id) AS mark_rows
    FROM semesters s WHERE s.level_group = ? ORDER BY s.is_active DESC, s.start_date DESC");
mysqli_stmt_bind_param($stmt, "s", $level);
mysqli_stmt_execute($stmt);
$semesters = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

// Suggested next intake for this level: starts the day after the latest
// semester ends, runs about four months, named after its start month.
$latest_end = $semesters ? max(array_column($semesters, 'end_date')) : date('Y-m-d');
$sug_start  = date('Y-m-d', strtotime($latest_end . ' +1 day'));
if ($sug_start < date('Y-m-d')) $sug_start = date('Y-m-d');
$sug_end    = date('Y-m-d', strtotime($sug_start . ' +4 months -1 day'));
$sug_name   = date('F Y', strtotime($sug_start));
$intake_due = !isset($active[$level]) || semester_has_ended($active[$level]);

$page_title = 'Semesters';
$page_h1_shown = true;  // the page header shows the <h1>
require '../includes/page_start.php';
?>
        <div class="page-header">
            <div>
                <h1><i class="bi bi-calendar3 me-2"></i>Semesters</h1>
                <p>Each level has its own intakes. Marks, results and enrolments for a level are recorded against its active semester.</p>
            </div>
        </div>

        <nav class="level-tabs" aria-label="Level">
            <?php foreach (LEVEL_GROUPS as $key => $label): ?>
                <a href="?level=<?php echo urlencode($key); ?>" class="level-tab text-decoration-none<?php echo $key === $level ? ' active' : ''; ?>"
                   <?php echo $key === $level ? 'aria-current="page"' : ''; ?>>
                    <?php echo h($label); ?>
                    <small class="text-level"><?php echo isset($active[$key]) ? 'Current: ' . h($active[$key]['semester_name']) . (semester_has_ended($active[$key]) ? ' (ended)' : '') : 'No active semester'; ?></small>
                </a>
            <?php endforeach; ?>
        </nav>

        <?php if (!isset($active[$level])): ?>
            <div class="alert alert-bad py-2 mb-4"><i class="bi bi-exclamation-circle-fill me-2"></i><?php echo h(level_label($level)); ?> has no active semester, so its students see no current subjects and lecturers can't enter <?php echo h(level_label($level)); ?> marks. Set one of its semesters active below.</div>
        <?php elseif (semester_has_ended($active[$level])):
            $next_sem = null;
            foreach ($semesters as $s) {
                if (!$s['is_active'] && $s['start_date'] > $active[$level]['end_date'] && (!$next_sem || $s['start_date'] < $next_sem['start_date'])) $next_sem = $s;
            } ?>
            <div class="alert alert-warning py-2 mb-4" role="status"><i class="bi bi-calendar-x me-2"></i><strong><?php echo h($active[$level]['semester_name']); ?> ended on <?php echo date('j M Y', strtotime($active[$level]['end_date'])); ?></strong> but is still the active <?php echo h(level_label($level)); ?> semester, so new marks and enrolments still go into it.
                <?php echo $next_sem
                    ? 'Set ' . h($next_sem['semester_name']) . ' active below when the next intake starts.'
                    : 'Use Start next intake to add it and make it active in one step.'; ?></div>
        <?php endif; ?>

                <div class="dashboard-card">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <div class="card-header-title mb-0"><i class="bi bi-list-ul"></i><?php echo h(level_label($level)); ?> Semesters</div>
                        <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-sm <?php echo $intake_due ? 'btn-primary-custom' : 'btn-outline-secondary'; ?>" data-bs-toggle="modal" data-bs-target="#intakeModal">
                            <i class="bi bi-skip-forward-circle me-1"></i>Start next intake
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#addSemesterModal">
                            <i class="bi bi-plus-circle me-1"></i>Add Semester
                        </button>
                        </div>
                    </div>
                    <?php if ($semesters): ?>
                    <div class="table-responsive">
                        <table class="table mb-0">
                            <thead class="table-custom-header">
                                <tr><th>Semester</th><th>Dates</th><th class="text-center">Enrolments</th><th class="text-center">Mark Records</th><th class="text-end">Action</th></tr>
                            </thead>
                            <tbody>
                            <?php foreach ($semesters as $s): ?>
                                <tr>
                                    <td>
                                        <strong><?php echo h($s['semester_name']); ?></strong>
                                        <?php if ($s['is_active']): ?><span class="badge bg-success ms-1">Active</span><?php endif; ?>
                                        <?php if (semester_has_ended($s)): ?><span class="badge bg-secondary ms-1">Ended</span><?php endif; ?>
                                    </td>
                                    <td class="small text-nowrap"><?php echo date('d M Y', strtotime($s['start_date'])); ?> – <?php echo date('d M Y', strtotime($s['end_date'])); ?></td>
                                    <td class="text-center"><?php echo (int)$s['enrolments']; ?></td>
                                    <td class="text-center"><?php echo (int)$s['mark_rows']; ?></td>
                                    <td class="text-end">
                                        <div class="d-inline-flex flex-wrap gap-1 justify-content-end text-nowrap">
                                        <?php if ($s['enrolments'] > 0): ?>
                                            <div class="btn-group btn-group-sm" role="group" aria-label="Downloads for <?php echo h($s['semester_name']); ?>">
                                                <a href="export.php?type=results&amp;semester_id=<?php echo (int)$s['id']; ?>" class="btn btn-outline-secondary" title="Every enrolment's marks, total and status"><i class="bi bi-download me-1"></i>Results</a>
                                                <a href="export.php?type=at_risk&amp;semester_id=<?php echo (int)$s['id']; ?>" class="btn btn-outline-secondary" title="At Risk / Fail results and early warnings">At-risk</a>
                                            </div>
                                        <?php endif; ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editSemesterModal"
                                                data-id="<?php echo (int)$s['id']; ?>" data-name="<?php echo h($s['semester_name']); ?>"
                                                data-start="<?php echo h($s['start_date']); ?>" data-end="<?php echo h($s['end_date']); ?>">
                                            <i class="bi bi-pencil-square me-1"></i>Edit
                                        </button>
                                        <?php if ($s['is_active']): ?>
                                            <form method="POST" action="?level=<?php echo urlencode($level); ?>" class="d-inline"
                                                  onsubmit="return confirm('Deactivate <?php echo h(addslashes($s['semester_name'])); ?>? <?php echo h(addslashes(level_label($level))); ?> will have no current intake until you set another semester active. Its marks and enrolments are kept.');">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="deactivate_id" value="<?php echo (int)$s['id']; ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-warning"><i class="bi bi-pause-circle me-1"></i>Deactivate</button>
                                            </form>
                                        <?php else: ?>
                                            <form method="POST" action="?level=<?php echo urlencode($level); ?>" class="d-inline"
                                                  onsubmit="return confirm('Make this the active <?php echo h(addslashes(level_label($level))); ?> semester? New <?php echo h(addslashes(level_label($level))); ?> marks and enrolments will go into it.');">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="activate_id" value="<?php echo (int)$s['id']; ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-success"><i class="bi bi-play-circle me-1"></i>Set Active</button>
                                            </form>
                                            <?php if ($s['enrolments'] + $s['mark_rows'] == 0): ?>
                                            <form method="POST" action="?level=<?php echo urlencode($level); ?>" class="d-inline" onsubmit="return confirm('Delete this semester?');">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="delete_id" value="<?php echo (int)$s['id']; ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash3 me-1"></i>Delete</button>
                                            </form>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php else: ?>
                        <div class="empty-state"><i class="bi bi-calendar-x"></i>No <?php echo h(level_label($level)); ?> semesters yet. Use Add Semester for the first intake.</div>
                    <?php endif; ?>
                </div>

<div class="modal fade" id="intakeModal" tabindex="-1" aria-labelledby="intakeTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="?level=<?php echo urlencode($level); ?>" class="modal-content">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="level_group" value="<?php echo h($level); ?>">
            <div class="modal-header">
                <h5 class="modal-title" id="intakeTitle"><i class="bi bi-skip-forward-circle me-2"></i>Start next <?php echo h(level_label($level)); ?> intake</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <ol class="small mb-3 ps-3">
                    <li>Check the name and dates (suggested from the last semester).</li>
                    <li>Start it: it becomes the active <?php echo h(level_label($level)); ?> semester<?php echo isset($active[$level]) ? ' in place of ' . h($active[$level]['semester_name']) : ''; ?>. Lecturer assignments and assessment weights carry over; students and lecturers are notified.</li>
                    <li>Then enrol students in their subjects under Enrolments.</li>
                </ol>
                <div class="mb-3">
                    <label class="form-label" for="intake_name">Semester Name</label>
                    <input type="text" name="semester_name" id="intake_name" class="form-control" value="<?php echo h($sug_name); ?>" maxlength="50" required>
                </div>
                <div class="row g-3">
                    <div class="col-sm-6">
                        <label class="form-label" for="intake_start">Start Date</label>
                        <input type="date" name="start_date" id="intake_start" class="form-control" value="<?php echo h($sug_start); ?>" required>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="intake_end">End Date</label>
                        <input type="date" name="end_date" id="intake_end" class="form-control" value="<?php echo h($sug_end); ?>" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" name="start_intake" value="1" class="btn btn-primary-custom">Start intake</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="addSemesterModal" tabindex="-1" aria-labelledby="addSemesterTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="?level=<?php echo urlencode($level); ?>" class="modal-content">
            <?php echo csrf_field(); ?>
            <div class="modal-header">
                <h5 class="modal-title" id="addSemesterTitle"><i class="bi bi-plus-circle me-2"></i>Add Semester</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="level_group">Level</label>
                    <select name="level_group" id="level_group" class="form-select">
                        <?php foreach (LEVEL_GROUPS as $key => $label): ?>
                            <option value="<?php echo h($key); ?>" <?php echo $key === $level ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="semester_name">Semester Name</label>
                    <input type="text" name="semester_name" id="semester_name" class="form-control" placeholder="e.g. January 2027" maxlength="50" required>
                </div>
                <div class="row g-3">
                    <div class="col-sm-6">
                        <label class="form-label" for="start_date">Start Date</label>
                        <input type="date" name="start_date" id="start_date" class="form-control" required>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="end_date">End Date</label>
                        <input type="date" name="end_date" id="end_date" class="form-control" required>
                    </div>
                </div>
                <p class="small text-muted mt-3 mb-0">A new semester starts inactive. Set it active when the intake begins.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" name="add_semester" class="btn btn-primary-custom">Add Semester</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="editSemesterModal" tabindex="-1" aria-labelledby="editSemesterTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="?level=<?php echo urlencode($level); ?>" class="modal-content">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="edit_id" id="edit_id">
            <div class="modal-header">
                <h5 class="modal-title" id="editSemesterTitle"><i class="bi bi-pencil-square me-2"></i>Edit <?php echo h(level_label($level)); ?> Semester</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="edit_name">Semester Name</label>
                    <input type="text" name="semester_name" id="edit_name" class="form-control" maxlength="50" required>
                </div>
                <div class="row g-3">
                    <div class="col-sm-6">
                        <label class="form-label" for="edit_start">Start Date</label>
                        <input type="date" name="start_date" id="edit_start" class="form-control" required>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="edit_end">End Date</label>
                        <input type="date" name="end_date" id="edit_end" class="form-control" required>
                    </div>
                </div>
                <p class="small text-muted mt-3 mb-0">Marks and enrolments stay in this semester; only its name and dates change.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary-custom">Save Changes</button>
            </div>
        </form>
    </div>
</div>
<?php
$page_scripts = <<<'JS'
<script>
document.getElementById('editSemesterModal').addEventListener('show.bs.modal', function (e) {
    var b = e.relatedTarget;
    document.getElementById('edit_id').value    = b.getAttribute('data-id');
    document.getElementById('edit_name').value  = b.getAttribute('data-name');
    document.getElementById('edit_start').value = b.getAttribute('data-start');
    document.getElementById('edit_end').value   = b.getAttribute('data-end');
});
</script>
JS;
require '../includes/page_end.php'; ?>

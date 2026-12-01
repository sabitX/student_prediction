<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';
require '../includes/academic_level.php';
require '../includes/audit.php';
require '../includes/notifications.php';

$error   = "";
require_once '../includes/flash.php';
$flash   = flash_take();
$success = $flash['success'] ?? "";

// Each level enrols into its own current intake (migration 019): a tab
// per level, and only that level's students are listed and accepted.
$intake      = is_string($_GET['intake'] ?? $_POST['intake'] ?? null) && isset(LEVEL_GROUPS[$_GET['intake'] ?? $_POST['intake']])
             ? ($_GET['intake'] ?? $_POST['intake']) : 'Diploma';
$semester    = active_semester_for_level($conn, $intake);
$semester_id = $semester ? $semester['id'] : 0;
$active_semester = h($semester ? $semester['semester_name'] : 'no active semester');
$subjects    = mysqli_fetch_all(mysqli_query($conn, "SELECT id, subject_code, subject_name FROM subjects WHERE is_archived = 0 ORDER BY subject_code"), MYSQLI_ASSOC);
$subject_id  = (int)($_GET['subject_id'] ?? $_POST['subject_id'] ?? ($subjects[0]['id'] ?? 0));

$valid_subject = in_array($subject_id, array_map(fn($s) => (int)$s['id'], $subjects), true);
if (!$valid_subject) {
    $subject_id = 0;
}

// ── Save the enrolment list for one subject in the active semester ─────
// Students with marks already recorded this semester can't be removed,
// so a lecturer's work is never hidden by accident.
// "Enrol all" (enrol_all) enrols every student of this level, on every page
// of the list, and removes nobody: all of them count as shown and ticked.
$enrol_all = isset($_POST['enrol_all']);
if (isset($_POST['save_enrolments']) || $enrol_all) {
    if (!csrf_verify()) {
        $error = "Your session expired or the request could not be verified. Please try again.";
    } elseif (!$semester_id) {
        $error = "Activate a semester first (Semesters page).";
    } elseif (!$subject_id) {
        $error = "Choose a valid subject.";
    } elseif (!$enrol_all && !isset($_POST['shown'])) {
        // Pages from before the list was paged don't say which students they
        // showed; saving one could un-enrol everyone else. Reload instead.
        $error = "This page was out of date. Please make your changes again.";
    } else {
        // The list is paged and searchable, so only the students that were on
        // screen ("shown") are changed. A student on another page is neither
        // enrolled nor removed just because their box wasn't in this form.
        if ($enrol_all) {
            $level_ids = mysqli_query($conn, "SELECT s.id FROM students s JOIN courses c ON c.id = s.course_id WHERE " . level_group_where($intake));
            $shown = $wanted = array_map('intval', array_column(mysqli_fetch_all($level_ids, MYSQLI_ASSOC), 'id'));
        } else {
            $shown  = array_map('intval', (array)$_POST['shown']);
            $wanted = array_intersect(array_map('intval', (array)($_POST['students'] ?? [])), $shown);
        }

        $stmt = mysqli_prepare($conn, "SELECT student_id FROM student_enrollments WHERE subject_id = ? AND semester_id = ?");
        mysqli_stmt_bind_param($stmt, "ii", $subject_id, $semester_id);
        mysqli_stmt_execute($stmt);
        $current = array_map(fn($r) => (int)$r['student_id'], mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC));
        mysqli_stmt_close($stmt);

        $to_add    = array_diff($wanted, $current);
        $to_remove = array_diff(array_intersect($current, $shown), $wanted);
        $kept      = 0;
        $removed_ids = [];

        mysqli_begin_transaction($conn);
        // INSERT ... SELECT only enrols ids that really are students of this
        // level; anyone else is skipped (their level has its own intake).
        $stmt_add = mysqli_prepare($conn, "INSERT IGNORE INTO student_enrollments (student_id, subject_id, semester_id)
                                           SELECT s.id, ?, ? FROM students s JOIN courses c ON c.id = s.course_id
                                           WHERE s.id = ? AND " . level_group_where($intake));
        $added = [];
        foreach ($to_add as $sid) {
            mysqli_stmt_bind_param($stmt_add, "iii", $subject_id, $semester_id, $sid);
            mysqli_stmt_execute($stmt_add);
            if (mysqli_stmt_affected_rows($stmt_add) > 0) $added[] = $sid;
        }
        mysqli_stmt_close($stmt_add);
        $to_add = $added;

        $stmt_has = mysqli_prepare($conn, "SELECT 1 FROM performance p JOIN student_enrollments e ON e.id = p.enrollment_id WHERE e.student_id = ? AND e.subject_id = ? AND e.semester_id = ?");
        $stmt_del = mysqli_prepare($conn, "DELETE FROM student_enrollments WHERE student_id = ? AND subject_id = ? AND semester_id = ?");
        foreach ($to_remove as $sid) {
            mysqli_stmt_bind_param($stmt_has, "iii", $sid, $subject_id, $semester_id);
            mysqli_stmt_execute($stmt_has);
            if (mysqli_num_rows(mysqli_stmt_get_result($stmt_has)) > 0) {
                $kept++;
                continue;
            }
            mysqli_stmt_bind_param($stmt_del, "iii", $sid, $subject_id, $semester_id);
            mysqli_stmt_execute($stmt_del);
            $removed_ids[] = $sid;
        }
        mysqli_stmt_close($stmt_has);
        mysqli_stmt_close($stmt_del);
        $removed = count($to_remove) - $kept;
        if ($to_add || $removed) {
            $code = '';
            foreach ($subjects as $s) { if ((int)$s['id'] === $subject_id) $code = $s['subject_code']; }
            audit_log($conn, 'Enrolments changed', "Subject: $code | " . level_label($intake) . " · {$semester['semester_name']} | " . count($to_add) . " enrolled, $removed removed");

            $subject_name = '';
            foreach ($subjects as $s) { if ((int)$s['id'] === $subject_id) $subject_name = $s['subject_name']; }
            $semester_name = $semester['semester_name'];
            foreach ($to_add as $sid) {
                notify_student($conn, $sid, 'enrolment', "Enrolled in $code",
                    "You've been enrolled in $code $subject_name for $semester_name. Your marks will appear on your dashboard as they're entered.",
                    'student/student_dashboard.php', "enrol:$sid:$subject_id:$semester_id");
            }
            foreach ($removed_ids as $sid) {
                notify_student($conn, $sid, 'enrolment', "Removed from $code",
                    "You're no longer enrolled in $code $subject_name for $semester_name. Contact the admin office if this is a mistake.",
                    'student/student_dashboard.php', "enrol:$sid:$subject_id:$semester_id");
            }
            $stmt_lec = mysqli_prepare($conn, "SELECT user_id FROM lecturer_subjects WHERE subject_id = ? AND semester_id = ? AND user_id IS NOT NULL");
            mysqli_stmt_bind_param($stmt_lec, "ii", $subject_id, $semester_id);
            mysqli_stmt_execute($stmt_lec);
            $lecturer = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_lec));
            mysqli_stmt_close($stmt_lec);
            if ($lecturer) {
                $parts = array_filter([
                    $to_add  ? count($to_add) . " student" . (count($to_add) === 1 ? '' : 's') . " enrolled" : '',
                    $removed ? "$removed removed" : '',
                ]);
                notify($conn, $lecturer['user_id'], 'enrolment', "Class list changed: $code",
                    ucfirst(implode(', ', $parts)) . " in $code $subject_name ($semester_name).",
                    'lecturer/enter_marks.php?class=' . $subject_id . '-' . $semester_id);
            }
        }
        mysqli_commit($conn);

        $success = count($to_add) . " enrolled, " . (count($to_remove) - $kept) . " removed (" . level_label($intake) . ", {$semester['semester_name']}).";
        if ($kept > 0) {
            $error = "$kept student(s) were kept because they already have marks this semester.";
        }
    }
}

// ── One page of students, optionally searched / filtered by level ──────
require '../includes/pagination.php';
$list  = list_params();
// Programme levels in this intake (Postgraduate has two: Master's and PhD).
$intake_levels = array_values(array_filter(['Diploma', 'Degree', 'Masters', 'PhD'], fn($lv) => level_group_for($lv) === $intake));
$level = in_array($_GET['level'] ?? '', $intake_levels, true) ? $_GET['level'] : '';

// Back to the same subject, search and page after saving.
$self_url = 'manage_enrollments.php?' . http_build_query(array_filter(
    ['intake' => $intake, 'subject_id' => $subject_id, 'q' => $list['q'], 'level' => $level, 'page' => $list['page'] > 1 ? $list['page'] : null],
    fn($v) => $v !== null && $v !== ''
));
redirect_after_success($success, $error, [], $self_url);

$students       = [];
$students_total = 0;
$enrolled_count = 0;
$all_students   = 0;
if ($subject_id && $semester_id) {
    // Whole-subject figures for the badge, whatever page is showing.
    $stmt = mysqli_prepare($conn, "SELECT (SELECT COUNT(*) FROM students s JOIN courses c ON c.id = s.course_id WHERE " . level_group_where($intake) . ") AS all_students,
                                          (SELECT COUNT(*) FROM student_enrollments WHERE subject_id = ? AND semester_id = ?) AS enrolled");
    mysqli_stmt_bind_param($stmt, "ii", $subject_id, $semester_id);
    mysqli_stmt_execute($stmt);
    $counts = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    $all_students   = (int)$counts['all_students'];
    $enrolled_count = (int)$counts['enrolled'];

    // Conditions added only when used (comparing a bound value with '' in
    // SQL can fail with "Illegal mix of collations" on MariaDB).
    $conds  = [level_group_where($intake)];
    $types  = '';
    $params = [];
    if ($list['q'] !== '') {
        $conds[] = "(u.full_name LIKE ? OR s.student_id LIKE ?)";
        $types  .= 'ss';
        array_push($params, like_pattern($list['q']), like_pattern($list['q']));
    }
    if ($level !== '') {
        $conds[] = "c.academic_level = ?";
        $types  .= 's';
        $params[] = $level;
    }
    $filter = "FROM students s JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id" . ($conds ? ' WHERE ' . implode(' AND ', $conds) : '');

    $stmt = mysqli_prepare($conn, "SELECT COUNT(*) AS n $filter");
    if ($params) mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $students_total = (int)mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['n'];
    mysqli_stmt_close($stmt);
    $list = list_clamp($list, $students_total);

    $stmt = mysqli_prepare($conn, "SELECT s.id, s.student_id, c.academic_level, c.course_name AS course, u.full_name,
                                          EXISTS(SELECT 1 FROM student_enrollments e WHERE e.student_id = s.id AND e.subject_id = ? AND e.semester_id = ?) AS enrolled,
                                          EXISTS(SELECT 1 FROM performance p JOIN student_enrollments pe ON pe.id = p.enrollment_id WHERE pe.student_id = s.id AND pe.subject_id = ? AND pe.semester_id = ?) AS has_marks
                                   $filter
                                   ORDER BY u.full_name
                                   LIMIT ? OFFSET ?");
    mysqli_stmt_bind_param($stmt, "iiii{$types}ii", $subject_id, $semester_id, $subject_id, $semester_id,
                           ...[...$params, $list['limit'], $list['offset']]);
    mysqli_stmt_execute($stmt);
    $students = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
}

$page_title = 'Enrolments';
$page_h1_shown = true;  // the page header shows the <h1>
$page_scripts = <<<'JS'
<script>
// Typing filters the rows on this page (hidden checkboxes keep their state);
// Enter, or changing the level, reloads with a search of every student.
(function () {
    const search = document.getElementById('enrolSearch');
    if (!search) return;
    const rows = () => document.querySelectorAll('#enrolTable tbody tr');
    search.addEventListener('input', function () {
        const q = search.value.toLowerCase();
        rows().forEach(r => { r.style.display = r.textContent.toLowerCase().includes(q) ? '' : 'none'; });
    });
    // Header checkbox: tick or untick every student shown (locked rows stay).
    document.getElementById('toggleShown').addEventListener('change', function () {
        const on = this.checked;
        rows().forEach(r => { const c = r.querySelector('input[type=checkbox]'); if (r.style.display !== 'none' && !c.disabled) c.checked = on; });
    });
    document.getElementById('selectVisible').addEventListener('click', () => {
        rows().forEach(r => { if (r.style.display !== 'none') { const c = r.querySelector('input[type=checkbox]'); if (!c.disabled) c.checked = true; } });
    });
    document.getElementById('clearVisible').addEventListener('click', () => {
        rows().forEach(r => { const c = r.querySelector('input[type=checkbox]'); if (r.style.display !== 'none' && !c.disabled) c.checked = false; });
    });
})();
</script>
JS;
require '../includes/page_start.php';
?>
        <div class="page-header">
            <div>
                <h1><i class="bi bi-person-check me-2"></i>Subject Enrolments</h1>
                <p>Choose which students take each subject in their level's current intake. Lecturers only see enrolled students.</p>
            </div>
            <a href="enrol_student.php" class="btn btn-sm btn-outline-secondary" style="height:fit-content;"><i class="bi bi-person me-1"></i>Enrol by student</a>
        </div>

        <nav class="level-tabs" aria-label="Level">
            <?php foreach (LEVEL_GROUPS as $key => $label): $tab_sem = active_semester_for_level($conn, $key); ?>
                <a href="?<?php echo h(http_build_query(['intake' => $key, 'subject_id' => $subject_id])); ?>" class="level-tab text-decoration-none<?php echo $key === $intake ? ' active' : ''; ?>"
                   <?php echo $key === $intake ? 'aria-current="page"' : ''; ?>>
                    <?php echo h($label); ?>
                    <small class="text-level"><?php echo $tab_sem ? h($tab_sem['semester_name']) : 'No active semester'; ?></small>
                </a>
            <?php endforeach; ?>
        </nav>

        <?php if (!$semester_id): ?>
            <div class="alert alert-warning"><?php echo h(level_label($intake)); ?> has no active semester. <a href="manage_semesters.php?level=<?php echo urlencode($intake); ?>">Set one active</a> first.</div>
        <?php elseif (!$subjects): ?>
            <div class="alert alert-info">There are no active subjects yet. <a href="manage_subjects.php">Add a subject</a> first.</div>
        <?php else: ?>
        <div class="dashboard-card">
            <form method="GET" class="row g-2 align-items-end mb-4">
                <input type="hidden" name="intake" value="<?php echo h($intake); ?>">
                <div class="col-md-6">
                    <label class="form-label" for="subject_id">Subject</label>
                    <select name="subject_id" id="subject_id" class="form-select" onchange="this.form.submit()">
                        <?php foreach ($subjects as $sub): ?>
                            <option value="<?php echo (int)$sub['id']; ?>" <?php echo (int)$sub['id'] === $subject_id ? 'selected' : ''; ?>>
                                <?php echo h($sub['subject_code'] . ' — ' . $sub['subject_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6 text-md-end">
                    <span class="badge bg-primary text-wrap lh-base text-start" style="font-size:0.88rem;"><?php echo $enrolled_count; ?> of <?php echo $all_students; ?> <?php echo h(level_label($intake)); ?> students enrolled in <?php echo $active_semester; ?></span>
                </div>
                <!-- Enter in the search box, or a level change, searches every student. -->
                <div class="col-12 d-flex flex-wrap gap-2 mt-3">
                    <input type="search" name="q" id="enrolSearch" value="<?php echo h($list['q']); ?>" aria-label="Search students" class="form-control form-control-sm" style="max-width:240px;" placeholder="Search name or ID...">
                    <?php if (count($intake_levels) > 1): ?>
                    <select name="level" id="enrolLevel" aria-label="Academic level" class="form-select form-select-sm" style="max-width:200px;" onchange="this.form.submit()">
                        <option value="">All <?php echo h(level_label($intake)); ?></option>
                        <?php foreach ($intake_levels as $lv): ?>
                            <option value="<?php echo $lv; ?>" <?php echo $level === $lv ? 'selected' : ''; ?>><?php echo h(academic_level_label($lv)); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                    <?php if ($list['q'] !== '' || $level !== ''): ?>
                        <a href="manage_enrollments.php?<?php echo h(http_build_query(['intake' => $intake, 'subject_id' => $subject_id])); ?>" class="btn btn-sm btn-link">Clear search</a>
                    <?php endif; ?>
                </div>
            </form>

            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="subject_id" value="<?php echo $subject_id; ?>">
                <input type="hidden" name="intake" value="<?php echo h($intake); ?>">
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <button type="button" id="selectVisible" class="btn btn-sm btn-outline-secondary">Select shown</button>
                    <button type="button" id="clearVisible" class="btn btn-sm btn-outline-secondary">Clear shown</button>
                    <button type="submit" name="enrol_all" value="1" class="btn btn-sm btn-outline-primary ms-auto" formnovalidate
                            onclick="return confirm(<?php echo h(json_encode('Enrol all ' . $all_students . ' ' . level_label($intake) . ' students in this subject for ' . ($semester['semester_name'] ?? '') . '? Nobody is removed.')); ?>);">
                        <i class="bi bi-check2-all me-1"></i>Enrol all <?php echo (int)$all_students; ?> <?php echo h(level_label($intake)); ?> students
                    </button>
                    <button type="submit" name="save_enrolments" class="btn btn-sm btn-primary-custom">Save Enrolments</button>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover mb-0" id="enrolTable">
                        <thead class="table-custom-header">
                            <tr><th style="width:50px;"><input type="checkbox" class="form-check-input" id="toggleShown" title="Select all shown" aria-label="Select all students shown"> Enrol</th><th>Student ID</th><th>Name</th><th>Level / Programme</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($students as $st): ?>
                            <tr data-level="<?php echo h($st['academic_level']); ?>">
                                <td>
                                    <!-- Saving only changes the students listed here. -->
                                    <input type="hidden" name="shown[]" value="<?php echo (int)$st['id']; ?>">
                                    <?php if ($st['enrolled'] && $st['has_marks']): ?>
                                        <!-- Locked: has marks this semester, so it can't be un-enrolled. -->
                                        <input type="checkbox" class="form-check-input" checked disabled title="Has marks this semester — can't be removed" aria-label="<?php echo h($st['full_name']); ?> is enrolled (locked)">
                                        <input type="hidden" name="students[]" value="<?php echo (int)$st['id']; ?>">
                                    <?php else: ?>
                                        <input type="checkbox" class="form-check-input" name="students[]" value="<?php echo (int)$st['id']; ?>"
                                               aria-label="Enrol <?php echo h($st['full_name']); ?>" <?php echo $st['enrolled'] ? 'checked' : ''; ?>>
                                    <?php endif; ?>
                                </td>
                                <td class="fw-bold"><?php echo h($st['student_id']); ?></td>
                                <td><?php echo h($st['full_name']); ?><?php if ($st['has_marks']): ?> <span class="badge bg-light text-dark border">has marks</span><?php endif; ?></td>
                                <td class="small"><?php echo h(academic_level_label($st['academic_level'])); ?> · <?php echo h($st['course']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (!$students): ?>
                    <div class="empty-state">No students match this search.</div>
                <?php endif; ?>
            </form>
            <?php render_pagination($list, $students_total); ?>
        </div>
        <?php endif; ?>
<?php require '../includes/page_end.php'; ?>

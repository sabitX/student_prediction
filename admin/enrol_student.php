<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';
require '../includes/academic_level.php';
require '../includes/audit.php';
require '../includes/notifications.php';
require '../includes/pagination.php';
require_once '../includes/flash.php';

// ── Enrol one student ───────────────────────────────────────────────────
// The other way round from Enrolments (one subject, many students): pick a
// student and tick the subjects they take in their level's active
// semester. A subject that already has marks can't be removed here.

$error   = '';
$flash   = flash_take();
$success = $flash['success'] ?? '';
$sid     = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$search  = is_string($_GET['q'] ?? null) ? trim(mb_substr($_GET['q'], 0, 60)) : '';

$student = null;
if ($sid) {
    $stmt = mysqli_prepare($conn, "SELECT s.id, s.student_id, u.full_name, c.course_name, c.academic_level, s.year_of_study
                                   FROM students s JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id WHERE s.id = ?");
    mysqli_stmt_bind_param($stmt, "i", $sid);
    mysqli_stmt_execute($stmt);
    $student = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
}
$level    = $student ? level_group_for($student['academic_level']) : '';
$semester = $student ? active_semester_for_level($conn, $level) : null;
$subjects = mysqli_fetch_all(mysqli_query($conn, "SELECT id, subject_code, subject_name FROM subjects WHERE is_archived = 0 ORDER BY subject_code"), MYSQLI_ASSOC);

// This student's subjects in the semester, and which already have marks.
function student_semester_subjects($conn, $sid, $sem_id) {
    $stmt = mysqli_prepare($conn, "SELECT e.subject_id, p.enrollment_id IS NOT NULL AS has_marks FROM student_enrollments e
                                   LEFT JOIN performance p ON p.enrollment_id = e.id WHERE e.student_id = ? AND e.semester_id = ?");
    mysqli_stmt_bind_param($stmt, "ii", $sid, $sem_id);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return array_column($rows, 'has_marks', 'subject_id');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $error = "Your session expired or the request could not be verified. Please try again.";
    } elseif (!$student) {
        $error = "Student not found.";
    } elseif (!$semester) {
        $error = level_label($level) . " has no active semester.";
    } else {
        $sem_id  = (int)$semester['id'];
        $current = student_semester_subjects($conn, $sid, $sem_id);
        $valid   = array_map('intval', array_column($subjects, 'id'));
        $wanted  = array_intersect(array_map('intval', (array)($_POST['subjects'] ?? [])), $valid);
        $codes   = array_column($subjects, 'subject_code', 'id');
        $added = $removed = $kept = [];
        mysqli_begin_transaction($conn);
        $ins = mysqli_prepare($conn, "INSERT IGNORE INTO student_enrollments (student_id, subject_id, semester_id) VALUES (?, ?, ?)");
        foreach (array_diff($wanted, array_keys($current)) as $sub) {
            mysqli_stmt_bind_param($ins, "iii", $sid, $sub, $sem_id);
            mysqli_stmt_execute($ins);
            if (mysqli_stmt_affected_rows($ins) > 0) $added[] = $sub;
        }
        mysqli_stmt_close($ins);
        $del = mysqli_prepare($conn, "DELETE FROM student_enrollments WHERE student_id = ? AND subject_id = ? AND semester_id = ?");
        foreach ($current as $sub => $has_marks) {
            if (in_array((int)$sub, $wanted, true) || !in_array((int)$sub, $valid, true)) continue;
            if ($has_marks) { $kept[] = (int)$sub; continue; }
            mysqli_stmt_bind_param($del, "iii", $sid, $sub, $sem_id);
            mysqli_stmt_execute($del);
            $removed[] = (int)$sub;
        }
        mysqli_stmt_close($del);
        if ($added || $removed) {
            $names = fn($ids) => implode(', ', array_map(fn($i) => $codes[$i], $ids));
            audit_log($conn, 'Enrolments changed', "Student: {$student['student_id']} | " . level_label($level) . " · {$semester['semester_name']}"
                . ($added ? ' | Enrolled: ' . $names($added) : '') . ($removed ? ' | Removed: ' . $names($removed) : ''));
            foreach ($added as $sub) {
                notify_student($conn, $sid, 'enrolment', "Enrolled in {$codes[$sub]}", "You've been enrolled in {$codes[$sub]} for {$semester['semester_name']}.",
                    'student/student_dashboard.php', "enrol:$sid:$sub:$sem_id");
            }
            foreach ($removed as $sub) {
                notify_student($conn, $sid, 'enrolment', "Removed from {$codes[$sub]}", "You're no longer enrolled in {$codes[$sub]} for {$semester['semester_name']}. Contact the admin office if this is a mistake.",
                    'student/student_dashboard.php', "enrol:$sid:$sub:$sem_id");
            }
            $lec = mysqli_prepare($conn, "SELECT user_id FROM lecturer_subjects WHERE subject_id = ? AND semester_id = ? AND user_id IS NOT NULL");
            foreach (array_merge($added, $removed) as $sub) {
                mysqli_stmt_bind_param($lec, "ii", $sub, $sem_id);
                mysqli_stmt_execute($lec);
                if ($l = mysqli_fetch_assoc(mysqli_stmt_get_result($lec))) {
                    notify($conn, $l['user_id'], 'enrolment', "Class list changed: {$codes[$sub]}",
                        "{$student['full_name']} was " . (in_array($sub, $added, true) ? 'enrolled in' : 'removed from') . " {$codes[$sub]} ({$semester['semester_name']}).",
                        "lecturer/enter_marks.php?class=$sub-$sem_id");
                }
            }
            mysqli_stmt_close($lec);
        }
        mysqli_commit($conn);
        $success = ($added || $removed)
            ? "{$student['full_name']}: " . count($added) . " subject(s) added, " . count($removed) . " removed."
            : "No changes for {$student['full_name']}.";
        if ($kept) $success .= ' ' . count($kept) . ' subject(s) with marks were kept.';
    }
    redirect_after_success($success, $error, [], 'enrol_student.php?id=' . $sid);
}

$matches = [];
if (!$student && $search !== '') {
    $stmt = mysqli_prepare($conn, "SELECT s.id, s.student_id, u.full_name, c.course_name FROM students s JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id
                                   WHERE u.full_name LIKE ? OR s.student_id LIKE ? ORDER BY u.full_name LIMIT 30");
    $like = like_pattern($search);
    mysqli_stmt_bind_param($stmt, "ss", $like, $like);
    mysqli_stmt_execute($stmt);
    $matches = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    if (count($matches) === 1) {   // one match: open it straight away
        header('Location: enrol_student.php?id=' . (int)$matches[0]['id']);
        exit();
    }
}
$current = $student && $semester ? student_semester_subjects($conn, $sid, (int)$semester['id']) : [];

$page_title = 'Enrol a Student';
$page_h1_shown = true;
require '../includes/page_start.php';
?>
        <div class="page-header">
            <div>
                <h1><i class="bi bi-journal-plus me-2"></i>Enrol a Student</h1>
                <p>Pick a student and tick the subjects they take in their level's current intake. To enrol a whole class in one subject, use <a href="manage_enrollments.php">Enrolments</a>.</p>
            </div>
        </div>

        <div class="dashboard-card">
            <form method="GET" class="row g-2 align-items-end">
                <div class="col-md-6">
                    <label class="form-label" for="q">Find a student</label>
                    <input type="search" name="q" id="q" class="form-control" value="<?php echo h($student ? $student['student_id'] : $search); ?>" placeholder="Name or student ID" required>
                </div>
                <div class="col-md-2"><button class="btn btn-primary-custom w-100">Search</button></div>
            </form>
            <?php if ($matches): ?>
                <div class="list-group mt-3">
                    <?php foreach ($matches as $m): ?>
                        <a class="list-group-item list-group-item-action" href="?id=<?php echo (int)$m['id']; ?>"><?php echo h($m['full_name']); ?> <span class="text-muted small">· <?php echo h($m['student_id'] . ' · ' . $m['course_name']); ?></span></a>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($search !== '' && !$student): ?>
                <p class="text-muted mt-3 mb-0">No student matches "<?php echo h($search); ?>".</p>
            <?php endif; ?>
        </div>

        <?php if ($student): ?>
        <div class="dashboard-card">
            <div class="card-header-title"><i class="bi bi-person"></i><a href="view_student.php?id=<?php echo $sid; ?>"><?php echo h($student['full_name']); ?></a>&nbsp;<span class="text-muted small fw-normal"><?php echo h($student['student_id'] . ' · ' . $student['course_name'] . ' · Year ' . $student['year_of_study']); ?></span></div>
            <?php if (!$semester): ?>
                <div class="alert alert-warning mb-0"><?php echo h(level_label($level)); ?> has no active semester. <a href="manage_semesters.php?level=<?php echo urlencode($level); ?>">Start one</a> first.</div>
            <?php else: ?>
            <p class="small text-muted"><?php echo h(level_label($level) . ' · ' . $semester['semester_name']); ?>. <?php echo count($current); ?> subject(s) now.</p>
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="id" value="<?php echo $sid; ?>">
                <input type="search" class="form-control form-control-sm mb-2" style="max-width:260px;" placeholder="Filter subjects..." aria-label="Filter subjects"
                       oninput="const q=this.value.toLowerCase();document.querySelectorAll('.enrol-subject').forEach(r=>r.style.display=r.textContent.toLowerCase().includes(q)?'':'none');">
                <div class="row g-1 mb-3">
                <?php foreach ($subjects as $sub): $on = array_key_exists((int)$sub['id'], $current); $locked = $on && $current[(int)$sub['id']]; ?>
                    <div class="col-md-6 enrol-subject">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="subjects[]" value="<?php echo (int)$sub['id']; ?>" id="sub<?php echo (int)$sub['id']; ?>" <?php echo $on ? 'checked' : ''; ?> <?php echo $locked ? 'disabled' : ''; ?>>
                            <?php if ($locked): ?><input type="hidden" name="subjects[]" value="<?php echo (int)$sub['id']; ?>"><?php endif; ?>
                            <label class="form-check-label" for="sub<?php echo (int)$sub['id']; ?>"><strong><?php echo h($sub['subject_code']); ?></strong> <?php echo h($sub['subject_name']); ?><?php echo $locked ? ' <span class="text-muted small">(has marks)</span>' : ''; ?></label>
                        </div>
                    </div>
                <?php endforeach; ?>
                </div>
                <button type="submit" class="btn btn-primary-custom">Save subjects</button>
            </form>
            <?php endif; ?>
        </div>
        <?php endif; ?>
<?php require '../includes/page_end.php'; ?>

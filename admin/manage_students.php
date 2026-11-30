<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/grading.php';
require '../includes/semester.php';
require '../includes/academic_level.php';
require '../includes/passwords.php';
require '../includes/mailer.php';

if ($_SESSION['role'] != 'admin') {
    header("Location: ../student/student_dashboard.php");
    exit();
}

$full_name  = $_SESSION['full_name'];
$first_name = explode(' ', trim($full_name))[0];
$initials   = strtoupper(substr($first_name, 0, 1) . substr(explode(' ', trim($full_name))[1] ?? '', 0, 1));

$error   = "";
require_once '../includes/flash.php';
$flash   = flash_take();
$success = $flash['success'] ?? "";
$issued  = $flash['issued'] ?? null;   // temporary password shown to the admin once

// ── SECURE POST: Assign / Revoke mentor status / Delete ───────────────
if (isset($_POST['action']) && isset($_POST['student_id']) && csrf_verify()) {
    $id = (int)$_POST['student_id'];
    require_once '../includes/audit.php';

    // Who this action is about, for messages and the audit trail.
    $stmt_who = mysqli_prepare($conn, "SELECT u.id AS user_id, u.full_name, s.student_id FROM students s JOIN users u ON u.id = s.user_id WHERE s.id = ?");
    mysqli_stmt_bind_param($stmt_who, "i", $id);
    mysqli_stmt_execute($stmt_who);
    $who = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_who));
    mysqli_stmt_close($stmt_who);
    $who_label = $who ? "{$who['full_name']} ({$who['student_id']})" : '';

    if ($_POST['action'] === 'assign_mentor') {
        $stmt = mysqli_prepare($conn, "UPDATE students SET is_mentor = 1 WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $id);
        mysqli_stmt_execute($stmt);
        if ($who && mysqli_stmt_affected_rows($stmt) > 0) {
            audit_log($conn, 'Peer mentor assigned', "Student: $who_label");
            require_once '../includes/notifications.php';
            notify($conn, $who['user_id'], 'mentoring', "You're now a peer mentor",
                "The admin office made you a peer mentor. Students can book you for subjects where you achieved Excellent; their requests appear on your Mentorship page.",
                'student/mentorship.php', 'peer-mentor');
        }
        $success = "Mentor status assigned successfully.";
        mysqli_stmt_close($stmt);
    }
    elseif ($_POST['action'] === 'revoke_mentor') {
        mysqli_begin_transaction($conn);
        $stmt = mysqli_prepare($conn, "UPDATE students SET is_mentor = 0 WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $id);
        mysqli_stmt_execute($stmt);
        $changed = mysqli_stmt_affected_rows($stmt) > 0;
        mysqli_stmt_close($stmt);
        // Their open requests can no longer be answered (the inbox is for
        // peer mentors only), so they are declined rather than left waiting.
        $declined = ($who && $changed) ? decline_open_mentor_sessions($conn, (int)$who['user_id']) : 0;
        if ($who && $changed) {
            audit_log($conn, 'Peer mentor revoked', "Student: $who_label" . ($declined ? " | $declined open session(s) declined" : ''));
            require_once '../includes/notifications.php';
            notify($conn, $who['user_id'], 'mentoring', "Peer mentor role ended",
                "You're no longer a peer mentor." . ($declined ? " Your $declined open session request(s) were declined, and the students were told." : ''),
                'student/mentorship.php', 'peer-mentor');
        }
        mysqli_commit($conn);
        $success = "Mentor status revoked successfully." . ($declined ? " $declined open session request(s) were declined." : '');
    }
    elseif ($_POST['action'] === 'reset_password') {
        $stmt_u = mysqli_prepare($conn, "SELECT u.id, u.full_name, u.email, s.student_id FROM students s JOIN users u ON u.id = s.user_id WHERE s.id = ?");
        mysqli_stmt_bind_param($stmt_u, "i", $id);
        mysqli_stmt_execute($stmt_u);
        $target = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_u));
        mysqli_stmt_close($stmt_u);
        if ($target) {
            $temp = generate_temp_password();
            set_temporary_password($conn, $target['id'], $temp);
            // Emailed to the student's sign-in address. Shown here only if
            // that fails, so the admin can still hand it over in person.
            $emailed = send_temporary_password_mail($target['email'], $target['full_name'], 'student', $temp);
            audit_log($conn, 'Password reset by admin', "Student: {$target['full_name']} ({$target['student_id']})"
                . ($emailed ? " | Emailed to {$target['email']}" : " | Not emailed"));
            if ($emailed) {
                $success = "Password reset. The temporary password was emailed to {$target['email']}; the student must change it when they sign in.";
            } else {
                $issued  = ['name' => $target['full_name'] . ' (' . $target['student_id'] . ')', 'password' => $temp,
                            'why' => mail_is_configured() ? "The email to {$target['email']} could not be sent." : "Email isn't set up on this server."];
                $success = "Password reset, but it was not emailed. Give the student the temporary password below.";
            }
        }
    }
    elseif ($_POST['action'] === 'delete_student') {
        // First get the user_id
        $stmt_get = mysqli_prepare($conn, "SELECT user_id FROM students WHERE id = ?");
        mysqli_stmt_bind_param($stmt_get, "i", $id);
        mysqli_stmt_execute($stmt_get);
        $res = mysqli_stmt_get_result($stmt_get);
        if ($user = mysqli_fetch_assoc($res)) {
            // Delete from users table (cascades to the student profile,
            // enrolments, marks and their own mentorship requests). Sessions
            // where they were the peer mentor are declined first.
            mysqli_begin_transaction($conn);
            $declined = decline_open_mentor_sessions($conn, (int)$user['user_id']);
            $stmt_del = mysqli_prepare($conn, "DELETE FROM users WHERE id = ?");
            mysqli_stmt_bind_param($stmt_del, "i", $user['user_id']);
            mysqli_stmt_execute($stmt_del);
            mysqli_stmt_close($stmt_del);
            audit_log($conn, 'Student deleted', "Student: $who_label" . ($declined ? " | $declined open mentorship session(s) declined" : ''));
            mysqli_commit($conn);
            $success = "Student record deleted successfully.";
        }
        mysqli_stmt_close($stmt_get);
    }
}

// ── SECURE POST: Add New Student ──────────────────────────────────────
if (isset($_POST['add_student']) && csrf_verify()) {
    $reg_full_name = trim(post_string('full_name'));
    $reg_email     = trim(post_string('email'));
    $reg_password  = post_string('password');
    $student_id    = normalize_student_id(post_string('student_id'));
    $course        = trim(post_string('course'));
    $year          = (int)($_POST['year_of_study'] ?? 0);

    if (empty($reg_full_name) || empty($reg_email) || empty($student_id) || empty($course)) {
        $error = "All fields are required.";
    } elseif (mb_strlen($reg_full_name) > 100) {
        $error = "Full name is too long (max 100 characters).";
    } elseif (!filter_var($reg_email, FILTER_VALIDATE_EMAIL) || strlen($reg_email) > 100) {
        $error = "Please enter a valid email address (max 100 characters).";
    } elseif (($policy = password_policy_error($reg_password)) !== '') {
        $error = $policy;
    } elseif (($profile_error = student_profile_error($student_id, $course, $year)) !== '') {
        $error = $profile_error;
    } else {
        // The level comes from the Student ID prefix (academic_level.php) and
        // the programme must belong to that level; it is stored on the course.
        $academic_level = detect_academic_level($student_id);

        $stmt_email = mysqli_prepare($conn, "SELECT id FROM users WHERE email = ?");
        mysqli_stmt_bind_param($stmt_email, "s", $reg_email);
        mysqli_stmt_execute($stmt_email);
        $res_email = mysqli_stmt_get_result($stmt_email);

        $stmt_sid = mysqli_prepare($conn, "SELECT id FROM students WHERE student_id = ?");
        mysqli_stmt_bind_param($stmt_sid, "s", $student_id);
        mysqli_stmt_execute($stmt_sid);
        $res_sid = mysqli_stmt_get_result($stmt_sid);

        if (mysqli_num_rows($res_email) > 0) {
            $error = "An account with this email address already exists.";
        } elseif (mysqli_num_rows($res_sid) > 0) {
            $error = "This Student ID is already registered.";
        } else {
            mysqli_begin_transaction($conn);
            try {
                $hashed = password_hash($reg_password, PASSWORD_DEFAULT);
                $role   = 'student';

                // Admin-set password is temporary: changed at first login.
                $stmt_user = mysqli_prepare($conn, "INSERT INTO users (full_name, email, password_hash, role, must_change_password) VALUES (?, ?, ?, ?, 1)");
                mysqli_stmt_bind_param($stmt_user, "ssss", $reg_full_name, $reg_email, $hashed, $role);
                if (!mysqli_stmt_execute($stmt_user)) {
                    throw new Exception("Failed to create user account.");
                }
                $new_user_id = mysqli_insert_id($conn);

                $course_id    = course_id_for($conn, $course);
                $stmt_student = mysqli_prepare($conn, "INSERT INTO students (user_id, student_id, course_id, year_of_study) VALUES (?, ?, ?, ?)");
                mysqli_stmt_bind_param($stmt_student, "isii", $new_user_id, $student_id, $course_id, $year);
                if (!mysqli_stmt_execute($stmt_student)) {
                    throw new Exception("Failed to create student profile.");
                }

                require_once '../includes/audit.php';
                audit_log($conn, 'Student account created', "Student: $reg_full_name ($student_id, $reg_email)");
                mysqli_commit($conn);
                $success = "Student registered successfully as " . academic_level_label($academic_level) . ".";

                mysqli_stmt_close($stmt_user);
                mysqli_stmt_close($stmt_student);
            } catch (Exception $e) {
                mysqli_rollback($conn);
                error_log('Admin add student failed: ' . $e->getMessage());
                $error = "Registration failed. Please try again.";
            }
        }
        mysqli_stmt_close($stmt_email);
        mysqli_stmt_close($stmt_sid);
    }
}

// ── SECURE POST: Edit Student (programme / year only) ──────────────────
// Student ID is intentionally not editable here — it is the value the
// academic level is derived from, so keeping it fixed once registered
// means there is never a stale/conflicting academic_level to reconcile.
if (isset($_POST['edit_student']) && csrf_verify()) {
    $edit_id     = (int)($_POST['edit_id'] ?? 0);
    $edit_course = trim(post_string('edit_course'));
    $edit_year   = (int)($_POST['edit_year_of_study'] ?? 0);

    // The programme must still match the level implied by the (fixed) Student ID.
    $stmt_sid = mysqli_prepare($conn, "SELECT student_id FROM students WHERE id = ?");
    mysqli_stmt_bind_param($stmt_sid, "i", $edit_id);
    mysqli_stmt_execute($stmt_sid);
    $edit_row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_sid));
    mysqli_stmt_close($stmt_sid);

    if (!$edit_row) {
        $error = "Student not found.";
    } elseif (empty($edit_course)) {
        $error = "Programme is required.";
    } elseif (!in_array($edit_course, programme_catalog()[$edit_level = detect_academic_level($edit_row['student_id'])], true)) {
        $error = "Please choose a " . academic_level_label($edit_level) . " programme for this student.";
    } elseif ($edit_year < 1 || $edit_year > 3) {
        $error = "Invalid year of study selected.";
    } else {
        $edit_course_id = course_id_for($conn, $edit_course);
        $stmt_edit = mysqli_prepare($conn, "UPDATE students SET course_id = ?, year_of_study = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt_edit, "iii", $edit_course_id, $edit_year, $edit_id);
        if (mysqli_stmt_execute($stmt_edit)) {
            require_once '../includes/audit.php';
            audit_log($conn, 'Student profile edited', "Student ID: {$edit_row['student_id']} | Programme: $edit_course | Year: $edit_year");
            $success = "Student profile updated successfully.";
        } else {
            $error = "Failed to update student profile.";
        }
        mysqli_stmt_close($stmt_edit);
    }
}

redirect_after_success($success, $error, ['issued' => $issued]);

// ── SECURE QUERY: one page of students (figures for the active semester) ─
// Searchable and paged (includes/pagination.php). Subqueries rather than
// two LEFT JOINs so counts/averages aren't multiplied by each other.
require '../includes/pagination.php';
// A student's subjects this term are in their own level's current intake.
$active_ids = active_semester_id_list($conn);   // ints, for IN (...)
$list   = list_params();

// Level tabs: Diploma, Bachelor, Postgraduate (from the programme), and
// Others: student accounts with no student profile yet, so no level.
$tabs = LEVEL_GROUPS + ['Others' => 'Others'];
$tab  = is_string($_GET['level'] ?? null) && isset($tabs[$_GET['level']]) ? $_GET['level'] : 'Diploma';
$tab_counts = [];
foreach (array_keys(LEVEL_GROUPS) as $lv) {
    $tab_counts[$lv] = (int)mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM students s JOIN courses c ON c.id = s.course_id WHERE " . level_group_where($lv)))[0];
}
$no_profile = mysqli_fetch_all(mysqli_query($conn, "SELECT u.id, u.full_name, u.email, u.created_at FROM users u
                                                     LEFT JOIN students s ON s.user_id = u.id
                                                     WHERE u.role = 'student' AND s.id IS NULL ORDER BY u.full_name"), MYSQLI_ASSOC);
$tab_counts['Others'] = count($no_profile);

// Level → Subject → Lecturer: the subjects running in this level's current
// intake, who teaches each, and how many of the level's students take it.
$tab_semester = $tab !== 'Others' ? active_semester_for_level($conn, $tab) : null;
$structure = [];
if ($tab_semester) {
    $stmt = mysqli_prepare($conn, "SELECT sub.subject_code, sub.subject_name, COALESCE(lu.full_name, ls.former_lecturer_name) AS lecturer,
                                          (SELECT COUNT(*) FROM student_enrollments e WHERE e.subject_id = sub.id AND e.semester_id = ?) AS enrolled
                                   FROM subjects sub
                                   LEFT JOIN lecturer_subjects ls ON ls.subject_id = sub.id AND ls.semester_id = ?
                                   LEFT JOIN users lu ON lu.id = ls.user_id
                                   WHERE sub.is_archived = 0
                                     AND (ls.subject_id IS NOT NULL OR EXISTS (SELECT 1 FROM student_enrollments e2 WHERE e2.subject_id = sub.id AND e2.semester_id = ?))
                                   ORDER BY sub.subject_code");
    $tab_sem_id = $tab_semester['id'];
    mysqli_stmt_bind_param($stmt, "iii", $tab_sem_id, $tab_sem_id, $tab_sem_id);
    mysqli_stmt_execute($stmt);
    $structure = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
}

$filter = "FROM students s JOIN users u ON s.user_id = u.id JOIN courses c ON c.id = s.course_id WHERE "
        . ($tab === 'Others' ? '0' : level_group_where($tab));
$types  = '';
$params = [];
if ($list['q'] !== '') {
    $filter .= " AND (u.full_name LIKE ? OR s.student_id LIKE ? OR u.email LIKE ?)";
    $types   = 'sss';
    $params  = array_fill(0, 3, like_pattern($list['q']));
}

$stmt = mysqli_prepare($conn, "SELECT COUNT(*) AS n $filter");
if ($params) mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$students_total = (int)mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['n'];
mysqli_stmt_close($stmt);
$list = list_clamp($list, $students_total);

$stmt = mysqli_prepare($conn, "SELECT s.*, c.course_name AS course, c.academic_level, u.full_name, u.email,
                                      (SELECT COUNT(*) FROM student_enrollments e WHERE e.student_id = s.id AND e.semester_id IN ($active_ids)) AS subjects_entered,
                                      (SELECT AVG(pr.total_score) FROM predictions pr WHERE pr.student_id = s.id AND pr.semester_id IN ($active_ids)) AS avg_score
                               $filter
                               ORDER BY u.full_name
                               LIMIT ? OFFSET ?");
mysqli_stmt_bind_param($stmt, "{$types}ii", ...[...$params, $list['limit'], $list['offset']]);
mysqli_stmt_execute($stmt);
$students = mysqli_stmt_get_result($stmt);
mysqli_stmt_close($stmt);
?>

<?php
// Shared head, topbar and sidebar (includes/page_start.php); only this
// page's own CSS is here.
$page_title      = 'Manage Students';
$page_own_alerts = true;   // this page places its own messages
$page_styles     = <<<'CSS'
        .container {
            position: relative;
            z-index: 100; /* Ensure form sits above watermark */
        }

        /* ── Dashboard Cards & Forms ────────────────────────────────────── */
        .dashboard-card {
            background: #fff;
            border-radius: 16px;
            padding: 28px;
            box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border);
            height: 100%;
        }

        /* ── Action Buttons ─────────────────────────────────────────────── */
        .btn-action {
            font-size: 0.75rem;
            font-weight: 600;
            padding: 4px 12px;
            border-radius: 6px;
            letter-spacing: 0.3px;
            transition: all 0.2s;
        }

        .btn-view { background: #0D7377; color: #fff; border: 1px solid #0D7377; }
        .btn-view:hover { background: #0a5e62; color: #fff; }

        .btn-edit { background: #EFF6FF; color: #2563EB; border: 1px solid #BFDBFE; }
        .btn-edit:hover { background: #DBEAFE; color: #2563EB; }

        .btn-mentor-add { background: #ECFDF5; color: #047857; border: 1px solid #A7F3D0; }
        .btn-mentor-add:hover { background: #D1FAE5; color: #065F46; }

        .btn-mentor-rev { background: #FFFBEB; color: #B45309; border: 1px solid #FDE68A; }
        .btn-mentor-rev:hover { background: #FEF3C7; color: #92400E; }

        .btn-delete { background: #FEF2F2; color: #B91C1C; border: 1px solid #FECACA; }
        .btn-delete:hover { background: #FEE2E2; color: #991B1B; }
        .table > tbody > tr > td {
            vertical-align: middle;
            font-size: 0.88rem;
            color: #334155;
            padding: 16px 12px;
            border-color: #F8FAFC;
        }
        /* Shared rules this page does not use (keeps its original look). */
        .dashboard-card { margin-bottom: 0; }
        .form-label { font-size: inherit; font-weight: inherit; color: inherit; }
CSS;
require '../includes/page_start.php';
?>
    <div class="container mb-5" style="max-width:100%; margin-left:0;">

    <?php if ($success): ?>
        <div class="alert py-2 mb-4" style="background:#F0FDF4; border:1px solid #BBF7D0; color:#166534; font-size:0.88rem; border-radius:8px;">
            <i class="bi bi-check-circle-fill me-2 text-success"></i><?php echo h($success); ?>
        </div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert py-2 mb-4" style="background:#FEF2F2; border:1px solid #FECACA; color:#991B1B; font-size:0.88rem; border-radius:8px;">
            <i class="bi bi-exclamation-circle-fill me-2 text-danger"></i><?php echo h($error); ?>
        </div>
    <?php endif; ?>
    <?php if ($issued): ?>
        <div class="alert alert-warning mb-4" style="border-radius:10px;">
            <strong>Temporary password for <?php echo h($issued['name']); ?>:</strong>
            <code class="fs-5 ms-2 user-select-all"><?php echo h($issued['password']); ?></code>
            <div class="small mt-1"><?php echo h($issued['why'] ?? ''); ?> Shown only once. Give it to the student directly after checking their identity.</div>
        </div>
    <?php endif; ?>

    <nav class="level-tabs" aria-label="Level">
        <?php foreach ($tabs as $key => $label): ?>
            <a href="?level=<?php echo urlencode($key); ?>" class="level-tab text-decoration-none<?php echo $key === $tab ? ' active' : ''; ?>"
               <?php echo $key === $tab ? 'aria-current="page"' : ''; ?>>
                <?php echo h($label); ?>
                <small class="text-level"><?php echo $tab_counts[$key]; ?> student<?php echo $tab_counts[$key] == 1 ? '' : 's'; ?></small>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if ($tab === 'Others'): ?>
    <div class="dashboard-card mb-4" style="height:auto;">
        <div class="card-header-title"><i class="bi bi-person-exclamation"></i>Student accounts without a profile</div>
        <p class="text-muted small">These accounts have no Student ID or programme, so they have no level and can't be enrolled. Delete them, or ask the student to send an account request with their Student ID.</p>
        <?php if ($no_profile): ?>
        <div class="table-responsive">
            <table class="table mb-0">
                <thead class="table-custom-header"><tr><th>Name</th><th>Email</th><th>Created</th></tr></thead>
                <tbody>
                <?php foreach ($no_profile as $u): ?>
                    <tr><td><?php echo h($u['full_name']); ?></td><td><?php echo h($u['email']); ?></td><td><?php echo date('d M Y', strtotime($u['created_at'])); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="empty-state"><i class="bi bi-check2-circle"></i>Every student account has a profile.</div>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="dashboard-card mb-4" style="height:auto;">
        <div class="card-header-title"><i class="bi bi-diagram-3"></i><?php echo h(level_label($tab)); ?> — subjects and lecturers
            <span class="text-muted fw-normal small ms-1"><?php echo $tab_semester ? h($tab_semester['semester_name']) : 'no active semester'; ?></span></div>
        <?php if (!$tab_semester): ?>
            <p class="text-muted small mb-0"><?php echo h(level_label($tab)); ?> has no active semester. Set one on the <a href="manage_semesters.php?level=<?php echo urlencode($tab); ?>">Semesters</a> page.</p>
        <?php elseif (!$structure): ?>
            <p class="text-muted small mb-0">No subjects are running for <?php echo h(level_label($tab)); ?> in <?php echo h($tab_semester['semester_name']); ?> yet. Assign lecturers under <a href="manage_subjects.php">Subjects</a> and enrol students under <a href="manage_enrollments.php?intake=<?php echo urlencode($tab); ?>">Enrolments</a>.</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table mb-0 structure-table">
                <thead class="table-custom-header"><tr><th>Level</th><th>Subject</th><th>Lecturer</th><th class="text-center">Students enrolled</th></tr></thead>
                <tbody>
                <?php foreach ($structure as $i => $row): ?>
                    <tr>
                        <td class="text-muted small"><?php echo $i === 0 ? h(level_label($tab)) : ''; ?></td>
                        <td><strong><?php echo h($row['subject_code']); ?></strong> <?php echo h($row['subject_name']); ?></td>
                        <td><?php echo $row['lecturer'] !== null ? '<i class="bi bi-person-badge me-1 text-muted"></i>' . h($row['lecturer']) : '<span class="badge-status badge-status-risk">No lecturer</span>'; ?></td>
                        <td class="text-center"><a href="manage_enrollments.php?<?php echo h(http_build_query(['intake' => $tab])); ?>"><?php echo (int)$row['enrolled']; ?></a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="row g-4 panels-stack-xl">

    <!-- Add Student Form -->
    <div class="col-md-4">
        <div class="dashboard-card">
            <div class="card-header-title" style="color: #0D7377;">
                <i class="bi bi-person-plus me-1"></i>Register New Student
            </div>
            <form method="POST" class="add-form-grid">
                <?php echo csrf_field(); ?>
                <div class="mb-3">
                    <label class="form-label" for="add_full_name">Full Name</label>
                    <input type="text" name="full_name" id="add_full_name" class="form-control" placeholder="Student's full name" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="add_email">Email Address</label>
                    <input type="email" name="email" id="add_email" class="form-control" placeholder="student@nilai.edu.my" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="add_password">Temporary Password</label>
                    <input type="password" name="password" id="add_password" class="form-control" placeholder="Temporary password" required minlength="<?php echo PASSWORD_MIN_LENGTH; ?>" autocomplete="new-password">
                    <div class="form-text" style="font-size:0.8rem;"><?php echo h(PASSWORD_RULE_TEXT); ?> They change it at first login.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="addStudentIdField">Student ID</label>
                    <input type="text" name="student_id" id="addStudentIdField" class="form-control" placeholder="e.g. n00021960" required>
                    <small class="text-muted d-block mt-1" style="font-size:0.75rem;">
                        Academic level is auto-detected — no need to select it.
                        <span id="addLevelPreview" class="fw-semibold" style="color:#0D7377;"></span>
                    </small>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="add_course">Programme</label>
                    <select name="course" id="add_course" class="form-select" required>
                        <option value="">-- Select programme --</option>
                        <?php render_programme_options(); ?>
                    </select>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="add_year">Year of Study</label>
                    <select name="year_of_study" id="add_year" class="form-select" required>
                        <option value="">-- Select year --</option>
                        <option value="1">Year 1</option>
                        <option value="2">Year 2</option>
                        <option value="3">Year 3</option>
                    </select>
                </div>
                <button type="submit" name="add_student" class="btn btn-primary-custom w-100 py-2 rounded-2">
                    <i class="bi bi-person-plus me-1"></i>Register Student
                </button>
            </form>
        </div>
    </div>

    <!-- Students Table -->
    <div class="col-md-8">
    <div class="dashboard-card p-0 overflow-hidden">
        <div class="p-4 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div class="card-header-title mb-0">
                <i class="bi bi-person-lines-fill text-primary"></i><?php echo h($tabs[$tab]); ?> Students
            </div>
            <!-- Typing filters this page; Enter searches every student of this level. -->
            <form method="GET" style="width: 280px;" role="search">
                <input type="hidden" name="level" value="<?php echo h($tab); ?>">
                <div class="input-group">
                    <span class="input-group-text bg-light border-0" style="color:#94A3B8;"><i class="bi bi-search"></i></span>
                    <input type="search" name="q" id="studentSearch" value="<?php echo h($list['q']); ?>" aria-label="Search students" class="form-control bg-light border-0" placeholder="Search by name, ID, or email..." style="font-size:0.88rem; box-shadow:none;">
                </div>
            </form>
        </div>
        <?php if ($students_total === 0): ?>
            <div class="empty-state p-4 text-center text-muted">
                <?php echo $tab === 'Others' ? 'Students in Others have no profile; see the list above.'
                    : ($list['q'] !== '' ? 'No students match "' . h($list['q']) . '". <a href="manage_students.php?level=' . urlencode($tab) . '">Show all</a>'
                    : 'No ' . h(level_label($tab)) . ' students registered yet.'); ?>
            </div>
        <?php endif; ?>

        <div class="table-responsive">
        <table class="table table-hover mb-0" id="studentTable">
            <thead class="table-custom-header">
                <tr>
                    <th class="ps-4">#</th>
                    <th>Student ID</th>
                    <th>Full Name / Email</th>
                    <th>Course / Level</th>
                    <th>Year</th>
                    <th class="text-center">Subjects</th>
                    <th>Avg Score</th>
                    <th class="text-center">Role</th>
                    <th class="text-center pe-4" style="min-width: 200px;">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php $i = $list['offset'] + 1; while ($row = mysqli_fetch_assoc($students)): ?>
                <tr>
                    <td class="ps-4 text-muted" style="font-size:0.8rem;"><?php echo $i++; ?></td>
                    <td class="fw-bold" style="color:#1A3A5C; font-size:0.85rem;"><?php echo h($row['student_id']); ?></td>
                    <td>
                        <strong class="text-dark d-block"><?php echo h($row['full_name']); ?></strong>
                        <span class="text-muted" style="font-size:0.75rem;"><?php echo h($row['email']); ?></span>
                    </td>
                    <td>
                        <span class="text-dark d-block" style="font-size:0.82rem; font-weight: 500;"><?php echo h($row['course']); ?></span>
                        <span class="text-muted" style="font-size:0.75rem;"><?php echo h(academic_level_label($row['academic_level'])); ?></span>
                    </td>
                    <td><span class="badge" style="background:#F1F5F9; color:#475569;">Year <?php echo $row['year_of_study']; ?></span></td>
                    <td class="text-center fw-medium text-muted"><?php echo $row['subjects_entered']; ?></td>
                    <td>
                        <?php
                        $avg = $row['avg_score'];
                        $badge = status_badge_class(result_status($avg));
                        echo $avg !== null
                            ? '<span class="'.$badge.'">'.number_format($avg,2).'%</span>'
                            : '<span class="'.status_badge_class(null).'">Pending</span>';
                        ?>
                    </td>
                    <td class="text-center">
                        <?php if ($row['is_mentor']): ?>
                            <span class="badge" style="background:#ECFDF5; color:#047857; border:1px solid #A7F3D0;">
                                <i class="bi bi-star-fill me-1"></i>Mentor
                            </span>
                        <?php else: ?>
                            <span class="text-muted" style="font-size:0.82rem; opacity:0.5;">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-center pe-4">
                        <div class="d-flex flex-wrap gap-2 justify-content-center">
                            <!-- View Button -->
                            <a href="view_student.php?id=<?php echo $row['id']; ?>" class="btn btn-action btn-view">
                                <i class="bi bi-eye me-1"></i>View
                            </a>

                            <!-- Edit Button (opens modal) -->
                            <button type="button" class="btn btn-action btn-edit"
                                    data-bs-toggle="modal" data-bs-target="#editModal"
                                    data-id="<?php echo $row['id']; ?>"
                                    data-name="<?php echo h($row['full_name']); ?>"
                                    data-student-id="<?php echo h($row['student_id']); ?>"
                                    data-course="<?php echo h($row['course']); ?>"
                                    data-year="<?php echo (int)$row['year_of_study']; ?>">
                                <i class="bi bi-pencil-square me-1"></i>Edit
                            </button>

                            <!-- Mentor Action (Secure POST) -->
                            <form method="POST" class="d-inline m-0">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="student_id" value="<?php echo $row['id']; ?>">
                                <?php if ($row['is_mentor']): ?>
                                    <input type="hidden" name="action" value="revoke_mentor">
                                    <button type="submit" class="btn btn-action btn-mentor-rev" title="Peer mentors can mentor subjects they scored Excellent in" onclick="return confirm('Remove peer mentor status from this student?');">
                                        <i class="bi bi-star-half me-1"></i>Revoke
                                    </button>
                                <?php else: ?>
                                    <input type="hidden" name="action" value="assign_mentor">
                                    <button type="submit" class="btn btn-action btn-mentor-add" title="Peer mentors can mentor subjects they scored Excellent in" onclick="return confirm('Make this student a peer mentor? They will be offered as a mentor in subjects where they scored Excellent.');">
                                        <i class="bi bi-star me-1"></i>Mentor
                                    </button>
                                <?php endif; ?>
                            </form>

                            <!-- Reset Password (issues a one-time temporary password) -->
                            <form method="POST" class="d-inline m-0">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="student_id" value="<?php echo $row['id']; ?>">
                                <input type="hidden" name="action" value="reset_password">
                                <button type="submit" class="btn btn-action btn-edit" onclick="return confirm('Reset this student's password? A temporary password is emailed to them, and their current password stops working.');">
                                    <i class="bi bi-key me-1"></i>Reset
                                </button>
                            </form>

                            <!-- Delete Action (Secure POST) -->
                            <form method="POST" class="d-inline m-0">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="student_id" value="<?php echo $row['id']; ?>">
                                <input type="hidden" name="action" value="delete_student">
                                <button type="submit" class="btn btn-action btn-delete" onclick="return confirm('⚠️ Delete this student and all their records? This cannot be undone.');">
                                    <i class="bi bi-trash me-1"></i>Delete
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endwhile; ?>
            </tbody>
        </table>
        </div>
        <?php render_pagination($list, $students_total); ?>
    </div>
    </div>

    </div>
    </div>
<?php
// Modals and page scripts: page_end.php prints them after Bootstrap.
ob_start();
?>
<!-- Edit Student Modal -->
<div class="modal fade" id="editModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:12px; border:none;">
            <div class="modal-header" style="background:#F8FAFC; border-bottom:1px solid #E2E8F0; border-radius:12px 12px 0 0;">
                <h5 class="modal-title fw-bold" style="color:#1A3A5C;">
                    <i class="bi bi-pencil-square me-2" style="color:#0D7377;"></i>Edit Student Profile
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <?php echo csrf_field(); ?>
                <div class="modal-body p-4">
                    <input type="hidden" name="edit_id" id="modal_edit_id">
                    <div class="alert py-2 mb-4 d-flex align-items-center gap-2" style="background:#EAF7F8; border:1px solid #BAE6FD; color:#0369A1; font-size:0.85rem;">
                        <i class="bi bi-person-badge fs-5"></i>
                        <div>Editing: <strong id="modal_edit_name"></strong> (<span id="modal_edit_sid"></span>)</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="modal_edit_course" style="color:#1A3A5C; font-weight:600; font-size:0.88rem;">Programme</label>
                        <select name="edit_course" id="modal_edit_course" class="form-select" required style="background:#F8FAFC; border-color:#E2E8F0;">
                            <?php render_programme_options(); ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label" for="modal_edit_year" style="color:#1A3A5C; font-weight:600; font-size:0.88rem;">Year of Study</label>
                        <select name="edit_year_of_study" id="modal_edit_year" class="form-select" required style="background:#F8FAFC; border-color:#E2E8F0;">
                            <option value="1">Year 1</option>
                            <option value="2">Year 2</option>
                            <option value="3">Year 3</option>
                        </select>
                    </div>
                    <small class="text-muted d-block mt-2" style="font-size:0.75rem;">
                        <i class="bi bi-info-circle me-1"></i>Student ID and academic level are fixed once registered and cannot be edited here.
                    </small>
                </div>
                <div class="modal-footer" style="background:#F8FAFC; border-top:1px solid #E2E8F0; border-radius:0 0 12px 12px;">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="edit_student" class="btn btn-primary-custom" style="font-weight:600;">
                        <i class="bi bi-check-lg me-1"></i>Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.getElementById('studentSearch').addEventListener('input', function () {
    const q = this.value.toLowerCase();
    document.querySelectorAll('#studentTable tbody tr').forEach(row => {
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
});

document.getElementById('editModal').addEventListener('show.bs.modal', function (e) {
    const btn = e.relatedTarget;
    document.getElementById('modal_edit_id').value   = btn.dataset.id;
    document.getElementById('modal_edit_name').textContent = btn.dataset.name;
    document.getElementById('modal_edit_sid').textContent  = btn.dataset.studentId;
    document.getElementById('modal_edit_course').value = btn.dataset.course;
    document.getElementById('modal_edit_year').value   = btn.dataset.year;
});

// Cosmetic-only preview of the detected academic level while adding a
// student — the server (academic_level.php) always makes the real decision.
const addStudentIdField = document.getElementById('addStudentIdField');
if (addStudentIdField) {
    addStudentIdField.addEventListener('input', function () {
        const preview = document.getElementById('addLevelPreview');
        const val = this.value.trim().toLowerCase();
        let level = '';
        if (val.startsWith('n0002')) level = 'Diploma';
        else if (val.startsWith('n0003')) level = "Bachelor's Degree";
        else if (val.startsWith('n0004')) level = "Master's";
        else if (val.length > 0) level = 'PhD';
        preview.textContent = level ? ('Detected level: ' + level) : '';
    });
}
</script>
<?php $page_scripts = ob_get_clean(); require '../includes/page_end.php'; ?>

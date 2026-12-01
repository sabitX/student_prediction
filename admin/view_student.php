<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/semester.php';
require '../includes/grading.php';
require '../includes/academic_level.php';
require '../includes/progress.php';

if ($_SESSION['role'] != 'admin') {
    header("Location: ../student/student_dashboard.php");
    exit();
}

$full_name  = $_SESSION['full_name'];
$first_name = explode(' ', trim($full_name))[0];
$initials   = strtoupper(substr($first_name, 0, 1) . substr(explode(' ', trim($full_name))[1] ?? '', 0, 1));

$id = (int)($_GET['id'] ?? 0);

// ── SECURE QUERY: Fetch Student Profile ────────────────────────────────
$stmt_student = mysqli_prepare($conn, "SELECT s.*, c.course_name AS course, c.academic_level, u.full_name, u.email, u.created_at AS account_created, u.last_login_at, u.is_suspended
                                       FROM students s
                                       JOIN courses c ON c.id = s.course_id
                                       JOIN users u ON s.user_id = u.id
                                       WHERE s.id = ?");
mysqli_stmt_bind_param($stmt_student, "i", $id);
mysqli_stmt_execute($stmt_student);
$student = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_student));
mysqli_stmt_close($stmt_student);

if (!$student) {
    header("Location: manage_students.php");
    exit();
}

// ── SECURE QUERY: Fetch Performance & Predictions ──────────────────────
// Every enrolment across all semesters, newest semester first.
$stmt_perf = mysqli_prepare($conn, "SELECT sem.semester_name, sub.subject_name, sub.subject_code,
                                    p.assignment, p.midterm, p.final_exam, p.attendance,
                                    pr.result_status, pr.total_score
                                    FROM student_enrollments e
                                    JOIN semesters sem ON sem.id = e.semester_id
                                    JOIN subjects sub ON e.subject_id = sub.id
                                    LEFT JOIN performance p ON p.enrollment_id = e.id
                                    LEFT JOIN predictions pr ON pr.student_id = e.student_id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
                                    WHERE e.student_id = ?
                                    ORDER BY sem.start_date DESC, sub.subject_code");
mysqli_stmt_bind_param($stmt_perf, "i", $id);
mysqli_stmt_execute($stmt_perf);
$perf_query = mysqli_stmt_get_result($stmt_perf);
$perf_count = mysqli_num_rows($perf_query);

// GPA and CGPA per semester (includes/progress.php).
$history = student_semester_history($conn, $id);
$student_level = level_group_for($student['academic_level']);

// Early warnings sent, mentoring sessions and support requests (newest first).
function view_student_rows($conn, $sql, $id) {
    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}
$warnings = view_student_rows($conn, "SELECT sub.subject_code, sem.semester_name, n.risk_level, n.sent_at FROM early_warning_notices n
    JOIN student_enrollments e ON e.id = n.enrollment_id JOIN subjects sub ON sub.id = e.subject_id JOIN semesters sem ON sem.id = e.semester_id
    WHERE e.student_id = ? ORDER BY n.sent_at DESC LIMIT 10", $id);
$sessions = view_student_rows($conn, "SELECT ms.session_date, ms.status, ms.mentor_name, ms.rating, sub.subject_code FROM mentorship_sessions ms
    JOIN subjects sub ON sub.id = ms.subject_id WHERE ms.mentee_id = ? ORDER BY ms.session_date DESC LIMIT 10", $id);
$supports = view_student_rows($conn, "SELECT reference_no, category, status, created_at FROM support_requests WHERE user_id = ? ORDER BY created_at DESC LIMIT 10", (int)$student['user_id']);
const SUPPORT_CATEGORY_LABELS = ['forgot_password' => 'Forgot password', 'cannot_login' => "Can't sign in", 'other' => 'Other'];

// A password reset started here comes back with its message (manage_students.php).
require '../includes/csrf.php';
require_once '../includes/flash.php';
$flash   = flash_take();
$success = $flash['success'] ?? '';
$issued  = $flash['issued'] ?? null;
?>
<?php
// Shared head, topbar and sidebar (includes/page_start.php); only this
// page's own CSS is here.
$page_title      = 'Student Profile';
$page_h1_shown = true;  // the page header shows the <h1>
$page_own_alerts = true;   // this page places its own messages
$page_styles     = <<<'CSS'
        .container { position: relative; z-index: 100; }

        .page-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 24px; }
        .table > tbody > tr > td { vertical-align: middle; font-size: 0.88rem; color: #334155; padding: 16px 12px; border-color: #F8FAFC; }
        /* Shared rules this page does not use (keeps its original look). */
        .page-header { gap: normal; }
        /* On the grey page background the outline buttons need a white face to stay readable. */
        :root:not([data-bs-theme="dark"]) .profile-actions .btn { background: #FFFFFF; }
        :root:not([data-bs-theme="dark"]) .profile-actions .btn:hover { background: #F1F5F9; }
        .profile-actions .btn-outline-primary { color: #0A5E62; border-color: #0D7377; }
        [data-bs-theme="dark"] .profile-actions .btn-outline-primary { color: #5FD4D8 !important; border-color: #5FD4D8; }
CSS;
require '../includes/page_start.php';
?>

        <div class="page-header">
            <div>
                <h1><i class="bi bi-person-badge me-2"></i>Student Profile</h1>
                <p>Detailed academic record for this student.</p>
            </div>
            <a href="manage_students.php?level=<?php echo urlencode($student_level); ?>" class="btn btn-sm" style="background:#F1F5F9; color:#475569; border:1px solid #E2E8F0; font-weight:600; height:fit-content;">
                <i class="bi bi-arrow-left me-1"></i>Back to Students
            </a>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-ok py-2 mb-4"><i class="bi bi-check-circle-fill me-2"></i><?php echo h($success); ?></div>
        <?php endif; ?>
        <?php if ($issued): ?>
            <div class="alert alert-warning py-2 mb-4">
                <strong>Temporary password for <?php echo h($issued['name']); ?>:</strong>
                <code class="fs-6 ms-1 user-select-all"><?php echo h($issued['password']); ?></code>
                <div class="small mt-1"><?php echo h($issued['why'] ?? ''); ?> Shown only once. Give it to the student directly.</div>
            </div>
        <?php endif; ?>

        <!-- What an admin usually does next with this student -->
        <div class="profile-actions d-flex flex-wrap gap-2 mb-4" role="group" aria-label="Actions for this student">
            <a href="manage_students.php?level=<?php echo urlencode($student_level); ?>&amp;q=<?php echo urlencode($student['student_id']); ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-pencil-square me-1"></i>Edit programme or year</a>
            <a href="enrol_student.php?id=<?php echo (int)$student['id']; ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-journal-plus me-1"></i>Enrolments</a>
            <a href="mailto:<?php echo h($student['email']); ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-envelope me-1"></i>Email student</a>
            <form method="POST" action="manage_students.php" class="d-inline m-0"
                  onsubmit="return confirm('Reset the password for <?php echo h(addslashes($student['full_name'])); ?>? A temporary password will be emailed to them and their current one stops working.');">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="reset_password">
                <input type="hidden" name="student_id" value="<?php echo (int)$student['id']; ?>">
                <input type="hidden" name="return_to" value="view_student">
                <button type="submit" class="btn btn-sm btn-outline-warning"><i class="bi bi-key me-1"></i>Reset password</button>
            </form>
            <form method="POST" action="accounts.php" class="d-inline m-0"
                  onsubmit="return confirm(<?php echo h(json_encode($student['is_suspended'] ? 'Restore access for ' . $student['full_name'] . '?' : 'Suspend ' . $student['full_name'] . '? They are signed out and cannot sign in until restored.')); ?>);">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="user_id" value="<?php echo (int)$student['user_id']; ?>">
                <input type="hidden" name="return_to" value="view_student.php?id=<?php echo (int)$student['id']; ?>">
                <?php if ($student['is_suspended']): ?>
                    <button type="submit" name="suspend" value="0" class="btn btn-sm btn-outline-success"><i class="bi bi-unlock me-1"></i>Restore access</button>
                <?php else: ?>
                    <button type="submit" name="suspend" value="1" class="btn btn-sm btn-outline-danger"><i class="bi bi-slash-circle me-1"></i>Suspend</button>
                <?php endif; ?>
            </form>
        </div>

        <!-- Student Profile Card -->
        <div class="dashboard-card">
            <div class="card-header-title">
                <i class="bi bi-person-vcard text-primary"></i>Profile Information
            </div>
            <div class="row" style="font-size:0.9rem;">
                <div class="col-md-6 mb-3">
                    <span class="text-muted d-block" style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.5px;">Full Name</span>
                    <span class="fw-semibold" style="color:#1A3A5C;"><?php echo h($student['full_name']); ?></span>
                </div>
                <div class="col-md-6 mb-3">
                    <span class="text-muted d-block" style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.5px;">Email</span>
                    <span class="fw-semibold" style="color:#1A3A5C;"><?php echo h($student['email']); ?></span>
                </div>
                <?php // Kept up to date by the student in My Details (student/profile.php). ?>
                <div class="col-md-6 mb-3">
                    <span class="text-muted d-block" style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.5px;">Phone</span>
                    <span class="fw-semibold" style="color:#1A3A5C;"><?php echo ($student['phone'] ?? '') !== '' ? h($student['phone']) : '<span class="text-muted fw-normal">Not given</span>'; ?></span>
                </div>
                <div class="col-md-6 mb-3">
                    <span class="text-muted d-block" style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.5px;">Personal Email</span>
                    <span class="fw-semibold text-break" style="color:#1A3A5C;"><?php echo ($student['personal_email'] ?? '') !== '' ? h($student['personal_email']) : '<span class="text-muted fw-normal">Not given</span>'; ?></span>
                </div>
                <div class="col-md-4 mb-3">
                    <span class="text-muted d-block" style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.5px;">Student ID</span>
                    <span class="fw-semibold" style="color:#1A3A5C;"><?php echo h($student['student_id']); ?></span>
                </div>
                <div class="col-md-4 mb-3">
                    <span class="text-muted d-block" style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.5px;">Course</span>
                    <span class="fw-semibold" style="color:#1A3A5C;"><?php echo h($student['course']); ?></span>
                </div>
                <div class="col-md-4 mb-3">
                    <span class="text-muted d-block" style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.5px;">Academic Level</span>
                    <span class="fw-semibold" style="color:#1A3A5C;"><?php echo h(academic_level_label($student['academic_level'])); ?></span>
                </div>
                <div class="col-md-4 mb-3">
                    <span class="text-muted d-block" style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.5px;">Year of Study</span>
                    <span class="fw-semibold" style="color:#1A3A5C;">Year <?php echo h($student['year_of_study']); ?></span>
                </div>
                <div class="col-md-4 mb-3">
                    <span class="text-muted d-block" style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.5px;">Account</span>
                    <?php echo $student['is_suspended'] ? '<span class="badge bg-danger">Suspended</span>' : '<span class="badge bg-success">Active</span>'; ?>
                    <span class="d-block text-muted small">Created <?php echo date('j M Y', strtotime($student['account_created'])); ?></span>
                </div>
                <div class="col-md-4 mb-3">
                    <span class="text-muted d-block" style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.5px;">Last Sign-in</span>
                    <span class="fw-semibold" style="color:#1A3A5C;"><?php echo $student['last_login_at'] ? date('j M Y, g:i A', strtotime($student['last_login_at'])) : 'Never'; ?></span>
                </div>
            </div>
        </div>

        <?php render_progress_card($history, 'progressChart'); ?>

        <!-- Early warnings, mentoring and support for this student -->
        <div class="row g-4 mb-4">
            <?php foreach ([['Early warnings sent', 'bi-exclamation-triangle', $warnings, 'No early warnings sent.'],
                            ['Mentoring sessions', 'bi-people', $sessions, 'No mentoring sessions booked.'],
                            ['Support requests', 'bi-life-preserver', $supports, 'No support requests.']] as $i => [$title, $icon, $items, $empty]): ?>
            <div class="col-lg-4">
                <div class="dashboard-card h-100 mb-0">
                    <div class="card-header-title"><i class="bi <?php echo $icon; ?>"></i><?php echo h($title); ?></div>
                    <?php if (!$items): ?>
                        <p class="text-muted small mb-0"><?php echo h($empty); ?></p>
                    <?php else: ?>
                    <ul class="list-unstyled small mb-0">
                        <?php foreach ($items as $r): ?>
                        <li class="py-1 border-bottom">
                            <?php if ($i === 0): ?>
                                <strong><?php echo h($r['subject_code']); ?></strong> · <?php echo $r['risk_level'] === 'critical' ? 'Critical' : 'Warning'; ?>
                                <span class="d-block text-muted"><?php echo h($r['semester_name']); ?> · <?php echo date('j M Y', strtotime($r['sent_at'])); ?></span>
                            <?php elseif ($i === 1): ?>
                                <strong><?php echo h($r['subject_code']); ?></strong> with <?php echo h($r['mentor_name'] ?? ''); ?> · <?php echo h($r['status']); ?><?php echo $r['rating'] ? ' · rated ' . (int)$r['rating'] . '/5' : ''; ?>
                                <span class="d-block text-muted"><?php echo date('j M Y, g:i A', strtotime($r['session_date'])); ?></span>
                            <?php else: ?>
                                <a href="support_requests.php"><?php echo h($r['reference_no']); ?></a> · <?php echo h(SUPPORT_CATEGORY_LABELS[$r['category']] ?? $r['category']); ?> · <?php echo h($r['status']); ?>
                                <span class="d-block text-muted"><?php echo date('j M Y', strtotime($r['created_at'])); ?></span>
                            <?php endif; ?>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- Performance & Predictions -->
        <div class="dashboard-card p-0 overflow-hidden">
            <div class="p-4 border-bottom">
                <div class="card-header-title mb-0">
                    <i class="bi bi-clipboard-data text-primary"></i>Subjects and Results
                </div>
            </div>

            <?php if ($perf_count > 0): ?>
            <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-custom-header">
                    <tr>
                        <th class="ps-4">Semester</th>
                        <th>Subject</th>
                        <th class="text-center">Assignment</th>
                        <th class="text-center">Midterm</th>
                        <th class="text-center">Final Exam</th>
                        <th class="text-center">Attendance</th>
                        <th class="text-center">Total Score</th>
                        <th class="text-center pe-4">Result</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($row = mysqli_fetch_assoc($perf_query)):
                        // No result yet: marks still missing, so nothing to show.
                        $status = $row['result_status'] ?? 'Not marked';
                        $badge = status_badge_class($status);
                    ?>
                    <tr>
                        <td class="ps-4 small text-muted"><?php echo h($row['semester_name']); ?></td>
                        <td>
                            <strong style="color:#1A3A5C;"><?php echo h($row['subject_code']); ?></strong><br>
                            <span class="text-muted" style="font-size:0.8rem;"><?php echo h($row['subject_name']); ?></span>
                        </td>
                        <?php foreach (['assignment', 'midterm', 'final_exam', 'attendance'] as $mk): ?>
                            <td class="text-center"><?php echo $row[$mk] === null ? '—' : h($row[$mk]) . '%'; ?></td>
                        <?php endforeach; ?>
                        <td class="text-center fw-bold" style="color:#1A3A5C;"><?php echo $row['total_score'] !== null ? h($row['total_score']) . '%' : '—'; ?></td>
                        <td class="text-center pe-4">
                            <span class="<?php echo $badge; ?>"><?php echo h($status); ?></span>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <i class="bi bi-clipboard-x"></i>
                <p class="mb-0">Not enrolled in any subjects yet. Use Enrolments to add subjects.</p>
            </div>
            <?php endif; ?>
        </div>

<?php
$page_scripts = ($progress_script = progress_chart_script($history, 'progressChart'))
    ? '<script src="../assets/vendor/chartjs/chart.umd.min.js"></script>' . $progress_script : '';
require '../includes/page_end.php';
?>

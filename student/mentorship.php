<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';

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
$student       = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_student));
if (!$student) {
    require '../includes/no_student_profile.php';
    exit();
}
$student_db_id = $student['id'];
mysqli_stmt_close($stmt_student);

require '../includes/mentorship.php';
require_once '../includes/lecturer_tools.php';

// The current semester of this student's level (each level has its own intake).
$my_semester     = student_active_semester($conn, $student_db_id);
$semester_id     = $my_semester ? $my_semester['id'] : 0;
$active_semester = h($my_semester ? $my_semester['semester_name'] : 'No current intake');
require_once '../includes/flash.php';
$flash_data   = flash_take();
$book_error   = '';
$book_success = $flash_data['book_success'] ?? '';
// Result of a cancel (a booking has its own banner).
$flash        = $book_success === '' ? ($flash_data['success'] ?? '') : '';

// ── SECURE INSERT: Book a Session (fully validated server-side) ─────────
if (isset($_POST['book_session'])) {
    $mentor_id  = (int)($_POST['mentor_id'] ?? 0);
    $subject_id = (int)($_POST['subject_id'] ?? 0);
    $notes      = trim(post_string('meeting_notes'));
    [$when, $date_error] = parse_session_datetime(post_string('session_date'));
    $mentor = valid_mentor_for_subject($conn, $mentor_id, $subject_id, (int)$user_id, $semester_id);

    // Help is only for subjects this student takes this semester.
    $stmt_enr = mysqli_prepare($conn, "SELECT 1 FROM student_enrollments e JOIN subjects sub ON sub.id = e.subject_id
                                       WHERE e.student_id = ? AND e.subject_id = ? AND e.semester_id = ? AND sub.is_archived = 0");
    mysqli_stmt_bind_param($stmt_enr, "iii", $student_db_id, $subject_id, $semester_id);
    mysqli_stmt_execute($stmt_enr);
    $is_enrolled = mysqli_num_rows(mysqli_stmt_get_result($stmt_enr)) > 0;
    mysqli_stmt_close($stmt_enr);

    if (!csrf_verify()) {
        $book_error = "Your session expired. Please try again.";
    } elseif (!$is_enrolled) {
        $book_error = "You can only book help for subjects you're enrolled in this semester.";
    } elseif (!$mentor) {
        $book_error = "That mentor isn't available for this subject.";
    } elseif (!$when) {
        $book_error = $date_error;
    } elseif (mb_strlen($notes) > SESSION_NOTES_MAX) {
        $book_error = "Notes can be at most " . SESSION_NOTES_MAX . " characters.";
    } elseif (!within_office_hours($mentor_hours = office_hours($conn, $mentor_id), $when)) {
        $book_error = "{$mentor['full_name']} only takes sessions in their office hours: " . office_hours_text($mentor_hours) . ". Please pick a time inside them.";
    } elseif (mentor_has_clash($conn, $mentor_id, $when)) {
        $book_error = "{$mentor['full_name']} already has a session booked near that time. Please pick another time.";
    } else {
        // One open request per mentor + subject at a time.
        $stmt_dupe = mysqli_prepare($conn, "SELECT 1 FROM mentorship_sessions
                                            WHERE mentee_id = ? AND mentor_id = ? AND subject_id = ? AND status IN ('Pending','Approved')");
        mysqli_stmt_bind_param($stmt_dupe, "iii", $student_db_id, $mentor_id, $subject_id);
        mysqli_stmt_execute($stmt_dupe);
        $has_open = mysqli_num_rows(mysqli_stmt_get_result($stmt_dupe)) > 0;
        mysqli_stmt_close($stmt_dupe);

        if ($has_open) {
            $book_error = "You already have an open request with {$mentor['full_name']} for this subject.";
        } else {
            $session_date = $when->format('Y-m-d H:i:s');
            $status       = 'Pending';
            $stmt_book = mysqli_prepare($conn, "INSERT INTO mentorship_sessions
                                                (mentee_id, mentor_id, mentor_name, subject_id, session_date, meeting_notes, status)
                                                VALUES (?, ?, ?, ?, ?, ?, ?)");
            mysqli_stmt_bind_param($stmt_book, "iisisss", $student_db_id, $mentor_id, $mentor['full_name'], $subject_id, $session_date, $notes, $status);
            mysqli_stmt_execute($stmt_book);
            $new_session_id = mysqli_insert_id($conn);
            mysqli_stmt_close($stmt_book);

            // Lecturers answer requests on their dashboard.
            $stmt_code = mysqli_prepare($conn, "SELECT subject_code FROM subjects WHERE id = ?");
            mysqli_stmt_bind_param($stmt_code, "i", $subject_id);
            mysqli_stmt_execute($stmt_code);
            $book_code = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_code))['subject_code'] ?? '';
            mysqli_stmt_close($stmt_code);
            notify($conn, $mentor_id, 'mentoring', "New mentoring request ($book_code)",
                "{$student['full_name']} ({$student['student_id']}) asked for a session on " . $when->format('D j M Y, g:i A') . "."
                . ($notes !== '' ? " Note: " . mb_substr($notes, 0, 140) : ''),
                $mentor['mentor_type'] === 'Lecturer' ? 'lecturer/mentoring.php' : 'student/mentorship.php',
                "ms:$new_session_id");
            $book_success = "Session request sent to {$mentor['full_name']}. You'll see the status below once they respond.";
        }
    }
}

// ── Cancel one of my own sessions ──────────────────────────────────────
if (isset($_POST['cancel_session']) && csrf_verify()) {
    $sid = (int)$_POST['sid'];
    $stmt_cancel = mysqli_prepare($conn, "UPDATE mentorship_sessions SET status = 'Cancelled'
                                          WHERE session_id = ? AND mentee_id = ? AND status IN ('Pending','Approved')");
    mysqli_stmt_bind_param($stmt_cancel, "ii", $sid, $student_db_id);
    mysqli_stmt_execute($stmt_cancel);
    $cancelled = mysqli_stmt_affected_rows($stmt_cancel) > 0;
    $flash = $cancelled ? "Session cancelled." : "That session can no longer be cancelled.";
    mysqli_stmt_close($stmt_cancel);

    if ($cancelled) {
        $stmt_ms = mysqli_prepare($conn, "SELECT ms.mentor_id, ms.session_date, sub.subject_code, u.role AS mentor_role
                                          FROM mentorship_sessions ms JOIN subjects sub ON sub.id = ms.subject_id
                                          LEFT JOIN users u ON u.id = ms.mentor_id WHERE ms.session_id = ?");
        mysqli_stmt_bind_param($stmt_ms, "i", $sid);
        mysqli_stmt_execute($stmt_ms);
        $ms = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_ms));
        mysqli_stmt_close($stmt_ms);
        if ($ms && $ms['mentor_id']) {
            notify($conn, $ms['mentor_id'], 'mentoring', "Mentoring session cancelled ({$ms['subject_code']})",
                "{$student['full_name']} cancelled their session on " . date('D j M Y, g:i A', strtotime($ms['session_date'])) . ".",
                $ms['mentor_role'] === 'lecturer' ? 'lecturer/mentoring.php' : 'student/mentorship.php',
                "ms:$sid");
        }
    }
}

// ── Rate a completed session (includes/mentorship.php) ──────────────────
if (isset($_POST['rate_session'])) {
    if (!csrf_verify()) {
        $book_error = "Your session expired. Please try again.";
    } else {
        [$ok, $msg] = student_session_feedback($conn, $student_db_id, (int)($_POST['sid'] ?? 0), $_POST['rating'] ?? '', post_string('feedback'));
        if ($ok) {
            $flash = $msg;
        } else {
            $book_error = $msg;
        }
    }
}

// Successful booking / cancel / rating → redirect so refresh can't repeat it.
if ($book_success !== '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    redirect_after_success($book_success, $book_error, ['book_success' => $book_success]);
}
redirect_after_success($flash, $book_error);

// ── Subjects I can get help with: my enrolled, active subjects ─────────
$stmt_subs = mysqli_prepare($conn, "SELECT sub.* FROM student_enrollments e JOIN subjects sub ON sub.id = e.subject_id
                                    WHERE e.student_id = ? AND e.semester_id = ? AND sub.is_archived = 0
                                    ORDER BY sub.subject_name");
mysqli_stmt_bind_param($stmt_subs, "ii", $student_db_id, $semester_id);
mysqli_stmt_execute($stmt_subs);
$subjects = mysqli_fetch_all(mysqli_stmt_get_result($stmt_subs), MYSQLI_ASSOC);
mysqli_stmt_close($stmt_subs);

// ── SEARCH MENTORS (every lecturer; the subject's lecturer recommended) ──
$mentors     = [];
$search_done = false;
$search_subject = isset($_GET['search_subject']) ? (int)$_GET['search_subject'] : 0;
// Only the student's own enrolled subjects.
$enrolled_ids = array_map('intval', array_column($subjects, 'id'));
if (!in_array($search_subject, $enrolled_ids, true)) {
    $search_subject = 0;
}

if ($search_subject > 0) {
    $search_done = true;
    $mentors = find_mentors($conn, $search_subject, (int)$user_id, $semester_id);
    $search_code = '';
    foreach ($subjects as $sub) {
        if ((int)$sub['id'] === $search_subject) $search_code = $sub['subject_code'];
    }
}

// ── SECURE QUERY: My Sessions (as mentee) ─────────────────────────────
// LEFT JOIN + stored mentor_name so sessions survive a mentor's account
// being deleted.
$stmt_sess = mysqli_prepare($conn, "SELECT ms.*, sub.subject_name, sub.subject_code,
                                     COALESCE(u.full_name, ms.mentor_name, 'Former mentor') as mentor_name,
                                     u.email as mentor_email
                                     FROM mentorship_sessions ms
                                     JOIN subjects sub ON ms.subject_id = sub.id
                                     LEFT JOIN users u ON ms.mentor_id = u.id
                                     WHERE ms.mentee_id = ?
                                     ORDER BY ms.created_at DESC");
mysqli_stmt_bind_param($stmt_sess, "i", $student_db_id);
mysqli_stmt_execute($stmt_sess);
$my_sessions = mysqli_stmt_get_result($stmt_sess);

mysqli_stmt_close($stmt_sess);

// ── Subjects to get help with: failed or below the pass mark (final
// result in), or an early warning before the final exam. The same list as
// the dashboard's, worded for whether the final is marked yet
// (includes/student_help.php).
require '../includes/early_warning.php';
require '../includes/student_help.php';
$attention = student_attention($conn, $student_db_id, $semester_id);
?>
<?php
// Shared head, topbar and sidebar (includes/page_start.php); only this
// page's own CSS is here.
$page_title      = 'Mentorship';
$page_own_alerts = true;   // this page places its own messages
$page_styles     = <<<'CSS'
        .container { position: relative; z-index: 100; }

        /* ── Dashboard Cards & Tables ───────────────────────────────────── */
        .dashboard-card {
            background: #fff;
            border-radius: 12px;
            padding: 24px;
            box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border);
            margin-bottom: 24px;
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

        /* ── Mentor Cards ───────────────────────────────────────────────── */
        .mentor-card {
            border-radius: 12px;
            border: 1px solid #E2E8F0;
            padding: 24px 20px;
            text-align: center;
            transition: all 0.25s ease;
            background: #F8FAFC;
        }
        /* The lecturer who teaches the searched subject. */
        .mentor-card.is-recommended { border: 2px solid #0D7377; }
        .mentor-recommended { background: #0D7377; color: #FFFFFF; border: 1px solid #0D7377; white-space: normal; line-height: 1.35; }
        [data-bs-theme="dark"] .mentor-card.is-recommended { border-color: #3CC8CD !important; }
        [data-bs-theme="dark"] .mentor-recommended { background: #0D7377 !important; color: #FFFFFF !important; border-color: #3CC8CD !important; }
        .mentor-card:hover {
            border-color: #0D7377;
            box-shadow: 0 8px 30px rgba(13,115,119,0.12);
            transform: translateY(-3px);
            background: #fff;
        }
        .mentor-avatar {
            width: 64px;
            height: 64px;
            border-radius: 50%;
            background: #1A3A5C;
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.6rem;
            font-weight: 700;
            margin: 0 auto 14px;
        }

        /* ── Forms & Badges ─────────────────────────────────────────────── */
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

        .btn-primary-custom {
            background: #0D7377;
            border: 2px solid #0D7377;
            color: #fff;
            font-weight: 600;
            transition: all 0.2s;
        }

        /* .session-badge-*, .rating-text-stars, .star-input, .mentor-notes: app.css */
        /* Shared rules this page does not use (keeps its original look). */
        .form-label { font-weight: 400; }
        .table > tbody > tr > td { vertical-align: inherit; font-size: inherit; color: var(--bs-table-color-state, var(--bs-table-color-type, var(--bs-table-color))); padding: .5rem .5rem; border-color: inherit; }
CSS;
require '../includes/page_start.php';
?>
    <div class="container mb-5" style="max-width:100%; margin-left:0;">

    <?php if ($attention): ?>
    <!-- Subjects to get help with (includes/student_help.php) -->
    <section class="mb-4" aria-label="Subjects to get help with">
        <?php render_student_attention($attention, 'mentorship.php', true); ?>
    </section>
    <?php endif; ?>

    <?php if ($book_error || $flash): ?>
    <div class="alert py-3 mb-4 <?php echo $book_error ? 'alert-danger' : 'alert-info'; ?>" style="border-radius:10px; font-size:0.9rem;">
        <?php echo h($book_error ?: $flash); ?>
    </div>
    <?php endif; ?>

    <?php if ($book_success !== ''): ?>
    <div class="alert py-3 d-flex align-items-center gap-3 mb-4" style="background:#F0FDF4; border:1px solid #BBF7D0; color:#166534; border-radius:10px;">
        <i class="bi bi-check-circle-fill fs-5 text-success"></i>
        <div style="font-size: 0.9rem;"><?php echo h($book_success); ?></div>
        <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <!-- Page Header -->
    <div class="mb-4">
        <h4 class="fw-bold mb-1" style="color:#1A3A5C;">
            <i class="bi bi-person-video2 me-2 text-primary"></i>1-on-1 Mentorship
        </h4>
        <p class="text-muted mb-0" style="font-size:0.88rem;">
            Book a private session with any lecturer. The lecturer who teaches your subject is marked Recommended.
        </p>
    </div>

    <div class="row g-4">

        <!-- Left: Main Content -->
        <div class="col-md-8">

            <!-- Search for Lecturer ("Book help" buttons land here) -->
            <div class="dashboard-card" id="find-mentor" style="scroll-margin-top: 76px;">
                <div class="card-header-title">
                    <i class="bi bi-search text-primary"></i>Find a Mentor
                </div>

                <form method="GET" class="row g-3 align-items-end mb-4">
                    <div class="col-md-8">
                        <label class="form-label fw-semibold" for="search_subject">Subject you need help with</label>
                        <select name="search_subject" id="search_subject" class="form-select">
                            <option value="">-- Select a subject --</option>
                            <?php foreach ($subjects as $sub): ?>
                                <option value="<?php echo $sub['id']; ?>"
                                    <?php echo $search_subject == $sub['id'] ? 'selected' : ''; ?>>
                                    <?php echo h($sub['subject_code']); ?> — <?php echo h($sub['subject_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <button type="submit" class="btn btn-primary-custom w-100 py-2 rounded-2">
                            <i class="bi bi-search me-1"></i>Search
                        </button>
                    </div>
                </form>

                <!-- Lecturer Results -->
                <?php if (!$subjects): ?>
                    <p class="text-muted small mb-0">You aren't enrolled in any active subjects this semester.</p>
                <?php endif; ?>
                <?php if ($search_done): ?>
                    <?php if (count($mentors) > 0): ?>
                    <p class="border-top pt-3 mb-3" style="font-size:0.85rem; color:#55606B;">
                        You can book any lecturer for help with <?php echo h($search_code); ?>.
                        <?php echo array_sum(array_column($mentors, 'recommended')) > 0
                            ? 'The one who teaches it is <strong>Recommended</strong>.'
                            : 'No lecturer is assigned to teach it this semester yet.'; ?>
                    </p>
                    <div class="row g-3">
                        <?php foreach ($mentors as $mentor): ?>
                        <div class="col-md-4">
                            <div class="mentor-card<?php echo $mentor['recommended'] ? ' is-recommended' : ''; ?>">
                                <div class="mentor-avatar">
                                    <?php echo strtoupper(substr($mentor['full_name'], 0, 1)); ?>
                                </div>
                                <h6 class="fw-bold mb-1" style="color:#1A3A5C;"><?php echo h($mentor['full_name']); ?></h6>
                                <p class="text-muted mb-2" style="font-size:0.75rem;">
                                    <i class="bi bi-envelope me-1"></i><?php echo h($mentor['email']); ?>
                                </p>
                                <?php if ($mentor['recommended']): ?>
                                <span class="badge mb-3 mentor-recommended" title="Teaches <?php echo h($search_code); ?> this semester">
                                    <i class="bi bi-star-fill me-1"></i>Recommended · teaches <?php echo h($search_code); ?>
                                </span>
                                <?php else: ?>
                                <span class="badge mb-3" style="background:#E0F4F4; color:#0D7377; border:1px solid #99F6E4;">
                                    <i class="bi bi-person-badge me-1"></i>Lecturer
                                </span>
                                <?php endif; ?>
                                <div>
                                    <button class="btn btn-primary-custom btn-sm w-100 rounded-2"
                                            data-bs-toggle="modal"
                                            data-bs-target="#bookModal"
                                            data-mentor-id="<?php echo $mentor['id']; ?>"
                                            data-mentor-name="<?php echo h($mentor['full_name']); ?>"
                                            data-subject-id="<?php echo $search_subject; ?>">
                                        <i class="bi bi-calendar-plus me-1"></i>Request Session
                                    </button>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <div class="text-center py-4 border-top pt-4 text-muted">
                        <i class="bi bi-person-x" style="font-size:2.5rem; opacity:0.3;"></i>
                        <p class="mt-2 mb-0" style="font-size:0.9rem;">No lecturers are available to book yet.</p>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <!-- My Session History -->
            <div class="dashboard-card p-0 overflow-hidden" id="history" style="scroll-margin-top: 76px;">
                <div class="p-4 border-bottom">
                    <div class="card-header-title mb-0">
                        <i class="bi bi-clock-history text-primary"></i>My Session Requests
                    </div>
                </div>

                <?php if (mysqli_num_rows($my_sessions) > 0): ?>
                <div class="table-responsive">
                <table class="table table-hover mb-0 align-middle" style="font-size:0.85rem;">
                    <thead class="table-custom-header">
                        <tr>
                            <th class="ps-4">Mentor</th>
                            <th>Subject</th>
                            <th>Date & Time</th>
                            <th>Notes</th>
                            <th class="text-center pe-4">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($sess = mysqli_fetch_assoc($my_sessions)):
                            $sc = strtolower($sess['status']);
                        ?>
                        <tr>
                            <td class="ps-4">
                                <strong style="color:#1A3A5C;"><?php echo h($sess['mentor_name']); ?></strong><br>
                                <span class="text-muted" style="font-size:0.75rem;"><?php echo h($sess['mentor_email'] ?? ''); ?></span>
                            </td>
                            <td style="color:#334155;">
                                <strong><?php echo h($sess['subject_code']); ?></strong><br>
                                <span class="text-muted" style="font-size:0.75rem;"><?php echo h($sess['subject_name']); ?></span>
                            </td>
                            <td style="color:#334155;">
                                <i class="bi bi-calendar2-event me-1 text-muted"></i><?php echo date('d M Y', strtotime($sess['session_date'])); ?><br>
                                <i class="bi bi-clock me-1 text-muted"></i><?php echo date('h:i A', strtotime($sess['session_date'])); ?>
                            </td>
                            <td style="max-width:240px; font-size:0.8rem; color:#64748B;">
                                <?php if ($sess['mentor_notes']): ?>
                                    <span class="d-block text-break"><?php echo $sess['meeting_notes'] ? '<strong>You asked:</strong> ' . h($sess['meeting_notes']) : ''; ?></span>
                                    <div class="mentor-notes mt-1">
                                        <strong><i class="bi bi-journal-text me-1"></i>Notes from <?php echo h($sess['mentor_name']); ?></strong>
                                        <span class="d-block text-break" style="white-space:pre-line;"><?php echo h($sess['mentor_notes']); ?></span>
                                    </div>
                                <?php else: ?>
                                    <span class="text-break"><?php echo $sess['meeting_notes'] ? h($sess['meeting_notes']) : '—'; ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center pe-4">
                                <span class="session-badge session-badge-<?php echo $sc; ?>">
                                    <?php echo h($sess['status']); ?>
                                </span>
                                <?php if ($sess['status'] === 'Approved' && strtotime($sess['session_date']) > time()): ?>
                                    <a href="session_ics.php?sid=<?php echo (int)$sess['session_id']; ?>" class="d-block mt-1" style="font-size:0.75rem;" title="Download a calendar file for Google Calendar, Outlook or your phone">
                                        <i class="bi bi-calendar-plus me-1"></i>Add to calendar
                                    </a>
                                <?php endif; ?>
                                <?php if ($sess['status'] === 'Completed'): ?>
                                    <?php if ($sess['rating'] !== null): ?>
                                        <div class="mt-1"><?php echo rating_stars_html($sess['rating']); ?></div>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-link btn-sm p-0 mt-1 d-block mx-auto" style="font-size:0.75rem;" data-bs-toggle="modal" data-bs-target="#rateModal"
                                            data-sid="<?php echo (int)$sess['session_id']; ?>" data-rating="<?php echo (int)$sess['rating']; ?>"
                                            data-feedback="<?php echo h($sess['feedback'] ?? ''); ?>"
                                            data-title="<?php echo h($sess['mentor_name'] . ' · ' . $sess['subject_code'] . ' · ' . date('d M Y', strtotime($sess['session_date']))); ?>">
                                        <?php echo $sess['rating'] === null ? '<i class="bi bi-star me-1"></i>Rate this session' : 'Change rating'; ?>
                                    </button>
                                <?php endif; ?>
                                <?php if (in_array($sess['status'], ['Pending', 'Approved'], true)): ?>
                                    <form method="POST" class="mt-1" onsubmit="return confirm('Cancel this session?');">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="sid" value="<?php echo (int)$sess['session_id']; ?>">
                                        <button type="submit" name="cancel_session" class="btn btn-link btn-sm text-danger p-0" style="font-size:0.75rem;">Cancel</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
                </div>
                <?php else: ?>
                <div class="text-center py-5 text-muted">
                    <i class="bi bi-calendar2-x" style="font-size:2.5rem; opacity:0.3;"></i>
                    <p class="mt-3 mb-1" style="font-size:0.95rem; font-weight:500;">No sessions requested yet.</p>
                    <small>Search for a lecturer above to book your first session.</small>
                </div>
                <?php endif; ?>
            </div>

        </div>

        <!-- Right: Profile + Info -->
        <div class="col-md-4">

            <!-- My Profile -->
            <div class="dashboard-card">
                <div class="card-header-title">
                    <i class="bi bi-person-badge text-primary"></i>My Profile
                </div>
                <div class="d-flex flex-column gap-2" style="font-size:0.88rem; color:#475569;">
                    <div class="d-flex justify-content-between border-bottom pb-2">
                        <span class="text-muted">Name</span>
                        <span class="fw-semibold" style="color:#1A3A5C; text-align:right; max-width:60%;"><?php echo h($student['full_name']); ?></span>
                    </div>
                    <div class="d-flex justify-content-between border-bottom pb-2 pt-1">
                        <span class="text-muted">Student ID</span>
                        <span class="fw-semibold" style="color:#1A3A5C;"><?php echo h($student['student_id']); ?></span>
                    </div>
                    <div class="d-flex justify-content-between border-bottom pb-2 pt-1">
                        <span class="text-muted">Programme</span>
                        <span class="fw-semibold text-end" style="color:#1A3A5C; max-width:50%;"><?php echo h($student['course']); ?></span>
                    </div>
                    <div class="d-flex justify-content-between pt-1">
                        <span class="text-muted">Year of Study</span>
                        <span class="fw-semibold" style="color:#1A3A5C;">Year <?php echo h($student['year_of_study']); ?></span>
                    </div>
                </div>
            </div>

            <!-- How It Works -->
            <div class="dashboard-card">
                <div class="card-header-title">
                    <i class="bi bi-info-circle text-primary"></i>How It Works
                </div>
                <div class="d-flex gap-3 mb-3">
                    <div class="fw-bold fs-5" style="color:#0D7377;">1.</div>
                    <div style="font-size:0.85rem; color:#475569; padding-top:4px;">Select the subject you need help with. Every lecturer is listed; the one who teaches it is Recommended.</div>
                </div>
                <div class="d-flex gap-3 mb-3">
                    <div class="fw-bold fs-5" style="color:#0D7377;">2.</div>
                    <div style="font-size:0.85rem; color:#475569; padding-top:4px;">Click "Request Session", pick a date and time, and write a brief note.</div>
                </div>
                <div class="d-flex gap-3 mb-3">
                    <div class="fw-bold fs-5" style="color:#0D7377;">3.</div>
                    <div style="font-size:0.85rem; color:#475569; padding-top:4px;">Your lecturer will approve, reschedule or decline the request. You can cancel it at any time before it happens.</div>
                </div>
                <div class="d-flex gap-3">
                    <div class="fw-bold fs-5" style="color:#0D7377;">4.</div>
                    <div style="font-size:0.85rem; color:#475569; padding-top:4px;">Attend your session. Afterwards, read your lecturer's notes here and rate how it went.</div>
                </div>
            </div>

        </div>
    </div>
    </div>
<?php
// Modals and page scripts: page_end.php prints them after Bootstrap.
ob_start();
?>
<!-- Book Session Modal -->
<div class="modal fade" id="bookModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:12px; border:none;">
            <div class="modal-header" style="background:#F8FAFC; border-bottom:1px solid #E2E8F0; border-radius:12px 12px 0 0;">
                <h5 class="modal-title fw-bold" style="color:#1A3A5C;">
                    <i class="bi bi-calendar-plus me-2 text-primary"></i>Request a Session
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="mentor_id" id="modal_mentor_id">
                <input type="hidden" name="subject_id" id="modal_subject_id">
                <div class="modal-body p-4">
                    <div class="alert py-2 mb-4 d-flex align-items-center gap-2" style="background:#EAF4FB; border:1px solid #BAE6FD; color:#0369A1; font-size:0.85rem;">
                        <i class="bi bi-person-badge fs-5"></i>
                        <div>Requesting session with: <strong id="modal_mentor_name"></strong></div>
                    </div>
                    <div class="mb-4">
                        <label class="form-label fw-semibold" for="session_date" style="color:#1A3A5C;">Preferred Date & Time</label>
                        <input type="datetime-local" name="session_date" id="session_date" class="form-control"
                               required min="<?php echo date('Y-m-d\TH:i'); ?>" max="<?php echo date('Y-m-d\TH:i', strtotime('+' . SESSION_MAX_DAYS_AHEAD . ' days')); ?>" style="background:#F8FAFC; border-color:#E2E8F0;">
                    </div>
                    <div class="mb-2">
                        <label class="form-label fw-semibold" for="meeting_notes" style="color:#1A3A5C;">What do you need help with?</label>
                        <textarea name="meeting_notes" id="meeting_notes" class="form-control" rows="3"
                                  placeholder="e.g. I need help understanding SQL Joins before my final exam."
                                  maxlength="<?php echo SESSION_NOTES_MAX; ?>" style="background:#F8FAFC; border-color:#E2E8F0; resize:none;"></textarea>
                        <small class="text-muted mt-1 d-block" style="font-size:0.75rem;">Optional but recommended. Max 500 characters.</small>
                    </div>
                </div>
                <div class="modal-footer" style="background:#F8FAFC; border-top:1px solid #E2E8F0; border-radius:0 0 12px 12px;">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="book_session" class="btn btn-primary-custom px-4">
                        <i class="bi bi-send me-2"></i>Send Request
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Rate a completed session -->
<div class="modal fade" id="rateModal" tabindex="-1" aria-labelledby="rateModalTitle">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:12px; border:none;">
            <div class="modal-header" style="background:#F8FAFC; border-bottom:1px solid #E2E8F0; border-radius:12px 12px 0 0;">
                <h5 class="modal-title fw-bold" id="rateModalTitle" style="color:#1A3A5C;">
                    <i class="bi bi-star me-2 text-primary"></i>Rate this session
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="sid" id="rate_sid">
                <div class="modal-body p-4">
                    <p class="small text-muted mb-3" id="rate_title"></p>
                    <fieldset class="mb-3">
                        <legend class="form-label fw-semibold mb-1" style="font-size:0.88rem; color:#1A3A5C;">How helpful was it?</legend>
                        <div class="star-input">
                            <?php for ($star = 5; $star >= 1; $star--): ?>
                                <input type="radio" name="rating" id="rate_<?php echo $star; ?>" value="<?php echo $star; ?>" required>
                                <label for="rate_<?php echo $star; ?>" class="star-text-label" title="<?php echo $star; ?> of 5"><i class="bi bi-star-fill star-text-icon" aria-hidden="true"></i><span class="visually-hidden"><?php echo $star; ?> star<?php echo $star === 1 ? '' : 's'; ?></span></label>
                            <?php endfor; ?>
                        </div>
                        <small class="text-muted d-block" style="font-size:0.75rem;">1 = not helpful, 5 = very helpful.</small>
                    </fieldset>
                    <label class="form-label fw-semibold" for="rate_feedback" style="color:#1A3A5C;">Anything to add? <span class="text-muted fw-normal">(optional)</span></label>
                    <textarea name="feedback" id="rate_feedback" class="form-control" rows="3" maxlength="<?php echo FEEDBACK_MAX; ?>"
                              placeholder="e.g. The worked examples helped. More practice questions would be great." style="resize:none;"></textarea>
                    <small class="text-muted mt-1 d-block" style="font-size:0.75rem;">Your lecturer sees your rating and comment.</small>
                </div>
                <div class="modal-footer" style="background:#F8FAFC; border-top:1px solid #E2E8F0; border-radius:0 0 12px 12px;">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="rate_session" class="btn btn-primary-custom px-4"><i class="bi bi-send me-2"></i>Send feedback</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.getElementById('rateModal').addEventListener('show.bs.modal', function (e) {
    const d = e.relatedTarget.dataset;
    document.getElementById('rate_sid').value = d.sid;
    document.getElementById('rate_title').textContent = d.title;
    document.getElementById('rate_feedback').value = d.feedback;
    document.querySelectorAll('#rateModal input[name="rating"]').forEach(r => { r.checked = r.value === d.rating; });
});
document.getElementById('bookModal').addEventListener('show.bs.modal', function (e) {
    const btn = e.relatedTarget;
    document.getElementById('modal_mentor_id').value      = btn.dataset.mentorId;
    document.getElementById('modal_subject_id').value     = btn.dataset.subjectId;
    document.getElementById('modal_mentor_name').textContent = btn.dataset.mentorName;
});
</script>
<?php $page_scripts = ob_get_clean(); require '../includes/page_end.php'; ?>

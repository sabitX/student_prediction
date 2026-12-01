<?php
// ── Mentoring: a lecturer's session requests, upcoming and completed
// sessions, and weekly office hours (students can only book inside them
// once any are set). Moved here from the dashboard.
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';
require '../includes/mentorship.php';
require '../includes/lecturer_tools.php';
require_once '../includes/audit.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'lecturer') {
    header("Location: ../auth/login.php");
    exit();
}
$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];

// ── Office hours: add / remove a weekly slot ─────────────────────────────
if ((isset($_POST['add_hours']) || isset($_POST['remove_hours'])) && csrf_verify()) {
    if (isset($_POST['remove_hours'])) {
        $stmt = mysqli_prepare($conn, "DELETE FROM lecturer_office_hours WHERE id = ? AND user_id = ?");
        $hid = (int)$_POST['remove_hours'];
        mysqli_stmt_bind_param($stmt, "ii", $hid, $user_id);
        mysqli_stmt_execute($stmt);
        $ok = mysqli_stmt_affected_rows($stmt) > 0;
        mysqli_stmt_close($stmt);
        $msg = $ok ? 'Office hours removed.' : 'Those office hours were already removed.';
    } else {
        $day   = (int)($_POST['weekday'] ?? 0);
        $start = is_string($_POST['start_time'] ?? null) ? substr($_POST['start_time'], 0, 5) : '';
        $end   = is_string($_POST['end_time'] ?? null) ? substr($_POST['end_time'], 0, 5) : '';
        $ok = isset(WEEKDAYS[$day]) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end) && $start < $end;
        if ($ok && count(office_hours($conn, $user_id)) >= 20) {
            [$ok, $msg] = [false, 'You can set at most 20 office-hour slots.'];
        } elseif ($ok) {
            $stmt = mysqli_prepare($conn, "INSERT INTO lecturer_office_hours (user_id, weekday, start_time, end_time) VALUES (?, ?, ?, ?)");
            mysqli_stmt_bind_param($stmt, "iiss", $user_id, $day, $start, $end);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            $msg = 'Office hours added: ' . WEEKDAYS[$day] . " $start–$end.";
        } else {
            $msg = 'Choose a day, and a start time before the end time.';
        }
    }
    if ($ok) audit_log($conn, 'Office hours changed', $msg);
    $_SESSION['dashboard_flash'] = ['ok' => $ok, 'msg' => $msg];
    header("Location: mentoring.php#office-hours");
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
    header("Location: mentoring.php" . (in_array($session_action, ['complete', 'notes'], true) ? '#completed-sessions' : '#mentorship'));
    exit();
}
$flash = $_SESSION['dashboard_flash'] ?? null;
unset($_SESSION['dashboard_flash']);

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

$stmt_done = mysqli_prepare($conn,
    "SELECT ms.session_id, ms.session_date, ms.mentor_notes, ms.rating, ms.feedback, sub.subject_code, sub.subject_name,
            u.full_name AS mentee_name, s.student_id AS mentee_student_id
     FROM mentorship_sessions ms
     JOIN subjects sub ON ms.subject_id = sub.id
     JOIN students s ON ms.mentee_id = s.id
     JOIN users u ON s.user_id = u.id
     WHERE ms.mentor_id = ? AND ms.status = 'Completed' 
     ORDER BY ms.session_date DESC LIMIT 100");
mysqli_stmt_bind_param($stmt_done, "i", $user_id);
mysqli_stmt_execute($stmt_done);
$completed_sessions = mysqli_fetch_all(mysqli_stmt_get_result($stmt_done), MYSQLI_ASSOC);
mysqli_stmt_close($stmt_done);
$stmt_avg = mysqli_prepare($conn, "SELECT AVG(rating) AS avg_rating, COUNT(rating) AS ratings FROM mentorship_sessions WHERE mentor_id = ? AND status = 'Completed'");
mysqli_stmt_bind_param($stmt_avg, "i", $user_id);
mysqli_stmt_execute($stmt_avg);
$my_rating = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_avg));
mysqli_stmt_close($stmt_avg);

$hours = office_hours($conn, $user_id);

$page_title      = 'Mentoring';
$page_h1_shown   = true;
$page_own_alerts = true;
$page_styles     = <<<'CSS'
        /* Action Buttons */
        .btn-action { font-size: 0.75rem; font-weight: 600; padding: 4px 12px; border-radius: 6px; border: none; transition: all 0.2s; }
        .btn-approve { background: #ECFDF5; color: #059669; border: 1px solid #A7F3D0; }
        .btn-approve:hover { background: #D1FAE5; }
        .btn-complete { background: #E0F2FE; color: #0369A1; border: 1px solid #BAE6FD; }
        .btn-complete:hover { background: #BAE6FD; }
        .btn-decline { background: #FEF2F2; color: #DC2626; border: 1px solid #FECACA; }
        .btn-decline:hover { background: #FEE2E2; }
        .jump-links a { margin-right: 16px; font-weight: 600; font-size: 0.88rem; }
CSS;
require '../includes/page_start.php';
?>
        <?php if ($flash): ?>
            <div class="alert <?php echo $flash['ok'] ? 'alert-success' : 'alert-danger'; ?> py-2 mb-4" role="status"><?php echo h($flash['msg']); ?></div>
        <?php endif; ?>
        <div class="page-header">
            <div>
                <h1>Mentoring</h1>
                <p>Requests from students, your upcoming and completed sessions, and the weekly hours students can book.</p>
            </div>
        </div>
        <nav class="jump-links mb-3" aria-label="On this page">
            <a href="#mentorship">Requests &amp; upcoming</a><a href="#completed-sessions">Completed</a><a href="#office-hours">Office hours</a>
        </nav>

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
                <p class="mb-0">No completed sessions yet.</p>
            </div>
            <?php endif; ?>
        </div>

        <div class="dashboard-card" id="office-hours">
            <div class="card-header-title"><i class="bi bi-clock text-primary"></i>Office Hours</div>
            <p class="text-muted small">
                <?php echo $hours ? 'Students can only book sessions with you inside these hours: <strong>' . h(office_hours_text($hours)) . '</strong>.'
                                  : 'No office hours set, so students can book any time. Add weekly slots to limit bookings to them.'; ?>
            </p>
            <?php if ($hours): ?>
            <ul class="list-unstyled mb-3">
                <?php foreach ($hours as $hr): ?>
                <li class="d-flex align-items-center gap-2 mb-1">
                    <span style="min-width:200px;"><?php echo h(WEEKDAYS[$hr['weekday']] . ' ' . $hr['start_time'] . '–' . $hr['end_time']); ?></span>
                    <form method="POST" class="m-0"><?php echo csrf_field(); ?>
                        <button type="submit" name="remove_hours" value="<?php echo (int)$hr['id']; ?>" class="btn btn-sm btn-outline-danger py-0">Remove</button>
                    </form>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <form method="POST" class="row g-2 align-items-end"><?php echo csrf_field(); ?>
                <div class="col-sm-4"><label class="form-label small" for="oh_day">Day</label>
                    <select class="form-select form-select-sm" id="oh_day" name="weekday" required>
                        <?php foreach (WEEKDAYS as $n => $d): ?><option value="<?php echo $n; ?>"><?php echo $d; ?></option><?php endforeach; ?>
                    </select></div>
                <div class="col-sm-3"><label class="form-label small" for="oh_start">From</label><input type="time" class="form-control form-control-sm" id="oh_start" name="start_time" value="10:00" required></div>
                <div class="col-sm-3"><label class="form-label small" for="oh_end">To</label><input type="time" class="form-control form-control-sm" id="oh_end" name="end_time" value="12:00" required></div>
                <div class="col-sm-2"><button type="submit" name="add_hours" class="btn btn-sm btn-primary-custom w-100">Add</button></div>
            </form>
        </div>

<?php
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
</script>
<?php $page_scripts = ob_get_clean(); require '../includes/page_end.php'; ?>

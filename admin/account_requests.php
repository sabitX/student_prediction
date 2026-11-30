<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';
require '../includes/passwords.php';
require '../includes/mailer.php';
require '../includes/audit.php';
require '../includes/academic_level.php';
require '../includes/notifications.php';

$error   = "";
require_once '../includes/flash.php';
$flash   = flash_take();
$success = $flash['success'] ?? "";
$issued  = $flash['issued'] ?? null;   // shown once when the email could not be sent

// Sign-in link for the emails: APP_URL from env.php if set, otherwise
// worked out from this request. Staff and students have separate portals.
function login_url_for($role) {
    $path = '/auth/login.php' . ($role === 'student' ? '' : '?portal=staff');
    if (setting('APP_URL') !== null) {
        return rtrim(setting('APP_URL'), '/') . $path;
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $base   = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['PHP_SELF']))), '/');
    return $scheme . '://' . $_SERVER['HTTP_HOST'] . $base . $path;
}


// Creates the account for one pending request and emails the sign-in
// details. Returns [error, success, issued]: issued is the temporary
// password to show the admin when the email couldn't be sent, else null.
// Used for one request and for "Approve selected".
function approve_account_request($conn, array $req, $admin_id) {
    $request_id = (int)$req['id'];
    $error = $success = '';
    $issued = null;
    // Only ever 'lecturer' or 'student': administrator accounts are
    // never created from a request.
    $role       = $req['role'] === 'student' ? 'student' : 'lecturer';
    $is_student = $role === 'student';

    $stmt = mysqli_prepare($conn, "SELECT id FROM users WHERE email = ?");
    mysqli_stmt_bind_param($stmt, "s", $req['email']);
    mysqli_stmt_execute($stmt);
    $taken = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
    mysqli_stmt_close($stmt);

    // Students: the Student ID must still be free and the programme
    // still valid for its level (checked again now, not just when
    // the request was sent).
    $id_taken = false;
    $profile_error = '';
    if ($is_student) {
        $stmt = mysqli_prepare($conn, "SELECT id FROM students WHERE student_id = ?");
        mysqli_stmt_bind_param($stmt, "s", $req['student_id']);
        mysqli_stmt_execute($stmt);
        $id_taken = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
        mysqli_stmt_close($stmt);
        $profile_error = student_profile_error($req['student_id'], $req['course'], (int)$req['year_of_study']);
    }

    if ($taken) {
        $error = "An account with {$req['email']} already exists. Reject this request, or reset that account's password from " . ($is_student ? 'Students' : 'Staff') . ".";
    } elseif ($id_taken) {
        $error = "Student ID {$req['student_id']} already has an account. Reject this request, or reset that student's password from Students.";
    } elseif ($profile_error !== '') {
        $error = "This request can't be approved as it stands: $profile_error Reject it and ask the student to send a corrected request.";
    } else {
        $temp = generate_temp_password();
        $hash = password_hash($temp, PASSWORD_DEFAULT);

        mysqli_begin_transaction($conn);
        try {
            $stmt = mysqli_prepare($conn, "INSERT INTO users (full_name, email, password_hash, role, must_change_password) VALUES (?, ?, ?, ?, 1)");
            mysqli_stmt_bind_param($stmt, "ssss", $req['full_name'], $req['email'], $hash, $role);
            mysqli_stmt_execute($stmt);
            $new_user_id = mysqli_insert_id($conn);
            mysqli_stmt_close($stmt);

            if ($is_student) {
                // The programme was checked against the Student ID's level
                // above; the level itself lives on the course.
                $course_id = course_id_for($conn, $req['course']);
                $year      = (int)$req['year_of_study'];
                $stmt = mysqli_prepare($conn, "INSERT INTO students (user_id, student_id, course_id, year_of_study) VALUES (?, ?, ?, ?)");
                mysqli_stmt_bind_param($stmt, "isii", $new_user_id, $req['student_id'], $course_id, $year);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            }

            // Still pending? Another admin may have handled it since
            // this page loaded; then nothing is created.
            $stmt = mysqli_prepare($conn, "UPDATE account_requests SET status = 'Approved', user_id = ?, resolved_by = ?, resolved_at = NOW() WHERE id = ? AND status = 'Pending'");
            mysqli_stmt_bind_param($stmt, "iii", $new_user_id, $admin_id, $request_id);
            mysqli_stmt_execute($stmt);
            $claimed = mysqli_stmt_affected_rows($stmt) === 1;
            mysqli_stmt_close($stmt);
            if (!$claimed) {
                throw new RuntimeException('request already resolved');
            }

            notify_mark_group_read($conn, "acct_req:$request_id");
            notify($conn, $new_user_id, 'account', 'Welcome to SPTS',
                $is_student
                    ? "Your student account is ready. Your dashboard shows your subjects, marks and early warnings as your lecturers enter them."
                    : "Your lecturer account is ready. Once the admin office assigns your subjects they'll appear on your dashboard.",
                $role . '/' . $role . '_dashboard.php');
            audit_log($conn, 'Account request approved', ucfirst($role) . " account created for {$req['full_name']} ({$req['email']}"
                . ($is_student ? ", {$req['student_id']}" : '') . ")");
            mysqli_commit($conn);
        } catch (RuntimeException $e) {   // includes mysqli_sql_exception
            mysqli_rollback($conn);
            if ($e->getMessage() === 'request already resolved') {
                $error = "That request was just handled by another administrator.";
            } else {
                error_log('SPTS account request approve: ' . $e->getMessage());
                $error = "The account could not be created. Please try again.";
            }
        }

        if ($error === '') {
            $sent = send_mail($req['personal_email'], $req['full_name'], "Your SPTS $role account is ready", [
                'preheader'  => 'Your account was approved. Your sign-in details are inside.',
                'heading'    => "Your $role account is ready",
                'greeting'   => "Hello {$req['full_name']},",
                'paragraphs' => ["Your $role account on the Student Performance Tracking System (Nilai University) has been approved. Sign in with these details:"],
                'details'    => [['Email', $req['email']], ['Temporary password', $temp, true]],
                'buttons'    => [['label' => 'Sign in to SPTS', 'url' => login_url_for($role), 'text' => 'Sign in here']],
                'after'      => ["You'll be asked to choose your own password the first time you sign in. You can change it again at any time from Change Password in the menu."],
                'note'       => "If you didn't ask for this account, please contact the administrator.",
            ]);

            if ($sent) {
                $success = "Account created for {$req['full_name']}. Their sign-in details were emailed to {$req['personal_email']}.";
            } else {
                $issued  = ['name' => $req['full_name'], 'email' => $req['email'], 'personal_email' => $req['personal_email'], 'password' => $temp];
                $success = "Account created for {$req['full_name']}, but the email could not be sent. Give them the temporary password below.";
            }
        }
    }
    return [$error, $success, $issued];
}

// ── Approve / reject a request ──────────────────────────────────────────
// Lecturer requests come from the staff sign-in page, student requests
// from the student one. The admin is expected to confirm the person (with
// HR / the department, or against admission records) before approving.
// ── Approve selected (bulk) ─────────────────────────────────────────────
// Each ticked request goes through the same checks as approving it alone;
// one that fails (e.g. its email is now taken) is reported and skipped.
$issued_list = $flash['issued_list'] ?? [];
if (isset($_POST['bulk_approve'])) {
    $ids = array_unique(array_map('intval', (array)($_POST['ids'] ?? [])));
    if (!csrf_verify()) {
        $error = "Your session expired or the request could not be verified. Please try again.";
    } elseif (!$ids) {
        $error = "Tick at least one request to approve.";
    } else {
        $approved = $failed = [];
        $stmt = mysqli_prepare($conn, "SELECT * FROM account_requests WHERE id = ? AND status = 'Pending'");
        foreach ($ids as $rid) {
            mysqli_stmt_bind_param($stmt, "i", $rid);
            mysqli_stmt_execute($stmt);
            $req = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            if (!$req) {
                continue;   // already handled (e.g. by another admin)
            }
            [$e, $ok, $iss] = approve_account_request($conn, $req, (int)$_SESSION['user_id']);
            if ($e !== '') {
                $failed[] = "{$req['full_name']}: $e";
            } else {
                $approved[] = $req['full_name'];
                if ($iss) $issued_list[] = $iss;
            }
        }
        mysqli_stmt_close($stmt);
        $success = $approved ? count($approved) . " account" . (count($approved) === 1 ? '' : 's') . " created: " . implode(', ', $approved) . "."
                             . ($issued_list ? " Some emails couldn't be sent; their temporary passwords are below." : " Sign-in details were emailed.") : '';
        $error = $failed ? "Not approved — " . implode(' ', $failed) : ($approved ? '' : "Those requests were already handled.");
    }
}

if (isset($_POST['request_id'])) {
    if (!csrf_verify()) {
        $error = "Your session expired or the request could not be verified. Please try again.";
    } else {
        $request_id = (int)$_POST['request_id'];
        $admin_id   = (int)$_SESSION['user_id'];

        $stmt = mysqli_prepare($conn, "SELECT * FROM account_requests WHERE id = ? AND status = 'Pending'");
        mysqli_stmt_bind_param($stmt, "i", $request_id);
        mysqli_stmt_execute($stmt);
        $req = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$req) {
            $error = "That request is no longer pending.";
        } elseif (isset($_POST['approve'])) {
            [$error, $success, $issued] = approve_account_request($conn, $req, $admin_id);
        } else {
            $reason = is_string($_POST['reject_reason'] ?? null) ? trim($_POST['reject_reason']) : '';
            $reason = $reason !== '' ? mb_substr($reason, 0, 255) : null;
            // Only a request that is still pending: if another admin approved
            // it meanwhile, it must not flip to Rejected (or email the person).
            $stmt = mysqli_prepare($conn, "UPDATE account_requests SET status = 'Rejected', reject_reason = ?, resolved_by = ?, resolved_at = NOW() WHERE id = ? AND status = 'Pending'");
            mysqli_stmt_bind_param($stmt, "sii", $reason, $admin_id, $request_id);
            mysqli_stmt_execute($stmt);
            $rejected = mysqli_stmt_affected_rows($stmt) === 1;
            mysqli_stmt_close($stmt);

            if (!$rejected) {
                $error = "That request was just handled by another administrator.";
            } else {
                notify_mark_group_read($conn, "acct_req:$request_id");
                audit_log($conn, 'Account request rejected', "Request from {$req['full_name']} ({$req['email']})" . ($reason ? " | Reason: $reason" : ''));

                send_mail($req['personal_email'], $req['full_name'], 'Your SPTS account request', [
                    'heading'    => 'About your account request',
                    'greeting'   => "Hello {$req['full_name']},",
                    'paragraphs' => ["Your request for a " . ($req['role'] === 'student' ? 'student' : 'lecturer') . " account on the Student Performance Tracking System was not approved."],
                    'details'    => $reason ? [['Reason', $reason]] : [],
                    'lead'       => ['If you think this is a mistake, please contact the administrator.'],
                    'buttons'    => [['label' => 'Contact the administrator', 'url' => app_url('/auth/contact_admin.php'), 'style' => 'secondary']],
                ]);
                $success = "Request from {$req['full_name']} rejected.";
            }
        }
    }
}

redirect_after_success($success, $error, ['issued' => $issued, 'issued_list' => $issued_list],
                       'account_requests.php' . (isset($_GET['level']) && is_string($_GET['level']) ? '?level=' . urlencode($_GET['level']) : ''));
if ($issued) {
    $issued_list[] = $issued;
}

// Tabs: students by the level their Student ID shows; lecturer requests
// (not tied to a level) under Others.
$tabs = LEVEL_GROUPS + ['Others' => 'Others (staff)'];
$tab  = is_string($_GET['level'] ?? null) && isset($tabs[$_GET['level']]) ? $_GET['level'] : 'Diploma';
$request_tab = fn(array $r) => $r['role'] === 'student' ? level_group_for(detect_academic_level($r['student_id'])) : 'Others';

$all_pending = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM account_requests WHERE status = 'Pending' ORDER BY created_at"), MYSQLI_ASSOC);
$tab_counts  = array_fill_keys(array_keys($tabs), 0);
foreach ($all_pending as $r) {
    $tab_counts[$request_tab($r)]++;
}
// Open the first tab with something waiting, unless one was chosen.
if (!isset($_GET['level'])) {
    foreach ($tab_counts as $key => $n) {
        if ($n > 0) { $tab = $key; break; }
    }
}
$pending = array_values(array_filter($all_pending, fn($r) => $request_tab($r) === $tab));

$history = mysqli_query($conn, "SELECT r.*, a.full_name AS admin_name
                                FROM account_requests r
                                LEFT JOIN users a ON a.id = r.resolved_by
                                WHERE r.status <> 'Pending'
                                ORDER BY r.resolved_at DESC LIMIT 20");

$page_title = 'Account Requests';
$page_h1_shown = true;  // the page header shows the <h1>
require '../includes/page_start.php';
?>
        <div class="page-header">
            <div>
                <h1><i class="bi bi-person-plus me-2"></i>Account Requests</h1>
                <p>New lecturers ask from the staff sign-in page, newly admitted students from the student sign-in page. Check lecturers with HR or the department, and students against admission records, before approving.</p>
            </div>
        </div>

        <?php if (!mail_is_configured()): ?>
            <div class="alert alert-warning mb-4" style="border-radius:10px; font-size:0.88rem;">
                <i class="bi bi-envelope-exclamation me-1"></i>
                <strong>Email isn't set up yet.</strong> Approving still creates the account, and the temporary password is shown here for you to pass on.
                To email it automatically, add the <code>MAIL_*</code> settings to <code>config/env.php</code> (see <code>env.example.php</code>).
            </div>
        <?php endif; ?>

        <?php foreach ($issued_list as $issued): ?>
            <div class="alert alert-warning mb-3" style="border-radius:10px;">
                <strong>Temporary password for <?php echo h($issued['name']); ?></strong>
                (signs in as <?php echo h($issued['email']); ?>):
                <code class="fs-5 ms-2 user-select-all"><?php echo h($issued['password']); ?></code>
                <div class="small mt-1">This is shown only once. Send it to <?php echo h($issued['personal_email']); ?> or give it to them in person. They must change it at first sign-in.</div>
            </div>
        <?php endforeach; ?>

        <nav class="level-tabs" aria-label="Level">
            <?php foreach ($tabs as $key => $label): ?>
                <a href="?level=<?php echo urlencode($key); ?>" class="level-tab text-decoration-none<?php echo $key === $tab ? ' active' : ''; ?>"
                   <?php echo $key === $tab ? 'aria-current="page"' : ''; ?>>
                    <?php echo h($label); ?>
                    <small class="text-level"><?php echo $tab_counts[$key]; ?> pending</small>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="dashboard-card">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div class="card-header-title mb-0"><i class="bi bi-inbox"></i>Pending Requests — <?php echo h($tabs[$tab]); ?></div>
                <?php if ($pending): ?>
                <!-- Approve selected: the row checkboxes belong to this form (form="bulkForm"). -->
                <form method="POST" id="bulkForm" action="?level=<?php echo urlencode($tab); ?>" class="m-0"
                      onsubmit="const n = this.querySelectorAll('input:checked').length + document.querySelectorAll('input[form=bulkForm]:checked').length; if (!n) { alert('Tick at least one request.'); return false; } return confirm('Create ' + n + ' account(s) and email their sign-in details?');">
                    <?php echo csrf_field(); ?>
                    <button type="submit" name="bulk_approve" value="1" class="btn btn-sm btn-primary-custom"><i class="bi bi-check2-all me-1"></i>Approve selected</button>
                </form>
                <?php endif; ?>
            </div>
            <?php if ($pending): ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead class="table-custom-header">
                        <tr><th style="width:44px;"><input type="checkbox" class="form-check-input" id="selectAllRequests" title="Select all" aria-label="Select all pending requests"></th>
                            <th>Name</th><th>Type</th><th>Details</th><th>Sign-in Details Go To</th><th>Requested</th><th class="text-end">Action</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($pending as $r):
                        $is_student = $r['role'] === 'student'; ?>
                        <tr>
                            <td><input type="checkbox" class="form-check-input request-check" name="ids[]" value="<?php echo (int)$r['id']; ?>" form="bulkForm"
                                       aria-label="Select <?php echo h($r['full_name']); ?>"></td>
                            <td>
                                <strong><?php echo h($r['full_name']); ?></strong><br>
                                <span class="text-muted small"><?php echo h($r['email']); ?><?php echo $r['staff_id'] ? ' · ' . h($r['staff_id']) : ''; ?></span>
                                <?php if ($r['message']): ?>
                                    <div class="small mt-1 text-secondary"><i class="bi bi-chat-left-text me-1"></i><?php echo h($r['message']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge-status <?php echo $is_student ? 'badge-status-pass' : 'badge-status-pending'; ?>">
                                    <i class="bi <?php echo $is_student ? 'bi-mortarboard' : 'bi-person-badge'; ?> me-1"></i><?php echo $is_student ? 'Student' : 'Lecturer'; ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($is_student): ?>
                                    <strong><?php echo h($r['student_id']); ?></strong>
                                    <span class="text-muted small">(<?php echo h(academic_level_label(detect_academic_level($r['student_id']))); ?>)</span><br>
                                    <span class="small"><?php echo h($r['course']); ?> · Year <?php echo (int)$r['year_of_study']; ?></span>
                                <?php else: ?>
                                    <?php echo h($r['department']); ?>
                                <?php endif; ?>
                            </td>
                            <td><?php echo h($r['personal_email']); ?></td>
                            <td class="text-nowrap"><?php echo date('d M Y, h:i A', strtotime($r['created_at'])); ?></td>
                            <td class="text-end text-nowrap">
                                <form method="POST" action="?level=<?php echo urlencode($tab); ?>" class="d-inline" onsubmit="return confirm(<?php echo h(json_encode('Create a ' . ($is_student ? 'student' : 'lecturer') . ' account for ' . $r['full_name'] . ' and send the sign-in details to ' . $r['personal_email'] . '?')); ?>);">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="request_id" value="<?php echo (int)$r['id']; ?>">
                                    <button type="submit" name="approve" class="btn btn-sm btn-primary-custom"><i class="bi bi-check-lg me-1"></i>Approve</button>
                                </form>
                                <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#rejectModal"
                                        data-id="<?php echo (int)$r['id']; ?>" data-name="<?php echo h($r['full_name']); ?>">Reject</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
                <div class="empty-state"><i class="bi bi-check2-circle"></i>No pending <?php echo h($tabs[$tab]); ?> requests.</div>
            <?php endif; ?>
        </div>

        <div class="dashboard-card">
            <div class="card-header-title"><i class="bi bi-clock-history"></i>Recently Reviewed</div>
            <?php if (mysqli_num_rows($history) > 0): ?>
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead class="table-custom-header"><tr><th>Name</th><th>Type</th><th>Status</th><th>Requested</th><th>Reviewed</th><th>By</th></tr></thead>
                    <tbody>
                    <?php while ($r = mysqli_fetch_assoc($history)): ?>
                        <tr>
                            <td><?php echo h($r['full_name']); ?> <span class="text-muted small">(<?php echo h($r['email']); ?><?php echo $r['student_id'] ? ', ' . h($r['student_id']) : ''; ?>)</span></td>
                            <td><?php echo $r['role'] === 'student' ? 'Student' : 'Lecturer'; ?></td>
                            <td>
                                <span class="<?php echo $r['status'] === 'Approved' ? 'badge-status badge-status-excellent' : 'badge-status badge-status-fail'; ?>"><?php echo h($r['status']); ?></span>
                                <?php if ($r['reject_reason']): ?><div class="small text-muted mt-1"><?php echo h($r['reject_reason']); ?></div><?php endif; ?>
                            </td>
                            <td><?php echo date('d M Y', strtotime($r['created_at'])); ?></td>
                            <td><?php echo $r['resolved_at'] ? date('d M Y, h:i A', strtotime($r['resolved_at'])) : '—'; ?></td>
                            <td><?php echo h($r['admin_name'] ?? '—'); ?></td>
                        </tr>
                    <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
                <div class="empty-state"><i class="bi bi-inbox"></i>Nothing reviewed yet.</div>
            <?php endif; ?>
        </div>

        <div class="modal fade" id="rejectModal" tabindex="-1" aria-labelledby="rejectTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form method="POST" class="modal-content">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="request_id" id="reject_id">
                    <div class="modal-header">
                        <h5 class="modal-title" id="rejectTitle">Reject request from <span id="reject_name"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <label class="form-label" for="reject_reason">Reason <span class="text-muted fw-normal">(optional, included in the email to them)</span></label>
                        <input type="text" name="reject_reason" id="reject_reason" class="form-control" maxlength="255" placeholder="e.g. We couldn't match this Student ID to an admission record">
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="reject" class="btn btn-danger">Reject Request</button>
                    </div>
                </form>
            </div>
        </div>
<?php
$page_scripts = <<<'JS'
<script>
document.getElementById('rejectModal').addEventListener('show.bs.modal', function (e) {
    document.getElementById('reject_id').value = e.relatedTarget.dataset.id;
    document.getElementById('reject_name').textContent = e.relatedTarget.dataset.name;
});
// Select all: ticks every pending request in this tab.
const selectAll = document.getElementById('selectAllRequests');
if (selectAll) {
    const checks = () => document.querySelectorAll('.request-check');
    selectAll.addEventListener('change', () => checks().forEach(c => { c.checked = selectAll.checked; }));
    checks().forEach(c => c.addEventListener('change', () => {
        const all = Array.from(checks());
        selectAll.checked = all.every(x => x.checked);
        selectAll.indeterminate = !selectAll.checked && all.some(x => x.checked);
    }));
}
</script>
JS;
require '../includes/page_end.php';
?>

<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'admin') {
    header("Location: ../auth/login.php");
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

require '../includes/passwords.php';
require '../includes/mailer.php';
require '../includes/audit.php';

// ── SECURE INSERT: Add staff account (lecturer or administrator) ───────
if (isset($_POST['add_lecturer'])) {
    if (!csrf_verify()) {
        $error = "Your session expired or the request could not be verified. Please try again.";
    } else {
        // Separate names so the signed-in admin's own $full_name (topbar) is untouched.
        $new_name     = trim(post_string('full_name'));
        $new_email    = trim(post_string('email'));
        $password_raw = post_string('password');
        $new_role     = ((post_string('account_role')) === 'admin') ? 'admin' : 'lecturer';

        if ($new_name === '' || $new_email === '') {
            $error = "Full name and email are required.";
        } elseif (mb_strlen($new_name) > 100) {
            $error = "Full name is too long (max 100 characters).";
        } elseif (!filter_var($new_email, FILTER_VALIDATE_EMAIL) || strlen($new_email) > 100) {
            $error = "Please enter a valid email address (max 100 characters).";
        } elseif (($policy = password_policy_error($password_raw)) !== '') {
            $error = $policy;
        } else {
            $stmt_check = mysqli_prepare($conn, "SELECT id FROM users WHERE email = ?");
            mysqli_stmt_bind_param($stmt_check, "s", $new_email);
            mysqli_stmt_execute($stmt_check);
            $exists = mysqli_num_rows(mysqli_stmt_get_result($stmt_check)) > 0;
            mysqli_stmt_close($stmt_check);

            if ($exists) {
                $error = "Email already registered.";
            } else {
                // The starting password is temporary: it must be changed at first login.
                $password = password_hash($password_raw, PASSWORD_DEFAULT);
                $stmt_insert = mysqli_prepare($conn, "INSERT INTO users (full_name, email, password_hash, role, must_change_password) VALUES (?, ?, ?, ?, 1)");
                mysqli_stmt_bind_param($stmt_insert, "ssss", $new_name, $new_email, $password, $new_role);
                mysqli_stmt_execute($stmt_insert);
                mysqli_stmt_close($stmt_insert);
                audit_log($conn, 'Staff account created', ucfirst($new_role) . ": $new_name ($new_email)");
                $success = ($new_role === 'admin' ? "Administrator" : "Lecturer") . " account created. They must change the password at first login.";
            }
        }
    }
}

// ── Edit a staff member's name and sign-in email ─────────────────────────
// Lecturers and administrators (yourself included). The new name shows
// everywhere at once (config.php refreshes it on every request); the
// audit log keeps the name each past entry was made under.
if (isset($_POST['edit_staff'])) {
    if (!csrf_verify()) {
        $error = "Your session expired or the request could not be verified. Please try again.";
    } else {
        $staff_id   = (int)($_POST['staff_id'] ?? 0);
        $edit_name  = trim(post_string('full_name'));
        $edit_email = trim(post_string('email'));
        $stmt = mysqli_prepare($conn, "SELECT id, full_name, email, role FROM users WHERE id = ? AND role IN ('lecturer', 'admin')");
        mysqli_stmt_bind_param($stmt, "i", $staff_id);
        mysqli_stmt_execute($stmt);
        $old = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        $stmt = mysqli_prepare($conn, "SELECT id FROM users WHERE email = ? AND id <> ?");
        mysqli_stmt_bind_param($stmt, "si", $edit_email, $staff_id);
        mysqli_stmt_execute($stmt);
        $taken = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
        mysqli_stmt_close($stmt);

        if (!$old) {
            $error = "Staff account not found.";
        } elseif ($edit_name === '' || $edit_email === '') {
            $error = "Full name and email are required.";
        } elseif (mb_strlen($edit_name) > 100) {
            $error = "Full name is too long (max 100 characters).";
        } elseif (!filter_var($edit_email, FILTER_VALIDATE_EMAIL) || strlen($edit_email) > 100) {
            $error = "Please enter a valid email address (max 100 characters).";
        } elseif ($taken) {
            $error = "Another account already uses $edit_email.";
        } elseif ($edit_name === $old['full_name'] && $edit_email === $old['email']) {
            $error = "Nothing changed.";
        } else {
            require_once '../includes/notifications.php';
            mysqli_begin_transaction($conn);
            $stmt = mysqli_prepare($conn, "UPDATE users SET full_name = ?, email = ? WHERE id = ?");
            mysqli_stmt_bind_param($stmt, "ssi", $edit_name, $edit_email, $staff_id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            // Students see their mentor's current name on sessions.
            $stmt = mysqli_prepare($conn, "UPDATE mentorship_sessions SET mentor_name = ? WHERE mentor_id = ?");
            mysqli_stmt_bind_param($stmt, "si", $edit_name, $staff_id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            $changes = [];
            if ($edit_name !== $old['full_name']) $changes[] = "Name: {$old['full_name']} → $edit_name";
            if ($edit_email !== $old['email'])    $changes[] = "Email: {$old['email']} → $edit_email";
            audit_log($conn, 'Staff account edited', ucfirst($old['role']) . ': ' . implode(' | ', $changes));
            if ($staff_id !== (int)$_SESSION['user_id']) {
                notify($conn, $staff_id, 'system', 'Your account details were updated',
                    "{$_SESSION['full_name']} updated your account. " . implode('. ', $changes) . '.'
                    . ($edit_email !== $old['email'] ? " Sign in with $edit_email from now on." : ''),
                    $old['role'] === 'admin' ? 'admin/admin_dashboard.php' : 'lecturer/lecturer_dashboard.php');
            }
            mysqli_commit($conn);
            $success = "Account updated for $edit_name." . ($edit_email !== $old['email'] ? " They now sign in with $edit_email." : '');
        }
    }
}

// ── SECURE UPDATE: Reset a lecturer's password (generated, temporary) ──
if (isset($_POST['reset_password'])) {
    if (!csrf_verify()) {
        $error = "Your session expired or the request could not be verified. Please try again.";
    } else {
        $lec_id = (int)$_POST['lec_id'];
        $stmt_role = mysqli_prepare($conn, "SELECT full_name, email FROM users WHERE id = ? AND role = 'lecturer'");
        mysqli_stmt_bind_param($stmt_role, "i", $lec_id);
        mysqli_stmt_execute($stmt_role);
        $lecturer = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_role));
        mysqli_stmt_close($stmt_role);

        $temp = generate_temp_password();
        if ($lecturer && set_temporary_password($conn, $lec_id, $temp)) {
            $emailed = send_temporary_password_mail($lecturer['email'], $lecturer['full_name'], 'lecturer', $temp);
            audit_log($conn, 'Password reset by admin', "Lecturer: {$lecturer['full_name']}"
                . ($emailed ? " | Emailed to {$lecturer['email']}" : " | Not emailed"));
            if ($emailed) {
                $success = "Password reset. The temporary password was emailed to {$lecturer['email']}; the lecturer must change it when they sign in.";
            } else {
                $issued  = ['name' => $lecturer['full_name'], 'password' => $temp,
                            'why' => mail_is_configured() ? "The email to {$lecturer['email']} could not be sent." : "Email isn't set up on this server."];
                $success = "Password reset, but it was not emailed. Give the lecturer the temporary password below.";
            }
        } else {
            $error = "Password could not be reset.";
        }
    }
}

// ── SECURE DELETE: POST + CSRF-token protected ──────────────────────────
// History is preserved: audit_logs.user_id, mentorship_sessions.mentor_id
// and lecturer_subjects.user_id are ON DELETE SET NULL and keep the
// lecturer's name in actor_name / mentor_name / former_lecturer_name (the
// last written by a trigger, migration 017). Sessions that hadn't happened yet are declined so students
// aren't left waiting on someone who has left.
if (isset($_POST['delete_lecturer'])) {
    if (!csrf_verify()) {
        $error = "Your session expired or the request could not be verified. Please try again.";
    } else {
        $id = (int)$_POST['delete_id'];

        $stmt_who = mysqli_prepare($conn, "SELECT full_name, email FROM users WHERE id = ? AND role = 'lecturer'");
        mysqli_stmt_bind_param($stmt_who, "i", $id);
        mysqli_stmt_execute($stmt_who);
        $who = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_who));
        mysqli_stmt_close($stmt_who);

        if ($who) {
            mysqli_begin_transaction($conn);
            $declined = decline_open_mentor_sessions($conn, $id);
            $stmt_del = mysqli_prepare($conn, "DELETE FROM users WHERE id = ? AND role = 'lecturer'");
            mysqli_stmt_bind_param($stmt_del, "i", $id);
            mysqli_stmt_execute($stmt_del);
            mysqli_stmt_close($stmt_del);
            audit_log($conn, 'Staff account deleted', "Lecturer: {$who['full_name']} ({$who['email']})" . ($declined ? " | $declined open mentorship session(s) declined" : ''));
            mysqli_commit($conn);
        }

        header("Location: manage_lecturers.php?deleted=1");
        exit();
    }
}

if (isset($_GET['deleted'])) $success = "Lecturer deleted. Their audit history, past mentorship sessions and record of the subjects they taught have been kept.";

redirect_after_success($success, $error, ['issued' => $issued]);

// ── SECURE QUERY: staff, and who teaches what in each level's intake ────
// Tabs: Diploma, Bachelor, Postgraduate list the lecturers teaching in that
// level's current intake, with their subjects there. Others: administrators
// and lecturers with no subject this term.
$staff = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM users WHERE role IN ('lecturer', 'admin') ORDER BY role DESC, full_name"), MYSQLI_ASSOC);
$assign = [];   // user id => level => ["CODE Name", ...]
$rows = mysqli_query($conn, "SELECT ls.user_id, sem.level_group, sub.subject_code, sub.subject_name
                             FROM lecturer_subjects ls
                             JOIN semesters sem ON sem.id = ls.semester_id
                             JOIN subjects sub ON sub.id = ls.subject_id AND sub.is_archived = 0
                             WHERE ls.user_id IS NOT NULL AND ls.semester_id IN (" . active_semester_id_list($conn) . ")
                             ORDER BY sub.subject_code");
while ($r = mysqli_fetch_assoc($rows)) {
    $assign[(int)$r['user_id']][$r['level_group']][] = ['code' => $r['subject_code'], 'name' => $r['subject_name']];
}
$tabs = LEVEL_GROUPS + ['Others' => 'Others'];
$tab  = is_string($_GET['level'] ?? null) && isset($tabs[$_GET['level']]) ? $_GET['level'] : 'Diploma';
$in_tab = function (array $u, $key) use ($assign) {
    $mine = $assign[(int)$u['id']] ?? [];
    return $key === 'Others' ? ($u['role'] === 'admin' || !$mine) : isset($mine[$key]);
};
$tab_counts = [];
foreach (array_keys($tabs) as $key) {
    $tab_counts[$key] = count(array_filter($staff, fn($u) => $in_tab($u, $key)));
}
$lecturers = array_values(array_filter($staff, fn($u) => $in_tab($u, $tab)));
?>
<?php
// Shared head, topbar and sidebar (includes/page_start.php); only this
// page's own CSS is here.
$page_title      = 'Manage Lecturers';
$page_own_alerts = true;   // this page places its own messages
$page_styles     = <<<'CSS'
        .container {
            position: relative;
            z-index: 100; /* Ensure form sits above watermark */
        }
        .staff-level { display: inline-block; font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.4px; color: #0D7377; }
        .staff-subjects { list-style: none; margin: 2px 0 0; padding: 0; font-size: 0.84rem; color: #334155; line-height: 1.5; }
        .staff-also { display: block; font-size: 0.78rem; color: #55606B; margin-top: 2px; }
        [data-bs-theme="dark"] .staff-level { color: #5FD4D8 !important; }
        [data-bs-theme="dark"] .staff-also { color: #A8B3C2 !important; }

        /* ── Dashboard Cards & Forms (Softened Edges) ───────────────────── */
        .dashboard-card {
            background: #fff;
            border-radius: 16px;
            padding: 28px;
            box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border);
            height: 100%;
        }

        .form-label { font-size: 0.88rem; color: #1A3A5C; font-weight: 600; }

        .form-control, .form-select {
            background: #F8FAFC;
            border: 1px solid #E2E8F0;
            font-size: 0.9rem;
            border-radius: 8px;
        }

        .form-control:focus, .form-select:focus {
            box-shadow: 0 0 0 3px rgba(13,115,119,0.15);
            border-color: #0D7377;
            background: #fff;
        }

        /* ── Action Buttons ─────────────────────────────────────────────── */
        .btn-primary-custom {
            background: #0D7377;
            border: 2px solid #0D7377;
            color: #fff;
            font-weight: 600;
            transition: all 0.2s;
        }

        .btn-action {
            font-size: 0.75rem;
            font-weight: 600;
            padding: 4px 12px;
            border-radius: 6px;
            letter-spacing: 0.3px;
            transition: all 0.2s;
        }

        .btn-reset { background: #FFFBEB; color: #B45309; border: 1px solid #FDE68A; }
        .btn-reset:hover { background: #FEF3C7; color: #92400E; }

        .btn-edit { background: #EEF6F6; color: #0D7377; border: 1px solid #B9DCDD; }
        .btn-edit:hover { background: #E0F0F0; color: #0A5E62; }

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
CSS;
require '../includes/page_start.php';
?>
    <div class="container mb-5" style="max-width:100%; margin-left:0;">
    <div class="row g-4">

        <!-- Add Lecturer Form -->
        <div class="col-md-4">
            <div class="dashboard-card">
                <div class="card-header-title" style="color: #0D7377;">
                    <i class="bi bi-person-plus me-1"></i>Add Staff Account
                </div>

                <?php if ($success): ?>
                    <div class="alert py-2" style="background:#F0FDF4; border:1px solid #BBF7D0; color:#166534; font-size:0.88rem; border-radius:8px;">
                        <i class="bi bi-check-circle-fill me-2 text-success"></i><?php echo h($success); ?>
                    </div>
                <?php endif; ?>
                <?php if ($error): ?>
                    <div class="alert py-2" style="background:#FEF2F2; border:1px solid #FECACA; color:#991B1B; font-size:0.88rem; border-radius:8px;">
                        <i class="bi bi-exclamation-circle-fill me-2 text-danger"></i><?php echo h($error); ?>
                    </div>
                <?php endif; ?>
                <?php if ($issued): ?>
                    <div class="alert alert-warning py-2" style="border-radius:8px; font-size:0.88rem;">
                        <strong>Temporary password for <?php echo h($issued['name']); ?>:</strong>
                        <code class="fs-6 ms-1 user-select-all"><?php echo h($issued['password']); ?></code>
                        <div class="small mt-1"><?php echo h($issued['why'] ?? ''); ?> Shown only once. Give it to the lecturer directly.</div>
                    </div>
                <?php endif; ?>

                <form method="POST">
                    <?php echo csrf_field(); ?>
                    <div class="mb-3">
                        <label class="form-label" for="add_full_name">Full Name</label>
                        <input type="text" name="full_name" id="add_full_name" class="form-control"
                               placeholder="e.g. Mr. Seow Soon Loong" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="add_email">Email Address</label>
                        <input type="email" name="email" id="add_email" class="form-control"
                               placeholder="e.g. seowsl@nilai.edu.my" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="add_account_role">Account Type</label>
                        <select name="account_role" id="add_account_role" class="form-select">
                            <option value="lecturer">Lecturer</option>
                            <option value="admin">Administrator</option>
                        </select>
                    </div>
                    <div class="mb-4">
                        <label class="form-label" for="add_password">Temporary Password</label>
                        <input type="password" name="password" id="add_password" class="form-control"
                               placeholder="Set a starting password" required minlength="<?php echo PASSWORD_MIN_LENGTH; ?>" autocomplete="new-password">
                        <div class="form-text"><?php echo h(PASSWORD_RULE_TEXT); ?> They will be asked to change it at first login.</div>
                    </div>
                    <button type="submit" name="add_lecturer" class="btn btn-primary-custom w-100 py-2 rounded-2">
                        <i class="bi bi-person-plus me-1"></i>Create Account
                    </button>
                </form>
            </div>
        </div>

        <!-- Lecturers Table -->
        <div class="col-md-8">
            <div class="dashboard-card p-0 overflow-hidden">
                <div class="p-4 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-3">
                    <div class="card-header-title mb-0">
                        <i class="bi bi-people text-primary"></i><?php echo $tab === 'Others' ? 'Administrators and unassigned lecturers' : h(level_label($tab)) . ' lecturers'; ?>
                    </div>
                    <div style="width: 240px;">
                        <div class="input-group">
                            <span class="input-group-text bg-light border-0" style="color:#94A3B8;"><i class="bi bi-search"></i></span>
                            <input type="text" id="lecturerSearch" aria-label="Search staff" class="form-control bg-light border-0" placeholder="Search faculty..." style="font-size:0.88rem; box-shadow:none;">
                        </div>
                    </div>
                </div>

                <nav class="level-tabs px-4 pt-3 mb-0" aria-label="Level">
                    <?php foreach ($tabs as $key => $label): ?>
                        <a href="?level=<?php echo urlencode($key); ?>" class="level-tab text-decoration-none<?php echo $key === $tab ? ' active' : ''; ?>"
                           <?php echo $key === $tab ? 'aria-current="page"' : ''; ?>>
                            <?php echo h($label); ?>
                            <small class="text-level"><?php echo $tab_counts[$key]; ?> staff<?php if ($key !== 'Others' && ($sem = active_semester_for_level($conn, $key))): ?> · <?php echo h($sem['semester_name']); ?><?php endif; ?></small>
                        </a>
                    <?php endforeach; ?>
                </nav>

                <?php if ($lecturers): ?>
                <div class="table-responsive">
                <table class="table table-hover mb-0" id="lecturerTable">
                    <thead class="table-custom-header">
                        <tr>
                            <th class="ps-4">#</th>
                            <th>Faculty Profile</th>
                            <th><?php echo $tab === 'Others' ? 'Assigned Subjects' : 'Level → Subjects'; ?></th>
                            <th>Created</th>
                            <th class="text-center pe-4" style="min-width: 170px;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $i = 1; foreach ($lecturers as $row): $mine = $assign[(int)$row['id']] ?? []; ?>
                        <tr>
                            <td class="ps-4 text-muted" style="font-size:0.8rem;"><?php echo $i++; ?></td>
                            <td>
                                <strong class="text-dark d-block"><?php echo h($row['full_name']); ?>
                                    <?php if ($row['role'] === 'admin'): ?><span class="badge bg-dark ms-1" style="font-size:0.72rem;">Administrator</span><?php endif; ?>
                                </strong>
                                <span class="text-muted" style="font-size:0.75rem;"><i class="bi bi-envelope me-1"></i><?php echo h($row['email']); ?></span>
                            </td>
                            <td>
                                <?php if ($tab !== 'Others' && isset($mine[$tab])): ?>
                                    <span class="staff-level"><?php echo h(level_label($tab)); ?></span>
                                    <ul class="staff-subjects">
                                        <?php foreach ($mine[$tab] as $s): ?>
                                            <li><strong><?php echo h($s['code']); ?></strong> <?php echo h($s['name']); ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                    <?php $others = array_diff(array_keys($mine), [$tab]); if ($others): ?>
                                        <span class="staff-also">Also teaches: <?php echo h(implode(', ', array_map(fn($lv) => level_label($lv) . ' (' . count($mine[$lv]) . ')', $others))); ?></span>
                                    <?php endif; ?>
                                <?php elseif ($row['role'] === 'admin'): ?>
                                    <span class="staff-also">Administrator</span>
                                <?php else: ?>
                                    <span class="staff-also">No subjects in a current intake</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge" style="background:#F1F5F9; color:#475569;">
                                    <?php echo date('d M Y', strtotime($row['created_at'])); ?>
                                </span>
                            </td>
                            <td class="text-center pe-4">
                                <div class="d-flex gap-2 justify-content-center flex-wrap">
                                    <button type="button" class="btn btn-action btn-edit"
                                            data-bs-toggle="modal" data-bs-target="#editStaffModal"
                                            data-id="<?php echo (int)$row['id']; ?>"
                                            data-name="<?php echo h($row['full_name']); ?>"
                                            data-email="<?php echo h($row['email']); ?>">
                                        <i class="bi bi-pencil-square me-1"></i>Edit
                                    </button>
                                <?php if ($row['role'] === 'lecturer'): ?>
                                    <button class="btn btn-action btn-reset"
                                            data-bs-toggle="modal"
                                            data-bs-target="#resetModal"
                                            data-id="<?php echo $row['id']; ?>"
                                            data-name="<?php echo h($row['full_name']); ?>">
                                        <i class="bi bi-key me-1"></i>Reset
                                    </button>

                                    <!-- FIX: Changed GET link to secure POST form to prevent CSRF -->
                                    <form method="POST" class="d-inline m-0" onsubmit="return confirm('⚠️ Delete <?php echo h($row['full_name']); ?>? Their audit history, past sessions and teaching record are kept; their subjects this semester become unassigned and upcoming sessions will be declined.');">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="delete_id" value="<?php echo $row['id']; ?>">
                                        <button type="submit" name="delete_lecturer" class="btn btn-action btn-delete">
                                            <i class="bi bi-trash me-1"></i>Delete
                                        </button>
                                    </form>
                                <?php elseif ((int)$row['id'] === (int)$_SESSION['user_id']): ?>
                                    <span class="text-muted align-self-center" style="font-size:0.78rem;">You: password under Change Password</span>
                                <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php else: ?>
                    <div class="p-5 text-center text-muted">
                        <i class="bi bi-person-x" style="font-size:2.5rem; opacity:0.3;"></i>
                        <p class="mt-3 mb-0">No staff accounts found.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

    </div>
    </div>
<?php
// Modals and page scripts: page_end.php prints them after Bootstrap.
ob_start();
?>
<!-- Reset Password Modal -->
<div class="modal fade" id="resetModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:12px; border:none;">
            <div class="modal-header" style="background:#F8FAFC; border-bottom:1px solid #E2E8F0; border-radius:12px 12px 0 0;">
                <h5 class="modal-title fw-bold" style="color:#1A3A5C;">
                    <i class="bi bi-key me-2 text-warning"></i>Reset Faculty Password
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <?php echo csrf_field(); ?>
                <div class="modal-body p-4">
                    <input type="hidden" name="lec_id" id="modal_lec_id">
                    <div class="alert py-2 mb-4 d-flex align-items-center gap-2" style="background:#FFFBEB; border:1px solid #FDE68A; color:#92400E; font-size:0.85rem;">
                        <i class="bi bi-person-badge fs-5"></i>
                        <div>Resetting password for: <strong id="modal_lec_name"></strong></div>
                    </div>
                    <p class="mb-0 small text-muted">A one-time temporary password will be emailed to them (or shown to you once if email fails). Their current password stops working, and they must choose a new one at next login.</p>
                </div>
                <div class="modal-footer" style="background:#F8FAFC; border-top:1px solid #E2E8F0; border-radius:0 0 12px 12px;">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="reset_password" class="btn btn-warning" style="font-weight:600; color:#92400E;">
                        <i class="bi bi-key me-1"></i>Confirm Reset
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Staff Modal -->
<div class="modal fade" id="editStaffModal" tabindex="-1" aria-labelledby="editStaffTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="staff_id" id="edit_staff_id">
            <div class="modal-header">
                <h5 class="modal-title" id="editStaffTitle"><i class="bi bi-pencil-square me-2"></i>Edit Staff Account</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="edit_staff_name">Full Name</label>
                    <input type="text" name="full_name" id="edit_staff_name" class="form-control" maxlength="100" required>
                </div>
                <div class="mb-2">
                    <label class="form-label" for="edit_staff_email">Sign-in Email</label>
                    <input type="email" name="email" id="edit_staff_email" class="form-control" maxlength="100" required>
                </div>
                <p class="small text-muted mb-0">The password doesn't change. If you change the email, they sign in with the new one from now on, and they get a notification about the change.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" name="edit_staff" class="btn btn-primary-custom">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
document.getElementById('editStaffModal').addEventListener('show.bs.modal', function (e) {
    const btn = e.relatedTarget;
    document.getElementById('edit_staff_id').value    = btn.dataset.id;
    document.getElementById('edit_staff_name').value  = btn.dataset.name;
    document.getElementById('edit_staff_email').value = btn.dataset.email;
});

document.getElementById('lecturerSearch').addEventListener('input', function () {
    const q = this.value.toLowerCase();
    document.querySelectorAll('#lecturerTable tbody tr').forEach(row => {
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
});

document.getElementById('resetModal').addEventListener('show.bs.modal', function (e) {
    const btn = e.relatedTarget;
    document.getElementById('modal_lec_id').value   = btn.dataset.id;
    document.getElementById('modal_lec_name').textContent = btn.dataset.name;
});
</script>
<?php $page_scripts = ob_get_clean(); require '../includes/page_end.php'; ?>

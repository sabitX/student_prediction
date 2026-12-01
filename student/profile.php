<?php
// ── My Details: a student's own contact details and email settings ──────
// The student keeps their phone number and a personal email up to date
// here instead of asking Support, and chooses whether they get an email
// when a lecturer posts their marks (students.*, migration 021). Their
// name, student ID, programme, year and university email belong to the
// admin office and are shown read-only.
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';
require '../includes/audit.php';
require_once '../includes/flash.php';

const PHONE_MAX = 20;

$user_id = (int)$_SESSION['user_id'];
$stmt = mysqli_prepare($conn, "SELECT s.*, c.course_name AS course, u.full_name, u.email
                               FROM students s JOIN courses c ON c.id = s.course_id JOIN users u ON u.id = s.user_id
                               WHERE s.user_id = ?");
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$student = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);
if (!$student) {
    require '../includes/no_student_profile.php';
    exit();
}

$flash   = flash_take();
$success = $flash['success'] ?? '';
$error   = '';
$form    = ['phone' => $student['phone'] ?? '', 'personal_email' => $student['personal_email'] ?? ''];

// A phone number: digits with optional +, spaces, dashes, dots and
// brackets; 7 to 15 digits. Returns [cleaned, error].
function clean_phone($raw) {
    $phone = trim(preg_replace('/\s+/', ' ', (string)$raw));
    if ($phone === '') return ['', ''];
    $digits = preg_replace('/\D/', '', $phone);
    if (mb_strlen($phone) > PHONE_MAX || !preg_match('/^\+?[0-9 ().\-]+$/', $phone) || strlen($digits) < 7 || strlen($digits) > 15) {
        return [$phone, "Enter a phone number of 7 to 15 digits, for example +60 12-345 6789."];
    }
    return [$phone, ''];
}

if (isset($_POST['save_contact'])) {
    $form = ['phone' => post_string('phone'), 'personal_email' => trim(post_string('personal_email'))];
    [$phone, $phone_error] = clean_phone($form['phone']);
    $personal = mb_strtolower($form['personal_email']);
    if (!csrf_verify()) {
        $error = "Your session expired. Please try again.";
    } elseif ($phone_error !== '') {
        $error = $phone_error;
    } elseif ($personal !== '' && (mb_strlen($personal) > 100 || !filter_var($personal, FILTER_VALIDATE_EMAIL))) {
        $error = "Enter a valid personal email address, or leave it blank.";
    } elseif ($personal !== '' && $personal === mb_strtolower($student['email'])) {
        $error = "That is your university email. Enter a different address (for example Gmail), or leave it blank.";
    } else {
        $changes = [];
        foreach (['Phone' => [$student['phone'], $phone], 'Personal email' => [$student['personal_email'], $personal]] as $label => [$before, $after]) {
            if ((string)$before !== $after) {
                $changes[] = "$label: " . ($before === null || $before === '' ? '—' : $before) . ' → ' . ($after === '' ? '—' : $after);
            }
        }
        if (!$changes) {
            $success = "Nothing changed.";
        } else {
            $phone_value    = $phone === '' ? null : $phone;
            $personal_value = $personal === '' ? null : $personal;
            $stmt = mysqli_prepare($conn, "UPDATE students SET phone = ?, personal_email = ?, contact_updated_at = NOW() WHERE id = ?");
            mysqli_stmt_bind_param($stmt, "ssi", $phone_value, $personal_value, $student['id']);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            audit_log($conn, 'Contact details updated', "Student: {$student['student_id']} | " . implode('; ', $changes));
            $success = "Your contact details were saved.";
        }
    }
}

if (isset($_POST['save_settings'])) {
    if (!csrf_verify()) {
        $error = "Your session expired. Please try again.";
    } else {
        $email_marks = isset($_POST['email_marks']) ? 1 : 0;
        $stmt = mysqli_prepare($conn, "UPDATE students SET email_marks = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "ii", $email_marks, $student['id']);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        $success = $email_marks ? "You'll get an email when your marks are posted." : "Marks emails are off. New marks still show in the notification bell.";
    }
}

redirect_after_success($success, $error);
require_once '../includes/mailer.php';

$page_title    = 'My Details';
$page_h1_shown = true;
$page_styles   = <<<'CSS'
        .details-list { display: grid; grid-template-columns: minmax(120px, auto) 1fr; gap: 10px 20px; margin: 0; font-size: 0.9rem; }
        .details-list dt { color: #55606B; font-weight: 500; }
        .details-list dd { margin: 0; color: #1A3A5C; font-weight: 600; overflow-wrap: anywhere; }
        .settings-switch { padding-left: 3.4em; }
        .settings-switch .form-check-input { width: 2.6em; height: 1.35em; margin-top: 0.1em; margin-left: -3.4em; cursor: pointer; }
        .settings-switch .form-check-input:checked { background-color: #0D7377; border-color: #0D7377; }
        .settings-switch .form-check-input:focus { border-color: #0D7377; box-shadow: 0 0 0 3px rgba(13,115,119,0.2); }
        .settings-switch .form-check-label { cursor: pointer; font-weight: 600; color: #1A3A5C; }
        .settings-help { font-size: 0.82rem; color: #55606B; margin: 4px 0 0 3.4em; }
        [data-bs-theme="dark"] .details-list dt, [data-bs-theme="dark"] .settings-help { color: #A8B3C2 !important; }
        [data-bs-theme="dark"] .details-list dd, [data-bs-theme="dark"] .settings-switch .form-check-label { color: #E2E8F0 !important; }
        @media (max-width: 575.98px) { .details-list { grid-template-columns: 1fr; gap: 2px; } .details-list dd { margin-bottom: 10px; } }
CSS;
require '../includes/page_start.php';
?>
    <div class="page-header">
        <div>
            <h1>My Details</h1>
            <p>Keep your contact details up to date and choose which emails you get.</p>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-7">
            <!-- Editable: phone and personal email -->
            <div class="dashboard-card">
                <div class="card-header-title"><i class="bi bi-telephone text-primary"></i>Contact details</div>
                <p class="text-muted" style="font-size:0.85rem; margin-top:-8px;">
                    The admin office and your lecturers use these to reach you if your university email isn't working. Both are optional.
                </p>
                <form method="POST" novalidate>
                    <?php echo csrf_field(); ?>
                    <div class="mb-3">
                        <label class="form-label" for="phone">Phone number</label>
                        <input type="tel" class="form-control" id="phone" name="phone" maxlength="<?php echo PHONE_MAX; ?>" autocomplete="tel"
                               value="<?php echo h($form['phone']); ?>" placeholder="+60 12-345 6789" aria-describedby="phoneHelp">
                        <small id="phoneHelp" class="text-muted">Include the country code if it isn't a Malaysian number.</small>
                    </div>
                    <div class="mb-4">
                        <label class="form-label" for="personal_email">Personal email</label>
                        <input type="email" class="form-control" id="personal_email" name="personal_email" maxlength="100" autocomplete="email"
                               value="<?php echo h($form['personal_email']); ?>" placeholder="name@gmail.com" aria-describedby="personalHelp">
                        <small id="personalHelp" class="text-muted">Not your university email. SPTS emails still go to <?php echo h($student['email']); ?>.</small>
                    </div>
                    <button type="submit" name="save_contact" class="btn btn-primary-custom px-4"><i class="bi bi-check-lg me-1"></i>Save contact details</button>
                    <?php if ($student['contact_updated_at']): ?>
                        <div class="text-muted small mt-2">Last changed <?php echo date('j M Y', strtotime($student['contact_updated_at'])); ?></div>
                    <?php endif; ?>
                </form>
            </div>

            <!-- Email settings -->
            <div class="dashboard-card" id="email-settings">
                <div class="card-header-title"><i class="bi bi-envelope-paper text-primary"></i>Email settings</div>
                <form method="POST">
                    <?php echo csrf_field(); ?>
                    <div class="form-check form-switch settings-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="email_marks" name="email_marks" value="1" <?php echo (int)$student['email_marks'] ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="email_marks">Email me when my marks are posted</label>
                    </div>
                    <p class="settings-help">When a lecturer enters or changes your marks, you get one email with that subject's marks as they stand. New marks always show in the notification bell, whatever you choose here.</p>
                    <p class="settings-help">Early warnings about a subject at risk are always emailed.</p>
                    <?php if (!mail_is_configured()): ?>
                        <p class="settings-help"><i class="bi bi-info-circle me-1"></i>Email isn't set up on this server yet, so nothing is sent for now.</p>
                    <?php endif; ?>
                    <button type="submit" name="save_settings" class="btn btn-primary-custom px-4 mt-3"><i class="bi bi-check-lg me-1"></i>Save settings</button>
                </form>
            </div>
        </div>

        <div class="col-lg-5">
            <!-- Read-only: kept by the admin office -->
            <div class="dashboard-card">
                <div class="card-header-title"><i class="bi bi-person-badge text-primary"></i>Student record</div>
                <dl class="details-list">
                    <dt>Name</dt><dd><?php echo h($student['full_name']); ?></dd>
                    <dt>Student ID</dt><dd><?php echo h($student['student_id']); ?></dd>
                    <dt>Programme</dt><dd><?php echo h($student['course']); ?></dd>
                    <dt>Year of study</dt><dd>Year <?php echo (int)$student['year_of_study']; ?></dd>
                    <dt>University email</dt><dd><?php echo h($student['email']); ?></dd>
                </dl>
                <p class="text-muted mt-3 mb-0" style="font-size:0.82rem;">
                    The admin office keeps these. If something is wrong, use <a href="contact_admin.php">Support</a>.
                </p>
            </div>
            <div class="dashboard-card">
                <div class="card-header-title"><i class="bi bi-shield-lock text-primary"></i>Password</div>
                <p class="text-muted" style="font-size:0.85rem;">Change the password you sign in with.</p>
                <a href="../auth/change_password.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-key me-1"></i>Change password</a>
            </div>
        </div>
    </div>
<?php require '../includes/page_end.php'; ?>

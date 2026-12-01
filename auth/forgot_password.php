<?php
// Forgot password: emails a one-time reset link (includes/password_reset.php).
// The answer is the same whether or not the email has an account, so the
// page can't be used to find out who is registered.
require '../includes/session.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/login_throttle.php';
require '../includes/password_reset.php';
require '../includes/auth_shell.php';

if (isset($_SESSION['user_id'])) { header('Location: change_password.php'); exit(); }

$portal = (($_GET['portal'] ?? $_POST['portal'] ?? '') === 'staff') ? 'staff' : 'student';
$error = '';
$sent  = false;
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    if (!csrf_verify()) {
        $error = 'Your session expired. Please try again.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (login_is_throttled($conn, $email, 'reset', 3)) {
        $error = 'Too many reset requests. Please wait ' . LOGIN_WINDOW_MINUTES . ' minutes and try again.';
    } else {
        login_record_failed_attempt($conn, $email, 'reset');   // counts requests per email + IP
        $stmt = mysqli_prepare($conn, "SELECT id, full_name, email, is_suspended FROM users WHERE email = ?");
        mysqli_stmt_bind_param($stmt, "s", $email);
        mysqli_stmt_execute($stmt);
        $user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($user && !$user['is_suspended']) {
            $token = password_reset_create($conn, $user['id']);
            send_password_reset_mail($user['email'], $user['full_name'], $token);
        }
        $sent = true;
    }
}

auth_shell_start('Forgot password', 'Forgot your password?', 'We will email you a link to choose a new one.');

if ($sent) {
    auth_alert('success', 'envelope-check-fill', 'If an account uses ' . $email . ', a reset link is on its way. It works once and expires in ' . PASSWORD_RESET_MINUTES . ' minutes. Check your spam folder too.');
} else {
    if ($error) auth_alert('danger', 'exclamation-circle-fill', $error); ?>
        <form method="POST" action="forgot_password.php" novalidate>
            <?php echo csrf_field(); ?>
            <input type="hidden" name="portal" value="<?php echo h($portal); ?>">
            <div class="mb-4">
                <label class="form-label" for="email">Email address you sign in with</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                    <input type="email" name="email" id="email" class="form-control" required autofocus autocomplete="username" maxlength="100" value="<?php echo h($email); ?>">
                </div>
            </div>
            <button type="submit" class="btn btn-primary-custom w-100"><i class="bi bi-send me-2"></i>Send reset link</button>
        </form>
<?php } ?>
        <div class="text-center mt-3" style="font-size:0.8rem;">
            <span class="text-muted">No access to that email?</span>
            <a href="contact_admin.php?topic=forgot_password<?php echo $portal === 'staff' ? '&amp;portal=staff' : ''; ?>" class="link-custom"><i class="bi bi-headset me-1"></i>Contact the admin</a>
        </div>
<?php auth_shell_end();

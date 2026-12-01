<?php
// Reset password from an emailed link (see auth/forgot_password.php).
require '../includes/session.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/passwords.php';
require '../includes/password_reset.php';
require '../includes/auth_shell.php';

$token = is_string($_GET['token'] ?? $_POST['token'] ?? null) ? ($_GET['token'] ?? $_POST['token']) : '';
$reset = password_reset_lookup($conn, $token);
$error = '';

if ($reset && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $new     = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $confirm = is_string($_POST['confirm'] ?? null) ? $_POST['confirm'] : '';
    if (!csrf_verify()) {
        $error = 'Your session expired. Please try again.';
    } elseif ($new !== $confirm) {
        $error = 'The two passwords do not match.';
    } elseif (($policy = password_policy_error($new)) !== null && $policy !== '') {
        $error = $policy;
    } else {
        password_reset_complete($conn, $reset, $new);
        $_SESSION['flash'] = ['success' => 'Your password has been changed. Sign in with your new password.'];
        header('Location: login.php' . ($reset['role'] === 'student' ? '' : '?portal=staff'), true, 303);
        exit();
    }
}

auth_shell_start('Reset password', 'Choose a new password', $reset ? 'For ' . $reset['email'] : 'Nilai University SPTS');

if (!$reset) {
    auth_alert('warning', 'exclamation-triangle-fill', 'This reset link is invalid, already used or expired. Links last ' . PASSWORD_RESET_MINUTES . ' minutes.');
    echo '<a href="forgot_password.php" class="btn btn-primary-custom w-100"><i class="bi bi-arrow-repeat me-2"></i>Send a new link</a>';
} else {
    if ($error) auth_alert('danger', 'exclamation-circle-fill', $error); ?>
        <form method="POST" action="reset_password.php">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="token" value="<?php echo h($token); ?>">
            <input type="email" name="email" value="<?php echo h($reset['email']); ?>" autocomplete="username" hidden>
            <div class="mb-3">
                <label class="form-label" for="passwordField">New password</label>
                <input type="password" name="password" id="passwordField" class="form-control" required minlength="<?php echo PASSWORD_MIN_LENGTH; ?>" autocomplete="new-password" aria-describedby="pwRule" autofocus>
                <div class="form-text" id="pwRule"><?php echo h(PASSWORD_RULE_TEXT); ?></div>
            </div>
            <div class="mb-4">
                <label class="form-label" for="confirmField">Confirm new password</label>
                <input type="password" name="confirm" id="confirmField" class="form-control" required autocomplete="new-password">
            </div>
            <button type="submit" class="btn btn-primary-custom w-100"><i class="bi bi-check2-circle me-2"></i>Save new password</button>
        </form>
<?php }
auth_shell_end();

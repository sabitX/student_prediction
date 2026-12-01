<?php
require '../includes/session.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/login_throttle.php';

$error = '';

// Confirmation carried over from another page (e.g. after registering).
require '../includes/flash.php';
$notice = flash_take()['success'] ?? '';

// session.php sets this flag when an idle session is ended.
if (!empty($_SESSION['timed_out'])) {
    $notice = "You were signed out after " . SESSION_IDLE_MINUTES . " minutes of inactivity. Please sign in again.";
    unset($_SESSION['timed_out']);
}

// config.php sets this when the signed-in account was deleted, its role
// changed, or its password was changed elsewhere (e.g. reset by an admin).
if (!empty($_SESSION['account_changed'])) {
    $notice = "You were signed out because your account details changed. Please sign in again.";
    unset($_SESSION['account_changed']);
}

// Which portal is this? Both share the users table, but each one only
// signs in its own roles: students here, admins/lecturers on ?portal=staff.
$portal = (($_GET['portal'] ?? $_POST['portal'] ?? '') === 'staff') ? 'staff' : 'student';
$portal_roles = $portal === 'staff' ? ['admin', 'lecturer'] : ['student'];

// Set when the password is right but the account belongs to the other
// portal, so the page can link there.
$wrong_portal = false;

// If already logged in, redirect to appropriate dashboard
if (isset($_SESSION['user_id'])) {
    if ($_SESSION['role'] === 'admin') header("Location: ../admin/admin_dashboard.php");
    elseif ($_SESSION['role'] === 'lecturer') header("Location: ../lecturer/lecturer_dashboard.php");
    else header("Location: ../student/student_dashboard.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (!csrf_verify()) {
        $error = "Your session expired. Please try again.";
    } else {
    $email    = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if (empty($email) || empty($password)) {
        $error = "Please enter both email and password.";
    } elseif (login_is_throttled($conn, $email)) {
        $error = "Too many failed attempts. Please wait " . LOGIN_WINDOW_MINUTES . " minutes and try again.";
    } else {
        // BR-42: Using Prepared Statements to prevent SQL Injection
        $stmt = mysqli_prepare($conn, "SELECT id, full_name, password_hash, role, must_change_password, is_suspended, last_login_at FROM users WHERE email = ?");
        mysqli_stmt_bind_param($stmt, "s", $email);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);

        if ($row = mysqli_fetch_assoc($result)) {
            $password_ok = password_verify($password, $row['password_hash']);
            if ($password_ok && !in_array($row['role'], $portal_roles, true)) {
                // Correct password, wrong door: don't sign in here.
                $wrong_portal = true;
                $error = $portal === 'staff'
                    ? "This sign-in is for staff and administrators only. Students, please use the student login."
                    : "This sign-in is for students only. Staff and administrators, please use the staff sign-in.";
            } elseif ($password_ok && $row['is_suspended']) {
                // Suspended by an admin (admin/accounts.php): no sign-in.
                $error = "This account is suspended. Please contact the administrator through Support.";
            } elseif ($password_ok) {
                login_clear_attempts($conn, $email);
                $stmt_seen = mysqli_prepare($conn, "UPDATE users SET last_login_at = NOW() WHERE id = ?");
                mysqli_stmt_bind_param($stmt_seen, "i", $row['id']);
                mysqli_stmt_execute($stmt_seen);
                mysqli_stmt_close($stmt_seen);

                // Issue a fresh session ID on login so a pre-login session
                // (e.g. one an attacker could have fixed) is never reused
                // for an authenticated session.
                session_regenerate_id(true);
                unset($_SESSION['csrf_token']);   // fresh token for the signed-in session
                $_SESSION['pw_fp'] = hash('sha256', $row['password_hash']);
                $_SESSION['user_id'] = $row['id'];
                $_SESSION['full_name'] = $row['full_name'];
                $_SESSION['role'] = $row['role'];
                $_SESSION['last_activity'] = time();
                if ($row['last_login_at'] === null) $_SESSION['first_login'] = true;   // welcome tips (page_start.php)

                // First sign-in after a month ends: archive last month's audit
                // log (PDF to the admins, then removed). Runs after this
                // response, and only when a month is due.
                require_once '../includes/audit_archive.php';
                audit_archive_after_response($conn);

                // Admin-issued temporary password: must be replaced first.
                if ($row['must_change_password']) {
                    $_SESSION['must_change_password'] = true;
                    header("Location: change_password.php");
                    exit();
                }

                if ($row['role'] === 'admin') header("Location: ../admin/admin_dashboard.php");
                elseif ($row['role'] === 'lecturer') header("Location: ../lecturer/lecturer_dashboard.php");
                else header("Location: ../student/student_dashboard.php");
                exit();
            } else {
                login_record_failed_attempt($conn, $email);
                $error = "Invalid email or password.";
            }
        } else {
            // No such account: still do one bcrypt check (against a hash of
            // a random string), so the response takes as long as a wrong
            // password and timing can't reveal which emails are registered.
            password_verify($password, '$2y$10$r4.5BQH5Hx.IC8JOjkH38O9LjWbS/dkqJdjdwoJDqeY8UR8Yj0Cjy');
            login_record_failed_attempt($conn, $email);
            $error = "Invalid email or password.";
        }
        mysqli_stmt_close($stmt);
    }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $portal === 'staff' ? 'Staff Login' : 'Login'; ?> | SPTS Nilai University</title>
    <script>(function(){try{if(localStorage.getItem('spts-theme')==='dark')document.documentElement.setAttribute('data-bs-theme','dark');}catch(e){}})();</script>
    <link href="../assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link href="../assets/css/fonts.css?v=1" rel="stylesheet">
    <link href="../assets/css/dark-mode.css?v=14" rel="stylesheet">
    <link href="../assets/css/app.css?v=26" rel="stylesheet">
    <link rel="icon" href="../assets/images/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="icon" href="../assets/images/favicon.ico" sizes="any">
    <link rel="apple-touch-icon" href="../assets/images/apple-touch-icon.png">
    <link href="../assets/css/auth.css?v=1" rel="stylesheet">
</head>
<body class="has-site-footer">

<div class="bg-logo"></div>

<button type="button" class="theme-toggle theme-toggle-floating" onclick="toggleTheme()" title="Toggle dark mode">
    <i class="bi bi-moon-stars-fill theme-toggle-icon"></i>
</button>

<div class="container d-flex flex-column align-items-center px-3">
    <div class="login-card">

        <div class="text-center">
            <img src="../assets/images/nilai_logo_nav.png" class="login-logo" alt="Nilai University" width="102" height="46">
            <h1 class="login-title">Student Performance<br>Tracking System</h1>
            <p class="login-subtitle">
                <?php echo $portal === 'staff' ? 'Nilai University — Staff & Admin sign in' : 'Nilai University — Sign in to your account'; ?>
            </p>
        </div>

        <nav class="portal-switch" aria-label="Choose who is signing in">
            <a href="login.php" class="<?php echo $portal === 'student' ? 'active' : ''; ?>"<?php echo $portal === 'student' ? ' aria-current="page"' : ''; ?>><i class="bi bi-mortarboard me-1"></i>Student</a>
            <a href="login.php?portal=staff" class="<?php echo $portal === 'staff' ? 'active' : ''; ?>"<?php echo $portal === 'staff' ? ' aria-current="page"' : ''; ?>><i class="bi bi-person-badge me-1"></i>Staff &amp; Admin</a>
        </nav>

        <?php if ($notice): ?>
            <div class="alert alert-info py-2 d-flex align-items-center gap-2" style="font-size: 0.85rem;">
                <i class="bi bi-info-circle-fill"></i>
                <?php echo h($notice); ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger py-2 d-flex align-items-center gap-2" style="font-size: 0.85rem;">
                <i class="bi bi-exclamation-circle-fill"></i>
                <div>
                    <?php echo h($error); ?>
                    <?php if ($wrong_portal): ?>
                        <a href="<?php echo $portal === 'staff' ? 'login.php' : 'login.php?portal=staff'; ?>" class="alert-link d-block mt-1">
                            <?php echo $portal === 'staff' ? 'Go to student login' : 'Go to staff sign-in'; ?> <i class="bi bi-arrow-right"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <form method="POST" action="login.php<?php echo $portal === 'staff' ? '?portal=staff' : ''; ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="portal" value="<?php echo h($portal); ?>">

            <div class="mb-3">
                <label class="form-label" for="email">Email Address</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                    <input type="email" name="email" id="email" class="form-control" placeholder="Enter your email address" required autofocus autocomplete="username" maxlength="100"
                           value="<?php echo h($_POST['email'] ?? ''); ?>">
                </div>
            </div>

            <div class="mb-4">
                <div class="d-flex justify-content-between align-items-center">
                    <label class="form-label mb-0" for="passwordField">Password</label>
                    <a href="forgot_password.php<?php echo $portal === 'staff' ? '?portal=staff' : ''; ?>" class="link-custom" style="font-size: 0.8rem; font-weight: 600;">
                        <i class="bi bi-question-circle me-1"></i>Forgot password?
                    </a>
                </div>
                <div class="input-group mt-1">
                    <span class="input-group-text"><i class="bi bi-lock"></i></span>
                    <input type="password" name="password" id="passwordField" class="form-control" placeholder="Enter your password" required autocomplete="current-password">
                    <button type="button" class="input-group-text toggle-pw" onclick="togglePassword(this)" aria-label="Show password" aria-controls="passwordField">
                        <i class="bi bi-eye" id="eyeIcon"></i>
                    </button>
                </div>
            </div>

            <button type="submit" class="btn btn-primary-custom w-100">
                <i class="bi bi-box-arrow-in-right me-2"></i>Sign In
            </button>
        </form>

        <div class="divider">or</div>

        <?php if ($portal === 'staff'): ?>
        <div class="text-center" style="font-size: 0.8rem;">
            <span class="text-muted">New lecturer?</span>
            <a href="request_account.php" class="link-custom">Request an account</a>
        </div>
        <?php else: ?>
        <div class="text-center" style="font-size: 0.85rem;">
            <?php if (registration_open()): ?>
                <span class="text-muted">Don't have an account?</span>
                <a href="register.php" class="link-custom">Register here</a>
            <?php else: ?>
                <span class="text-muted">New student?</span>
                <a href="request_student_account.php" class="link-custom">Request an account</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="text-center mt-3" style="font-size: 0.8rem;">
            <span class="text-muted">Can't sign in?</span>
            <a href="contact_admin.php?topic=cannot_login<?php echo $portal === 'staff' ? '&amp;portal=staff' : ''; ?>" class="link-custom"><i class="bi bi-headset me-1"></i>Contact the admin</a>
        </div>

    </div>

    <div class="login-foot">
        <a href="../index.php" class="link-custom"><i class="bi bi-arrow-left me-1"></i>Back to Home</a>
    </div>
</div>
<?php require '../includes/site_footer.php'; ?>

<script>
function togglePassword(btn) {
    const passField = document.getElementById('passwordField');
    const eyeIcon = document.getElementById('eyeIcon');
    const show = passField.type === 'password';
    passField.type = show ? 'text' : 'password';
    eyeIcon.classList.replace(show ? 'bi-eye' : 'bi-eye-slash', show ? 'bi-eye-slash' : 'bi-eye');
    btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
}
</script>
<script src="../assets/js/theme-toggle.js?v=2"></script>
<script src="../assets/js/app.js?v=5"></script>
</body>
</html>
<?php
require '../includes/session.php';
require '../config/config.php';

// ── Terms of use (public) ───────────────────────────────────────────────
// The rules for using SPTS, in plain language, written from what the system
// actually does (accounts made by administrators, marks entered by
// lecturers, 30-minute idle sign-out, audit log). Linked from the landing
// page footer. Same layout as privacy.php.

$back      = '../index.php';
$back_text = 'Back to Home';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Terms of Use | SPTS Nilai University</title>
    <script>(function(){try{if(localStorage.getItem('spts-theme')==='dark')document.documentElement.setAttribute('data-bs-theme','dark');}catch(e){}})();</script>
    <link href="../assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="../assets/css/dark-mode.css?v=14" rel="stylesheet">
    <link href="../assets/css/app.css?v=18" rel="stylesheet">
    <link rel="icon" href="../assets/images/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="icon" href="../assets/images/favicon.ico" sizes="any">
    <link rel="apple-touch-icon" href="../assets/images/apple-touch-icon.png">
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { font-family: 'Inter', system-ui, sans-serif; background: #E6E8E2; color: #1A1A2E; margin: 0; padding: 40px 20px; }
        .notice-card { max-width: 780px; margin: 0 auto; background: #fff; border: 1px solid #E2E8F0; border-radius: 14px; padding: 40px; box-shadow: 0 10px 36px rgba(26,58,92,0.08); }
        @media (max-width: 575.98px) { .notice-card { padding: 26px 20px; } }
        h1 { font-size: 1.5rem; font-weight: 700; color: #1A3A5C; }
        h2 { font-size: 1.05rem; font-weight: 700; color: #1A3A5C; margin-top: 28px; }
        p, li { font-size: 0.9rem; line-height: 1.6; color: #334155; }
        .link-custom { color: #0D7377; text-decoration: none; font-weight: 600; }
        .link-custom:hover { text-decoration: underline; color: #0a5e62; }
        [data-bs-theme="dark"] h1, [data-bs-theme="dark"] h2 { color: #E2E8F0; }
        [data-bs-theme="dark"] p, [data-bs-theme="dark"] li { color: #CBD5E1; }
    </style>
</head>
<body class="has-site-footer">

<button type="button" class="theme-toggle theme-toggle-floating" onclick="toggleTheme()" title="Toggle dark mode">
    <i class="bi bi-moon-stars-fill theme-toggle-icon"></i>
</button>

<main class="notice-card">
    <h1><i class="bi bi-file-earmark-text me-2"></i>Terms of Use</h1>
    <p class="text-muted mb-0">Student Performance Tracking System (SPTS), Nilai University</p>

    <h2>What this covers</h2>
    <p>These terms are the rules for using SPTS. By signing in, you agree to follow them. How SPTS handles your
       personal data is explained separately in the <a class="link-custom" href="privacy.php">Privacy Notice</a>.</p>

    <h2>Who can use SPTS</h2>
    <p>SPTS is for Nilai University students, lecturers and administrators. Accounts are created by an administrator,
       either directly or after a request through Request Account. Each account is for one person only.</p>

    <h2>Your account</h2>
    <ul>
        <li>Keep your password private, and do not let anyone else sign in as you.</li>
        <li>Change the temporary password you are given the first time you sign in.</li>
        <li>Sign out when you finish, especially on a shared computer. SPTS also signs you out after 30 minutes without activity.</li>
        <li>If you think someone else has used your account, tell an administrator through <a class="link-custom" href="contact_admin.php">Contact Admin</a> straight away.</li>
    </ul>

    <h2>Using SPTS properly</h2>
    <ul>
        <li>Use SPTS only for your own studies, teaching or administration work.</li>
        <li>Only look at the records your role gives you. Do not try to reach other people's records or parts of the system that are not meant for you.</li>
        <li>Lecturers: enter and upload only accurate marks for the students in your own classes.</li>
        <li>Do not try to break, overload or get around the security of SPTS.</li>
        <li>Do not share other people's marks or personal details outside SPTS.</li>
    </ul>

    <h2>Marks, results and predictions</h2>
    <ul>
        <li>Marks are entered by lecturers and administrators. Every change is recorded with who made it and when.</li>
        <li>Early warnings and the What-If Calculator are guidance to help you plan. They are not final results, and the calculator saves nothing.</li>
        <li>Your official results are the ones the university confirms. If you think a mark is wrong, ask your lecturer or use
            <a class="link-custom" href="contact_admin.php">Contact Admin</a>.</li>
    </ul>

    <h2>If these terms are broken</h2>
    <p>Administrators can reset or remove an account that is misused, and may report serious misuse to the university.</p>

    <h2>Availability and changes</h2>
    <p>SPTS may sometimes be unavailable while it is being updated. These terms may change as SPTS changes; the
       latest version is always on this page.</p>

    <h2>Questions</h2>
    <p>Ask through <a class="link-custom" href="contact_admin.php">Contact Admin</a> (or Contact Admin in your menu once signed in).</p>

    <div class="text-center mt-4">
        <a href="<?php echo h($back); ?>" class="link-custom"><i class="bi bi-arrow-left me-1"></i><?php echo h($back_text); ?></a>
    </div>
</main>
<?php require '../includes/site_footer.php'; ?>

<script src="../assets/js/theme-toggle.js?v=2"></script>
<script src="../assets/js/app.js?v=5"></script>
</body>
</html>

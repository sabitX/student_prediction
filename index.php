<?php
require 'includes/session.php';
if (isset($_SESSION['user_id'])) {
    if ($_SESSION['role'] == 'admin')        header("Location: admin/admin_dashboard.php");
    elseif ($_SESSION['role'] == 'lecturer') header("Location: lecturer/lecturer_dashboard.php");
    else                                      header("Location: student/student_dashboard.php");
    exit();
}
// index.php — SPTS public landing page (Nilai University).
// A front door, not a brochure: pick Student or Staff, sign in, get help.
// Self-registration (ALLOW_SELF_REGISTRATION in config/env.php) is read
// straight from env.php so this page needs no database connection.
$env_settings      = is_file(__DIR__ . '/config/env.php') ? require __DIR__ . '/config/env.php' : [];
$registration_open = !empty($env_settings['ALLOW_SELF_REGISTRATION']);
unset($env_settings);
$student_join = $registration_open ? ['auth/register.php', 'Register'] : ['auth/request_student_account.php', 'Request an account'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="description" content="Nilai University Student Performance Tracking System: marks, results, early warnings and academic support.">
    <title>SPTS | Student Performance Tracking System | Nilai University</title>
    <script>(function(){try{if(localStorage.getItem('spts-theme')==='dark')document.documentElement.setAttribute('data-bs-theme','dark');}catch(e){}})();</script>
    <link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link href="assets/css/fonts.css?v=1" rel="stylesheet">
    <link href="assets/css/dark-mode.css?v=14" rel="stylesheet">
    <link href="assets/css/app.css?v=26" rel="stylesheet">
    <link rel="icon" href="assets/images/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="icon" href="assets/images/favicon.ico" sizes="any">
    <link rel="apple-touch-icon" href="assets/images/apple-touch-icon.png">
<style>
    @font-face { font-family: "Libre Franklin"; font-style: normal; font-weight: 800; font-display: swap;
                 src: url("assets/fonts/libre-franklin-800-latin.woff2") format("woff2"); }
    body { font-family: 'Inter', system-ui, sans-serif; background: #E6E8E2; color: #1A1A2E; margin: 0; }
    /* Faint university logo behind the page (behind content, never over it) */
    .bg-logo { position: fixed; inset: 0; margin: auto; width: 80vw; height: 80vh; pointer-events: none; z-index: 0;
               background: url('assets/images/nilai_logo.png') center / contain no-repeat; opacity: 0.05; filter: grayscale(100%); }
    main, .site-footer { position: relative; z-index: 1; }
    [data-bs-theme="dark"] .bg-logo { opacity: 0.06; filter: grayscale(100%) invert(1); }
    .skip-link { position: absolute; left: -999px; top: 8px; background: #fff; color: #1A3A5C; padding: 8px 14px; border-radius: 6px; z-index: 200; }
    .skip-link:focus { left: 12px; }

    /* Top bar */
    .top-nav { background: #1A3A5C; padding: 0 28px; height: 58px; display: flex; align-items: center; justify-content: space-between;
               position: sticky; top: 0; z-index: 100; border-bottom: 3px solid #0D7377; }
    .top-nav .brand { display: flex; align-items: center; gap: 12px; font-size: 0.95rem; font-weight: 700; color: #fff; text-decoration: none; }
    .brand-logo-chip { display: inline-flex; background: #fff; border-radius: 6px; padding: 4px 8px; }
    .brand-logo-chip img { height: 30px; width: auto; display: block; }
    .brand-divider { width: 1px; height: 24px; background: rgba(255,255,255,0.3); }
    .nav-links { display: flex; gap: 10px; align-items: center; }
    .btn-signin { background: #0D7377; color: #fff; font-size: 0.85rem; font-weight: 600; padding: 7px 18px; border-radius: 6px; text-decoration: none; }
    .btn-signin:hover, .btn-signin:focus-visible { background: #0a5e62; color: #fff; }

    /* Hero */
    .hero { padding: 72px 0 56px; }
    .hero h1 { font-family: "Libre Franklin", 'Inter', system-ui, sans-serif; font-size: clamp(2.3rem, 4.4vw, 3.8rem); font-weight: 800;
               letter-spacing: -0.03em; color: #1A3A5C; line-height: 1.04; margin-bottom: 16px; }
    .hero-lead { font-size: 1.12rem; line-height: 1.55; color: #475569; margin: 0 0 28px; max-width: 32em; }
    .door-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; max-width: 560px; }
    .door { display: block; background: #fff; border: 1px solid #D6DAD2; border-radius: 12px; padding: 18px 18px 16px;
            text-decoration: none; color: inherit; transition: border-color .18s, box-shadow .18s, transform .18s; }
    .door:hover, .door:focus-visible { border-color: #0D7377; box-shadow: 0 10px 28px -14px rgba(15,23,42,0.35); transform: translateY(-2px); color: inherit; }
    .door:focus-visible { outline: 2px solid #0D7377; outline-offset: 2px; }
    .door .door-icon { width: 40px; height: 40px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center;
                       font-size: 1.15rem; margin-bottom: 10px; }
    .door strong { display: block; font-size: 1.02rem; color: #1A3A5C; }
    .door span.door-sub { display: block; font-size: 0.82rem; color: #55606B; margin-top: 2px; }
    .door .door-go { display: inline-flex; align-items: center; gap: 6px; margin-top: 12px; font-size: 0.85rem; font-weight: 600; color: #0D7377; }
    .door-student .door-icon { background: #EAF0F8; color: #2563EB; }
    .door-staff .door-icon   { background: #E0F4F4; color: #0D7377; }
    .door-extra { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; max-width: 560px; margin-top: 8px; font-size: 0.8rem; }
    .door-extra a { color: #0D6064; font-weight: 600; text-decoration: none; padding-left: 4px; }
    .door-extra a:hover { text-decoration: underline; }
    .hero-shot { width: 100%; max-width: 600px; height: auto; border-radius: 12px; display: block; margin-left: auto;
                 box-shadow: 0 0 0 1px rgba(0,0,0,0.06), 0 24px 60px rgba(0,0,0,0.18); }

    /* What you can do */
    .roles { padding: 8px 0 64px; }
    .roles-panel { display: grid; grid-template-columns: repeat(3, 1fr); background: #fff; border: 1px solid #DCDFD7; border-radius: 14px; }
    .role-col { padding: 30px 30px 26px; }
    .role-col + .role-col { border-left: 1px solid #E6E8E2; }
    .role-col h2 { font-size: 1.05rem; font-weight: 700; color: #1A3A5C; display: flex; align-items: center; gap: 10px; margin-bottom: 14px; }
    .role-col h2 .bi { font-size: 1.15rem; color: #0D7377; }
    .role-col ul { list-style: none; padding: 0; margin: 0; }
    .role-col li { position: relative; padding: 0 0 10px 22px; font-size: 0.9rem; color: #46505A; line-height: 1.5; }
    .role-col li::before { content: "\F26E"; font-family: "bootstrap-icons"; position: absolute; left: 0; top: 1px; color: #0D7377; }
    .roles-title { font-family: "Libre Franklin", 'Inter', system-ui, sans-serif; font-size: clamp(1.5rem, 2.2vw, 1.9rem); font-weight: 800;
                   letter-spacing: -0.02em; color: #1A3A5C; margin-bottom: 18px; }

    /* Help strip */
    .help { padding: 0 0 64px; }
    .help-strip { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14px; }
    .help-item { display: flex; gap: 12px; align-items: flex-start; padding: 16px 18px; border-radius: 12px; background: rgba(255,255,255,0.55);
                 border: 1px solid #D6DAD2; text-decoration: none; color: inherit; }
    .help-item:hover, .help-item:focus-visible { background: #fff; border-color: #0D7377; color: inherit; }
    .help-item .bi { font-size: 1.2rem; color: #0D7377; margin-top: 1px; }
    .help-item strong { display: block; font-size: 0.92rem; color: #1A3A5C; }
    .help-item span { font-size: 0.82rem; color: #55606B; }

    @media (max-width: 991.98px) {
        .hero-shot { margin: 36px 0 0; max-width: 100%; }
        .roles-panel { grid-template-columns: 1fr; }
        .role-col + .role-col { border-left: 0; border-top: 1px solid #E6E8E2; }
        .help-strip { grid-template-columns: 1fr; }
    }
    @media (max-width: 575.98px) {
        .hero { padding: 44px 0 40px; }
        .door-grid, .door-extra { grid-template-columns: 1fr; }
        .top-nav { padding: 0 14px; }
        .role-col { padding: 24px 20px; }
    }

    /* Dark theme */
    [data-bs-theme="dark"] body { background: #0F172A; }
    [data-bs-theme="dark"] .hero h1, [data-bs-theme="dark"] .roles-title { color: #F1F5F9; }
    [data-bs-theme="dark"] .hero-lead { color: #CBD5E1; }
    [data-bs-theme="dark"] .door, [data-bs-theme="dark"] .roles-panel { background: #1E293B; border-color: #334155; }
    [data-bs-theme="dark"] .door strong, [data-bs-theme="dark"] .role-col h2, [data-bs-theme="dark"] .help-item strong { color: #E2E8F0 !important; }
    [data-bs-theme="dark"] .door span.door-sub, [data-bs-theme="dark"] .role-col li, [data-bs-theme="dark"] .help-item span { color: #94A3B8 !important; }
    [data-bs-theme="dark"] .door .door-go, [data-bs-theme="dark"] .door-extra a, [data-bs-theme="dark"] .role-col .bi,
    [data-bs-theme="dark"] .role-col li::before, [data-bs-theme="dark"] .help-item .bi { color: #5FD4D8 !important; }
    [data-bs-theme="dark"] .door-student .door-icon { background: rgba(37,99,235,0.18); color: #93B4F5; }
    [data-bs-theme="dark"] .door-staff .door-icon { background: rgba(13,115,119,0.25); color: #5FD4D8; }
    [data-bs-theme="dark"] .role-col + .role-col { border-color: #334155; }
    [data-bs-theme="dark"] .help-item { background: rgba(30,41,59,0.6); border-color: #334155; }
    [data-bs-theme="dark"] .help-item:hover { background: #1E293B; border-color: #0D7377; }
    @media (prefers-reduced-motion: reduce) { .door { transition: none; } .door:hover { transform: none; } }
</style>
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>
<div class="bg-logo" aria-hidden="true"></div>

<header class="top-nav">
    <a class="brand" href="index.php" aria-label="SPTS home, Nilai University">
        <span class="brand-logo-chip"><img src="assets/images/nilai_logo_nav.png" alt="Nilai University" width="66" height="30"></span>
        <span class="brand-divider" aria-hidden="true"></span>
        SPTS
    </a>
    <div class="nav-links">
        <button type="button" class="theme-toggle" onclick="toggleTheme()" title="Toggle dark mode" aria-label="Toggle dark mode">
            <i class="bi bi-moon-stars-fill theme-toggle-icon"></i>
        </button>
        <a href="auth/login.php" class="btn-signin"><i class="bi bi-box-arrow-in-right me-1"></i>Sign in</a>
    </div>
</header>

<main id="main">
<section class="hero">
    <div class="container">
        <div class="row align-items-center g-4">
            <div class="col-lg-6">
                <h1>Your results, warnings and support, in one place.</h1>
                <p class="hero-lead">The Student Performance Tracking System of Nilai University. Marks appear as lecturers enter them, and help reaches you before it's too late.</p>

                <div class="door-grid">
                    <a class="door door-student" href="auth/login.php">
                        <span class="door-icon"><i class="bi bi-mortarboard-fill"></i></span>
                        <strong>I'm a student</strong>
                        <span class="door-sub">See your marks, status and mentor</span>
                        <span class="door-go">Student sign in <i class="bi bi-arrow-right"></i></span>
                    </a>
                    <a class="door door-staff" href="auth/login.php?portal=staff">
                        <span class="door-icon"><i class="bi bi-person-badge-fill"></i></span>
                        <strong>I'm staff</strong>
                        <span class="door-sub">Lecturers and administrators</span>
                        <span class="door-go">Staff sign in <i class="bi bi-arrow-right"></i></span>
                    </a>
                </div>
                <div class="door-extra">
                    <div>New student? <a href="<?php echo $student_join[0]; ?>"><?php echo $student_join[1]; ?></a></div>
                    <div>New lecturer? <a href="auth/request_account.php">Request access</a></div>
                </div>
            </div>
            <div class="col-lg-6">
                <img src="assets/images/mockup.png?v=2" class="hero-shot" width="1600" height="960"
                     alt="SPTS screen: a lecturer's mark-entry grid with each student's weighted total and status">
            </div>
        </div>
    </div>
</section>

<section class="roles" aria-labelledby="roles-title">
    <div class="container">
        <h2 class="roles-title" id="roles-title">What you can do</h2>
        <div class="roles-panel">
            <div class="role-col">
                <h2><i class="bi bi-mortarboard" aria-hidden="true"></i>Students</h2>
                <ul>
                    <li>See your marks as soon as they're entered</li>
                    <li>Get an early warning if a subject is at risk</li>
                    <li>Set grade targets and try the What-If Calculator</li>
                    <li>Book time with your mentor and download your transcript</li>
                </ul>
            </div>
            <div class="role-col">
                <h2><i class="bi bi-person-badge" aria-hidden="true"></i>Lecturers</h2>
                <ul>
                    <li>Enter a whole class's marks in one grid, or upload a CSV</li>
                    <li>Spot students at risk and send them an announcement</li>
                    <li>Mentor students within your office hours</li>
                    <li>Submit a finished class to lock its marks</li>
                </ul>
            </div>
            <div class="role-col">
                <h2><i class="bi bi-shield-lock" aria-hidden="true"></i>Administrators</h2>
                <ul>
                    <li>Start each intake and manage subjects and classes</li>
                    <li>Approve account requests and handle support</li>
                    <li>Follow results across the university in reports</li>
                    <li>Every mark change is kept in the audit trail</li>
                </ul>
            </div>
        </div>
    </div>
</section>

<section class="help" aria-label="Help">
    <div class="container">
        <div class="help-strip">
            <a class="help-item" href="auth/forgot_password.php">
                <i class="bi bi-key" aria-hidden="true"></i>
                <div><strong>Forgot your password?</strong><span>Get a reset link by email.</span></div>
            </a>
            <a class="help-item" href="auth/contact_admin.php">
                <i class="bi bi-headset" aria-hidden="true"></i>
                <div><strong>Need help?</strong><span>Contact the admin office through Support.</span></div>
            </a>
            <a class="help-item" href="auth/privacy.php">
                <i class="bi bi-shield-check" aria-hidden="true"></i>
                <div><strong>Your data</strong><span>How SPTS handles it under the PDPA 2010.</span></div>
            </a>
        </div>
    </div>
</section>
</main>

<?php $footer_base = ''; require __DIR__ . '/includes/site_footer.php'; ?>
<script src="assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<script src="assets/js/theme-toggle.js?v=2"></script>
<script src="assets/js/app.js?v=5"></script>
</body>
</html>

<?php
require 'includes/session.php';
if (isset($_SESSION['user_id'])) {
    if ($_SESSION['role'] == 'admin')        header("Location: admin/admin_dashboard.php");
    elseif ($_SESSION['role'] == 'lecturer') header("Location: lecturer/lecturer_dashboard.php");
    else                                      header("Location: student/student_dashboard.php");
    exit();
}
?>

<?php
// index.php — SPTS Public Landing Page
// Nilai University — EC2320 Summative Project

// Show "Register" only when self-registration is on (see registration_open()
// in config/config.php). Read straight from env.php so this public page
// doesn't need a database connection.
$env_settings      = is_file(__DIR__ . '/config/env.php') ? require __DIR__ . '/config/env.php' : [];
$registration_open = !empty($env_settings['ALLOW_SELF_REGISTRATION']);
unset($env_settings);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>SPTS — Student Performance Tracking System | Nilai University</title>
    <script>(function(){try{if(localStorage.getItem('spts-theme')==='dark')document.documentElement.setAttribute('data-bs-theme','dark');}catch(e){}})();</script>
    <link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="assets/css/dark-mode.css?v=14" rel="stylesheet">
    <link href="assets/css/app.css?v=11" rel="stylesheet">
    <link rel="icon" href="assets/images/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="icon" href="assets/images/favicon.ico" sizes="any">
    <link rel="apple-touch-icon" href="assets/images/apple-touch-icon.png">
<style>
    /* ── Base ───────────────────────────────────────────────────────── */
    *, *::before, *::after { box-sizing: border-box; }

    body {
        font-family: 'Inter', system-ui, sans-serif;
        background: #E6E8E2;
        color: #1A1A2E;
        margin: 0;
    }

    /* ── Background Logo Watermark ──────────────────────────────────── */
    .bg-logo {
           position: fixed;
           top: 50%; left: 50%;
           transform: translate(-50%, -50%);
           width: 80vw; height: 80vh;
           background-image: url('assets/images/nilai_logo.png');
           background-size: contain;
           background-repeat: no-repeat;
           background-position: center;
           opacity: 0.035;             /* faint: the page is light now */
           pointer-events: none;       /* Ensures you can still click buttons through it */
           z-index: 99;                /* Pulls it IN FRONT of the solid backgrounds */
           filter: grayscale(100%);
}

    /* Ensure main sections sit properly above the watermark */
    nav, section, footer, .top-nav {
        position: relative;
        z-index: 1;
    }

    /* ── Navbar ─────────────────────────────────────────────────────── */
    .top-nav {
        background: #1A3A5C;
        padding: 0 28px;
        height: 56px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        position: sticky;
        top: 0;
        z-index: 100;
        border-bottom: 3px solid #0D7377;
    }

    .top-nav .brand {
        font-size: 0.95rem;
        font-weight: 700;
        color: #fff;
        letter-spacing: 0.3px;
    }

    .top-nav .brand { display: flex; align-items: center; gap: 12px; }
    /* The logo is green, so it sits on a small white tile on the navy bar. */
    .brand-logo-chip { display: inline-flex; align-items: center; background: #fff; border-radius: 6px; padding: 4px 8px; }
    .brand-logo-chip img { height: 30px; width: auto; display: block; }
    .top-nav .brand-divider { width: 1px; height: 24px; background: rgba(255,255,255,0.3); }

    .top-nav .nav-links {
        display: flex;
        gap: 10px;
    }

    .top-nav .nav-links a {
        font-size: 0.82rem;
        font-weight: 500;
        padding: 6px 16px;
        border-radius: 6px;
        text-decoration: none;
        transition: all 0.18s;
    }

    .btn-nav-primary {
        background: #0D7377;
        color: #fff;
        border: 1px solid transparent;
    }
    .btn-nav-primary:hover { background: #0a5e62; color: #fff; }

    .btn-nav-secondary {
        background: transparent;
        color: rgba(255,255,255,0.8);
        border: 1px solid rgba(255,255,255,0.3);
    }
    .btn-nav-secondary:hover { background: rgba(255,255,255,0.1); color: #fff; border-color: rgba(255,255,255,0.6); }

    /* ── Hero ───────────────────────────────────────────────────────── */
    .hero {
        background: #E6E8E2;   /* one flat colour, the same as the sections below */
        padding: 80px 0 60px;
        overflow: hidden;
        position: relative;
    }


    /* Heading face: Libre Franklin, self-hosted (assets/fonts). */
    @font-face { font-family: "Libre Franklin"; font-style: normal; font-weight: 800; font-display: swap;
                 src: url("assets/fonts/libre-franklin-800-latin.woff2") format("woff2");
                 unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD; }
    @font-face { font-family: "Libre Franklin"; font-style: normal; font-weight: 800; font-display: swap;
                 src: url("assets/fonts/libre-franklin-800-latin-ext.woff2") format("woff2");
                 unicode-range: U+0100-02BA, U+02BD-02C5, U+02C7-02CC, U+02CE-02D7, U+02DD-02FF, U+1E00-1E9F, U+2C60-2C7F, U+A720-A7FF; }

    .hero h1 {
        font-family: "Libre Franklin", 'Inter', system-ui, sans-serif;
        font-size: clamp(2.4rem, 4.6vw, 4.1rem);
        font-weight: 800;
        letter-spacing: -0.03em;
        color: #1A3A5C;
        line-height: 1.02;
        margin-bottom: 18px;
    }

    .hero-cta {
        display: flex;
        gap: 14px;
        flex-wrap: wrap;
    }

    .btn-hero-primary {
        background: #0D7377;
        color: #fff;
        border: 2px solid #0D7377;
        font-weight: 700;
        font-size: 0.92rem;
        padding: 13px 28px;
        border-radius: 8px;
        text-decoration: none;
        transition: all 0.18s;
        display: inline-flex;
        align-items: center;
        gap: 8px;
    }
    .btn-hero-primary:hover {
        background: #0a5e62;
        border-color: #0a5e62;
        color: #fff;
        transform: translateY(-1px);
    }

    .btn-hero-secondary {
        background: transparent;
        color: #1A3A5C;
        border: 2px solid rgba(26,58,92,0.35);
        font-weight: 600;
        font-size: 0.92rem;
        padding: 13px 28px;
        border-radius: 8px;
        text-decoration: none;
        transition: all 0.18s;
        display: inline-flex;
        align-items: center;
        gap: 8px;
    }
    .btn-hero-secondary:hover {
        background: rgba(26,58,92,0.06);
        border-color: #1A3A5C;
        color: #1A3A5C;
    }

    /* ── Mockup Image ────────────────────────────────────────────────── */
    .hero-mockup-wrapper {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        position: relative;
        padding-left: 20px;
    }

    .hero-mockup-img {
        width: 100%;
        max-width: 580px;
        height: auto;
        border-radius: 12px;
        box-shadow:
            0 0 0 1px rgba(0,0,0,0.06),
            0 24px 60px rgba(0,0,0,0.18),
            0 8px 24px rgba(0,0,0,0.10);
    }

    .hero-mockup-img {
        position: relative;
        z-index: 1;
    }

    .hero-lead { font-size: 1.15rem; line-height: 1.55; color: #475569; margin: 0 0 30px; max-width: 30em; }

    /* Dark theme: the hero takes the same dark colour as the sections. */
    [data-bs-theme="dark"] .hero-lead { color: #CBD5E1; }
    [data-bs-theme="dark"] .hero { background: #0F172A; }
    [data-bs-theme="dark"] .hero h1 { color: #F1F5F9; }
    [data-bs-theme="dark"] .btn-hero-secondary { color: #E2E8F0; border-color: rgba(226,232,240,0.35); }
    [data-bs-theme="dark"] .btn-hero-secondary:hover { color: #fff; border-color: rgba(226,232,240,0.7); background: rgba(255,255,255,0.06); }

    /* ── How it works + who uses it (one panel, two columns) ─────────── */
    .overview { padding: 56px 0 72px; }
    .overview-panel {
        display: grid; grid-template-columns: 1fr 1fr;
        background: #fff; border: 1px solid #DCDFD7; border-radius: 14px;
        box-shadow: 0 1px 2px rgba(0,0,0,0.04), 0 18px 40px -22px rgba(0,0,0,0.16);
    }
    .overview-col { padding: 36px 40px; }
    .overview-col + .overview-col { border-left: 1px solid #E6E8E2; }
    .overview .section-title { font-size: clamp(1.45rem, 2vw, 1.8rem); }
    .overview .section-sub { margin-bottom: 22px; }
    .overview-list { list-style: none; margin: 0; padding: 0; }
    .overview-list li { display: flex; gap: 16px; align-items: flex-start; padding: 16px 0; border-top: 1px solid #ECEEE8; }
    .overview-list h3 { font-size: 1rem; font-weight: 700; color: #1A3A5C; margin: 2px 0 4px; }
    .overview-list p { font-size: 0.87rem; color: #55606B; line-height: 1.6; margin: 0; }
    .ov-mark { flex: 0 0 36px; width: 36px; height: 36px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center; font-size: 1.05rem; }
    .ov-num { background: #1A3A5C; color: #fff; font-weight: 800; font-size: 0.95rem; }
    @media (max-width: 991.98px) {
        .overview-panel { grid-template-columns: 1fr; }
        .overview-col + .overview-col { border-left: 0; border-top: 1px solid #E6E8E2; }
    }
    @media (max-width: 575.98px) { .overview-col { padding: 26px 20px; } }
    [data-bs-theme="dark"] .overview-panel { background: #1E293B; border-color: #334155; box-shadow: none; }
    [data-bs-theme="dark"] .overview-col + .overview-col { border-color: #334155; }
    [data-bs-theme="dark"] .overview-list li { border-color: #334155; }
    [data-bs-theme="dark"] .overview-list h3 { color: #E2E8F0 !important; }
    [data-bs-theme="dark"] .overview-list p { color: #94A3B8 !important; }
    [data-bs-theme="dark"] .ov-num { background: #0D7377; color: #fff !important; }
    .ov-student  { background: #EAF0F8; color: #2563EB; }
    .ov-lecturer { background: #E0F4F4; color: #0D7377; }
    .ov-admin    { background: #F1F2EE; color: #333333; }
    /* Dark theme: deep tints with bright icons, so the icons stay crisp. */
    [data-bs-theme="dark"] .ov-student  { background: rgba(37,99,235,0.18); }
    [data-bs-theme="dark"] .ov-lecturer { background: rgba(13,115,119,0.25); }
    [data-bs-theme="dark"] .ov-admin    { background: rgba(148,163,184,0.16); }
    [data-bs-theme="dark"] .ov-student .bi  { color: #93B4F5 !important; }
    [data-bs-theme="dark"] .ov-lecturer .bi { color: #5FD4D8 !important; }
    [data-bs-theme="dark"] .ov-admin .bi    { color: #E2E8F0 !important; }

    /* ── How It Works ────────────────────────────────────────────────── */
    .section-how {
        background: #E6E8E2;
        padding: 72px 0;
    }

    .section-title {
        font-family: "Libre Franklin", 'Inter', system-ui, sans-serif;
        font-size: clamp(1.7rem, 2.6vw, 2.3rem);
        font-weight: 800;
        letter-spacing: -0.02em;
        color: #1A3A5C;
        margin-bottom: 8px;
    }

    .section-sub {
        color: #4F5862;   /* 4.5:1+ on the #E6E8E2 section background */
        font-size: 0.95rem;
        margin-bottom: 0;
    }

    .feature-card {
        background: #fff;
        border: 1px solid #E2E8F0;
        border-radius: 12px;
        padding: 28px 28px 24px;
        height: 100%;
        transition: all 0.22s;
        text-align: left;
    }

    .feature-card:hover {
        border-color: #0D7377;
        box-shadow: 0 8px 32px rgba(15,23,42,0.12);
        transform: translateY(-3px);
    }

    .feature-icon-wrap {
        width: 52px;
        height: 52px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        margin-bottom: 18px;
        font-size: 1.4rem;
    }

    .feature-card h5 {
        font-size: 1rem;
        font-weight: 700;
        color: #1A3A5C;
        margin-bottom: 10px;
    }

    .feature-card p {
        font-size: 0.88rem;
        color: #5A6A7A;
        line-height: 1.6;
        margin: 0;
    }

    /* ── Role Cards ──────────────────────────────────────────────────── */
    .section-roles {
        background: #E6E8E2;
        padding: 72px 0;
    }

    .role-card {
        background: #fff;
        border: 1px solid #E2E8F0;
        border-radius: 14px;
        padding: 30px 26px;
        height: 100%;
        transition: all 0.22s;
    }

    .role-card:hover {
        box-shadow: 0 10px 36px rgba(15,23,42,0.12);
        transform: translateY(-3px);
    }

    .role-icon {
        width: 54px;
        height: 54px;
        border-radius: 14px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.5rem;
        margin-bottom: 16px;
    }

    .role-card h5 {
        font-size: 1.05rem;
        font-weight: 700;
        color: #1A3A5C;
        margin-bottom: 8px;
    }

    .role-card p {
        font-size: 0.87rem;
        color: #6C757D;
        line-height: 1.6;
        margin-bottom: 18px;
    }

    /* ── Footer ──────────────────────────────────────────────────────── */
    footer {
        background: #E6E8E2;   /* same flat colour as the rest of the page */
        color: #475569;
        padding: 28px 0;
        text-align: center;
        border-top: 1px solid #CDD1C8;
    }

    footer .footer-brand {
        font-size: 0.88rem;
        color: #1A3A5C;
        font-weight: 600;
        margin-bottom: 4px;
    }

    footer .footer-copy {
        font-size: 0.76rem;
    }

    [data-bs-theme="dark"] footer { border-top-color: #1F2B3D; color: #94A3B8; }
    [data-bs-theme="dark"] footer .footer-brand { color: #E2E8F0; }

    /* ── Responsive ──────────────────────────────────────────────────── */
    @media (max-width: 767px) {
        .hero { padding: 50px 0 40px; }
        .hero-mockup-wrapper { margin-top: 36px; justify-content: center; }
        .hero-mockup-img { transform: none; max-width: 100%; }
        .hero-cta { flex-direction: column; }
        .hero-cta a { text-align: center; justify-content: center; }
        .top-nav { padding: 0 14px; }
        .top-nav .brand { white-space: nowrap; }
        .top-nav .nav-links { gap: 8px; align-items: center; }
        .top-nav .nav-links a { padding: 6px 12px; white-space: nowrap; }
    }
    @media (max-width: 479.98px) {
    }
</style>
</head>
<body>

<!-- Background Watermark -->
<div class="bg-logo"></div>


<!-- ── Navbar ────────────────────────────────────────────────────────────── -->
<nav class="top-nav">
    <div class="brand">
        <span class="brand-logo-chip"><img src="assets/images/nilai_logo_nav.png" alt="Nilai University" width="66" height="30"></span>
        <span class="brand-divider" aria-hidden="true"></span>
        SPTS
    </div>
    <div class="nav-links">
        <button type="button" class="theme-toggle" onclick="toggleTheme()" title="Toggle dark mode">
            <i class="bi bi-moon-stars-fill theme-toggle-icon"></i>
        </button>
        <a href="auth/login.php" class="btn-nav-primary">
            <i class="bi bi-person me-1"></i>Login
        </a>
        <?php if ($registration_open): ?>
        <a href="auth/register.php" class="btn-nav-secondary">
            <i class="bi bi-person-plus me-1"></i>Register
        </a>
        <?php endif; ?>
    </div>
</nav>


<!-- ── Hero ──────────────────────────────────────────────────────────────── -->
<section class="hero">
    <div class="container position-relative" style="z-index:1;">
        <div class="row align-items-center g-5">

            <!-- Left: Text + CTAs -->
            <div class="col-lg-5">

                <h1>
                    Student Performance<br>Tracking System
                </h1>
                <p class="hero-lead">Track marks, results and early warnings in one place.</p>


                <div class="hero-cta">
                    <a href="auth/login.php" class="btn-hero-primary">
                        <i class="bi bi-person-fill"></i>
                        Student Login
                    </a>
                    <a href="auth/login.php?portal=staff" class="btn-hero-secondary">
                        <i class="bi bi-shield-lock-fill"></i>
                        Staff &amp; Admin Login
                    </a>
                </div>
            </div>

            <!-- Right: Dashboard Mockup -->
            <div class="col-lg-7">
                <div class="hero-mockup-wrapper">
                    <img
                        src="assets/images/mockup.png?v=2"
                        alt="SPTS Lecturer Dashboard — Mark Entry Grid"
                        class="hero-mockup-img"
                        width="1600" height="960"
                    >
                </div>
            </div>

        </div>
    </div>
</section>


<!-- ── How it works + who uses it: one compact, two-column panel ───────── -->
<section class="section-how overview">
    <div class="container">
        <div class="overview-panel">
            <div class="overview-col">
                <h2 class="section-title">Three steps. One system.</h2>
                <p class="section-sub">From mark entry to academic insight — all in one place.</p>
                <ol class="overview-list">
                    <li>
                        <span class="ov-mark ov-num">1</span>
                        <div><h3>Enter Marks via Grid</h3>
                        <p>Lecturers fill in the inline mark-entry grid — assignment, midterm, final exam and attendance — and save all rows in a single click. Bulk CSV upload is also available.</p></div>
                    </li>
                    <li>
                        <span class="ov-mark ov-num">2</span>
                        <div><h3>Weighted Score Computed</h3>
                        <p>The system instantly applies each subject's own weights for assignment, midterm, final exam and attendance (20/30/40/10 by default) and classifies each student as Excellent, Pass, At Risk, or Fail.</p></div>
                    </li>
                    <li>
                        <span class="ov-mark ov-num">3</span>
                        <div><h3>View Results &amp; What-If</h3>
                        <p>Students view their live grade summary, download a formatted academic transcript, and use the What-If Calculator to simulate different final exam scores before the semester ends.</p></div>
                    </li>
                </ol>
            </div>

            <div class="overview-col">
                <h2 class="section-title">Three roles. One platform.</h2>
                <p class="section-sub">Each user sees only what is relevant to their role.</p>
                <ul class="overview-list">
                    <li>
                        <span class="ov-mark ov-student"><i class="bi bi-mortarboard"></i></span>
                        <div><h3>Students</h3>
                        <p>View your official marks, track your academic status across all subjects, download a formatted transcript, and simulate exam scenarios with the What-If Calculator.</p></div>
                    </li>
                    <li>
                        <span class="ov-mark ov-lecturer"><i class="bi bi-person-badge"></i></span>
                        <div><h3>Lecturers</h3>
                        <p>Enter and update marks using the inline grid or bulk CSV upload. Monitor class-level performance summaries and review the full audit trail of every mark change.</p></div>
                    </li>
                    <li>
                        <span class="ov-mark ov-admin"><i class="bi bi-shield-lock"></i></span>
                        <div><h3>Administrators</h3>
                        <p>Manage subjects, student accounts and lecturer assignments. View the analytics dashboard with live performance distribution charts across all enrolled subjects.</p></div>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</section>


<!-- ── Footer ────────────────────────────────────────────────────────────── -->
<footer>
    <div class="container">
        <p class="footer-brand mb-1">
            <i class="bi bi-mortarboard-fill me-1"></i>
            Student Performance Tracking Web System Using Weighted Scoring Model
        </p>
        <p class="footer-copy mb-0">
            © 2026 Nilai University — Department of Computing and Data Sciences — EC2320 Summative Project · <a href="auth/privacy.php" style="color:inherit; text-decoration:underline;">Privacy notice</a>
        </p>
    </div>
</footer>

<script src="assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<script src="assets/js/theme-toggle.js"></script>
<script src="assets/js/app.js?v=4"></script>
</body>
</html>
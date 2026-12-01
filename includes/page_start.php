<?php
// ── Shared page frame (head, topbar, sidebar) for signed-in pages ───────
// Every signed-in page uses this, so none carries its own copy of the
// layout. Set $page_title before including. Optional:
//   $page_styles      extra CSS for that page (after the shared rules)
//   $topbar_label     text beside the avatar (default "Welcome, <first name>")
//   $page_own_alerts  true if the page shows $success/$error itself
//   $page_h1_shown    true if the page header shows the <h1> (otherwise a
//                     hidden <h1> with $page_title is added for screen readers)
// Close the page with includes/page_end.php ($page_scripts goes there).
// Requires session_check.php, config.php and semester.php to be loaded.

$full_name       = $_SESSION['full_name'];
$first_name      = explode(' ', trim($full_name))[0];
$initials        = strtoupper(substr($first_name, 0, 1) . substr(explode(' ', trim($full_name))[1] ?? '', 0, 1));
// Sidebar "current intake": a student's own level; every level for staff.
$sidebar_intakes = [];
if ($_SESSION['role'] === 'student') {
    $stmt = mysqli_prepare($conn, "SELECT id FROM students WHERE user_id = ?");
    mysqli_stmt_bind_param($stmt, "i", $_SESSION['user_id']);
    mysqli_stmt_execute($stmt);
    $sidebar_student = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    $sidebar_intakes[''] = $sidebar_student ? current_intake_summary($conn, (int)$sidebar_student['id']) : 'No current intake';
} else {
    foreach (LEVEL_GROUPS as $sidebar_level => $sidebar_label) {
        $sidebar_sem = active_semester_for_level($conn, $sidebar_level);
        $sidebar_intakes[$sidebar_level === 'Diploma' ? 'Diploma' : $sidebar_label] = $sidebar_sem ? $sidebar_sem['semester_name'] : 'None active';
    }
}

// The notification bell: unread count now, the rest from notifications/api.php.
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/notifications.php';
$notif_unread = notification_unread_count($conn, (int)$_SESSION['user_id']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo h($page_title); ?> | SPTS Nilai University</title>
    <script>(function(){try{if(localStorage.getItem('spts-theme')==='dark')document.documentElement.setAttribute('data-bs-theme','dark');}catch(e){}})();</script>
    <link href="../assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link href="../assets/css/fonts.css?v=1" rel="stylesheet">
    <link href="../assets/css/dark-mode.css?v=14" rel="stylesheet">
    <link href="../assets/css/tour.css?v=3" rel="stylesheet">
    <link href="../assets/css/app.css?v=26" rel="stylesheet">
    <link href="../assets/css/notifications.css?v=2" rel="stylesheet">
    <link rel="icon" href="../assets/images/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="icon" href="../assets/images/favicon.ico" sizes="any">
    <link rel="apple-touch-icon" href="../assets/images/apple-touch-icon.png">
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { font-family: 'Inter', system-ui, sans-serif; background: #E6E8E2; color: #1A1A2E; margin: 0; padding: 0; overflow-x: hidden;
               min-height: 100vh; display: flex; flex-direction: column; }
        .bg-logo { position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%); width: 80vw; height: 80vh; background-image: url('../assets/images/nilai_logo.png'); background-size: contain; background-repeat: no-repeat; background-position: center; opacity: 0.08; pointer-events: none; z-index: 99; filter: grayscale(100%); }

        /* Light chrome: white topbar, soft-gray sidebar. Teal (#0D7377) only
           marks the current page, hover and focus. Dark mode: dark-mode.css. */
        .topbar { background: #FFFFFF; height: 60px; display: flex; align-items: center; justify-content: space-between; padding: 0 24px; color: #1A3A5C; position: fixed; width: 100%; top: 0; z-index: 1030; border-bottom: 1px solid #E5E9F0; }
        .topbar .brand { display: flex; align-items: center; gap: 12px; color: #1A3A5C; text-decoration: none; }
        .brand-logo { height: 34px; width: auto; display: block; flex-shrink: 0; }
        .brand-divider { width: 1px; height: 26px; background: #D9E0E8; flex-shrink: 0; }
        .brand-name { font-weight: 700; font-size: 1rem; letter-spacing: 0.4px; line-height: 1.15; }
        .brand-name small { display: block; font-size: 0.7rem; font-weight: 500; letter-spacing: 0.2px; color: #64748B; }
        .topbar .user-profile { display: flex; align-items: center; gap: 12px; font-size: 0.85rem; color: #475569; }
        .topbar .theme-toggle { background: #FFFFFF; border: 1px solid #E2E8F0; color: #1A3A5C; }
        .topbar .theme-toggle:hover { background: #F1F5F9; }
        .avatar { background: #0D7377; width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 600; color: white; }

        .layout-wrapper { display: flex; margin-top: 60px; flex: 1 0 auto; position: relative; z-index: 100; }
        .sidebar { width: 240px; background: #F8FAFC; border-right: 1px solid #E5E9F0; flex-shrink: 0; position: fixed; height: calc(100vh - 60px); overflow-y: auto; display: flex; flex-direction: column; justify-content: space-between; z-index: 1020; }
        .sidebar-nav { padding-top: 16px; }
        .nav-item { padding: 12px 24px 12px 21px; color: #475569; border-left: 3px solid transparent; display: flex; align-items: center; gap: 12px; text-decoration: none; font-size: 0.9rem; font-weight: 500; transition: background 0.15s, color 0.15s; }
        .nav-item .bi { color: #64748B; transition: color 0.15s; }
        .nav-item:hover { color: #0D7377; background: #EEF6F6; }
        .nav-item:hover .bi { color: #0D7377; }
        .nav-item.active { color: #0D7377; background: #E7F3F3; border-left-color: #0D7377; font-weight: 600; }
        .nav-item.active .bi { color: #0D7377; }
        .nav-item-logout, .nav-item-logout .bi { color: #B42318; }
        .nav-item-logout:hover { color: #B42318; background: #FDF0EE; }
        .nav-item-logout:hover .bi { color: #B42318; }
        .active-semester { padding: 18px 20px; background: #FFFFFF; text-align: center; border-top: 1px solid #E5E9F0; }
        .active-semester p { margin: 0; font-size: 0.72rem; color: #64748B; text-transform: uppercase; letter-spacing: 0.6px; }
        .active-semester .active-semester-level { display: block; font-size: 0.72rem; font-weight: 600; color: #64748B; text-transform: uppercase; letter-spacing: 0.4px; }
        .active-semester .active-semester-name + .active-semester-name { margin-top: 8px; }
        .active-semester .active-semester-name { margin: 4px 0 0; color: #1A3A5C; font-weight: 700; font-size: 0.9rem; text-transform: none; letter-spacing: 0; }

        .main-content { margin-left: 240px; flex-grow: 1; padding: 32px; }
        .page-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 24px; gap: 16px; }
        .page-header h1 { font-weight: 700; color: #1A3A5C; margin: 0 0 4px; font-size: 1.5rem; line-height: 1.2; }
        .page-header p { color: #55606B; margin: 0; font-size: 0.9rem; }

        /* Wavy line pattern on the sidebar and page title bars. */
        .sidebar { background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='120' height='18'%3E%3Cg fill='none' stroke='%230D7377' stroke-opacity='.12' stroke-width='.8'%3E%3Cpath d='M0 9C10 1 20 1 30 9S50 17 60 9 80 1 90 9 110 17 120 9'/%3E%3Cpath d='M0 9C10 17 20 17 30 9S50 1 60 9 80 17 90 9 110 1 120 9'/%3E%3Cpath d='M-20 9C-10 3 0 3 10 9S30 15 40 9 60 3 70 9 90 15 100 9 120 3 130 9' stroke-opacity='.07'/%3E%3C/g%3E%3C/svg%3E"); background-size: 120px 18px; }
        .page-header { background-color: #EEF6F6; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='120' height='18'%3E%3Cg fill='none' stroke='%230D7377' stroke-opacity='.16' stroke-width='.8'%3E%3Cpath d='M0 9C10 1 20 1 30 9S50 17 60 9 80 1 90 9 110 17 120 9'/%3E%3Cpath d='M0 9C10 17 20 17 30 9S50 1 60 9 80 17 90 9 110 1 120 9'/%3E%3Cpath d='M-20 9C-10 3 0 3 10 9S30 15 40 9 60 3 70 9 90 15 100 9 120 3 130 9' stroke-opacity='.09'/%3E%3C/g%3E%3C/svg%3E"); background-size: 120px 18px;
                        border: 1px solid #DCEBEB; border-radius: 16px; padding: 20px 24px; }
        [data-bs-theme="dark"] .sidebar { background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='120' height='18'%3E%3Cg fill='none' stroke='%235FD4D8' stroke-opacity='.08' stroke-width='.8'%3E%3Cpath d='M0 9C10 1 20 1 30 9S50 17 60 9 80 1 90 9 110 17 120 9'/%3E%3Cpath d='M0 9C10 17 20 17 30 9S50 1 60 9 80 17 90 9 110 1 120 9'/%3E%3Cpath d='M-20 9C-10 3 0 3 10 9S30 15 40 9 60 3 70 9 90 15 100 9 120 3 130 9' stroke-opacity='.05'/%3E%3C/g%3E%3C/svg%3E"); }
        [data-bs-theme="dark"] .page-header { background-color: #111A2B; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='120' height='18'%3E%3Cg fill='none' stroke='%235FD4D8' stroke-opacity='.10' stroke-width='.8'%3E%3Cpath d='M0 9C10 1 20 1 30 9S50 17 60 9 80 1 90 9 110 17 120 9'/%3E%3Cpath d='M0 9C10 17 20 17 30 9S50 1 60 9 80 17 90 9 110 1 120 9'/%3E%3Cpath d='M-20 9C-10 3 0 3 10 9S30 15 40 9 60 3 70 9 90 15 100 9 120 3 130 9' stroke-opacity='.06'/%3E%3C/g%3E%3C/svg%3E"); border-color: #1F2B3D; }
        @media (max-width: 575.98px) { .page-header { padding: 16px 18px; } }

        .dashboard-card { background: #fff; border: 1px solid var(--spts-card-border); border-radius: 16px; padding: 28px; box-shadow: var(--spts-card-shadow); margin-bottom: 24px; }
        .card-header-title { font-size: 1.05rem; font-weight: 700; color: #1A3A5C; margin-bottom: 20px; display: flex; align-items: center; gap: 8px; }
        .form-label { font-size: 0.85rem; font-weight: 600; color: #1A3A5C; }
        .btn-primary-custom { background: #0D7377; border: 2px solid #0D7377; color: #fff; font-weight: 600; }
        .btn-primary-custom:hover { background: #0a5e62; border-color: #0a5e62; color: #fff; }

        .table-custom-header th { background: #1A3A5C !important; color: #ffffff !important; font-weight: 600; font-size: 0.82rem; text-transform: uppercase; letter-spacing: 0.5px; border-bottom: none; padding: 14px 12px; vertical-align: middle; }
        .table > tbody > tr > td { vertical-align: middle; font-size: 0.88rem; color: #334155; padding: 14px 12px; border-color: #F8FAFC; }

        .alert-ok  { background:#F0FDF4; border:1px solid #BBF7D0; color:#166534; font-size:0.88rem; border-radius:8px; }
        .alert-bad { background:#FEF2F2; border:1px solid #FECACA; color:#991B1B; font-size:0.88rem; border-radius:8px; }

        .empty-state { text-align: center; padding: 30px; color: #64748B; }
        .empty-state i { font-size: 2rem; display: block; margin-bottom: 8px; opacity: 0.4; }
        <?php echo $page_styles ?? ''; ?>
    </style>
</head>
<body>

<div class="bg-logo"></div>

<header class="topbar">
    <a class="brand" href="<?php echo h(role_dashboard_path($_SESSION['role'])); ?>" aria-label="SPTS home — Nilai University">
        <img src="../assets/images/nilai_logo_nav.png" class="brand-logo" alt="Nilai University" width="75" height="34">
        <span class="brand-divider" aria-hidden="true"></span>
        <span class="brand-name">SPTS<small>Student Performance Tracking</small></span>
    </a>
    <div class="user-profile">
        <?php if (in_array($_SESSION['role'], ['student', 'lecturer'], true)): ?>
        <button type="button" class="theme-toggle" id="tourBtn" data-role="<?php echo h($_SESSION['role']); ?>" data-user="<?php echo (int) $_SESSION['user_id']; ?>" title="Show me around this page" aria-label="Show me around this page">
            <i class="bi bi-question-lg"></i>
        </button>
        <?php endif; ?>
        <button type="button" class="theme-toggle" onclick="toggleTheme()" title="Toggle dark mode">
            <i class="bi bi-moon-stars-fill theme-toggle-icon"></i>
        </button>
        <div class="notif" data-notif data-api="../notifications/api.php" data-csrf="<?php echo h(csrf_token()); ?>">
            <button type="button" class="theme-toggle notif-toggle" aria-haspopup="dialog" aria-expanded="false" aria-controls="notif-panel"
                    title="Notifications" aria-label="Notifications<?php echo $notif_unread ? ", $notif_unread unread" : ''; ?>">
                <i class="bi bi-bell<?php echo $notif_unread ? '-fill' : ''; ?>" aria-hidden="true"></i>
                <span class="notif-badge"<?php echo $notif_unread ? '' : ' hidden'; ?>><?php echo $notif_unread > 99 ? '99+' : (int)$notif_unread; ?></span>
            </button>
            <div class="notif-panel" id="notif-panel" role="dialog" aria-label="Notifications" hidden>
                <div class="notif-head">
                    <h2>Notifications</h2>
                    <button type="button" class="notif-link-btn" data-notif-readall>Mark all as read</button>
                </div>
                <div class="notif-tabs" role="tablist" aria-label="Show">
                    <button type="button" class="notif-tab" role="tab" aria-selected="true" data-filter="all">All</button>
                    <button type="button" class="notif-tab" role="tab" aria-selected="false" data-filter="unread">Unread</button>
                </div>
                <ul class="notif-list" aria-live="polite"></ul>
                <div class="notif-foot"><a href="../notifications/index.php">See all notifications</a></div>
            </div>
        </div>
        <span><?php echo h($topbar_label ?? 'Welcome, ' . $first_name); ?></span>
        <div class="avatar"><?php echo h($initials); ?></div>
    </div>
</header>

<div class="layout-wrapper">
    <aside class="sidebar">
        <?php require __DIR__ . '/sidebar.php'; ?>
        <div class="active-semester">
            <p><?php echo $_SESSION['role'] === 'student' ? 'Current Intake' : 'Current Intakes'; ?></p>
            <?php foreach ($sidebar_intakes as $sidebar_level => $sidebar_name): ?>
                <p class="active-semester-name"><?php if ($sidebar_level !== ''): ?><span class="active-semester-level"><?php echo h($sidebar_level); ?></span><?php endif; ?><?php echo h($sidebar_name); ?></p>
            <?php endforeach; ?>
        </div>
    </aside>

    <main class="main-content">
        <?php if (empty($page_h1_shown)): ?><h1 class="visually-hidden"><?php echo h($page_title); ?></h1><?php endif; ?>
        <?php // First sign-in: a one-time welcome with where things are (flag set in auth/login.php).
        if (!empty($_SESSION['first_login']) && empty($_SESSION['must_change_password']) && $_SESSION['role'] === 'admin'):
            unset($_SESSION['first_login']);
            $welcome_tips = [
                'student'  => ['Your dashboard lists every subject with live marks and status.', 'Open a subject to see its breakdown, set a grade target and use the What-If Calculator.', 'Early warnings and announcements appear under the bell; book your mentor from Mentorship.'],
                'lecturer' => ['My Classes lists every class you teach this semester.', 'Enter Marks saves the whole grid at once; CSV upload is there too.', 'When a class is complete, submit it from the class report to lock the marks.'],
                'admin'    => ['The dashboard To Do lists everything waiting for you.', 'Semesters starts each new intake; Accounts handles requests and suspensions.', 'Reports shows submitted classes and lets you unlock marks.'],
            ][$_SESSION['role']] ?? []; ?>
            <div class="alert alert-info alert-dismissible mb-4" role="status">
                <strong><i class="bi bi-stars me-1"></i>Welcome to SPTS, <?php echo h($_SESSION['full_name']); ?>.</strong> A few things to know:
                <ul class="mb-0 mt-1"><?php foreach ($welcome_tips as $tip): ?><li><?php echo h($tip); ?></li><?php endforeach; ?></ul>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>
        <?php if (empty($page_own_alerts)): ?>
        <?php if (!empty($success)): ?>
            <div class="alert alert-ok py-2 mb-4"><i class="bi bi-check-circle-fill me-2"></i><?php echo h($success); ?></div>
        <?php endif; ?>
        <?php if (!empty($error)): ?>
            <div class="alert alert-bad py-2 mb-4"><i class="bi bi-exclamation-circle-fill me-2"></i><?php echo h($error); ?></div>
        <?php endif; ?>
        <?php endif; ?>
        <?php // Administrator notices on the student and lecturer dashboards (includes/site_notices.php).
        if (in_array(basename($_SERVER['PHP_SELF']), ['student_dashboard.php', 'lecturer_dashboard.php'], true)) {
            require_once __DIR__ . '/site_notices.php';
            render_site_notices(site_notices_for($conn, $_SESSION['role'] ?? ''));
        } ?>

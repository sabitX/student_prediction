<?php
// Shared frame for the small sign-in style pages under auth/ (forgot and
// reset password): head, logo card and footer. Styles: assets/css/auth.css.
function auth_shell_start($title, $heading, $subtitle) { ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo h($title); ?> | SPTS Nilai University</title>
    <script>(function(){try{if(localStorage.getItem('spts-theme')==='dark')document.documentElement.setAttribute('data-bs-theme','dark');}catch(e){}})();</script>
    <link href="../assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link href="../assets/css/fonts.css?v=1" rel="stylesheet">
    <link href="../assets/css/dark-mode.css?v=14" rel="stylesheet">
    <link href="../assets/css/app.css?v=26" rel="stylesheet">
    <link href="../assets/css/auth.css?v=1" rel="stylesheet">
    <link rel="icon" href="../assets/images/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="icon" href="../assets/images/favicon.ico" sizes="any">
</head>
<body class="has-site-footer">
<div class="bg-logo"></div>
<button type="button" class="theme-toggle theme-toggle-floating" onclick="toggleTheme()" title="Toggle dark mode" aria-label="Toggle dark mode">
    <i class="bi bi-moon-stars-fill theme-toggle-icon"></i>
</button>
<main class="container d-flex flex-column align-items-center px-3">
    <div class="login-card">
        <div class="text-center">
            <img src="../assets/images/nilai_logo_nav.png" class="login-logo" alt="Nilai University" width="102" height="46">
            <h1 class="login-title"><?php echo h($heading); ?></h1>
            <p class="login-subtitle"><?php echo h($subtitle); ?></p>
        </div>
<?php }

function auth_shell_end() { ?>
    </div>
    <div class="login-foot">
        <a href="login.php" class="link-custom"><i class="bi bi-arrow-left me-1"></i>Back to sign in</a>
    </div>
</main>
<?php require __DIR__ . '/site_footer.php'; ?>
<script src="../assets/js/theme-toggle.js?v=2"></script>
<script src="../assets/js/app.js?v=5"></script>
</body>
</html>
<?php }

function auth_alert($type, $icon, $text) {
    echo '<div class="alert alert-' . $type . ' py-2 d-flex align-items-center gap-2" role="' . ($type === 'danger' ? 'alert' : 'status') . '" style="font-size:0.85rem;"><i class="bi bi-' . $icon . '"></i><div>' . h($text) . '</div></div>';
}

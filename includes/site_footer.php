<?php
// ── Site footer, shared by every page ───────────────────────────────────
// Brand on the left, copyright in the middle, Support / Privacy Policy /
// Terms of Use on the right (stacked on phones). Styles: assets/css/app.css
// (.site-footer). Set $footer_base to the app root as seen from the page
// before including: '' for index.php, '../' for pages one folder down
// (the default), or an absolute '/student_prediction/' (404.php).
// Signed-in users get their own dashboard and Support page.

$footer_base = $footer_base ?? '../';
$footer_role = $_SESSION['role'] ?? null;
$footer_home = $footer_base . match ($footer_role) {
    'admin'    => 'admin/admin_dashboard.php',
    'lecturer' => 'lecturer/lecturer_dashboard.php',
    'student'  => 'student/student_dashboard.php',
    default    => 'index.php',
};
$footer_support = $footer_base . match ($footer_role) {
    'admin'    => 'admin/support_requests.php',
    'lecturer' => 'lecturer/contact_admin.php',
    'student'  => 'student/contact_admin.php',
    default    => 'auth/contact_admin.php',
};
$footer_e = static fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<footer class="site-footer<?php echo empty($footer_class) ? '' : ' ' . $footer_e($footer_class); ?>">
    <div class="container-lg site-footer-inner">
        <a class="site-footer-brand" href="<?php echo $footer_e($footer_home); ?>" aria-label="SPTS home, Nilai University">
            <span class="site-footer-logo"><img src="<?php echo $footer_e($footer_base); ?>assets/images/nilai_logo_nav.png" alt="" width="57" height="26"></span>
            <span class="site-footer-divider" aria-hidden="true"></span>
            <span class="site-footer-name">SPTS<small>Student Performance Tracking</small></span>
        </a>
        <div class="site-footer-copy">
            <p>&copy; 2026 Nilai University. All rights reserved.</p>
            <p class="site-footer-project">Department of Computing and Data Sciences · EC2320 Summative Project</p>
        </div>
        <nav class="site-footer-links" aria-label="Footer">
            <a href="<?php echo $footer_e($footer_support); ?>">Support</a>
            <a href="<?php echo $footer_e($footer_base); ?>auth/privacy.php">Privacy Policy</a>
            <a href="<?php echo $footer_e($footer_base); ?>auth/terms.php">Terms of Use</a>
        </nav>
    </div>
</footer>

<?php
// ── Notices from the administrator (migration 022) ─────────────────────
// An admin posts a notice to everyone, all students or all lecturers
// (admin/announcements.php). It shows at the top of those people's
// dashboards until its end date (none = until deleted) and is also sent
// to their notification bell when posted.

const SITE_AUDIENCES = ['all' => 'Everyone', 'student' => 'All students', 'lecturer' => 'All lecturers'];

// Notices currently shown to $role, newest first.
function site_notices_for($conn, $role) {
    try {
        $stmt = mysqli_prepare($conn, "SELECT title, body, author_name, created_at FROM site_announcements
                                       WHERE audience IN ('all', ?) AND (expires_on IS NULL OR expires_on >= CURDATE())
                                       ORDER BY created_at DESC, id DESC LIMIT 5");
        mysqli_stmt_bind_param($stmt, "s", $role);
        mysqli_stmt_execute($stmt);
        $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
        mysqli_stmt_close($stmt);
        return $rows;
    } catch (mysqli_sql_exception $e) {
        error_log('SPTS site notices: ' . $e->getMessage());   // migration 022 not run yet
        return [];
    }
}

function render_site_notices(array $items) {
    foreach ($items as $n): ?>
        <div class="dashboard-card site-notice py-3" role="note">
            <div class="small text-muted"><i class="bi bi-megaphone me-1"></i>From the administrator · <?php echo date('j M Y', strtotime($n['created_at'])); ?></div>
            <div class="site-notice-title"><?php echo h($n['title']); ?></div>
            <p class="site-notice-body"><?php echo h($n['body']); ?></p>
            <div class="small text-muted"><?php echo h($n['author_name']); ?></div>
        </div>
    <?php endforeach;
}
?>

<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require_once '../includes/semester.php';
require '../includes/audit.php';
require '../includes/notifications.php';
require '../includes/site_notices.php';
require_once '../includes/flash.php';

// ── Announcements to everyone, all students or all lecturers ────────────
// Shown at the top of their dashboards until the end date (or until
// deleted) and sent to their notification bell when posted.
// Lecturers' own class announcements are separate (subject_announcements).

$error   = '';
$flash   = flash_take();
$success = $flash['success'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $error = "Your session expired or the request could not be verified. Please try again.";
    } elseif (isset($_POST['delete_id'])) {
        $id = (int)$_POST['delete_id'];
        $stmt = mysqli_prepare($conn, "SELECT title, audience FROM site_announcements WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $id);
        mysqli_stmt_execute($stmt);
        $ann = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!$ann) {
            $error = "That announcement no longer exists.";
        } else {
            $stmt = mysqli_prepare($conn, "DELETE FROM site_announcements WHERE id = ?");
            mysqli_stmt_bind_param($stmt, "i", $id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            notify_delete_group($conn, "site-ann:$id");
            audit_log($conn, 'Announcement deleted', SITE_AUDIENCES[$ann['audience']] . ": {$ann['title']}");
            $success = "Announcement \"{$ann['title']}\" deleted.";
        }
    } else {
        $audience = isset(SITE_AUDIENCES[post_string('audience')]) ? post_string('audience') : 'all';
        $title    = trim(post_string('title'));
        $body     = trim(post_string('body'));
        $expires  = post_string('expires_on');
        $exp_ok   = $expires === '' || (($d = DateTime::createFromFormat('Y-m-d', $expires)) && $d->format('Y-m-d') === $expires && $expires >= date('Y-m-d'));
        if ($title === '' || $body === '') {
            $error = "Please enter a title and a message.";
        } elseif (mb_strlen($title) > 120 || mb_strlen($body) > 1000) {
            $error = "The title can be up to 120 characters and the message up to 1000.";
        } elseif (!$exp_ok) {
            $error = "The end date must be today or later (or left empty).";
        } else {
            $exp = $expires === '' ? null : $expires;
            $uid = (int)$_SESSION['user_id'];
            $stmt = mysqli_prepare($conn, "INSERT INTO site_announcements (audience, title, body, author_id, author_name, expires_on) VALUES (?, ?, ?, ?, ?, ?)");
            mysqli_stmt_bind_param($stmt, "sssiss", $audience, $title, $body, $uid, $_SESSION['full_name'], $exp);
            mysqli_stmt_execute($stmt);
            $id = mysqli_insert_id($conn);
            mysqli_stmt_close($stmt);
            $short = mb_strimwidth($body, 0, 200, '…');
            foreach ($audience === 'all' ? ['student', 'lecturer'] : [$audience] as $role) {
                notify_role($conn, $role, 'announcement', $title, $short, "$role/{$role}_dashboard.php", "site-ann:$id");
            }
            audit_log($conn, 'Announcement posted', SITE_AUDIENCES[$audience] . ": $title" . ($exp ? " | Shown until $exp" : ''));
            $success = "Announcement posted to " . strtolower(SITE_AUDIENCES[$audience]) . ". It shows on their dashboards" . ($exp ? ' until ' . date('j M Y', strtotime($exp)) : ' until you delete it') . '.';
        }
    }
    redirect_after_success($success, $error);
}

$items = [];
try {
    $items = mysqli_fetch_all(mysqli_query($conn, "SELECT *, (expires_on IS NOT NULL AND expires_on < CURDATE()) AS expired FROM site_announcements ORDER BY created_at DESC, id DESC LIMIT 100"), MYSQLI_ASSOC);
} catch (mysqli_sql_exception $e) {
    $error = "Announcements need database/migrations/022_admin_tools.sql to be run.";
}

$page_title = 'Announcements';
$page_h1_shown = true;
require '../includes/page_start.php';
?>
        <div class="page-header">
            <div>
                <h1><i class="bi bi-megaphone me-2"></i>Announcements</h1>
                <p>Post a notice to everyone, all students or all lecturers. It appears at the top of their dashboards and in their notifications.</p>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-md-5">
                <div class="dashboard-card">
                    <div class="card-header-title"><i class="bi bi-plus-circle"></i>New announcement</div>
                    <form method="POST">
                        <?php echo csrf_field(); ?>
                        <div class="mb-3">
                            <label class="form-label" for="audience">Send to</label>
                            <select name="audience" id="audience" class="form-select">
                                <?php foreach (SITE_AUDIENCES as $k => $v): ?><option value="<?php echo $k; ?>" <?php echo post_string('audience') === $k ? 'selected' : ''; ?>><?php echo h($v); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="title">Title</label>
                            <input type="text" name="title" id="title" class="form-control" maxlength="120" required value="<?php echo $error ? h(post_string('title')) : ''; ?>">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="body">Message</label>
                            <textarea name="body" id="body" class="form-control" rows="5" maxlength="1000" required><?php echo $error ? h(post_string('body')) : ''; ?></textarea>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="expires_on">Show until <span class="text-muted small">(optional)</span></label>
                            <input type="date" name="expires_on" id="expires_on" class="form-control" min="<?php echo date('Y-m-d'); ?>" value="<?php echo $error ? h(post_string('expires_on')) : ''; ?>">
                        </div>
                        <button type="submit" class="btn btn-primary-custom w-100"><i class="bi bi-send me-1"></i>Post announcement</button>
                    </form>
                </div>
            </div>
            <div class="col-md-7">
                <div class="dashboard-card">
                    <div class="card-header-title"><i class="bi bi-list-ul"></i>Posted</div>
                    <?php if ($items): ?>
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($items as $a): ?>
                        <li class="border-bottom py-3">
                            <div class="d-flex justify-content-between gap-2">
                                <div>
                                    <span class="badge bg-secondary me-1"><?php echo h(SITE_AUDIENCES[$a['audience']]); ?></span>
                                    <?php if ($a['expired']): ?><span class="badge bg-light text-dark border">Ended</span><?php endif; ?>
                                    <strong class="d-block mt-1"><?php echo h($a['title']); ?></strong>
                                </div>
                                <form method="POST" onsubmit="return confirm('Delete this announcement? It disappears from dashboards and notifications.');">
                                    <?php echo csrf_field(); ?>
                                    <button class="btn btn-sm btn-outline-danger" name="delete_id" value="<?php echo (int)$a['id']; ?>" aria-label="Delete <?php echo h($a['title']); ?>"><i class="bi bi-trash"></i></button>
                                </form>
                            </div>
                            <p class="mb-1 mt-1 small" style="white-space:pre-line;"><?php echo h($a['body']); ?></p>
                            <div class="small text-muted"><?php echo h($a['author_name']); ?> · <?php echo date('j M Y, g:i A', strtotime($a['created_at'])); ?><?php echo $a['expires_on'] ? ' · until ' . date('j M Y', strtotime($a['expires_on'])) : ''; ?></div>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php else: ?>
                        <div class="empty-state"><i class="bi bi-megaphone"></i>No announcements yet.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
<?php require '../includes/page_end.php'; ?>

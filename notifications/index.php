<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';
require '../includes/flash.php';
require '../includes/pagination.php';
require '../includes/notifications.php';

// ── All my notifications ────────────────────────────────────────────────
// The full list behind the bell's "See all notifications", for every role
// (this folder isn't tied to one, see session_check.php). Filter by read
// state and type, mark read / unread, remove, or clear everything read.
// Works without JavaScript: every action is a small CSRF-protected form.

$user_id = (int)$_SESSION['user_id'];
$flash   = flash_take();
$success = $flash['success'] ?? '';
$error   = '';

// ?open=<id>: mark it read and go to the page it is about.
if (isset($_GET['open'])) {
    $id = (int)$_GET['open'];
    $stmt = mysqli_prepare($conn, "SELECT link FROM notifications WHERE id = ? AND user_id = ?");
    mysqli_stmt_bind_param($stmt, "ii", $id, $user_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if ($row) {
        $stmt = mysqli_prepare($conn, "UPDATE notifications SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE id = ? AND user_id = ?");
        mysqli_stmt_bind_param($stmt, "ii", $id, $user_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
    header('Location: ' . ($row && notification_link_ok($row['link']) ? '../' . $row['link'] : 'index.php'));
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post_string('action');
    $id     = (int)($_POST['id'] ?? 0);
    $queries = [
        'read'       => ["UPDATE notifications SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE id = ? AND user_id = ?", "Marked as read."],
        'unread'     => ["UPDATE notifications SET is_read = 0, read_at = NULL WHERE id = ? AND user_id = ?", "Marked as unread."],
        'delete'     => ["DELETE FROM notifications WHERE id = ? AND user_id = ?", "Notification removed."],
        'read_all'   => ["UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = ? AND is_read = 0", "All notifications marked as read."],
        'clear_read' => ["DELETE FROM notifications WHERE user_id = ? AND is_read = 1", "Read notifications cleared."],
    ];
    if (!csrf_verify()) {
        $error = "Your session expired. Please try again.";
    } elseif (!isset($queries[$action])) {
        $error = "Unknown action.";
    } else {
        $stmt = mysqli_prepare($conn, $queries[$action][0]);
        if (in_array($action, ['read_all', 'clear_read'], true)) {
            mysqli_stmt_bind_param($stmt, "i", $user_id);
        } else {
            mysqli_stmt_bind_param($stmt, "ii", $id, $user_id);
        }
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        $success = $queries[$action][1];
    }
}
redirect_after_success($success, $error);

notifications_prune($conn, $user_id);

// ── Filters ─────────────────────────────────────────────────────────────
$show = ($_GET['show'] ?? '') === 'unread' ? 'unread' : 'all';
$type = is_string($_GET['type'] ?? null) && isset(NOTIFICATION_TYPES[$_GET['type']]) ? $_GET['type'] : '';

$where  = "user_id = ?" . ($show === 'unread' ? " AND is_read = 0" : "") . ($type !== '' ? " AND type = ?" : "");
$types  = "i" . ($type !== '' ? "s" : "");
$params = $type !== '' ? [$user_id, $type] : [$user_id];

$stmt = mysqli_prepare($conn, "SELECT COUNT(*) AS c FROM notifications WHERE $where");
mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$total = (int)mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['c'];
mysqli_stmt_close($stmt);

$list = list_clamp(list_params(), $total);
$stmt = mysqli_prepare($conn, "SELECT id, type, title, body, link, is_read, created_at, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age
                               FROM notifications WHERE $where ORDER BY id DESC LIMIT ? OFFSET ?");
$page_params = array_merge($params, [$list['limit'], $list['offset']]);
mysqli_stmt_bind_param($stmt, $types . "ii", ...$page_params);
mysqli_stmt_execute($stmt);
$items = array_map('notification_present', mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC));
mysqli_stmt_close($stmt);

// Which types this user actually has, for the filter chips; and counts.
$stmt = mysqli_prepare($conn, "SELECT type, COUNT(*) AS c, SUM(is_read = 0) AS unread FROM notifications WHERE user_id = ? GROUP BY type");
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$type_counts = array_column(mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC), null, 'type');
mysqli_stmt_close($stmt);
$unread_total = array_sum(array_map(fn($r) => (int)$r['unread'], $type_counts));
$read_total   = array_sum(array_map(fn($r) => (int)$r['c'] - (int)$r['unread'], $type_counts));

$filter_url = fn(array $change) => '?' . h(http_build_query(array_filter(array_merge(['show' => $show === 'unread' ? 'unread' : '', 'type' => $type], $change))));

$page_title = 'Notifications';
$page_h1_shown = true;  // the page header shows the <h1>
require '../includes/page_start.php';
?>
        <div class="page-header">
            <div>
                <h1><i class="bi bi-bell me-2"></i>Notifications</h1>
                <p><?php echo $unread_total ? "$unread_total unread. " : "You're all caught up. "; ?>Read notifications are removed after <?php echo NOTIFICATIONS_KEEP_DAYS; ?> days.</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <form method="POST" class="m-0">
                    <?php echo csrf_field(); ?>
                    <button type="submit" name="action" value="read_all" class="btn btn-sm btn-primary-custom" <?php echo $unread_total ? '' : 'disabled'; ?>>
                        <i class="bi bi-check2-all me-1"></i>Mark all as read
                    </button>
                </form>
                <form method="POST" class="m-0" onsubmit="return confirm('Remove all <?php echo (int)$read_total; ?> read notifications?');">
                    <?php echo csrf_field(); ?>
                    <button type="submit" name="action" value="clear_read" class="btn btn-sm btn-outline-secondary" <?php echo $read_total ? '' : 'disabled'; ?>>
                        <i class="bi bi-trash3 me-1"></i>Clear read
                    </button>
                </form>
            </div>
        </div>

        <div class="dashboard-card p-0">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 px-4 pt-4 pb-3 border-bottom">
                <div class="notif-tabs border-0 p-0" role="tablist" aria-label="Show">
                    <a class="notif-tab text-decoration-none" role="tab" aria-selected="<?php echo $show === 'all' ? 'true' : 'false'; ?>" href="<?php echo $filter_url(['show' => '']); ?>">All</a>
                    <a class="notif-tab text-decoration-none" role="tab" aria-selected="<?php echo $show === 'unread' ? 'true' : 'false'; ?>" href="<?php echo $filter_url(['show' => 'unread']); ?>">Unread<?php echo $unread_total ? " ($unread_total)" : ''; ?></a>
                </div>
                <?php if (count($type_counts) > 1): ?>
                <div class="notif-filter" aria-label="Type">
                    <a href="<?php echo $filter_url(['type' => '']); ?>" class="notif-tab text-decoration-none" aria-current="<?php echo $type === '' ? 'true' : 'false'; ?>">All types</a>
                    <?php foreach (NOTIFICATION_TYPES as $key => [$icon, $label]): if (!isset($type_counts[$key])) continue; ?>
                        <a href="<?php echo $filter_url(['type' => $key]); ?>" class="notif-tab text-decoration-none" aria-current="<?php echo $type === $key ? 'true' : 'false'; ?>">
                            <i class="bi <?php echo $icon; ?> me-1 text-notif" aria-hidden="true"></i><?php echo h($label); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($items): ?>
            <?php /* "text-notif" on each part keeps dark-mode.css's blanket text
                     recolouring (it skips classes containing "text-") off these,
                     so notifications.css can give title, body and meta their own shades. */ ?>
            <ul class="notif-page-list">
                <?php foreach ($items as $n): ?>
                <li class="notif-item text-notif<?php echo $n['is_read'] ? '' : ' is-unread'; ?>">
                    <div class="notif-icon text-notif t-<?php echo h($n['type']); ?>"><i class="bi <?php echo h($n['icon']); ?> text-notif" aria-hidden="true"></i></div>
                    <div class="notif-text text-notif">
                        <div class="notif-title text-notif">
                            <?php if ($n['link']): ?>
                                <a href="?open=<?php echo $n['id']; ?>" class="text-notif"><?php echo h($n['title']); ?></a>
                            <?php else: ?>
                                <?php echo h($n['title']); ?>
                            <?php endif; ?>
                            <?php if (!$n['is_read']): ?><span class="visually-hidden"> (unread)</span><?php endif; ?>
                        </div>
                        <?php if ($n['body']): ?><div class="notif-body text-notif"><?php echo h($n['body']); ?></div><?php endif; ?>
                        <div class="notif-meta text-notif"><?php echo h($n['label']); ?> · <span class="text-notif" title="<?php echo h($n['when']); ?>"><?php echo h($n['age']); ?></span></div>
                    </div>
                    <div class="notif-actions">
                        <form method="POST">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="id" value="<?php echo $n['id']; ?>">
                            <button type="submit" name="action" value="<?php echo $n['is_read'] ? 'unread' : 'read'; ?>" class="notif-action text-notif"
                                    title="<?php echo $n['is_read'] ? 'Mark as unread' : 'Mark as read'; ?>" aria-label="<?php echo $n['is_read'] ? 'Mark as unread' : 'Mark as read'; ?>">
                                <i class="bi <?php echo $n['is_read'] ? 'bi-envelope' : 'bi-check2'; ?> text-notif" aria-hidden="true"></i>
                            </button>
                            <button type="submit" name="action" value="delete" class="notif-action is-remove text-notif" title="Remove" aria-label="Remove notification">
                                <i class="bi bi-x-lg text-notif" aria-hidden="true"></i>
                            </button>
                        </form>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php render_pagination($list, $total); ?>
            <?php else: ?>
                <div class="empty-state">
                    <i class="bi <?php echo $show === 'unread' ? 'bi-check2-circle' : 'bi-bell-slash'; ?>"></i>
                    <?php echo $show === 'unread' ? "No unread notifications." : ($type !== '' ? "No notifications of this type." : "No notifications yet. Updates about your work in SPTS will appear here."); ?>
                </div>
            <?php endif; ?>
        </div>
<?php require '../includes/page_end.php'; ?>

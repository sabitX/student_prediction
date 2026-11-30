<?php
// ── Notification bell API (JSON) ────────────────────────────────────────
// Used by assets/js/notifications.js. Every query is limited to the
// signed-in user's own notifications; changes need the CSRF token.
//
//   GET  ?action=count                     unread count + newest id
//   GET  ?action=list[&filter=unread][&after=<id>]
//                                          up to 20, newest first
//   POST action=read|unread|delete, id     one notification
//   POST action=read_all                   everything unread
//
// "count" is the bell's background check every 30 seconds, so it is a
// passive request: it doesn't count as activity for the idle timeout
// (includes/session.php), or an open tab would keep someone signed in.

$action = is_string($_REQUEST['action'] ?? null) ? $_REQUEST['action'] : '';
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'count') {
    define('SESSION_PASSIVE', true);
}
require_once '../includes/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function notif_json(array $data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit();
}

// Signed out or timed out: say so instead of redirecting to the login page.
if (!isset($_SESSION['user_id'])) {
    notif_json(['error' => 'signed_out'], 401);
}

require_once '../includes/session_check.php';
require_once '../config/config.php';
require_once '../includes/csrf.php';
require_once '../includes/notifications.php';

set_exception_handler(function (Throwable $e) {
    error_log('SPTS notifications api: ' . $e->getMessage());
    notif_json(['error' => 'server'], 500);
});

$user_id = (int)$_SESSION['user_id'];
// Nothing below writes to the session; release its lock so the page's
// own requests aren't kept waiting behind this one.
session_write_close();

function notif_summary($conn, $user_id) {
    $stmt = mysqli_prepare($conn, "SELECT COUNT(CASE WHEN is_read = 0 THEN 1 END) AS unread, COALESCE(MAX(id), 0) AS latest_id
                                   FROM notifications WHERE user_id = ?");
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return ['unread' => (int)$row['unread'], 'latest_id' => (int)$row['latest_id']];
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if ($action === 'count') {
            notif_json(notif_summary($conn, $user_id));
        }
        if ($action === 'list') {
            $unread_only = ($_GET['filter'] ?? '') === 'unread';
            $after       = max(0, (int)($_GET['after'] ?? 0));
            $sql = "SELECT id, type, title, body, link, is_read, created_at, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age
                    FROM notifications WHERE user_id = ? AND id > ?" . ($unread_only ? " AND is_read = 0" : "") . "
                    ORDER BY id DESC LIMIT 20";
            $stmt = mysqli_prepare($conn, $sql);
            mysqli_stmt_bind_param($stmt, "ii", $user_id, $after);
            mysqli_stmt_execute($stmt);
            $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
            mysqli_stmt_close($stmt);
            notif_json(notif_summary($conn, $user_id) + ['items' => array_map('notification_present', $rows)]);
        }
        notif_json(['error' => 'bad_action'], 400);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        notif_json(['error' => 'bad_method'], 405);
    }
    if (!csrf_verify()) {
        notif_json(['error' => 'csrf'], 403);
    }

    $id = (int)($_POST['id'] ?? 0);
    $queries = [
        'read'     => "UPDATE notifications SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE id = ? AND user_id = ?",
        'unread'   => "UPDATE notifications SET is_read = 0, read_at = NULL WHERE id = ? AND user_id = ?",
        'delete'   => "DELETE FROM notifications WHERE id = ? AND user_id = ?",
        'read_all' => "UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = ? AND is_read = 0",
    ];
    if (!isset($queries[$action])) {
        notif_json(['error' => 'bad_action'], 400);
    }
    $stmt = mysqli_prepare($conn, $queries[$action]);
    if ($action === 'read_all') {
        mysqli_stmt_bind_param($stmt, "i", $user_id);
    } else {
        mysqli_stmt_bind_param($stmt, "ii", $id, $user_id);
    }
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    notif_json(['ok' => true] + notif_summary($conn, $user_id));
} catch (mysqli_sql_exception $e) {
    // Most likely migration 018 hasn't been run on this database yet.
    error_log('SPTS notifications api: ' . $e->getMessage());
    notif_json(['error' => 'unavailable'], 503);
}

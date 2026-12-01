<?php
// ── In-app notifications (the bell in the top bar) ──────────────────────
// Pages call notify() when something happens that concerns someone else:
// a lecturer saves a student's marks, a student books a mentor, an admin
// enrols students or answers a support request, and so on. The bell
// (includes/page_start.php + assets/js/notifications.js) reads them through
// notifications/api.php; notifications/index.php lists them all.
//
// A notification is never essential to the action that caused it, so a
// failure here (for example, migration 018 not run yet) is logged and
// ignored: saving marks or approving a request must still work. Inside a
// caller's transaction the row commits or rolls back with the rest.
//
// group_key names the thing a notification is about ('marks:<enrolment>',
// 'support:<id>' ...). A newer event about the same thing replaces the
// unread one, so repeated mark edits make one notification, not twenty.

// type => [Bootstrap icon, label]. Same list as the ENUM in migration 018.
const NOTIFICATION_TYPES = [
    'marks'     => ['bi-pencil-square',       'Marks'],
    'warning'   => ['bi-exclamation-triangle', 'Early warning'],
    'mentoring' => ['bi-people',              'Mentoring'],
    'enrolment' => ['bi-person-check',        'Enrolment'],
    'teaching'  => ['bi-journal-bookmark',    'Teaching'],
    'account'   => ['bi-person-plus',         'Accounts'],
    'support'   => ['bi-life-preserver',      'Support'],
    'security'  => ['bi-shield-lock',         'Security'],
    'system'    => ['bi-calendar3',           'Semester'],
    'announcement' => ['bi-megaphone',        'Announcement'],
];

// Read notifications older than this are removed when the list is opened.
const NOTIFICATIONS_KEEP_DAYS = 90;

// Adds one notification for one user. $link is a path from the app root,
// e.g. 'student/mentorship.php'. Returns true when it was saved.
function notify($conn, $user_id, $type, $title, $body = null, $link = null, $group_key = null) {
    $user_id = (int)$user_id;
    if ($user_id <= 0 || !isset(NOTIFICATION_TYPES[$type]) || trim((string)$title) === '') {
        return false;
    }
    $title = mb_substr(trim($title), 0, 150);
    $body  = ($body === null || trim($body) === '') ? null : mb_substr(trim($body), 0, 500);
    $link  = notification_link_ok($link) ? $link : null;
    try {
        if ($group_key !== null) {
            // Replace rather than update, so the newer event gets a new id:
            // it moves to the top and the bell's poll sees it as new.
            $stmt = mysqli_prepare($conn, "DELETE FROM notifications WHERE user_id = ? AND group_key = ? AND is_read = 0");
            mysqli_stmt_bind_param($stmt, "is", $user_id, $group_key);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
        $stmt = mysqli_prepare($conn, "INSERT INTO notifications (user_id, type, title, body, link, group_key) VALUES (?, ?, ?, ?, ?, ?)");
        mysqli_stmt_bind_param($stmt, "isssss", $user_id, $type, $title, $body, $link, $group_key);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        return true;
    } catch (mysqli_sql_exception $e) {
        error_log('SPTS notify: ' . $e->getMessage());
        return false;
    }
}

// The same notification for several users. $except is a user id to skip
// (usually whoever did the thing).
function notify_users($conn, array $user_ids, $type, $title, $body = null, $link = null, $group_key = null, $except = 0) {
    foreach (array_unique(array_map('intval', $user_ids)) as $uid) {
        if ($uid !== (int)$except) {
            notify($conn, $uid, $type, $title, $body, $link, $group_key);
        }
    }
}

// Every account with this role, except $except.
function notify_role($conn, $role, $type, $title, $body = null, $link = null, $group_key = null, $except = 0) {
    $stmt = mysqli_prepare($conn, "SELECT id FROM users WHERE role = ?");
    mysqli_stmt_bind_param($stmt, "s", $role);
    mysqli_stmt_execute($stmt);
    $ids = array_column(mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC), 'id');
    mysqli_stmt_close($stmt);
    notify_users($conn, $ids, $type, $title, $body, $link, $group_key, $except);
}

// A student identified by students.id rather than users.id.
function notify_student($conn, $student_db_id, $type, $title, $body = null, $link = null, $group_key = null) {
    $user_id = student_user_id($conn, $student_db_id);
    return $user_id ? notify($conn, $user_id, $type, $title, $body, $link, $group_key) : false;
}

function student_user_id($conn, $student_db_id) {
    $stmt = mysqli_prepare($conn, "SELECT user_id FROM students WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $student_db_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ? (int)$row['user_id'] : 0;
}

// The thing is dealt with (e.g. another admin resolved the request): mark
// everyone's unread notifications about it as read.
function notify_mark_group_read($conn, $group_key) {
    try {
        $stmt = mysqli_prepare($conn, "UPDATE notifications SET is_read = 1, read_at = NOW() WHERE group_key = ? AND is_read = 0");
        mysqli_stmt_bind_param($stmt, "s", $group_key);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    } catch (mysqli_sql_exception $e) {
        error_log('SPTS notify_mark_group_read: ' . $e->getMessage());
    }
}

// The thing is gone (e.g. a deleted announcement): remove the unread
// notifications about it; read ones stay in the history.
function notify_delete_group($conn, $group_key) {
    try {
        $stmt = mysqli_prepare($conn, "DELETE FROM notifications WHERE group_key = ? AND is_read = 0");
        mysqli_stmt_bind_param($stmt, "s", $group_key);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    } catch (mysqli_sql_exception $e) {
        error_log('SPTS notify_delete_group: ' . $e->getMessage());
    }
}

// Unread count for the bell, or 0 if the table isn't there yet.
function notification_unread_count($conn, $user_id) {
    try {
        $stmt = mysqli_prepare($conn, "SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0");
        mysqli_stmt_bind_param($stmt, "i", $user_id);
        mysqli_stmt_execute($stmt);
        $c = (int)mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['c'];
        mysqli_stmt_close($stmt);
        return $c;
    } catch (mysqli_sql_exception $e) {
        return 0;
    }
}

// Links only ever point inside the app: "<area>/<page>.php" plus an
// optional query string or #anchor.
function notification_link_ok($link) {
    return is_string($link)
        && preg_match('~^(admin|lecturer|student|auth|notifications)/[a-z_]+\.php([?#][A-Za-z0-9_=&%#.\-]*)?$~', $link) === 1;
}

// "5 min ago", "Yesterday", "3 Mar" — from an age in seconds.
function notification_age_label($seconds, $created_at) {
    $s = max(0, (int)$seconds);
    if ($s < 60)        return 'Just now';
    if ($s < 3600)      return floor($s / 60) . ' min ago';
    if ($s < 86400)     return floor($s / 3600) . ' h ago';
    if ($s < 2 * 86400) return 'Yesterday';
    if ($s < 7 * 86400) return floor($s / 86400) . ' days ago';
    return date('j M Y', strtotime($created_at));
}

// One row shaped for the bell's JSON and the full list.
function notification_present(array $row) {
    $type = NOTIFICATION_TYPES[$row['type']] ?? NOTIFICATION_TYPES['system'];
    return [
        'id'      => (int)$row['id'],
        'type'    => $row['type'],
        'icon'    => $type[0],
        'label'   => $type[1],
        'title'   => $row['title'],
        'body'    => $row['body'],
        'link'    => notification_link_ok($row['link']) ? $row['link'] : null,
        'is_read' => (bool)$row['is_read'],
        'age'     => notification_age_label($row['age'], $row['created_at']),
        'when'    => date('j M Y, g:i A', strtotime($row['created_at'])),
    ];
}

function notifications_prune($conn, $user_id) {
    try {
        $stmt = mysqli_prepare($conn, "DELETE FROM notifications WHERE user_id = ? AND is_read = 1
                                       AND created_at < NOW() - INTERVAL " . NOTIFICATIONS_KEEP_DAYS . " DAY");
        mysqli_stmt_bind_param($stmt, "i", $user_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    } catch (mysqli_sql_exception $e) {
        // Table missing: nothing to prune.
    }
}
?>

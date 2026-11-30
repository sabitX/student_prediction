<?php
// ── Audit trail for administrator actions ───────────────────────────────
// Mark changes are logged by includes/marks.php; this records everything
// an administrator does to accounts, subjects, enrolments and semesters,
// so the Audit Log shows who changed what. actor_name is kept on the row,
// so the history survives the admin's account being deleted later.
//
// Writes as part of the caller's transaction when one is open.

function audit_log($conn, $action, $details) {
    $user_id = (int)($_SESSION['user_id'] ?? 0) ?: null;
    $actor   = $_SESSION['full_name'] ?? null;
    $stmt = mysqli_prepare($conn, "INSERT INTO audit_logs (user_id, actor_name, action, details) VALUES (?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, "isss", $user_id, $actor, $action, $details);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

// Declines a mentor's open sessions (they are leaving, or are no longer a
// mentor) so mentees aren't left waiting on requests nobody can answer.
// Returns how many sessions were declined.
function decline_open_mentor_sessions($conn, $mentor_user_id) {
    // Tell each mentee first, while the sessions can still be found.
    require_once __DIR__ . '/notifications.php';
    $stmt = mysqli_prepare($conn, "SELECT ms.session_id, ms.session_date, ms.mentor_name, s.user_id AS mentee_user_id, sub.subject_code
                                   FROM mentorship_sessions ms
                                   JOIN students s ON s.id = ms.mentee_id
                                   JOIN subjects sub ON sub.id = ms.subject_id
                                   WHERE ms.mentor_id = ? AND ms.status IN ('Pending','Approved')");
    mysqli_stmt_bind_param($stmt, "i", $mentor_user_id);
    mysqli_stmt_execute($stmt);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $ms) {
        notify($conn, $ms['mentee_user_id'], 'mentoring', "Mentoring session declined ({$ms['subject_code']})",
            "{$ms['mentor_name']} is no longer available as a mentor, so your session on "
            . date('D j M Y, g:i A', strtotime($ms['session_date'])) . " was declined. You can book another mentor.",
            'student/mentorship.php', "ms:{$ms['session_id']}");
    }
    mysqli_stmt_close($stmt);

    $stmt = mysqli_prepare($conn, "UPDATE mentorship_sessions SET status = 'Declined' WHERE mentor_id = ? AND status IN ('Pending','Approved')");
    mysqli_stmt_bind_param($stmt, "i", $mentor_user_id);
    mysqli_stmt_execute($stmt);
    $n = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    return $n;
}
?>

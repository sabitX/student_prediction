<?php
// ── Shared mentorship rules ─────────────────────────────────────────────
// Used by student/mentorship.php (students book and cancel) and by
// lecturer/lecturer_dashboard.php (lecturers handle requests).
//
// Who can mentor: any lecturer, for any subject the student takes. The
// lecturer who teaches that subject this semester (lecturer_subjects) is
// listed first and marked "Recommended". Students don't mentor other
// students (migration 020 removed peer mentoring; a database trigger
// accepts lecturers only).
// The subject must not be archived.

define('SESSION_CLASH_MINUTES', 60);   // a mentor can't have two sessions this close together
define('SESSION_MAX_DAYS_AHEAD', 180);
define('SESSION_NOTES_MAX', 500);
define('MENTOR_NOTES_MAX', 1000);      // the lecturer's notes after a session
define('FEEDBACK_MAX', 500);           // the student's comment with a rating

require_once __DIR__ . '/notifications.php';

// Every lecturer, excluding the requesting user, for help with a subject.
// 'recommended' = 1 for the lecturer(s) teaching that subject in
// $semester_id (the student's current intake); they come first.
function find_mentors($conn, $subject_id, $exclude_user_id, $semester_id) {
    $stmt = mysqli_prepare($conn,
        "SELECT u.id, u.full_name, u.email, 'Lecturer' AS mentor_type,
                EXISTS (SELECT 1 FROM lecturer_subjects ls
                        WHERE ls.user_id = u.id AND ls.semester_id = ? AND ls.subject_id = ?) AS recommended
         FROM users u
         WHERE u.role = 'lecturer' AND u.id <> ?
         ORDER BY recommended DESC, u.full_name");
    mysqli_stmt_bind_param($stmt, "iii", $semester_id, $subject_id, $exclude_user_id);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}

// The matching mentor row if $mentor_id may mentor $subject_id, else null.
function valid_mentor_for_subject($conn, $mentor_id, $subject_id, $exclude_user_id, $semester_id) {
    foreach (find_mentors($conn, $subject_id, $exclude_user_id, $semester_id) as $m) {
        if ((int)$m['id'] === (int)$mentor_id) {
            return $m;
        }
    }
    return null;
}

// Parses an <input type="datetime-local"> value. Returns [DateTime|null, error].
function parse_session_datetime($raw) {
    $dt = DateTime::createFromFormat('Y-m-d\TH:i', trim((string)$raw));
    if (!$dt || $dt->format('Y-m-d\TH:i') !== trim((string)$raw)) {
        return [null, "Please choose a valid date and time."];
    }
    $now = new DateTime();
    if ($dt <= $now) {
        return [null, "The session must be in the future."];
    }
    if ($dt > (clone $now)->modify('+' . SESSION_MAX_DAYS_AHEAD . ' days')) {
        return [null, "Sessions can be booked at most " . SESSION_MAX_DAYS_AHEAD . " days ahead."];
    }
    return [$dt, ''];
}

// Does the mentor already have an approved session near this time?
function mentor_has_clash($conn, $mentor_id, DateTime $when, $ignore_session_id = 0) {
    $at = $when->format('Y-m-d H:i:s');
    $stmt = mysqli_prepare($conn, "SELECT 1 FROM mentorship_sessions
                                   WHERE mentor_id = ? AND status = 'Approved' AND session_id <> ?
                                     AND ABS(TIMESTAMPDIFF(MINUTE, session_date, ?)) < " . SESSION_CLASH_MINUTES);
    mysqli_stmt_bind_param($stmt, "iis", $mentor_id, $ignore_session_id, $at);
    mysqli_stmt_execute($stmt);
    $clash = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
    mysqli_stmt_close($stmt);
    return $clash;
}

// Mentor-side actions: approve / decline / complete / reschedule, and
// 'notes' (write or change the notes of a completed session). Completing
// can carry notes too ($notes); the student sees them with the session.
// Only affects sessions where $mentor_id is the mentor, and only from a
// sensible current status. Returns [ok, message].
function mentor_session_action($conn, $mentor_id, $session_id, string $action, string $new_date_raw = '', string $notes = '') {
    $stmt = mysqli_prepare($conn, "SELECT ms.status, ms.session_date, ms.mentor_name, s.user_id AS mentee_user_id, sub.subject_code
                                   FROM mentorship_sessions ms
                                   JOIN students s ON s.id = ms.mentee_id
                                   JOIN subjects sub ON sub.id = ms.subject_id
                                   WHERE ms.session_id = ? AND ms.mentor_id = ?");
    mysqli_stmt_bind_param($stmt, "ii", $session_id, $mentor_id);
    mysqli_stmt_execute($stmt);
    $sess = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$sess) {
        return [false, "Session not found."];
    }

    $allowed_from = [
        'approve'    => ['Pending'],
        'decline'    => ['Pending', 'Approved'],
        'complete'   => ['Approved'],
        'reschedule' => ['Pending', 'Approved'],
        'notes'      => ['Completed'],
    ];
    if (!isset($allowed_from[$action]) || !in_array($sess['status'], $allowed_from[$action], true)) {
        return [false, "That action isn't possible — this session is " . strtolower($sess['status']) . "."];
    }

    if ($action === 'complete' && strtotime($sess['session_date']) > time()) {
        return [false, "A session can only be marked completed after it has taken place."];
    }
    $notes = trim(str_replace("\r\n", "\n", $notes));
    if (mb_strlen($notes) > MENTOR_NOTES_MAX) {
        return [false, "Notes can be at most " . MENTOR_NOTES_MAX . " characters."];
    }

    if ($action === 'notes') {
        $value = $notes === '' ? null : $notes;
        $stmt = mysqli_prepare($conn, "UPDATE mentorship_sessions SET mentor_notes = ? WHERE session_id = ? AND mentor_id = ?");
        mysqli_stmt_bind_param($stmt, "sii", $value, $session_id, $mentor_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        if ($value !== null) {
            notify($conn, $sess['mentee_user_id'], 'mentoring', "Notes from your mentoring session ({$sess['subject_code']})",
                "{$sess['mentor_name']} wrote notes for your session on " . date('D j M Y', strtotime($sess['session_date'])) . ". Read them on the Mentorship page.",
                'student/mentorship.php#history', "ms:$session_id");
        }
        return [true, $value === null ? "Notes removed." : "Notes saved. The student can read them on their Mentorship page."];
    }

    if ($action === 'approve' || $action === 'reschedule') {
        if ($action === 'reschedule') {
            [$when, $err] = parse_session_datetime($new_date_raw);
            if (!$when) return [false, $err];
        } else {
            $when = new DateTime($sess['session_date']);
            if ($when <= new DateTime()) {
                return [false, "This requested time has already passed — reschedule it instead."];
            }
        }
        if (mentor_has_clash($conn, $mentor_id, $when, $session_id)) {
            return [false, "You already have an approved session within " . SESSION_CLASH_MINUTES . " minutes of that time."];
        }
        $at = $when->format('Y-m-d H:i:s');
        $stmt = mysqli_prepare($conn, "UPDATE mentorship_sessions SET status = 'Approved', session_date = ? WHERE session_id = ? AND mentor_id = ?");
        mysqli_stmt_bind_param($stmt, "sii", $at, $session_id, $mentor_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        notify($conn, $sess['mentee_user_id'], 'mentoring',
            ($action === 'approve' ? "Mentoring session approved" : "Mentoring session moved") . " ({$sess['subject_code']})",
            "{$sess['mentor_name']} " . ($action === 'approve' ? 'approved your session for ' : 'rescheduled your session to ')
            . $when->format('D j M Y, g:i A') . ".",
            'student/mentorship.php', "ms:$session_id");
        return [true, $action === 'approve' ? "Session approved." : "Session rescheduled to " . $when->format('d M Y, h:i A') . " and approved."];
    }

    $new_status = ($action === 'decline') ? 'Declined' : 'Completed';
    $notes_value = ($action === 'complete' && $notes !== '') ? $notes : null;
    $stmt = mysqli_prepare($conn, "UPDATE mentorship_sessions SET status = ?, mentor_notes = COALESCE(?, mentor_notes) WHERE session_id = ? AND mentor_id = ?");
    mysqli_stmt_bind_param($stmt, "ssii", $new_status, $notes_value, $session_id, $mentor_id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    $when_text = date('D j M Y, g:i A', strtotime($sess['session_date']));
    notify($conn, $sess['mentee_user_id'], 'mentoring',
        "Mentoring session " . strtolower($new_status) . " ({$sess['subject_code']})",
        $new_status === 'Declined'
            ? "{$sess['mentor_name']} can't take your session on $when_text. You can book another mentor for {$sess['subject_code']}."
            : "{$sess['mentor_name']} marked your session on $when_text as completed"
              . ($notes_value !== null ? ' and wrote notes for you' : '') . ". Tell them how it went: rate the session on the Mentorship page.",
        'student/mentorship.php' . ($new_status === 'Completed' ? '#history' : ''), "ms:$session_id");
    return [true, "Session " . strtolower($new_status) . "."];
}

// A student rates one of their own completed sessions (1 to 5 stars) with
// an optional comment; they can change it later. The lecturer is told.
// Returns [ok, message].
function student_session_feedback($conn, $student_db_id, $session_id, $rating_raw, $comment_raw) {
    $rating  = filter_var($rating_raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
    $comment = trim(str_replace("\r\n", "\n", (string)$comment_raw));
    if ($rating === false) {
        return [false, "Choose from 1 to 5 stars."];
    }
    if (mb_strlen($comment) > FEEDBACK_MAX) {
        return [false, "Your comment can be at most " . FEEDBACK_MAX . " characters."];
    }
    $stmt = mysqli_prepare($conn, "SELECT ms.mentor_id, ms.session_date, ms.rating, sub.subject_code, u.full_name AS mentee_name
                                   FROM mentorship_sessions ms
                                   JOIN subjects sub ON sub.id = ms.subject_id
                                   JOIN students s ON s.id = ms.mentee_id JOIN users u ON u.id = s.user_id
                                   WHERE ms.session_id = ? AND ms.mentee_id = ? AND ms.status = 'Completed'");
    mysqli_stmt_bind_param($stmt, "ii", $session_id, $student_db_id);
    mysqli_stmt_execute($stmt);
    $sess = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$sess) {
        return [false, "You can only rate your own completed sessions."];
    }
    $comment_value = $comment === '' ? null : $comment;
    $stmt = mysqli_prepare($conn, "UPDATE mentorship_sessions SET rating = ?, feedback = ?, feedback_at = NOW() WHERE session_id = ? AND mentee_id = ?");
    mysqli_stmt_bind_param($stmt, "isii", $rating, $comment_value, $session_id, $student_db_id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    if ($sess['mentor_id']) {
        notify($conn, $sess['mentor_id'], 'mentoring', ($sess['rating'] === null ? "New session feedback" : "Session feedback changed") . " ({$sess['subject_code']})",
            "{$sess['mentee_name']} rated your session on " . date('D j M Y', strtotime($sess['session_date'])) . " $rating of 5."
            . ($comment_value !== null ? ' "' . mb_substr($comment_value, 0, 160) . (mb_strlen($comment_value) > 160 ? '…' : '') . '"' : ''),
            'lecturer/lecturer_dashboard.php#completed-sessions', "ms-fb:$session_id");
    }
    return [true, $sess['rating'] === null ? "Thank you. Your feedback was sent to your lecturer." : "Your feedback was updated."];
}

// Stars for a rating, with the number for screen readers.
function rating_stars_html($rating) {
    $rating = (int)$rating;
    return '<span class="rating-text-stars" role="img" aria-label="' . $rating . ' out of 5 stars">'
         . str_repeat('<i class="bi bi-star-fill star-text-icon" aria-hidden="true"></i>', $rating)
         . str_repeat('<i class="bi bi-star star-text-icon" aria-hidden="true"></i>', 5 - $rating) . '</span>';
}
?>

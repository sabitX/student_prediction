<?php
// ── "Your marks were posted" emails ─────────────────────────────────────
// When a lecturer saves marks (the Enter Marks grid or a CSV upload), each
// student whose marks changed gets one email listing that subject's marks
// as they now stand, unless they switched these emails off in My Details
// (students.email_marks, migration 021). The notification bell is told in
// every case (includes/marks.php).
//
// Sending one email per student can take a while on a large class, so the
// lecturer's page is answered first (respond_then_continue()) and the
// emails go out after it. A failed email is logged and skipped: the marks
// are saved and the bell has them either way.

require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/grading.php';

// Sends the whole response now and lets the script carry on, so slow work
// afterwards (emails) doesn't keep the user waiting. Either call it after
// header('Location: ...'), or ob_start() before printing a page and call
// it at the end: everything buffered is sent as the page. The session is
// closed first, or the user's next page would wait for this request.
function respond_then_continue() {
    $body = '';
    while (ob_get_level() > 0) {
        $body = ob_get_clean() . $body;   // outer buffers hold earlier output
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    ignore_user_abort(true);
    @set_time_limit(300);
    if (function_exists('fastcgi_finish_request')) {   // PHP-FPM (the live server)
        echo $body;
        fastcgi_finish_request();
        return;
    }
    // Apache module (XAMPP): say how long the response is and close the
    // connection after it, so the browser doesn't wait for the script.
    if (!headers_sent() && !ini_get('zlib.output_compression')) {
        header('Content-Length: ' . strlen($body));
        header('Connection: close');
    }
    echo $body;
    flush();
}

// Emails each of these students about their marks in one class.
// $student_db_ids: students.id of everyone whose marks were just saved.
// Returns [sent, skipped_by_setting, failed].
function send_marks_emails($conn, array $student_db_ids, $subject_id, $semester_id, $lecturer_name) {
    $counts = [0, 0, 0];
    $student_db_ids = array_values(array_unique(array_map('intval', $student_db_ids)));
    if (!$student_db_ids || !mail_is_configured()) {
        return $counts;
    }
    $id_list = implode(",", $student_db_ids);   // ints only
    $stmt = mysqli_prepare($conn,
        "SELECT s.id AS student_db_id, s.email_marks, u.full_name, u.email, sub.subject_code, sub.subject_name, sem.semester_name,
                p.assignment, p.midterm, p.final_exam, p.attendance, pr.total_score, pr.result_status, " . WEIGHTS_COLS . "
         FROM student_enrollments e
         JOIN students s ON s.id = e.student_id
         JOIN users u ON u.id = s.user_id
         JOIN subjects sub ON sub.id = e.subject_id
         JOIN semesters sem ON sem.id = e.semester_id
         " . WEIGHTS_JOIN . "
         LEFT JOIN performance p ON p.enrollment_id = e.id
         LEFT JOIN predictions pr ON pr.student_id = e.student_id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
         WHERE e.subject_id = ? AND e.semester_id = ? AND e.student_id IN ($id_list)");
    mysqli_stmt_bind_param($stmt, "ii", $subject_id, $semester_id);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    foreach ($rows as $r) {
        if (!(int)$r['email_marks']) {
            $counts[1]++;
            continue;
        }
        if (send_mail($r['email'], $r['full_name'], "Marks updated: {$r['subject_code']} {$r['subject_name']}", marks_mail_body($r, $subject_id, $lecturer_name))) {
            $counts[0]++;
        } else {
            $counts[2]++;
            error_log("SPTS marks email to student {$r['student_db_id']} failed");
        }
    }
    return $counts;
}

// The branded message (includes/mail_template.php) for one student's row.
function marks_mail_body(array $r, $subject_id, $lecturer_name) {
    $weights = row_weights($r);
    $names   = ['assignment' => 'Assignment', 'midterm' => 'Midterm', 'final_exam' => 'Final exam', 'attendance' => 'Attendance'];
    $details = [];
    $waiting = [];
    foreach ($names as $c => $label) {
        $value = $r[$c] === null ? 'Not marked yet' : rtrim(rtrim(number_format((float)$r[$c], 2), '0'), '.') . '%';
        $details[] = ["$label (" . weight_pct($weights[$c]) . " of the subject)", $value];
        if ($r[$c] === null) $waiting[] = strtolower($label);
    }
    if ($r['total_score'] !== null) {
        $details[] = ['Result', number_format((float)$r['total_score'], 1) . "% · {$r['result_status']}"];
        $lead = $r['result_status'] === 'Fail' || $r['result_status'] === 'At Risk'
            ? 'Your result is below the ' . PASS_MARK . '% pass mark. Talk to your lecturer, or book a mentoring session, about what to do next.'
            : 'All four marks are in, so this is your result for the subject.';
    } else {
        $lead = 'Still to come: ' . implode(', ', $waiting) . '. Your result shows once all four marks are in.';
    }
    $subject = "{$r['subject_code']} {$r['subject_name']}";
    return [
        'preheader'  => "$lecturer_name has posted or changed your marks in {$r['subject_code']}.",
        'heading'    => "Marks updated in {$r['subject_code']}",
        'greeting'   => "Hello {$r['full_name']},",
        'paragraphs' => ["$lecturer_name has posted or changed your marks in $subject ({$r['semester_name']}). Here they are as they stand now:"],
        'details'    => $details,
        'lead'       => [$lead],
        'buttons'    => [['label' => 'See this subject', 'url' => app_url('/student/subject.php?id=' . (int)$subject_id), 'text' => 'Your marks, outcomes and what is still to come']],
        'note'       => "You get this email because \"Email me when my marks are posted\" is on. You can turn it off in My Details: " . app_url('/student/profile.php'),
    ];
}
?>

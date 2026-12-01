<?php
// ── "Add to calendar" for an approved mentoring session ─────────────────
// Sends one session as an .ics calendar file, which Google Calendar,
// Outlook and phone calendars can all open. Only the student who booked it
// can download it, and only while it is Approved. Times are written in UTC
// so every calendar shows them in the reader's own time zone.
require '../includes/session_check.php';   // student/ folder: students only
require '../config/config.php';
require '../includes/mentorship.php';       // SESSION_CLASH_MINUTES = session length

$session_id = (int)($_GET['sid'] ?? 0);
$stmt = mysqli_prepare($conn, "SELECT ms.session_id, ms.session_date, ms.mentor_name, ms.meeting_notes, sub.subject_code, sub.subject_name, u.email AS mentor_email
                               FROM mentorship_sessions ms
                               JOIN students s ON s.id = ms.mentee_id AND s.user_id = ?
                               JOIN subjects sub ON sub.id = ms.subject_id
                               LEFT JOIN users u ON u.id = ms.mentor_id
                               WHERE ms.session_id = ? AND ms.status = 'Approved'");
mysqli_stmt_bind_param($stmt, "ii", $_SESSION['user_id'], $session_id);
mysqli_stmt_execute($stmt);
$ms = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

if (!$ms) {
    set_page_notice('denied', "That session isn't an approved session of yours, so there's no calendar file for it.");
    header('Location: mentorship.php');
    exit();
}

// Text values: escape \ ; , and line breaks (RFC 5545).
$ics_text = fn($s) => str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ["\\\\", '\;', '\,', '\n', '\n', '\n'], (string)$s);
// Lines longer than 75 bytes continue on the next line after a space (the
// space counts, so continuation lines carry at most 74 bytes of text).
$fold = function ($line) {
    $out = '';
    $max = 75;
    while (strlen($line) > $max) {
        $part = mb_strcut($line, 0, $max, 'UTF-8');
        $out .= $part . "\r\n ";
        $line = substr($line, strlen($part));
        $max  = 74;
    }
    return $out . $line;
};

$start = new DateTime($ms['session_date']);   // stored in the app's time zone (config.php)
$end   = (clone $start)->modify('+' . SESSION_CLASH_MINUTES . ' minutes');
$utc   = fn(DateTime $d) => (clone $d)->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');

$description = "Mentoring session for {$ms['subject_code']} {$ms['subject_name']} with {$ms['mentor_name']}"
             . ($ms['mentor_email'] ? " ({$ms['mentor_email']})" : '') . '.'
             . ($ms['meeting_notes'] ? "\nYour note: {$ms['meeting_notes']}" : '')
             . "\nBooked through SPTS, Nilai University.";

$lines = [
    'BEGIN:VCALENDAR',
    'VERSION:2.0',
    'PRODID:-//Nilai University//SPTS//EN',
    'CALSCALE:GREGORIAN',
    'METHOD:PUBLISH',
    'BEGIN:VEVENT',
    'UID:spts-session-' . (int)$ms['session_id'] . '@' . ($_SERVER['HTTP_HOST'] ?? 'spts'),
    'DTSTAMP:' . gmdate('Ymd\THis\Z'),
    'DTSTART:' . $utc($start),
    'DTEND:' . $utc($end),
    'SUMMARY:' . $ics_text("Mentoring: {$ms['subject_code']} with {$ms['mentor_name']}"),
    'DESCRIPTION:' . $ics_text($description),
    'LOCATION:' . $ics_text('Nilai University (confirm the room with your lecturer)'),
    'BEGIN:VALARM',
    'ACTION:DISPLAY',
    'DESCRIPTION:' . $ics_text("Mentoring session for {$ms['subject_code']} in 1 hour"),
    'TRIGGER:-PT1H',
    'END:VALARM',
    'END:VEVENT',
    'END:VCALENDAR',
];

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="SPTS_mentoring_' . preg_replace('/[^A-Za-z0-9]+/', '', $ms['subject_code']) . '_' . $start->format('Y-m-d') . '.ics"');
echo implode("\r\n", array_map($fold, $lines)) . "\r\n";

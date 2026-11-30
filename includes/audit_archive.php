<?php
// ── Monthly audit-log archive ───────────────────────────────────────────
// The audit log keeps the current month. On the first sign-in after a month
// ends (auth/login.php), each earlier month still in the table is written to
// a PDF (includes/pdf.php), emailed to every administrator, and deleted —
// but only once at least one email was accepted, so nothing is lost while
// email is down: the entries simply stay and the next sign-in tries again.
//
// The work runs after the sign-in response has gone (PHP-FPM), and a
// database lock stops two sign-ins archiving the same month twice.

require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/audit.php';

const AUDIT_ARCHIVE_MAX_MONTHS = 3;   // per run, so one sign-in never works through a long backlog

// Start of the current month: everything before it is due for archiving.
function audit_archive_cutoff() {
    return date('Y-m-01 00:00:00');
}

// Cheap check (uses idx_audit_time): is any month waiting?
function audit_archive_due($conn) {
    $stmt = mysqli_prepare($conn, "SELECT 1 FROM audit_logs WHERE created_at < ? LIMIT 1");
    $cutoff = audit_archive_cutoff();
    mysqli_stmt_bind_param($stmt, "s", $cutoff);
    mysqli_stmt_execute($stmt);
    $due = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
    mysqli_stmt_close($stmt);
    return $due;
}

// Called after a successful sign-in. Does nothing unless a month is due;
// then archives after the response, so the person isn't kept waiting.
function audit_archive_after_response($conn) {
    if (!audit_archive_due($conn)) {
        return;
    }
    register_shutdown_function(function () use ($conn) {
        // Release the session first: the browser's next page uses it.
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        ignore_user_abort(true);
        @set_time_limit(120);
        try {
            audit_archive_run($conn);
        } catch (Throwable $e) {
            error_log('SPTS audit archive: ' . $e->getMessage());
        }
    });
}

// Tells the admins once per month (not at every sign-in) that a month
// couldn't be archived.
function audit_archive_warn_once($conn, $month, $message) {
    $key = "audit-archive:$month";
    $stmt = mysqli_prepare($conn, "SELECT 1 FROM notifications WHERE group_key = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "s", $key);
    try {
        mysqli_stmt_execute($stmt);
        $told = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
    } catch (mysqli_sql_exception $e) {
        $told = false;
    }
    mysqli_stmt_close($stmt);
    if (!$told) {
        notify_role($conn, 'admin', 'security', 'Audit log not archived yet', $message, 'admin/audit_logs.php', $key);
    }
}

// Archives every complete month before this one (at most
// AUDIT_ARCHIVE_MAX_MONTHS). Returns the labels of the months archived.
function audit_archive_run($conn) {
    $lock = mysqli_fetch_row(mysqli_query($conn, "SELECT GET_LOCK('spts_audit_archive', 0)"))[0] ?? 0;
    if ((int)$lock !== 1) {
        return [];   // another sign-in is already doing it
    }
    $done = [];
    try {
        $cutoff = audit_archive_cutoff();
        for ($i = 0; $i < AUDIT_ARCHIVE_MAX_MONTHS; $i++) {
            $stmt = mysqli_prepare($conn, "SELECT MIN(created_at) AS first FROM audit_logs WHERE created_at < ?");
            mysqli_stmt_bind_param($stmt, "s", $cutoff);
            mysqli_stmt_execute($stmt);
            $first = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['first'];
            mysqli_stmt_close($stmt);
            if ($first === null) {
                break;
            }
            $from  = date('Y-m-01 00:00:00', strtotime($first));
            $to    = date('Y-m-01 00:00:00', strtotime("$from +1 month"));
            $month = date('Y-m', strtotime($from));
            $label = date('F Y', strtotime($from));

            $stmt = mysqli_prepare($conn, "SELECT a.id, a.created_at, COALESCE(u.full_name, a.actor_name, 'System') AS actor, a.action, a.details
                                           FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
                                           WHERE a.created_at >= ? AND a.created_at < ? ORDER BY a.created_at, a.id");
            mysqli_stmt_bind_param($stmt, "ss", $from, $to);
            mysqli_stmt_execute($stmt);
            $logs = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
            mysqli_stmt_close($stmt);
            if (!$logs) {
                break;
            }
            if (!mail_is_configured()) {
                audit_archive_warn_once($conn, $month, "The audit log for $label couldn't be emailed because email isn't set up on this server, so its entries were kept.");
                break;
            }

            $pdf = pdf_table_document(
                "SPTS Audit Log — $label",
                "Nilai University · Student Performance Tracking System · " . count($logs) . " entries · generated " . date('j M Y, g:i A'),
                ['When' => 16, 'Who' => 22, 'Action' => 24, 'Details' => 98],
                array_map(fn($l) => [date('Y-m-d H:i', strtotime($l['created_at'])), $l['actor'], $l['action'], (string)$l['details']], $logs)
            );

            $sent = 0;
            foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT full_name, email FROM users WHERE role = 'admin'"), MYSQLI_ASSOC) as $admin) {
                $ok = send_mail($admin['email'], $admin['full_name'], "SPTS audit log — $label", [
                    'heading'    => "Audit log for $label",
                    'greeting'   => "Hello {$admin['full_name']},",
                    'paragraphs' => ["Attached is the SPTS audit log for $label: " . count($logs) . " entries (every mark change and administrator action)."],
                    'details'    => [['Month', $label], ['Entries', (string)count($logs)], ['File', "SPTS_audit_log_$month.pdf"]],
                    'after'      => ["The system keeps the current month's entries only, so these have now been removed from the Audit Log page. Please keep this PDF with your records."],
                ], [['name' => "SPTS_audit_log_$month.pdf", 'type' => 'application/pdf', 'data' => $pdf]]);
                if ($ok) $sent++;
            }

            if ($sent === 0) {
                // Nothing reached anyone: keep the entries and say so (once a month).
                audit_archive_warn_once($conn, $month, "The audit log for $label couldn't be emailed, so its entries were kept. It will be tried again at the next sign-in.");
                break;
            }

            // Only what went into the PDF is removed (newer rows can't sneak in).
            $last_id = max(array_map('intval', array_column($logs, 'id')));
            $stmt = mysqli_prepare($conn, "DELETE FROM audit_logs WHERE created_at >= ? AND created_at < ? AND id <= ?");
            mysqli_stmt_bind_param($stmt, "ssi", $from, $to, $last_id);
            mysqli_stmt_execute($stmt);
            $removed = mysqli_stmt_affected_rows($stmt);
            mysqli_stmt_close($stmt);

            // Recorded as the system's doing, not whoever happened to sign in.
            $stmt = mysqli_prepare($conn, "INSERT INTO audit_logs (user_id, actor_name, action, details) VALUES (NULL, 'System', 'Audit log archived', ?)");
            $details = "$label: $removed entries emailed as PDF to $sent administrator(s), then removed";
            mysqli_stmt_bind_param($stmt, "s", $details);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            notify_mark_group_read($conn, "audit-archive:$month");
            notify_role($conn, 'admin', 'security', "Audit log for $label archived",
                "$removed entries were emailed to the administrators as a PDF and removed from the Audit Log page.",
                'admin/audit_logs.php', "audit-archived:$month");
            $done[] = $label;
        }
    } finally {
        mysqli_query($conn, "SELECT RELEASE_LOCK('spts_audit_archive')");
    }
    return $done;
}
?>

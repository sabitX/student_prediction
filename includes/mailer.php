<?php
// ── Outgoing email over SMTP ────────────────────────────────────────────
// A small SMTP client so the system can email people without Composer or
// a server mail setup (XAMPP's mail() doesn't work out of the box).
// Settings come from config/env.php (see env.example.php): MAIL_HOST,
// MAIL_PORT, MAIL_ENCRYPTION ('tls' = STARTTLS on 587, 'ssl' = 465),
// MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM, MAIL_FROM_NAME.
//
// send_mail() returns true when the server accepted the message. It never
// throws: callers fall back to showing the information to the admin.
// $body is either plain text or a message array for the branded layout
// (includes/mail_template.php), which is sent as HTML plus plain text.

require_once __DIR__ . '/mail_template.php';

// Full link to a page of the app for emails, e.g. app_url('/auth/login.php'):
// APP_URL from env.php if set, otherwise worked out from this request.
function app_url($path) {
    if (setting('APP_URL') !== null) {
        return rtrim(setting('APP_URL'), '/') . $path;
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http';
    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . app_base_path() . $path;
}

// Emails a temporary password an administrator has just issued, with the
// sign-in link. Returns true when the mail server accepted it; the caller
// then shows the password to the admin only if this failed.
function send_temporary_password_mail($email, $name, $role, $temp_password) {
    $login = app_url('/auth/login.php' . ($role === 'student' ? '' : '?portal=staff'));
    return send_mail($email, $name, 'Your SPTS password has been reset', [
        'preheader'  => 'Your temporary password and sign-in link are inside.',
        'heading'    => 'Your password has been reset',
        'greeting'   => "Hello $name,",
        'paragraphs' => ['An administrator has reset your password on the Student Performance Tracking System (Nilai University). Sign in with these details:'],
        'details'    => [['Email', $email], ['Temporary password', $temp_password, true]],
        'buttons'    => [['label' => 'Sign in to SPTS', 'url' => $login, 'text' => 'Sign in here']],
        'after'      => ["Your old password no longer works. You'll be asked to choose your own password as soon as you sign in."],
        'note'       => "If you didn't ask for this, contact the admin office straight away.",
    ]);
}

function mail_is_configured() {
    return setting('MAIL_HOST') !== null && setting('MAIL_FROM') !== null;
}

// Why the last send_mail() in this request failed ('' if it worked), in
// words an administrator can act on. Only the first problem is kept.
function mail_record_error($message) {
    if (($GLOBALS['spts_mail_error'] ?? '') === '') $GLOBALS['spts_mail_error'] = $message;
}
function mail_last_error() {
    return $GLOBALS['spts_mail_error'] ?? '';
}

// The outgoing-mail settings for the admin dashboard, without the password.
function mail_settings_summary() {
    if (!mail_is_configured()) return null;
    $enc = strtolower(setting('MAIL_ENCRYPTION', 'tls'));
    return [
        'server' => setting('MAIL_HOST') . ':' . (int)setting('MAIL_PORT', 587),
        'security' => $enc === 'ssl' ? 'SSL' : ($enc === 'tls' ? 'STARTTLS' : 'None'),
        'from'   => setting('MAIL_FROM_NAME', 'SPTS Nilai University') . ' <' . setting('MAIL_FROM') . '>',
    ];
}

// A short branded message to check that email works end to end.
function send_test_mail($email, $name) {
    return send_mail($email, $name, 'SPTS test email', [
        'preheader'  => 'Email from SPTS is working.',
        'heading'    => 'Email is working',
        'greeting'   => "Hello $name,",
        'paragraphs' => ['This is a test message from the Student Performance Tracking System (Nilai University), sent from the admin dashboard on ' . date('j M Y, g:i A') . '.',
                         'If you can read this, password resets, marks emails, early warnings and the monthly audit archive can reach people too.'],
        'buttons'    => [['label' => 'Open SPTS', 'url' => app_url('/auth/login.php?portal=staff'), 'text' => 'Open SPTS']],
        'note'       => 'No action is needed.',
    ]);
}

// $attachments: [['name' => 'file.pdf', 'type' => 'application/pdf', 'data' => <bytes>], ...]
function send_mail($to, $to_name, $subject, $body, array $attachments = []) {
    $GLOBALS['spts_mail_error'] = '';
    if (!mail_is_configured()) {
        mail_record_error("Email isn't set up on this server (MAIL_HOST and MAIL_FROM in config/env.php).");
        return false;
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        mail_record_error("\"$to\" isn't a valid email address.");
        return false;
    }

    $host       = setting('MAIL_HOST');
    $port       = (int)setting('MAIL_PORT', 587);
    $encryption = strtolower(setting('MAIL_ENCRYPTION', 'tls'));
    $user       = setting('MAIL_USERNAME', '');
    $pass       = setting('MAIL_PASSWORD', '');
    $from       = setting('MAIL_FROM');
    $from_name  = setting('MAIL_FROM_NAME', 'SPTS Nilai University');

    $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $socket = @stream_socket_client($remote, $errno, $errstr, 15);
    if (!$socket) {
        error_log("SPTS mail: cannot connect to $remote ($errstr)");
        mail_record_error("Could not connect to $host:$port" . ($errstr !== '' ? " ($errstr)" : '') . '.');
        return false;
    }
    stream_set_timeout($socket, 15);

    // Reads one (possibly multi-line) reply; true if its code is expected.
    $expect = function ($codes) use ($socket) {
        $reply = '';
        while (($line = fgets($socket, 515)) !== false) {
            $reply .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        $ok = in_array((int)substr($reply, 0, 3), (array)$codes, true);
        if (!$ok) {
            error_log('SPTS mail: unexpected reply: ' . trim($reply));
            mail_record_error($reply === '' ? 'The mail server stopped answering.' : 'The mail server replied: ' . mb_substr(trim(preg_replace('/\s+/', ' ', $reply)), 0, 200));
        }
        return $ok;
    };
    $send = function ($cmd, $codes) use ($socket, $expect) {
        fwrite($socket, $cmd . "\r\n");
        return $expect($codes);
    };

    $hostname = gethostname() ?: 'localhost';
    $ok = $expect(220) && $send("EHLO $hostname", 250);

    if ($ok && $encryption === 'tls') {
        $ok = $send('STARTTLS', 220)
           && stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)
           && $send("EHLO $hostname", 250);
    }
    if ($ok && $user !== '') {
        $ok = $send('AUTH LOGIN', 334)
           && $send(base64_encode($user), 334)
           && $send(base64_encode($pass), 235);
    }

    $ok = $ok
       && $send("MAIL FROM:<$from>", 250)
       && $send("RCPT TO:<$to>", [250, 251])
       && $send('DATA', 354);

    if ($ok) {
        $encode_name = fn($name) => '=?UTF-8?B?' . base64_encode($name) . '?=';
        $headers = [
            'Date: ' . date('r'),
            'From: ' . $encode_name($from_name) . " <$from>",
            'To: ' . ($to_name !== '' ? $encode_name($to_name) . ' ' : '') . "<$to>",
            'Subject: ' . $encode_name($subject),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . substr(strrchr($from, '@'), 1) . '>',
            'MIME-Version: 1.0',
        ];
        $b64 = fn($data) => rtrim(chunk_split(base64_encode($data), 76, "\r\n"));
        $text_part = fn($text) => "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($text);
        // One MIME part (its headers, blank line, body); multiparts get a fresh boundary.
        $multipart = function ($type, array $parts) {
            $boundary = 'spts-' . bin2hex(random_bytes(12));
            return "Content-Type: multipart/$type; boundary=\"$boundary\"\r\n\r\n"
                 . implode('', array_map(fn($p) => "--$boundary\r\n$p\r\n", $parts)) . "--$boundary--";
        };

        if (is_array($body)) {
            // Branded: plain text and HTML as alternatives; the HTML travels
            // with the logo it shows (multipart/related, Content-ID). The logo
            // has no file name, so mail apps don't list it as an attachment.
            $content = $multipart('alternative', [
                $text_part(mail_render_text($body)),
                $multipart('related', [
                    "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64(mail_render_html($body)),
                    "Content-Type: image/png\r\nContent-Transfer-Encoding: base64\r\nContent-ID: <" . MAIL_LOGO_CID . ">\r\nContent-Disposition: inline\r\n\r\n"
                        . $b64((string)@file_get_contents(mail_logo_file())),
                ]),
            ]);
        } else {
            $content = $text_part((string)$body);
        }
        if ($attachments) {
            // multipart/mixed: the message, then each file.
            $parts = [$content];
            foreach ($attachments as $file) {
                $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)$file['name']);
                $parts[] = "Content-Type: " . ($file['type'] ?? 'application/octet-stream') . "; name=\"$name\"\r\n"
                         . "Content-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$name\"\r\n\r\n" . $b64($file['data']);
            }
            $content = $multipart('mixed', $parts);
        }
        $message = implode("\r\n", $headers) . "\r\n" . $content;
        $ok = $send($message . "\r\n.", 250);
    }

    @fwrite($socket, "QUIT\r\n");
    fclose($socket);
    return $ok;
}
?>

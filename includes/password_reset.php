<?php
// Self-service password reset (auth/forgot_password.php -> emailed link ->
// auth/reset_password.php). Only a SHA-256 hash of the token is stored;
// a link works once and expires after PASSWORD_RESET_MINUTES.
require_once __DIR__ . '/mailer.php';

define('PASSWORD_RESET_MINUTES', 30);

// Creates a reset link for this user, removing their older unused links.
// Returns the raw token (only ever sent by email).
function password_reset_create($conn, $user_id) {
    $token = bin2hex(random_bytes(32));
    $hash  = hash('sha256', $token);
    $uid   = (int) $user_id;
    mysqli_query($conn, "DELETE FROM password_resets WHERE user_id = $uid OR expires_at < NOW() - INTERVAL 1 DAY");
    $stmt = mysqli_prepare($conn, "INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, NOW() + INTERVAL " . PASSWORD_RESET_MINUTES . " MINUTE)");
    mysqli_stmt_bind_param($stmt, "is", $uid, $hash);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return $token;
}

// The user row a valid, unused, unexpired token belongs to, or null.
function password_reset_lookup($conn, $token) {
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $hash = hash('sha256', $token);
    $stmt = mysqli_prepare($conn, "SELECT r.id AS reset_id, u.id, u.full_name, u.email, u.role, u.is_suspended
                                   FROM password_resets r JOIN users u ON u.id = r.user_id
                                   WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > NOW()");
    mysqli_stmt_bind_param($stmt, "s", $hash);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

// Sets the new password, spends the token and clears any forced change.
function password_reset_complete($conn, array $reset, $new_password) {
    $hash = password_hash($new_password, PASSWORD_DEFAULT);
    $uid  = (int) $reset['id'];
    $stmt = mysqli_prepare($conn, "UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "si", $hash, $uid);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    mysqli_query($conn, "UPDATE password_resets SET used_at = NOW() WHERE user_id = $uid AND used_at IS NULL");
}

function send_password_reset_mail($email, $name, $token) {
    $link = app_url('/auth/reset_password.php?token=' . $token);
    return send_mail($email, $name, 'Reset your SPTS password', [
        'preheader'  => 'Use this link within ' . PASSWORD_RESET_MINUTES . ' minutes to choose a new password.',
        'heading'    => 'Reset your password',
        'greeting'   => "Hello $name,",
        'paragraphs' => ['Someone (hopefully you) asked to reset the password for your Student Performance Tracking System account at Nilai University.'],
        'buttons'    => [['label' => 'Choose a new password', 'url' => $link, 'text' => 'Reset link']],
        'after'      => ['The link works once and expires in ' . PASSWORD_RESET_MINUTES . ' minutes.'],
        'note'       => "If you didn't ask for this, ignore this email: your password stays the same.",
    ]);
}

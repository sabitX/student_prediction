<?php
// ── Subject announcements ───────────────────────────────────────────────
// A lecturer posts a short notice to one class (a subject in one semester)
// from lecturer/announcements.php: "Midterm moved to Friday". Everyone
// enrolled in that class sees it on their dashboard and on the subject
// page (student/subject.php), and gets it in the notification bell.
// Table: subject_announcements (migration 021).
//
// Only the lecturer who teaches the class in a current semester can post,
// edit or delete its announcements (lecturer_class() in semester.php).

require_once __DIR__ . '/notifications.php';

const ANNOUNCEMENT_TITLE_MAX = 120;
const ANNOUNCEMENT_BODY_MAX  = 1000;
// "New" badge on the student side for this many days.
const ANNOUNCEMENT_NEW_DAYS  = 3;

// Validates a posted title and message. Returns [title, body, error].
function announcement_input($title, $body) {
    $title = trim(preg_replace('/\s+/u', ' ', (string)$title));
    $body  = trim(str_replace("\r\n", "\n", (string)$body));
    if ($title === '' || $body === '') {
        return [$title, $body, "Write a title and a message."];
    }
    if (mb_strlen($title) > ANNOUNCEMENT_TITLE_MAX) {
        return [$title, $body, "The title can be at most " . ANNOUNCEMENT_TITLE_MAX . " characters."];
    }
    if (mb_strlen($body) > ANNOUNCEMENT_BODY_MAX) {
        return [$title, $body, "The message can be at most " . ANNOUNCEMENT_BODY_MAX . " characters."];
    }
    return [$title, $body, ''];
}

// Posts an announcement to a class this lecturer teaches ($class from
// lecturer_class()) and tells every student in it. Returns the new id.
// $opts: audience 'all' | 'at_risk' | 'selected', recipients (student ids
// for the last two, already limited to the class), pinned, expires_on (Y-m-d or null).
function announcement_post($conn, array $class, $lecturer_id, $lecturer_name, $title, $body, array $opts = []) {
    $audience = $opts['audience'] ?? 'all';
    $pinned   = !empty($opts['pinned']) ? 1 : 0;
    $expires  = $opts['expires_on'] ?? null;
    $stmt = mysqli_prepare($conn, "INSERT INTO subject_announcements (subject_id, semester_id, author_id, author_name, title, body, audience, is_pinned, expires_on)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, "iiissssis", $class['subject_id'], $class['semester_id'], $lecturer_id, $lecturer_name, $title, $body, $audience, $pinned, $expires);
    mysqli_stmt_execute($stmt);
    $id = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);

    $only = $audience === 'all' ? null : array_map('intval', $opts['recipients'] ?? []);
    if ($only) {
        $stmt = mysqli_prepare($conn, "INSERT IGNORE INTO subject_announcement_recipients (announcement_id, student_id) VALUES (?, ?)");
        foreach ($only as $sid) {
            mysqli_stmt_bind_param($stmt, "ii", $id, $sid);
            mysqli_stmt_execute($stmt);
        }
        mysqli_stmt_close($stmt);
    }
    $stmt = mysqli_prepare($conn, "SELECT s.id, s.user_id FROM student_enrollments e JOIN students s ON s.id = e.student_id
                                   WHERE e.subject_id = ? AND e.semester_id = ?");
    mysqli_stmt_bind_param($stmt, "ii", $class['subject_id'], $class['semester_id']);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    if ($only !== null) {
        $rows = array_filter($rows, fn($r) => in_array((int)$r['id'], $only, true));
    }
    $students = array_column($rows, 'user_id');
    notify_users($conn, $students, 'announcement', "{$class['subject_code']}: $title",
        mb_substr($body, 0, 300) . (mb_strlen($body) > 300 ? '…' : '') . " — $lecturer_name",
        "student/subject.php?id={$class['subject_id']}#announcements", "ann:$id");
    return $id;
}

// One announcement of a class this lecturer teaches now, or null.
function announcement_for_lecturer($conn, $announcement_id, $lecturer_id) {
    $stmt = mysqli_prepare($conn, "SELECT * FROM subject_announcements WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $announcement_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$row || !lecturer_class($conn, $lecturer_id, $row['subject_id'], $row['semester_id'])) {
        return null;
    }
    return $row;
}

function announcement_toggle_pin($conn, $announcement_id) {
    $stmt = mysqli_prepare($conn, "UPDATE subject_announcements SET is_pinned = 1 - is_pinned WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $announcement_id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

function announcement_update($conn, $announcement_id, $title, $body) {
    $stmt = mysqli_prepare($conn, "UPDATE subject_announcements SET title = ?, body = ?, updated_at = NOW() WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "ssi", $title, $body, $announcement_id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

// Deletes it, and the bell notifications about it nobody has read yet.
function announcement_delete($conn, $announcement_id) {
    $stmt = mysqli_prepare($conn, "DELETE FROM subject_announcements WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $announcement_id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    notify_delete_group($conn, "ann:$announcement_id");
}

// Announcements of the given classes, newest first. $classes: list of
// ['subject_id', 'semester_id'] pairs (ints). $limit 0 = all.
// $student_db_id > 0: only what that student may see (whole-class or sent
// to them) and not past its end date.
function announcements_for_classes($conn, array $classes, $limit = 0, $student_db_id = 0) {
    if (!$classes) {
        return [];
    }
    $where = implode(' OR ', array_map(fn($c) => '(a.subject_id = ' . (int)$c['subject_id'] . ' AND a.semester_id = ' . (int)$c['semester_id'] . ')', $classes));
    $sql = "SELECT a.*, sub.subject_code, sub.subject_name, TIMESTAMPDIFF(SECOND, a.created_at, NOW()) AS age
            FROM subject_announcements a JOIN subjects sub ON sub.id = a.subject_id
            WHERE ($where)" . ($student_db_id > 0 ? " AND (a.expires_on IS NULL OR a.expires_on >= CURDATE())
              AND (a.audience = 'all' OR EXISTS (SELECT 1 FROM subject_announcement_recipients r WHERE r.announcement_id = a.id AND r.student_id = " . (int)$student_db_id . "))" : '') . "
            ORDER BY a.is_pinned DESC, a.created_at DESC, a.id DESC" . ($limit > 0 ? ' LIMIT ' . (int)$limit : '');
    try {
        return mysqli_fetch_all(mysqli_query($conn, $sql), MYSQLI_ASSOC);
    } catch (mysqli_sql_exception $e) {
        error_log('SPTS announcements: ' . $e->getMessage());   // migration 021 not run yet
        return [];
    }
}

// A student's announcements in one semester (all their subjects there).
function student_announcements($conn, $student_db_id, $semester_id, $limit = 0) {
    $stmt = mysqli_prepare($conn, "SELECT subject_id, semester_id FROM student_enrollments WHERE student_id = ? AND semester_id = ?");
    mysqli_stmt_bind_param($stmt, "ii", $student_db_id, $semester_id);
    mysqli_stmt_execute($stmt);
    $classes = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return announcements_for_classes($conn, $classes, $limit, $student_db_id);
}

// The list for students. $subject_link: show the subject code as a link
// to its subject page (the dashboard), or not (the subject page itself).
function render_announcements(array $items, $subject_link = true) {
    ?>
    <ul class="announcement-list">
    <?php foreach ($items as $a): $new = (int)$a['age'] < ANNOUNCEMENT_NEW_DAYS * 86400; ?>
        <li class="announcement">
            <div class="announcement-head">
                <?php if ($subject_link): ?>
                    <a class="announcement-subject-pill" href="subject.php?id=<?php echo (int)$a['subject_id']; ?>#announcements" title="<?php echo h($a['subject_name']); ?>"><?php echo h($a['subject_code']); ?></a>
                <?php endif; ?>
                <?php if (!empty($a['is_pinned'])): ?><i class="bi bi-pin-angle-fill text-danger" title="Pinned" aria-label="Pinned"></i><?php endif; ?>
                <strong class="announcement-title"><?php echo h($a['title']); ?></strong>
                <?php if ($new): ?><span class="announcement-badge-new">New</span><?php endif; ?>
            </div>
            <p class="announcement-body"><?php echo nl2br(h($a['body'])); ?></p>
            <div class="announcement-meta text-muted">
                <?php echo h($a['author_name']); ?> · <?php echo date('j M Y, g:i A', strtotime($a['created_at'])); ?>
                <?php if ($a['updated_at']): ?> · edited<?php endif; ?>
            </div>
        </li>
    <?php endforeach; ?>
    </ul>
    <?php
}
?>

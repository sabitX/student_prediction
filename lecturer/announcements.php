<?php
// ── Subject announcements: a lecturer's notices to a class ──────────────
// Post a short notice ("Midterm moved to Friday") to one of the classes
// you teach this semester; every student in it sees it on their dashboard
// and subject page, and gets it in the notification bell. Rules and
// storage: includes/announcements.php.
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';
require '../includes/announcements.php';
require '../includes/audit.php';
require_once '../includes/flash.php';
require '../includes/early_warning.php';

// Each current class's students, and who in it is at risk (an At Risk or
// Fail result, or an early warning), for sending to some students only.
function class_roster_risk($conn, array $c, $lecturer_id) {
    $stmt = mysqli_prepare($conn, "SELECT s.id, s.student_id, u.full_name, pr.result_status FROM student_enrollments e
        JOIN students s ON s.id = e.student_id JOIN users u ON u.id = s.user_id
        LEFT JOIN predictions pr ON pr.student_id = e.student_id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
        WHERE e.subject_id = ? AND e.semester_id = ? ORDER BY u.full_name");
    mysqli_stmt_bind_param($stmt, "ii", $c['subject_id'], $c['semester_id']);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    $flagged = [];
    foreach (early_warnings($conn, $c['semester_id'], 'lecturer', $lecturer_id) as $ew) {
        if ((int)$ew['subject_id'] === $c['subject_id'] && $ew['analysis']['level'] !== 'ok' && !$ew['analysis']['final_marked']) $flagged[(int)$ew['student_id']] = true;
    }
    foreach ($rows as &$r) {
        $r['at_risk'] = in_array($r['result_status'], ['At Risk', 'Fail'], true) || isset($flagged[(int)$r['id']]);
    }
    return $rows;
}

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];
$classes   = lecturer_classes($conn, $user_id);
$labels    = [];   // "subject-semester" => "EC2301 · Bachelor"
foreach ($classes as $c) {
    $labels[class_key($c)] = class_label($c);
}

$flash   = flash_take();
$success = $flash['success'] ?? '';
$error   = '';
$form    = ['class' => is_string($_GET['class'] ?? null) ? $_GET['class'] : '', 'title' => '', 'body' => '', 'audience' => 'all', 'expires_on' => '', 'pinned' => false, 'picked' => []];
$rosters = [];
foreach ($classes as $c) {
    $rosters[class_key($c)] = class_roster_risk($conn, $c, $user_id);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $error = "Your session expired. Please try again.";
    } elseif (isset($_POST['post_announcement'])) {
        $form = ['class' => post_string('class'), 'title' => post_string('title'), 'body' => post_string('body'),
                 'audience' => in_array(post_string('audience'), ['all', 'at_risk', 'selected'], true) ? post_string('audience') : 'all',
                 'expires_on' => post_string('expires_on'), 'pinned' => !empty($_POST['pinned']),
                 'picked' => array_map('intval', is_array($_POST['students'] ?? null) ? $_POST['students'] : [])];
        $class = preg_match('/^(\d+)-(\d+)$/', $form['class'], $m) ? lecturer_class($conn, $user_id, (int)$m[1], (int)$m[2]) : null;
        [$title, $body, $error] = announcement_input($form['title'], $form['body']);
        if (!$class) {
            $error = "Choose one of the classes you teach this semester.";
        } elseif ($error === '') {
            $roster = $rosters[class_key($class)] ?? [];
            $recipients = match ($form['audience']) {
                'at_risk'  => array_map(fn($r) => (int)$r['id'], array_filter($roster, fn($r) => $r['at_risk'])),
                'selected' => array_values(array_intersect($form['picked'], array_map(fn($r) => (int)$r['id'], $roster))),
                default    => null,
            };
            $expires = $form['expires_on'] === '' ? null : (DateTime::createFromFormat('!Y-m-d', $form['expires_on']) ?: false);
            if ($expires === false || ($expires && $expires->format('Y-m-d') < date('Y-m-d'))) {
                $error = "Choose a 'show until' date from today on, or leave it empty.";
            } elseif ($recipients !== null && !$recipients) {
                $error = $form['audience'] === 'at_risk' ? "Nobody in this class is at risk right now." : "Tick at least one student.";
            } else {
                announcement_post($conn, $class, $user_id, $full_name, $title, $body,
                    ['audience' => $form['audience'], 'recipients' => $recipients ?? [], 'pinned' => $form['pinned'], 'expires_on' => $expires ? $expires->format('Y-m-d') : null]);
                $n = $recipients === null ? $class['students'] : count($recipients);
                audit_log($conn, 'Announcement posted', class_label($class) . " | $title" . ($recipients === null ? '' : " | to $n student(s)"));
                $success = "Announcement posted to " . class_label($class) . ". " . $n . " student" . ($n == 1 ? '' : 's') . " will see it.";
            }
        }
    } elseif (isset($_POST['pin_announcement'])) {
        $row = announcement_for_lecturer($conn, (int)($_POST['announcement_id'] ?? 0), $user_id);
        if ($row) {
            announcement_toggle_pin($conn, (int)$row['id']);
            $success = $row['is_pinned'] ? "Announcement unpinned." : "Announcement pinned to the top.";
        } else {
            $error = "That announcement isn't in one of your current classes.";
        }
    } elseif (isset($_POST['edit_announcement']) || isset($_POST['delete_announcement'])) {
        $row = announcement_for_lecturer($conn, (int)($_POST['announcement_id'] ?? 0), $user_id);
        if (!$row) {
            $error = "That announcement isn't in one of your current classes.";
        } elseif (isset($_POST['delete_announcement'])) {
            announcement_delete($conn, (int)$row['id']);
            audit_log($conn, 'Announcement deleted', $labels[$row['subject_id'] . '-' . $row['semester_id']] . " | {$row['title']}");
            $success = "Announcement deleted.";
        } else {
            [$title, $body, $error] = announcement_input(post_string('title'), post_string('body'));
            if ($error === '') {
                announcement_update($conn, (int)$row['id'], $title, $body);
                audit_log($conn, 'Announcement edited', $labels[$row['subject_id'] . '-' . $row['semester_id']] . " | $title");
                $success = "Announcement updated.";
            }
        }
    }
}
redirect_after_success($success, $error, [], 'announcements.php');

$posted = announcements_for_classes($conn, $classes);

$page_title    = 'Announcements';
$page_h1_shown = true;
$page_styles   = <<<'CSS'
        .ann-row { border-top: 1px solid #E8EDF2; padding: 16px 0; }
        .ann-row:first-child { border-top: 0; padding-top: 0; }
        .ann-class-pill { display: inline-block; font-size: 0.75rem; font-weight: 700; color: #0D7377; background: #E7F3F3; border-radius: 999px; padding: 2px 10px; }
        .ann-row h3 { font-size: 1rem; font-weight: 700; color: #1A3A5C; margin: 6px 0 4px; }
        .ann-row p { font-size: 0.88rem; color: #334155; margin: 0 0 6px; white-space: pre-line; overflow-wrap: anywhere; }
        .ann-meta { font-size: 0.78rem; color: #55606B; }
        [data-bs-theme="dark"] .ann-row { border-color: #334155; }
        [data-bs-theme="dark"] .ann-class-pill { background: rgba(60,200,205,0.12); color: #5FD4D8 !important; }
        [data-bs-theme="dark"] .ann-row h3 { color: #E2E8F0 !important; }
        [data-bs-theme="dark"] .ann-row p { color: #CBD5E1 !important; }
        [data-bs-theme="dark"] .ann-meta { color: #A8B3C2 !important; }
CSS;
require '../includes/page_start.php';
?>
    <div class="page-header">
        <div>
            <h1>Announcements</h1>
            <p>Post a short notice to a class. Every student in it sees it on their dashboard and in the notification bell.</p>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-xl-5">
            <div class="dashboard-card">
                <div class="card-header-title"><i class="bi bi-megaphone text-primary"></i>Post an announcement</div>
                <?php if (!$classes): ?>
                    <div class="empty-state"><i class="bi bi-journal"></i><p class="mb-0">You aren't teaching any classes this semester, so there is no one to post to.</p></div>
                <?php else: ?>
                <form method="POST">
                    <?php echo csrf_field(); ?>
                    <div class="mb-3">
                        <label class="form-label" for="class">Class</label>
                        <select class="form-select" id="class" name="class" required>
                            <option value="">-- Choose a class --</option>
                            <?php foreach ($classes as $c): ?>
                                <option value="<?php echo h(class_key($c)); ?>" <?php echo $form['class'] === class_key($c) ? 'selected' : ''; ?>>
                                    <?php echo h(class_label($c, true)); ?> (<?php echo (int)$c['students']; ?> student<?php echo $c['students'] == 1 ? '' : 's'; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="title">Title</label>
                        <input type="text" class="form-control" id="title" name="title" required maxlength="<?php echo ANNOUNCEMENT_TITLE_MAX; ?>"
                               value="<?php echo h($form['title']); ?>" placeholder="e.g. Midterm moved to Friday">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="body">Message</label>
                        <textarea class="form-control" id="body" name="body" rows="5" required maxlength="<?php echo ANNOUNCEMENT_BODY_MAX; ?>"
                                  placeholder="e.g. The midterm is now on Friday 16 October, 9:00 AM in Lab 3. Bring your student card."><?php echo h($form['body']); ?></textarea>
                        <small class="text-muted">Up to <?php echo ANNOUNCEMENT_BODY_MAX; ?> characters. Plain text; line breaks are kept.</small>
                    </div>
                    <fieldset class="mb-3">
                        <legend class="form-label">Send to</legend>
                        <?php foreach (['all' => 'The whole class', 'at_risk' => 'Only students at risk (At Risk, Fail or an early warning)', 'selected' => 'Students I choose'] as $v => $lbl): ?>
                        <div class="form-check"><input class="form-check-input" type="radio" name="audience" id="aud_<?php echo $v; ?>" value="<?php echo $v; ?>" <?php echo $form['audience'] === $v ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="aud_<?php echo $v; ?>"><?php echo $lbl; ?></label></div>
                        <?php endforeach; ?>
                    </fieldset>
                    <div id="pickStudents" class="mb-3 border rounded p-2" style="max-height:220px; overflow:auto; display:none;">
                        <?php foreach ($rosters as $ck => $roster): foreach ($roster as $r): ?>
                        <div class="form-check pick-row" data-class="<?php echo h($ck); ?>">
                            <input class="form-check-input" type="checkbox" name="students[]" id="st_<?php echo h($ck . '_' . $r['id']); ?>" value="<?php echo (int)$r['id']; ?>" <?php echo in_array((int)$r['id'], $form['picked'], true) ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="st_<?php echo h($ck . '_' . $r['id']); ?>"><?php echo h($r['full_name'] . ' (' . $r['student_id'] . ')'); ?><?php echo $r['at_risk'] ? ' <span class="badge bg-warning text-dark">at risk</span>' : ''; ?></label>
                        </div>
                        <?php endforeach; endforeach; ?>
                    </div>
                    <div class="row g-2 mb-3 align-items-end">
                        <div class="col-sm-6"><label class="form-label" for="expires_on">Show until <span class="text-muted fw-normal">(optional)</span></label>
                            <input type="date" class="form-control" id="expires_on" name="expires_on" min="<?php echo date('Y-m-d'); ?>" value="<?php echo h($form['expires_on']); ?>"></div>
                        <div class="col-sm-6"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="pinned" id="pinned" value="1" <?php echo $form['pinned'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="pinned">Pin to the top</label></div></div>
                    </div>
                    <button type="submit" name="post_announcement" class="btn btn-primary-custom px-4"><i class="bi bi-send me-1"></i>Post to class</button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-xl-7">
            <div class="dashboard-card">
                <div class="card-header-title"><i class="bi bi-list-ul text-primary"></i>Posted this semester
                    <?php if ($posted): ?><span class="badge bg-secondary ms-1" style="font-size:0.72rem;"><?php echo count($posted); ?></span><?php endif; ?>
                </div>
                <?php if (!$posted): ?>
                    <div class="empty-state"><i class="bi bi-megaphone"></i><p class="mb-0">Nothing posted to your current classes yet.</p></div>
                <?php endif; ?>
                <?php foreach ($posted as $a): $key = $a['subject_id'] . '-' . $a['semester_id']; ?>
                <article class="ann-row">
                    <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">
                        <span class="ann-class-pill"><?php echo h($labels[$key] ?? $a['subject_code']); ?></span>
                        <div class="d-flex gap-2">
                            <form method="POST">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="announcement_id" value="<?php echo (int)$a['id']; ?>">
                                <button type="submit" name="pin_announcement" class="btn btn-sm btn-outline-secondary"><i class="bi bi-pin-angle me-1"></i><?php echo $a['is_pinned'] ? 'Unpin' : 'Pin'; ?></button>
                            </form>
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#editModal"
                                    data-id="<?php echo (int)$a['id']; ?>" data-title="<?php echo h($a['title']); ?>" data-body="<?php echo h($a['body']); ?>"
                                    aria-label="Edit <?php echo h($a['title']); ?>"><i class="bi bi-pencil me-1"></i>Edit</button>
                            <form method="POST" onsubmit="return confirm('Delete this announcement? Students will no longer see it.');">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="announcement_id" value="<?php echo (int)$a['id']; ?>">
                                <button type="submit" name="delete_announcement" class="btn btn-sm btn-outline-danger" aria-label="Delete <?php echo h($a['title']); ?>"><i class="bi bi-trash me-1"></i>Delete</button>
                            </form>
                        </div>
                    </div>
                    <h3><?php echo $a['is_pinned'] ? '<i class="bi bi-pin-angle-fill text-danger me-1" aria-label="Pinned"></i>' : ''; ?><?php echo h($a['title']); ?></h3>
                    <?php if ($a['audience'] !== 'all' || $a['expires_on']): ?>
                        <div class="small text-muted mb-1">
                            <?php echo $a['audience'] === 'at_risk' ? '<i class="bi bi-people me-1"></i>Sent to students at risk' : ($a['audience'] === 'selected' ? '<i class="bi bi-people me-1"></i>Sent to chosen students' : ''); ?>
                            <?php echo $a['expires_on'] ? ' · Shown until ' . date('j M Y', strtotime($a['expires_on'])) : ''; ?>
                        </div>
                    <?php endif; ?>
                    <p><?php echo h($a['body']); ?></p>
                    <div class="ann-meta"><?php echo h($a['author_name']); ?> · <?php echo date('j M Y, g:i A', strtotime($a['created_at'])); ?><?php echo $a['updated_at'] ? ' · edited ' . date('j M, g:i A', strtotime($a['updated_at'])) : ''; ?></div>
                </article>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
<?php ob_start(); ?>
<div class="modal fade" id="editModal" tabindex="-1" aria-labelledby="editModalTitle">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius:12px; border:none;">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="editModalTitle" style="color:#1A3A5C;"><i class="bi bi-pencil me-2"></i>Edit announcement</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="announcement_id" id="edit_id">
                <div class="modal-body">
                    <label class="form-label" for="edit_title">Title</label>
                    <input type="text" class="form-control mb-3" id="edit_title" name="title" required maxlength="<?php echo ANNOUNCEMENT_TITLE_MAX; ?>">
                    <label class="form-label" for="edit_body">Message</label>
                    <textarea class="form-control" id="edit_body" name="body" rows="6" required maxlength="<?php echo ANNOUNCEMENT_BODY_MAX; ?>"></textarea>
                    <small class="text-muted d-block mt-1">Students see it marked "edited". They aren't notified again.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="edit_announcement" class="btn btn-primary">Save changes</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
(function () {
    const cls = document.getElementById('class'), box = document.getElementById('pickStudents');
    if (!cls || !box) return;
    function sync() {
        const picking = document.getElementById('aud_selected').checked;
        box.style.display = picking ? '' : 'none';
        box.querySelectorAll('.pick-row').forEach(r => {
            const on = r.dataset.class === cls.value;
            r.style.display = on ? '' : 'none';
            if (!on) r.querySelector('input').checked = false;
        });
    }
    cls.addEventListener('change', sync);
    document.querySelectorAll('input[name="audience"]').forEach(i => i.addEventListener('change', sync));
    sync();
})();
document.getElementById('editModal').addEventListener('show.bs.modal', function (e) {
    const d = e.relatedTarget.dataset;
    document.getElementById('edit_id').value    = d.id;
    document.getElementById('edit_title').value = d.title;
    document.getElementById('edit_body').value  = d.body;
});
</script>
<?php $page_scripts = ob_get_clean(); require '../includes/page_end.php'; ?>

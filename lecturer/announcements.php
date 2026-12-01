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
$form    = ['class' => is_string($_GET['class'] ?? null) ? $_GET['class'] : '', 'title' => '', 'body' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $error = "Your session expired. Please try again.";
    } elseif (isset($_POST['post_announcement'])) {
        $form = ['class' => post_string('class'), 'title' => post_string('title'), 'body' => post_string('body')];
        $class = preg_match('/^(\d+)-(\d+)$/', $form['class'], $m) ? lecturer_class($conn, $user_id, (int)$m[1], (int)$m[2]) : null;
        [$title, $body, $error] = announcement_input($form['title'], $form['body']);
        if (!$class) {
            $error = "Choose one of the classes you teach this semester.";
        } elseif ($error === '') {
            announcement_post($conn, $class, $user_id, $full_name, $title, $body);
            audit_log($conn, 'Announcement posted', class_label($class) . " | $title");
            $success = "Announcement posted to " . class_label($class) . ". " . $class['students'] . " student" . ($class['students'] == 1 ? '' : 's') . " will see it.";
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
                    <h3><?php echo h($a['title']); ?></h3>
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
document.getElementById('editModal').addEventListener('show.bs.modal', function (e) {
    const d = e.relatedTarget.dataset;
    document.getElementById('edit_id').value    = d.id;
    document.getElementById('edit_title').value = d.title;
    document.getElementById('edit_body').value  = d.body;
});
</script>
<?php $page_scripts = ob_get_clean(); require '../includes/page_end.php'; ?>

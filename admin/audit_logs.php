<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require '../includes/semester.php';
require '../includes/pagination.php';

// ── System-wide audit log (read-only) ───────────────────────────────────
// Every mark change by every lecturer and every administrator action
// (accounts, subjects, enrolments, semesters, requests), including people
// whose accounts were later deleted (actor_name is kept on the log row).

$filter_actor  = (int)($_GET['actor'] ?? 0);
// Filter choices are the action types actually present in the log.
$action_types  = array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT DISTINCT action FROM audit_logs ORDER BY action"), MYSQLI_ASSOC), 'action');
$filter_action = in_array($_GET['action'] ?? '', $action_types, true) ? $_GET['action'] : '';
$search        = is_string($_GET['q'] ?? null) ? trim(mb_substr($_GET['q'], 0, 100)) : '';
// Optional date range (YYYY-MM-DD from <input type="date">), inclusive.
$valid_day = fn($d) => is_string($d) && ($t = DateTime::createFromFormat('Y-m-d', $d)) && $t->format('Y-m-d') === $d;
$date_from = $valid_day($_GET['from'] ?? null) ? $_GET['from'] : '';
$date_to   = $valid_day($_GET['to'] ?? null) ? $_GET['to'] : '';

$where  = [];
$types  = '';
$params = [];
if ($filter_actor) {
    $where[] = 'a.user_id = ?';
    $types  .= 'i';
    $params[] = $filter_actor;
}
if ($filter_action !== '') {
    $where[] = 'a.action = ?';
    $types  .= 's';
    $params[] = $filter_action;
}
if ($date_from !== '') {
    $where[] = 'a.created_at >= ?';
    $types  .= 's';
    $params[] = $date_from . ' 00:00:00';
}
if ($date_to !== '') {
    $where[] = 'a.created_at < ? + INTERVAL 1 DAY';
    $types  .= 's';
    $params[] = $date_to;
}
if ($search !== '') {
    $where[] = 'a.details LIKE ?';
    $types  .= 's';
    $params[] = like_pattern($search);   // % and _ are searched literally
}
$sql = "SELECT a.action, a.details, a.created_at, COALESCE(u.full_name, a.actor_name, 'Unknown') AS actor, u.role AS actor_role,

               (a.user_id IS NULL AND (a.actor_name IS NULL OR a.actor_name = 'System')) AS actor_system
        FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id"
     . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
     . " ORDER BY a.created_at DESC, a.id DESC LIMIT " . (($_GET['csv'] ?? '') === '1' ? 10000 : 500);
$stmt = mysqli_prepare($conn, $sql);
if ($params) {
    mysqli_stmt_bind_param($stmt, $types, ...$params);
}
mysqli_stmt_execute($stmt);
$logs = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

$actors = mysqli_query($conn, "SELECT DISTINCT u.id, u.full_name, u.role FROM audit_logs a JOIN users u ON u.id = a.user_id ORDER BY u.full_name");

// Early mark entries named the subject by its database id ("Subject ID: 1");
// they are shown with the subject code, as newer entries are written.
$subject_codes = array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT id, subject_code FROM subjects"), MYSQLI_ASSOC), 'subject_code', 'id');
function audit_details_text($details, array $codes) {
    return preg_replace_callback('/\bSubject ID: (\d+)\b/', fn($m) => 'Subject: ' . ($codes[(int)$m[1]] ?? 'deleted subject #' . $m[1]), $details);
}
const AUDIT_ROLE_LABELS = ['admin' => 'Administrator', 'lecturer' => 'Lecturer', 'student' => 'Student'];

// ?csv=1: the same filtered entries as a download.
if (($_GET['csv'] ?? '') === '1') {
    require '../includes/export.php';
    csv_download('audit_log.csv', ['When', 'Person', 'Role', 'Action', 'Details'], array_map(fn($l) => [
        $l['created_at'], $l['actor_system'] ? 'System' : $l['actor'],
        $l['actor_system'] ? '' : ($l['actor_role'] ? (AUDIT_ROLE_LABELS[$l['actor_role']] ?? $l['actor_role']) : 'Account deleted'),
        $l['action'], audit_details_text($l['details'], $subject_codes)], $logs));
}

$page_title = 'Audit Log';
$page_h1_shown = true;  // the page header shows the <h1>
require '../includes/page_start.php';
?>
        <div class="page-header">
            <div>
                <h1><i class="bi bi-clock-history me-2"></i>Audit Log</h1>
                <p>Every mark change (with old → new values) and every administrator action. Showing the latest <?php echo count($logs); ?> matching entries (max 500).<br><span class="small"><i class="bi bi-archive me-1"></i>Kept for the current month. When a month ends, its entries are emailed to the administrators as a PDF and then removed.</span></p>
            </div>
        </div>

        <div class="dashboard-card">
            <form method="GET" class="row g-2 align-items-end mb-4">
                <div class="col-md-3">
                    <label class="form-label" for="actor">Person</label>
                    <select name="actor" id="actor" class="form-select form-select-sm">
                        <option value="0">All</option>
                        <?php while ($a = mysqli_fetch_assoc($actors)): ?>
                            <option value="<?php echo (int)$a['id']; ?>" <?php echo $filter_actor === (int)$a['id'] ? 'selected' : ''; ?>><?php echo h($a['full_name'] . ' (' . (AUDIT_ROLE_LABELS[$a['role']] ?? $a['role']) . ')'); ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="action">Action</label>
                    <select name="action" id="action" class="form-select form-select-sm">
                        <option value="">All</option>
                        <?php foreach ($action_types as $act): ?>
                            <option value="<?php echo h($act); ?>" <?php echo $filter_action === $act ? 'selected' : ''; ?>><?php echo h($act); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label" for="from">From</label>
                    <input type="date" name="from" id="from" class="form-control form-control-sm" value="<?php echo h($date_from); ?>">
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label" for="to">To</label>
                    <input type="date" name="to" id="to" class="form-control form-control-sm" value="<?php echo h($date_to); ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="q">Search details</label>
                    <input type="text" name="q" id="q" class="form-control form-control-sm" value="<?php echo h($search); ?>" placeholder="Student ID or subject code">
                </div>
                <div class="col-md-12 d-flex gap-2 justify-content-end">
                    <button type="submit" class="btn btn-sm btn-primary-custom px-4">Filter</button>
                    <a class="btn btn-sm btn-outline-secondary" href="?<?php echo h(http_build_query(array_filter(['actor' => $filter_actor ?: '', 'action' => $filter_action, 'from' => $date_from, 'to' => $date_to, 'q' => $search, 'csv' => 1], 'strlen'))); ?>"><i class="bi bi-download me-1"></i>Download CSV</a>
                </div>
            </form>

            <?php if ($logs): ?>
            <div class="table-responsive">
                <table class="table mb-0" style="font-size:0.85rem;">
                    <thead class="table-custom-header"><tr><th>When</th><th>Person</th><th>Action</th><th>Details</th></tr></thead>
                    <tbody>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td class="text-nowrap text-muted"><?php echo date('d M Y, h:i A', strtotime($log['created_at'])); ?></td>
                            <td>
                                <?php if ($log['actor_system']): ?>
                                    <span class="text-muted"><i class="bi bi-gear me-1"></i>System</span>
                                <?php else: ?>
                                    <?php echo h($log['actor']); ?>
                                    <span class="d-block text-muted small"><?php echo $log['actor_role'] ? h(AUDIT_ROLE_LABELS[$log['actor_role']] ?? ucfirst($log['actor_role'])) : 'Account deleted'; ?></span>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge bg-secondary"><?php echo h($log['action']); ?></span></td>
                            <td><?php echo h(audit_details_text($log['details'], $subject_codes)); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
                <div class="empty-state"><i class="bi bi-journal-x"></i>No audit entries match.</div>
            <?php endif; ?>
        </div>
<?php require '../includes/page_end.php'; ?>

<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/semester.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'lecturer') {
    header("Location: ../auth/login.php");
    exit();
}

$user_id    = $_SESSION['user_id'];
$full_name  = $_SESSION['full_name'];
$first_name = explode(' ', trim($full_name))[0];
$initials   = strtoupper(substr($first_name, 0, 1) . substr(explode(' ', trim($full_name))[1] ?? '', 0, 1));
$active_semester = h(current_intake_summary($conn) ?? implode(' · ', array_map('semester_label', active_semesters($conn))));

// ── SECURE QUERY: AUDIT LOGS (own entries; optional date range, action,
// text search; ?csv=1 downloads the same list) ───────────────────────────
$valid_date = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
$f_from   = $valid_date($_GET['from'] ?? '');
$f_to     = $valid_date($_GET['to'] ?? '');
$f_action = is_string($_GET['action'] ?? null) ? mb_substr(trim($_GET['action']), 0, 100) : '';
$f_q      = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
$where = "user_id = ?"; $types = "i"; $args = [(int)$user_id];
if ($f_from !== '')   { $where .= " AND created_at >= ?"; $types .= "s"; $args[] = "$f_from 00:00:00"; }
if ($f_to !== '')     { $where .= " AND created_at <= ?"; $types .= "s"; $args[] = "$f_to 23:59:59"; }
if ($f_action !== '') { $where .= " AND action = ?"; $types .= "s"; $args[] = $f_action; }
if ($f_q !== '')      { $where .= " AND details LIKE ?"; $types .= "s"; $args[] = '%' . addcslashes($f_q, '%_\\') . '%'; }
$is_csv = isset($_GET['csv']);
$stmt_logs = mysqli_prepare($conn, "SELECT action, details, created_at FROM audit_logs WHERE $where ORDER BY created_at DESC LIMIT " . ($is_csv ? 5000 : 200));
mysqli_stmt_bind_param($stmt_logs, $types, ...$args);
mysqli_stmt_execute($stmt_logs);
$logs = mysqli_stmt_get_result($stmt_logs);
$log_count = mysqli_num_rows($logs);
mysqli_stmt_close($stmt_logs);
if ($is_csv) {
    require '../includes/export.php';
    csv_download('my_audit_trail_' . date('Y-m-d') . '.csv', ['Date & Time', 'Action', 'Details'],
                 array_map(fn($r) => [$r['created_at'], $r['action'], $r['details']], mysqli_fetch_all($logs, MYSQLI_ASSOC)));
}
$stmt_act = mysqli_prepare($conn, "SELECT DISTINCT action FROM audit_logs WHERE user_id = ? ORDER BY action");
mysqli_stmt_bind_param($stmt_act, "i", $user_id);
mysqli_stmt_execute($stmt_act);
$action_list = array_column(mysqli_fetch_all(mysqli_stmt_get_result($stmt_act), MYSQLI_ASSOC), 'action');
mysqli_stmt_close($stmt_act);
?>
<?php
// Shared head, topbar and sidebar (includes/page_start.php); only this
// page's own CSS is here.
$page_title      = 'Audit Trail';
$page_h1_shown = true;  // the page header shows the <h1>
$page_own_alerts = true;   // this page places its own messages
$page_styles     = <<<'CSS'
        body {
            font-family: 'Inter', system-ui, sans-serif;
            background: #E6E8E2;
            color: #1A1A2E;
            margin: 0;
            padding: 0;
            overflow-x: hidden;
        }

        .container {
            position: relative;
            z-index: 100; /* Ensure form sits above watermark */
        }

        /* Page Header */
        .page-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 24px; }

        .badge-semester { background: #0D7377; color: white; padding: 8px 16px; border-radius: 6px; font-weight: 600; font-size: 0.85rem; display: flex; align-items: center; gap: 8px; }

        /* Dashboard Cards */
        .dashboard-card { background: white; border-radius: 16px; padding: 28px; box-shadow: var(--spts-card-shadow); border: 1px solid var(--spts-card-border); margin-bottom: 24px; }

        .action-badge { padding: 4px 12px; border-radius: 20px; font-size: 0.75rem; font-weight: 600; display: inline-block; background: #E0F2FE; color: #0369A1; }
        /* Shared rules this page does not use (keeps its original look). */
        .page-header { gap: normal; }
        .table > tbody > tr > td { vertical-align: inherit; font-size: inherit; color: var(--bs-table-color-state, var(--bs-table-color-type, var(--bs-table-color))); padding: .5rem .5rem; border-color: inherit; }
CSS;
require '../includes/page_start.php';
?>

        <div class="page-header">
            <div>
                <h1>Audit Trail</h1>
                <p>A record of your recent mark entries and data changes. Entries are kept for the current month, then archived by the administrators.</p>
            </div>
            <div class="badge-semester">
                <i class="bi bi-calendar3"></i> <?php echo $active_semester; ?>
            </div>
        </div>

        <form method="GET" class="dashboard-card row g-2 align-items-end mx-0">
            <div class="col-6 col-md-2"><label class="form-label small" for="f_from">From</label><input type="date" class="form-control form-control-sm" id="f_from" name="from" value="<?php echo h($f_from); ?>"></div>
            <div class="col-6 col-md-2"><label class="form-label small" for="f_to">To</label><input type="date" class="form-control form-control-sm" id="f_to" name="to" value="<?php echo h($f_to); ?>"></div>
            <div class="col-md-3"><label class="form-label small" for="f_action">Action</label>
                <select class="form-select form-select-sm" id="f_action" name="action"><option value="">All actions</option>
                    <?php foreach ($action_list as $act): ?><option <?php echo $act === $f_action ? 'selected' : ''; ?>><?php echo h($act); ?></option><?php endforeach; ?>
                </select></div>
            <div class="col-md-3"><label class="form-label small" for="f_q">Details contain</label><input type="search" class="form-control form-control-sm" id="f_q" name="q" value="<?php echo h($f_q); ?>" placeholder="e.g. a student ID"></div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary-custom flex-fill">Filter</button>
                <button type="submit" name="csv" value="1" class="btn btn-sm btn-outline-secondary" title="Download as CSV"><i class="bi bi-download"></i><span class="visually-hidden">Download CSV</span></button>
            </div>
        </form>

        <div class="dashboard-card">
            <div class="card-header-title">
                <i class="bi bi-clock-history text-primary"></i>Recent Activity
                <?php if ($log_count > 0): ?>
                    <span class="badge bg-secondary ms-2" style="font-size:0.75rem;"><?php echo $log_count; ?> entries</span>
                <?php endif; ?>
            </div>

            <?php if ($log_count > 0): ?>
            <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" style="font-size:0.88rem;">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Action</th>
                        <th>Details</th>
                        <th class="pe-3">Date & Time</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($log = mysqli_fetch_assoc($logs)): ?>
                    <tr>
                        <td class="ps-3"><span class="action-badge"><?php echo h($log['action']); ?></span></td>
                        <td style="max-width:480px; color:#334155;"><?php echo h($log['details']); ?></td>
                        <td class="pe-3 text-muted"><i class="bi bi-clock me-1"></i><?php echo date('d M Y, h:i A', strtotime($log['created_at'])); ?></td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <i class="bi bi-clock-history"></i>
                <p class="mb-0">No activity recorded yet.</p>
            </div>
            <?php endif; ?>
        </div>

<?php require '../includes/page_end.php'; ?>

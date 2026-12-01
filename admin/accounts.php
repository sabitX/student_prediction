<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/csrf.php';
require_once '../includes/semester.php';
require '../includes/audit.php';
require '../includes/notifications.php';
require_once '../includes/flash.php';

// ── Sign-in activity and account access ─────────────────────────────────
// Every account with its last sign-in (users.last_login_at, migration 022),
// filters for accounts that never signed in or have been inactive, and
// Suspend / Restore. A suspended account can't sign in and is signed out
// on its next page load (config/config.php); nothing is deleted.
// Other pages (Students, Staff, student profile) post here with return_to.

$error   = '';
$flash   = flash_take();
$success = $flash['success'] ?? '';
const ACCOUNT_ROLE_LABELS = ['admin' => 'Administrator', 'lecturer' => 'Lecturer', 'student' => 'Student'];

// Only pages of this admin area may be returned to.
function account_return_to($to) {
    return is_string($to) && preg_match('/^(accounts|manage_students|manage_lecturers|view_student)\.php(\?[\w=&%.-]*)?$/', $to) ? $to : 'accounts.php';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $target  = (int)($_POST['user_id'] ?? 0);
    $suspend = post_string('suspend') === '1';
    $back    = account_return_to(post_string('return_to'));
    $stmt = mysqli_prepare($conn, "SELECT id, full_name, email, role, is_suspended FROM users WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $target);
    mysqli_stmt_execute($stmt);
    $acct = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    if (!csrf_verify()) {
        $error = "Your session expired or the request could not be verified. Please try again.";
    } elseif (!$acct) {
        $error = "Account not found.";
    } elseif ($target === (int)$_SESSION['user_id']) {
        $error = "You can't suspend your own account.";
    } elseif ((bool)$acct['is_suspended'] === $suspend) {
        $error = $acct['full_name'] . ($suspend ? ' is already suspended.' : ' is not suspended.');
    } else {
        $flag = $suspend ? 1 : 0;
        $stmt = mysqli_prepare($conn, "UPDATE users SET is_suspended = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "ii", $flag, $target);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        $role = ACCOUNT_ROLE_LABELS[$acct['role']] ?? $acct['role'];
        $declined = 0;
        if ($suspend && $acct['role'] === 'lecturer') {
            // Students shouldn't wait on mentoring requests nobody can answer.
            $declined = decline_open_mentor_sessions($conn, $target);
        }
        audit_log($conn, $suspend ? 'Account suspended' : 'Account restored',
            "$role: {$acct['full_name']} ({$acct['email']})" . ($declined ? " | Open mentoring sessions declined: $declined" : ''));
        if (!$suspend) {
            notify($conn, $target, 'account', 'Your account is active again', 'An administrator restored your access to SPTS.');
        }
        $success = $suspend
            ? "{$acct['full_name']} is suspended and can't sign in until restored." . ($declined ? " $declined open mentoring session(s) were declined." : '')
            : "{$acct['full_name']} can sign in again.";
    }
    if ($error !== '' && $back !== 'accounts.php') {
        set_page_notice('denied', $error);
        header('Location: ' . $back, true, 303);
        exit();
    }
    redirect_after_success($success, $error, [], $back);
}

// ── Filters ────────────────────────────────────────────────────────────
$f_role   = isset(ACCOUNT_ROLE_LABELS[$_GET['role'] ?? '']) ? $_GET['role'] : '';
$f_state  = in_array($_GET['state'] ?? '', ['never', '30', '90', 'suspended'], true) ? $_GET['state'] : '';
$search   = is_string($_GET['q'] ?? null) ? trim(mb_substr($_GET['q'], 0, 100)) : '';
$where = []; $types = ''; $params = [];
if ($f_role !== '')            { $where[] = 'u.role = ?'; $types .= 's'; $params[] = $f_role; }
if ($f_state === 'never')      { $where[] = 'u.last_login_at IS NULL'; }
if ($f_state === '30')         { $where[] = '(u.last_login_at IS NULL OR u.last_login_at < NOW() - INTERVAL 30 DAY)'; }
if ($f_state === '90')         { $where[] = '(u.last_login_at IS NULL OR u.last_login_at < NOW() - INTERVAL 90 DAY)'; }
if ($f_state === 'suspended')  { $where[] = 'u.is_suspended = 1'; }
if ($search !== '') {
    require '../includes/pagination.php';
    $where[] = '(u.full_name LIKE ? OR u.email LIKE ? OR s.student_id LIKE ?)';
    $types .= 'sss';
    array_push($params, like_pattern($search), like_pattern($search), like_pattern($search));
}
$sql = "SELECT u.id, u.full_name, u.email, u.role, u.is_suspended, u.last_login_at, u.created_at, s.id AS student_db_id, s.student_id
        FROM users u LEFT JOIN students s ON s.user_id = u.id"
     . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
     . " ORDER BY u.is_suspended DESC, u.last_login_at IS NULL DESC, u.last_login_at, u.full_name LIMIT 500";
$stmt = mysqli_prepare($conn, $sql);
if ($params) mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$accounts = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

$totals = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total,
        SUM(last_login_at >= NOW() - INTERVAL 30 DAY) AS recent,
        SUM(last_login_at IS NULL) AS never,
        SUM(is_suspended) AS suspended FROM users"));

function account_last_seen($at) {
    if (!$at) return '<span class="text-muted">Never</span>';
    $days = (int)floor((time() - strtotime($at)) / 86400);
    $when = $days === 0 ? 'Today' : ($days === 1 ? 'Yesterday' : "$days days ago");
    return h($when) . '<span class="d-block text-muted small">' . date('j M Y, g:i A', strtotime($at)) . '</span>';
}

$page_title = 'Accounts';
$page_h1_shown = true;
require '../includes/page_start.php';
?>
        <div class="page-header">
            <div>
                <h1><i class="bi bi-person-lock me-2"></i>Accounts</h1>
                <p>When each person last signed in, who has never signed in, and suspending an account without deleting it. A suspended person is signed out at once and can't sign in until restored.</p>
            </div>
        </div>

        <div class="row g-3 mb-4">
            <?php foreach ([['Accounts', $totals['total'], 'bi-people', ''], ['Signed in last 30 days', $totals['recent'], 'bi-box-arrow-in-right', ''],
                            ['Never signed in', $totals['never'], 'bi-hourglass', 'never'], ['Suspended', $totals['suspended'], 'bi-slash-circle', 'suspended']] as [$label, $n, $icon, $state]): ?>
            <div class="col-6 col-lg-3">
                <a class="stat-card stat-card-link" href="?state=<?php echo $state; ?>">
                    <h2><?php echo (int)$n; ?></h2>
                    <p><i class="bi <?php echo $icon; ?> me-1"></i><?php echo h($label); ?></p>
                </a>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="dashboard-card">
            <form method="GET" class="row g-2 align-items-end mb-4">
                <div class="col-md-3">
                    <label class="form-label" for="role">Role</label>
                    <select name="role" id="role" class="form-select form-select-sm">
                        <option value="">All</option>
                        <?php foreach (ACCOUNT_ROLE_LABELS as $k => $v): ?><option value="<?php echo $k; ?>" <?php echo $f_role === $k ? 'selected' : ''; ?>><?php echo $v; ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="state">Show</label>
                    <select name="state" id="state" class="form-select form-select-sm">
                        <?php foreach (['' => 'Everyone', 'never' => 'Never signed in', '30' => 'Not signed in for 30+ days', '90' => 'Not signed in for 90+ days', 'suspended' => 'Suspended'] as $k => $v): ?>
                            <option value="<?php echo $k; ?>" <?php echo $f_state === $k ? 'selected' : ''; ?>><?php echo $v; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="q">Search</label>
                    <input type="text" name="q" id="q" class="form-control form-control-sm" value="<?php echo h($search); ?>" placeholder="Name, email or student ID">
                </div>
                <div class="col-md-2"><button type="submit" class="btn btn-sm btn-primary-custom w-100">Filter</button></div>
            </form>

            <?php if ($accounts): ?>
            <div class="table-responsive">
                <table class="table mb-0" style="font-size:0.88rem;">
                    <thead class="table-custom-header"><tr><th>Person</th><th>Role</th><th>Last sign-in</th><th>Account created</th><th>Status</th><th class="text-end">Action</th></tr></thead>
                    <tbody>
                    <?php foreach ($accounts as $a): ?>
                        <tr>
                            <td>
                                <?php if ($a['student_db_id']): ?><a href="view_student.php?id=<?php echo (int)$a['student_db_id']; ?>"><?php echo h($a['full_name']); ?></a><?php else: echo h($a['full_name']); endif; ?>
                                <span class="d-block text-muted small text-break"><?php echo h($a['email']); ?><?php echo $a['student_id'] ? ' · ' . h($a['student_id']) : ''; ?></span>
                            </td>
                            <td><?php echo h(ACCOUNT_ROLE_LABELS[$a['role']] ?? $a['role']); ?></td>
                            <td><?php echo account_last_seen($a['last_login_at']); ?></td>
                            <td class="text-nowrap"><?php echo date('j M Y', strtotime($a['created_at'])); ?></td>
                            <td><?php echo $a['is_suspended'] ? '<span class="badge bg-danger">Suspended</span>' : '<span class="badge bg-success">Active</span>'; ?></td>
                            <td class="text-end">
                                <?php if ((int)$a['id'] !== (int)$_SESSION['user_id']): ?>
                                <form method="POST" class="d-inline" onsubmit="return confirm(<?php echo h(json_encode($a['is_suspended'] ? 'Restore access for ' . $a['full_name'] . '?' : 'Suspend ' . $a['full_name'] . '? They are signed out and cannot sign in until restored.')); ?>);">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="user_id" value="<?php echo (int)$a['id']; ?>">
                                    <input type="hidden" name="return_to" value="<?php echo h('accounts.php' . ($_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : '')); ?>">
                                    <?php if ($a['is_suspended']): ?>
                                        <button class="btn btn-sm btn-outline-success" name="suspend" value="0"><i class="bi bi-unlock me-1"></i>Restore</button>
                                    <?php else: ?>
                                        <button class="btn btn-sm btn-outline-danger" name="suspend" value="1"><i class="bi bi-slash-circle me-1"></i>Suspend</button>
                                    <?php endif; ?>
                                </form>
                                <?php else: ?><span class="text-muted small">You</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
                <div class="empty-state"><i class="bi bi-person-x"></i>No accounts match.</div>
            <?php endif; ?>
        </div>
<?php require '../includes/page_end.php'; ?>

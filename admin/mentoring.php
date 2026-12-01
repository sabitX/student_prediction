<?php
require '../includes/session_check.php';
require '../config/config.php';
require_once '../includes/semester.php';

// ── Mentoring overview (read-only) ──────────────────────────────────────
// How mentoring is used: sessions by status, each lecturer's load and the
// average rating students gave after completed sessions, and the session
// list with filters. Students book; lecturers approve and complete.

const MENTOR_STATUSES = ['Pending', 'Approved', 'Completed', 'Declined', 'Cancelled'];
$f_status = in_array($_GET['status'] ?? '', MENTOR_STATUSES, true) ? $_GET['status'] : '';
$f_mentor = (int)($_GET['mentor'] ?? 0);

$by_status = array_fill_keys(MENTOR_STATUSES, 0);
foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT status, COUNT(*) AS n FROM mentorship_sessions GROUP BY status"), MYSQLI_ASSOC) as $r) {
    $by_status[$r['status']] = (int)$r['n'];
}

$mentors = mysqli_fetch_all(mysqli_query($conn, "SELECT ms.mentor_id, COALESCE(MAX(u.full_name), MAX(ms.mentor_name)) AS name, MAX(u.id) IS NULL AS gone,
        COUNT(*) AS total, SUM(ms.status = 'Pending') AS pending, SUM(ms.status = 'Approved') AS approved, SUM(ms.status = 'Completed') AS completed,
        ROUND(AVG(ms.rating), 1) AS avg_rating, COUNT(ms.rating) AS ratings
    FROM mentorship_sessions ms LEFT JOIN users u ON u.id = ms.mentor_id
    GROUP BY ms.mentor_id ORDER BY total DESC, name"), MYSQLI_ASSOC);

$where = []; $types = ''; $params = [];
if ($f_status !== '') { $where[] = 'ms.status = ?'; $types .= 's'; $params[] = $f_status; }
if ($f_mentor)        { $where[] = 'ms.mentor_id = ?'; $types .= 'i'; $params[] = $f_mentor; }
$stmt = mysqli_prepare($conn, "SELECT ms.session_date, ms.status, ms.rating, ms.feedback, ms.mentor_name, s.id AS student_db_id, s.student_id, u.full_name AS mentee, sub.subject_code
    FROM mentorship_sessions ms
    JOIN students s ON s.id = ms.mentee_id JOIN users u ON u.id = s.user_id
    JOIN subjects sub ON sub.id = ms.subject_id"
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY ms.session_date DESC LIMIT 300");
if ($params) mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$sessions = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

$page_title = 'Mentoring';
$page_h1_shown = true;
require '../includes/page_start.php';
?>
        <div class="page-header">
            <div>
                <h1><i class="bi bi-people me-2"></i>Mentoring</h1>
                <p>Sessions students have booked with lecturers, each lecturer's load, and the ratings students gave after completed sessions.</p>
            </div>
        </div>

        <div class="row g-3 mb-4">
            <?php foreach ($by_status as $st => $n): ?>
            <div class="col-6 col-md-4 col-xl">
                <a class="stat-card stat-card-link" href="?status=<?php echo urlencode($st); ?>"><h2><?php echo $n; ?></h2><p><?php echo h($st); ?></p></a>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="dashboard-card">
            <div class="card-header-title"><i class="bi bi-person-badge"></i>By lecturer</div>
            <?php if ($mentors): ?>
            <div class="table-responsive table-scroll">
                <table class="table mb-0" style="font-size:0.88rem;">
                    <thead class="table-custom-header"><tr><th>Lecturer</th><th class="text-center">Sessions</th><th class="text-center">Waiting</th><th class="text-center">Upcoming</th><th class="text-center">Completed</th><th class="text-center">Rating</th></tr></thead>
                    <tbody>
                    <?php foreach ($mentors as $m): ?>
                        <tr>
                            <td><?php if ($m['mentor_id'] && !$m['gone']): ?><a href="?mentor=<?php echo (int)$m['mentor_id']; ?>"><?php echo h($m['name']); ?></a><?php else: echo h($m['name'] ?? 'Unknown') . ' <span class="text-muted small">(account deleted)</span>'; endif; ?></td>
                            <td class="text-center"><?php echo (int)$m['total']; ?></td>
                            <td class="text-center"><?php echo (int)$m['pending'] ? '<span class="badge bg-warning text-dark">' . (int)$m['pending'] . '</span>' : 0; ?></td>
                            <td class="text-center"><?php echo (int)$m['approved']; ?></td>
                            <td class="text-center"><?php echo (int)$m['completed']; ?></td>
                            <td class="text-center"><?php echo $m['avg_rating'] !== null ? h($m['avg_rating']) . ' / 5 <span class="text-muted small">(' . (int)$m['ratings'] . ')</span>' : '–'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
                <div class="empty-state"><i class="bi bi-people"></i>No mentoring sessions have been booked yet.</div>
            <?php endif; ?>
        </div>

        <div class="dashboard-card">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div class="card-header-title mb-0"><i class="bi bi-list-ul"></i>Sessions<?php echo $f_status ? ': ' . h($f_status) : ''; ?></div>
                <?php if ($f_status || $f_mentor): ?><a class="btn btn-sm btn-outline-secondary" href="mentoring.php">Show all</a><?php endif; ?>
            </div>
            <?php if ($sessions): ?>
            <div class="table-responsive">
                <table class="table mb-0" style="font-size:0.86rem;">
                    <thead class="table-custom-header"><tr><th>When</th><th>Student</th><th>Subject</th><th>Lecturer</th><th>Status</th><th>Feedback</th></tr></thead>
                    <tbody>
                    <?php foreach ($sessions as $s): ?>
                        <tr>
                            <td class="text-nowrap"><?php echo date('j M Y, g:i A', strtotime($s['session_date'])); ?></td>
                            <td><a href="view_student.php?id=<?php echo (int)$s['student_db_id']; ?>"><?php echo h($s['mentee']); ?></a><span class="d-block text-muted small"><?php echo h($s['student_id']); ?></span></td>
                            <td><?php echo h($s['subject_code']); ?></td>
                            <td><?php echo h($s['mentor_name'] ?? ''); ?></td>
                            <td><span class="badge bg-secondary"><?php echo h($s['status']); ?></span></td>
                            <td><?php echo $s['rating'] ? (int)$s['rating'] . ' / 5' . ($s['feedback'] ? '<span class="d-block text-muted small">' . h($s['feedback']) . '</span>' : '') : '<span class="text-muted">–</span>'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
                <div class="empty-state"><i class="bi bi-calendar-x"></i>No sessions match.</div>
            <?php endif; ?>
        </div>
<?php require '../includes/page_end.php'; ?>

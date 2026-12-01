<?php
// ── One subject, everything in one place ────────────────────────────────
// student/subject.php?id=<subject id>[&sem=<semester id>]: a student's
// marks and weights in one subject, what is still to come and the final
// exam each grade needs, the early-warning outlook, learning outcomes,
// the lecturer, announcements and their mentoring sessions for it.
// Defaults to the semester the student is taking it now, or the latest
// one they took it in. Only the student's own subjects open.
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/semester.php';
require '../includes/grading.php';
require '../includes/progress.php';
require '../includes/early_warning.php';
require '../includes/obe.php';
require '../includes/announcements.php';
require '../includes/mentorship.php';

$user_id = (int)$_SESSION['user_id'];
$stmt = mysqli_prepare($conn, "SELECT s.id FROM students s WHERE s.user_id = ?");
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$student = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);
if (!$student) {
    require '../includes/no_student_profile.php';
    exit();
}
$student_db_id = (int)$student['id'];
$subject_id    = (int)($_GET['id'] ?? 0);
$wanted_sem    = (int)($_GET['sem'] ?? 0);

// Every semester this student took the subject in, newest first.
$stmt = mysqli_prepare($conn, "SELECT e.id AS enrollment_id, sem.id AS semester_id, sem.semester_name, sem.level_group, sem.is_active,
                                      sub.subject_code, sub.subject_name, sub.credit_hours, sub.is_archived
                               FROM student_enrollments e
                               JOIN semesters sem ON sem.id = e.semester_id
                               JOIN subjects sub ON sub.id = e.subject_id
                               WHERE e.student_id = ? AND e.subject_id = ?
                               ORDER BY sem.is_active DESC, sem.start_date DESC");
mysqli_stmt_bind_param($stmt, "ii", $student_db_id, $subject_id);
mysqli_stmt_execute($stmt);
$takes = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);
$take = null;
foreach ($takes as $t) {
    if ($wanted_sem === 0 || (int)$t['semester_id'] === $wanted_sem) {
        $take = $t;
        break;
    }
}
if (!$take) {
    set_page_notice('denied', "That subject isn't one of yours. Your subjects are listed on your dashboard.");
    header("Location: student_dashboard.php");
    exit();
}
$semester_id = (int)$take['semester_id'];
$my_semester = student_active_semester($conn, $student_db_id);
$is_current  = $my_semester && (int)$my_semester['id'] === $semester_id;
$can_book    = $is_current && !(int)$take['is_archived'];

// Marks, this subject's weights that semester, and the result once all four are in.
$stmt = mysqli_prepare($conn, "SELECT p.assignment, p.midterm, p.final_exam, p.attendance, pr.total_score, pr.result_status, " . WEIGHTS_COLS . "
                               FROM student_enrollments e
                               " . WEIGHTS_JOIN . "
                               LEFT JOIN performance p ON p.enrollment_id = e.id
                               LEFT JOIN predictions pr ON pr.student_id = e.student_id AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
                               WHERE e.id = ?");
mysqli_stmt_bind_param($stmt, "i", $take['enrollment_id']);
mysqli_stmt_execute($stmt);
$row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);
$weights  = row_weights($row);
$finished = $row['total_score'] !== null;

const SUBJECT_COMPONENTS = ['assignment' => 'Assignment', 'midterm' => 'Midterm', 'final_exam' => 'Final exam', 'attendance' => 'Attendance'];
$earned = $marked_weight = 0.0;
$waiting = [];
foreach (SUBJECT_COMPONENTS as $c => $label) {
    if ($row[$c] === null) {
        $waiting[$c] = $label;
    } else {
        $earned        += (float)$row[$c] * $weights[$c];
        $marked_weight += $weights[$c];
    }
}
// Final exam needed for each grade: once the other three marks are in.
$targets = $finished ? null : final_exam_targets($row, $weights);

// Who teaches it that semester (a deleted lecturer's name is kept, migration 017).
$stmt = mysqli_prepare($conn, "SELECT u.full_name, u.email, ls.former_lecturer_name FROM lecturer_subjects ls LEFT JOIN users u ON u.id = ls.user_id
                               WHERE ls.subject_id = ? AND ls.semester_id = ?");
mysqli_stmt_bind_param($stmt, "ii", $subject_id, $semester_id);
mysqli_stmt_execute($stmt);
$lecturer = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

// Early-warning outlook before the final exam (includes/early_warning.php).
$outlook = null;
if (!$finished) {
    foreach (early_warnings($conn, $semester_id, 'student', $student_db_id) as $ew) {
        if ((int)$ew['subject_id'] === $subject_id && !$ew['analysis']['final_marked']) {
            $outlook = $ew['analysis'];
        }
    }
}

$outcomes      = obe_subject_outcomes($conn, [$subject_id])[$subject_id] ?? [];
$announcements = announcements_for_classes($conn, [['subject_id' => $subject_id, 'semester_id' => $semester_id]], 0, $student_db_id);

$stmt = mysqli_prepare($conn, "SELECT ms.session_id, ms.session_date, ms.status, ms.rating, ms.mentor_notes,
                                      COALESCE(u.full_name, ms.mentor_name, 'Former mentor') AS mentor_name
                               FROM mentorship_sessions ms LEFT JOIN users u ON u.id = ms.mentor_id
                               WHERE ms.mentee_id = ? AND ms.subject_id = ?
                               ORDER BY ms.session_date DESC");
mysqli_stmt_bind_param($stmt, "ii", $student_db_id, $subject_id);
mysqli_stmt_execute($stmt);
$sessions = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

$fmt = fn($v) => rtrim(rtrim(number_format((float)$v, 2), '0'), '.');

$page_title    = $take['subject_code'] . ' ' . $take['subject_name'];
$page_h1_shown = true;
$page_styles   = <<<'CSS'
        .subject-meta { display: flex; flex-wrap: wrap; gap: 6px 18px; font-size: 0.88rem; color: #55606B; margin-top: 6px; }
        .subject-meta i { color: #0D7377; margin-right: 4px; }
        .subject-meta a { color: #0A5E62; font-weight: 600; }
        .subject-actions { display: flex; gap: 8px; flex-wrap: wrap; flex-shrink: 0; }
        .marks-table td, .marks-table th { padding: 12px 10px !important; }
        .marks-table tfoot td { font-weight: 700; color: #1A3A5C; border-top: 2px solid #E2E8F0; }
        .result-big { font-size: 2.4rem; font-weight: 800; color: #1A3A5C; line-height: 1; }
        .waiting-list { list-style: none; padding: 0; margin: 0 0 12px; }
        .waiting-list li { display: flex; justify-content: space-between; gap: 12px; padding: 8px 0; border-bottom: 1px dashed #E2E8F0; font-size: 0.9rem; }
        .session-row { display: flex; justify-content: space-between; gap: 10px; padding: 10px 0; border-top: 1px solid #EEF2F6; font-size: 0.86rem; }
        .session-row:first-child { border-top: 0; padding-top: 0; }
        .clo-row { padding: 10px 0; border-top: 1px solid #EEF2F6; font-size: 0.86rem; }
        .clo-row:first-child { border-top: 0; padding-top: 0; }
        [data-bs-theme="dark"] .subject-meta { color: #A8B3C2 !important; }
        [data-bs-theme="dark"] .subject-meta i { color: #5FD4D8 !important; }
        [data-bs-theme="dark"] .marks-table tfoot td, [data-bs-theme="dark"] .result-big { color: #E2E8F0 !important; border-color: #334155 !important; }
        [data-bs-theme="dark"] .waiting-list li, [data-bs-theme="dark"] .session-row, [data-bs-theme="dark"] .clo-row { border-color: #334155 !important; }
        @media (max-width: 767.98px) { .page-header { flex-direction: column; } }
        /* Phones: the four columns fit with tighter cells. */
        @media (max-width: 575.98px) {
            .marks-table { font-size: 0.8rem; }
            .marks-table td, .marks-table th { padding: 9px 5px !important; }
            .marks-table .not-marked { white-space: normal; }
            .marks-table .small { font-size: 0.72rem; }
        }
CSS;
require '../includes/page_start.php';
?>
    <div class="page-header">
        <div>
            <h1><?php echo h($take['subject_code']); ?> <span class="fw-normal"><?php echo h($take['subject_name']); ?></span></h1>
            <div class="subject-meta">
                <span><i class="bi bi-calendar3"></i><?php echo h($take['semester_name']); ?><?php echo $is_current ? ' (this semester)' : ''; ?></span>
                <span><i class="bi bi-award"></i><?php echo h($fmt($take['credit_hours'])); ?> credit hours</span>
                <span><i class="bi bi-person-badge"></i><?php echo $lecturer ? h($lecturer['full_name'] ?? $lecturer['former_lecturer_name']) : 'No lecturer assigned yet'; ?></span>
            </div>
            <?php if (count($takes) > 1): ?>
            <div class="subject-meta">
                <span>Also taken in:</span>
                <?php foreach ($takes as $t): if ((int)$t['semester_id'] === $semester_id) continue; ?>
                    <a href="subject.php?id=<?php echo $subject_id; ?>&amp;sem=<?php echo (int)$t['semester_id']; ?>"><?php echo h($t['semester_name']); ?></a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <div class="subject-actions">
            <?php if ($can_book): ?>
                <a href="mentorship.php?search_subject=<?php echo $subject_id; ?>#find-mentor" class="btn btn-primary-custom btn-sm"><i class="bi bi-people me-1"></i>Book help</a>
                <?php if (!$finished): ?>
                <a href="predict.php?subject=<?php echo $subject_id; ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-calculator me-1"></i>Try scores in What-If</a>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-7">
            <!-- Marks and weights -->
            <div class="dashboard-card">
                <div class="card-header-title"><i class="bi bi-clipboard-data text-primary"></i>My marks</div>
                <div class="table-responsive">
                <table class="table marks-table mb-0 table-scroll">
                    <thead class="table-light"><tr><th>Assessment</th><th class="text-center">Weight</th><th class="text-center">Mark</th><th class="text-end">Points</th></tr></thead>
                    <tbody>
                    <?php foreach (SUBJECT_COMPONENTS as $c => $label): ?>
                        <tr>
                            <td><strong><?php echo h($label); ?></strong></td>
                            <td class="text-center"><?php echo weight_pct($weights[$c]); ?></td>
                            <td class="text-center"><?php echo $row[$c] === null ? '<span class="not-marked">Not marked yet</span>' : h($fmt($row[$c])) . '%'; ?></td>
                            <td class="text-end"><?php echo $row[$c] === null ? '—' : number_format((float)$row[$c] * $weights[$c], 1) . ' <span class="text-muted small">of ' . h($fmt($weights[$c] * 100)) . '</span>'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr>
                        <td colspan="3"><?php echo $finished ? 'Total' : 'Points so far'; ?></td>
                        <td class="text-end"><?php echo $finished ? number_format((float)$row['total_score'], 1) . '%' : number_format($earned, 1) . ' <span class="text-muted small fw-normal">of ' . h($fmt($marked_weight * 100)) . ' possible so far</span>'; ?></td>
                    </tr></tfoot>
                </table>
                </div>
                <p class="text-muted mt-3 mb-0" style="font-size:0.8rem;">
                    Points are your mark times the weight. Your total out of 100 is the four added together; the weights are set by your lecturer for this semester.
                </p>
            </div>

            <?php if ($finished): [$letter, $gp] = grade_from_score((float)$row['total_score']); ?>
            <!-- Final result -->
            <div class="dashboard-card">
                <div class="card-header-title"><i class="bi bi-patch-check text-primary"></i>Final result</div>
                <div class="d-flex align-items-center flex-wrap gap-4">
                    <div><div class="result-big"><?php echo number_format((float)$row['total_score'], 1); ?>%</div><div class="text-muted small mt-1">Total</div></div>
                    <div><span class="<?php echo status_badge_class($row['result_status']); ?>" style="font-size:0.9rem;"><?php echo h($row['result_status']); ?></span><div class="text-muted small mt-1">Result</div></div>
                    <div><div class="fw-bold fs-4" style="color:#1A3A5C;"><?php echo h($letter); ?></div><div class="text-muted small">Grade · <?php echo number_format($gp, 2); ?> points</div></div>
                </div>
                <?php if (in_array($row['result_status'], ['At Risk', 'Fail'], true)): ?>
                    <p class="mt-3 mb-0" style="font-size:0.88rem;">This is below the <?php echo PASS_MARK; ?>% pass mark. <?php echo $can_book ? 'Book a session with a lecturer to plan what to do next.' : 'Talk to your lecturer about your options.'; ?></p>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <!-- What's still to come, and the final exam each grade needs -->
            <div class="dashboard-card" id="still-to-come">
                <div class="card-header-title"><i class="bi bi-hourglass-split text-primary"></i>Still to come</div>
                <ul class="waiting-list">
                    <?php foreach ($waiting as $c => $label): ?>
                        <li><span><?php echo h($label); ?></span><span class="text-muted"><?php echo weight_pct($weights[$c]); ?> of the subject</span></li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($targets): ?>
                    <p class="mb-2" style="font-size:0.88rem;"><strong>Final exam needed for each grade</strong>, with your other marks as they are now:</p>
                    <?php render_final_targets($targets); ?>
                <?php elseif (isset($waiting['final_exam'])): ?>
                    <p class="text-muted mb-0" style="font-size:0.85rem;">
                        Once your assignment, midterm and attendance are marked, this shows the final exam mark each grade needs.
                        <?php if ($is_current): ?>Until then, try scores in the <a href="predict.php?subject=<?php echo $subject_id; ?>">What-If Calculator</a>.<?php endif; ?>
                    </p>
                <?php endif; ?>
            </div>

            <?php if ($outlook): ?>
            <!-- Early-warning outlook -->
            <div class="dashboard-card">
                <div class="card-header-title"><i class="bi bi-binoculars text-primary"></i>Outlook before the final exam
                    <span class="<?php echo risk_badge_class($outlook['level']); ?> ms-1"><?php echo risk_label($outlook['level']); ?></span></div>
                <p style="font-size:0.9rem;" class="mb-2">Projected total: <strong><?php echo ew_pct($outlook['projected']); ?></strong>
                    (<span class="<?php echo status_badge_class($outlook['projected_status']); ?>"><?php echo h($outlook['projected_status']); ?></span>).
                    Worked out from your marks so far. Not an official result.</p>
                <?php echo render_risk_reasons($outlook['reasons']); ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="col-lg-5">
            <!-- Announcements from the lecturer -->
            <div class="dashboard-card" id="announcements" style="scroll-margin-top:76px;">
                <div class="card-header-title"><i class="bi bi-megaphone text-primary"></i>Announcements</div>
                <?php if ($announcements): ?>
                    <?php render_announcements($announcements, false); ?>
                <?php else: ?>
                    <p class="text-muted mb-0" style="font-size:0.88rem;">No announcements for this subject<?php echo $is_current ? ' yet' : ''; ?>.</p>
                <?php endif; ?>
            </div>

            <!-- Lecturer -->
            <div class="dashboard-card">
                <div class="card-header-title"><i class="bi bi-person-badge text-primary"></i>Lecturer</div>
                <?php if ($lecturer && $lecturer['full_name']): ?>
                    <p class="fw-semibold mb-1" style="color:#1A3A5C;"><?php echo h($lecturer['full_name']); ?></p>
                    <a href="mailto:<?php echo h($lecturer['email']); ?>" class="small text-break"><i class="bi bi-envelope me-1"></i><?php echo h($lecturer['email']); ?></a>
                <?php elseif ($lecturer): ?>
                    <p class="mb-0"><?php echo h($lecturer['former_lecturer_name']); ?> <span class="text-muted small">(no longer at SPTS)</span></p>
                <?php else: ?>
                    <p class="text-muted mb-0" style="font-size:0.88rem;">No lecturer is assigned to this subject yet.</p>
                <?php endif; ?>
                <?php if ($can_book): ?>
                    <p class="text-muted mt-3 mb-0" style="font-size:0.82rem;">You can book any lecturer for help with this subject; the one who teaches it is marked Recommended.</p>
                <?php endif; ?>
            </div>

            <!-- Learning outcomes -->
            <?php if ($outcomes): ?>
            <div class="dashboard-card">
                <div class="card-header-title"><i class="bi bi-bullseye text-primary"></i>What this subject tests</div>
                <p class="text-muted" style="font-size:0.8rem; margin-top:-8px;">Its course outcomes (CLOs), what assesses each one, and how you're doing on it.</p>
                <?php foreach ($outcomes as $clo):
                    $score = obe_clo_score($row, $clo);
                    if ($score === null)                   [$pill, $state] = [status_badge_class(null), 'Not assessed yet'];
                    elseif ($score >= $clo['threshold'])   [$pill, $state] = [status_badge_class('Excellent'), ew_pct($score) . ' ✓ attained'];
                    else                                   [$pill, $state] = [status_badge_class('At Risk'), ew_pct($score) . ' ✗ needs ' . ew_pct($clo['threshold'])];
                ?>
                <div class="clo-row">
                    <div class="d-flex justify-content-between gap-2 align-items-start">
                        <strong><?php echo h($clo['clo_code']); ?></strong>
                        <span class="<?php echo $pill; ?> clo-pill"><?php echo h($state); ?></span>
                    </div>
                    <div style="color:#475569;"><?php echo h($clo['clo_description']); ?></div>
                    <div class="text-muted" style="font-size:0.76rem;">
                        Assessed by <?php echo $clo['components'] ? h(implode(', ', array_map(fn($c) => SUBJECT_COMPONENTS[$c], $clo['components']))) : 'nothing yet'; ?>
                        · builds <?php echo h($clo['plo_code'] . ' ' . $clo['plo_title']); ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <!-- My mentoring sessions for this subject -->
            <div class="dashboard-card">
                <div class="card-header-title"><i class="bi bi-people text-primary"></i>My mentoring for <?php echo h($take['subject_code']); ?></div>
                <?php if ($sessions): ?>
                    <?php foreach ($sessions as $sess): ?>
                    <div class="session-row">
                        <div>
                            <strong style="color:#1A3A5C;"><?php echo h($sess['mentor_name']); ?></strong>
                            <div class="text-muted small"><?php echo date('D j M Y, g:i A', strtotime($sess['session_date'])); ?></div>
                            <?php if ($sess['mentor_notes']): ?><div class="small"><i class="bi bi-journal-text me-1"></i>Notes from your lecturer</div><?php endif; ?>
                        </div>
                        <div class="text-end">
                            <span class="session-badge session-badge-<?php echo strtolower($sess['status']); ?>"><?php echo h($sess['status']); ?></span>
                            <?php if ($sess['rating'] !== null): ?><div class="mt-1"><?php echo rating_stars_html($sess['rating']); ?></div><?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <a href="mentorship.php#history" class="small d-inline-block mt-2">Notes, feedback and cancelling are on the Mentorship page</a>
                <?php else: ?>
                    <p class="text-muted mb-0" style="font-size:0.88rem;">No sessions booked for this subject.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php require '../includes/page_end.php'; ?>

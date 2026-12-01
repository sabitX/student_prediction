<?php
require '../includes/session_check.php';
require '../config/config.php';
require '../includes/semester.php';
require '../includes/early_warning.php';
require '../includes/obe.php';
require '../includes/progress.php';

$user_id = $_SESSION['user_id'];

// ── SECURE QUERY: Fetch Student Profile ───────────────────────────────
$stmt_student = mysqli_prepare($conn, "SELECT s.*, c.course_name AS course, c.academic_level, u.full_name, u.email
                                       FROM students s
                                       JOIN courses c ON c.id = s.course_id
                                       JOIN users u ON s.user_id = u.id
                                       WHERE s.user_id = ?");
mysqli_stmt_bind_param($stmt_student, "i", $user_id);
mysqli_stmt_execute($stmt_student);
$student       = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_student));
if (!$student) {
    require '../includes/no_student_profile.php';
    exit();
}
$student_db_id = $student['id'];
mysqli_stmt_close($stmt_student);

// ── SECURE QUERY: Every enrolment, grouped by semester ─────────────────
// A subject appears on the transcript once the student is enrolled in it;
// without a final score it shows "GP" (Grades Pending) and is excluded
// from GPA — it is never treated as a score of 0.
$stmt_perf = mysqli_prepare($conn, "SELECT sem.id AS semester_id, sem.semester_name, sem.start_date,
                                            sub.subject_name, sub.subject_code, sub.credit_hours,
                                            p.attendance, pr.total_score, pr.result_status
                                     FROM student_enrollments e
                                     JOIN semesters sem ON sem.id = e.semester_id
                                     JOIN subjects sub ON sub.id = e.subject_id
                                     LEFT JOIN performance p ON p.enrollment_id = e.id
                                     LEFT JOIN predictions pr ON pr.student_id = e.student_id
                                          AND pr.subject_id = e.subject_id AND pr.semester_id = e.semester_id
                                     WHERE e.student_id = ?
                                     ORDER BY sem.start_date, sub.subject_code");
mysqli_stmt_bind_param($stmt_perf, "i", $student_db_id);
mysqli_stmt_execute($stmt_perf);
$performance = mysqli_stmt_get_result($stmt_perf);

// Build one block per semester with its own GPA plus the running
// (cumulative) totals up to and including that semester.
// BR-30: GPA = Σ(GP × Credit Hours) ÷ Σ(Credit Hours of graded subjects)
// Credit hours come from the subject (set by the admin on Subjects).
$semesters = [];
while ($row = mysqli_fetch_assoc($performance)) {
    $sid = $row['semester_id'];
    if (!isset($semesters[$sid])) {
        $semesters[$sid] = ['name' => $row['semester_name'], 'rows' => [], 'credits' => 0.0, 'points' => 0.0];
    }
    $wt = (float)$row['credit_hours'];
    if ($row['total_score'] !== null) {
        [$grade, $gp] = grade_from_score((float)$row['total_score']);   // includes/progress.php
        $semesters[$sid]['credits'] += $wt;
        $semesters[$sid]['points']  += $gp * $wt;
        $passed = ($row['result_status'] !== 'Fail');
        // BE: attendance below the bar for sitting the final exam.
        $remark = ((float)$row['attendance'] < ATTENDANCE_BAR) ? 'BE'
                : (($row['result_status'] === 'At Risk') ? 'At Risk' : '');
    } else {
        [$grade, $gp, $passed, $remark] = ['GP', null, null, 'Pending'];
    }
    $semesters[$sid]['rows'][] = $row + ['grade' => $grade, 'gp' => $gp, 'wt' => $wt, 'passed' => $passed, 'remark' => $remark];
}
mysqli_stmt_close($stmt_perf);

$cum_credits = 0.0;
$cum_points  = 0.0;
foreach ($semesters as &$sem) {
    $cum_credits += $sem['credits'];
    $cum_points  += $sem['points'];
    $sem['gpa']         = $sem['credits'] > 0 ? $sem['points'] / $sem['credits'] : null;
    $sem['cum_credits'] = $cum_credits;
    $sem['cum_points']  = $cum_points;
    $sem['cgpa']        = $cum_credits > 0 ? $cum_points / $cum_credits : null;
}
unset($sem);

// The student's current semester is still running: its GPA isn't final.
$current_semester = student_active_semester($conn, $student_db_id);
$current_sem_id   = $current_semester ? (int)$current_semester['id'] : 0;
$intake          = $semesters ? reset($semesters)['name'] : '—';
$semester_number = count($semesters);

// Programme Learning Outcome attainment over all semesters (includes/obe.php).
$plo_attainment = obe_student_plo($conn, $student_db_id);

function gpa_text($v) {
    return $v === null ? '—' : number_format($v, 2);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Academic Transcript — <?php echo h($student['full_name']); ?></title>
    <script>(function(){try{if(localStorage.getItem('spts-theme')==='dark')document.documentElement.setAttribute('data-bs-theme','dark');}catch(e){}})();</script>
    <link href="../assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link href="../assets/css/dark-mode.css?v=14" rel="stylesheet">
    <link href="../assets/css/app.css?v=26" rel="stylesheet">
    <link rel="icon" href="../assets/images/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="icon" href="../assets/images/favicon.ico" sizes="any">
    <link rel="apple-touch-icon" href="../assets/images/apple-touch-icon.png">
    <style>
        /* ── SCREEN STYLES ── */
        body { background: #E6E8E2; font-family: Arial, sans-serif; }

        /* Same top bar as every signed-in page (includes/page_start.php):
           white, the Nilai logo and SPTS name, teal for the main action. */
        @font-face { font-family: "Libre Franklin"; font-style: normal; font-weight: 800; font-display: swap;
                     src: url("../assets/fonts/libre-franklin-800-latin.woff2") format("woff2"); }
        .action-bar {
            background: #FFFFFF;
            border-bottom: 1px solid #E5E9F0;
            min-height: 60px;
            padding: 12px 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            position: sticky;
            top: 0;
            z-index: 100;
        }
        .action-bar .brand { display: flex; align-items: center; gap: 12px; color: #1A3A5C; text-decoration: none; min-width: 0; }
        .action-bar .brand-logo { height: 34px; width: auto; flex-shrink: 0; }
        .action-bar .brand-divider { width: 1px; height: 26px; background: #D9E0E8; flex-shrink: 0; }
        .action-bar .brand-name { font-weight: 700; font-size: 1rem; letter-spacing: 0.4px; line-height: 1.15; }
        .action-bar .brand-name small { display: block; font-size: 0.7rem; font-weight: 500; letter-spacing: 0.2px; color: #64748B; }
        .action-bar .actions { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
        .action-bar .btn-back { border: 1px solid #E2E8F0; color: #1A3A5C; background: #FFFFFF; font-weight: 500; }
        .action-bar .btn-back:hover { background: #F1F5F9; color: #1A3A5C; }
        .action-bar .theme-toggle { background: #FFFFFF; border: 1px solid #E2E8F0; color: #1A3A5C; }
        .action-bar .theme-toggle:hover { background: #F1F5F9; }
        [data-bs-theme="dark"] .action-bar { background: #111A2B; border-bottom-color: #1F2B3D; }
        [data-bs-theme="dark"] .action-bar .brand,
        [data-bs-theme="dark"] .action-bar .brand-name { color: #E2E8F0; }
        [data-bs-theme="dark"] .action-bar .brand-name small { color: #94A3B8; }
        [data-bs-theme="dark"] .action-bar .brand-divider { background: #334155; }
        [data-bs-theme="dark"] .action-bar .btn-back,
        [data-bs-theme="dark"] .action-bar .theme-toggle { background: #0F172A; border-color: #334155; color: #E2E8F0; }
        [data-bs-theme="dark"] .action-bar .btn-back:hover,
        [data-bs-theme="dark"] .action-bar .theme-toggle:hover { background: #1E293B; }

        .btn-nav-primary {
            background: #0D7377;
            color: #fff;
            border: 1px solid transparent;
            font-weight: 500;
        }
        .btn-nav-primary:hover { background: #0a5e62; color: #fff; }

        .transcript-wrapper {
            max-width: 794px;
            margin: 40px auto;
            background: white;
            padding: 40px 50px;
            box-shadow: 0 10px 36px rgba(15,23,42,0.1);
            border-radius: 8px;
        }

        /* ── HEADER ── */
        .header-branding {
            text-align: center;
            margin-bottom: 8px;
        }

        .header-branding img {
            height: 65px; /* Increased size for better visual balance */
            width: auto;
            display: block;
            margin: 0 auto 6px auto;
        }

        .uni-name {
            font-size: 16pt;
            font-weight: bold;
            color: #1A3A5C;
        }

        .doc-title {
            text-align: center;
            font-family: "Libre Franklin", Arial, sans-serif;
            font-size: 15pt;
            font-weight: 800;
            letter-spacing: -0.01em;
            line-height: inherit;
            margin: 0 0 2px;
            color: #1A3A5C;
        }
        .doc-subtitle {
            text-align: center;
            font-size: 8.5pt;
            color: #55606B;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            margin-bottom: 12px;
        }
        hr.thick { border-color: #0D7377 !important; }

        hr.thick { border: 1.5px solid #1A3A5C; margin: 8px 0; opacity: 1; }
        hr.thin  { border: 0.5px solid #CBD5E1; margin: 12px 0; opacity: 1; }

        /* ── INFO TABLE ── */
        .info-table { width: 100%; font-size: 9pt; margin-bottom: 8px; }
        .info-table td { padding: 2px 0; vertical-align: top; color: #1e293b; }
        .info-label { font-weight: bold; width: 120px; color: #475569; }
        .print-date { text-align: right; font-size: 9pt; color: #64748B; }

        /* ── ADDRESS ── */
        .address-block { font-size: 9pt; margin-bottom: 12px; color: #1e293b; line-height: 1.4; }
        .in-progress-note { font-size: 8pt; color: #6B4206; background: #FBF0DC; border: 1px solid #F0DDB4; border-radius: 4px; padding: 4px 8px; margin: 0 0 6px; }
        @media print { .in-progress-note { background: none !important; border-color: #000 !important; color: #000 !important; } }
        .address-block .name { font-weight: bold; font-size: 9.5pt; color: #1A3A5C; }

        /* ── PROG INFO ── */
        .prog-table { width: 100%; font-size: 9pt; margin-bottom: 15px; }
        .prog-table td { padding: 3px 0; color: #1e293b; }
        .prog-label { font-weight: bold; width: 180px; color: #475569; }

        /* ── COURSES TABLE ── */
        .courses-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9pt;
            margin-bottom: 15px;
            border: 1px solid #E2E8F0;
        }

        .courses-table thead th {
            background: #1A3A5C;
            color: white;
            padding: 8px 6px;
            text-align: center;
            font-size: 8.5pt;
            border: 1px solid #1A3A5C;
        }

        .courses-table thead th.left { text-align: left; }

        .courses-table tbody tr:nth-child(even) { background: #F8FAFC; }

        .courses-table tbody td {
            padding: 8px 6px;
            border: 1px solid #E2E8F0;
            text-align: center;
            font-size: 8.5pt;
            color: #334155;
        }

        .courses-table tbody td.left { text-align: left; font-weight: 500; }

        .pass  { color: #15803d; font-weight: bold; }
        .fail  { color: #dc2626; font-weight: bold; }

        /* ── SUMMARY ── */
        .summary-table { width: 60%; font-size: 9pt; margin-left: auto; margin-bottom: 15px; color: #1e293b; }
        .summary-table td { padding: 4px; }
        .summary-label { font-weight: bold; color: #475569; }
        .summary-val   { text-align: right; font-weight: bold; }

        /* ── LEGEND ── */
        .legend { font-size: 7.5pt; color: #64748B; line-height: 1.6; margin-top: 10px; }

        /* ── FOOTER ── */
        .transcript-footer {
            font-size: 7.5pt;
            text-align: center;
            color: #64748B;
            margin-top: 15px;
            padding-top: 10px;
            border-top: 1px solid #CBD5E1;
            line-height: 1.4;
        }

        /* ── PHONES (screen only; printing keeps the A4 layout) ── */
        @media screen and (max-width: 767.98px) {
            .action-bar { padding: 10px 12px; }
            .action-bar .brand-name small, .action-bar .btn-back .label { display: none; }
            .action-bar .brand-logo { height: 30px; }
            .action-bar .btn-nav-primary { padding: 6px 12px !important; font-size: 0.85rem; }
            .transcript-wrapper { margin: 12px; padding: 20px 16px; }
            .header-branding img { height: 48px; }
            .info-table > tbody > tr > td,
            .info-table > tr > td { display: block; }
            .print-date { text-align: left; padding-top: 6px !important; }
            .info-label { width: 105px; }
            .prog-label { width: 110px; }
            /* The course table keeps its columns and scrolls sideways. */
            .courses-table { display: block; overflow-x: auto; white-space: nowrap; }
            .courses-table tbody td.left { white-space: normal; min-width: 160px; }
            .summary-table { width: 100%; }
        }

        /* ── PRINT STYLES ── */
        @media print {
            @page {
                size: A4;
                margin: 0;
            }
            body {
                background: white !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .action-bar, .no-print { display: none !important; }

            .transcript-wrapper {
                box-shadow: none !important;
                margin: 0 !important;
                padding: 2cm !important;
                border-radius: 0 !important;
                max-width: 100% !important;
            }

            .courses-table, .courses-table tbody td, .courses-table thead th {
                border: 1px solid #000 !important;
            }
            .courses-table thead th {
                color: #000 !important;
                background: #e2e8f0 !important;
            }
            .uni-name, .doc-title { color: #000 !important; }
            hr.thick { border-color: #000 !important; }
        }
    </style>
</head>
<body>

<!-- Action Bar -->
<div class="action-bar no-print">
    <a class="brand" href="student_dashboard.php" aria-label="SPTS home — Nilai University">
        <img src="../assets/images/nilai_logo_nav.png" class="brand-logo" alt="Nilai University" width="75" height="34">
        <span class="brand-divider" aria-hidden="true"></span>
        <span class="brand-name">SPTS<small>Academic Transcript</small></span>
    </a>
    <div class="actions">
        <a href="student_dashboard.php" class="btn btn-back btn-sm"><i class="bi bi-arrow-left me-1"></i><span class="label">Dashboard</span></a>
        <button type="button" class="theme-toggle" onclick="toggleTheme()" title="Toggle dark mode" aria-label="Toggle dark mode">
            <i class="bi bi-moon-stars-fill theme-toggle-icon"></i>
        </button>
        <!-- Opens the browser's print dialog, where "Save as PDF" downloads it. -->
        <button type="button" onclick="window.print()" class="btn btn-nav-primary btn-sm px-3 rounded-2" title="Opens the print dialog — choose Save as PDF">
            <i class="bi bi-file-earmark-arrow-down me-1"></i>Download PDF
        </button>
    </div>
</div>

<!-- Transcript -->
<div class="transcript-wrapper">

    <!-- Header -->
    <div class="header-branding">
        <img src="../assets/images/niai1.png" alt="Nilai University Logo">
    </div>
    <h1 class="doc-title">Academic Transcript</h1>
    <div class="doc-subtitle">Student Semester Academic Results</div>
    <hr class="thick">

    <!-- Student Info + Date -->
    <table class="info-table">
        <tr>
            <td>
                <table style="font-size:9pt;">
                    <tr>
                        <td class="info-label">Student ID</td>
                        <td>: <?php echo h($student['student_id']); ?></td>
                    </tr>
                    <tr>
                        <td class="info-label">Student Name</td>
                        <td>: <?php echo h(strtoupper($student['full_name'])); ?></td>
                    </tr>
                    <tr>
                        <td class="info-label">Email</td>
                        <td>: <?php echo h($student['email']); ?></td>
                    </tr>
                </table>
            </td>
            <td class="print-date">
                Print Date : <?php echo date('d F Y'); ?>
            </td>
        </tr>
    </table>

    <!-- Name block (SPTS holds no home address, so none is printed) -->
    <div class="address-block">
        <div class="name"><?php echo h(strtoupper($student['full_name'])); ?></div>
    </div>

    <hr class="thin">

    <!-- Programme Info -->
    <table class="prog-table">
        <tr>
            <td class="prog-label">Faculty / School / Dept.</td>
            <td>: DEPARTMENT OF COMPUTING AND DATA SCIENCES</td>
        </tr>
        <tr>
            <td class="prog-label">Programme</td>
            <td>: <?php echo h(strtoupper($student['course'])); ?></td>
        </tr>
        <tr>
            <td class="prog-label">Intake</td>
            <td>: <?php echo h($intake); ?></td>
        </tr>
        <tr>
            <td class="prog-label">Semester Number</td>
            <td>: <?php echo $semester_number; ?></td>
        </tr>
    </table>

    <?php if (!$semesters): ?>
    <p style="text-align:center; color:#64748B; margin:20px 0;">No subjects recorded yet.</p>
    <?php endif; ?>

    <?php foreach ($semesters as $sem_id => $sem):
        $in_progress = (int)$sem_id === $current_sem_id;
        $sem_graded  = count(array_filter($sem['rows'], fn($r) => $r['gp'] !== null)); ?>
    <div class="semester-heading" style="font-weight:700; font-size:10pt; margin:14px 0 4px;">Semester: <?php echo h($sem['name']); ?><?php echo $in_progress ? ' (in progress)' : ''; ?></div>
    <?php if ($in_progress): ?>
    <div class="in-progress-note">
        Current semester: <?php echo $sem_graded; ?> of <?php echo count($sem['rows']); ?> subject<?php echo count($sem['rows']) == 1 ? '' : 's'; ?> graded so far.
        This semester's GPA and CGPA below are provisional until all results are in.
    </div>
    <?php endif; ?>

    <!-- Courses Table -->
    <table class="courses-table">
        <thead>
            <tr>
                <th style="width:50px;">Code</th>
                <th class="left" style="width:auto;">Course Description</th>
                <th style="width:60px;">Weightage</th>
                <th style="width:40px;">Grade</th>
                <th style="width:40px;">GP</th>
                <th style="width:55px;">Pass / Fail</th>
                <th style="width:55px;">Remarks</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($sem['rows'] as $row): ?>
            <tr>
                <td><?php echo h($row['subject_code']); ?></td>
                <td class="left"><?php echo h(strtoupper($row['subject_name'])); ?></td>
                <td><?php echo number_format($row['wt'], 2); ?></td>
                <td><strong><?php echo h($row['grade']); ?></strong></td>
                <td><?php echo $row['gp'] === null ? '—' : number_format($row['gp'], 2); ?></td>
                <?php if ($row['passed'] === null): ?>
                    <td>—</td>
                <?php else: ?>
                    <td class="<?php echo $row['passed'] ? 'pass' : 'fail'; ?>"><?php echo $row['passed'] ? 'Pass' : 'Fail'; ?></td>
                <?php endif; ?>
                <td><?php echo h($row['remark']); ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <!-- Summary -->
    <table class="summary-table">
        <tr>
            <td class="summary-label">Total Weightage for This Semester (graded)</td>
            <td>:</td>
            <td class="summary-val"><?php echo number_format($sem['credits'], 2); ?></td>
        </tr>
        <tr>
            <td class="summary-label">Cumulative Weightage</td>
            <td>:</td>
            <td class="summary-val"><?php echo number_format($sem['cum_credits'], 2); ?></td>
        </tr>
        <tr>
            <td class="summary-label">Total Grade Point for This Semester</td>
            <td>:</td>
            <td class="summary-val"><?php echo number_format($sem['points'], 2); ?></td>
        </tr>
        <tr>
            <td class="summary-label">Cumulative Grade Point</td>
            <td>:</td>
            <td class="summary-val"><?php echo number_format($sem['cum_points'], 2); ?></td>
        </tr>
        <tr style="border-top: 1px solid #1e293b;">
            <td class="summary-label" style="padding-top: 8px;">Grade Point Average (GPA)</td>
            <td style="padding-top: 8px;">:</td>
            <td class="summary-val" style="padding-top: 8px;"><?php echo gpa_text($sem['gpa']); ?></td>
        </tr>
        <tr>
            <td class="summary-label">Cumulative Grade Point Average (CGPA)</td>
            <td>:</td>
            <td class="summary-val"><?php echo gpa_text($sem['cgpa']); ?></td>
        </tr>
    </table>
    <?php endforeach; ?>

    <?php if ($semesters): ?>
    <!-- Programme Learning Outcomes -->
    <div class="semester-heading" style="font-weight:700; font-size:10pt; margin:14px 0 4px;">Programme Learning Outcome Attainment (cumulative)</div>
    <table class="courses-table">
        <thead>
            <tr>
                <th style="width:50px;">PLO</th>
                <th class="left">Outcome</th>
                <th style="width:60px;">Score</th>
                <th style="width:60px;">Target</th>
                <th style="width:80px;">Status</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($plo_attainment as $plo): ?>
            <tr>
                <td><?php echo h($plo['plo_code']); ?></td>
                <td class="left"><?php echo h(strtoupper($plo['plo_title'])); ?></td>
                <td><?php echo $plo['score'] === null ? '—' : number_format($plo['score'], 2); ?></td>
                <td><?php echo number_format((float)$plo['target_threshold'], 0); ?></td>
                <?php if ($plo['attained'] === null): ?>
                    <td>Pending</td>
                <?php else: ?>
                    <td class="<?php echo $plo['attained'] ? 'pass' : 'fail'; ?>"><?php echo $plo['attained'] ? 'Attained' : 'Not Attained'; ?></td>
                <?php endif; ?>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <hr class="thin">

    <!-- Grade Legend -->
    <div class="legend">
        <strong>A+:</strong> 90–100 &nbsp;
        <strong>A:</strong> 80–89 &nbsp;
        <strong>A-:</strong> 75–79 &nbsp;
        <strong>B+:</strong> 70–74 &nbsp;
        <strong>B:</strong> 65–69 &nbsp;
        <strong>B-:</strong> 60–64 &nbsp;
        <strong>C+:</strong> 55–59 &nbsp;
        <strong>C:</strong> 50–54 &nbsp;
        <strong>D+:</strong> 45–49 &nbsp;
        <strong>D:</strong> 40–44 &nbsp;
        <strong>F:</strong> 0–39
        <br>
        RE: Resit &nbsp; NC: Not Completed &nbsp; SC: Satisfactorily Completed &nbsp;
        GP: Grades Pending &nbsp; CR: Credit Transfer &nbsp; NS: Not Satisfactory &nbsp;
        BE: Barred from Examination &nbsp; EX: Exemption &nbsp; R: Retake &nbsp;
        P: Resit Pass &nbsp; X: Absent &nbsp; AP: Advance Placement &nbsp; AU: Audit
    </div>

    <!-- Footer -->
    <div class="transcript-footer">
        This transcript is generated by the Student Performance Tracking Web System Using Weighted Scoring Model. This is an unofficial transcript and is for reference purposes only. For official transcripts, please contact the Registrar's Office at Nilai University.<br>
        <br>
        Student Performance Tracking Web System Using Weighted Scoring Model — EC2320 Summative Project <?php echo date('Y'); ?>
    </div>

</div>
<?php require '../includes/site_footer.php'; ?>

<script src="../assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<script src="../assets/js/theme-toggle.js?v=2"></script>
<script src="../assets/js/app.js?v=5"></script>
<script src="../assets/js/tour.js?v=1"></script>
</body>
</html>
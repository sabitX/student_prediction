<?php
// ── "Needs your attention" for a student ────────────────────────────────
// One list of the subjects a student should get help with this semester,
// shown at the top of the dashboard and on the Mentorship page, so both
// say the same thing:
//   • fail     final result in the Fail band (all four marks are in)
//   • low      final result At Risk (below the pass mark, above Fail)
//   • critical / warning   early warning before the final exam
//                (includes/early_warning.php), with what is still possible
// Each item links to Mentorship with that subject already searched, so the
// student sees the lecturers (the subject's own one recommended) at once.
// Needs grading.php and early_warning.php loaded.

function student_attention($conn, $student_db_id, $semester_id) {
    $items = [];

    // Finished subjects (a result exists only once all four marks are in).
    $stmt = mysqli_prepare($conn, "SELECT pr.subject_id, pr.total_score, pr.result_status, sub.subject_code, sub.subject_name
                                   FROM predictions pr JOIN subjects sub ON sub.id = pr.subject_id
                                   WHERE pr.student_id = ? AND pr.semester_id = ? AND pr.result_status IN ('At Risk', 'Fail')
                                   ORDER BY pr.result_status = 'Fail' DESC, sub.subject_code");
    mysqli_stmt_bind_param($stmt, "ii", $student_db_id, $semester_id);
    mysqli_stmt_execute($stmt);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $r) {
        $total = ew_pct($r['total_score']);
        $items[] = $r['result_status'] === 'Fail'
            ? ['kind' => 'fail', 'subject_id' => (int)$r['subject_id'], 'code' => $r['subject_code'], 'name' => $r['subject_name'],
               'title' => "You didn't pass {$r['subject_code']}",
               'text'  => "Your final total is $total. Talk to a lecturer about a resit or your options."]
            : ['kind' => 'low', 'subject_id' => (int)$r['subject_id'], 'code' => $r['subject_code'], 'name' => $r['subject_name'],
               'title' => "{$r['subject_code']} finished below the pass mark",
               'text'  => "Your final total is $total, under the " . PASS_MARK . "% pass mark. A session with a lecturer can help you plan what to improve."];
    }

    // Subjects still waiting for the final exam, with an early warning.
    foreach (early_warnings($conn, $semester_id, 'student', $student_db_id) as $ew) {
        $a = $ew['analysis'];
        if ($a['final_marked'] || $a['level'] === 'ok') {
            continue;
        }
        $out_of_reach = $a['min_final'] !== null && $a['min_final'] > 100;
        $text = "Your marks so far point to " . ew_pct($a['projected']) . ". ";
        if ($out_of_reach) {
            $text .= "Even full marks in the final exam would not reach the pass mark, so talk to a lecturer now about your options.";
        } else {
            $text .= ($a['min_final'] !== null ? "You need " . ew_pct($a['min_final']) . " in the final exam to pass. " : '')
                   . "There is still time: a session with a lecturer before the final can help.";
        }
        $items[] = ['kind' => $a['level'] === 'critical' ? 'critical' : 'warning', 'subject_id' => (int)$ew['subject_id'],
                    'code' => $ew['subject_code'], 'name' => $ew['subject_name'], 'reasons' => $a['reasons'],
                    'title' => ($a['level'] === 'critical' ? 'Urgent: ' : '') . "{$ew['subject_code']} is at risk before the final exam",
                    'text'  => $text];
    }
    return $items;
}

// The student's next open mentoring session (Pending or Approved, not yet
// past), or null.
function student_next_session($conn, $student_db_id) {
    $stmt = mysqli_prepare($conn, "SELECT ms.session_id, ms.session_date, ms.status, ms.mentor_name, sub.subject_code
                                   FROM mentorship_sessions ms JOIN subjects sub ON sub.id = ms.subject_id
                                   WHERE ms.mentee_id = ? AND ms.status IN ('Pending', 'Approved') AND ms.session_date >= NOW()
                                   ORDER BY ms.session_date LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $student_db_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

// The attention list as alert boxes. $mentorship_href: the Mentorship page
// as seen from the current page ('mentorship.php' from student/).
// $with_reasons: list each early warning's reasons (the dashboard's
// outlook card already shows them, the Mentorship page doesn't).
function render_student_attention(array $items, $mentorship_href = 'mentorship.php', $with_reasons = false) {
    if (!$items) {
        return;
    }
    foreach ($items as $it):
        $danger = in_array($it['kind'], ['fail', 'critical'], true);
    ?>
    <div class="attention-item attention-<?php echo $danger ? 'danger' : 'warning'; ?>" role="status">
        <i class="bi <?php echo $danger ? 'bi-exclamation-octagon-fill' : 'bi-exclamation-triangle-fill'; ?> attention-icon" aria-hidden="true"></i>
        <div class="attention-body">
            <strong class="attention-title"><?php echo h($it['title']); ?></strong>
            <span class="attention-subject"><?php echo h($it['name']); ?></span>
            <p class="attention-text"><?php echo h($it['text']); ?></p>
            <?php if ($with_reasons && !empty($it['reasons'])) echo render_risk_reasons($it['reasons']); ?>
        </div>
        <a class="btn btn-sm btn-primary-custom attention-action" href="<?php echo h($mentorship_href); ?>?search_subject=<?php echo (int)$it['subject_id']; ?>#find-mentor">
            <i class="bi bi-people me-1"></i>Book help for <?php echo h($it['code']); ?>
        </a>
    </div>
    <?php endforeach;
}
?>

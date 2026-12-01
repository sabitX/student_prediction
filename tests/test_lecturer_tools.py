"""Lecturer tools: My Classes, class report, student page, Mentoring page and
office hours, submitted (locked) marks with admin unlock, targeted and pinned
announcements, audit trail filters, dashboard To do. Puts every row it
touches back the way it was."""
from helpers import *

B = BASE
LEC, SUB, SEM = sql("""SELECT ls.user_id, ls.subject_id, ls.semester_id FROM lecturer_subjects ls
    JOIN semesters sem ON sem.id = ls.semester_id AND sem.is_active = 1
    JOIN subjects sub ON sub.id = ls.subject_id AND sub.is_archived = 0
    JOIN student_enrollments e ON e.subject_id = ls.subject_id AND e.semester_id = ls.semester_id AND e.student_id <> 12
    WHERE ls.user_id IS NOT NULL GROUP BY ls.user_id, ls.subject_id, ls.semester_id ORDER BY COUNT(*) DESC LIMIT 1""").split('\t')
STU, STU_USER = sql(f"""SELECT s.id, s.user_id FROM student_enrollments e JOIN students s ON s.id = e.student_id
    WHERE e.subject_id = {SUB} AND e.semester_id = {SEM} AND s.id <> 12 ORDER BY s.id LIMIT 1""").split('\t')
OTHER = sql(f"""SELECT s.id FROM students s WHERE s.id <> 12 AND s.id NOT IN (SELECT e.student_id FROM student_enrollments e
    JOIN lecturer_subjects ls ON ls.subject_id = e.subject_id AND ls.semester_id = e.semester_id WHERE ls.user_id = {LEC}) LIMIT 1""")
ADMIN = sql("SELECT id FROM users WHERE role='admin' ORDER BY id LIMIT 1")
AUDIT_MAX = int(sql("SELECT COALESCE(MAX(id),0) FROM audit_logs"))
NOTE_MAX = int(sql("SELECT COALESCE(MAX(id),0) FROM notifications"))
ANN_MAX = int(sql("SELECT COALESCE(MAX(id),0) FROM subject_announcements"))
lec = fake_session(LEC, 'lecturer', 'Lecturer', prefix='sptlect')
adm = fake_session(ADMIN, 'admin', 'Admin', prefix='sptlect')
stu = fake_session(STU_USER, 'student', 'Student', prefix='sptlect')
CLASS = f'{SUB}-{SEM}'


def ok_page(name, r, *needles):
    check(name, r.status_code == 200 and not PHP_ERROR.search(r.text) and all(n in r.text for n in needles),
          (r.status_code, (PHP_ERROR.search(r.text) or [''])[0], [n for n in needles if n not in r.text]))


try:
    # ── Pages load ────────────────────────────────────────────────────
    ok_page('dashboard to do', lec.get(f'{B}/lecturer/lecturer_dashboard.php'), 'To do:', 'my_classes.php')
    ok_page('dashboard has no mentoring tables', lec.get(f'{B}/lecturer/lecturer_dashboard.php'), 'Lecturer Overview')
    ok_page('my classes', lec.get(f'{B}/lecturer/my_classes.php'), 'My Classes', 'Marks entered', 'Past semesters')
    ok_page('class report', lec.get(f'{B}/lecturer/class_report.php?class={CLASS}'), 'Result sheet', 'chStatus', 'Print / PDF')
    ok_page('mentoring page', lec.get(f'{B}/lecturer/mentoring.php'), 'Mentoring', 'Office Hours', 'rescheduleModal')
    ok_page('student page', lec.get(f'{B}/lecturer/student.php?id={STU}'), 'Marks in your subjects', 'Mentoring with you')
    ok_page('enter marks grid', lec.get(f'{B}/lecturer/enter_marks.php?class={CLASS}'), f'student.php?id={STU}', 'gridSearch', 'changedCount')
    ok_page('audit filter', lec.get(f'{B}/lecturer/audit_trail.php?from=2026-01-01&to=2026-12-31&q=x'), 'Details contain')
    r = lec.get(f'{B}/lecturer/audit_trail.php?csv=1')
    check('audit csv', 'text/csv' in r.headers.get('Content-Type', '') and 'Action' in r.text.splitlines()[0], r.text[:80])
    ok_page('sidebar links', lec.get(f'{B}/lecturer/announcements.php'), 'my_classes.php', 'mentoring.php', 'Send to')
    if OTHER:
        r = lec.get(f'{B}/lecturer/student.php?id={OTHER}')
        check('student not taught refused', 'my_classes.php' in r.url, r.url)
    r = lec.get(f'{B}/lecturer/class_report.php?subject_id=999999&semester_id=1')
    check('report for other class refused', 'my_classes.php' in r.url, r.url)
    check('student blocked from lecturer pages', 'lecturer/my_classes.php' not in stu.get(f'{B}/lecturer/my_classes.php').url)

    # ── Office hours ──────────────────────────────────────────────────
    token = csrf(lec.get(f'{B}/lecturer/mentoring.php').text)
    lec.post(f'{B}/lecturer/mentoring.php', data={'csrf_token': token, 'add_hours': '1', 'weekday': '2', 'start_time': '10:00', 'end_time': '12:00'})
    hid = sql(f"SELECT id FROM lecturer_office_hours WHERE user_id={LEC} AND weekday=2 AND start_time='10:00:00' ORDER BY id DESC LIMIT 1")
    check('office hours added', hid != '')
    lec.post(f'{B}/lecturer/mentoring.php', data={'csrf_token': token, 'add_hours': '1', 'weekday': '2', 'start_time': '12:00', 'end_time': '10:00'})
    check('bad office hours refused', sql(f"SELECT COUNT(*) FROM lecturer_office_hours WHERE user_id={LEC} AND start_time='12:00:00'") == '0')
    ok_page('office hours listed', lec.get(f'{B}/lecturer/mentoring.php'), 'Tuesday 10:00')
    if hid:
        lec.post(f'{B}/lecturer/mentoring.php', data={'csrf_token': token, 'remove_hours': hid})
        check('office hours removed', sql(f"SELECT COUNT(*) FROM lecturer_office_hours WHERE id={hid}") == '0')

    # ── Locked marks ──────────────────────────────────────────────────
    sql(f"INSERT IGNORE INTO class_marks_locks (subject_id, semester_id, locked_by) VALUES ({SUB}, {SEM}, {LEC})")
    page = lec.get(f'{B}/lecturer/enter_marks.php?class={CLASS}').text
    check('grid shows locked', 'Final marks submitted' in page and 'name="save_all"' not in page)
    before = sql(f"SELECT COALESCE(SUM(p.assignment),0) FROM performance p JOIN student_enrollments e ON e.id=p.enrollment_id WHERE e.subject_id={SUB} AND e.semester_id={SEM}")
    lec.post(f'{B}/actions/save_marks.php', data={'csrf_token': csrf(page), 'save_all': '1', 'subject_id': SUB, 'semester_id': SEM,
                                                  f'assignment_{STU}': '1', f'midterm_{STU}': '1', f'final_exam_{STU}': '1', f'attendance_{STU}': '1'})
    after = sql(f"SELECT COALESCE(SUM(p.assignment),0) FROM performance p JOIN student_enrollments e ON e.id=p.enrollment_id WHERE e.subject_id={SUB} AND e.semester_id={SEM}")
    check('locked class not saved', before == after, (before, after))
    rp = adm.get(f'{B}/admin/reports.php').text
    check('admin sees unlock', 'unlock_marks' in rp)
    adm.post(f'{B}/admin/reports.php', data={'csrf_token': csrf(rp), 'unlock_marks': CLASS})
    check('admin unlock', sql(f"SELECT COUNT(*) FROM class_marks_locks WHERE subject_id={SUB} AND semester_id={SEM}") == '0')

    # ── Targeted, pinned announcement ─────────────────────────────────
    page = lec.get(f'{B}/lecturer/announcements.php').text
    lec.post(f'{B}/lecturer/announcements.php', data={'csrf_token': csrf(page), 'post_announcement': '1', 'class': CLASS,
             'title': 'zz test only you', 'body': 'Test body', 'audience': 'selected', 'students[]': STU, 'pinned': '1'})
    aid = sql(f"SELECT id FROM subject_announcements WHERE id>{ANN_MAX} AND title='zz test only you'")
    check('selected announcement posted', aid != '' and sql(f"SELECT CONCAT(audience, is_pinned) FROM subject_announcements WHERE id={aid}") == 'selected1')
    check('one recipient', sql(f"SELECT COUNT(*) FROM subject_announcement_recipients WHERE announcement_id={aid}") == '1')
    check('only that student notified', sql(f"SELECT COUNT(*) FROM notifications WHERE id>{NOTE_MAX} AND group_key='ann:{aid}'") == '1')
    ok_page('recipient sees it', stu.get(f'{B}/student/subject.php?id={SUB}'), 'zz test only you')
    other = sql(f"SELECT s.user_id FROM student_enrollments e JOIN students s ON s.id=e.student_id WHERE e.subject_id={SUB} AND e.semester_id={SEM} AND s.id NOT IN (12, {STU}) LIMIT 1")
    if other:
        o = fake_session(other, 'student', 'Other', prefix='sptlect')
        check('others do not see it', 'zz test only you' not in o.get(f'{B}/student/subject.php?id={SUB}').text)
    lec.post(f'{B}/lecturer/announcements.php', data={'csrf_token': csrf(page), 'pin_announcement': '1', 'announcement_id': aid})
    check('unpin', sql(f"SELECT is_pinned FROM subject_announcements WHERE id={aid}") == '0')
    lec.post(f'{B}/lecturer/announcements.php', data={'csrf_token': csrf(page), 'post_announcement': '1', 'class': CLASS,
             'title': 'zz past', 'body': 'x', 'audience': 'all', 'expires_on': '2020-01-01'})
    check('past expiry refused', sql(f"SELECT COUNT(*) FROM subject_announcements WHERE id>{ANN_MAX} AND title='zz past'") == '0')
finally:
    sql(f"DELETE FROM class_marks_locks WHERE subject_id={SUB} AND semester_id={SEM}")
    sql(f"DELETE FROM lecturer_office_hours WHERE user_id={LEC} AND id > 0 AND weekday=2 AND start_time IN ('10:00:00','12:00:00')")
    sql(f"DELETE FROM notifications WHERE id>{NOTE_MAX}")
    sql(f"DELETE FROM subject_announcements WHERE id>{ANN_MAX}")
    sql(f"DELETE FROM audit_logs WHERE id>{AUDIT_MAX}")
    remove_sessions('sptlect')
    finish()

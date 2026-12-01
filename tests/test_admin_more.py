"""Admin tools round 2: Start next intake, Accounts (suspend, last sign-in),
Reports (marks-entry progress), Academic Standing, Mentoring overview,
site announcements, Enrol a Student, fuller student profile, audit log
date range and CSV. Puts every row it touches back the way it was."""
from helpers import *

B = BASE
ADMIN = sql("SELECT id FROM users WHERE role='admin' ORDER BY id LIMIT 1")
# Not student 12: that local account uses a real email address.
STU, STU_USER = sql("SELECT s.id, s.user_id FROM students s WHERE s.id <> 12 ORDER BY s.id LIMIT 1").split('\t')
AUDIT_MAX = int(sql("SELECT COALESCE(MAX(id),0) FROM audit_logs"))
ACTIVE = active_semesters()
adm = fake_session(ADMIN, 'admin', 'Admin', prefix='sptmore')
stu = fake_session(STU_USER, 'student', 'Student', prefix='sptmore')


def ok_page(name, r, *needles):
    check(name, r.status_code == 200 and not PHP_ERROR.search(r.text) and all(n in r.text for n in needles),
          (r.status_code, (PHP_ERROR.search(r.text) or [''])[0], [n for n in needles if n not in r.text]))


try:
    # ── Pages load ────────────────────────────────────────────────────
    ok_page('accounts page', adm.get(f'{B}/admin/accounts.php'), 'Last sign-in', 'Never signed in')
    ok_page('accounts filter', adm.get(f'{B}/admin/accounts.php?role=student&state=90&q=a'), 'Accounts')
    ok_page('reports page', adm.get(f'{B}/admin/reports.php'), 'Marks entered', 'Pass rate')
    ok_page('standing page', adm.get(f'{B}/admin/academic_standing.php?standing=good'), 'Academic Standing', 'CGPA')
    ok_page('mentoring page', adm.get(f'{B}/admin/mentoring.php'), 'By lecturer')
    ok_page('mentoring filter', adm.get(f'{B}/admin/mentoring.php?status=Completed'), 'Sessions')
    ok_page('announcements page', adm.get(f'{B}/admin/announcements.php'), 'New announcement')
    ok_page('enrol student search', adm.get(f'{B}/admin/enrol_student.php?q=zzzz-none'), 'No student matches')
    ok_page('view student fuller', adm.get(f'{B}/admin/view_student.php?id={STU}'), 'Last Sign-in', 'Mentoring sessions', 'Support requests', 'Suspend')
    ok_page('audit date range', adm.get(f'{B}/admin/audit_logs.php?from=2026-01-01&to=2026-12-31'), 'From')
    ok_page('sidebar links', adm.get(f'{B}/admin/admin_dashboard.php'), 'reports.php', 'academic_standing.php', 'accounts.php')
    check('student blocked from admin pages', 'admin/accounts.php' not in stu.get(f'{B}/admin/accounts.php', allow_redirects=True).url)

    # ── CSV downloads ─────────────────────────────────────────────────
    for name, url, head in [('reports csv', 'reports.php?csv=1', 'Marks entered %'),
                            ('standing csv', 'academic_standing.php?csv=1', 'CGPA'),
                            ('audit csv', 'audit_logs.php?csv=1&from=2026-01-01', 'Details')]:
        r = adm.get(f'{B}/admin/{url}')
        check(name, r.status_code == 200 and 'text/csv' in r.headers.get('Content-Type', '') and head in r.text.splitlines()[0], r.text[:120])

    # ── Suspend / restore ─────────────────────────────────────────────
    page = adm.get(f'{B}/admin/accounts.php').text
    token = csrf(page)
    r = adm.post(f'{B}/admin/accounts.php', data={'csrf_token': token, 'user_id': ADMIN, 'suspend': '1'})
    check('cannot suspend self', 'suspend your own account' in r.text and sql(f"SELECT is_suspended FROM users WHERE id={ADMIN}") == '0')
    adm.post(f'{B}/admin/accounts.php', data={'csrf_token': token, 'user_id': STU_USER, 'suspend': '1', 'return_to': f'view_student.php?id={STU}'})
    check('suspend sets flag', sql(f"SELECT is_suspended FROM users WHERE id={STU_USER}") == '1')
    r = stu.get(f'{B}/student/student_dashboard.php')
    check('suspended student signed out', 'login.php' in r.url, r.url)
    r = adm.get(f'{B}/admin/view_student.php?id={STU}')
    check('profile shows suspended', 'Restore access' in r.text)
    adm.post(f'{B}/admin/accounts.php', data={'csrf_token': token, 'user_id': STU_USER, 'suspend': '0'})
    check('restore clears flag', sql(f"SELECT is_suspended FROM users WHERE id={STU_USER}") == '0')
    check('suspend audited', sql(f"SELECT COUNT(*) FROM audit_logs WHERE id>{AUDIT_MAX} AND action IN ('Account suspended','Account restored')") == '2')
    stu = fake_session(STU_USER, 'student', 'Student', prefix='sptmore')

    # ── Site announcements ────────────────────────────────────────────
    token = csrf(adm.get(f'{B}/admin/announcements.php').text)
    r = adm.post(f'{B}/admin/announcements.php', data={'csrf_token': token, 'audience': 'student', 'title': 'Zz test notice <b>', 'body': 'Hello students', 'expires_on': ''})
    ann = sql("SELECT COALESCE(MAX(id),0) FROM site_announcements WHERE title='Zz test notice <b>'")
    check('announcement saved', ann != '0')
    r = stu.get(f'{B}/student/student_dashboard.php')
    check('announcement on student dashboard (escaped)', 'Zz test notice &lt;b&gt;' in r.text, r.url)
    check('announcement in student bell', sql(f"SELECT COUNT(*) FROM notifications WHERE user_id={STU_USER} AND group_key='site-ann:{ann}'") == '1')
    r = adm.post(f'{B}/admin/announcements.php', data={'csrf_token': token, 'title': 'x', 'body': 'y', 'expires_on': '2000-01-01'})
    check('past end date refused', 'today or later' in r.text)
    adm.post(f'{B}/admin/announcements.php', data={'csrf_token': token, 'delete_id': ann})
    check('announcement deleted', sql(f"SELECT COUNT(*) FROM site_announcements WHERE id={ann}") == '0')

    # ── Enrol a student ───────────────────────────────────────────────
    level = sql(f"SELECT CASE c.academic_level WHEN 'Diploma' THEN 'Diploma' WHEN 'Degree' THEN 'Bachelor' ELSE 'Postgraduate' END FROM students s JOIN courses c ON c.id=s.course_id WHERE s.id={STU}")
    page = adm.get(f'{B}/admin/enrol_student.php?id={STU}').text
    ok_page('enrol student page', adm.get(f'{B}/admin/enrol_student.php?id={STU}'), 'Save subjects')
    sem = sql(f"SELECT id FROM semesters WHERE is_active=1 AND level_group='{level}'")
    if sem:
        cur = sql(f"SELECT COALESCE(GROUP_CONCAT(subject_id),'') FROM student_enrollments WHERE student_id={STU} AND semester_id={sem}")
        cur_ids = [c for c in cur.split(',') if c]
        free = sql(f"SELECT id FROM subjects WHERE is_archived=0 AND id NOT IN ({cur or '0'}) ORDER BY id LIMIT 1")
        token = csrf(page)
        adm.post(f'{B}/admin/enrol_student.php', data={'csrf_token': token, 'id': STU, 'subjects[]': cur_ids + [free]})
        check('enrol by student adds subject', sql(f"SELECT COUNT(*) FROM student_enrollments WHERE student_id={STU} AND semester_id={sem} AND subject_id={free}") == '1')
        adm.post(f'{B}/admin/enrol_student.php', data={'csrf_token': token, 'id': STU, 'subjects[]': cur_ids})
        check('enrol by student removes it again', sql(f"SELECT COUNT(*) FROM student_enrollments WHERE student_id={STU} AND semester_id={sem} AND subject_id={free}") == '0')
        check('existing enrolments kept', sql(f"SELECT COUNT(*) FROM student_enrollments WHERE student_id={STU} AND semester_id={sem}") == str(len(cur_ids)))

    # ── Start next intake ─────────────────────────────────────────────
    page = adm.get(f'{B}/admin/manage_semesters.php?level=Postgraduate')
    ok_page('intake wizard shown', page, 'Start next intake', 'intakeModal')
    token = csrf(page.text)
    r = adm.post(f'{B}/admin/manage_semesters.php?level=Postgraduate', data={'csrf_token': token, 'start_intake': '1', 'level_group': 'Postgraduate',
                                                                            'semester_name': 'Zz Intake', 'start_date': '2031-02-01', 'end_date': '2031-01-01'})
    check('intake bad dates refused', 'end date must be after' in r.text and sql("SELECT COUNT(*) FROM semesters WHERE semester_name='Zz Intake'") == '0')
    r = adm.post(f'{B}/admin/manage_semesters.php?level=Postgraduate', data={'csrf_token': token, 'start_intake': '1', 'level_group': 'Postgraduate',
                                                                            'semester_name': 'Zz Intake', 'start_date': '2031-01-01', 'end_date': '2031-04-30'})
    new_id = sql("SELECT COALESCE(MAX(id),0) FROM semesters WHERE semester_name='Zz Intake'")
    check('intake created and active', new_id != '0' and sql(f"SELECT is_active FROM semesters WHERE id={new_id}") == '1')
finally:
    restore_active(ACTIVE.values())
    zz = sql("SELECT COALESCE(GROUP_CONCAT(id),'') FROM semesters WHERE semester_name='Zz Intake'")
    if zz:
        sql(f"DELETE FROM assessment_weights WHERE semester_id IN ({zz})")
        sql(f"DELETE FROM lecturer_subjects WHERE semester_id IN ({zz})")
        sql(f"DELETE FROM semesters WHERE id IN ({zz})")
    sql("DELETE FROM site_announcements WHERE title LIKE 'Zz test%'")
    sql(f"UPDATE users SET is_suspended=0 WHERE id={STU_USER}")
    sql(f"DELETE FROM audit_logs WHERE id>{AUDIT_MAX}")
    remove_sessions('sptmore')
finish()

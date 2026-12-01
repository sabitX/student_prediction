"""Admin review fixes: ended-semester warnings, dashboard heading/cards/To Do, CQI list,
audit log Person column, student profile actions, staff name/email editing, email test.

Uses the local SMTP sink for email (nothing leaves this machine) and puts every
row it touches back the way it was."""
import os, re, shutil, subprocess, sys, time
from helpers import *

B = BASE
S = os.path.dirname(os.path.abspath(__file__))
ENV = os.path.join(APP_DIR, 'config', 'env.php')
SINK_OUT = os.path.join(S, 'sink_admin_review.txt')
PORT = 2527


def sink_text():
    return open(SINK_OUT, encoding='utf-8').read() if os.path.exists(SINK_OUT) else ''


def wait_for_mail(count, seconds=12):
    end = time.time() + seconds
    while time.time() < end:
        if sink_text().count('=== TO:') >= count:
            return True
        time.sleep(0.3)
    return False


def no_php_error(name, r):
    check(name, r.status_code == 200 and not PHP_ERROR.search(r.text), (r.status_code, (PHP_ERROR.search(r.text) or [''])[0]))


ADMIN, ADMIN_EMAIL = sql("SELECT id, email FROM users WHERE role='admin' ORDER BY id LIMIT 1").split('\t')
LEC, LEC_NAME, LEC_EMAIL = sql("SELECT id, full_name, email FROM users WHERE role='lecturer' ORDER BY id LIMIT 1").split('\t')
OTHER_LEC_EMAIL = sql(f"SELECT email FROM users WHERE role='lecturer' AND id<>{LEC} LIMIT 1")
# Not student 12: that local account uses a real email address.
STU, STU_USER, STU_CODE = sql("SELECT s.id, s.user_id, s.student_id FROM students s WHERE s.id <> 12 ORDER BY s.id LIMIT 1").split('\t')
SUB_ID, SUB_CODE = sql("SELECT id, subject_code FROM subjects ORDER BY id LIMIT 1").split('\t')
ACTIVE = active_semesters()
SEM = ACTIVE['Diploma']

saved_sem = sql(f"SELECT CONCAT(start_date, '|', end_date) FROM semesters WHERE id={SEM}")
saved_mentor_names = sql(f"SELECT COALESCE(GROUP_CONCAT(CONCAT(session_id, '=', COALESCE(mentor_name,'')) SEPARATOR '||'), '') FROM mentorship_sessions WHERE mentor_id={LEC}")
saved_pw = sql(f"SELECT CONCAT(password_hash, '|', must_change_password) FROM users WHERE id={STU_USER}")
saved_ls = sql(f"SELECT CONCAT(subject_id, ',', semester_id, ',', COALESCE(user_id,'NULL')) FROM lecturer_subjects "
               f"WHERE semester_id={SEM} AND user_id IS NOT NULL AND subject_id IN (SELECT subject_id FROM student_enrollments WHERE semester_id={SEM}) LIMIT 1")
max_audit = int(sql("SELECT COALESCE(MAX(id),0) FROM audit_logs"))
env_backup = os.path.join(S, 'env.php.admin_review.bak')
shutil.copy(ENV, env_backup)
sink = None

adm = fake_session(ADMIN, 'admin', 'Admin', prefix='sptadm')
lec = fake_session(LEC, 'lecturer', LEC_NAME, prefix='sptadm')

try:
    # ── A1 Ended active semester ─────────────────────────────────────────
    sql(f"UPDATE semesters SET start_date='2020-01-01', end_date='2020-04-30' WHERE id={SEM}")
    r = adm.get(f'{B}/admin/manage_semesters.php?level=Diploma')
    no_php_error('semesters page opens', r)
    check('semesters: ended warning for the active semester', 'ended on 30 Apr 2020' in r.text and 'still the active' in r.text)
    check('semesters: Ended badge and tab note', '>Ended</span>' in r.text and '(ended)' in r.text)
    sql(f"UPDATE semesters SET start_date='2020-01-01', end_date='2099-12-31' WHERE id={SEM}")
    r = adm.get(f'{B}/admin/manage_semesters.php?level=Diploma')
    check('semesters: no warning while the semester runs', 'still the active' not in r.text)

    # ── A2 / B1 Dashboard ────────────────────────────────────────────────
    sql(f"UPDATE semesters SET end_date='2020-04-30' WHERE id={SEM}")
    r = adm.get(f'{B}/admin/admin_dashboard.php')
    no_php_error('dashboard opens', r)
    check('dashboard: visible page heading', re.search(r'<div class="page-header[^"]*">\s*<div>\s*<h1>', r.text) is not None and 'visually-hidden">Admin Dashboard' not in r.text)
    check('dashboard: stat cards link to their pages', all(f'href="{p}" class="stat-card stat-card-link"' in r.text for p in ['manage_students.php', 'manage_subjects.php', 'manage_enrollments.php']))
    running = sql(f"SELECT COUNT(DISTINCT e.subject_id) FROM student_enrollments e JOIN subjects s ON s.id=e.subject_id AND s.is_archived=0 WHERE e.semester_id IN ({','.join(map(str, ACTIVE.values()))})")
    check('dashboard: Subjects Running counts subjects with students', re.search(r'Subjects Running</p>\s*<h2>' + running + '</h2>', r.text) is not None, running)
    check('dashboard: To Do lists the ended semester', 'ended on 30 Apr 2020 but is still the active semester' in r.text and 'manage_semesters.php?level=Diploma' in r.text)
    check('dashboard: email status card', 'id="email-status"' in r.text)

    if saved_ls:
        sub, sem, uid = saved_ls.split(',')
        sql(f"UPDATE lecturer_subjects SET user_id=NULL WHERE subject_id={sub} AND semester_id={sem}")
        r = adm.get(f'{B}/admin/admin_dashboard.php')
        check('dashboard: To Do lists a class with no lecturer', 'but no lecturer this semester' in r.text)
        sql(f"UPDATE lecturer_subjects SET user_id={uid} WHERE subject_id={sub} AND semester_id={sem}")
    sql(f"UPDATE semesters SET start_date='{saved_sem.split('|')[0]}', end_date='{saved_sem.split('|')[1]}' WHERE id={SEM}")

    # ── A3 CQI list is no longer a fixed-height box ──────────────────────
    r = adm.get(f'{B}/admin/admin_dashboard.php')
    check('dashboard: CQI list has no fixed max-height', 'max-height:260px' not in r.text)
    n_cqi = len(re.findall(r'subject_outcomes\.php\?id=\d+" class="fw-bold', r.text))
    if n_cqi > 6:
        check('dashboard: CQI rows past 6 are behind Show all', r.text.count('class="cqi-more" hidden') == n_cqi - 6 and 'id="cqiToggle"' in r.text)

    # ── C7 Email test ────────────────────────────────────────────────────
    env = open(ENV, encoding='utf-8').read()
    env = re.sub(r"\s*'MAIL_[A-Z_]+' => [^,\n]+,", '', env)
    open(ENV, 'w', encoding='utf-8').write(env)
    r = adm.get(f'{B}/admin/admin_dashboard.php')
    check('email card: not set up', 'Not set up' in r.text and 'Email isn' in r.text)
    r = adm.post(f'{B}/admin/admin_dashboard.php', data={'csrf_token': csrf(r.text), 'send_test_email': '1'})
    no_php_error('email test without settings', r)
    check('email test without settings explains why', 'could not be sent' in r.text and 'set up on this server' in r.text)
    check('failed test is audited', sql(f"SELECT COUNT(*) FROM audit_logs WHERE id>{max_audit} AND action='Email test' AND details LIKE '%Failed%'") == '1')

    open(ENV, 'w', encoding='utf-8').write(env.replace('];', f"    'MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => {PORT}, 'MAIL_ENCRYPTION' => 'none', 'MAIL_FROM' => 'spts@localhost.test', 'APP_URL' => 'https://spts.example.test/student_prediction',\n];", 1))
    if os.path.exists(SINK_OUT):
        os.remove(SINK_OUT)
    sink = subprocess.Popen([sys.executable, os.path.join(S, 'smtp_sink.py'), SINK_OUT, str(PORT)])
    time.sleep(1)
    r = adm.get(f'{B}/admin/admin_dashboard.php')
    check('email card: set up, shows server', 'Set up' in r.text and f'127.0.0.1:{PORT}' in r.text and 'Send a test email to me' in r.text)
    r = adm.post(f'{B}/admin/admin_dashboard.php', data={'csrf_token': csrf(r.text), 'send_test_email': '1'})
    no_php_error('email test sends', r)
    check('email test: success message', f'Test email sent to {ADMIN_EMAIL}' in r.text)
    check('email test: arrives at the admin address', wait_for_mail(1) and f'=== TO: {ADMIN_EMAIL}' in sink_text() and 'SPTS test email' in sink_text(), sink_text()[:300])
    check('email card: last test shows Sent', '>Sent</span>' in adm.get(f'{B}/admin/admin_dashboard.php').text)
    r = adm.post(f'{B}/admin/admin_dashboard.php', data={'csrf_token': 'bad', 'send_test_email': '1'})
    check('email test needs a valid CSRF token', 'could not be verified' in r.text)

    # Server down: the reason is shown.
    sink.terminate(); sink.wait(); sink = None
    r = adm.get(f'{B}/admin/admin_dashboard.php')
    r = adm.post(f'{B}/admin/admin_dashboard.php', data={'csrf_token': csrf(r.text), 'send_test_email': '1'})
    check('email test: unreachable server is explained', f'Could not connect to 127.0.0.1:{PORT}' in r.text)
    r = lec.post(f'{B}/admin/admin_dashboard.php', data={'send_test_email': '1'}, allow_redirects=False)
    check('lecturers cannot send the admin test', r.status_code == 302)

    # ── A4 Audit log ─────────────────────────────────────────────────────
    sql(f"INSERT INTO audit_logs (user_id, actor_name, action, details) VALUES ({LEC}, 'x', 'Manual Mark Entry', 'Student: zz | Subject ID: {SUB_ID} | Score: 1')")
    sql("INSERT INTO audit_logs (user_id, actor_name, action, details) VALUES (NULL, 'System', 'Audit log archived', 'zz-test system row')")
    r = adm.get(f'{B}/admin/audit_logs.php')
    no_php_error('audit log opens', r)
    check('audit log: Person column, not Lecturer', '<th>Person</th>' in r.text and '<th>Lecturer</th>' not in r.text)
    check('audit log: old subject ids shown as codes', f'Student: zz | Subject: {SUB_CODE} | Score: 1' in r.text and f'Subject ID: {SUB_ID} ' not in r.text)
    check('audit log: roles shown', 'Administrator</span>' in r.text and 'Lecturer</span>' in r.text)
    check('audit log: system rows say System', 'bi-gear me-1"></i>System' in r.text)
    check('audit log: person filter shows roles', f'{LEC_NAME} (Lecturer)' in r.text)

    # ── A5 Student profile ───────────────────────────────────────────────
    r = adm.get(f'{B}/admin/view_student.php?id={STU}')
    no_php_error('student profile opens', r)
    check('profile: Result column, not Prediction', '>Result</th>' in r.text and '>Prediction</th>' not in r.text)
    check('profile: actions', f'q={STU_CODE}' in r.text and 'manage_enrollments.php?intake=' in r.text and 'mailto:' in r.text and 'value="reset_password"' in r.text)
    sink = subprocess.Popen([sys.executable, os.path.join(S, 'smtp_sink.py'), SINK_OUT, str(PORT)])
    time.sleep(1)
    r = adm.post(f'{B}/admin/manage_students.php', data={'csrf_token': csrf(r.text), 'action': 'reset_password', 'student_id': STU, 'return_to': 'view_student'}, allow_redirects=False)
    check('profile: reset goes back to the profile', r.status_code == 303 and r.headers.get('Location') == f'view_student.php?id={STU}', (r.status_code, r.headers.get('Location')))
    r = adm.get(f'{B}/admin/view_student.php?id={STU}')
    check('profile: reset message shown there', 'Password reset.' in r.text)
    sql(f"UPDATE users SET password_hash='{saved_pw.split('|')[0]}', must_change_password={saved_pw.split('|')[1]} WHERE id={STU_USER}")

    # ── A6 Edit staff ────────────────────────────────────────────────────
    r = adm.get(f'{B}/admin/manage_lecturers.php?level=Others')
    no_php_error('staff page opens', r)
    check('staff: edit button on every row, including admins', 'id="editStaffModal"' in r.text and f'data-email="{ADMIN_EMAIL}"' in r.text)
    tok = csrf(r.text)
    post = lambda **d: adm.post(f'{B}/admin/manage_lecturers.php', data=dict({'csrf_token': tok, 'edit_staff': '1', 'staff_id': LEC}, **d))
    r = post(full_name='X', email=OTHER_LEC_EMAIL)
    check('staff edit: email in use is refused', 'already uses' in r.text and sql(f"SELECT email FROM users WHERE id={LEC}") == LEC_EMAIL)
    r = post(full_name='X', email='not-an-email')
    check('staff edit: bad email refused', 'valid email' in r.text)
    r = post(full_name='', email=LEC_EMAIL)
    check('staff edit: name required', 'Full name and email are required' in r.text)
    r = adm.post(f'{B}/admin/manage_lecturers.php', data={'csrf_token': tok, 'edit_staff': '1', 'staff_id': STU_USER, 'full_name': 'X', 'email': 'x@y.test'})
    check('staff edit: student accounts are not editable here', 'Staff account not found' in r.text)
    r = post(full_name='Renamed Lecturer <b>', email='renamed.lecturer@nilai.test')
    no_php_error('staff edit saves', r)
    check('staff edit: saved', sql(f"SELECT CONCAT(full_name,'|',email) FROM users WHERE id={LEC}") == 'Renamed Lecturer <b>|renamed.lecturer@nilai.test')
    check('staff edit: message escaped', 'Renamed Lecturer &lt;b&gt;' in r.text)
    check('staff edit: audited with old and new', sql(f"SELECT COUNT(*) FROM audit_logs WHERE id>{max_audit} AND action='Staff account edited' AND details LIKE '%{LEC_EMAIL}%renamed.lecturer@nilai.test%'") == '1')
    check('staff edit: the lecturer is notified', sql(f"SELECT COUNT(*) FROM notifications WHERE user_id={LEC} AND title='Your account details were updated'") == '1')
    if saved_mentor_names:
        check('staff edit: mentor name on sessions follows', sql(f"SELECT COUNT(*) FROM mentorship_sessions WHERE mentor_id={LEC} AND mentor_name<>'Renamed Lecturer <b>'") == '0')
    r = lec.get(f'{B}/lecturer/lecturer_dashboard.php')
    check('staff edit: the lecturer stays signed in and sees the new name', r.status_code == 200 and 'Welcome, Renamed' in r.text)
    r = adm.post(f'{B}/admin/manage_lecturers.php', data={'csrf_token': 'bad', 'edit_staff': '1', 'staff_id': LEC, 'full_name': 'Y', 'email': 'y@y.test'})
    check('staff edit needs a valid CSRF token', 'could not be verified' in r.text and sql(f"SELECT full_name FROM users WHERE id={LEC}") == 'Renamed Lecturer <b>')

    # ── A7 Code text in notices is readable ──────────────────────────────
    css = open(os.path.join(APP_DIR, 'assets', 'css', 'app.css'), encoding='utf-8').read()
    check('notice code uses the notice text colour', '.alert code { color: inherit;' in css)
finally:
    if sink:
        sink.terminate(); sink.wait()
    shutil.copy(env_backup, ENV); os.remove(env_backup)
    if os.path.exists(SINK_OUT):
        os.remove(SINK_OUT)
    sql(f"UPDATE semesters SET start_date='{saved_sem.split('|')[0]}', end_date='{saved_sem.split('|')[1]}' WHERE id={SEM}")
    sql(f"UPDATE users SET full_name='{LEC_NAME.replace(chr(39), chr(39) * 2)}', email='{LEC_EMAIL}' WHERE id={LEC}")
    for line in [x for x in (saved_mentor_names or '').split('||') if x]:
        sid, name = line.split('=', 1)
        sql(f"UPDATE mentorship_sessions SET mentor_name={('NULL' if name == '' else chr(39) + name.replace(chr(39), chr(39) * 2) + chr(39))} WHERE session_id={sid}")
    sql(f"UPDATE users SET password_hash='{saved_pw.split('|')[0]}', must_change_password={saved_pw.split('|')[1]} WHERE id={STU_USER}")
    if saved_ls:
        sub, sem, uid = saved_ls.split(',')
        sql(f"UPDATE lecturer_subjects SET user_id={uid} WHERE subject_id={sub} AND semester_id={sem}")
    sql(f"DELETE FROM audit_logs WHERE id>{max_audit}")
    remove_sessions('sptadm')
finish()

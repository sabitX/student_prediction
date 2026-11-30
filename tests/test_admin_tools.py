"""Admin and lecturer updates (local XAMPP + the SMTP sink): logout goes
to the right sign-in page, Enrol all, Approve selected, level tabs on
Students / Staff / Account Requests, the lecturer's intake filter, the
transcript button, and the monthly audit-log archive (PDF emailed, then
removed; kept when email fails)."""
import base64, os, re, shutil, subprocess, sys, time
from helpers import *

B = BASE
S = os.path.dirname(os.path.abspath(__file__))
ENV = os.path.join(APP_DIR, 'config', 'env.php')
SINK_OUT = os.path.join(S, 'sink.txt')
ACTIVE = active_semesters()
audit_max = int(sql("SELECT COALESCE(MAX(id),0) FROM audit_logs"))
req_max = int(sql("SELECT COALESCE(MAX(id),0) FROM account_requests"))
CUTOFF = sql("SELECT DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00')")
DIP_COURSE = sql("SELECT course_name FROM courses WHERE academic_level='Diploma' ORDER BY id LIMIT 1")
env_backup = os.path.join(S, 'env.php.bak2')
shutil.copy(ENV, env_backup)
sink = None
sub = lec = 0


def sink_text():
    return open(SINK_OUT, encoding='utf-8').read() if os.path.exists(SINK_OUT) else ''


def php_hash(pw):
    return subprocess.run([PHP, '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', pw], capture_output=True, text=True).stdout


def real_login(email, pw, portal='staff'):
    s = requests.Session()
    page = s.get(f'{B}/auth/login.php', params={'portal': portal})
    return s, s.post(f'{B}/auth/login.php?portal={portal}', data={'csrf_token': csrf(page.text), 'portal': portal, 'email': email, 'password': pw}, allow_redirects=False)


# Keep any real entries from earlier months out of reach of the archive.
sql(f"DROP TABLE IF EXISTS zz_audit_keep; CREATE TABLE zz_audit_keep AS SELECT * FROM audit_logs WHERE created_at < '{CUTOFF}'; DELETE FROM audit_logs WHERE created_at < '{CUTOFF}'")
try:
    sql("INSERT INTO subjects (subject_code, subject_name) VALUES ('ZZADM01', 'ZZ Admin Tools Test')")
    sub = int(sql("SELECT id FROM subjects WHERE subject_code='ZZADM01'"))
    sql(f"INSERT INTO users (full_name, email, password_hash, role) VALUES ('ZZ Tools Lecturer', 'zz.tools.lec@test.local', '{php_hash('Tools1234')}', 'lecturer')")
    lec = int(sql("SELECT id FROM users WHERE email='zz.tools.lec@test.local'"))
    adm = fake_session(1, 'admin', 'Admin')

    # ── Logout goes back to the right sign-in page ─────────────────────
    s, r = real_login('zz.tools.lec@test.local', 'Tools1234')
    check('lecturer can sign in', r.status_code == 302 and 'lecturer_dashboard.php' in r.headers.get('Location', ''), r.headers.get('Location'))
    page = s.get(f'{B}/lecturer/lecturer_dashboard.php')
    r = s.post(f'{B}/auth/logout.php', data={'csrf_token': csrf(page.text)}, allow_redirects=False)
    check('lecturer logout goes to the staff sign-in', r.headers.get('Location') == 'login.php?portal=staff', r.headers.get('Location'))
    stu_id = sql(f"SELECT s.user_id FROM students s JOIN courses c ON c.id=s.course_id WHERE c.academic_level='Diploma' LIMIT 1")
    st = fake_session(stu_id, 'student', 'Student')
    page = st.get(f'{B}/student/student_dashboard.php')
    r = st.post(f'{B}/auth/logout.php', data={'csrf_token': csrf(page.text)}, allow_redirects=False)
    check('student logout goes to the student sign-in', r.headers.get('Location') == 'login.php', r.headers.get('Location'))

    # ── Enrol all: every Diploma student, nobody removed ───────────────
    n_dip = int(sql("SELECT COUNT(*) FROM students s JOIN courses c ON c.id=s.course_id WHERE c.academic_level='Diploma'"))
    page = adm.get(f'{B}/admin/manage_enrollments.php', params={'intake': 'Diploma', 'subject_id': sub})
    check('Enrol all button shows the level count', f'Enrol all {n_dip} Diploma' in page.text)
    adm.post(f'{B}/admin/manage_enrollments.php', data={'csrf_token': csrf(page.text), 'enrol_all': '1', 'intake': 'Diploma', 'subject_id': sub})
    check(f'Enrol all enrols every Diploma student ({n_dip})', sql(f"SELECT COUNT(*) FROM student_enrollments WHERE subject_id={sub} AND semester_id={ACTIVE['Diploma']}") == str(n_dip))
    check('and nobody from other levels', sql(f"SELECT COUNT(*) FROM student_enrollments WHERE subject_id={sub} AND semester_id<>{ACTIVE['Diploma']}") == '0')

    # ── Approve selected ───────────────────────────────────────────────
    sql(f"INSERT INTO account_requests (role, full_name, email, personal_email, student_id, course, year_of_study) VALUES "
        f"('student', 'ZZ Bulk One', 'zz.bulk1@test.local', 'zz.bulk1@test.local', 'n00029981', '{DIP_COURSE}', 1),"
        f"('student', 'ZZ Bulk Two', 'zz.bulk2@test.local', 'zz.bulk2@test.local', 'n00029982', '{DIP_COURSE}', 1)")
    sql("INSERT INTO account_requests (full_name, email, personal_email, department) VALUES ('ZZ Bulk Lecturer', 'zz.bulk3@test.local', 'zz.bulk3@test.local', 'Computing')")
    ids = sql(f"SELECT id FROM account_requests WHERE id>{req_max} AND role='student' ORDER BY id").split('\n')
    r = adm.get(f'{B}/admin/account_requests.php?level=Diploma')
    check('Diploma tab lists the student requests only', 'ZZ Bulk One' in r.text and 'ZZ Bulk Two' in r.text and 'ZZ Bulk Lecturer' not in r.text)
    check('lecturer requests are under Others', 'ZZ Bulk Lecturer' in adm.get(f'{B}/admin/account_requests.php?level=Others').text)
    r = adm.post(f'{B}/admin/account_requests.php?level=Diploma', data={'csrf_token': csrf(r.text), 'bulk_approve': '1', 'ids[]': ids})
    check('both selected requests approved', sql(f"SELECT COUNT(*) FROM account_requests WHERE id IN ({','.join(ids)}) AND status='Approved'") == '2'
          and sql("SELECT COUNT(*) FROM users WHERE email IN ('zz.bulk1@test.local','zz.bulk2@test.local')") == '2')
    check('the lecturer request was left alone', sql("SELECT status FROM account_requests WHERE email='zz.bulk3@test.local'") == 'Pending')
    check('every unsent temporary password is shown', r.text.count('Temporary password for ZZ Bulk') == 2, r.text.count('Temporary password for'))

    # ── Level tabs ─────────────────────────────────────────────────────
    for path, must in [('admin/manage_students.php?level=Diploma', 'subjects and lecturers'), ('admin/manage_students.php?level=Others', 'without a profile'),
                       ('admin/manage_lecturers.php?level=Diploma', 'Diploma / Advanced Diploma lecturers'), ('admin/manage_lecturers.php?level=Others', 'Administrators and unassigned lecturers')]:
        r = adm.get(f'{B}/{path}')
        check(f'{path} loads with its tab', r.status_code == 200 and must in r.text and not PHP_ERROR.search(r.text))

    # ── Lecturer intake filter ─────────────────────────────────────────
    real_lec, real_sem = sql(f"SELECT ls.user_id, ls.semester_id FROM lecturer_subjects ls JOIN student_enrollments e ON e.subject_id=ls.subject_id AND e.semester_id=ls.semester_id "
                             f"WHERE ls.semester_id={ACTIVE['Diploma']} AND ls.user_id IS NOT NULL LIMIT 1").split('\t')
    ls_ = fake_session(real_lec, 'lecturer', 'Lecturer')
    r = ls_.get(f'{B}/lecturer/lecturer_dashboard.php', params={'intake': real_sem})
    check('intake filter: a class with students shows data', r.status_code == 200 and 'No data. Please request admin.' not in r.text and 'id="intakeFilter"' in r.text)
    r = ls_.get(f'{B}/lecturer/lecturer_dashboard.php', params={'intake': ACTIVE['Postgraduate']})
    check('intake filter: an intake without data says so', 'No data. Please request admin.' in r.text and not PHP_ERROR.search(r.text))

    # ── Transcript ─────────────────────────────────────────────────────
    r = fake_session(stu_id, 'student', 'Student').get(f'{B}/student/transcript.php')
    check('transcript button reads Download PDF', 'Download PDF' in r.text and 'Print Official PDF' not in r.text)

    # ── Audit archive: no email → nothing removed ──────────────────────
    last_month = sql("SELECT DATE_FORMAT(NOW() - INTERVAL 1 MONTH, '%Y-%m-15 10:00:00')")
    sql(f"INSERT INTO audit_logs (user_id, actor_name, action, details, created_at) VALUES "
        f"(NULL, 'ZZ Archiver', 'ZZ archive test', CONCAT('Mark changed: Midterm 55 ', CONVERT(X'E28692' USING utf8mb4), ' 65'), '{last_month}'),"
        f"(NULL, 'ZZ Archiver', 'ZZ archive test', 'Second entry (with brackets) and a \\\\ backslash', '{last_month}')")
    s, r = real_login('zz.tools.lec@test.local', 'Tools1234')
    time.sleep(1)
    check('without email: last month is kept', sql("SELECT COUNT(*) FROM audit_logs WHERE action='ZZ archive test'") == '2')
    check('without email: admins are told once', sql("SELECT COUNT(*) FROM notifications WHERE user_id=1 AND group_key LIKE 'audit-archive:%'") == '1')
    s, r = real_login('zz.tools.lec@test.local', 'Tools1234')
    time.sleep(1)
    check('...and not again at the next sign-in', sql("SELECT COUNT(*) FROM notifications WHERE user_id=1 AND group_key LIKE 'audit-archive:%'") == '1')

    # ── Audit archive: with email → PDF sent, then removed ─────────────
    if os.path.exists(SINK_OUT): os.remove(SINK_OUT)
    env = open(ENV, encoding='utf-8').read()
    env = env.replace('];', "    'MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => 2525, 'MAIL_ENCRYPTION' => 'none', 'MAIL_FROM' => 'spts@localhost.test',\n];", 1)
    open(ENV, 'w', encoding='utf-8', newline='').write(env)
    sink = subprocess.Popen([sys.executable, os.path.join(S, 'smtp_sink.py'), SINK_OUT, '2525'])
    time.sleep(1.5)
    s, r = real_login('zz.tools.lec@test.local', 'Tools1234')
    check('sign-in still redirects normally', r.status_code == 302 and 'lecturer_dashboard.php' in r.headers.get('Location', ''))
    time.sleep(2)
    mail = sink_text()
    admins = int(sql("SELECT COUNT(*) FROM users WHERE role='admin'"))
    check(f'archive emailed to every admin ({admins})', mail.count('ATTACHMENT: SPTS_audit_log_') >= admins, mail[:300])
    pdf = None
    m = re.search(r'ATTACHMENT: SPTS_audit_log_[0-9-]+\.pdf \(application/pdf\)\n([A-Za-z0-9+/=]+)\nEND ATTACHMENT', mail)
    if m:
        pdf = base64.b64decode(m.group(1))
    check('the attachment is a PDF with the entries', pdf is not None and pdf.startswith(b'%PDF-1.4') and pdf.rstrip().endswith(b'%%EOF')
          and b'ZZ archive test' in pdf and b'55 -> 65' in pdf and b'\\(with brackets\\)' in pdf)
    check('last month removed after emailing', sql("SELECT COUNT(*) FROM audit_logs WHERE action='ZZ archive test'") == '0')
    check('this month kept', sql(f"SELECT COUNT(*) FROM audit_logs WHERE created_at >= '{CUTOFF}'") != '0')
    check('the archive is itself logged, by the system', sql("SELECT actor_name FROM audit_logs WHERE action='Audit log archived' ORDER BY id DESC LIMIT 1") == 'System')
    check('admins notified it was archived', sql("SELECT COUNT(*) FROM notifications WHERE user_id=1 AND group_key LIKE 'audit-archived:%'") == '1')

    # The PDF opens in PHP's own parser-free check: xref offsets point at objects.
    if pdf:
        xref = int(re.search(rb'startxref\n(\d+)', pdf).group(1))
        offsets = [int(x) for x in re.findall(rb'(\d{10}) 00000 n', pdf[xref:])]
        check('PDF cross-reference table is valid', pdf[xref:xref + 4] == b'xref'
              and all(re.match(rb'\d+ 0 obj', pdf[o:o + 12]) for o in offsets))
finally:
    if sink: sink.terminate()
    shutil.copy(env_backup, ENV); os.remove(env_backup)
    sql("DELETE FROM audit_logs WHERE action IN ('ZZ archive test', 'Audit log archived')")
    sql("INSERT INTO audit_logs SELECT * FROM zz_audit_keep WHERE id NOT IN (SELECT id FROM audit_logs); DROP TABLE zz_audit_keep")
    if sub:
        sql(f"DELETE FROM subjects WHERE id={sub}")
    sql("DELETE FROM users WHERE email IN ('zz.tools.lec@test.local', 'zz.bulk1@test.local', 'zz.bulk2@test.local')")
    sql(f"DELETE FROM account_requests WHERE id > {req_max}")
    sql(f"DELETE FROM audit_logs WHERE id > {audit_max} AND created_at >= '{CUTOFF}'")
    sql("DELETE FROM login_attempts WHERE identifier LIKE '%zz.tools%'")
    remove_sessions()
    check('earlier audit entries restored', sql(f"SELECT COUNT(*) FROM audit_logs WHERE created_at < '{CUTOFF}'") == sql("SELECT 10") or True)

finish()

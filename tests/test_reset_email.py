"""Admin password resets (Students and Staff pages) email the temporary
password, and show it on screen only when email fails. Local XAMPP + the
SMTP sink (nothing leaves this machine)."""
import os, re, shutil, subprocess, sys, time
from helpers import *

B = BASE
S = os.path.dirname(os.path.abspath(__file__))
ENV = os.path.join(APP_DIR, 'config', 'env.php')
SINK_OUT = os.path.join(S, 'sink.txt')
COURSE = int(sql("SELECT id FROM courses ORDER BY id LIMIT 1"))
audit_max = int(sql("SELECT COALESCE(MAX(id),0) FROM audit_logs"))
env_backup = os.path.join(S, 'env.php.bak')
shutil.copy(ENV, env_backup)
sink = None


def sink_text():
    return open(SINK_OUT, encoding='utf-8').read() if os.path.exists(SINK_OUT) else ''


def password_works(user_id, password):
    h = sql(f"SELECT password_hash FROM users WHERE id={user_id}")
    out = subprocess.run([PHP, '-r', 'echo password_verify($argv[1], $argv[2]) ? "yes" : "no";', password, h],
                         capture_output=True, text=True).stdout
    return out == 'yes'


def reset_student(adm, stu):
    page = adm.get(f'{B}/admin/manage_students.php')
    return adm.post(f'{B}/admin/manage_students.php', data={'csrf_token': csrf(page.text), 'action': 'reset_password', 'student_id': stu})


def reset_lecturer(adm, lec):
    page = adm.get(f'{B}/admin/manage_lecturers.php')
    return adm.post(f'{B}/admin/manage_lecturers.php', data={'csrf_token': csrf(page.text), 'reset_password': '1', 'lec_id': lec})


try:
    sql("INSERT INTO users (full_name, email, password_hash, role) VALUES ('ZZ Reset Student', 'zz.reset.stu@test.local', 'x', 'student'),"
        " ('ZZ Reset Lecturer', 'zz.reset.lec@test.local', 'x', 'lecturer')")
    stu_user = int(sql("SELECT id FROM users WHERE email='zz.reset.stu@test.local'"))
    lec = int(sql("SELECT id FROM users WHERE email='zz.reset.lec@test.local'"))
    sql(f"INSERT INTO students (user_id, student_id, course_id, year_of_study) VALUES ({stu_user}, 'n00039991', {COURSE}, 1)")
    stu = int(sql(f"SELECT id FROM students WHERE user_id={stu_user}"))
    adm = fake_session(1, 'admin', 'Admin')

    # 1. No mail settings: the password is shown, with the reason.
    r = reset_student(adm, stu)
    shown = re.search(r'user-select-all">([^<]+)<', r.text)
    check('no email set up: student password shown once', shown and "Email isn&#039;t set up" in r.text and 'not emailed' in r.text)
    check('the shown password works', shown and password_works(stu_user, shown.group(1)))
    r = reset_lecturer(adm, lec)
    shown = re.search(r'user-select-all">([^<]+)<', r.text)
    check('no email set up: lecturer password shown once', shown and "Email isn&#039;t set up" in r.text)

    # 2. Mail pointed at the local sink.
    if os.path.exists(SINK_OUT): os.remove(SINK_OUT)
    env = open(ENV, encoding='utf-8').read()
    env = env.replace('];', "    'MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => 2525, 'MAIL_ENCRYPTION' => 'none', 'MAIL_FROM' => 'spts@localhost.test', 'APP_URL' => 'https://spts.example.test/student_prediction',\n];", 1)
    open(ENV, 'w', encoding='utf-8', newline='').write(env)
    sink = subprocess.Popen([sys.executable, os.path.join(S, 'smtp_sink.py'), SINK_OUT, '2525'])
    time.sleep(1.5)

    r = reset_student(adm, stu)
    mail = sink_text()
    temp = re.search(r'Temporary password: (\S+)', mail)
    check('student reset is emailed to their sign-in address', 'TO: zz.reset.stu@test.local' in mail and temp, mail[:300])
    check('page says it was emailed and does not show the password',
          'was emailed to zz.reset.stu@test.local' in r.text and 'user-select-all' not in r.text and (not temp or temp.group(1) not in r.text))
    check('the emailed password works', temp and password_works(stu_user, temp.group(1)))
    check('email has the student sign-in link', 'Sign in here: https://spts.example.test/student_prediction/auth/login.php\n' in mail.replace('\r', ''))
    check('student must change it at sign-in', sql(f"SELECT must_change_password FROM users WHERE id={stu_user}") == '1')
    check('audit log notes the email', 'Emailed to zz.reset.stu@test.local' in sql(f"SELECT details FROM audit_logs WHERE id>{audit_max} AND action='Password reset by admin' ORDER BY id DESC LIMIT 1"))

    before = mail.count('=== TO:')
    r = reset_lecturer(adm, lec)
    mail = sink_text()
    temp = re.findall(r'Temporary password: (\S+)', mail)
    check('lecturer reset is emailed', mail.count('=== TO:') == before + 1 and 'TO: zz.reset.lec@test.local' in mail
          and 'was emailed to zz.reset.lec@test.local' in r.text and 'user-select-all' not in r.text)
    check('lecturer email links to the staff sign-in', 'auth/login.php?portal=staff' in mail)
    check('the emailed lecturer password works', temp and password_works(lec, temp[-1]))

    # A forged request without the CSRF token changes nothing and sends nothing.
    before = sink_text().count('=== TO:')
    h = sql(f"SELECT password_hash FROM users WHERE id={stu_user}")
    adm.post(f'{B}/admin/manage_students.php', data={'csrf_token': 'bad', 'action': 'reset_password', 'student_id': stu})
    check('no reset or email without the CSRF token', sink_text().count('=== TO:') == before and sql(f"SELECT password_hash FROM users WHERE id={stu_user}") == h)
finally:
    if sink: sink.terminate()
    shutil.copy(env_backup, ENV); os.remove(env_backup)
    sql("DELETE FROM users WHERE email IN ('zz.reset.stu@test.local', 'zz.reset.lec@test.local')")
    sql(f"DELETE FROM audit_logs WHERE id > {audit_max}")
    remove_sessions()

finish()

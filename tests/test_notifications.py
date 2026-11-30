"""Notification bell (migration 018): the right people are notified when
things happen, the bell's API only touches the user's own notifications,
and its background check doesn't keep an idle session alive (local XAMPP)."""
import datetime, json, re, time
from helpers import *

B = BASE
API = f'{B}/notifications/api.php'

ACTIVE = active_semesters()
SEM = ACTIVE["Diploma"]   # the intake with the test data (migration 019: one per level)
COURSE = int(sql("SELECT id FROM courses ORDER BY id LIMIT 1"))
audit_max = int(sql("SELECT COALESCE(MAX(id),0) FROM audit_logs"))
support_max = int(sql("SELECT COALESCE(MAX(id),0) FROM support_requests"))
sub = lec = stu_user = stu = 0


def notes(user_id, extra=''):
    """[(type, title, body, is_read)] for a user, newest first."""
    out = sql(f"SELECT type, title, IFNULL(body,''), is_read FROM notifications WHERE user_id={user_id} {extra} ORDER BY id DESC")
    return [tuple(line.split('\t')) for line in out.splitlines()] if out else []


def api_get(s, **params):
    r = s.get(API, params=params)
    return r, (r.json() if 'application/json' in r.headers.get('content-type', '') else None)


def api_post(s, token, **data):
    r = s.post(API, data=dict(data, csrf_token=token))
    return r, (r.json() if 'application/json' in r.headers.get('content-type', '') else None)


def session_last_activity(sid):
    with open(os.path.join(SESSIONS, 'sess_' + sid), encoding='utf-8') as f:
        m = re.search(r'last_activity\|i:(\d+);', f.read())
    return int(m.group(1)) if m else None


try:
    sql("INSERT INTO subjects (subject_code, subject_name) VALUES ('ZZNOTE01', 'ZZ Notification Test')")
    sub = int(sql("SELECT id FROM subjects WHERE subject_code='ZZNOTE01'"))
    sql("INSERT INTO users (full_name, email, password_hash, role) VALUES ('ZZ Notif Lecturer', 'zz.notif.lec@test.local', 'x', 'lecturer')")
    lec = int(sql("SELECT id FROM users WHERE email='zz.notif.lec@test.local'"))
    sql("INSERT INTO users (full_name, email, password_hash, role) VALUES ('ZZ Notif Student', 'zz.notif.stu@test.local', 'x', 'student')")
    stu_user = int(sql("SELECT id FROM users WHERE email='zz.notif.stu@test.local'"))
    sql(f"INSERT INTO students (user_id, student_id, course_id, year_of_study) VALUES ({stu_user}, 'n00039990', {COURSE}, 1)")
    stu = int(sql(f"SELECT id FROM students WHERE user_id={stu_user}"))

    adm = fake_session(1, 'admin', 'Admin')
    lect = fake_session(lec, 'lecturer', 'ZZ Notif Lecturer')
    st = fake_session(stu_user, 'student', 'ZZ Notif Student')

    # ── The bell is on every role's pages ──────────────────────────────
    for who, s, page in [('admin', adm, 'admin/admin_dashboard.php'), ('lecturer', lect, 'lecturer/lecturer_dashboard.php'),
                         ('student', st, 'student/student_dashboard.php')]:
        r = s.get(f'{B}/{page}')
        check(f'{who} dashboard shows the bell', r.status_code == 200 and 'data-notif' in r.text
              and 'notifications.js' in r.text and not PHP_ERROR.search(r.text), r.status_code)

    r, j = api_get(requests.Session(), action='count')
    check('signed-out API call gets 401 JSON, not the login page', r.status_code == 401 and j == {'error': 'signed_out'}, r.status_code)

    # ── Admin assigns the lecturer → lecturer notified ─────────────────
    page = adm.get(f'{B}/admin/manage_subjects.php')
    adm.post(f'{B}/admin/manage_subjects.php', data={'csrf_token': csrf(page.text), 'edit_subject': '1', 'edit_id': sub,
             'edit_name': 'ZZ Notification Test', 'edit_credit_hours': '3', 'edit_lecturer_id': lec})
    n = notes(lec)
    check('lecturer told about the new subject', n and n[0][0] == 'teaching' and 'ZZNOTE01' in n[0][1], n)

    # ── Admin enrols the student → student + lecturer notified ─────────
    page = adm.get(f'{B}/admin/manage_enrollments.php', params={'subject_id': sub})
    adm.post(f'{B}/admin/manage_enrollments.php', data={'csrf_token': csrf(page.text), 'save_enrolments': '1', 'subject_id': sub,
             'shown[]': [stu], 'students[]': [stu]})
    n = notes(stu_user)
    check('student told about the enrolment', n and n[0][0] == 'enrolment' and 'Enrolled in ZZNOTE01' == n[0][1], n)
    check('lecturer told the class list changed', any(t == 'enrolment' and 'Class list changed' in title for t, title, *_ in notes(lec)))

    # ── Lecturer saves marks twice → one (replaced) notification ───────
    for midterm in ('55', '65'):
        page = lect.get(f'{B}/lecturer/enter_marks.php', params={'subject_id': sub})
        lect.post(f'{B}/actions/save_marks.php', data={'csrf_token': csrf(page.text), 'save_all': '1', 'subject_id': sub,
                  f'assignment_{stu}': '70', f'midterm_{stu}': midterm, f'final_exam_{stu}': '', f'attendance_{stu}': '90'})
    marks = [x for x in notes(stu_user) if x[0] == 'marks']
    check('marks saved twice give one unread notification', len(marks) == 1 and marks[0][3] == '0', marks)
    check('it shows the marks as they now stand', marks and 'Midterm 65' in marks[0][2] and 'Final Exam —' in marks[0][2], marks)

    # ── Mentoring: book → lecturer; approve → student ──────────────────
    when = (datetime.datetime.now() + datetime.timedelta(days=3)).replace(hour=10, minute=0).strftime('%Y-%m-%dT%H:%M')
    page = st.get(f'{B}/student/mentorship.php')
    st.post(f'{B}/student/mentorship.php', data={'csrf_token': csrf(page.text), 'book_session': '1', 'mentor_id': lec,
            'subject_id': sub, 'session_date': when, 'meeting_notes': 'Help with <b>midterm</b>'})
    sid = sql(f"SELECT session_id FROM mentorship_sessions WHERE mentee_id={stu} AND mentor_id={lec}")
    n = notes(lec)
    check('lecturer told about the mentoring request', sid and n[0][0] == 'mentoring' and 'New mentoring request' in n[0][1], n[:1])
    page = lect.get(f'{B}/lecturer/lecturer_dashboard.php')
    lect.post(f'{B}/lecturer/lecturer_dashboard.php', data={'csrf_token': csrf(page.text), 'session_action': 'approve', 'sid': sid})
    n = notes(stu_user)
    check('student told the session was approved', n and n[0][0] == 'mentoring' and 'approved' in n[0][1], n[:1])

    # ── Support: student asks → admins; admin answers → student ────────
    page = st.get(f'{B}/student/contact_admin.php')
    st.post(f'{B}/student/contact_admin.php', data={'csrf_token': csrf(page.text), 'category': 'other', 'message': 'ZZ notif test question'})
    ref = sql(f"SELECT reference_no FROM support_requests WHERE id>{support_max} AND user_id={stu_user}")
    admin_n = notes(1, f"AND group_key='support:{ref}'")
    check('admins told about the support request', ref and admin_n and admin_n[0][3] == '0', admin_n)
    page = adm.get(f'{B}/admin/support_requests.php')
    req_id = sql(f"SELECT id FROM support_requests WHERE reference_no='{ref}'")
    adm.post(f'{B}/admin/support_requests.php', data={'csrf_token': csrf(page.text), 'request_id': req_id, 'update_status': '1',
             'status': 'In Progress', 'admin_note': 'Looking into it'})
    check("admins' alert marked read once it's picked up", notes(1, f"AND group_key='support:{ref}'")[0][3] == '1')
    n = notes(stu_user)
    check('student told about the reply', n and n[0][0] == 'support' and 'In Progress' in n[0][1] and 'Looking into it' in n[0][2], n[:1])

    # ── The API: list, read / unread / delete, read all ────────────────
    token = csrf(st.get(f'{B}/student/student_dashboard.php').text)
    r, j = api_get(st, action='list')
    check('API lists the student\'s notifications', r.status_code == 200 and j and len(j['items']) == len(notes(stu_user))
          and j['unread'] == len([x for x in notes(stu_user) if x[3] == '0']), j)
    first = j['items'][0]['id']
    check('items link inside the app only', all(i['link'] is None or re.match(r'^(student|auth)/', i['link']) for i in j['items']))

    r, j = api_post(st, token, action='read', id=first)
    check('mark one read', j and j['ok'] and sql(f"SELECT is_read FROM notifications WHERE id={first}") == '1', j)
    r, j = api_post(st, token, action='unread', id=first)
    check('mark it unread again', j and sql(f"SELECT is_read FROM notifications WHERE id={first}") == '0')
    r, j = api_get(st, action='list', filter='unread')
    check('unread filter only returns unread', j and all(not i['is_read'] for i in j['items']) and len(j['items']) == j['unread'])

    r, j = api_post(st, '', action='read_all')
    check('a change without the CSRF token is refused', r.status_code == 403 and sql(f"SELECT COUNT(*) FROM notifications WHERE user_id={stu_user} AND is_read=0") != '0')

    lec_token = csrf(lect.get(f'{B}/lecturer/lecturer_dashboard.php').text)
    api_post(lect, lec_token, action='delete', id=first)
    check("another user can't delete someone else's notification", sql(f"SELECT COUNT(*) FROM notifications WHERE id={first}") == '1')

    r, j = api_post(st, token, action='read_all')
    check('mark all as read', j and j['unread'] == 0 and sql(f"SELECT COUNT(*) FROM notifications WHERE user_id={stu_user} AND is_read=0") == '0')
    r, j = api_post(st, token, action='delete', id=first)
    check('remove one', j and sql(f"SELECT COUNT(*) FROM notifications WHERE id={first}") == '0')

    r, j = api_get(st, action='count')
    newest = j['latest_id']
    notify_sql = (f"INSERT INTO notifications (user_id, type, title, body, link) VALUES "
                  f"({stu_user}, 'system', '<b>ZZ escaped</b>', 'x', 'student/predict.php')")
    sql(notify_sql)
    r, j = api_get(st, action='list', after=newest)
    check("'after' returns only newer ones (what the toast shows)", j and [i['title'] for i in j['items']] == ['<b>ZZ escaped</b>'], j)

    # ── Full list page ─────────────────────────────────────────────────
    r = st.get(f'{B}/notifications/index.php')
    check('All notifications page loads', r.status_code == 200 and not PHP_ERROR.search(r.text) and 'notif-page-list' in r.text, r.status_code)
    check('titles are escaped on the page', '&lt;b&gt;ZZ escaped&lt;/b&gt;' in r.text and '<b>ZZ escaped</b>' not in r.text)
    nid = sql(f"SELECT id FROM notifications WHERE user_id={stu_user} AND title='<b>ZZ escaped</b>'")
    r = st.get(f'{B}/notifications/index.php', params={'open': nid}, allow_redirects=False)
    check('opening one marks it read and goes to its page', r.status_code == 302 and r.headers['Location'].endswith('student/predict.php')
          and sql(f"SELECT is_read FROM notifications WHERE id={nid}") == '1', r.headers.get('Location'))
    page = st.get(f'{B}/notifications/index.php')
    st.post(f'{B}/notifications/index.php', data={'csrf_token': csrf(page.text), 'action': 'clear_read'})
    check('Clear read removes read ones only', sql(f"SELECT COUNT(*) FROM notifications WHERE user_id={stu_user} AND is_read=1") == '0')
    r = lect.get(f'{B}/notifications/index.php')
    check('the page works for lecturers too', r.status_code == 200 and not PHP_ERROR.search(r.text) and 'ZZ escaped' not in r.text)

    # ── The background check doesn't keep an idle session alive ────────
    sid_name = f'spttest{stu_user}student'
    code = ('ini_set("session.save_path", $argv[2]); session_id($argv[1]); session_start();'
            '$_SESSION["last_activity"] = time() - 600; session_write_close();')
    subprocess.run([PHP, '-r', code, sid_name, SESSIONS], check=True)
    before = session_last_activity(sid_name)
    api_get(st, action='count')
    check('count (the 30-second poll) leaves last activity alone', session_last_activity(sid_name) == before, (before, session_last_activity(sid_name)))
    api_get(st, action='list')
    check('opening the list does count as activity', session_last_activity(sid_name) > before)
finally:
    if sub:
        sql(f"DELETE FROM subjects WHERE id={sub}")
    sql("DELETE FROM users WHERE email IN ('zz.notif.lec@test.local', 'zz.notif.stu@test.local')")
    sql(f"DELETE FROM support_requests WHERE id > {support_max}")
    sql(f"DELETE FROM audit_logs WHERE id > {audit_max}")
    sql("DELETE FROM login_attempts WHERE identifier LIKE '%zz.notif%'")
    remove_sessions()

finish()

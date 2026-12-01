"""Student features (migration 021): subject page, What-If grade targets, marks emails,
session notes and feedback, My Details, subject announcements.

Uses the local SMTP sink for email (nothing leaves this machine) and puts every
row it touches back the way it was."""
import io, json, os, re, shutil, subprocess, sys, time
from helpers import *

B = BASE
S = os.path.dirname(os.path.abspath(__file__))
ENV = os.path.join(APP_DIR, 'config', 'env.php')
SINK_OUT = os.path.join(S, 'sink_features.txt')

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

# A class with a marked student: the student, their enrolment, its lecturer.
SEM = active_semesters()['Diploma']
ENR, STU, STU_USER, SUB, LEC = sql(
    f"SELECT e.id, s.id, s.user_id, e.subject_id, ls.user_id FROM student_enrollments e JOIN students s ON s.id=e.student_id "
    f"JOIN performance p ON p.enrollment_id=e.id JOIN lecturer_subjects ls ON ls.subject_id=e.subject_id AND ls.semester_id=e.semester_id "
    f"WHERE e.semester_id={SEM} AND p.assignment IS NOT NULL AND p.midterm IS NOT NULL AND p.attendance IS NOT NULL AND p.final_exam IS NOT NULL "
    f"ORDER BY s.id LIMIT 1").split('\t')
SUB_CODE = sql(f"SELECT subject_code FROM subjects WHERE id={SUB}")
STU_CODE, STU_EMAIL, STU_NAME = sql(f"SELECT s.student_id, u.email, u.full_name FROM students s JOIN users u ON u.id=s.user_id WHERE s.id={STU}").split('\t')
OTHER_LEC = sql(f"SELECT id FROM users WHERE role='lecturer' AND id<>{LEC} AND id NOT IN (SELECT user_id FROM lecturer_subjects WHERE subject_id={SUB} AND semester_id={SEM} AND user_id IS NOT NULL) LIMIT 1")
NOT_MINE = sql(f"SELECT id FROM subjects WHERE id NOT IN (SELECT subject_id FROM student_enrollments WHERE student_id={STU}) LIMIT 1")
ADMIN = sql("SELECT id FROM users WHERE role='admin' LIMIT 1")

saved_marks = sql(f"SELECT CONCAT_WS(',', COALESCE(assignment,'NULL'), COALESCE(midterm,'NULL'), COALESCE(final_exam,'NULL'), COALESCE(attendance,'NULL')) FROM performance WHERE enrollment_id={ENR}")
saved_student = sql(f"SELECT CONCAT_WS('|', COALESCE(phone,''), COALESCE(personal_email,''), email_marks, COALESCE(contact_updated_at,'')) FROM students WHERE id={STU}")
max_ann = int(sql("SELECT COALESCE(MAX(id),0) FROM subject_announcements"))
max_ms = int(sql("SELECT COALESCE(MAX(session_id),0) FROM mentorship_sessions"))
max_audit = int(sql("SELECT COALESCE(MAX(id),0) FROM audit_logs"))
start_predictions = sql("SELECT * FROM predictions ORDER BY 1,2,3")
env_backup = os.path.join(S, 'env.php.features.bak')
shutil.copy(ENV, env_backup)
sink = None

stu = fake_session(STU_USER, 'student', STU_NAME)
lec = fake_session(LEC, 'lecturer', sql(f"SELECT full_name FROM users WHERE id={LEC}"))
other = fake_session(OTHER_LEC, 'lecturer', 'Other Lecturer')
adm = fake_session(ADMIN, 'admin', 'Admin')

try:
    # ── C1 Subject page ──────────────────────────────────────────────────
    r = stu.get(f'{B}/student/subject.php?id={SUB}')
    no_php_error('subject page opens', r)
    check('subject page: finished subject shows final result', 'Final result' in r.text and SUB_CODE in r.text and 'My marks' in r.text)
    r = stu.get(f'{B}/student/subject.php?id={NOT_MINE}', allow_redirects=False)
    check("subject page: someone else's subject is refused", r.status_code == 302 and 'student_dashboard.php' in r.headers.get('Location', ''))
    r = stu.get(f'{B}/student/subject.php?id=abc', allow_redirects=False)
    check('subject page: bad id is refused', r.status_code == 302)
    r = lec.get(f'{B}/student/subject.php?id={SUB}', allow_redirects=False)
    check('subject page: lecturers are sent away', r.status_code == 302)

    # Final exam not marked yet: what's still to come and the targets.
    sql(f"UPDATE performance SET final_exam=NULL WHERE enrollment_id={ENR}")
    a, m, f, t = [float(x) for x in saved_marks.split(',')]
    w = [float(x) for x in sql(f"SELECT COALESCE(weight_assignment,20), COALESCE(weight_midterm,30), COALESCE(weight_final_exam,40), COALESCE(weight_attendance,10) FROM subjects sub LEFT JOIN assessment_weights aw ON aw.subject_id=sub.id AND aw.semester_id={SEM} WHERE sub.id={SUB}").split('\t')]
    points = a * w[0] / 100 + m * w[1] / 100 + t * w[3] / 100
    r = stu.get(f'{B}/student/subject.php?id={SUB}')
    no_php_error('subject page opens before the final', r)
    check('subject page: still to come + targets', 'Still to come' in r.text and 'Final exam needed for each grade' in r.text and 'Pass mark' in r.text)
    import math
    need_pass = (60 - points) / (w[2] / 100)
    if need_pass <= 0:
        expected = 'Already reached'
    elif need_pass > 100:
        expected = 'Out of reach'
    else:
        expected = (('%.1f' % (math.ceil(round(need_pass * 10, 6)) / 10)).rstrip('0').rstrip('.')) + '%'
    row = re.search(r'is-pass-mark.*?</tr>', r.text, re.S)
    check('subject page: pass-mark target is right', row and expected in row.group(0), (expected, row.group(0)[-200:] if row else None))

    # ── B5 What-If ───────────────────────────────────────────────────────
    r = stu.get(f'{B}/student/predict.php?get_marks=1&subject_id={SUB}')
    data = r.json()
    check('What-If data has credit hours', data.get('credits') == float(sql(f"SELECT credit_hours FROM subjects WHERE id={SUB}")), data)
    check('What-If data: unfinished subject has no official score', data.get('official_score') is None)
    r = stu.get(f'{B}/student/predict.php?subject={SUB}')
    no_php_error('What-If opens with a subject', r)
    check('What-If page has the grade scale and targets table', 'const GRADE_SCALE = [[90,"A+",4' in r.text and 'id="targets-body"' in r.text and 'id="grade-effect"' in r.text)
    sql(f"UPDATE performance SET final_exam={f} WHERE enrollment_id={ENR}")
    data = stu.get(f'{B}/student/predict.php?get_marks=1&subject_id={SUB}').json()
    check('What-If data: finished subject has its exact score', data.get('official_score') is not None and data.get('official_status'))

    # ── C7 Announcements ─────────────────────────────────────────────────
    r = lec.get(f'{B}/lecturer/announcements.php')
    no_php_error('lecturer announcements page opens', r)
    cls = f'{SUB}-{SEM}'
    check('class is offered', f'value="{cls}"' in r.text)
    r = lec.post(f'{B}/lecturer/announcements.php', data={'csrf_token': csrf(r.text), 'post_announcement': '1', 'class': cls,
                 'title': 'Midterm moved <script>x</script>', 'body': 'Now on Friday.\nBring your card.'})
    ann = sql(f"SELECT id FROM subject_announcements WHERE id>{max_ann} AND subject_id={SUB}")
    check('announcement posted', ann != '' and 'Announcement posted to' in r.text, r.text[:300])
    enrolled = int(sql(f"SELECT COUNT(*) FROM student_enrollments WHERE subject_id={SUB} AND semester_id={SEM}"))
    check('every student in the class is notified', sql(f"SELECT COUNT(*) FROM notifications WHERE group_key='ann:{ann}' AND type='announcement'") == str(enrolled))
    check('announcement audited', sql(f"SELECT COUNT(*) FROM audit_logs WHERE id>{max_audit} AND action='Announcement posted'") == '1')
    r = stu.get(f'{B}/student/student_dashboard.php')
    no_php_error('student dashboard opens', r)
    check('dashboard shows the announcement, escaped', 'Midterm moved &lt;script&gt;' in r.text and '<script>x</script>' not in r.text)
    check('dashboard links subjects to their page', f'subject.php?id={SUB}' in r.text)
    r = stu.get(f'{B}/student/subject.php?id={SUB}')
    check('subject page shows the announcement with line breaks', 'Now on Friday.<br />' in r.text and 'id="announcements"' in r.text)
    r = stu.get(f'{B}/notifications/index.php?type=announcement')
    no_php_error('notifications list filters announcements', r)

    tok = csrf(lec.get(f'{B}/lecturer/announcements.php').text)
    r = lec.post(f'{B}/lecturer/announcements.php', data={'csrf_token': tok, 'post_announcement': '1', 'class': cls, 'title': '', 'body': 'x'})
    check('empty title refused', 'Write a title and a message.' in r.text and sql(f"SELECT COUNT(*) FROM subject_announcements WHERE id>{max_ann}") == '1')
    r = lec.post(f'{B}/lecturer/announcements.php', data={'csrf_token': tok, 'post_announcement': '1', 'class': cls, 'title': 'T', 'body': 'x' * 1001})
    check('overlong message refused', 'at most 1000 characters' in r.text)
    r = lec.post(f'{B}/lecturer/announcements.php', data={'csrf_token': 'bad', 'post_announcement': '1', 'class': cls, 'title': 'T', 'body': 'B'})
    check('bad CSRF refused', sql(f"SELECT COUNT(*) FROM subject_announcements WHERE id>{max_ann}") == '1')
    otok = csrf(other.get(f'{B}/lecturer/announcements.php').text)
    r = other.post(f'{B}/lecturer/announcements.php', data={'csrf_token': otok, 'post_announcement': '1', 'class': cls, 'title': 'T', 'body': 'B'})
    check("another lecturer can't post to the class", 'Choose one of the classes you teach' in r.text and sql(f"SELECT COUNT(*) FROM subject_announcements WHERE id>{max_ann}") == '1')
    r = other.post(f'{B}/lecturer/announcements.php', data={'csrf_token': otok, 'delete_announcement': '1', 'announcement_id': ann})
    check("another lecturer can't delete it", 'in one of your current classes' in r.text and sql(f"SELECT COUNT(*) FROM subject_announcements WHERE id={ann}") == '1')
    r = lec.post(f'{B}/lecturer/announcements.php', data={'csrf_token': tok, 'edit_announcement': '1', 'announcement_id': ann, 'title': 'Midterm moved to Friday', 'body': 'Lab 3, 9 AM.'})
    check('announcement edited', 'Announcement updated.' in r.text and sql(f"SELECT CONCAT(title, '|', updated_at IS NOT NULL) FROM subject_announcements WHERE id={ann}") == 'Midterm moved to Friday|1')
    check('student sees it marked edited', 'edited' in stu.get(f'{B}/student/subject.php?id={SUB}').text)
    sql(f"UPDATE notifications SET is_read=1 WHERE group_key='ann:{ann}' AND user_id={STU_USER}")
    r = lec.post(f'{B}/lecturer/announcements.php', data={'csrf_token': tok, 'delete_announcement': '1', 'announcement_id': ann})
    check('announcement deleted', 'Announcement deleted.' in r.text and sql(f"SELECT COUNT(*) FROM subject_announcements WHERE id={ann}") == '0')
    check('unread notifications about it removed, read ones kept',
          sql(f"SELECT COUNT(*) FROM notifications WHERE group_key='ann:{ann}' AND is_read=0") == '0'
          and sql(f"SELECT COUNT(*) FROM notifications WHERE group_key='ann:{ann}' AND user_id={STU_USER}") == '1')
    r = stu.get(f'{B}/lecturer/announcements.php', allow_redirects=False)
    check('students cannot open the lecturer page', r.status_code == 302)

    # ── C6 My Details ────────────────────────────────────────────────────
    r = stu.get(f'{B}/student/profile.php')
    no_php_error('My Details opens', r)
    check('My Details shows the record read-only', STU_CODE in r.text and STU_EMAIL in r.text and 'name="phone"' in r.text)
    tok = csrf(r.text)
    r = stu.post(f'{B}/student/profile.php', data={'csrf_token': tok, 'save_contact': '1', 'phone': '+60 12-345 6789', 'personal_email': 'Jay.Test@Example.com'})
    check('contact details saved', 'Your contact details were saved.' in r.text
          and sql(f"SELECT CONCAT(phone, '|', personal_email) FROM students WHERE id={STU}") == '+60 12-345 6789|jay.test@example.com')
    check('contact change audited', sql(f"SELECT COUNT(*) FROM audit_logs WHERE id>{max_audit} AND action='Contact details updated' AND details LIKE '%Phone:%+60 12-345 6789%'") == '1')
    for phone, email, msg in [('abc', '', 'Enter a phone number of 7 to 15 digits'), ('12', '', 'Enter a phone number'),
                              ('', 'not-an-email', 'Enter a valid personal email'), ('', STU_EMAIL.upper(), 'That is your university email')]:
        r = stu.post(f'{B}/student/profile.php', data={'csrf_token': tok, 'save_contact': '1', 'phone': phone, 'personal_email': email})
        check(f'refused: {phone or email}', msg in r.text and sql(f"SELECT phone FROM students WHERE id={STU}") == '+60 12-345 6789')
    r = stu.post(f'{B}/student/profile.php', data={'csrf_token': tok, 'save_settings': '1'})
    check('marks emails switched off', 'Marks emails are off' in r.text and sql(f"SELECT email_marks FROM students WHERE id={STU}") == '0')
    r = stu.post(f'{B}/student/profile.php', data={'csrf_token': tok, 'save_settings': '1', 'email_marks': '1'})
    check('marks emails switched on', sql(f"SELECT email_marks FROM students WHERE id={STU}") == '1')
    r = adm.get(f'{B}/admin/view_student.php?id={STU}')
    check('admin sees the phone and personal email', '+60 12-345 6789' in r.text and 'jay.test@example.com' in r.text)

    # ── C5 Session notes and feedback ────────────────────────────────────
    sql(f"INSERT INTO mentorship_sessions (mentee_id, mentor_id, mentor_name, subject_id, session_date, status, meeting_notes) "
        f"SELECT {STU}, {LEC}, full_name, {SUB}, NOW() - INTERVAL 2 DAY, 'Approved', 'Help with joins' FROM users WHERE id={LEC}")
    sid = sql(f"SELECT MAX(session_id) FROM mentorship_sessions WHERE mentee_id={STU}")
    r = lec.get(f'{B}/lecturer/lecturer_dashboard.php')
    no_php_error('lecturer dashboard opens', r)
    check('complete opens the notes box', 'data-bs-target="#notesModal"' in r.text and f'data-sid="{sid}" data-action="complete"' in r.text)
    tok = csrf(r.text)
    r = lec.post(f'{B}/lecturer/lecturer_dashboard.php', data={'csrf_token': tok, 'sid': sid, 'session_action': 'complete', 'mentor_notes': 'Practise Q4 to Q7.'})
    check('session completed with notes', sql(f"SELECT CONCAT(status, '|', mentor_notes) FROM mentorship_sessions WHERE session_id={sid}") == 'Completed|Practise Q4 to Q7.')
    check('student told, with a link to rate it', sql(f"SELECT COUNT(*) FROM notifications WHERE group_key='ms:{sid}' AND body LIKE '%wrote notes%rate the session%'") == '1')
    r = stu.get(f'{B}/student/mentorship.php')
    no_php_error('Mentorship page opens', r)
    check('student reads the notes and can rate', 'Practise Q4 to Q7.' in r.text and 'Rate this session' in r.text and 'id="rateModal"' in r.text)
    stok = csrf(r.text)
    r = stu.post(f'{B}/student/mentorship.php', data={'csrf_token': stok, 'rate_session': '1', 'sid': sid, 'rating': '7', 'feedback': ''})
    check('rating out of range refused', 'Choose from 1 to 5 stars.' in r.text and sql(f"SELECT rating IS NULL FROM mentorship_sessions WHERE session_id={sid}") == '1')
    r = stu.post(f'{B}/student/mentorship.php', data={'csrf_token': stok, 'rate_session': '1', 'sid': sid, 'rating': '5', 'feedback': 'Very helpful'})
    check('rating saved', 'Your feedback was sent' in r.text and sql(f"SELECT CONCAT(rating, '|', feedback) FROM mentorship_sessions WHERE session_id={sid}") == '5|Very helpful')
    check('lecturer told about the feedback', sql(f"SELECT COUNT(*) FROM notifications WHERE group_key='ms-fb:{sid}' AND user_id={LEC}") == '1')
    r = stu.post(f'{B}/student/mentorship.php', data={'csrf_token': stok, 'rate_session': '1', 'sid': sid, 'rating': '4', 'feedback': ''})
    check('rating changed, comment cleared', 'Your feedback was updated.' in r.text and sql(f"SELECT CONCAT(rating, '|', feedback IS NULL) FROM mentorship_sessions WHERE session_id={sid}") == '4|1')
    other_session = sql(f"SELECT session_id FROM mentorship_sessions WHERE mentee_id<>{STU} AND status='Completed' LIMIT 1") or '999999'
    r = stu.post(f'{B}/student/mentorship.php', data={'csrf_token': stok, 'rate_session': '1', 'sid': other_session, 'rating': '1', 'feedback': ''})
    check("can't rate someone else's session", 'You can only rate your own completed sessions.' in r.text)
    r = lec.get(f'{B}/lecturer/lecturer_dashboard.php')
    check('lecturer sees the rating and average', 'Recently Completed' in r.text and '4 out of 5 stars' in r.text and 'Your average rating' in r.text)
    r = lec.post(f'{B}/lecturer/lecturer_dashboard.php', data={'csrf_token': tok, 'sid': sid, 'session_action': 'notes', 'mentor_notes': 'Updated notes'})
    check('lecturer edits notes', sql(f"SELECT mentor_notes FROM mentorship_sessions WHERE session_id={sid}") == 'Updated notes')
    otok = csrf(other.get(f'{B}/lecturer/lecturer_dashboard.php').text)
    r = other.post(f'{B}/lecturer/lecturer_dashboard.php', data={'csrf_token': otok, 'sid': sid, 'session_action': 'notes', 'mentor_notes': 'Hijack'})
    check("another lecturer can't change the notes", sql(f"SELECT mentor_notes FROM mentorship_sessions WHERE session_id={sid}") == 'Updated notes')
    r = lec.post(f'{B}/lecturer/lecturer_dashboard.php', data={'csrf_token': tok, 'sid': sid, 'session_action': 'notes', 'mentor_notes': 'x' * 1001})
    check('overlong notes refused', sql(f"SELECT mentor_notes FROM mentorship_sessions WHERE session_id={sid}") == 'Updated notes')
    r = stu.get(f'{B}/student/subject.php?id={SUB}')
    check('subject page lists the session with its rating', 'My mentoring for' in r.text and '4 out of 5 stars' in r.text)

    # ── C4 Marks emails ──────────────────────────────────────────────────
    r = lec.get(f'{B}/lecturer/enter_marks.php?class={SUB}-{SEM}')
    no_php_error('Enter Marks opens', r)
    tok = csrf(r.text)
    form = {'csrf_token': tok, 'save_all': '1', 'subject_id': SUB, 'semester_id': SEM,
            f'assignment_{STU}': a, f'midterm_{STU}': m, f'final_exam_{STU}': '', f'attendance_{STU}': t}

    # Without mail settings: marks still save, nothing is sent.
    r = lec.post(f'{B}/actions/save_marks.php', data=form, allow_redirects=False)
    check('marks save without mail settings', r.status_code == 302 and 'saved=1' in r.headers.get('Location', ''))

    env = open(ENV, encoding='utf-8').read().replace('];', "    'MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => 2526, 'MAIL_ENCRYPTION' => 'none', 'MAIL_FROM' => 'spts@localhost.test', 'APP_URL' => 'https://spts.example.test/student_prediction',\n];", 1)
    open(ENV, 'w', encoding='utf-8', newline='').write(env)
    if os.path.exists(SINK_OUT): os.remove(SINK_OUT)
    sink = subprocess.Popen([sys.executable, os.path.join(S, 'smtp_sink.py'), SINK_OUT, '2526'])
    time.sleep(1.5)

    form[f'final_exam_{STU}'] = '77'
    started = time.time()
    r = lec.post(f'{B}/actions/save_marks.php', data=form, allow_redirects=False)
    check('save answers at once (emails after)', r.status_code == 302 and time.time() - started < 8)
    check('marks email arrives', wait_for_mail(1), sink_text()[:300])
    mail = sink_text()
    check('marks email to the student', f'TO: {STU_EMAIL}' in mail and f'SUBJECT: Marks updated: {SUB_CODE}' in mail)
    check('marks email lists the marks and the result', 'Final exam (' in mail and ': 77%' in mail and 'Result' in mail)
    check('marks email links to the subject page and settings',
          f'https://spts.example.test/student_prediction/student/subject.php?id={SUB}' in mail and '/student/profile.php' in mail)
    r = lec.get(f'{B}/lecturer/enter_marks.php?class={SUB}-{SEM}')
    check('lecturer session still works after the email', r.status_code == 200 and 'save_all' in r.text)

    # Unchanged marks: no email.
    lec.post(f'{B}/actions/save_marks.php', data=form, allow_redirects=False)
    time.sleep(2)
    check('unchanged marks send nothing', sink_text().count('=== TO:') == 1)

    # Switched off: the bell is told, no email.
    sql(f"UPDATE students SET email_marks=0 WHERE id={STU}")
    form[f'final_exam_{STU}'] = '78'
    lec.post(f'{B}/actions/save_marks.php', data=form, allow_redirects=False)
    time.sleep(2.5)
    check('switched off: no email', sink_text().count('=== TO:') == 1)
    check('switched off: bell still told', sql(f"SELECT COUNT(*) FROM notifications WHERE user_id={STU_USER} AND group_key='marks:{STU}:{SUB}:{SEM}' AND is_read=0") == '1')
    sql(f"UPDATE students SET email_marks=1 WHERE id={STU}")

    # CSV upload sends one too.
    page = lec.get(f'{B}/lecturer/csv_upload.php')
    csv = f"student_id,subject_code,assignment,midterm,final_exam,attendance\n{STU_CODE},{SUB_CODE},{a},{m},79,{t}\n"
    r = lec.post(f'{B}/lecturer/csv_upload.php', data={'csrf_token': csrf(page.text), 'upload': '1'},
                 files={'csv_file': ('marks.csv', io.BytesIO(csv.encode()), 'text/csv')})
    no_php_error('CSV upload page renders', r)
    check('CSV upload saved the row', sql(f"SELECT final_exam FROM performance WHERE enrollment_id={ENR}") == '79.00')
    check('CSV upload sends the email', wait_for_mail(2) and ': 79%' in sink_text())
finally:
    if sink:
        sink.terminate(); sink.wait()
    shutil.copy(env_backup, ENV); os.remove(env_backup)
    if os.path.exists(SINK_OUT): os.remove(SINK_OUT)
    a_, m_, f_, t_ = saved_marks.split(',')
    sql(f"UPDATE performance SET assignment={a_}, midterm={m_}, final_exam={f_}, attendance={t_} WHERE enrollment_id={ENR}")
    phone, personal, email_marks, updated = saved_student.split('|')
    q = lambda v: 'NULL' if v == '' else "'" + v.replace("'", "''") + "'"
    sql(f"UPDATE students SET phone={q(phone)}, personal_email={q(personal)}, email_marks={int(email_marks)}, contact_updated_at={q(updated)} WHERE id={STU}")
    sql(f"DELETE FROM subject_announcements WHERE id > {max_ann}")
    sql(f"DELETE FROM mentorship_sessions WHERE session_id > {max_ms}")
    sql(f"DELETE FROM audit_logs WHERE id > {max_audit}")
    check('marks restored exactly', sql("SELECT * FROM predictions ORDER BY 1,2,3") == start_predictions)
    remove_sessions()

finish()

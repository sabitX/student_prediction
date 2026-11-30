"""One current intake per level (migration 019): the Semesters page (tabs,
add, edit, set active, deactivate, delete), and that students, enrolments,
marks and CSV uploads each use their own level's semester (local XAMPP)."""
import re
from helpers import *

B = BASE
ACTIVE = active_semesters()
audit_max = int(sql("SELECT COALESCE(MAX(id),0) FROM audit_logs"))
DIP_COURSE = int(sql("SELECT id FROM courses WHERE academic_level='Diploma' ORDER BY id LIMIT 1"))
BACH_COURSE = int(sql("SELECT id FROM courses WHERE academic_level='Degree' ORDER BY id LIMIT 1"))
sub = lec = dip_user = bach_user = 0
new_sems = []


def sem_post(adm, level, **data):
    page = adm.get(f'{B}/admin/manage_semesters.php?level={level}')
    return adm.post(f'{B}/admin/manage_semesters.php?level={level}', data=dict(data, csrf_token=csrf(page.text)))


def sem_id(name, level):
    v = sql(f"SELECT id FROM semesters WHERE semester_name='{name}' AND level_group='{level}'")
    return int(v) if v else None


try:
    sql("INSERT INTO subjects (subject_code, subject_name) VALUES ('ZZINT01', 'ZZ Intake Test')")
    sub = int(sql("SELECT id FROM subjects WHERE subject_code='ZZINT01'"))
    sql("INSERT INTO users (full_name, email, password_hash, role) VALUES ('ZZ Intake Lecturer', 'zz.int.lec@test.local', 'x', 'lecturer'),"
        " ('ZZ Intake Diploma', 'zz.int.dip@test.local', 'x', 'student'), ('ZZ Intake Bachelor', 'zz.int.bach@test.local', 'x', 'student')")
    lec = int(sql("SELECT id FROM users WHERE email='zz.int.lec@test.local'"))
    dip_user = int(sql("SELECT id FROM users WHERE email='zz.int.dip@test.local'"))
    bach_user = int(sql("SELECT id FROM users WHERE email='zz.int.bach@test.local'"))
    sql(f"INSERT INTO students (user_id, student_id, course_id, year_of_study) VALUES ({dip_user}, 'n00029990', {DIP_COURSE}, 1), ({bach_user}, 'n00039992', {BACH_COURSE}, 1)")
    dip = int(sql(f"SELECT id FROM students WHERE user_id={dip_user}"))
    bach = int(sql(f"SELECT id FROM students WHERE user_id={bach_user}"))
    sql(f"INSERT INTO lecturer_subjects (user_id, subject_id, semester_id) VALUES ({lec}, {sub}, {ACTIVE['Diploma']}), ({lec}, {sub}, {ACTIVE['Bachelor']})")

    adm = fake_session(1, 'admin', 'Admin')
    lect = fake_session(lec, 'lecturer', 'ZZ Intake Lecturer')
    s_dip = fake_session(dip_user, 'student', 'ZZ Intake Diploma')
    s_bach = fake_session(bach_user, 'student', 'ZZ Intake Bachelor')

    # ── Semesters page: a tab per level ────────────────────────────────
    r = adm.get(f'{B}/admin/manage_semesters.php?level=Bachelor')
    check('a tab for each level', all(f'?level={lv}' in r.text for lv in ('Diploma', 'Bachelor', 'Postgraduate')) and not PHP_ERROR.search(r.text))
    check('the Bachelor tab lists only Bachelor semesters', 'Bachelor Semesters' in r.text and 'aria-current="page"' in r.text)

    r = sem_post(adm, 'Bachelor', add_semester='1', level_group='Bachelor', semester_name='ZZ January 2031', start_date='2031-01-05', end_date='2031-05-01')
    new_sems.append(sem_id('ZZ January 2031', 'Bachelor'))
    check('add a Bachelor intake', new_sems[-1] and 'added' in r.text)
    r = sem_post(adm, 'Bachelor', add_semester='1', level_group='Bachelor', semester_name='ZZ January 2031', start_date='2031-01-05', end_date='2031-05-01')
    check('same name twice in one level is refused', 'already has a semester called' in r.text)
    r = sem_post(adm, 'Diploma', add_semester='1', level_group='Diploma', semester_name='ZZ January 2031', start_date='2031-01-05', end_date='2031-05-01')
    new_sems.append(sem_id('ZZ January 2031', 'Diploma'))
    check('the same name is fine in another level', new_sems[-1] is not None)

    jan = new_sems[0]
    r = sem_post(adm, 'Bachelor', edit_id=jan, semester_name='ZZ January 2031 Intake', start_date='2031-01-12', end_date='2031-05-08')
    check('edit name and dates', sql(f"SELECT CONCAT_WS('|', semester_name, start_date, end_date) FROM semesters WHERE id={jan}") == 'ZZ January 2031 Intake|2031-01-12|2031-05-08')
    r = sem_post(adm, 'Bachelor', edit_id=jan, semester_name='ZZ January 2031 Intake', start_date='2031-05-08', end_date='2031-01-12')
    check('edit refuses an end date before the start', 'end date must be after' in r.text
          and sql(f"SELECT start_date FROM semesters WHERE id={jan}") == '2031-01-12')

    # ── Set active: only Bachelor changes ──────────────────────────────
    notif_before = int(sql("SELECT COALESCE(MAX(id),0) FROM notifications"))
    r = sem_post(adm, 'Bachelor', activate_id=jan)
    now = active_semesters()
    check('Bachelor now uses the new intake', now['Bachelor'] == jan, now)
    check('Diploma and Postgraduate are unchanged', now['Diploma'] == ACTIVE['Diploma'] and now['Postgraduate'] == ACTIVE['Postgraduate'], now)
    check('lecturer assignments carried over to the new intake', sql(f"SELECT user_id FROM lecturer_subjects WHERE subject_id={sub} AND semester_id={jan}") == str(lec))
    check('Bachelor students are told, Diploma students are not',
          sql(f"SELECT COUNT(*) FROM notifications WHERE id>{notif_before} AND user_id={bach_user}") == '1'
          and sql(f"SELECT COUNT(*) FROM notifications WHERE id>{notif_before} AND user_id={dip_user}") == '0')

    r = s_bach.get(f'{B}/student/student_dashboard.php')
    check("Bachelor student's sidebar shows their intake", 'ZZ January 2031 Intake' in r.text and not PHP_ERROR.search(r.text))
    r = s_dip.get(f'{B}/student/student_dashboard.php')
    check("Diploma student's sidebar still shows theirs", sql(f"SELECT semester_name FROM semesters WHERE id={ACTIVE['Diploma']}") in r.text
          and 'ZZ January 2031' not in r.text)

    # ── Enrolments: per level ──────────────────────────────────────────
    r = adm.get(f'{B}/admin/manage_enrollments.php', params={'intake': 'Bachelor', 'subject_id': sub, 'q': 'ZZ Intake'})
    check('Bachelor tab lists Bachelor students only', 'ZZ Intake Bachelor' in r.text and 'ZZ Intake Diploma' not in r.text, r.status_code)
    adm.post(f'{B}/admin/manage_enrollments.php', data={'csrf_token': csrf(r.text), 'save_enrolments': '1', 'intake': 'Bachelor', 'subject_id': sub,
             'shown[]': [bach, dip], 'students[]': [bach, dip]})
    check('enrolled into the Bachelor intake', sql(f"SELECT semester_id FROM student_enrollments WHERE student_id={bach} AND subject_id={sub}") == str(jan))
    check('a Diploma student posted into it is refused', sql(f"SELECT COUNT(*) FROM student_enrollments WHERE student_id={dip} AND subject_id={sub}") == '0')
    r = adm.get(f'{B}/admin/manage_enrollments.php', params={'intake': 'Diploma', 'subject_id': sub})
    adm.post(f'{B}/admin/manage_enrollments.php', data={'csrf_token': csrf(r.text), 'save_enrolments': '1', 'intake': 'Diploma', 'subject_id': sub,
             'shown[]': [dip], 'students[]': [dip]})
    check('Diploma student enrolled into the Diploma intake', sql(f"SELECT semester_id FROM student_enrollments WHERE student_id={dip} AND subject_id={sub}") == str(ACTIVE['Diploma']))

    # ── Lecturer: one class per level ──────────────────────────────────
    r = lect.get(f'{B}/lecturer/enter_marks.php', params={'class': f'{sub}-{jan}'})
    check('mark entry shows the class and its level', 'ZZINT01' in r.text and 'Bachelor' in r.text and 'ZZ Intake Bachelor' in r.text
          and 'ZZ Intake Diploma' not in r.text, r.status_code)
    lect.post(f'{B}/actions/save_marks.php', data={'csrf_token': csrf(r.text), 'save_all': '1', 'subject_id': sub, 'semester_id': jan,
              f'assignment_{bach}': '71', f'midterm_{bach}': '', f'final_exam_{bach}': '', f'attendance_{bach}': '90'})
    check('marks saved in the Bachelor intake', sql(f"SELECT p.assignment FROM performance p JOIN student_enrollments e ON e.id=p.enrollment_id "
                                                    f"WHERE e.student_id={bach} AND e.semester_id={jan}") == '71.00')
    r = lect.post(f'{B}/actions/save_marks.php', data={'csrf_token': csrf(r.text), 'save_all': '1', 'subject_id': sub, 'semester_id': ACTIVE['Bachelor'],
                  f'assignment_{bach}': '10', f'midterm_{bach}': '', f'final_exam_{bach}': '', f'attendance_{bach}': '10'}, allow_redirects=False)
    check("can't post marks into a semester that isn't active", r.status_code == 302 and 'lecturer_dashboard.php' in r.headers.get('Location', '')
          and sql(f"SELECT p.assignment FROM performance p JOIN student_enrollments e ON e.id=p.enrollment_id WHERE e.student_id={bach} AND e.semester_id={jan}") == '71.00')

    csv = "student_id,subject_code,assignment,midterm,final_exam,attendance\nn00029990,ZZINT01,64,,,88\nn00039992,ZZINT01,,58,,\n"
    page = lect.get(f'{B}/lecturer/csv_upload.php')
    r = lect.post(f'{B}/lecturer/csv_upload.php', data={'csrf_token': csrf(page.text), 'upload': '1'},
                  files={'csv_file': ('marks.csv', csv.encode(), 'text/csv')})
    check('CSV rows go to each student\'s own intake',
          sql(f"SELECT p.assignment FROM performance p JOIN student_enrollments e ON e.id=p.enrollment_id WHERE e.student_id={dip} AND e.semester_id={ACTIVE['Diploma']}") == '64.00'
          and sql(f"SELECT CONCAT_WS(',', p.assignment, p.midterm) FROM performance p JOIN student_enrollments e ON e.id=p.enrollment_id WHERE e.student_id={bach} AND e.semester_id={jan}") == '71.00,58.00',
          re.findall(r'skipped[^<]*', r.text)[:3])

    # ── Deactivate, delete, reactivate ─────────────────────────────────
    r = sem_post(adm, 'Bachelor', delete_id=jan)
    check("an active semester can't be deleted", sem_id('ZZ January 2031 Intake', 'Bachelor') == jan and 'Deactivate it first' in r.text)
    r = sem_post(adm, 'Bachelor', deactivate_id=jan)
    check('deactivate leaves Bachelor with no active semester', 'Bachelor' not in active_semesters() and active_semesters()['Diploma'] == ACTIVE['Diploma'])
    check('the tab says so', 'has no active semester' in adm.get(f'{B}/admin/manage_semesters.php?level=Bachelor').text)
    r = s_bach.get(f'{B}/student/student_dashboard.php')
    check('a Bachelor student then has no current intake', 'No current intake' in r.text and not PHP_ERROR.search(r.text))
    r = lect.get(f'{B}/lecturer/enter_marks.php', params={'class': f'{sub}-{jan}'}, allow_redirects=False)
    check("the lecturer can't open that class any more", r.status_code == 302)
    for path in ('lecturer/lecturer_dashboard.php', 'lecturer/enter_marks.php', 'lecturer/csv_upload.php'):
        r = lect.get(f'{B}/{path}')
        check(f'{path} works with a level inactive', r.status_code == 200 and not PHP_ERROR.search(r.text))
    for path in ('admin/admin_dashboard.php', 'admin/manage_enrollments.php?intake=Bachelor', 'admin/manage_subjects.php', f'admin/subject_outcomes.php?id={sub}'):
        r = adm.get(f'{B}/{path}')
        check(f'{path} works with a level inactive', r.status_code == 200 and not PHP_ERROR.search(r.text))

    sem_post(adm, 'Bachelor', activate_id=ACTIVE['Bachelor'])
    check('the original Bachelor intake can be set active again', active_semesters() == ACTIVE, active_semesters())
    empty = new_sems[1]
    r = sem_post(adm, 'Diploma', delete_id=empty)
    check('an empty, inactive semester can be deleted', sem_id('ZZ January 2031', 'Diploma') is None)
    if sem_id('ZZ January 2031', 'Diploma') is None:
        new_sems.remove(empty)
    check('audit log records the intake changes', {'Semester added', 'Semester edited', 'Active semester changed', 'Semester deactivated', 'Semester deleted'}
          <= set(sql(f"SELECT DISTINCT action FROM audit_logs WHERE id>{audit_max}").splitlines()))
finally:
    restore_active(ACTIVE.values())
    sql("DELETE FROM users WHERE email IN ('zz.int.lec@test.local', 'zz.int.dip@test.local', 'zz.int.bach@test.local')")
    if sub:
        sql(f"DELETE FROM subjects WHERE id={sub}")
    for s in new_sems:
        if s:
            sql(f"DELETE FROM lecturer_subjects WHERE semester_id={s}; DELETE FROM assessment_weights WHERE semester_id={s}; DELETE FROM semesters WHERE id={s}")
    sql(f"DELETE FROM audit_logs WHERE id > {audit_max}")
    remove_sessions()

finish()

# SPTS — System Functionalities (Detailed)

**System:** Student Performance Tracking System (SPTS), Nilai University
**Stack:** PHP 8 (procedural, mysqli) · MySQL · Bootstrap 5.3 · Bootstrap Icons · Chart.js (all served locally from `assets/vendor/`) · XAMPP/Apache
**Roles:** Administrator, Lecturer, Student (plus unauthenticated visitors). Lecturers are the only mentors students can book.
**Updated:** October 2026 (fault fixes in section 10; later additions: OBE/CQI, early warning, Contact Admin, per-subject weights, progress trends, exports, privacy notice, tests).

---

## 1. System Overview

SPTS records four assessment components for each student, in each subject, in each **semester**. It then computes a **weighted total** and classifies the student's standing:

```
Total Score = Assignment × A% + Midterm × M% + Final Exam × F% + Attendance × T%
  ≥ 80 Excellent · ≥ 60 Pass · ≥ 50 At Risk · < 50 Fail
```

- **Weights per subject, per semester.** The admin sets each subject's weights for the active semester (default 20/30/40/10; each 5–80%, together 100%). Earlier semesters keep theirs, so published results never change; a new semester starts with the previous one's.

- **Weight-total check and defaults.** The four percentages must sum to exactly 100, checked by the browser, `save_assessment_weights()` in `includes/grading.php`, and the database's `chk_weight_total` CHECK constraint. `MARK_WEIGHTS` in that PHP file defines the default 20/30/40/10 as fractions; saved percentages live in `assessment_weights`. `WEIGHTS_COLS` and both SQL views in `database/schema.sql` mirror the defaults using `COALESCE` when no saved row exists.

- **Final results versus predictions.** `predictions.result_status` classifies a completed result as Excellent, Pass, At Risk or Fail. The view retains its historical name; predictions before the final exam are the separate early-warning feature.

- **Progressive marks.** A blank mark means "not assessed yet" and is stored as NULL, never as 0. The total and status appear only when all four marks exist; until then the subject shows *Pending*.
- **Semesters.** Exactly one semester is active. Enrolments, marks and results all belong to a semester, so the transcript can show per-semester GPA and cumulative CGPA.
- **Enrolment.** Lecturers only see, and can only grade, students enrolled in their subject for the active semester.
- **Shared rules.** The formula lives in [includes/grading.php](includes/grading.php). Mark saving lives in [includes/marks.php](includes/marks.php), which the grid and the CSV upload both use. Mentorship rules live in [includes/mentorship.php](includes/mentorship.php).

---

## 2. Database Entities

There are 17 tables and 2 views:
- `users`
- `students` (references a course)
- `courses` — programmes offered, each with its academic level
- `semesters`
- `subjects`
- `lecturer_subjects` — one lecturer per subject per semester
- `student_enrollments`
- `performance` — the marks of one enrolment (keyed by enrollment_id)
- `audit_logs`
- `mentorship_sessions`
- `support_requests` — Contact Admin requests (forgot password, cannot log in, other) with a reference number and status
- `assessment_weights` — each subject's assessment weights for each semester
- `early_warning_notices` — when a flagged student was last emailed about an early warning, at what level and by whom
- `login_attempts`
- `account_requests`
- `plos` — Programme Learning Outcomes, with the score needed to attain one and the class KPI
- `subject_clos` — CLO1–CLO4 per subject: description, Bloom's level, linked PLO
- `clo_assessments` — which CLO each mark component (assignment, midterm, final exam, attendance) assesses
- `cqi_actions` — a lecturer's Continuous Quality Improvement action for a CLO that missed its KPI
- `predictions` (a **view**: each result is calculated from the marks in `performance` when read, so it is never stored)
- `early_risk_predictions` (a **view**: the weighted average of the marks entered so far, the final-exam score needed to pass, and the attendance bar — available before the final exam is marked)

The full attributes, keys, relationships, delete rules and a ready-to-render ERD are in [SYSTEM_WORKFLOW_AND_ERD.md](SYSTEM_WORKFLOW_AND_ERD.md). The importable schema is [database/schema.sql](database/schema.sql).

---

## 3. Public / Unauthenticated Functions

### 3.1 Landing Page — [index.php](index.php)
- Signed-in users are redirected to their dashboard.
- The page has a hero section, "How It Works", "Three roles", links to the Student and Staff login pages and to Register, and a dark-mode toggle.

### 3.2 Custom 404 Page — [404.php](404.php)
- Set through `.htaccess`. It works at any URL depth because its links and styles use absolute paths.
- Supports dark mode.
- Signed-in users get a "Back to Dashboard" button.

### 3.3 Privacy Notice — [auth/privacy.php](auth/privacy.php)
- What personal data SPTS keeps and why, who can see it (student, lecturer, admin), the cookies and browser storage it uses (session cookie, one-minute notice cookie, theme choice, Google Fonts), how long things are kept, and how to ask to see or correct data (through Contact Admin).
- Linked from the landing page, both sign-in pages, every form that collects personal data, and the signed-in Contact Admin page.

---

## 4. Authentication Module (`auth/`)

### 4.1 Login — [auth/login.php](auth/login.php)
- **Student and Staff portals.** They differ only in branding; the role comes from the database.
- **Security:**
  - bcrypt `password_verify`
  - CSRF token
  - rate limit of 5 failed attempts per 15 minutes for each email + IP
  - generic error message
  - session ID regenerated on login
- A user given a **temporary password** is sent to Change Password before anything else.
- If a session expired from inactivity, the page explains why the user is back at login.

### 4.1a Student Account Request — [auth/request_student_account.php](auth/request_student_account.php)
- **For newly admitted students**, linked from the student sign-in page ("New student? Request an account") while self-registration is off.
- **Fields:** full name, email (also the sign-in email; details are sent there), Student ID, programme, year (1–10), optional message.
- **Validation:** the same rules as admin-added students (Student ID format, programme must match the level the ID implies, year 1–10); refused if the email or Student ID already has an account, or already has a pending request (unique in the database).
- **Rate limit:** 5 requests per 15 minutes per network.
- **Review:** the admin sees it under **Account Requests** tagged *Student*, with the Student ID, detected level, programme and year, and checks it against admission records. Approving re-checks everything, then creates the login and the student profile in one transaction and emails a temporary password (shown to the admin once if email isn't set up). The student must choose their own password at first sign-in.

### 4.2 Student Self-Registration — [auth/register.php](auth/register.php)
- **Off by default.** Only available when `ALLOW_SELF_REGISTRATION` is `true` in `config/env.php`; otherwise the page answers "Registration is closed" and the Register links are hidden. The form can't verify that someone owns the email or Student ID they enter, so in production the admin office creates student accounts.
- **Fields:** full name, email, password + confirmation, Student ID, programme (grouped by level), year (1–10).
- **Server-side validation:**
  - email format
  - Student ID must be `n` + 7–10 digits, stored in lowercase
  - the programme must belong to the academic level detected from the ID (`n0002…` Diploma, `n0003…` Degree, `n0004…` Masters, otherwise PhD)
  - password: 8+ characters with a letter and a number
  - email and Student ID must be unique
- The `users` and `students` inserts run in one **transaction**. Database error text is logged, never shown to the user.

### 4.3 Contact Admin / Forgot Password — [auth/contact_admin.php](auth/contact_admin.php)
- Opened from **Forgot password?** and **Contact the admin** on both sign-in pages; no sign-in needed. The old `forgot_password.php` address redirects here.
- Explains how help works, then collects role (Student / Lecturer), full name, Student ID or Staff ID, registered email, category (**Forgot password**, **Cannot log in**, **Other**) and a message (optional for a forgotten password).
- Validation on the server, mirrored in the browser: required fields, Student ID format (`n` + 7–10 digits), Staff ID characters, email format, message 10–1000 characters. Invalid fields are highlighted and the input is kept. The button shows a "Sending…" state and can't be pressed twice.
- On success the request is saved and the page shows a **reference number** (e.g. SR-7KQ2M9XD) and what happens next. A failed save shows an error, never a confirmation.
- The page **never asks for or changes a password**. The reply is identical whether or not the details match an account.
- Spam protection: CSRF token, a hidden honeypot field, and rate limits (3 per email + network and 10 per network every 15 minutes).
- Admins are emailed when mail is set up, and see a badge on **Support Requests** (5.8).
- Signed-in students and lecturers reach it through **Support** in the footer of every page (the page is titled Support; [includes/support_page.php](includes/support_page.php)): their name, email and Student ID come from their account, and **My Requests** shows the status and the admin's note for each request.

### 4.4 Change Password — [auth/change_password.php](auth/change_password.php)
- Available to every role from the sidebar.
- Requires the current password, a new one (8+ characters with a letter and a number, different from the old), and a confirmation. The session ID is regenerated afterwards.
- It is also the forced landing page for temporary passwords. From there the user can only change the password or log out.

### 4.5 Logout — [auth/logout.php](auth/logout.php)
- Logout is a **POST with a CSRF token**, done through the sidebar button. It clears the session and its cookie.
- Opening the URL directly shows a confirmation button instead of logging out silently.

### 4.6 Sessions — [includes/session.php](includes/session.php), [includes/session_check.php](includes/session_check.php)
- Session cookies are HttpOnly and SameSite=Lax, with strict mode on.
- Users are signed out after **30 minutes idle**.
- **Access is decided by folder:**
  - `admin/` → admin only
  - `lecturer/` and `actions/` → lecturer only
  - `student/` → student only
  
  Anyone else is redirected to their own dashboard.
- A student account with no student profile sees a "profile incomplete" message instead of broken pages.

### 4.7 Notifications — [includes/notifications.php](includes/notifications.php), [notifications/](notifications/index.php)
- A **bell next to the dark-mode button** on every signed-in page shows the unread count. Its panel lists the newest 20, filtered by All or Unread.
- Clicking a notification marks it read and opens the page it is about. Each one can be marked read or unread, or removed. **Mark all as read** clears the count.
- **See all notifications** opens the full list, which can be filtered by type and paged. **Clear read** removes the ones already read. Read notifications are deleted automatically after 90 days.
- While a page is open, the bell checks for new notifications every 30 seconds. This check does not count as activity, so the 30-minute idle sign-out still applies. A new notification rings the bell and shows a toast.
- Who is told what:
  - **Students**: marks saved or changed (one notification per subject, updated in place), early warnings, enrolled in or removed from a subject, mentoring sessions approved, rescheduled, declined or completed, notes written for a completed session, **announcements** posted to their subjects, replies to their support requests, a new semester.
  - **Lecturers**: a subject assigned or taken away, class list changes, assessment weights changed for their subject, mentoring requests and cancellations, a student's rating of a session, replies to their support requests, a new semester.
  - **Admins**: new student or lecturer account requests and new support requests. These are marked read for every admin once one admin handles them. Admins are also told when another admin changes the active semester.
  - **Everyone**: a security notice when an administrator resets their password, and a welcome message when their account request is approved.
- Each notification belongs to one user, and the API ([notifications/api.php](notifications/api.php)) only reads or changes that user's own. Changes need the CSRF token.

---

## 5. Administrator Portal (`admin/`)

Sidebar (shared, [includes/sidebar.php](includes/sidebar.php)):
- Dashboard
- Subjects
- Enrolments
- Students
- Staff
- Semesters
- Support Requests (with a badge for Open requests)
- Audit Log
- Change Password
- Logout

### 5.1 Dashboard — [admin_dashboard.php](admin/admin_dashboard.php)
- **Heading** with the current intakes, marked "(ended)" once a semester's end date has passed.
- **Summary cards**, each linking to its page: Students (and how many take subjects this semester), Subjects Running (subjects with students, out of those offered), Results In (enrolments with marks, out of all enrolments), and Failing Results (with the at-risk count; opens the at-risk CSV).
- **To Do** ([includes/admin_todo.php](includes/admin_todo.php)): what is waiting for an admin, each with a link: a level with no active semester or whose active semester has ended, pending account requests, support requests nobody has picked up, classes with students but no lecturer, students with no subjects this semester, and email not set up.
- **Email:** whether outgoing mail is set up (server, security, sender; never the password), the last test this month, and **Send a test email to me** (to the signed-in admin's address). A failed test says why (not set up, cannot connect, or the server's reply), and every test is audited.
- **Charts:**
  - status-distribution doughnut for the active semester
  - average score for each active subject, with each bar coloured by status
  - **PLO attainment**: share of student CLO results this semester that met each PLO's target, against the class KPI
- **CLOs below target (CQI):** every CLO under its class KPI this semester, and whether the lecturer has logged an action. Those without an action come first; the first six show and **Show all** opens the rest.
- **Support Requests:** Open and In Progress counts, and the latest unresolved requests with links.
- **Student table:** subjects enrolled and average score this semester. It has live search and a link to each profile.
- **Downloads:** Results CSV (every enrolment this semester) and At-risk list CSV.

### 5.2 Semesters — [manage_semesters.php](admin/manage_semesters.php)
- Add a semester (unique name, valid start and end dates).
- **Set Active**: exactly one semester is active at a time.
- Delete a semester only if it has no enrolments or marks.
- Each semester shows its enrolment and mark-record counts.
- **Ended semesters:** a semester past its end date has an **Ended** badge. If it is still the level's active one, the level tab says "(ended)" and a warning explains that new marks and enrolments still go into it, pointing to the next semester to set active (or to Add Semester if there is none).
- **Downloads** for any semester with enrolments: **Results** CSV (every enrolment: marks, weights, total, status, remark such as BE) and **At-risk** CSV (At Risk / Fail results plus early warnings before the final, with reasons and whether the student was emailed). Each export is recorded in the audit log; cells that would run as spreadsheet formulas are neutralised.
- Activating a semester also carries each subject's **assessment weights** over to subjects with no weights and no marks there yet.

### 5.3 Subjects — [manage_subjects.php](admin/manage_subjects.php)
- **Add:**
  - Code must be 3–20 letters or digits and is stored in upper case; the name is required.
  - A lecturer is optional.
  - An existing code is rejected with a clear message: use Edit, or Restore if it is archived.
- **Credit hours** (1–6, steps of 0.5) on Add and Edit; the transcript's GPA uses them.
- **Edit** (modal): rename the subject, change its credit hours, and change or remove its lecturer for the active semester (one lecturer per subject per semester). Activating a new semester carries the previous semester's lecturers over if it has none yet.
- **Weights & Outcomes** ([subject_outcomes.php](admin/subject_outcomes.php)): set the subject's **assessment weights** for the active semester (each 5–80%, together 100%, with a live total; changes are audited and recalculate this semester's totals only), word CLO1–CLO4, tag each with a Bloom's level and a PLO, and choose which CLO each mark component assesses. Shows this semester's attainment per CLO. New subjects start with default outcomes.
- **Programme outcomes** (same page, shared by every subject): edit each PLO's title, description, target score and class KPI.

### 5.3a Early-Warning Accuracy — [model_evaluation.php](admin/model_evaluation.php)
- Replays every finished result as if the later marks weren't in yet (before the final exam, and before the midterm) and runs the same warning rules the dashboards use.
- Shows how many students who ended below 60% would have been flagged (recall), how many flagged students did end below 60% (precision), accuracy, a flagged/not-flagged table, and the average projection error with and without blending in earlier results.
- Class averages come from the replayed marks only, so nothing from the final exam leaks in. Warns when there are fewer than 30 finished results.
- **Unassign** lecturer, **Archive** (soft delete), and **Restore** from the Archived Subjects list.
- Archived subjects are hidden from lecturers, students, the CSV upload and the dashboard chart; their history is kept.

### 5.4 Enrolments — [manage_enrollments.php](admin/manage_enrollments.php)
- Pick an active subject and tick the students who take it in the **active semester**.
- Search and a level filter help find students; "Select shown" and "Clear shown" act on the visible rows.
- Students who already have marks this semester are locked in, so a lecturer's work can't be hidden by accident.

### 5.5 Students — [manage_students.php](admin/manage_students.php)
- **Add student:** same validation as self-registration. The admin-set password is temporary and must be changed at first login.
- **List:** Student ID, name and email, programme and level, year (1–10), subjects enrolled and average this semester. Live search.
- **Row actions:**
  - **View**
  - **Edit** programme and year (the programme must match the ID's level)
  - **Reset** password (a one-time temporary password is shown to the admin)
  - **Delete** (cascades to the student's records, with confirmation)

### 5.6 View Student — [view_student.php](admin/view_student.php)
- **Progress Across Semesters:** GPA and CGPA for every semester as a trend chart (once two semesters have grades) and a table with the average, subjects graded and the change from the previous semester.
- Profile (including the phone number and personal email the student keeps up to date in My Details), plus **Subjects and Results** for every semester: semester, subject, four marks ("—" if not assessed), total, and result ("Not marked" until there is one).
- **Actions:** Edit programme or year (opens the student in the Students list), Enrolments (their level's intake), Email student, and Reset password, which comes back to this page with the outcome.

### 5.7 Staff — [manage_lecturers.php](admin/manage_lecturers.php)
- **Add staff account:** lecturer or **administrator**. Email is validated, and the temporary password must be changed at first login.
- **List:** lecturers and admins, with an Administrator badge, assigned subjects and creation date.
- **Edit** any staff account's name and sign-in email, administrators included. The email must be valid and unused. The person stays signed in, sees the new name at once, and gets a notification (with the new sign-in email if it changed). Their mentoring sessions show the new name; the audit log records old → new, and older audit entries keep the name they were made under.
- **Reset** a lecturer's password (becomes temporary).
- **Delete** a lecturer. Their audit history, past sessions and the record of which subjects they taught in each semester are **kept** (migration 017); their subjects this semester become unassigned and their upcoming sessions are declined.

### 5.8 Support Requests — [support_requests.php](admin/support_requests.php)
- Lists requests from Contact Admin, Open first. Filter by status (Open + In Progress by default, Open, In Progress, Resolved, All), role and category, and search by reference, name, email or ID. Paged.
- **Detail:** everything the requester gave, and a status (Open / In Progress / Resolved) with a note that signed-in requesters can see.
- **Account Check** (admins only): whether the email is registered, and whether the role, name and Student ID match. A Student ID that belongs to another account is flagged.
- **Issue Temporary Password** appears only for an unresolved Forgot password / Cannot log in request whose email and role match a student or lecturer account. The admin must choose how they verified the person's identity and tick a confirmation. The password is shown once; the request becomes Resolved; the audit log records the reset and how identity was verified. The user's open sessions end, and they must set a new password at next sign-in. Administrator accounts are never reset from a request.
- The old `password_requests.php` address redirects here.

### 5.9 Audit Log — [audit_logs.php](admin/audit_logs.php)
- Every mark change by every lecturer, including lecturers since deleted.
- Each entry records old → new values.
- Filter by person (with their role), action and text (for example a Student ID or subject code). Shows the latest 500 entries.
- The **Person** column shows each actor's name and role (Administrator, Lecturer, Student), "Account deleted" for people since removed, and System for automatic entries. Early mark entries that named a subject by its database id are shown with the subject code.

---

### 5.10 Admin tools (migration 022)
- **Start next intake** ([manage_semesters.php](admin/manage_semesters.php)): name and dates suggested from the level's last semester; adds the semester and makes it active in one step (lecturer assignments and weights carry over, everyone notified).
- **Enrol a Student** ([enrol_student.php](admin/enrol_student.php)): pick one student, tick their subjects in their level's active semester; subjects with marks can't be removed.
- **Reports** ([reports.php](admin/reports.php)): per class marks-entry progress (all four marks entered), Excellent/Pass/At Risk/Fail, average, pass rate; CSV.
- **Academic Standing** ([academic_standing.php](admin/academic_standing.php)): CGPA and latest GPA as on the transcript; Dean's List (latest GPA 3.50+, nothing failed), Good, Probation (CGPA < 2.00); CSV.
- **Mentoring** ([mentoring.php](admin/mentoring.php)): sessions by status, load and average rating per lecturer, session list.
- **Announcements** ([announcements.php](admin/announcements.php)): notice to everyone / students / lecturers, shown on their dashboards until an optional end date and sent to the bell.
- **Accounts** ([accounts.php](admin/accounts.php)): last sign-in (users.last_login_at), never / 30+ / 90+ days inactive filters, Suspend / Restore (users.is_suspended: no sign-in, signed out on next page load; a suspended lecturer's open mentoring sessions are declined). Also on the student profile.
- **Student profile** also shows account status, last sign-in, early warnings sent, mentoring sessions and support requests.
- **Audit Log** has a From/To date range and Download CSV of the filtered entries.

## 6. Lecturer Portal (`lecturer/` + `actions/`)

Sidebar: Dashboard · My Classes · Enter Marks · Mentoring · CSV Upload · Announcements · Audit Trail · Getting Started · Change Password · Logout. (Contact Admin is "Support" in the footer.)

### 6.1 Dashboard — [lecturer_dashboard.php](lecturer/lecturer_dashboard.php)
- **Stats** for the lecturer's active subjects and enrolled students this semester: total, passing, at risk, failing.
- **Mid-semester early warnings:** students whose final exam isn't marked yet and whose marks so far raise a flag, most serious first, with the projected total, the final-exam score needed to pass, and the reasons in plain words (attendance below 80% / BE, a final-exam target above 75%, a projection below 60%, assignment or midterm 1+ standard deviations below the class average).
- **Email the warning:** each flagged student has an **Email** button ("Email again" once told) and **Email all not yet told** sends to students never emailed or now Critical, up to 15 per click. The email goes to the student's registered address with the reasons, projected total, final-exam score needed and links to mentoring and their dashboard. The list shows who was told and when. Without mail settings the buttons are hidden and the page says so.
- **Learning outcome attainment & CQI:** for each subject, the share of assessed students attaining each CLO against the KPI. A CLO below the KPI is marked "CQI required"; the lecturer records a root cause and remedial plan (one per CLO per semester, editable, audited).
- **Mentorship:**
  - Pending requests: **Approve**, **Reschedule**, **Decline**.
  - Upcoming approved sessions: **Reschedule**, **Cancel**, and **Complete** once the session time has passed. Completing opens a box for optional **notes for the student** (up to 1,000 characters), which the student reads on their Mentorship page.
  - **Recently completed** (last 90 days): the lecturer's notes (**Add notes** / **Edit notes** at any time) and the student's star rating and comment, with the lecturer's average rating.
- Rules enforced on the server:
  - valid status transitions only
  - future dates only
  - no two approved sessions within 60 minutes of each other

### 6.2 Enter Marks — [enter_marks.php](lecturer/enter_marks.php)
- A **subject picker** for lecturers with several subjects.
- Only the lecturer's own active subjects; any other `subject_id` is refused.
- The grid lists the **students enrolled** this semester, with filter tabs by academic level.
- Four mark inputs per student. **Blank = not assessed yet.** The total and status pill appear once all four marks are entered.
- The header shows the subject's **weights** this semester and a **Results CSV** download for the subject ([lecturer/export.php](lecturer/export.php); only subjects the lecturer teaches this semester).
- Clear notices when no semester is active or no students are enrolled.

### 6.3 Save Marks — [actions/save_marks.php](actions/save_marks.php)
- Checks the CSRF token, subject ownership, that the subject isn't archived, and that a semester is active.
- Only enrolled students are processed. Each mark must be 0–100 or blank; a row with an invalid value is skipped and counted.
- Unchanged rows are skipped. Clearing a row that had marks is allowed and audited.
- The save is an **atomic upsert** keyed on (student, subject, semester). The total and status are not stored: the `predictions` view calculates them once all four marks are complete.
- The audit entry records old → new values.
- Everything runs in one transaction.
- **Marks emails** ([includes/marks_mail.php](includes/marks_mail.php)): each student whose marks changed gets one email with that subject's four marks as they now stand (with weights), the result once all four are in, and a link to the subject page, unless they switched marks emails off in My Details. The lecturer's page is sent first and the emails go out after it, so saving a large class never waits on the mail server. Unchanged rows send nothing. The CSV upload does the same.

### 6.4 CSV Upload — [csv_upload.php](lecturer/csv_upload.php)
- The **template is pre-filled** with the lecturer's enrolled roster and existing marks.
- Columns are matched by **header name**:
  - column order doesn't matter, and extra columns are ignored
  - Excel's BOM is stripped
  - `.CSV` in any case is accepted
  - blank lines are skipped
- **Row checks:**
  - student ID and subject code must be present
  - marks must be 0–100 or blank (text is rejected, never turned into 0)
  - a blank cell keeps the mark already saved, so a sheet with only some columns filled in never erases the others; marks are cleared only in the Enter Marks grid
  - the subject must be one of the lecturer's active subjects
  - the student must exist and be enrolled this semester
- Saved through the same routine as the grid, in **one transaction**.
- **Report:** saved, already up to date, and rejected rows with reasons.

### 6.5 Announcements — [announcements.php](lecturer/announcements.php)
- Post a short notice (title up to 120 characters, message up to 1,000, plain text with line breaks) to one of the classes the lecturer teaches this semester.
- Every student enrolled in that class gets it in the notification bell, and sees it on their dashboard and on the subject page.
- **Edit** (students see it marked "edited"; no second notification) and **Delete** (unread notifications about it are removed too). Only the lecturer who teaches the class now can post to it or change its announcements. Posting, editing and deleting are audited.
- Rules and storage: [includes/announcements.php](includes/announcements.php), table `subject_announcements` (migration 021).

### 6.6 Audit Trail — [audit_trail.php](lecturer/audit_trail.php)
- The lecturer's own 200 most recent audit entries.


### 6.7 Lecturer tools (migration 023)
- **Dashboard To do:** mentoring requests to answer, classes with marks still to enter, flagged students not yet emailed, CLOs needing a CQI action. Each flagged student has **Invite to mentoring** (a bell notification with the lecturer's office hours). Mentoring moved to its own page.
- **My Classes** ([my_classes.php](lecturer/my_classes.php)): a card per current class with marks-entry progress, average, pass rate, at risk and fail, and links to Marks, Report, CSV and Announce; then **Past semesters** with each class's average and pass rate.
- **Class report** ([class_report.php](lecturer/class_report.php)): charts (results, average per assessment, total score bands), the result sheet with class averages, **Print / PDF** with a signature line, for any semester the lecturer taught the class. **Submit final marks** locks a current class once every mark is in (`class_marks_locks`); the grid and CSV upload then refuse changes, and the admin office is notified and can **Unlock** on Reports.
- **Student page** ([student.php](lecturer/student.php)): a student the lecturer teaches or taught: marks in the lecturer's subjects, current early warnings and whether they were emailed, mentoring sessions with the lecturer, email link. Student IDs on the grid and report open it.
- **Enter Marks:** total and status update while typing; a count of changed, unsaved students and a warning before leaving with unsaved marks; Enter moves down to the next student; search by name or ID and sort by name, total or status.
- **Mentoring** ([mentoring.php](lecturer/mentoring.php)): requests, upcoming and all completed sessions, and weekly **office hours** (`lecturer_office_hours`). Once any are set, students can only book inside them.
- **Announcements:** send to the whole class, only students at risk (At Risk, Fail or an early warning), or ticked students (`subject_announcement_recipients`); **Pin** to the top; optional **Show until** date, after which students no longer see it.
- **Audit Trail:** filter by date range, action and text; CSV download.

---

## 7. Student Portal (`student/`)

Sidebar: Dashboard · What-If Calculator · Mentorship · My Transcript · My Details · Getting Started · Change Password · Logout. (Contact Admin is "Support" in the footer.)

### 7.1 Dashboard — [student_dashboard.php](student/student_dashboard.php)
- **Needs your attention** (top): failed or below-pass subjects and early warnings, each with a **Book help** button that opens Mentorship with that subject searched ([includes/student_help.php](includes/student_help.php)).
- **Profile card** and **stat tiles:** CGPA, credits earned, subjects passed this semester, and the next mentoring session.
- **Results for the active semester:** every enrolled subject, marks so far ("Not marked yet" if not assessed), an animated total bar, and the status (Pending until complete, with the projected total and what it is still waiting for). Each subject shows its CLO pills: attained ✓, not attained ✗, or not assessed yet. The subject code opens the **subject page**.
- **Announcements:** the latest four from this semester's lecturers, newest first, marked **New** for three days.
- **My Progress Across Semesters:** GPA and CGPA per semester (trend chart once two semesters have grades), average score, subjects graded and the change from the previous semester ([includes/progress.php](includes/progress.php), the same rules as the transcript).
- Each mark shows the subject's weight for it (e.g. ×40%).
- **Programme Learning Outcomes:** radar chart of the student's cumulative score on each PLO against its target.
- **Mid-semester outlook:** for each subject without a final-exam mark, the projected total, the final-exam score needed to pass, and the reasons for any warning, with a link to book mentorship.

### 7.2 What-If Calculator — [predict.php](student/predict.php)
- Lists only the student's own **enrolled, active** subjects this semester.
- The official assignment, midterm and attendance marks for this semester load and are locked, together with the **subject's weights**, so the calculator matches the official total.
- Try final-exam values to see:
  - the projected total, bar, status, advice and weighted breakdown
  - **what the final exam needs for each grade** (A+ down to C, the pass mark highlighted): the mark needed, "Already reached" or "Out of reach", once assignment, midterm and attendance are filled in
  - the **grade and grade points** of the projected total, and what it would make this semester's GPA and the CGPA (graded subjects only, as on the transcript)
  - a warning pop-up if the projection is At Risk or Fail
  - **learning outcome impact**: each CLO's score and whether it is attained, updating as the final-exam value changes
  - a **BE warning** when attendance is below 80%
- A subject that is already finished (final exam marked) shows its official result and can't be changed. `predict.php?subject=<id>` opens with that subject chosen (the subject page links here).
- **CGPA goal planner:** the GPA the next credit hours need for a target CGPA.
- Nothing is saved.

### 7.3 Mentorship — [mentorship.php](student/mentorship.php)
- At-Risk / Fail alerts for this semester, and **early warnings** for subjects whose final exam isn't marked yet, with the reasons.
- **Find a mentor** for an enrolled subject: every lecturer can be booked, and the lecturer who teaches that subject this semester is listed first and marked **Recommended**. Lecturers are the only mentors (students don't mentor students; the database accepts only a lecturer as a session's mentor).
- **Book** (checked on the server):
  - the mentor must be valid for that subject
  - the date must be in the future and at most 180 days ahead
  - notes up to 500 characters
  - no duplicate open request
  - the mentor must not be busy within 60 minutes of the time
- **My Sessions:** status list (Pending, Approved, Completed, Declined, Cancelled). **Cancel** is available while Pending or Approved; **Add to calendar** (.ics) for upcoming approved sessions.
- **Session feedback:** a completed session shows the lecturer's notes, and **Rate this session** (1 to 5 stars and an optional comment up to 500 characters; **Change rating** later). Only the student's own completed sessions can be rated; the lecturer is told.

### 7.4 Transcript — [transcript.php](student/transcript.php)
- Printable (Print / Save as PDF). Header shows student details, programme, **intake** (first semester) and **number of semesters**, all taken from the data.
- **One block per semester:** code, course, credits (from the subject), grade, GP, Pass/Fail and Remarks.
- **Remarks:** "BE" (Barred from Examination) when attendance is below 80%; otherwise "At Risk" for passing scores of 50–59. "Pending", shown with the grade **GP**, for incomplete marks, which are excluded from the GPA.
- **Summary for each semester:**
  - total weightage and grade points
  - GPA = Σ(GP × credits) ÷ Σ(credits)
  - cumulative weightage, grade points and **CGPA**
- **PLO attainment (cumulative):** score, target and Attained / Not Attained for each PLO.
- Grade scale: A+ ≥90, A ≥80, A- ≥75, B+ ≥70, B ≥65, B- ≥60, C+ ≥55, C ≥50, D+ ≥45, D ≥40, F <40.
- D+ and D (40–49) are graded results that earn grade points (1.50 and 1.00) and count towards GPA/CGPA, even though the status band for under 50 is Fail and Pass/Fail shows Fail. This follows Nilai University's grading scale and is intended.

### 7.5 Subject Page — [subject.php](student/subject.php)
- `subject.php?id=<subject>` (optionally `&sem=<semester>` for a subject taken more than once): everything about one subject in one place. Only the student's own subjects open; anything else returns to the dashboard.
- **My marks:** each assessment's weight, mark ("Not marked yet") and points (mark × weight), and the points so far.
- **Still to come** (unfinished): the assessments not marked yet, and the **final exam needed for each grade** once the coursework is in. **Final result** (finished): total, status, letter grade and grade points.
- **Outlook before the final exam** (early warning), **announcements** for the subject, the **lecturer** with their email, **what the subject tests** (each CLO, what assesses it, the student's score), and the student's **mentoring sessions** for it.
- **Book help** and **Try scores in What-If** for this semester's subjects.

### 7.6 My Details — [profile.php](student/profile.php)
- **Contact details** the student keeps up to date: phone number (7–15 digits, optional +, spaces, dashes, brackets) and a personal email (not the university one). Both optional; changes are audited; the admin sees them on View Student.
- **Email settings:** "Email me when my marks are posted" (on by default). Early warnings are always emailed; the bell is always told.
- The student record (name, ID, programme, year, university email) is shown read-only: the admin office keeps it.

---

## 8. Shared Modules (`includes/`, `assets/`)

| Module | Purpose |
|---|---|
| `config/config.php` + `env.php` | Bootstrap: loads secrets from `env.php`, sets one timezone for PHP and MySQL, hides errors in production, shows a friendly 500 page for anything unexpected, connects as the least-privilege `spts_app` user. `h()` escaping helper. |
| `session.php` / `session_check.php` | Hardened session start, idle timeout, folder-based role gate, forced password change |
| `sidebar.php`, `page_start.php` / `page_end.php` | Shared navigation, and the page frame used by the newer admin pages |
| `csrf.php` | One token per session, timing-safe check |
| `grading.php` | Formula, component weights, status thresholds, colours |
| `early_warning.php` | Mid-semester projection (coursework blended with the student's earlier average, or the class average), attendance bar, class comparison, plain-language risk reasons |
| `obe.php` | Default CLOs, CLO and PLO attainment for a student, a class and the institution, CQI actions |
| `marks.php` | Mark parsing and validation, enrolment check, the shared save routine with audit |
| `mentorship.php` | Mentor eligibility, date and clash checks, status transitions, lecturer notes and student ratings |
| `marks_mail.php` | "Marks updated" emails, sent after the lecturer's page is answered |
| `announcements.php` | Subject announcements: validation, posting with notifications, the student list |
| `student_help.php` | A student's "needs your attention" list and next mentoring session |
| `progress.php` | GPA/CGPA history, the transcript grade scale, and the final exam each grade needs |
| `academic_level.php` | Student ID format, level detection, programme catalogue, profile validation |
| `passwords.php` | Password policy and temporary passwords |
| `login_throttle.php` | Rate limiting for login and for reset requests |
| `semester.php` | Active semester lookup |
| `no_student_profile.php` | Message for student accounts with no profile |
| `assets/js/theme-toggle.js` | Dark/light mode, switched in place without reloading (charts redraw through `sptsOnThemeChange`), remembered in `localStorage` and followed by other open tabs |

`config/`, `includes/` and `database/` are blocked from direct web access by `.htaccess`.

### One-time setup scripts (`tools/`)
`create_admin.php`, `create_lecturer.php` and `add_subject_data.php` each lock themselves once data exists. The default accounts they create must change their password at first login.

`seed_demo_history.php` (command line only, never from a browser) adds two past semesters named "Demo — …" with generated marks for every student, so progress trends, early-warning history and the accuracy page have data to show. `--remove` deletes them with their enrolments and marks.

### Automated tests (`tests/`)
End-to-end suites run against a local copy (`python tests/run_all.py`): every page per role, Contact Admin and account recovery, assessment weights, early-warning and marks emails (through a local fake mail server), CSV exports, and the student features (subject page, grade targets, My Details, session feedback, announcements). See [tests/README.md](tests/README.md). The folder is blocked from the web.

---

## 9. Security Features Summary

1. Prepared statements for all input-driven queries
2. bcrypt password hashes, a shared password policy, and temporary passwords that must be replaced
3. CSRF tokens on every state-changing form, including logout
4. Output escaping with `h()` everywhere, including CSV error messages
5. Folder-based role access control, plus object-level checks:
   - lecturer ↔ subject ownership for the grid and CSV
   - enrolment checks
   - mentor ↔ subject eligibility
   - session ownership
6. Session hardening: regeneration on login and password change, HttpOnly/SameSite cookies, 30-minute idle timeout
7. Rate limiting on login and Contact Admin requests, plus a honeypot field on the public form
8. Admin-verified password resets that never confirm whether an account exists: a support request never changes an account; the admin records how they verified the person before issuing a one-time temporary password
9. Transactions for registration, mark saves, CSV uploads, enrolments and subject changes
10. Least-privilege database account; internal folders blocked from the web
11. Soft delete for subjects; history kept when lecturers are deleted (SET NULL plus stored names)
12. Audit trail with old → new values, visible to admins across all lecturers

---

## 10. Fault Fixes Applied (September 2026)

| # | Fault | Fix |
|---|---|---|
| 1 | Anyone could reset any password with email + name | Reset now files a request; an admin issues a temporary password; rate-limited; generic reply |
| 2 | CSV let any lecturer grade any subject | Ownership, archive and enrolment checks on every row |
| 3 | No way to change a password; default `admin123` | Change Password for all roles; temporary passwords forced to change; admins can create admins; the existing default admin was flagged to change at next login |
| 4 | Grid couldn't save partial marks | Blank = NULL; the result is computed once all 4 marks exist |
| 5 | CSV turned blanks and text into 0 | Blank = not assessed; text rejected with a reason |
| 6 | CSV crashes (extra columns, BOM, `.CSV`, empty file), no transaction | Header-based mapping, BOM strip, case-insensitive extension, empty-file message, one transaction |
| 7 | Transcript maths wrong / hard-coded | Real per-semester GPA and cumulative CGPA; GP for pending; At Risk in Remarks; real intake and semester count |
| 8 | Archive / duplicate-code crash, no restore or rename | Clear duplicate messages, Restore, Edit modal |
| 9 | Archived subjects still offered | Hidden from the grid, CSV, What-If, Mentorship and dashboard chart |
| 10 | Deleting a lecturer erased audit and session history | SET NULL foreign keys and stored names; upcoming sessions declined; past teaching assignments kept with the lecturer's name (migration 017) |
| 11 | No enrolment; every student on every grid | Enrolments page; grid, CSV, stats and student pages use enrolments |
| 12 | Semesters not linked to data | `semester_id` on marks and results; Semesters page; transcript by semester |
| 13 | Weak mentorship validation, no cancel or reschedule | Full server checks, clash detection, student Cancel, lecturer Reschedule and Cancel |
| 14 | Registration accepted bad email, ID and programme; leaked DB errors | Server-side validation; generic error text |
| 15 | Lecturers could open student pages | Folder-based role gate |
| 16 | Weak audit trail, no admin view | Only real changes logged, with old → new values; admin Audit Log page |
| 17 | Duplicate mark rows possible | UNIQUE (student, subject, semester) and atomic upserts |
| 18 | Peer-mentor flag did nothing | Peer mentors appear in search and get a request inbox |
| 19 | "Lowest score" wrong with zero scores | Stats use graded subjects only; a 0 counts |
| 20 | "Remember me" did nothing | Removed |
| 21 | CSV template IDs in the wrong format | Template pre-filled with the real roster |
| 22 | 404 page broke in subfolders | Absolute paths, dark mode, dashboard link |
| 23 | GET logout, no session timeout | POST + CSRF logout, 30-minute idle timeout, hardened cookies |
| 24 | Root DB user; CDN-only styling | `spts_app` least-privilege user; Bootstrap, icons and Chart.js served locally; internal folders blocked |
| 25 | Unused `password_resets` table; missing `uploads/` in README | The table now powers reset requests; README rewritten |

Also fixed along the way:
- **Subject picker on Enter Marks.** Lecturers with several subjects previously couldn't reach any subject but the first.
- **Admin's own name overwritten** in the top bar after adding a lecturer.
- **Inflated counts** from double LEFT JOINs on the admin student lists.
- **Student account with no profile** now shows a clear message instead of broken pages.

### Remaining limitations
- Password resets always go through an admin who verifies the person (by design); there is no self-service email reset link.
- Google Fonts (Inter) still loads from the internet. Offline, pages fall back to the system font.
- The `.htaccess` 404 path contains the folder name `student_prediction`.

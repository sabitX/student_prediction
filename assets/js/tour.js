// Guided tour for students and lecturers: the first time someone opens a
// page, a few steps highlight its main parts. Seen tours are remembered
// per user in localStorage; the "?" button in the topbar replays them.
// Steps whose element isn't on the page show as a centred card instead.
(function () {
    var btn = document.getElementById('tourBtn');
    if (!btn) return;
    var role = btn.dataset.role, user = btn.dataset.user;
    var page = (location.pathname.split('/').pop() || '').replace('.php', '');
    var NAV = '.sidebar .nav-item.active', BELL = '.topbar .notif', MAIN = '.main-content .card', TABLE = '.main-content table';

    var T = {
        student: {
            student_dashboard: [
                [null, 'Welcome to your dashboard', 'This is your home page. Every subject you take this semester is listed here with your live marks and status.'],
                [MAIN, 'Your subjects at a glance', 'Each subject shows your weighted total and a status: Excellent, Pass, At Risk or Fail. Open one to see the full breakdown.'],
                [BELL, 'Notifications', 'New marks, early warnings, announcements and mentoring updates arrive here.'],
                ['.sidebar', 'Your menu', 'Subjects, What-If Calculator, Mentorship, Transcript and your details are all here.'],
                ['#tourBtn', 'Need a refresher?', 'Press this button on any page to replay its tour.']
            ],
            subject: [
                [null, 'Subject page', 'Everything about one subject: each assessment mark, your total and your status.'],
                [MAIN, 'Marks breakdown', 'Assignment, midterm, final exam and attendance, with the weight each one carries.'],
                [null, 'Grade target and announcements', 'Set the grade you are aiming for to see what you still need, and read your lecturer\'s announcements for this subject.']
            ],
            predict: [
                [null, 'What-If Calculator', 'Try different final exam scores and see what your final result would be, before the exam happens.'],
                [MAIN, 'Try a score', 'Pick a subject, enter a possible score and the result updates straight away.']
            ],
            mentorship: [
                [null, 'Mentorship', 'Book a session with your mentor when you need help with your studies.'],
                [MAIN, 'Book a session', 'Choose a date and time within your mentor\'s office hours. You\'ll be notified when it is confirmed.'],
                [TABLE, 'Your sessions', 'Upcoming and past sessions, with notes and feedback.']
            ],
            transcript: [
                [null, 'Transcript', 'Your results for every semester in one place. You can download or print it.']
            ],
            profile: [
                [null, 'My Details', 'Keep your phone number and personal email up to date, and choose whether marks are emailed to you.']
            ],
            contact_admin: [
                [null, 'Support', 'Send a request to the admin office, for example if your details are wrong. You can follow its status here.']
            ]
        },
        lecturer: {
            lecturer_dashboard: [
                [null, 'Welcome to your dashboard', 'A summary of your teaching this semester: your classes, students at risk and what needs doing.'],
                [MAIN, 'To do', 'Marks to enter, students to follow up and requests waiting for you show up here first.'],
                [BELL, 'Notifications', 'Mentoring requests, bookings and system messages arrive here.'],
                ['.sidebar', 'Your menu', 'My Classes, Enter Marks, Mentoring, Announcements and the Audit Trail.'],
                ['#tourBtn', 'Need a refresher?', 'Press this button on any page to replay its tour.']
            ],
            my_classes: [
                [null, 'My Classes', 'Every class you teach this semester, with progress on marks and how many students are at risk.'],
                [MAIN, 'Open a class', 'Go straight to entering marks or to the class report.']
            ],
            enter_marks: [
                [null, 'Enter Marks', 'Fill in the whole class in one grid. Totals and status update as you type.'],
                [TABLE, 'The grid', 'Press Enter to move down a column. Unsaved changes are counted, and you are warned before leaving the page.'],
                [null, 'Save once', 'Save all rows with one click. When the class is submitted from the class report, the marks lock.']
            ],
            csv_upload: [
                [null, 'CSV upload', 'Upload a whole class\'s marks from a spreadsheet. Download the template first so the columns match.']
            ],
            class_report: [
                [null, 'Class report', 'Results, grade spread and students at risk for one class.'],
                [null, 'Submit marks', 'When every mark is complete, submit the class. This locks the marks; only an administrator can unlock them.']
            ],
            student: [
                [null, 'Student overview', 'One student\'s marks across your subjects, early warnings and mentoring history.']
            ],
            mentoring: [
                [null, 'Mentoring', 'Manage your mentees, session requests and office hours.'],
                [MAIN, 'Office hours', 'Set the times students may book. Bookings outside them are refused.'],
                [TABLE, 'Sessions', 'Accept, decline or complete sessions and add notes.']
            ],
            announcements: [
                [null, 'Announcements', 'Post to a whole class, to students at risk only, or to students you pick.'],
                [MAIN, 'Options', 'Pin important posts to the top, and choose a date after which a post is hidden.']
            ],
            audit_trail: [
                [null, 'Audit Trail', 'Every change to marks is recorded here. Filter it, or export it as CSV.']
            ],
            contact_admin: [
                [null, 'Support', 'Send a request to the admin office and follow its status.']
            ]
        }
    };

    // One journey through the main pages; the last step of each page
    // offers the next page, which opens with ?tour=1 and carries on.
    var JOURNEY = {
        student:  [['student_dashboard', 'Dashboard'], ['predict', 'What-If Calculator'], ['mentorship', 'Mentorship'], ['transcript', 'Transcript'], ['profile', 'My Details']],
        lecturer: [['lecturer_dashboard', 'Dashboard'], ['my_classes', 'My Classes'], ['mentoring', 'Mentoring'], ['announcements', 'Announcements'], ['audit_trail', 'Audit Trail']]
    }[role] || [];
    var jpos = JOURNEY.map(function (j) { return j[0]; }).indexOf(page);
    var nextPage = jpos > -1 && jpos < JOURNEY.length - 1 ? JOURNEY[jpos + 1] : null;
    var forced = /[?&]tour=1/.test(location.search);
    var steps = (T[role] || {})[page];
    if (!steps) { btn.hidden = true; return; }
    var key = 'spts-tour:' + user + ':' + page;
    var i = 0, box, hole, last;

    function el(sel) { var e = sel && document.querySelector(sel); return e && e.offsetParent !== null ? e : null; }
    function close(done) {
        if (box) { box.remove(); hole.remove(); }
        box = null;
        document.removeEventListener('keydown', onKey);
        window.removeEventListener('resize', place);
        try { localStorage.setItem(key, '1'); } catch (e) {}
        if (last) last.focus();
    }
    function onKey(e) {
        if (e.key === 'Escape') close();
        else if (e.key === 'ArrowRight') go(1);
        else if (e.key === 'ArrowLeft') go(-1);
    }
    function place() {
        var s = steps[i], target = el(s[0]);
        if (target) {
            target.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            var r = target.getBoundingClientRect(), pad = 6;
            hole.style.cssText = 'top:' + (r.top - pad) + 'px;left:' + (r.left - pad) + 'px;width:' + (r.width + pad * 2) + 'px;height:' + (Math.min(r.height, window.innerHeight - 40) + pad * 2) + 'px';
            hole.classList.remove('tour-hole-none');
            hole.classList.remove('tour-pulse'); void hole.offsetWidth; hole.classList.add('tour-pulse');
            var bw = Math.min(340, window.innerWidth - 24), bh = box.offsetHeight;
            var top = r.bottom + 14 + bh < window.innerHeight ? r.bottom + 14 : Math.max(12, r.top - bh - 14);
            if (r.height > window.innerHeight - 200) top = window.innerHeight - bh - 20;
            var left = Math.min(Math.max(12, r.left), window.innerWidth - bw - 12);
            box.style.cssText = 'top:' + top + 'px;left:' + left + 'px;width:' + bw + 'px';
        } else {
            hole.classList.add('tour-hole-none'); hole.classList.remove('tour-pulse');
            box.style.cssText = 'top:50%;left:50%;transform:translate(-50%,-50%);width:' + Math.min(380, window.innerWidth - 24) + 'px';
        }
    }
    function render() {
        var s = steps[i];
        box.innerHTML = '<div class="tour-step">' + (i + 1) + ' of ' + steps.length + '</div>' +
            '<h2 class="tour-title" id="tourTitle"></h2><p class="tour-text"></p>' +
            (jpos > -1 ? '<div class="tour-journey"><span style="width:' + Math.round(((jpos + (i + 1) / steps.length) / JOURNEY.length) * 100) + '%"></span></div><div class="tour-journey-label">Tour of SPTS: page ' + (jpos + 1) + ' of ' + JOURNEY.length + '</div>' : '') +
            '<div class="tour-dots">' + steps.map(function (_, n) { return '<span class="' + (n === i ? 'on' : '') + '"></span>'; }).join('') + '</div>' +
            '<div class="tour-actions"><button type="button" class="tour-skip">Skip tour</button><span>' +
            (i > 0 ? '<button type="button" class="tour-back">Back</button>' : '') +
            '<button type="button" class="tour-next">' + (i < steps.length - 1 ? 'Next' : nextPage ? 'Next: ' + nextPage[1] + ' \u2192' : jpos > -1 ? 'Finish tour' : 'Got it') + '</button></span></div>';
        box.querySelector('.tour-title').textContent = s[1];
        box.querySelector('.tour-text').textContent = s[2];
        box.querySelector('.tour-skip').onclick = function () {
            try { localStorage.setItem('spts-tour-off:' + user, '1'); } catch (e) {}   // no more automatic tours
            close();
        };
        box.querySelector('.tour-next').onclick = function () { go(1); };
        if (i > 0) box.querySelector('.tour-back').onclick = function () { go(-1); };
        place();
        box.querySelector('.tour-next').focus();
    }
    function go(d) {
        i += d;
        if (i >= steps.length) {
            close();
            if (nextPage) location.href = nextPage[0] + '.php?tour=1';
            else if (jpos === JOURNEY.length - 1) celebrate();
            return;
        }
        if (i < 0) i = 0;
        render();
    }
    function celebrate() {
        var c = document.createElement('div');
        c.className = 'tour-box tour-done'; c.setAttribute('role', 'status');
        c.style.cssText = 'top:50%;left:50%;transform:translate(-50%,-50%);width:' + Math.min(360, window.innerWidth - 24) + 'px';
        c.innerHTML = '<div class="tour-done-icon"><i class="bi bi-patch-check-fill"></i></div><h2 class="tour-title">You\'re all set!</h2>' +
            '<p class="tour-text">That\'s the tour. Press the <strong>?</strong> button on any page to see its tips again.</p>' +
            '<div class="tour-actions"><span></span><button type="button" class="tour-next">Start using SPTS</button></div>';
        document.body.appendChild(c);
        c.querySelector('.tour-next').onclick = function () { c.remove(); };
        c.querySelector('.tour-next').focus();
        try { localStorage.setItem('spts-tour-done:' + user, '1'); } catch (e) {}
    }
    function start() {
        if (box) return;
        last = document.activeElement;
        i = 0;
        hole = document.createElement('div'); hole.className = 'tour-hole';
        box = document.createElement('div'); box.className = 'tour-box';
        box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); box.setAttribute('aria-labelledby', 'tourTitle');
        document.body.append(hole, box);
        document.addEventListener('keydown', onKey);
        window.addEventListener('resize', place);
        render();
    }
    btn.addEventListener('click', start);
    var seen = false;
    try { seen = localStorage.getItem(key) === '1'; } catch (e) {}
    var off = false;
    try { off = localStorage.getItem('spts-tour-off:' + user) === '1' || localStorage.getItem('spts-tour-done:' + user) === '1'; } catch (e) {}
    if (forced) history.replaceState(null, '', location.pathname + location.search.replace(/([?&])tour=1(&|$)/, '$1').replace(/[?&]$/, ''));
    if (forced || (!seen && !off)) setTimeout(start, forced ? 300 : 600);
})();

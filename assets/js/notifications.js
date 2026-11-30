// SPTS — Notification bell (top bar of every signed-in page).
// Markup: includes/page_start.php. Data: notifications/api.php.
//
//  • The panel loads the newest 20 (All / Unread) each time it opens.
//  • Clicking a notification marks it read and opens the page it is about.
//  • Each one can be marked read / unread or removed; "Mark all as read".
//  • Every 30 seconds (only while the tab is visible) the bell checks for
//    new ones. That check is passive on the server, so it never keeps an
//    idle session alive. Something new rings the bell and shows a toast.
(function () {
    'use strict';

    var POLL_MS = 30000;

    function init() {
        var root = document.querySelector('[data-notif]');
        if (!root || !window.fetch) return;

        var api      = root.getAttribute('data-api');
        var csrf     = root.getAttribute('data-csrf');
        var base     = api.replace(/notifications\/api\.php$/, '');   // "../"
        var toggle   = root.querySelector('.notif-toggle');
        var badge    = root.querySelector('.notif-badge');
        var bell     = toggle.querySelector('.bi');
        var panel    = root.querySelector('.notif-panel');
        var list     = panel.querySelector('.notif-list');
        var readAll  = panel.querySelector('[data-notif-readall]');
        var tabs     = Array.prototype.slice.call(panel.querySelectorAll('.notif-tab'));
        var docTitle = document.title.replace(/^\(\d+\+?\)\s*/, '');

        var state = {
            filter:   'all',
            unread:   parseInt(badge.textContent, 10) || 0,
            latestId: null,      // newest id seen; null until the first check
            stopped:  false,     // signed out / unavailable: stop asking
            timer:    null
        };

        // ── Server calls ────────────────────────────────────────────
        function handle(res) {
            var isJson = (res.headers.get('content-type') || '').indexOf('application/json') !== -1;
            if (res.status === 401 || !isJson) {
                // Signed out or timed out (or sent to the login page).
                stop();
                throw new Error('signed_out');
            }
            return res.json().then(function (data) {
                if (!res.ok) {
                    if (res.status === 503) stop();
                    throw new Error(data.error || 'error');
                }
                return data;
            });
        }
        function get(params) {
            return fetch(api + '?' + new URLSearchParams(params).toString(), {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            }).then(handle);
        }
        function post(params) {
            var body = new FormData();
            body.append('csrf_token', csrf);
            Object.keys(params).forEach(function (k) { body.append(k, params[k]); });
            return fetch(api, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true }).then(handle);
        }

        // ── Badge / count ───────────────────────────────────────────
        function setUnread(n) {
            state.unread = Math.max(0, n | 0);
            var label = state.unread > 99 ? '99+' : String(state.unread);
            badge.textContent = label;
            badge.hidden = state.unread === 0;
            bell.className = 'bi ' + (state.unread ? 'bi-bell-fill' : 'bi-bell');
            toggle.setAttribute('aria-label', 'Notifications' + (state.unread ? ', ' + label + ' unread' : ''));
            readAll.disabled = state.unread === 0;
            document.title = (state.unread ? '(' + label + ') ' : '') + docTitle;
        }
        function sync(data) {
            if (typeof data.unread === 'number') setUnread(data.unread);
            if (typeof data.latest_id === 'number' && (state.latestId === null || data.latest_id > state.latestId)) {
                state.latestId = data.latest_id;
            }
        }

        // ── Rendering ───────────────────────────────────────────────
        function el(tag, cls, text) {
            var node = document.createElement(tag);
            if (cls) node.className = cls;
            if (text !== undefined && text !== null) node.textContent = text;
            return node;
        }
        function icon(name) {
            var i = el('i', 'bi ' + name);
            i.setAttribute('aria-hidden', 'true');
            return i;
        }

        function showState(kind) {
            list.textContent = '';
            var li = el('li', 'notif-state');
            var content = {
                loading: ['bi-hourglass-split', 'Loading…', ''],
                error:   ['bi-wifi-off', 'Couldn’t load notifications', 'Check your connection and try again.'],
                empty:   ['bi-bell-slash', 'No notifications yet', 'Updates about your work in SPTS will appear here.'],
                caught:  ['bi-check2-circle', 'You’re all caught up', 'No unread notifications.']
            }[kind];
            li.appendChild(icon(content[0]));
            li.appendChild(el('strong', '', content[1]));
            if (content[2]) li.appendChild(el('span', '', content[2]));
            if (kind === 'error') {
                var retry = el('button', 'notif-link-btn d-block mx-auto mt-2', 'Try again');
                retry.type = 'button';
                retry.addEventListener('click', load);
                li.appendChild(retry);
            }
            list.appendChild(li);
        }

        function emptyCheck() {
            if (!list.querySelector('.notif-item')) showState(state.filter === 'unread' ? 'caught' : 'empty');
        }

        function itemNode(n) {
            var li = el('li', 'notif-item' + (n.is_read ? '' : ' is-unread'));
            li.tabIndex = 0;
            li.setAttribute('data-id', n.id);
            if (n.link) li.setAttribute('data-link', n.link);

            var ic = el('div', 'notif-icon t-' + n.type);
            ic.appendChild(icon(n.icon));
            li.appendChild(ic);

            var text = el('div', 'notif-text');
            text.appendChild(el('div', 'notif-title', n.title));
            if (n.body) text.appendChild(el('div', 'notif-body', n.body));
            var meta = el('div', 'notif-meta', n.label + ' · ' + n.age);
            meta.title = n.when;
            text.appendChild(meta);
            li.appendChild(text);

            var srState = el('span', 'visually-hidden', n.is_read ? '' : ' (unread)');
            text.firstChild.appendChild(srState);
            li.appendChild(el('span', 'notif-dot'));

            var actions = el('div', 'notif-actions');
            var mark = el('button', 'notif-action is-mark');
            mark.type = 'button';
            actions.appendChild(mark);
            var remove = el('button', 'notif-action is-remove');
            remove.type = 'button';
            remove.title = 'Remove';
            remove.setAttribute('aria-label', 'Remove notification');
            remove.appendChild(icon('bi-x-lg'));
            actions.appendChild(remove);
            li.appendChild(actions);
            paintRead(li, n.is_read);
            return li;
        }

        function paintRead(li, isRead) {
            li.classList.toggle('is-unread', !isRead);
            var mark = li.querySelector('.is-mark');
            mark.textContent = '';
            mark.appendChild(icon(isRead ? 'bi-envelope' : 'bi-check2'));
            mark.title = isRead ? 'Mark as unread' : 'Mark as read';
            mark.setAttribute('aria-label', mark.title);
            var sr = li.querySelector('.notif-title .visually-hidden');
            if (sr) sr.textContent = isRead ? '' : ' (unread)';
        }

        // ── Loading the list ────────────────────────────────────────
        var loadSeq = 0;
        function load() {
            var seq = ++loadSeq;
            if (!list.querySelector('.notif-item')) showState('loading');
            var params = { action: 'list' };
            if (state.filter === 'unread') params.filter = 'unread';
            return get(params).then(function (data) {
                if (seq !== loadSeq) return;
                sync(data);
                list.textContent = '';
                data.items.forEach(function (n) { list.appendChild(itemNode(n)); });
                emptyCheck();
            }).catch(function () {
                if (seq === loadSeq) showState('error');
            });
        }

        // ── Actions ─────────────────────────────────────────────────
        function setRead(li, isRead) {
            paintRead(li, isRead);
            return post({ action: isRead ? 'read' : 'unread', id: li.getAttribute('data-id') })
                .then(sync)
                .catch(function () { paintRead(li, !isRead); });
        }

        function openItem(li) {
            var link = li.getAttribute('data-link');
            var wasUnread = li.classList.contains('is-unread');
            var done = wasUnread ? setRead(li, true) : Promise.resolve();
            if (!link) return;
            // Go as soon as it's marked read, or after a short wait at most.
            var went = false;
            function go() { if (!went) { went = true; window.location.href = base + link; } }
            done.then(go, go);
            setTimeout(go, 700);
        }

        list.addEventListener('click', function (e) {
            var li = e.target.closest('.notif-item');
            if (!li) return;
            var btn = e.target.closest('.notif-action');
            if (!btn) { openItem(li); return; }
            e.stopPropagation();
            if (btn.classList.contains('is-remove')) {
                var next = li.nextElementSibling || li.previousElementSibling;
                li.remove();
                post({ action: 'delete', id: li.getAttribute('data-id') }).then(sync).catch(load);
                emptyCheck();
                if (next && next.classList.contains('notif-item')) next.focus(); else toggle.focus();
            } else {
                var nowRead = li.classList.contains('is-unread');
                setRead(li, nowRead);
                if (nowRead && state.filter === 'unread') {
                    li.remove();
                    emptyCheck();
                }
            }
        });
        list.addEventListener('keydown', function (e) {
            var li = e.target.classList && e.target.classList.contains('notif-item') ? e.target : null;
            if (!li) return;
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                openItem(li);
            } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                var sib = e.key === 'ArrowDown' ? li.nextElementSibling : li.previousElementSibling;
                if (sib && sib.classList.contains('notif-item')) sib.focus();
            } else if (e.key === 'Delete') {
                li.querySelector('.is-remove').click();
            }
        });

        readAll.addEventListener('click', function () {
            list.querySelectorAll('.notif-item.is-unread').forEach(function (li) { paintRead(li, true); });
            setUnread(0);
            if (state.filter === 'unread') {
                list.textContent = '';
                emptyCheck();
            }
            post({ action: 'read_all' }).then(sync).catch(load);
        });

        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                state.filter = tab.getAttribute('data-filter');
                tabs.forEach(function (t) { t.setAttribute('aria-selected', t === tab ? 'true' : 'false'); });
                list.textContent = '';
                load();
            });
        });

        // ── Open / close ────────────────────────────────────────────
        function isOpen() { return !panel.hidden; }
        function open() {
            panel.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
            toggle.classList.remove('has-new');
            load();
        }
        function close(refocus) {
            if (!isOpen()) return;
            panel.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
            if (refocus) toggle.focus();
        }
        toggle.addEventListener('click', function () { isOpen() ? close(false) : open(); });
        document.addEventListener('click', function (e) {
            // isConnected: a click on something the panel just removed
            // (a dismissed item, the "Try again" button) isn't "outside".
            if (isOpen() && e.target.isConnected && !root.contains(e.target)) close(false);
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && isOpen()) close(true);
        });

        // ── New notifications while the page is open ────────────────
        var toastNode = null;
        function toast(items, total) {
            if (toastNode) toastNode.remove();
            var n = items[0];
            var t = el('div', 'notif-toast');
            t.setAttribute('role', 'status');
            var ic = el('div', 'notif-icon t-' + (total > 1 ? 'system' : n.type));
            ic.appendChild(icon(total > 1 ? 'bi-bell-fill' : n.icon));
            t.appendChild(ic);
            var text = el('div', 'notif-text');
            text.appendChild(el('div', 'notif-title', total > 1 ? total + ' new notifications' : n.title));
            text.appendChild(el('div', 'notif-body', total > 1 ? 'Latest: ' + n.title : (n.body || n.label)));
            t.appendChild(text);
            var x = el('button', 'notif-toast-close');
            x.type = 'button';
            x.setAttribute('aria-label', 'Dismiss');
            x.appendChild(icon('bi-x-lg'));
            t.appendChild(x);

            function dismiss() {
                t.classList.add('is-leaving');
                setTimeout(function () { t.remove(); }, 250);
                if (toastNode === t) toastNode = null;
            }
            x.addEventListener('click', function (e) { e.stopPropagation(); dismiss(); });
            t.addEventListener('click', function () {
                dismiss();
                if (total === 1 && n.link) {
                    post({ action: 'read', id: n.id }).finally(function () { window.location.href = base + n.link; });
                } else {
                    open();
                }
            });
            document.body.appendChild(t);
            toastNode = t;
            setTimeout(dismiss, 8000);
        }

        function check() {
            if (state.stopped) return;
            get({ action: 'count' }).then(function (data) {
                var before = state.latestId;
                setUnread(data.unread);
                if (before === null) { state.latestId = data.latest_id; return; }
                if (data.latest_id > before) {
                    state.latestId = data.latest_id;
                    get({ action: 'list', after: before }).then(function (fresh) {
                        var unread = fresh.items.filter(function (n) { return !n.is_read; });
                        if (!unread.length) return;
                        toggle.classList.remove('has-new');
                        void toggle.offsetWidth;   // restart the ring animation
                        toggle.classList.add('has-new');
                        if (isOpen()) load(); else toast(unread, unread.length);
                    }).catch(function () {});
                }
            }).catch(function () {});
        }

        function stop() {
            state.stopped = true;
            clearInterval(state.timer);
        }
        function startPolling() {
            clearInterval(state.timer);
            if (!state.stopped) state.timer = setInterval(check, POLL_MS);
        }
        document.addEventListener('visibilitychange', function () {
            if (document.hidden) {
                clearInterval(state.timer);
            } else if (!state.stopped) {
                check();
                startPolling();
            }
        });

        setUnread(state.unread);
        check();          // learns the newest id, so only later ones toast
        startPolling();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

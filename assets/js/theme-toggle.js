// SPTS — Dark mode toggle.
// The saved theme is applied before first paint by a tiny inline script in
// each page's <head>, so there is no flash of the wrong theme. The toggle
// switches the theme on the page in place, without a reload: CSS follows
// data-bs-theme on <html>, and anything a script drew with theme colours
// (Chart.js charts) registers with sptsOnThemeChange() to redraw itself.
// Other open SPTS tabs follow along through the storage event.

var sptsThemeHandlers = [];

// Pages call this with a function that redraws their theme-coloured parts.
function sptsOnThemeChange(fn) {
    if (typeof fn === 'function') sptsThemeHandlers.push(fn);
}

function sptsCurrentTheme() {
    return document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light';
}

function sptsApplyTheme(theme) {
    if (theme === sptsCurrentTheme()) return;
    if (theme === 'dark') {
        document.documentElement.setAttribute('data-bs-theme', 'dark');
    } else {
        document.documentElement.removeAttribute('data-bs-theme');
    }
    sptsSyncThemeIcon();
    sptsThemeHandlers.forEach(function (fn) {
        try { fn(theme); } catch (e) { if (window.console) console.error(e); }
    });
    document.dispatchEvent(new CustomEvent('spts:themechange', { detail: { theme: theme } }));
}

function toggleTheme() {
    var next = sptsCurrentTheme() === 'dark' ? 'light' : 'dark';
    try { localStorage.setItem('spts-theme', next); } catch (e) {}
    sptsApplyTheme(next);
}

// Icon (moon in light mode, sun in dark mode) and the button's spoken name.
function sptsSyncThemeIcon() {
    var dark = sptsCurrentTheme() === 'dark';
    document.querySelectorAll('.theme-toggle-icon').forEach(function (el) {
        el.classList.toggle('bi-sun-fill', dark);
        el.classList.toggle('bi-moon-stars-fill', !dark);
        var button = el.closest('button');
        if (button) {
            button.setAttribute('aria-label', dark ? 'Switch to light mode' : 'Switch to dark mode');
            button.setAttribute('title', dark ? 'Switch to light mode' : 'Switch to dark mode');
        }
    });
}

window.addEventListener('storage', function (e) {
    if (e.key === 'spts-theme') sptsApplyTheme(e.newValue === 'dark' ? 'dark' : 'light');
});

document.addEventListener('DOMContentLoaded', sptsSyncThemeIcon);

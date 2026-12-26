/* Gryphon Backup: cPanel page script.
 * Security notes:
 *  - All text from the server is inserted with textContent (never innerHTML): no XSS.
 *    The only markup parsed here is the fixed SVG icons in ICONS below.
 *  - Requests go to cPanel's own UAPI under the session's /cpsessNNN/ token (CSRF-protected by cPanel).
 *  - Secrets are only ever sent, never received: edit forms leave password fields empty ("keep current").
 */
(function () {
    'use strict';

    var m = location.pathname.match(/^(\/cpsess\d+)\//);
    var BASE = m ? m[1] : '';
    var root = document.getElementById('gcb-app');
    var S = null;
    var refreshTimer = null;
    var inline = null; // set while the first-time setup shows forms inside the page instead of a dialog
    var tab = location.hash.slice(1) || 'overview'; // checked against the tab list in render()
    var restoreDest = null;  // storage shown on the Restore tab
    var restoreCache = {};   // dest id -> last list (shown at once; the storage is read again on open or Refresh)

    var KIND_NAMES = { gdrive: 'Google Drive', onedrive: 'OneDrive', s3: 'Amazon S3', bunny: 'Bunny Storage', ftp: 'FTP / FTPS', sftp: 'SFTP (SSH)' };
    var PROTO_NAMES = { ftps: 'FTPS (explicit TLS, port 21)', ftps_implicit: 'FTPS (implicit TLS, port 990)', sftp: 'SFTP (SSH, port 22)', ftp: 'FTP (not encrypted)' };
    var PROTO_PORTS = { ftps: 21, ftps_implicit: 990, sftp: 22, ftp: 21 };
    var DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    // Fixed, built-in icons (no server data).
    var ICONS = {
        gdrive: '<svg viewBox="0 0 87.3 78"><path d="m6.6 66.85 3.85 6.65c.8 1.4 1.95 2.5 3.3 3.3l13.75-23.8h-27.5c0 1.55.4 3.1 1.2 4.5z" fill="#0066da"/><path d="m43.65 25-13.75-23.8c-1.35.8-2.5 1.9-3.3 3.3l-25.4 44a9.06 9.06 0 0 0 -1.2 4.5h27.5z" fill="#00ac47"/><path d="m73.55 76.8c1.35-.8 2.5-1.9 3.3-3.3l1.6-2.75 7.65-13.25c.8-1.4 1.2-2.95 1.2-4.5h-27.502l5.852 11.5z" fill="#ea4335"/><path d="m43.65 25 13.75-23.8c-1.35-.8-2.9-1.2-4.5-1.2h-18.5c-1.6 0-3.15.45-4.5 1.2z" fill="#00832d"/><path d="m59.8 53h-32.3l-13.75 23.8c1.35.8 2.9 1.2 4.5 1.2h50.8c1.6 0 3.15-.45 4.5-1.2z" fill="#2684fc"/><path d="m73.4 26.5-12.7-22c-.8-1.4-1.95-2.5-3.3-3.3l-13.75 23.8 16.15 28h27.45c0-1.55-.4-3.1-1.2-4.5z" fill="#ffba00"/></svg>',
        onedrive: '<svg viewBox="0 0 64 40"><path d="M50 38H15A12 12 0 0 1 13.2 14.1 16 16 0 0 1 43.5 12.6 12.8 12.8 0 0 1 50 38z" fill="#0078d4"/><path d="M50 38H28L43.5 12.6A12.8 12.8 0 0 1 50 38z" fill="#1490df"/></svg>',
        s3: '<svg viewBox="0 0 48 48"><path d="M8 13l4.5 27c.4 2.6 5.6 5 11.5 5s11.1-2.4 11.5-5L40 13z" fill="#e25444"/><path d="M24 19v26c5.9 0 11.1-2.4 11.5-5L40 13z" fill="#c7402f"/><ellipse cx="24" cy="13" rx="16" ry="6" fill="#f58536"/><ellipse cx="24" cy="13" rx="11.5" ry="3.4" fill="#8c3123"/></svg>',
        ftp: '<svg viewBox="0 0 48 48"><rect x="6" y="7" width="36" height="15" rx="3" fill="#475569"/><rect x="6" y="26" width="36" height="15" rx="3" fill="#64748b"/><circle cx="13" cy="14.5" r="2.2" fill="#4ade80"/><circle cx="13" cy="33.5" r="2.2" fill="#4ade80"/><rect x="20" y="13" width="16" height="3" rx="1.5" fill="#cbd5e1"/><rect x="20" y="32" width="16" height="3" rx="1.5" fill="#cbd5e1"/></svg>',
        sftp: '<svg viewBox="0 0 48 48"><rect x="4" y="7" width="40" height="34" rx="5" fill="#0f172a"/><circle cx="10" cy="12.5" r="1.6" fill="#f87171"/><circle cx="15" cy="12.5" r="1.6" fill="#fbbf24"/><circle cx="20" cy="12.5" r="1.6" fill="#4ade80"/><path d="M12 22l6 5-6 5" stroke="#4ade80" stroke-width="3" fill="none" stroke-linecap="round" stroke-linejoin="round"/><rect x="22" y="30" width="13" height="3" rx="1.5" fill="#e2e8f0"/></svg>',
        bunny: '<svg viewBox="0 0 48 48"><rect x="4" y="4" width="40" height="40" rx="10" fill="#f97316"/><path d="M17 23c-2-6-2-13 1-14s5 6 5 12M31 23c2-6 2-13-1-14s-5 6-5 12" fill="#fff"/><ellipse cx="24" cy="30" rx="10" ry="8" fill="#fff"/><circle cx="20.5" cy="29" r="1.4" fill="#f97316"/><circle cx="27.5" cy="29" r="1.4" fill="#f97316"/></svg>',
        shield: '<svg viewBox="0 0 24 24"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M9 12l2 2 4-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        logo: '<svg viewBox="0 8.5 48 31"><path d="M 16.97 18.19 Q 8.22 14.92 1.00 11.90 Q 10.52 9.37 20.31 12.49 A 15.83 15.83 0 0 0 16.97 18.19 Z" fill="#C9301F"/><path d="M 16.17 23.27 Q 9.16 23.11 3.30 22.54 Q 9.48 18.10 17.20 17.53 A 15.83 15.83 0 0 0 16.17 23.27 Z" fill="#DD4A35"/><path d="M 17.04 28.34 Q 12.91 29.61 9.28 30.25 Q 11.95 25.92 16.17 23.52 A 15.83 15.83 0 0 0 17.04 28.34 Z" fill="#EF6B55"/><path d="M 40.14 14.13 A 12.17 12.17 0 1 0 44.17 23.17 L 33.00 23.17" fill="none" stroke="#23272E" stroke-width="5.00"/><path d="M 43.60 10.29 L 44.35 17.92 L 36.68 17.96 Z" fill="#23272E"/></svg>',
        info: '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12 11v6M12 7.5v.5" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>',
        lock: '<svg viewBox="0 0 24 24"><rect x="5" y="10" width="14" height="10" rx="2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3" fill="none" stroke="currentColor" stroke-width="2"/></svg>',
        unlock: '<svg viewBox="0 0 24 24"><rect x="5" y="10" width="14" height="10" rx="2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M8 10V7a4 4 0 0 1 7.7-1.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
        note: '<svg viewBox="0 0 24 24"><path d="M4 20h4l10.5-10.5a2.1 2.1 0 0 0-3-3L5 17v3z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M13.5 8.5l2 2" stroke="currentColor" stroke-width="2"/></svg>',
        clock: '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
        restore: '<svg viewBox="0 0 24 24"><path d="M4 12a8 8 0 1 0 2.4-5.7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M4 4v4h4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        plus: '<svg viewBox="0 0 24 24"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/></svg>',
        download: '<svg viewBox="0 0 24 24"><path d="M12 4v11m-4.5-4.5L12 15l4.5-4.5M5 19h14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        refresh: '<svg viewBox="0 0 24 24"><path d="M20 12a8 8 0 1 1-2.4-5.7M20 4v4h-4" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        play: '<svg viewBox="0 0 24 24"><path d="M8 5.5v13l10.5-6.5z" fill="currentColor"/></svg>',
        edit: '<svg viewBox="0 0 24 24"><path d="M4 20h4L18.5 9.5a2.1 2.1 0 0 0-3-3L5 17v3z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>',
        trash: '<svg viewBox="0 0 24 24"><path d="M5 7h14M10 7V5h4v2M7 7l1 12h8l1-12M10.5 11v5M13.5 11v5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        plug: '<svg viewBox="0 0 24 24"><path d="M9 3v5M15 3v5M7 8h10v3a5 5 0 0 1-10 0zM12 16v5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        grid: '<svg viewBox="0 0 24 24"><rect x="4" y="4" width="7" height="7" rx="1.5" fill="none" stroke="currentColor" stroke-width="2"/><rect x="13" y="4" width="7" height="7" rx="1.5" fill="none" stroke="currentColor" stroke-width="2"/><rect x="4" y="13" width="7" height="7" rx="1.5" fill="none" stroke="currentColor" stroke-width="2"/><rect x="13" y="13" width="7" height="7" rx="1.5" fill="none" stroke="currentColor" stroke-width="2"/></svg>',
        calendar: '<svg viewBox="0 0 24 24"><rect x="4" y="5" width="16" height="15" rx="2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M4 10h16M9 3v4M15 3v4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
        database: '<svg viewBox="0 0 24 24"><ellipse cx="12" cy="6" rx="7" ry="3" fill="none" stroke="currentColor" stroke-width="2"/><path d="M5 6v12c0 1.7 3.1 3 7 3s7-1.3 7-3V6M5 12c0 1.7 3.1 3 7 3s7-1.3 7-3" fill="none" stroke="currentColor" stroke-width="2"/></svg>',
        list: '<svg viewBox="0 0 24 24"><path d="M9 6h11M9 12h11M9 18h11" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><circle cx="5" cy="6" r="1.3" fill="currentColor"/><circle cx="5" cy="12" r="1.3" fill="currentColor"/><circle cx="5" cy="18" r="1.3" fill="currentColor"/></svg>',
        alert: '<svg viewBox="0 0 24 24"><path d="M12 4l9 16H3z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 10v4M12 17v.5" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>',
        check: '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="2"/><path d="M8 12.5l2.7 2.7L16 10" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        layers: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l9 5-9 5-9-5 9-5z"/><path d="M3 13l9 5 9-5"/><path d="M3 17.5l9 5 9-5" opacity=".55"/></svg>',
        down: '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" fill="currentColor"/><path d="M12 6.5v10M7.5 12.5L12 17l4.5-4.5" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        up: '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" fill="currentColor"/><path d="M12 17.5v-10M7.5 11.5L12 7l4.5 4.5" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        filter: '<svg viewBox="0 0 24 24"><path d="M4 5h16l-6 7.5V19l-4-2v-4.5z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>'
    };

    // ------------------------------------------------------------ helpers

    function el(tag, attrs) {
        var e = document.createElement(tag);
        attrs = attrs || {};
        Object.keys(attrs).forEach(function (k) {
            var v = attrs[k];
            if (v === null || v === undefined || v === false) { return; }
            if (k === 'text') { e.textContent = String(v); }
            else if (k === 'class') { e.className = v; }
            else if (k.indexOf('on') === 0) { e.addEventListener(k.slice(2), v); }
            else if (k === 'value') { e.value = v; }
            else if (k === 'checked') { e.checked = !!v; }
            else { e.setAttribute(k, v === true ? '' : String(v)); }
        });
        function add(kid) {
            if (kid === null || kid === undefined || kid === false || kid === '') { return; }
            if (Array.isArray(kid)) { kid.forEach(add); return; }  // lists may be nested
            e.appendChild(typeof kid === 'string' ? document.createTextNode(kid) : kid);
        }
        for (var i = 2; i < arguments.length; i++) { add(arguments[i]); }
        return e;
    }

    function icon(name, cls) {
        var src = ICONS[name].replace('<svg ', '<svg xmlns="http://www.w3.org/2000/svg" ');
        var svg = document.importNode(new DOMParser().parseFromString(src, 'image/svg+xml').documentElement, true);
        svg.setAttribute('class', 'gcb-ico' + (cls ? ' ' + cls : ''));
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        return svg;
    }

    function api(action, payload) {
        var body = new URLSearchParams();
        body.set('action', action);
        body.set('payload', JSON.stringify(payload || {}));
        return fetch(BASE + '/execute/GryphonBackup/request', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        }).then(function (r) {
            return r.json().catch(function () { throw new Error('The server returned an unexpected answer (HTTP ' + r.status + ').'); });
        }).then(function (j) {
            if (!j || !j.status) {
                throw new Error((j && j.errors && j.errors[0]) || 'The request failed.');
            }
            return j.data;
        });
    }

    /** Notifications at the top right, newest on top; errors stay longer and every one can be closed. */
    function toast(msg, kind) {
        var bad = kind === 'error';
        var host = document.querySelector('.gcb-toasts');
        if (!host) { host = el('div', { class: 'gcb-toasts' }); document.body.appendChild(host); }
        var t;
        function close() {
            if (!t.isConnected) { return; }
            t.classList.add('gcb-toast-out');
            setTimeout(function () { t.remove(); }, 300);
        }
        t = el('div', { class: 'gcb-toast gcb-toast-' + (bad ? 'error' : 'ok'), role: bad ? 'alert' : 'status' },
            el('span', { class: 'gcb-toast-ico' }, icon(bad ? 'alert' : 'check')),
            el('div', { class: 'gcb-toast-main' }, el('strong', { text: bad ? 'Error' : 'Success' }), el('span', { text: cap(msg) })),
            el('button', { type: 'button', class: 'gcb-toast-x', 'aria-label': 'Close', onclick: close, text: '\u00d7' }));
        host.insertBefore(t, host.firstChild);
        setTimeout(close, bad ? 12000 : 6000);
    }

    function modal(title, content, onClose) {
        var box;
        function close() { overlay.remove(); document.removeEventListener('keydown', esc); if (onClose) { onClose(); } }
        function esc(e) { if (e.key === 'Escape') { close(); } }
        var overlay = el('div', { class: 'gcb-overlay', onclick: function (e) { if (e.target === overlay) { close(); } } },
            box = el('div', { class: 'gcb-modal', role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
                el('div', { class: 'gcb-modal-head' },
                    el('h3', { text: title }),
                    el('button', { type: 'button', class: 'gcb-x', 'aria-label': 'Close', onclick: close, text: '\u00d7' })),
                content));
        document.body.appendChild(overlay);
        document.addEventListener('keydown', esc);
        var first = box.querySelector('input:not([type=hidden]),select,button.gcb-tile,button.gcb-btn');
        if (first) { first.focus(); }
        return { close: close, box: box };
    }

    /** A dialog, or during first-time setup a step shown inside the page with a Back button. */
    function openView(title, content, onClose, kind) {
        if (!inline) { return modal(title, content, onClose); }
        var host = inline;
        var closed = false;
        function close() { if (closed) { return; } closed = true; if (onClose) { onClose(); } render(); }
        host.textContent = '';
        host.appendChild(el('div', { class: 'gcb-step-head' },
            el('button', { type: 'button', class: 'gcb-back', onclick: close, text: '\u2190 Back' }),
            kind ? el('span', { class: 'gcb-icobox gcb-icobox-sm' }, icon(kind)) : null,
            el('div', {}, el('div', { class: 'gcb-step', text: 'Step 1 of 2' }), el('h2', { text: title }))));
        host.appendChild(content);
        var first = host.querySelector('input:not([type=hidden]),select');
        if (first) { first.focus(); }
        return { close: close, box: host };
    }

    function field(label, input, help) {
        return el('label', { class: 'gcb-field' }, el('span', { class: 'gcb-field-label', text: label }), input, help ? el('small', { class: 'gcb-help', text: help }) : null);
    }

    function input(name, value, attrs) {
        var a = Object.assign({ name: name, value: value === undefined || value === null ? '' : String(value), class: 'gcb-input', autocomplete: 'off', spellcheck: 'false' }, attrs || {});
        return el('input', a);
    }

    function select(name, options, current) {
        var s = el('select', { name: name, class: 'gcb-input' });
        options.forEach(function (o) {
            var opt = el('option', { value: o[0], text: o[1] });
            if (String(o[0]) === String(current)) { opt.selected = true; }
            s.appendChild(opt);
        });
        return s;
    }

    function checkbox(name, label, checked) {
        return el('label', { class: 'gcb-check' }, el('input', { type: 'checkbox', name: name, checked: checked }), ' ' + label);
    }

    function btn(text, cls, onclick, attrs) {
        return el('button', Object.assign({ type: 'button', class: 'gcb-btn' + (cls ? ' gcb-btn-' + cls : ''), text: text, onclick: onclick }, attrs || {}));
    }

    /** A compact button that shows only an icon; the label is its tooltip and accessible name. */
    function iconOnly(ic, label, cls, onclick, attrs) {
        var b = el('button', Object.assign({ type: 'button', class: 'gcb-btn gcb-btn-icon' + (cls ? ' gcb-btn-' + cls : ''), title: label, 'aria-label': label, onclick: onclick }, attrs || {}));
        b.appendChild(icon(ic));
        return b;
    }

    function formValues(form) {
        var out = {};
        Array.prototype.forEach.call(form.elements, function (e) {
            if (!e.name) { return; }
            // Radio buttons share one name: only the chosen one counts.
            if (e.type === 'radio') { if (e.checked) { out[e.name] = e.value; } return; }
            out[e.name] = e.type === 'checkbox' ? e.checked : e.value;
        });
        return out;
    }

    function busy(b, on, text) {
        // Keeps the button's own nodes (its icon too) and puts them back afterwards.
        if (on) {
            if (!b.gcbKids) { b.gcbKids = Array.prototype.slice.call(b.childNodes); }
            b.textContent = text || 'Please wait\u2026';
            b.disabled = true;
        } else {
            if (b.gcbKids) { b.textContent = ''; b.gcbKids.forEach(function (n) { b.appendChild(n); }); b.gcbKids = null; }
            b.disabled = false;
        }
    }

    function errorBox(form) {
        var b = form.querySelector('.gcb-form-error');
        if (!b) { b = el('div', { class: 'gcb-form-error', role: 'alert' }); form.insertBefore(b, form.firstChild); }
        return b;
    }

    function submitForm(form, b, waitText, fn) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var eb = errorBox(form);
            eb.textContent = '';
            eb.style.display = 'none';
            busy(b, true, waitText);
            fn(formValues(form)).catch(function (err) {
                eb.textContent = err.message;
                eb.style.display = 'block';
            }).then(function () { busy(b, false); });
        });
    }

    function kindOf(d) { return d.type === 'ftp' ? ((d.settings || {}).protocol === 'sftp' ? 'sftp' : 'ftp') : d.type; }

    function destById(id) {
        for (var i = 0; i < S.destinations.length; i++) { if (S.destinations[i].id === id) { return S.destinations[i]; } }
        return null;
    }

    // ------------------------------------------------------------ load / render

    var TABS = [
        ['overview', 'Overview', 'grid', 'Backup status for this account at a glance.'],
        ['jobs', 'Backup jobs', 'calendar', 'Scheduled backups: what is included, where it is stored and when it runs.'],
        ['storage', 'Storage', 'database', 'Destinations that receive your backups. Login details are stored encrypted.'],
        ['restore', 'Restore', 'restore', 'Restore files and databases from the backups held in your storage.'],
        ['activity', 'Activity log', 'list', 'Backups and restores from the last 30 days.'],
        ['exclusions', 'Exclusions', 'filter', 'Files and folders that are left out of file backups.']
    ];
    var actFilter = 'all';  // Activity log filter
    var editing = false;    // unsaved typing in the exclusions box: background refreshes leave the page alone

    function tabDef(id) {
        for (var i = 0; i < TABS.length; i++) { if (TABS[i][0] === id) { return TABS[i]; } }
        return null;
    }

    function load(background) {
        return api('status').then(function (d) {
            S = d;
            if (background && editing) { scheduleRefresh(); return; }
            render();
        }).catch(function (err) {
            // A failed automatic refresh keeps the page as it is and tries again.
            if (background && S) { scheduleRefresh(); return; }
            root.textContent = '';
            root.appendChild(el('div', { class: 'gcb-alert gcb-alert-error', text: err.message }));
        });
    }

    function scheduleRefresh() {
        clearTimeout(refreshTimer);
        var active = S && (S.jobs.some(function (j) { return j.state === 'running' || j.state === 'queued'; }) || (S.restore && S.restore.state));
        if (active) { refreshTimer = setTimeout(function () { load(true); }, 15000); }
    }

    function render() {
        inline = null;
        root.textContent = '';
        if (S.license && !S.license.active) {
            // The server's license is not active: everything is paused, so show only why.
            titleBar(false);
            root.appendChild(el('div', { class: 'gcb-single' }, intro(),
                el('div', { class: 'gcb-alert gcb-alert-error', role: 'alert', text: S.license.message })));
            return;
        }
        if (!S.destinations.length && !S.jobs.length) {
            titleBar(false);
            root.appendChild(el('div', { class: 'gcb-single' }, intro(), renderWelcome(), footNote()));
            scheduleRefresh();
            return;
        }
        if (!tabDef(tab)) { tab = 'overview'; }
        var def = tabDef(tab);
        titleBar(true);
        root.appendChild(el('div', { class: 'gcb-page' }, intro(), tabsNav(),
            el('div', { class: 'gcb-panel' }, pageHead(def), renderTab(tab)), footNote()));
        scheduleRefresh();
    }

    function renderTab(id) {
        switch (id) {
            case 'jobs': return renderJobs();
            case 'storage': return renderStorage();
            case 'restore': return renderRestore();
            case 'activity': return renderActivity();
            case 'exclusions': return renderExclusions();
        }
        return renderOverview();
    }

    function go(id) {
        tab = id;
        editing = false;
        if (history.replaceState) { history.replaceState(null, '', id === 'overview' ? location.pathname + location.search : '#' + id); }
        render();
        var top = root.getBoundingClientRect().top;
        if (top < 0) { window.scrollBy(0, top - 12); }
    }

    function footNote() {
        return el('p', { class: 'gcb-foot', text: 'Times are shown in server time (' + S.timezone + '). Current server time: ' + S.server_time + '.' });
    }

    /** The page intro. Where cPanel's own page title is not found, it carries the logo, name and badge itself. */
    function intro() {
        var p = el('p', { class: 'gcb-intro', text: 'Automatic backups of your website, databases and e-mail to your own storage.' });
        if (titleEl()) { return p; }
        return el('div', {}, el('div', { class: 'gcb-titled gcb-titled-own' },
            el('span', { class: 'gcb-title-logo' }, icon('logo')), el('strong', { text: 'Gryphon Backup' }), statusBadge()), p);
    }

    var titleCache;
    /** cPanel's page heading ("Gryphon Backup"), outside the plugin. Found by its text, so theme changes do not break it. */
    function titleEl() {
        if (titleCache !== undefined) { return titleCache; }
        titleCache = null;
        var hs = document.querySelectorAll('h1');
        for (var i = 0; i < hs.length; i++) {
            if (!root.contains(hs[i]) && hs[i].textContent.trim() === 'Gryphon Backup') { titleCache = hs[i]; break; }
        }
        return titleCache;
    }

    /** Logo before cPanel's page title and the status badge at its far end. */
    function titleBar(withBadge) {
        var h = titleEl();
        if (!h) { return; }
        h.classList.add('gcb-titled');
        if (!h.querySelector('.gcb-title-logo')) { h.insertBefore(el('span', { class: 'gcb-title-logo' }, icon('logo')), h.firstChild); }
        var old = h.querySelector('.gcb-badge');
        if (old) { old.remove(); }
        if (withBadge) { h.appendChild(statusBadge()); }
    }

    function statusBadge() {
        if ((S.license && !S.license.active) || (!S.destinations.length && !S.jobs.length)) { return null; }
        var h = healthInfo();
        var text = { ok: h.pill === 'Healthy' ? 'Backups up to date' : 'Backups scheduled', run: 'Backup in progress', bad: 'Attention required', warn: h.pill === 'Paused' ? 'Backups paused' : 'Completed with warnings', idle: 'No backup jobs' }[h.k];
        var b = el(h.act ? 'button' : 'span', { type: h.act ? 'button' : null, class: 'gcb-badge gcb-badge-' + h.k, role: h.act ? null : 'status', title: h.title + '. ' + h.text, onclick: h.act || null },
            el('span', { class: 'gcb-badge-dot', 'aria-hidden': 'true' }), text);
        return b;
    }

    function tabsNav() {
        var bad = S.destinations.some(function (d) { return d.status === 'reconnect' || d.status === 'error'; });
        var failed = S.jobs.some(function (j) { return j.last_status === 'failed'; });
        return el('nav', { class: 'gcb-tabs', 'aria-label': 'Gryphon Backup sections' }, TABS.map(function (t) {
            var on = t[0] === tab;
            var count = t[0] === 'jobs' ? S.jobs.length : t[0] === 'storage' ? S.destinations.length : null;
            var alert = (t[0] === 'storage' && bad) || (t[0] === 'jobs' && failed);
            return el('button', { type: 'button', class: 'gcb-tab' + (on ? ' gcb-tab-on' : ''), 'aria-current': on ? 'page' : null, onclick: function () { go(t[0]); } },
                t[1],
                alert ? el('span', { class: 'gcb-tab-alert', title: 'Needs attention', 'aria-label': 'Needs attention' })
                    : count !== null ? el('span', { class: 'gcb-tab-count', text: String(count) }) : null);
        }));
    }

    function pageHead(def) {
        return el('div', { class: 'gcb-head' },
            el('div', { class: 'gcb-head-text' }, el('h2', { text: def[1] }), el('p', { text: def[3] })),
            el('div', { class: 'gcb-head-actions' }, headActions(def[0])));
    }

    function headActions(id) {
        if (id === 'overview') { return [addStorageBtn(''), backupNowBtn()]; }
        if (id === 'jobs') { return [newJobBtn()]; }
        if (id === 'storage') { return [addStorageBtn('primary')]; }
        if (id === 'activity') { return [iconBtn('Clear log', 'trash', 'danger', clearLog, { disabled: !S.history.length })]; }
        return [];
    }

    function addStorageBtn(cls) {
        var full = S.destinations.length >= S.limits.max_destinations;
        return iconBtn('Add storage', 'plus', cls, chooseType, { disabled: full, title: full ? 'You have reached the limit of ' + S.limits.max_destinations + ' storage destinations' : null });
    }

    function newJobBtn() {
        var b = iconBtn('New backup job', 'plus', 'primary', function () { jobForm(null); });
        if (!S.destinations.length) { b.disabled = true; b.title = 'Add a storage destination first'; }
        if (S.jobs.length >= S.limits.max_jobs) { b.disabled = true; b.title = 'You have reached the limit of ' + S.limits.max_jobs + ' backup jobs'; }
        return b;
    }

    function backupNowBtn() {
        var idle = S.jobs.filter(function (j) { return !j.state; });
        var b = iconBtn('Back up now', 'play', 'primary', function () {
            if (!S.jobs.length) { jobForm(null); }
            else if (idle.length === 1) { runJob(idle[0]); }
            else { pickJob(idle); }
        });
        if (S.jobs.length && !idle.length) { b.disabled = true; b.title = 'Every backup job is already running or waiting to start'; }
        return b;
    }

    function pickJob(jobs) {
        var ok = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary', text: 'Start backup' });
        var form = el('form', { class: 'gcb-form', novalidate: true },
            field('Backup job', select('job', jobs.map(function (j) { return [j.id, j.label + ' \u2014 ' + j.backup_type_text + ' to ' + j.destination_label]; }), jobs[0].id),
                'The backup uses the job\u2019s usual settings. You can start up to ' + S.limits.manual_runs_per_day + ' backups manually per day.'),
            el('div', { class: 'gcb-form-actions' }, btn('Cancel', '', function () { dlg.close(); }), ok));
        var dlg = modal('Back up now', form);
        submitForm(form, ok, 'Starting\u2026', function (v) {
            return api('job_run', { id: v.job }).then(function (r) { dlg.close(); toast(r.message); load(); });
        });
    }

    /** Server messages are shown with a capital first letter. */
    function cap(t) {
        t = String(t || '');
        return t.charAt(0).toUpperCase() + t.slice(1);
    }

    function chip(kind, text) {
        return el('span', { class: 'gcb-chip gcb-chip-' + kind, text: text });
    }

    function statusChip(status) {
        if (status === 'success') { return chip('ok', 'Completed'); }
        if (status === 'warning') { return chip('warn', 'Warnings'); }
        if (status === 'failed' || status === 'error') { return chip('bad', 'Failed'); }
        if (status === 'cancelled') { return chip('idle', 'Cancelled'); }
        return chip('idle', status || '\u2013');
    }

    function emptyState(title, text, action) {
        return el('div', { class: 'gcb-empty' }, el('strong', { text: title }), el('p', { text: text }), action || null);
    }

    function card(title, action, body) {
        return el('section', { class: 'gcb-card' },
            title ? el('div', { class: 'gcb-card-head' }, el('h2', { text: title }), action || null) : null,
            body);
    }

    function waitText(ahead) {
        return ahead > 0 ? 'Waiting \u00b7 ' + ahead + ' ahead' : 'Starting\u2026';
    }

    function cancelQueued(kind, id, label) {
        confirmBox('Cancel this ' + (kind === 'backup' ? 'backup' : 'restore') + '?', label + ' has not started yet. ' + (kind === 'backup' ? 'The job runs again at its next scheduled time.' : 'Nothing will be changed.'), 'Cancel ' + (kind === 'backup' ? 'backup' : 'restore'), 'danger', function () {
            return api('queue_cancel', { kind: kind, id: id }).then(function (r) { toast(r.message); load(); });
        });
    }

    function iconBtn(text, ic, cls, onclick, attrs) {
        var b = btn(text, cls, onclick, attrs);
        b.insertBefore(icon(ic), b.firstChild);
        return b;
    }

    // ------------------------------------------------------------ first-time setup

    function providers() {
        var c = S.capabilities;
        var p = c.ftp_protocols;
        var hasFtp = p.some(function (x) { return x !== 'sftp'; });
        return [
            { kind: 'gdrive', desc: 'Sign in with a Google account', ok: c.gdrive, open: function () { oauthForm('gdrive', null); } },
            { kind: 'onedrive', desc: 'Sign in with a Microsoft account', ok: c.onedrive, open: function () { oauthForm('onedrive', null); } },
            { kind: 's3', desc: 'Also Wasabi, Backblaze B2 and Cloudflare R2', ok: true, open: function () { s3Form(null); } },
            { kind: 'bunny', desc: 'Low-cost storage in your own bunny.net account', ok: !!c.bunny_regions, open: function () { bunnyForm(null); } },
            { kind: 'ftp', desc: 'Your own FTP server, encrypted with TLS', ok: hasFtp, open: function () { ftpForm(null, 'ftp'); } },
            { kind: 'sftp', desc: 'Any server you can log in to over SSH', ok: p.indexOf('sftp') >= 0, open: function () { ftpForm(null, 'sftp'); } }
        ];
    }

    function tiles(onPick) {
        return el('div', { class: 'gcb-tiles' }, providers().map(function (p) {
            return el('button', { type: 'button', class: 'gcb-tile', disabled: !p.ok, onclick: function () { onPick(p); } },
                el('span', { class: 'gcb-icobox' }, icon(p.kind)),
                el('strong', { text: KIND_NAMES[p.kind] }),
                el('span', { class: 'gcb-tile-desc', text: p.ok ? p.desc : 'Not available on this server' }),
                p.ok ? null : el('span', { class: 'gcb-tile-badge', text: 'Unavailable' }));
        }));
    }

    function renderWelcome() {
        var body = el('div', { class: 'gcb-welcome-body' });
        body.appendChild(el('div', { class: 'gcb-welcome-head' },
            el('div', { class: 'gcb-step', text: 'Step 1 of 2' }),
            el('h2', { text: 'Choose where to store your backups' }),
            el('p', { class: 'gcb-muted', text: 'Select a storage service. You then sign in or enter its connection details, and the connection is tested before it is saved.' })));
        body.appendChild(tiles(function (p) { p.open(); }));
        inline = body;
        return el('section', { class: 'gcb-card gcb-welcome' },
            body,
            el('div', { class: 'gcb-features' },
                feature('lock', 'Encrypted credentials', 'Passwords and keys are stored encrypted and are never displayed again.'),
                feature('clock', 'Automatic schedule', 'Daily, weekly or monthly backups. Old backups are removed automatically.'),
                feature('restore', 'Simple restores', 'Restore files and databases directly from this page.')));
    }

    function feature(ic, title, text) {
        return el('div', { class: 'gcb-feature' }, el('span', { class: 'gcb-feature-ico' }, icon(ic)), el('div', {}, el('strong', { text: title }), el('span', { text: text })));
    }

    // ------------------------------------------------------------ overview

    function nextJob() {
        return S.jobs.filter(function (j) { return j.next_run > 0; }).sort(function (a, b) { return a.next_run - b.next_run; })[0] || null;
    }

    function healthInfo() {
        var running = S.jobs.some(function (j) { return j.state === 'running'; }) || !!(S.restore && S.restore.state === 'running');
        var broken = S.destinations.filter(function (d) { return d.status === 'reconnect' || d.status === 'error'; });
        var failed = S.jobs.filter(function (j) { return j.last_status === 'failed'; });
        var warned = S.jobs.filter(function (j) { return j.last_status === 'warning'; });
        var next = nextJob();
        if (running) {
            return { k: 'run', pill: 'In progress', title: 'A backup or restore is in progress', text: 'You can leave this page. This status updates automatically.' };
        }
        if (broken.length) {
            return { k: 'bad', pill: 'Action required', title: 'A storage destination needs attention',
                text: '\u201c' + broken[0].label + '\u201d cannot be reached. ' + (broken[0].status === 'reconnect' ? 'Sign in again' : 'Check its settings') + ' so that backups can continue.',
                actText: 'Open Storage', act: function () { go('storage'); } };
        }
        if (failed.length) {
            return { k: 'bad', pill: 'Action required', title: failed.length > 1 ? failed.length + ' backup jobs failed on their last run' : 'The last backup failed',
                text: '\u201c' + failed[0].label + '\u201d did not complete. The Activity log shows the reason.',
                actText: 'View activity log', act: function () { go('activity'); } };
        }
        if (!S.jobs.length) {
            return { k: 'idle', pill: 'Not scheduled', title: 'No backup jobs scheduled', text: 'Your storage is connected. Create a backup job to start automatic backups.',
                actText: 'Create backup job', act: function () { jobForm(null); } };
        }
        if (!S.jobs.some(function (j) { return j.enabled; })) {
            return { k: 'warn', pill: 'Paused', title: 'All backup jobs are paused', text: 'No automatic backups run until a job is enabled again.',
                actText: 'Open Backup jobs', act: function () { go('jobs'); } };
        }
        if (warned.length) {
            return { k: 'warn', pill: 'Warnings', title: 'Backups completed with warnings', text: 'Some items could not be included. The Activity log shows the details.',
                actText: 'View activity log', act: function () { go('activity'); } };
        }
        if (S.jobs.every(function (j) { return !j.last_status; })) {
            return { k: 'ok', pill: 'Scheduled', title: 'Backups are scheduled', text: next ? 'The first backup runs on ' + next.next_run_text + '.' : 'The first backup runs at its scheduled time.' };
        }
        return { k: 'ok', pill: 'Healthy', title: 'Your account is protected', text: 'The most recent run of every backup job completed successfully.' };
    }

    function renderOverview() {
        var h = healthInfo();
        var wrap = el('div', { class: 'gcb-stack' });
        if (S.restore && S.restore.state) { wrap.appendChild(restoreNotice()); }
        // The overall status is the badge beside the page title; a message here only when something needs doing.
        if (h.k === 'bad' || h.k === 'warn' || h.k === 'idle') {
            wrap.appendChild(el('section', { class: 'gcb-card gcb-health gcb-health-' + h.k, role: 'status' },
                el('span', { class: 'gcb-health-ico' }, icon(h.k === 'idle' ? 'clock' : 'alert')),
                el('div', { class: 'gcb-health-text' }, el('strong', { text: h.title }), el('span', { text: h.text })),
                h.act ? btn(h.actText, '', h.act) : null));
        }

        var lastOk = S.history.filter(function (x) { return x.kind === 'backup' && (x.status === 'success' || x.status === 'warning'); })[0];
        var next = nextJob();
        var broken = S.destinations.filter(function (d) { return d.status === 'reconnect' || d.status === 'error'; }).length;
        var active = S.jobs.filter(function (j) { return j.enabled; }).length;
        function kpi(label, value, sub, subKind) {
            return el('div', { class: 'gcb-kpi' }, el('span', { class: 'gcb-kpi-label', text: label }), el('strong', { class: 'gcb-kpi-value', text: value }),
                el('span', { class: 'gcb-kpi-sub' + (subKind ? ' gcb-kpi-' + subKind : ''), text: sub }));
        }
        wrap.appendChild(el('div', { class: 'gcb-kpis' },
            kpi('Last successful backup', lastOk ? lastOk.started_text : 'None yet', lastOk ? lastOk.label : 'No completed backup in the last 30 days'),
            kpi('Next scheduled backup', next ? next.next_run_text : 'Not scheduled', next ? next.label : (S.jobs.length ? 'All backup jobs are paused' : 'No backup jobs yet')),
            kpi('Storage destinations', String(S.destinations.length), broken ? 'Needs attention: ' + broken : 'All connected', broken ? 'bad' : 'ok'),
            kpi('Active backup jobs', String(active), 'Jobs in use: ' + S.jobs.length + ' of ' + S.limits.max_jobs)));

        var recent = S.history.slice(0, 3);
        wrap.appendChild(card('Recent activity', S.history.length ? btn('View full log', 'link', function () { go('activity'); }) : null,
            recent.length ? activityTable(recent) : el('p', { class: 'gcb-card-empty', text: 'No backups or restores in the last 30 days.' })));
        return wrap;
    }

    // ------------------------------------------------------------ activity log

    function activityTable(rows) {
        return el('div', { class: 'gcb-table-wrap' }, el('table', { class: 'gcb-table' },
            el('thead', {}, el('tr', {}, el('th', { text: 'Date' }), el('th', { text: 'Event' }), el('th', { text: 'Storage' }), el('th', { class: 'gcb-right', text: 'Size' }), el('th', { text: 'Status' }))),
            el('tbody', {}, rows.map(function (h) {
                var problem = h.status === 'failed' || h.status === 'warning';
                return el('tr', {},
                    el('td', { class: 'gcb-nowrap' }, h.started_text, el('span', { class: 'gcb-sub', text: h.manual ? 'Started manually' : 'Scheduled' })),
                    el('td', {}, el('strong', { class: 'gcb-cell-title', text: h.label }),
                        h.message ? el('span', { class: 'gcb-sub' + (problem ? ' gcb-sub-' + (h.status === 'failed' ? 'bad' : 'warn') : ''), text: cap(h.message) }) : null),
                    el('td', { class: 'gcb-nowrap', text: h.dest_label || '\u2013' }),
                    el('td', { class: 'gcb-nowrap gcb-right', text: h.size_text || '\u2013' }),
                    el('td', {}, statusChip(h.status)));
            }))));
    }

    function renderActivity() {
        var groups = {
            all: S.history,
            backup: S.history.filter(function (h) { return h.kind === 'backup'; }),
            restore: S.history.filter(function (h) { return h.kind === 'restore'; }),
            problem: S.history.filter(function (h) { return h.status === 'failed' || h.status === 'warning'; })
        };
        if (!groups[actFilter]) { actFilter = 'all'; }
        var seg = el('div', { class: 'gcb-seg', role: 'group', 'aria-label': 'Show' }, [['all', 'All'], ['backup', 'Backups'], ['restore', 'Restores'], ['problem', 'Problems']].map(function (f) {
            var on = f[0] === actFilter;
            return el('button', { type: 'button', class: 'gcb-seg-btn' + (on ? ' gcb-seg-on' : ''), 'aria-pressed': on ? 'true' : 'false', onclick: function () { actFilter = f[0]; render(); } },
                f[1], el('span', { class: 'gcb-seg-count', text: String(groups[f[0]].length) }));
        }));
        var rows = groups[actFilter];
        var body = !S.history.length ? emptyState('No activity in the last 30 days', 'Backups and restores are listed here after they run.')
            : !rows.length ? emptyState('No matching entries', actFilter === 'problem' ? 'No failed backups or restores in the last 30 days.' : 'No entries of this type in the last 30 days.')
                : activityTable(rows);
        return el('div', { class: 'gcb-stack' }, el('div', { class: 'gcb-toolbar' }, seg), body,
            el('p', { class: 'gcb-note-line', text: 'Entries older than 30 days are removed automatically. Clearing the log does not delete any backups.' }));
    }

    function clearLog() {
        confirmBox('Clear the activity log?', 'All entries are removed from this list. Your backups, backup jobs and storage destinations are not affected.', 'Clear log', 'danger', function () {
            return api('history_clear').then(function (r) { toast(r.message); actFilter = 'all'; load(); });
        });
    }

    // ------------------------------------------------------------ backup jobs

    function renderJobs() {
        if (!S.jobs.length) {
            return emptyState('No backup jobs yet', 'A backup job sets what is backed up, where it is stored and when it runs.',
                btn('Create backup job', 'primary', function () { jobForm(null); }));
        }
        return el('div', { class: 'gcb-table-wrap' }, el('table', { class: 'gcb-table gcb-jobs-table' },
            el('thead', {}, el('tr', {}, el('th', { text: 'Job' }), el('th', { text: 'Storage' }), el('th', { text: 'Schedule' }), el('th', { text: 'Last run' }), el('th', { class: 'gcb-right', text: 'Actions' }))),
            el('tbody', {}, S.jobs.map(function (j) {
                var d = destById(j.destination_id);
                var state = j.state === 'running' ? chip('run', 'Running') : j.state === 'queued' ? chip('run', waitText(j.ahead))
                    : j.last_status ? statusChip(j.last_status) : chip('idle', 'Not run yet');
                return el('tr', {},
                    el('td', {},
                        el('div', { class: 'gcb-cell-head' }, el('strong', { class: 'gcb-cell-title', text: j.label }), j.enabled ? null : chip('idle', 'Paused')),
                        el('span', { class: 'gcb-sub', text: j.backup_type_text + (j.incremental ? ' \u00b7 Incremental, full backup every ' + j.full_every + ' days' : '') + ' \u00b7 Keeps ' + j.retention })),
                    el('td', {}, el('div', { class: 'gcb-cell-dest' }, el('span', { class: 'gcb-icobox gcb-icobox-xs' }, icon(d ? kindOf(d) : 'logo')), el('span', { text: j.destination_label }))),
                    el('td', {}, el('span', { text: j.schedule_text }), el('span', { class: 'gcb-sub', text: j.next_run_text ? 'Next: ' + j.next_run_text : 'Paused' })),
                    el('td', {}, state, j.last_run_text ? el('span', { class: 'gcb-sub', text: j.last_run_text }) : null,
                        j.last_message && j.last_status && j.last_status !== 'success' ? el('span', { class: 'gcb-sub gcb-sub-' + (j.last_status === 'failed' ? 'bad' : 'warn'), text: cap(j.last_message) }) : null),
                    el('td', { class: 'gcb-right' }, el('div', { class: 'gcb-row-actions' },
                        j.state === 'queued' ? btn('Cancel', '', function () { cancelQueued('backup', j.id, '\u201c' + j.label + '\u201d'); })
                            : iconBtn('Run now', 'play', '', function () { runJob(j); }, { disabled: !!j.state }),
                        iconOnly('edit', 'Edit job', '', function () { jobForm(j); }),
                        iconOnly('trash', 'Delete job', 'danger', function () { deleteJob(j); }, { disabled: j.state === 'running' }))));
            }))));
    }

    // ------------------------------------------------------------ storage

    /** Labelled lines describing where a storage keeps the backups. */
    function destLines(d) {
        var s = d.settings || {};
        if (d.type === 's3') {
            return [['Service', s.endpoint || 'Amazon S3 (' + s.region + ')'], ['Bucket', s.bucket], ['Backup path', '/' + (s.prefix || '')]];
        }
        if (d.type === 'bunny') {
            return [['Storage zone', s.zone + ' (' + (d.region_text || s.host) + ')'], ['Backup path', '/' + (s.folder || '')]];
        }
        if (d.type === 'ftp') {
            var dir = s.dir ? (s.dir.charAt(0) === '/' ? s.dir : '~/' + s.dir) : 'The folder you land in after logging in';
            return [['Server', (PROTO_NAMES[s.protocol] || s.protocol).split(' (')[0] + ' \u00b7 ' + s.username + '@' + s.host + ':' + s.port], ['Backup path', dir]];
        }
        var lines = d.account ? [['Account', d.account]] : [];
        lines.push(['Backup path', d.type === 'onedrive' ? 'Apps folder \u203a ' + (s.folder || '') : 'My Drive \u203a ' + (s.folder || '')]);
        return lines;
    }

    /** Disk usage, kept short: "51.70 MB / 15.00 GB", a bar and the free space; details are in the tooltip. */
    function usageCell(d) {
        var q = d.quota;
        var files = d.backups_count !== undefined ? ' (' + d.backups_count + ' file' + (d.backups_count === 1 ? '' : 's') + ')' : '';
        var tip = [];
        if (d.backups_size_text) { tip.push('Backups: ' + d.backups_size_text + files); }
        var checked = q ? q.checked_text : d.backups_checked_text;
        if (checked) { tip.push('Updated: ' + checked); }
        var box = el('div', { class: 'gcb-usage-box', title: tip.join('\n') || null });
        if (q) {
            box.appendChild(el('span', { class: 'gcb-usage-text', text: q.total_text ? q.used_text + ' / ' + q.total_text : q.used_text + ' used' }));
            if (q.percent !== null && q.percent !== undefined) {
                var bar = el('span', { class: 'gcb-bar-fill' + (q.percent >= 90 ? ' gcb-bar-bad' : q.percent >= 75 ? ' gcb-bar-warn' : '') });
                bar.style.width = Math.max(2, q.percent) + '%';
                box.appendChild(el('span', { class: 'gcb-bar', role: 'img', 'aria-label': q.percent + '% used' }, bar));
            }
            if (q.free_text) { box.appendChild(el('span', { class: 'gcb-sub', text: q.free_text + ' free' })); }
            return box;
        }
        if (!d.backups_size_text) { return '\u2013'; }
        box.appendChild(el('span', { class: 'gcb-usage-text', text: d.backups_size_text }));
        box.appendChild(el('span', { class: 'gcb-sub', text: 'Used by backups' }));
        return box;
    }

    function speedCell(d) {
        var sp = d.speed;
        if (!sp) {
            return btn('Run speed test', 'sm', function (e) { runSpeedTest(d, e.currentTarget); }, { title: 'Uploads and downloads a small test file, then deletes it' });
        }
        var row = el('div', { class: 'gcb-speed', title: 'Tested: ' + sp.tested_text },
            el('span', { class: 'gcb-speed-v', title: 'Download' }, icon('down'), sp.down_text),
            el('span', { class: 'gcb-speed-v', title: 'Upload' }, icon('up'), sp.up_text));
        if (sp.next_in <= 0) {
            row.appendChild(iconOnly('refresh', 'Run speed test again', 'sm', function (e) { runSpeedTest(d, e.currentTarget); }));
        }
        return row;
    }

    function runSpeedTest(d, b) {
        busy(b, true, 'Testing\u2026');
        api('dest_speedtest', { id: d.id }).then(function (r) { toast(r.message); load(); })
            .catch(function (err) { busy(b, false); toast(err.message, 'error'); });
    }

    function renderStorage() {
        if (!S.destinations.length) {
            return emptyState('No storage connected', 'Add a storage destination to receive your backups.', btn('Add storage', 'primary', chooseType));
        }
        return el('div', { class: 'gcb-table-wrap' }, el('table', { class: 'gcb-table gcb-mid' },
            el('thead', {}, el('tr', {}, el('th', { text: 'Name' }), el('th', { text: 'Location' }), el('th', { text: 'Disk usage' }), el('th', { text: 'Speed test' }), el('th', { text: 'Status' }), el('th', { class: 'gcb-right', text: 'Actions' }))),
            el('tbody', {}, S.destinations.map(function (d) {
                var st = d.status === 'reconnect' ? chip('bad', 'Sign-in expired') : d.status === 'error' ? chip('bad', 'Problem') : chip('ok', 'Connected');
                var oauth = d.type === 'gdrive' || d.type === 'onedrive';
                var kind = kindOf(d);
                var used = S.jobs.filter(function (j) { return j.destination_id === d.id; }).length;
                return el('tr', {},
                    el('td', {}, el('div', { class: 'gcb-cell-dest' }, el('span', { class: 'gcb-icobox gcb-icobox-xs' }, icon(kind)),
                        el('div', {}, el('strong', { class: 'gcb-cell-title', text: d.label }),
                            d.label !== KIND_NAMES[kind] ? el('span', { class: 'gcb-sub', text: KIND_NAMES[kind] }) : null,
                            el('span', { class: 'gcb-sub', text: used ? 'Used by ' + used + ' backup job' + (used === 1 ? '' : 's') : 'Not used by any backup job' })))),
                    el('td', {}, el('dl', { class: 'gcb-dl' }, destLines(d).map(function (l) { return [el('dt', { text: l[0] }), el('dd', { text: l[1] })]; }),
                        d.fingerprints && d.fingerprints.length ? [el('dt', { text: 'Server key' }), el('dd', { class: 'gcb-mono', text: d.fingerprints[0] })] : null)),
                    el('td', { class: 'gcb-usage' }, usageCell(d)),
                    el('td', { class: 'gcb-nowrap' }, speedCell(d)),
                    el('td', {}, st),
                    el('td', { class: 'gcb-right' }, el('div', { class: 'gcb-row-actions' },
                        btn('Test', '', function (e) { testDest(d, e.currentTarget); }, { title: 'Test the connection' }),
                        oauth ? btn('Sign in again', '', function () { oauthForm(d.type, d); })
                            : btn('Edit', '', function () { (d.type === 's3' ? s3Form(d) : d.type === 'bunny' ? bunnyForm(d) : ftpForm(d)); }),
                        iconOnly('trash', 'Remove storage', 'danger', function () { deleteDest(d); }))));
            }))));
    }

    // ------------------------------------------------------------ restore

    function restoreNotice() {
        var r = S.restore;
        if (!r) { return null; }
        var copy = r.mode === 'download';
        if (r.state) {
            var queued = r.state === 'queued';
            return el('div', { class: 'gcb-notice gcb-notice-run', role: 'status' }, el('span', { class: 'gcb-spin' }),
                el('div', { class: 'gcb-notice-main' },
                    el('strong', { text: (copy ? 'Copying ' : 'Restoring ') + r.name + (queued ? ' \u00b7 ' + waitText(r.ahead) : '\u2026') }),
                    el('span', { text: 'From ' + r.dest_label + '. ' + (queued && r.ahead > 0 ? 'The server runs ' + S.limits.max_parallel + ' backups and restores at a time; yours starts automatically. ' : '') + 'You can leave this page. You will receive an e-mail when it is finished.' })),
                queued ? btn('Cancel', '', function () { cancelQueued('restore', r.id, r.name); }) : null);
        }
        if (!r.status) { return null; }
        var kind = r.status === 'success' ? 'ok' : r.status === 'warning' ? 'warn' : r.status === 'cancelled' ? 'idle' : 'bad';
        var what = copy ? 'Copy' : 'Restore';
        var title = r.status === 'success' ? what + ' completed' : r.status === 'warning' ? what + ' completed with warnings' : r.status === 'cancelled' ? what + ' cancelled' : what + ' failed';
        var dismiss = btn('Dismiss', 'sm', function (e) {
            busy(e.currentTarget, true, 'Dismiss');
            api('restore_dismiss').then(function () { S.restore = null; render(); }).catch(function (err) { busy(e.currentTarget, false); toast(err.message, 'error'); });
        });
        return el('div', { class: 'gcb-notice gcb-notice-' + kind, role: 'status' },
            el('span', { class: 'gcb-notice-ico' }, icon(kind === 'ok' ? 'check' : 'alert')),
            el('div', { class: 'gcb-notice-main' },
                el('strong', { text: title + (r.finished_text ? ' \u00b7 ' + r.finished_text : '') }),
                el('span', { text: cap(r.message) })),
            dismiss);
    }

    /** What the badges and buttons on the Restore tab mean. */
    function restoreLegend() {
        function item(mark, title, text) {
            return el('li', {}, el('span', { class: 'gcb-legend-mark' }, mark), el('span', {}, el('strong', { text: title }), ' ' + text));
        }
        return el('div', { class: 'gcb-legend' },
            el('h3', { text: 'Good to know' }),
            el('ul', {},
                item(el('span', { class: 'gcb-chip gcb-chip-inc gcb-chip-icon' }, icon('layers')), 'Incremental backup.', 'Holds only the files changed since the previous backup. Restoring it uses the last full backup plus every set of changes up to that point, so you still get all your files.'),
                item(el('span', { class: 'gcb-chip gcb-chip-lock gcb-chip-icon' }, icon('lock')), 'Locked backup.', 'Kept until you unlock it, even when older backups are removed under the job\u2019s retention setting. Locking a backup also keeps the full backup it depends on.'),
                item(el('span', { class: 'gcb-legend-btn' }, icon('restore')), 'Restore.', 'Puts files, a folder or a database back into your account. You choose what to restore and where before anything is changed.'),
                item(el('span', { class: 'gcb-legend-btn' }, icon('download')), 'Copy to home folder.', 'Places the backup archive in the gryphon-backup-restores folder of your home directory, so you can download it. It counts towards your disk space.'),
                item(el('span', { class: 'gcb-legend-btn' }, icon('note')), 'Note.', 'Adds a short label to a backup, such as \u201cBefore theme update\u201d, to find it later.')));
    }

    function renderRestore() {
        var wrap = el('div', { class: 'gcb-stack' });
        if (!S.destinations.length) {
            wrap.appendChild(emptyState('No storage connected', 'Add the storage that holds your backups. Existing backups of this account are found automatically.',
                btn('Add storage', 'primary', chooseType)));
            return wrap;
        }
        if (!restoreDest || !destById(restoreDest)) { restoreDest = S.destinations[0].id; }
        var d = destById(restoreDest);
        var body = el('div', {});
        var refresh = iconBtn('Refresh', 'refresh', '', function () { loadList(true); });
        var notice = restoreNotice();
        if (notice) { wrap.appendChild(notice); }
        var picker;
        if (S.destinations.length > 1) {
            var sel = select('dest', S.destinations.map(function (x) { return [x.id, x.label === KIND_NAMES[kindOf(x)] ? x.label : x.label + ' (' + KIND_NAMES[kindOf(x)] + ')']; }), restoreDest);
            sel.addEventListener('change', function () { restoreDest = sel.value; render(); });
            picker = el('label', { class: 'gcb-inline-field' }, el('span', { text: 'Restore from' }), sel);
        } else {
            picker = el('div', { class: 'gcb-inline-field' }, el('span', { text: 'Restore from' }),
                el('span', { class: 'gcb-cell-dest' }, el('span', { class: 'gcb-icobox gcb-icobox-xs' }, icon(kindOf(d))), el('strong', { text: d.label })));
        }
        wrap.appendChild(el('div', { class: 'gcb-toolbar' }, picker, el('span', { class: 'gcb-grow' }), refresh));
        wrap.appendChild(body);
        wrap.appendChild(restoreLegend());
        var busyRestore = !!(S.restore && S.restore.state);

        function draw(data, loading) {
            body.textContent = '';
            if (loading && !data) {
                body.appendChild(el('div', { class: 'gcb-empty' }, el('span', { class: 'gcb-spin' }), el('p', { text: 'Reading the backups in ' + d.label + '\u2026' })));
                return;
            }
            if (data.error) { body.appendChild(el('div', { class: 'gcb-alert gcb-alert-error', text: 'This storage could not be read: ' + data.error })); }
            if (!data.files.length) {
                body.appendChild(emptyState('No backups of this account in ' + d.label, 'Backups are listed here after a backup job has run, or when this storage already holds backups of this account.'));
            } else {
                body.appendChild(el('div', { class: 'gcb-table-wrap' }, el('table', { class: 'gcb-table gcb-restore-table' },
                    el('thead', {}, el('tr', {}, el('th', { text: 'Backup' }), el('th', { text: 'Created' }), el('th', { class: 'gcb-right', text: 'Size' }), el('th', { class: 'gcb-right', text: 'Actions' }))),
                    el('tbody', {}, data.files.map(function (f) {
                        return el('tr', { class: f.locked ? 'gcb-locked' : null },
                            el('td', {},
                                el('div', { class: 'gcb-cell-head' }, el('strong', { class: 'gcb-cell-title', title: f.name, text: f.type_text.replace(/ \(changes #\d+\)$/, '') }),
                                    f.incremental ? el('span', { class: 'gcb-chip gcb-chip-inc gcb-chip-icon', title: 'Incremental: only the files changed since the previous backup', 'aria-label': 'Incremental' }, icon('layers')) : null,
                                    f.locked ? el('span', { class: 'gcb-chip gcb-chip-lock gcb-chip-icon', title: 'Locked: kept when old backups are removed', 'aria-label': 'Locked' }, icon('lock')) : null),
                                f.note ? el('span', { class: 'gcb-file-note' }, icon('note'), el('span', { text: f.note })) : null),
                            el('td', { class: 'gcb-nowrap', text: f.time_text }),
                            el('td', { class: 'gcb-nowrap gcb-right', text: f.size_text || '\u2013' }),
                            el('td', { class: 'gcb-right' }, el('div', { class: 'gcb-row-actions' },
                                iconBtn('Restore\u2026', 'restore', 'primary', function () { restoreForm(d, f); }, { disabled: busyRestore, title: busyRestore ? 'A restore is in progress' : null }),
                                iconOnly('download', 'Copy to home folder', '', function () { copyToHome(d, f); }, { disabled: busyRestore }),
                                iconOnly(f.locked ? 'unlock' : 'lock', f.locked ? 'Unlock backup' : 'Lock backup', f.locked ? 'on' : '', function (e) { toggleLock(d, f, e.currentTarget, data); },
                                    { title: f.locked ? 'Unlock: this backup can be removed when old backups are cleaned up' : 'Lock: keep this backup when old backups are cleaned up' }),
                                iconOnly('note', f.note ? 'Edit note' : 'Add note', '', function () { noteForm(d, f, data); }))));
                    })))));
            }
            body.appendChild(el('p', { class: 'gcb-note-line', text: (loading ? 'Checking the storage\u2026 ' : '') + (data.scanned_text ? 'Last checked: ' + data.scanned_text : '') }));
        }

        redrawList = function (data) { if (body.isConnected) { draw(data, false); } };

        function loadList(force) {
            var id = restoreDest;
            draw(restoreCache[id] || null, true);
            busy(refresh, true, 'Checking\u2026');
            api('backups_list', { dest_id: id, refresh: !!force || !restoreCache[id] }).then(function (data) {
                restoreCache[id] = data;
                if (restoreDest === id && body.isConnected) { draw(data, false); }
            }).catch(function (err) {
                if (body.isConnected) { body.textContent = ''; body.appendChild(el('div', { class: 'gcb-alert gcb-alert-error', text: err.message })); }
            }).then(function () { busy(refresh, false); });
        }
        // Read the storage when the tab is opened; automatic page refreshes reuse the last list.
        loadList(!restoreCache[restoreDest]);
        return wrap;
    }

    var redrawList = function () {};

    // ------------------------------------------------------------ exclusions

    function renderExclusions() {
        var x = S.exclusions;
        if (!x) { return emptyState('Exclusions are not available', 'Your hosting provider has not enabled this feature.'); }
        var b = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary', text: 'Save exclusions' });
        var ta = el('textarea', { name: 'patterns', class: 'gcb-input gcb-textarea', rows: 8, spellcheck: 'false', placeholder: '/public_html/old-site\n*.iso\nnode_modules' });
        ta.value = x.mine.join('\n');
        ta.addEventListener('input', function () { editing = true; });
        var form = el('form', { class: 'gcb-form gcb-form-flat', novalidate: true },
            field('One rule per line, up to ' + x.max, ta,
                'Start with / for a path in your home folder, for example /public_html/videos. Without /, a rule matches anywhere, for example *.iso or node_modules. * and ? are wildcards. Databases are always backed up.'),
            el('div', { class: 'gcb-form-actions' }, b));
        submitForm(form, b, 'Saving\u2026', function (v) {
            return api('excludes_save', { patterns: v.patterns || '' }).then(function (r) { editing = false; toast(r.message); load(); });
        });
        var host = el('div', {},
            el('p', { class: 'gcb-muted', text: 'Set by your hosting provider. These rules apply to every file backup.' }),
            el('ul', { class: 'gcb-excl-list' }, x.admin.map(function (p) { return el('li', { class: 'gcb-mono', text: p }); })),
            x.archive_limit_text ? el('p', { class: 'gcb-muted', text: 'Archive files (.zip, .rar, .tar.gz, .sql and similar) larger than ' + x.archive_limit_text + ' are also left out.' }) : null,
            x.mail_limit_text ? el('div', { class: 'gcb-alert ' + (x.mail_over ? 'gcb-alert-warn' : 'gcb-alert-info'),
                text: x.mail_over ? 'Your mailboxes use ' + x.mail_usage_text + ' (checked ' + x.mail_checked_text + '), which is more than the ' + x.mail_limit_text + ' limit for backups. E-mail messages are therefore not backed up; e-mail accounts, folders and filters still are.'
                    : 'E-mail is backed up while your mailboxes stay under ' + x.mail_limit_text + (x.mail_usage_text ? ' (currently ' + x.mail_usage_text + ')' : '') + '.' }) : null);
        return el('div', { class: 'gcb-cols' },
            card('Your exclusions', null, form),
            card('Always excluded', null, el('div', { class: 'gcb-card-body' }, host)));
    }

    function toggleLock(d, f, b, data) {
        busy(b, true, f.locked ? 'Unlocking\u2026' : 'Locking\u2026');
        api('backup_mark', { dest_id: d.id, file_id: f.id, locked: !f.locked }).then(function (r) {
            f.locked = r.locked;
            toast(r.message);
            redrawList(data);
        }).catch(function (err) { busy(b, false); toast(err.message, 'error'); });
    }

    function noteForm(d, f, data) {
        var b = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary', text: 'Save note' });
        var form = el('form', { class: 'gcb-form', novalidate: true },
            el('p', { class: 'gcb-mono gcb-muted', text: f.name }),
            field('Note', input('note', f.note, { maxlength: S.limits.note_length || 300, placeholder: 'For example: before the theme update', spellcheck: 'true' }), 'Only you see this note. It is kept on this server, not in the storage.'),
            el('div', { class: 'gcb-form-actions' },
                f.note ? btn('Remove note', 'danger', function () { save(''); }) : null,
                btn('Cancel', '', function () { dlg.close(); }), b));
        var dlg = modal('Backup note', form);
        function save(text) {
            return api('backup_mark', { dest_id: d.id, file_id: f.id, note: text }).then(function (r) {
                f.note = r.note;
                dlg.close();
                toast(r.message);
                redrawList(data);
            });
        }
        submitForm(form, b, 'Saving\u2026', function (v) { return save(v.note || ''); });
        var inp = form.querySelector('input[name=note]');
        inp.focus();
    }

    function restoreForm(d, f) {
        var full = f.type === 'full';
        var hasFiles = f.type !== 'databases';
        var hasDbs = f.type !== 'homedir';
        var b = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary gcb-btn-lg', text: 'Start restore' });
        b.insertBefore(icon('restore'), b.firstChild);
        var filesBox = full ? checkbox('files', 'Website files, e-mail and other files in the home folder', true) : null;
        var dbBox = full ? checkbox('databases', 'MySQL databases', true) : null;
        var targetNew = el('input', { type: 'radio', name: 'target', value: 'new', checked: true });
        var targetOrig = el('input', { type: 'radio', name: 'target', value: 'original' });
        var where = hasFiles ? el('div', { class: 'gcb-field' }, el('span', { class: 'gcb-field-label', text: 'Where should the files go?' }),
            el('label', { class: 'gcb-radio' }, targetNew, el('span', {}, el('strong', { text: 'Into a new folder' }), el('small', { text: 'Safe: nothing is replaced. Files go to ~/gryphon-backup-restores/restore-\u2026' }))),
            el('label', { class: 'gcb-radio' }, targetOrig, el('span', {}, el('strong', { text: 'Back to their original place' }), el('small', { text: 'Current files with the same name are replaced by the backup copies.' })))) : null;
        var dbNote = hasDbs ? el('div', { class: 'gcb-alert gcb-alert-warn', text: 'Databases: the tables in the backup replace the current tables with the same name. A database that no longer exists is created again.' }) : null;
        var confirm = el('label', { class: 'gcb-check gcb-confirm' }, el('input', { type: 'checkbox', name: 'confirm' }), ' I understand that current files or databases may be replaced.');
        function sync() {
            var files = hasFiles && (!filesBox || filesBox.querySelector('input').checked);
            var dbs = hasDbs && (!dbBox || dbBox.querySelector('input').checked);
            if (where) { where.style.display = files ? '' : 'none'; }
            if (dbNote) { dbNote.style.display = dbs ? '' : 'none'; }
            var risky = dbs || (files && targetOrig.checked);
            confirm.style.display = risky ? '' : 'none';
            b.disabled = (!files && !dbs) || (risky && !confirm.querySelector('input').checked);
        }
        var form = el('form', { class: 'gcb-form', novalidate: true },
            el('div', { class: 'gcb-restore-file' }, el('span', { class: 'gcb-icobox gcb-icobox-sm' }, icon(kindOf(d))),
                el('div', {}, el('strong', { text: f.type_text + ' \u00b7 ' + f.time_text }), el('span', { class: 'gcb-mono gcb-muted', text: f.name + (f.size_text ? ' (' + f.size_text + ')' : '') }))),
            f.incremental ? el('div', { class: 'gcb-note' }, icon('info'), el('span', { text: 'This is an incremental backup. The restore uses the full backup of ' + f.base_text + ' and then ' + (f.parts - 1) + ' set' + (f.parts === 2 ? '' : 's') + ' of changes, up to this one. Into a new folder you get the files exactly as they were at this time; back in the original place, files are only written, never deleted.' })) : null,
            full ? el('div', { class: 'gcb-field' }, el('span', { class: 'gcb-field-label', text: 'What to restore' }), filesBox, dbBox) : null,
            where, dbNote, confirm,
            full && !f.incremental ? el('div', { class: 'gcb-note' }, icon('info'), el('span', { text: 'E-mail accounts, DNS zones and cPanel settings are not changed here. For a complete account restore, contact support: this file is in cPanel\u2019s own backup format.' })) : null,
            el('div', { class: 'gcb-form-actions' }, btn('Cancel', '', function () { dlg.close(); }), b));
        form.addEventListener('change', sync);
        var dlg = modal('Restore backup', form);
        sync();
        submitForm(form, b, 'Starting\u2026', function (v) {
            return api('restore_start', {
                // The confirmation only counts while it is shown (it can stay ticked after being hidden).
                dest_id: d.id, file_id: f.id, mode: 'restore', target: v.target || 'new', confirm: confirm.style.display !== 'none' && !!v.confirm,
                files: full ? !!v.files : hasFiles, databases: full ? !!v.databases : hasDbs
            }).then(function (r) { dlg.close(); toast(r.message); load(); });
        });
        // submitForm re-enables the button after a failed try; keep the confirmation rule.
        form.addEventListener('submit', function () { setTimeout(sync, 0); });
    }

    function copyToHome(d, f) {
        var what = f.incremental
            ? 'This incremental backup needs ' + f.parts + ' files: the full backup of ' + f.base_text + ' and each set of changes up to this one. All of them will be saved in ~/gryphon-backup-restores. They use disk space in your account; you can download them with File Manager.'
            : f.name + (f.size_text ? ' (' + f.size_text + ')' : '') + ' will be saved in ~/gryphon-backup-restores. It uses disk space in your account; you can download it with File Manager.';
        confirmBox('Copy this backup to your home folder?', what, 'Copy to home folder', 'primary', function () {
            return api('restore_start', { dest_id: d.id, file_id: f.id, mode: 'download' }).then(function (r) { toast(r.message); load(); });
        });
    }

    // ------------------------------------------------------------ destinations

    function chooseType() {
        var dlg = modal('Add storage', el('div', { class: 'gcb-modal-body' },
            el('p', { class: 'gcb-muted', text: 'Select the storage service that will receive your backups.' }),
            tiles(function (p) { dlg.close(); p.open(); })));
    }

    function afterConnect(r) {
        toast(r.message || 'Connected.', r.ok === false ? 'error' : 'ok');
        return load().then(function () {
            if (!S.jobs.length && r.destination) { jobForm(null, r.destination.id); }
        });
    }

    function oauthForm(type, existing) {
        var name = KIND_NAMES[type];
        var who = type === 'gdrive' ? 'Google' : 'Microsoft';
        var b = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary gcb-btn-lg', text: existing ? 'Sign in again with ' + who : 'Sign in with ' + who });
        var form = el('form', { class: 'gcb-form', novalidate: true },
            existing ? el('p', { text: 'Sign in again to renew access for "' + existing.label + '".' }) : el('div', { class: 'gcb-grid' },
                field('Name', input('label', name, { maxlength: 60, required: true }), 'Shown in your list of storages.'),
                field('Folder name', input('folder', 'Gryphon Backup', { maxlength: 80 }), type === 'gdrive' ? 'Created in your Google Drive.' : 'Created in OneDrive under Apps.')),
            el('div', { class: 'gcb-note' }, icon('lock'), el('span', { text: 'A new tab opens on ' + who + '\u2019s own sign-in page. We never see your password. ' + (type === 'gdrive' ? 'This app can only see the backup files it creates, not the rest of your Drive.' : 'This app can only see its own folder, not the rest of your OneDrive.') })),
            el('div', { class: 'gcb-form-actions' }, b));
        var stop = false;
        var dlg = openView(existing ? 'Reconnect ' + name : 'Connect ' + name, form, function () { stop = true; }, type);
        submitForm(form, b, 'Waiting for sign-in\u2026', function (v) {
            // Open the tab now (inside the click) so popup blockers allow it; navigate once we have the URL.
            var win = window.open('about:blank', '_blank');
            if (win) { try { win.opener = null; } catch (e) { /* ignore */ } }
            return api('oauth_start', { provider: type, label: v.label, folder: v.folder, reconnect: existing ? existing.id : '' }).then(function (r) {
                if (win) { win.location.href = r.url; }
                else {
                    form.appendChild(el('p', {}, 'Your browser blocked the new tab. ', el('a', { href: r.url, target: '_blank', rel: 'noopener noreferrer', text: 'Click here to sign in' }), '.'));
                }
                var started = Date.now();
                return new Promise(function (resolve, reject) {
                    (function poll() {
                        if (stop) { resolve(); return; }
                        if (Date.now() - started > 14 * 60 * 1000) { reject(new Error('The sign-in took too long. Please try again.')); return; }
                        api('oauth_poll', { state: r.state }).then(function (p) {
                            if (p.status === 'done') {
                                stop = true;
                                dlg.close();
                                if (existing) { toast(p.message || (name + ' reconnected.'), p.ok === false ? 'error' : 'ok'); load(); }
                                else { afterConnect(p); }
                                resolve();
                            } else { setTimeout(poll, 3000); }
                        }).catch(reject);
                    })();
                });
            }).catch(function (err) { if (win && !win.closed) { win.close(); } throw err; });
        });
    }

    function s3Form(d) {
        var s = d ? d.settings : {};
        var b = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary gcb-btn-lg', text: d ? 'Test and save' : 'Test and connect' });
        var classes = S.capabilities.storage_classes.map(function (c) { return [c, c === '' ? 'Default (Standard)' : c]; });
        var form = el('form', { class: 'gcb-form', novalidate: true },
            field('Name', input('label', d ? d.label : 'Amazon S3', { maxlength: 60 })),
            el('div', { class: 'gcb-grid' },
                field('Access Key ID', input('access_key', '', { maxlength: 128, placeholder: d ? 'Saved (' + (d.access_key_hint || '') + '); leave empty to keep' : '' })),
                field('Secret Access Key', input('secret_key', '', { type: 'password', maxlength: 256, autocomplete: 'new-password', placeholder: d ? 'Saved; leave empty to keep' : '' }))),
            el('div', { class: 'gcb-grid' },
                field('Bucket', input('bucket', s.bucket, { maxlength: 63 })),
                field('Region', input('region', s.region || 'us-east-1', { maxlength: 40 }), 'e.g. us-east-1, ap-south-1. Cloudflare R2: auto')),
            field('Folder inside the bucket (optional)', input('prefix', s.prefix, { maxlength: 255, placeholder: 'backups/mysite' })),
            el('details', { class: 'gcb-more', open: d && (s.endpoint || s.path_style || s.storage_class) ? true : null },
                el('summary', { text: 'Other S3-compatible services and advanced options' }),
                field('Endpoint (leave empty for Amazon S3)', input('endpoint', s.endpoint, { maxlength: 255, placeholder: 's3.wasabisys.com' }),
                    'Wasabi: s3.<region>.wasabisys.com \u00b7 Backblaze B2: s3.<region>.backblazeb2.com \u00b7 R2: <account-id>.r2.cloudflarestorage.com'),
                el('div', { class: 'gcb-grid' },
                    field('Storage class', select('storage_class', classes, s.storage_class || '')),
                    el('div', { class: 'gcb-field' }, checkbox('path_style', 'Use path-style addressing (some S3-compatible services need this)', !!s.path_style)))),
            el('div', { class: 'gcb-note' }, icon('lock'), el('span', { text: 'Tip: create a key that can only access this one bucket. It needs to upload, list and delete files.' })),
            el('div', { class: 'gcb-form-actions' }, b));
        var dlg = openView(d ? 'Edit Amazon S3 storage' : 'Connect Amazon S3', form, null, 's3');
        submitForm(form, b, 'Testing the connection\u2026', function (v) {
            return api('dest_save', {
                id: d ? d.id : '', type: 's3', label: v.label,
                settings: { bucket: v.bucket, region: v.region, endpoint: v.endpoint, prefix: v.prefix, storage_class: v.storage_class, path_style: v.path_style },
                secrets: { access_key: v.access_key, secret_key: v.secret_key }
            }).then(function (r) { dlg.close(); if (d) { toast(r.message); load(); } else { afterConnect(r); } });
        });
    }

    function bunnyForm(d) {
        var s = d ? d.settings : {};
        var b = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary gcb-btn-lg', text: d ? 'Test and save' : 'Test and connect' });
        var regions = Object.keys(S.capabilities.bunny_regions || {}).map(function (h) { return [h, S.capabilities.bunny_regions[h] + ' \u2014 ' + h]; });
        if (s.host && !S.capabilities.bunny_regions[s.host]) { regions.push([s.host, s.host]); }
        var form = el('form', { class: 'gcb-form', novalidate: true },
            el('div', { class: 'gcb-note gcb-note-info' }, icon('info'), el('span', {},
                el('strong', { text: 'One-time setup in your bunny.net account: ' }),
                'create a Storage Zone (the Standard tier is the cheapest; pick the region nearest to you), open its ',
                el('strong', { text: 'FTP & API Access' }), ' page and copy the zone name and password here.')),
            field('Name', input('label', d ? d.label : 'Bunny Storage', { maxlength: 60 })),
            el('div', { class: 'gcb-grid' },
                field('Storage zone name', input('zone', s.zone, { maxlength: 64, placeholder: 'my-backups' }), 'As shown in Bunny, e.g. my-backups'),
                field('Storage zone password', input('password', '', { type: 'password', maxlength: 128, autocomplete: 'new-password', placeholder: d ? 'Saved; leave empty to keep' : '' }), 'The zone password, not your account API key.')),
            el('div', { class: 'gcb-grid' },
                field('Region (Hostname)', select('host', regions, s.host || 'storage.bunnycdn.com'), 'Must match the Hostname on the FTP & API Access page.'),
                field('Folder in the zone (optional)', input('folder', d ? s.folder : 'cpanel-backups', { maxlength: 255 }))),
            el('div', { class: 'gcb-note' }, icon('shield'), el('span', { text: 'Your backups are stored in your own Bunny account. You manage its billing and settings; ' + (S.brand || 'we') + ' does not keep a copy. If the Bunny account is closed or unpaid, Bunny may delete the backups.' })),
            el('div', { class: 'gcb-form-actions' }, b));
        var dlg = openView(d ? 'Edit Bunny Storage' : 'Connect Bunny Storage', form, null, 'bunny');
        submitForm(form, b, 'Testing the connection\u2026', function (v) {
            return api('dest_save', {
                id: d ? d.id : '', type: 'bunny', label: v.label,
                settings: { zone: v.zone, host: v.host, folder: v.folder },
                secrets: { password: v.password }
            }).then(function (r) { dlg.close(); if (d) { toast(r.message); load(); } else { afterConnect(r); } });
        });
    }

    /** mode: 'sftp' (SSH only) or 'ftp' (FTPS / FTP). When editing it follows the saved protocol. */
    function ftpForm(d, mode) {
        var s = d ? d.settings : {};
        if (d) { mode = s.protocol === 'sftp' ? 'sftp' : 'ftp'; }
        var sftp = mode === 'sftp';
        var protos = S.capabilities.ftp_protocols.filter(function (p) { return sftp ? p === 'sftp' : p !== 'sftp'; });
        if (!protos.length) { toast('This connection type is not available on this server.', 'error'); return; }
        var proto = s.protocol && protos.indexOf(s.protocol) >= 0 ? s.protocol : protos[0];
        var b = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary gcb-btn-lg', text: d ? 'Test and save' : 'Test and connect' });
        var portInput = input('port', s.port || PROTO_PORTS[proto], { type: 'number', min: 1, max: 65535 });
        var protoSel = sftp ? input('protocol', 'sftp', { type: 'hidden' }) : select('protocol', protos.map(function (p) { return [p, PROTO_NAMES[p] || p]; }), proto);
        var plainWarn = el('div', { class: 'gcb-alert gcb-alert-warn', text: 'Plain FTP sends your password and files unencrypted. Use FTPS or SFTP if your server supports it.' });
        var tlsRow = el('div', { class: 'gcb-field' }, checkbox('verify_tls', 'Verify the server\u2019s TLS certificate (recommended)', d ? !!s.verify_tls : true));
        var rescan = sftp && d ? el('div', { class: 'gcb-field' }, checkbox('rescan_key', 'The server key has changed: read it again', false)) : null;
        var userField = field(sftp ? 'SSH user name' : 'FTP user name', input('username', s.username, { maxlength: 128 }));
        var pwField = field(sftp ? 'SSH password' : 'FTP password', input('password', '', { type: 'password', maxlength: 256, autocomplete: 'new-password', placeholder: d && (s.auth || 'password') === 'password' ? 'Saved; leave empty to keep' : '' }));
        var savedAuth = s.auth || 'password';
        var authSel = sftp ? select('auth', [['password', 'Password'], ['key', 'SSH key (we create it for you)'], ['own_key', 'My own private key']], savedAuth) : null;
        var keyId = input('key_id', '', { type: 'hidden' });
        var keyBox = sftp ? sshKeyBox(d && savedAuth === 'key' ? d : null, keyId) : null;
        var ownBox = sftp ? el('div', {},
            field('Private key', el('textarea', { name: 'private_key', class: 'gcb-input gcb-textarea', rows: 6, spellcheck: 'false', autocomplete: 'off',
                placeholder: d && savedAuth === 'own_key' ? 'Saved; leave empty to keep' : '-----BEGIN OPENSSH PRIVATE KEY-----\n...\n-----END OPENSSH PRIVATE KEY-----' }),
                'OpenSSH or PEM format. For a PuTTY .ppk key, export it as OpenSSH key in PuTTYgen first.'),
            field('Passphrase (only if the key has one)', input('passphrase', '', { type: 'password', maxlength: 256, autocomplete: 'new-password', placeholder: d && savedAuth === 'own_key' ? 'Saved; leave empty to keep' : '' }))) : null;
        function sync() {
            var p = protoSel.value;
            plainWarn.style.display = p === 'ftp' ? 'block' : 'none';
            tlsRow.style.display = (p === 'ftps' || p === 'ftps_implicit') ? 'block' : 'none';
            if (sftp) {
                pwField.style.display = authSel.value === 'password' ? '' : 'none';
                keyBox.box.style.display = authSel.value === 'key' ? '' : 'none';
                ownBox.style.display = authSel.value === 'own_key' ? '' : 'none';
                if (authSel.value === 'key') { keyBox.ensure(); }
            }
        }
        if (sftp) { authSel.addEventListener('change', sync); }
        if (!sftp) { protoSel.addEventListener('change', function () { portInput.value = PROTO_PORTS[protoSel.value]; sync(); }); }
        var form = el('form', { class: 'gcb-form', novalidate: true },
            field('Name', input('label', d ? d.label : (sftp ? 'My SFTP server' : 'My FTP server'), { maxlength: 60 })),
            sftp ? protoSel : field('Connection type', protoSel),
            plainWarn,
            el('div', { class: 'gcb-grid gcb-grid-hostport' },
                field('Server', input('host', s.host, { maxlength: 253, placeholder: 'backup.example.com or 203.0.113.10' })),
                field('Port', portInput)),
            sftp ? el('div', { class: 'gcb-grid' }, userField, field('Log in with', authSel)) : el('div', { class: 'gcb-grid' }, userField, pwField),
            sftp ? pwField : null, sftp ? keyBox.box : null, sftp ? keyId : null, ownBox,
            field('Folder (optional)', input('dir', s.dir, { maxlength: 255, placeholder: sftp ? '/home/backups' : 'backups' }), 'Start with / for a full path (e.g. /home/backups). Without /, it is inside the folder you land in after logging in. Created if missing.'),
            tlsRow, rescan,
            el('div', { class: 'gcb-note' }, icon('lock'), el('span', { text: sftp ? 'Passwords and private keys are stored encrypted and never shown again. The server\u2019s SSH key is recorded when you connect, and later connections must show the same key.' : 'Your password is stored encrypted and is never shown again.' })),
            el('div', { class: 'gcb-form-actions' }, b));
        sync();
        var dlg = openView(d ? 'Edit ' + KIND_NAMES[mode] + ' storage' : 'Connect ' + (sftp ? 'an SFTP (SSH) server' : 'an FTP server'), form, null, mode);
        submitForm(form, b, 'Testing the connection\u2026', function (v) {
            return api('dest_save', {
                id: d ? d.id : '', type: 'ftp', label: v.label,
                settings: { protocol: v.protocol, host: v.host, port: v.port, dir: v.dir, verify_tls: v.verify_tls, rescan_key: !!v.rescan_key, auth: v.auth || 'password', key_id: v.key_id || '' },
                secrets: v.auth === 'key' ? { username: v.username }
                    : v.auth === 'own_key' ? { username: v.username, private_key: v.private_key || '', passphrase: v.passphrase || '' }
                    : { username: v.username, password: v.password }
            }).then(function (r) { dlg.close(); if (d) { toast(r.message); load(); } else { afterConnect(r); } });
        });
    }

    /**
     * The "SSH key (we create it for you)" panel: asks the server for a new key pair the first
     * time it is shown (or on "Create a new key") and shows the public key to copy.
     */
    function sshKeyBox(d, keyIdInput) {
        var pub = el('textarea', { class: 'gcb-input gcb-textarea gcb-pubkey', rows: 3, readonly: true, spellcheck: 'false', 'aria-label': 'Public key' });
        var fp = el('small', { class: 'gcb-help' });
        var cmd = el('code', { class: 'gcb-cmd' });
        var status = el('div', { class: 'gcb-help' });
        var started = false;
        function show(p, f) {
            pub.value = p;
            fp.textContent = f ? 'Fingerprint: ' + f : '';
            cmd.textContent = "mkdir -p ~/.ssh && chmod 700 ~/.ssh && echo '" + p + "' >> ~/.ssh/authorized_keys && chmod 600 ~/.ssh/authorized_keys";
        }
        function create() {
            started = true;
            busy(newBtn, true, 'Creating key\u2026');
            status.textContent = '';
            api('sftp_keygen', {}).then(function (r) {
                keyIdInput.value = r.key_id;
                show(r.public_key, r.fingerprint);
                busy(newBtn, false);
            }).catch(function (err) { busy(newBtn, false); started = false; status.textContent = err.message; });
        }
        function copy(text, b) {
            var done = function () { b.textContent = 'Copied'; setTimeout(function () { b.textContent = 'Copy'; }, 1500); };
            if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done, function () { pub.select(); }); }
            else { pub.select(); try { document.execCommand('copy'); done(); } catch (e) { /* select is enough */ } }
        }
        var copyBtn = btn('Copy', '', function () { if (pub.value) { copy(pub.value, copyBtn); } });
        var copyCmd = btn('Copy', '', function () { if (cmd.textContent) { copy(cmd.textContent, copyCmd); } });
        var newBtn = btn('Create a new key', '', function () { create(); });
        if (d && d.public_key) { started = true; show(d.public_key, d.key_fingerprint); }
        var box = el('div', { class: 'gcb-keybox' },
            el('div', { class: 'gcb-field-label', text: 'Public key: add it to the server' }),
            pub, fp,
            el('div', { class: 'gcb-keybox-actions' }, copyBtn, newBtn),
            el('ol', { class: 'gcb-steps' },
                el('li', { text: 'Log in to your backup server as the SSH user above.' }),
                el('li', {}, 'Add the public key to ', el('code', { text: '~/.ssh/authorized_keys' }), '. This command does it:',
                    el('div', { class: 'gcb-steps-cmd' }, cmd, copyCmd)),
                el('li', { text: 'Come back here and click Test and connect.' })),
            status,
            el('small', { class: 'gcb-help', text: 'The private key stays on this hosting server, encrypted. If you delete this storage, also remove the key line from authorized_keys.' }));
        return { box: box, ensure: function () { if (!started) { create(); } } };
    }

    function testDest(d, b) {
        busy(b, true, 'Testing\u2026');
        api('dest_test', { id: d.id }).then(function (r) {
            toast(r.message, r.ok ? 'ok' : 'error');
            load();
        }).catch(function (err) { toast(err.message, 'error'); busy(b, false); });
    }

    function deleteDest(d) {
        confirmBox('Remove \u201c' + d.label + '\u201d?', 'The saved login details are erased from this server. Backups already stored there are not deleted.', 'Remove storage', 'danger', function () {
            return api('dest_delete', { id: d.id }).then(function (r) { toast(r.message); load(); });
        });
    }

    // ------------------------------------------------------------ jobs

    function jobForm(j, presetDest) {
        var first = !j && !S.jobs.length;
        var b = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary gcb-btn-lg', text: j ? 'Save job' : 'Create job' });
        var types = Object.keys(S.capabilities.backup_types).map(function (k) { return [k, S.capabilities.backup_types[k]]; });
        var hours = []; for (var h = 0; h < 24; h++) { hours.push([h, (h < 10 ? '0' : '') + h + ':00 \u2013 ' + (h < 10 ? '0' : '') + h + ':59']); }
        var mdays = []; for (var md = 1; md <= 28; md++) { mdays.push([md, String(md)]); }
        var freqSel = select('frequency', [['daily', 'Every day'], ['weekly', 'Every week'], ['monthly', 'Every month']], j ? j.frequency : 'daily');
        var wdField = field('Day of the week', select('weekday', DAYS.map(function (n, i) { return [i, n]; }), j ? j.weekday : 0));
        var mdField = field('Day of the month', select('monthday', mdays, j ? j.monthday : 1));
        var typeSel = select('backup_type', types, j ? j.backup_type : 'full');
        var incBox = checkbox('incremental', 'Incremental: after a full backup, upload only what changed', j ? j.incremental : false);
        var everyField = field('New full backup every', select('full_every', [[3, '3 days'], [7, '7 days'], [14, '14 days'], [30, '30 days']], j ? j.full_every : 7));
        var incHelp = el('small', { class: 'gcb-help', text: 'Each run uploads only new and changed files, so backups are faster and use much less space. Databases and account settings are still saved in full every time. A restore uses the full backup plus the changes up to the day you pick.' });
        var incRow = el('div', { class: 'gcb-field gcb-inc' }, incBox, incHelp);
        function sync() {
            wdField.style.display = freqSel.value === 'weekly' ? '' : 'none';
            mdField.style.display = freqSel.value === 'monthly' ? '' : 'none';
            var canInc = typeSel.value !== 'databases';
            incRow.style.display = canInc ? '' : 'none';
            everyField.style.display = canInc && incBox.querySelector('input').checked ? '' : 'none';
        }
        freqSel.addEventListener('change', sync);
        typeSel.addEventListener('change', sync);
        incBox.querySelector('input').addEventListener('change', sync);
        var form = el('form', { class: 'gcb-form', novalidate: true },
            first ? el('div', { class: 'gcb-note gcb-note-ok' }, el('span', { text: 'Storage connected. Now choose what to back up and when.' })) : null,
            field('Job name', input('label', j ? j.label : 'Daily backup', { maxlength: 60 })),
            el('div', { class: 'gcb-grid' },
                field('What to back up', typeSel,
                    'Full account includes files, databases, e-mail and settings, in cPanel\u2019s backup format.'),
                field('Where to send it', select('destination_id', S.destinations.map(function (d) { return [d.id, d.label + ' (' + KIND_NAMES[kindOf(d)] + ')']; }), j ? j.destination_id : (presetDest || '')))),
            el('div', { class: 'gcb-grid' },
                field('How often', freqSel),
                field('Start time (server time)', select('hour', hours, j ? j.hour : 2), 'The exact minute is picked for you to spread the load.')),
            el('div', { class: 'gcb-grid' }, wdField, mdField),
            incRow,
            el('div', { class: 'gcb-grid' }, everyField),
            el('div', { class: 'gcb-grid' },
                field('Backups to keep', input('retention', j ? j.retention : 7, { type: 'number', min: 1, max: S.limits.max_retention }), 'Older backups made by this job are deleted from your storage. Max ' + S.limits.max_retention + '. Incremental: a full backup and its changes are kept or removed together.'),
                field('E-mail me', select('notify', [['failure', 'Only when a backup fails'], ['always', 'After every backup'], ['never', 'Never']], j ? j.notify : 'failure'))),
            el('div', { class: 'gcb-field' }, checkbox('enabled', 'Job is active (runs on schedule)', j ? j.enabled : true)),
            el('div', { class: 'gcb-form-actions' }, first ? btn('Later', '', function () { dlg.close(); }) : null, b));
        sync();
        var dlg = modal(j ? 'Edit backup job' : first ? 'Step 2 of 2: Schedule your backups' : 'New backup job', form);
        submitForm(form, b, 'Saving\u2026', function (v) {
            v.id = j ? j.id : '';
            return api('job_save', v).then(function (r) { dlg.close(); toast(r.message); tab = 'jobs'; load(); });
        });
    }

    function runJob(j) {
        confirmBox('Run \u201c' + j.label + '\u201d now?', 'The backup starts with the job\u2019s usual settings. You can start up to ' + S.limits.manual_runs_per_day + ' backups manually per day.', 'Start backup', 'primary', function () {
            return api('job_run', { id: j.id }).then(function (r) { toast(r.message); load(); });
        });
    }

    function deleteJob(j) {
        confirmBox('Delete the backup job \u201c' + j.label + '\u201d?', 'The job stops running. Backups it has already made stay in your storage.', 'Delete job', 'danger', function () {
            return api('job_delete', { id: j.id }).then(function (r) { toast(r.message); load(); });
        });
    }

    function confirmBox(title, text, okText, okKind, action) {
        var ok = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-' + (okKind === 'danger' ? 'danger-solid' : 'primary'), text: okText });
        var form = el('form', { class: 'gcb-form' }, el('p', { text: text }),
            el('div', { class: 'gcb-form-actions' }, btn('Cancel', '', function () { dlg.close(); }), ok));
        var dlg = modal(title, form);
        submitForm(form, ok, 'Please wait\u2026', function () { return action().then(function () { dlg.close(); }); });
    }

    load();
})();

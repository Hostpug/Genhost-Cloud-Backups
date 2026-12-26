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
    var tab = ({ '#storage': 'storage', '#restore': 'restore', '#activity': 'activity' })[location.hash] || 'jobs';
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
        for (var i = 2; i < arguments.length; i++) {
            var kid = arguments[i];
            if (kid === null || kid === undefined || kid === false) { continue; }
            if (Array.isArray(kid)) { kid.forEach(function (k) { if (k) { e.appendChild(typeof k === 'string' ? document.createTextNode(k) : k); } }); }
            else { e.appendChild(typeof kid === 'string' ? document.createTextNode(kid) : kid); }
        }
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

    function toast(msg, kind) {
        var t = el('div', { class: 'gcb-toast gcb-toast-' + (kind || 'ok'), role: 'status', text: msg });
        document.body.appendChild(t);
        setTimeout(function () { t.classList.add('gcb-toast-out'); }, kind === 'error' ? 9000 : 5000);
        setTimeout(function () { t.remove(); }, kind === 'error' ? 9600 : 5600);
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

    function statusPill(status, text) {
        var map = { success: 'ok', ok: 'ok', warning: 'warn', failed: 'bad', error: 'bad', reconnect: 'bad', running: 'run', queued: 'run' };
        return el('span', { class: 'gcb-pill gcb-pill-' + (map[status] || 'idle'), text: text });
    }

    // ------------------------------------------------------------ load / render

    function load() {
        return api('status').then(function (d) {
            S = d;
            render();
        }).catch(function (err) {
            root.textContent = '';
            root.appendChild(el('div', { class: 'gcb-alert gcb-alert-error', text: err.message }));
        });
    }

    function scheduleRefresh() {
        clearTimeout(refreshTimer);
        var active = S && (S.jobs.some(function (j) { return j.state === 'running' || j.state === 'queued'; }) || (S.restore && S.restore.state));
        if (active) { refreshTimer = setTimeout(load, 15000); }
    }

    function render() {
        inline = null;
        root.textContent = '';
        if (S.license && !S.license.active) {
            // The server's license is not active: everything is paused, so show only why.
            root.appendChild(renderHeader(false));
            root.appendChild(el('div', { class: 'gcb-alert gcb-alert-error', role: 'alert', text: S.license.message }));
            return;
        }
        var setup = !S.destinations.length && !S.jobs.length;
        root.appendChild(renderHeader(!setup));
        root.appendChild(setup ? renderWelcome() : renderTabs());
        root.appendChild(el('p', { class: 'gcb-foot', text: 'Times are server time (' + S.timezone + '). Server time now: ' + S.server_time + '.' }));
        scheduleRefresh();
    }

    // ------------------------------------------------------------ first-time setup

    function providers() {
        var c = S.capabilities;
        var p = c.ftp_protocols;
        var hasFtp = p.some(function (x) { return x !== 'sftp'; });
        return [
            { kind: 'gdrive', desc: 'Sign in with your Google account', ok: c.gdrive, open: function () { oauthForm('gdrive', null); } },
            { kind: 'onedrive', desc: 'Sign in with your Microsoft account', ok: c.onedrive, open: function () { oauthForm('onedrive', null); } },
            { kind: 's3', desc: 'Also Wasabi, Backblaze B2, Cloudflare R2', ok: true, open: function () { s3Form(null); } },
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
                el('span', { class: 'gcb-tile-desc', text: p.ok ? p.desc : 'Not available on this server yet' }),
                p.ok ? null : el('span', { class: 'gcb-tile-badge', text: 'Coming soon' }));
        }));
    }

    function renderWelcome() {
        var body = el('div', { class: 'gcb-welcome-body' });
        function showTiles() {
            body.textContent = '';
            body.appendChild(el('div', { class: 'gcb-welcome-head' },
                el('div', { class: 'gcb-step', text: 'Step 1 of 2' }),
                el('h2', { text: 'Where should we send your backups?' }),
                el('p', { class: 'gcb-muted', text: 'Choose a storage service. Next you sign in, or enter its login details, and we test the connection.' })));
            body.appendChild(tiles(function (p) { p.open(); }));
        }
        showTiles();
        inline = body;
        return el('section', { class: 'gcb-card gcb-welcome' },
            body,
            el('div', { class: 'gcb-features' },
                feature('lock', 'Encrypted logins', 'Passwords and keys are stored encrypted and never shown again.'),
                feature('clock', 'Runs on its own', 'Daily, weekly or monthly, with old backups removed for you.'),
                feature('restore', 'Easy to restore', 'Full backups use cPanel\u2019s own backup format.')));
    }

    function feature(ic, title, text) {
        return el('div', { class: 'gcb-feature' }, el('span', { class: 'gcb-feature-ico' }, icon(ic)), el('div', {}, el('strong', { text: title }), el('span', { text: text })));
    }

    // ------------------------------------------------------------ dashboard

    function health() {
        var running = S.jobs.some(function (j) { return j.state === 'running'; }) || !!(S.restore && S.restore.state === 'running');
        var bad = S.destinations.some(function (d) { return d.status === 'reconnect' || d.status === 'error'; }) || S.jobs.some(function (j) { return j.last_status === 'failed'; });
        var warn = S.jobs.some(function (j) { return j.last_status === 'warning'; });
        var k = running ? 'run' : bad ? 'bad' : warn ? 'warn' : !S.jobs.length ? 'idle' : 'ok';
        var t = { run: 'Backup running', bad: 'Needs attention', warn: 'Finished with warnings', idle: 'No backup jobs yet', ok: 'All backups healthy' }[k];
        return el('span', { class: 'gcb-health gcb-health-' + k, role: 'status' }, el('span', { class: 'gcb-dot', 'aria-hidden': 'true' }), t);
    }

    function renderHeader(dash) {
        return el('section', { class: 'gcb-card gcb-hero' },
            el('div', { class: 'gcb-hero-top' },
                icon('logo', 'gcb-hero-logo'),
                el('div', { class: 'gcb-hero-name' },
                    el('strong', { text: 'Gryphon Backup' }),
                    el('span', { text: 'Automatic backups of your website, databases and e-mail to your own cloud storage' })),
                dash ? health() : null),
            dash ? renderStats() : null);
    }

    function renderStats() {
        var active = S.jobs.filter(function (j) { return j.enabled; }).length;
        var bad = S.destinations.filter(function (d) { return d.status === 'reconnect' || d.status === 'error'; }).length;
        var last = S.history[0];
        var next = S.jobs.filter(function (j) { return j.next_run > 0; }).sort(function (a, b) { return a.next_run - b.next_run; })[0];
        function stat(label, value, extra) {
            return el('div', { class: 'gcb-stat' }, el('span', { class: 'gcb-stat-label', text: label }), el('strong', { class: 'gcb-stat-value', text: value }), extra);
        }
        return el('div', { class: 'gcb-stats' },
            stat('Last backup', last ? last.started_text : 'None yet',
                last ? statusPill(last.status, last.status === 'success' ? 'Successful' : last.status === 'warning' ? 'Warning' : 'Failed') : el('small', { text: 'Run a job to make your first backup' })),
            stat('Next backup', next ? next.next_run_text : 'Not scheduled', el('small', { text: next ? next.label : (S.jobs.length ? 'All jobs are paused' : 'Create a backup job') })),
            stat('Backup jobs', active + ' active', el('small', { text: S.jobs.length + ' of ' + S.limits.max_jobs + ' used' })),
            stat('Storage', S.destinations.length + ' connected', bad ? statusPill('error', bad + ' need' + (bad === 1 ? 's' : '') + ' attention') : statusPill('ok', 'All working')));
    }

    function renderTabs() {
        var defs = [['jobs', 'Backup jobs', S.jobs.length], ['storage', 'Storage', S.destinations.length], ['restore', 'Restore', null], ['activity', 'Activity', null]];
        var panel = el('div', { class: 'gcb-panel', role: 'tabpanel' });
        var nav = el('div', { class: 'gcb-tabs', role: 'tablist' });
        function show(id) {
            tab = id;
            if (history.replaceState) { history.replaceState(null, '', id === 'jobs' ? location.pathname + location.search : '#' + id); }
            Array.prototype.forEach.call(nav.children, function (b) {
                var on = b.dataset.tab === id;
                b.classList.toggle('gcb-tab-on', on);
                b.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            panel.textContent = '';
            panel.appendChild(id === 'storage' ? renderStorage() : id === 'restore' ? renderRestore() : id === 'activity' ? renderActivity() : renderJobs());
        }
        defs.forEach(function (d) {
            nav.appendChild(el('button', { type: 'button', class: 'gcb-tab', role: 'tab', 'data-tab': d[0], onclick: function () { show(d[0]); } },
                d[1], d[2] !== null ? el('span', { class: 'gcb-tab-count', text: String(d[2]) }) : null));
        });
        var wrap = el('section', { class: 'gcb-card gcb-tabcard' }, nav, panel);
        show(tab);
        return wrap;
    }

    function panelHead(title, text, action) {
        return el('div', { class: 'gcb-panel-head' }, el('div', {}, el('h3', { text: title }), el('p', { class: 'gcb-muted', text: text })), action);
    }

    function waitText(ahead) {
        return ahead > 0 ? 'Waiting in line \u00b7 ' + ahead + ' ahead' : 'Starting\u2026';
    }

    function cancelQueued(kind, id, label) {
        confirmBox('Cancel this ' + (kind === 'backup' ? 'backup' : 'restore') + '?', label + ' has not started yet. ' + (kind === 'backup' ? 'It will run again at its next scheduled time.' : 'Nothing will be changed.'), 'Yes, cancel it', 'danger', function () {
            return api('queue_cancel', { kind: kind, id: id }).then(function (r) { toast(r.message); load(); });
        });
    }

    function renderJobs() {
        var add = btn('New backup job', 'primary', function () { jobForm(null); });
        add.insertBefore(icon('plus'), add.firstChild);
        if (!S.destinations.length) { add.disabled = true; add.title = 'Connect a storage first'; }
        if (S.jobs.length >= S.limits.max_jobs) { add.disabled = true; add.title = 'You have reached the limit of ' + S.limits.max_jobs + ' jobs'; }
        var frag = el('div', {}, panelHead('Backup jobs', 'What to back up, where to send it and when.', add));
        if (!S.jobs.length) {
            frag.appendChild(el('div', { class: 'gcb-empty' },
                el('strong', { text: 'No backup jobs yet' }),
                el('p', { text: S.destinations.length ? 'Create a job to start automatic backups.' : 'Connect a storage first, then create a job.' }),
                S.destinations.length ? btn('Create your first backup job', 'primary', function () { jobForm(null); })
                    : btn('Connect a storage', 'primary', chooseType)));
            return frag;
        }
        frag.appendChild(el('div', { class: 'gcb-list' }, S.jobs.map(function (j) {
            var d = destById(j.destination_id);
            var state = j.state === 'running' ? statusPill('running', 'Running now') : j.state === 'queued' ? statusPill('queued', waitText(j.ahead)) :
                j.last_status ? statusPill(j.last_status, j.last_status === 'success' ? 'Last run OK' : j.last_status === 'warning' ? 'Warning' : 'Last run failed') : statusPill('idle', 'Not run yet');
            return el('div', { class: 'gcb-row' },
                el('span', { class: 'gcb-icobox gcb-icobox-sm' }, icon(d ? kindOf(d) : 'logo')),
                el('div', { class: 'gcb-row-main' },
                    el('div', { class: 'gcb-row-title' }, el('strong', { text: j.label }), state, j.enabled ? null : statusPill('idle', 'Paused')),
                    el('div', { class: 'gcb-row-meta', text: j.backup_type_text + (j.incremental ? ', incremental (full every ' + j.full_every + ' days)' : '') + ' \u2192 ' + j.destination_label + ' \u00b7 ' + j.schedule_text + ' \u00b7 keeps ' + j.retention }),
                    el('div', { class: 'gcb-row-meta' },
                        j.last_run_text ? 'Last run: ' + j.last_run_text : '',
                        j.next_run_text ? (j.last_run_text ? ' \u00b7 ' : '') + 'Next run: ' + j.next_run_text : ''),
                    j.last_message && j.last_status !== 'success' ? el('div', { class: 'gcb-row-msg', text: j.last_message }) : null),
                el('div', { class: 'gcb-row-actions' },
                    j.state === 'queued' ? btn('Cancel', '', function () { cancelQueued('backup', j.id, '"' + j.label + '"'); })
                        : iconBtn('Run now', 'play', 'primary', function () { runJob(j); }, { disabled: !!j.state }),
                    iconOnly('edit', 'Edit job', '', function () { jobForm(j); }),
                    iconOnly('trash', 'Delete job', 'danger', function () { deleteJob(j); }, { disabled: j.state === 'running' })));
        })));
        frag.appendChild(exclusionsCard());
        return frag;
    }

    function exclusionsCard() {
        var x = S.exclusions;
        if (!x) { return null; }
        var bits = ['caches, logs, Softaculous and WordPress plugin backups'];
        if (x.archive_limit_text) { bits.push('archive files over ' + x.archive_limit_text); }
        if (x.mine.length) { bits.push(x.mine.length + ' item' + (x.mine.length === 1 ? '' : 's') + ' of your own'); }
        return el('div', { class: 'gcb-excl' },
            el('div', { class: 'gcb-excl-main' },
                el('strong', { text: 'Left out of file backups' }),
                el('span', { class: 'gcb-muted', text: bits.join(', ') + '.' }),
                x.mail_limit_text ? el('span', { class: x.mail_over ? 'gcb-excl-warn' : 'gcb-muted',
                    text: x.mail_over ? 'Your mailboxes use ' + x.mail_usage_text + ' (checked ' + x.mail_checked_text + '), more than the ' + x.mail_limit_text + ' allowed for backups, so e-mail messages are not backed up. E-mail accounts, folders and filters still are.'
                        : 'E-mail is backed up while your mailboxes stay under ' + x.mail_limit_text + (x.mail_usage_text ? ' (now ' + x.mail_usage_text + ')' : '') + '.' }) : null),
            iconBtn('Manage exclusions', 'filter', '', exclusionsForm));
    }

    function exclusionsForm() {
        var x = S.exclusions;
        var b = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary', text: 'Save' });
        var ta = el('textarea', { name: 'patterns', class: 'gcb-input gcb-textarea', rows: 6, spellcheck: 'false', placeholder: '/public_html/videos\n*.mp4\n/old-site' });
        ta.value = x.mine.join('\n');
        var form = el('form', { class: 'gcb-form', novalidate: true },
            el('p', { class: 'gcb-muted', text: 'Files left out of full and home-folder backups. Databases are always backed up.' }),
            el('details', { class: 'gcb-more' }, el('summary', { text: 'Always left out (' + x.admin.length + ' rules set by your host)' }),
                el('ul', { class: 'gcb-excl-list' }, x.admin.map(function (p) { return el('li', { class: 'gcb-mono', text: p }); })),
                x.archive_limit_text ? el('p', { class: 'gcb-muted', text: 'Also: archive files (.zip, .rar, .tar.gz, .sql and similar) larger than ' + x.archive_limit_text + '.' }) : null),
            field('Your own exclusions (one per line, up to ' + x.max + ')', ta,
                'Start with / for a path from your home folder (/public_html/videos). Without / it matches anywhere (*.mp4, node_modules). * and ? are wildcards.'),
            el('div', { class: 'gcb-form-actions' }, btn('Cancel', '', function () { dlg.close(); }), b));
        var dlg = modal('Exclusions', form);
        submitForm(form, b, 'Saving\u2026', function (v) {
            return api('excludes_save', { patterns: v.patterns || '' }).then(function (r) { dlg.close(); toast(r.message); load(); });
        });
    }

    function destDetails(d) {
        var s = d.settings || {};
        if (d.type === 's3') { return (s.endpoint || 'Amazon S3 (' + s.region + ')') + ' \u00b7 bucket ' + s.bucket + (s.prefix ? '/' + s.prefix : '') + ' \u00b7 key ' + (d.access_key_hint || ''); }
        if (d.type === 'bunny') { return 'zone ' + s.zone + ' \u00b7 ' + (d.region_text || s.host) + (s.folder ? ' \u00b7 folder ' + s.folder : ''); }
        if (d.type === 'ftp') { return (PROTO_NAMES[s.protocol] || s.protocol).split(' (')[0] + ' \u00b7 ' + s.username + '@' + s.host + ':' + s.port + (s.dir ? (s.dir.charAt(0) === '/' ? '' : '/~/') + s.dir : ''); }
        return (d.account ? d.account + ' \u00b7 ' : '') + 'folder "' + (s.folder || '') + '"';
    }

    function renderStorage() {
        var full = S.destinations.length >= S.limits.max_destinations;
        var add = btn('Add storage', 'primary', chooseType, { disabled: full, title: full ? 'You have reached the limit of ' + S.limits.max_destinations + ' storages' : null });
        add.insertBefore(icon('plus'), add.firstChild);
        var grid = el('div', { class: 'gcb-dests' }, S.destinations.map(function (d) {
            var pill = d.status === 'reconnect' ? statusPill('reconnect', 'Needs reconnect') : d.status === 'error' ? statusPill('error', 'Problem') : statusPill('ok', 'Connected');
            var oauth = d.type === 'gdrive' || d.type === 'onedrive';
            var kind = kindOf(d);
            return el('div', { class: 'gcb-dest' },
                el('div', { class: 'gcb-dest-top' },
                    el('span', { class: 'gcb-icobox' }, icon(kind)),
                    el('div', { class: 'gcb-dest-name' }, el('strong', { text: d.label }), el('span', { text: KIND_NAMES[kind] })),
                    pill),
                el('div', { class: 'gcb-dest-meta', text: destDetails(d) }),
                d.fingerprints && d.fingerprints.length ? el('div', { class: 'gcb-dest-meta gcb-mono', text: 'Server key: ' + d.fingerprints[0] }) : null,
                el('div', { class: 'gcb-dest-actions' },
                    iconBtn('Test', 'plug', '', function (e) { testDest(d, e.currentTarget); }),
                    oauth ? iconBtn('Reconnect', 'refresh', '', function () { oauthForm(d.type, d); })
                        : iconBtn('Edit', 'edit', '', function () { (d.type === 's3' ? s3Form(d) : d.type === 'bunny' ? bunnyForm(d) : ftpForm(d)); }),
                    el('span', { class: 'gcb-grow' }),
                    iconOnly('trash', 'Delete storage', 'danger', function () { deleteDest(d); })));
        }));
        if (!full) {
            grid.appendChild(el('button', { type: 'button', class: 'gcb-dest gcb-dest-add', onclick: chooseType },
                el('span', { class: 'gcb-dest-add-ico' }, icon('plus')), el('strong', { text: 'Add another storage' }),
                el('span', { text: 'Google Drive, OneDrive, Amazon S3, Bunny, FTP or SFTP' })));
        }
        return el('div', {}, panelHead('Storage', 'Where your backups are sent. Logins are stored encrypted.', add), grid);
    }

    function renderActivity() {
        var head = panelHead('Activity', 'The last ' + S.history.length + ' backups.', null);
        if (!S.history.length) {
            return el('div', {}, head, el('div', { class: 'gcb-empty' }, el('strong', { text: 'Nothing has run yet' }), el('p', { text: 'Backups appear here after they run.' })));
        }
        return el('div', {}, head, el('div', { class: 'gcb-table-wrap' }, el('table', { class: 'gcb-table' },
            el('thead', {}, el('tr', {}, el('th', { text: 'Started' }), el('th', { text: 'Job' }), el('th', { text: 'Result' }), el('th', { text: 'Size' }), el('th', { text: 'Details' }))),
            el('tbody', {}, S.history.map(function (h) {
                return el('tr', {},
                    el('td', { class: 'gcb-nowrap', text: h.started_text + (h.manual ? ' (manual)' : '') }),
                    el('td', { text: h.label }),
                    el('td', {}, statusPill(h.status, h.status === 'success' ? 'OK' : h.status === 'warning' ? 'Warning' : 'Failed')),
                    el('td', { class: 'gcb-nowrap', text: h.size_text || '\u2013' }),
                    el('td', { class: 'gcb-small', text: h.message }));
            })))));
    }

    // ------------------------------------------------------------ restore

    function iconBtn(text, ic, cls, onclick, attrs) {
        var b = btn(text, cls, onclick, attrs);
        b.insertBefore(icon(ic), b.firstChild);
        return b;
    }

    function restoreBanner() {
        var r = S.restore;
        if (!r) { return null; }
        var what = (r.mode === 'download' ? 'Copying ' : 'Restoring ') + r.name;
        if (r.state) {
            var queued = r.state === 'queued';
            return el('div', { class: 'gcb-banner gcb-banner-run' }, el('span', { class: 'gcb-spin' }),
                el('div', { class: 'gcb-banner-main' }, el('strong', { text: what + (queued ? ' (' + waitText(r.ahead).toLowerCase() + ')' : '\u2026') }),
                    el('span', { text: 'From ' + r.dest_label + '. ' + (queued && r.ahead > 0 ? 'The server runs ' + S.limits.max_parallel + ' backups and restores at a time so every website stays fast; yours starts by itself. ' : '') + 'You can leave this page; we will e-mail you when it is done.' })),
                queued ? btn('Cancel', '', function () { cancelQueued('restore', r.id, r.name); }) : null);
        }
        if (!r.status) { return null; }
        if (r.status === 'cancelled') {
            return el('div', { class: 'gcb-banner gcb-banner-idle' }, el('div', {}, el('strong', { text: 'Last restore cancelled' + (r.finished_text ? ' \u00b7 ' + r.finished_text : '') }), el('span', { text: r.message })));
        }
        var kind = r.status === 'success' ? 'ok' : r.status === 'warning' ? 'warn' : 'bad';
        return el('div', { class: 'gcb-banner gcb-banner-' + kind },
            el('div', {}, el('strong', { text: (r.status === 'success' ? 'Last restore finished' : r.status === 'warning' ? 'Last restore finished with problems' : 'Last restore failed') + (r.finished_text ? ' \u00b7 ' + r.finished_text : '') }),
                el('span', { text: r.message })));
    }

    function renderRestore() {
        var wrap = el('div', {});
        if (!S.destinations.length) {
            wrap.appendChild(panelHead('Restore', 'Restore files and databases from your backups.', null));
            wrap.appendChild(el('div', { class: 'gcb-empty' }, el('strong', { text: 'No storage connected' }),
                el('p', { text: 'Connect the storage that holds your backups. Backups already in it are found automatically.' }),
                btn('Connect a storage', 'primary', chooseType)));
            return wrap;
        }
        if (!restoreDest || !destById(restoreDest)) { restoreDest = S.destinations[0].id; }
        var d = destById(restoreDest);
        var body = el('div', {});
        var refresh = iconBtn('Refresh', 'refresh', '', function () { loadList(true); });
        wrap.appendChild(panelHead('Restore', 'Backups found in your storage right now. A backup deleted in the storage disappears from this list.', refresh));
        var banner = restoreBanner();
        if (banner) { wrap.appendChild(banner); }
        if (S.destinations.length > 1) {
            wrap.appendChild(el('div', { class: 'gcb-seg', role: 'group', 'aria-label': 'Storage' }, S.destinations.map(function (x) {
                return el('button', { type: 'button', class: 'gcb-seg-btn' + (x.id === restoreDest ? ' gcb-seg-on' : ''), 'aria-pressed': x.id === restoreDest ? 'true' : 'false',
                    onclick: function () { restoreDest = x.id; render(); } },
                    el('span', { class: 'gcb-seg-ico' }, icon(kindOf(x))), x.label);
            })));
        }
        wrap.appendChild(body);
        var busyRestore = !!(S.restore && S.restore.state);

        function draw(data, loading) {
            body.textContent = '';
            if (loading && !data) {
                body.appendChild(el('div', { class: 'gcb-empty' }, el('span', { class: 'gcb-spin' }), el('p', { text: 'Reading the backups in ' + d.label + '\u2026' })));
                return;
            }
            if (data.error) { body.appendChild(el('div', { class: 'gcb-alert gcb-alert-error', text: 'Could not read this storage: ' + data.error })); }
            if (!data.files.length) {
                body.appendChild(el('div', { class: 'gcb-empty' }, el('strong', { text: 'No backups of this account in ' + d.label }),
                    el('p', { text: 'Backups appear here after a backup job has run, or when this storage already holds backups of this account.' })));
            } else {
                body.appendChild(el('div', { class: 'gcb-table-wrap' }, el('table', { class: 'gcb-table gcb-restore-table' },
                    el('thead', {}, el('tr', {}, el('th', { text: 'Backup' }), el('th', { text: 'Date' }), el('th', { text: 'Size' }), el('th', { class: 'gcb-right', text: 'Actions' }))),
                    el('tbody', {}, data.files.map(function (f) {
                        return el('tr', { class: f.locked ? 'gcb-locked' : null },
                            el('td', {},
                                el('div', { class: 'gcb-row-title' }, el('strong', { text: f.type_text }),
                                    f.locked ? el('span', { class: 'gcb-pill gcb-pill-lock', title: 'Kept when old backups are cleaned up' }, icon('lock'), 'Locked') : null),
                                el('span', { class: 'gcb-mono gcb-muted gcb-block', text: f.name }),
                                f.note ? el('span', { class: 'gcb-file-note' }, icon('note'), el('span', { text: f.note })) : null),
                            el('td', { class: 'gcb-nowrap', text: f.time_text }),
                            el('td', { class: 'gcb-nowrap', text: f.size_text || '\u2013' }),
                            el('td', { class: 'gcb-right' }, el('div', { class: 'gcb-row-actions' },
                                iconBtn('Restore', 'restore', 'primary', function () { restoreForm(d, f); }, { disabled: busyRestore, title: busyRestore ? 'A restore is running' : null }),
                                iconOnly('download', 'Copy to home folder', '', function () { copyToHome(d, f); }, { disabled: busyRestore }),
                                iconOnly(f.locked ? 'unlock' : 'lock', f.locked ? 'Unlock backup' : 'Lock backup', f.locked ? 'on' : '', function (e) { toggleLock(d, f, e.currentTarget, data); },
                                    { title: f.locked ? 'Unlock: allow this backup to be removed when old backups are cleaned up' : 'Lock: keep this backup, it is never removed when old backups are cleaned up' }),
                                iconOnly('note', f.note ? 'Edit note' : 'Add note', '', function () { noteForm(d, f, data); }))));
                    })))));
            }
            body.appendChild(el('p', { class: 'gcb-foot', text: (loading ? 'Checking the storage\u2026 ' : '') + (data.scanned_text ? 'Last checked: ' + data.scanned_text + '.' : '') }));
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
            el('p', { class: 'gcb-muted', text: 'Choose where to send your backups.' }),
            tiles(function (p) { dlg.close(); p.open(); })));
    }

    function afterConnect(r) {
        toast(r.message || 'Connected.');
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
                                if (existing) { toast(p.message || (name + ' reconnected.')); load(); }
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
        confirmBox('Delete "' + d.label + '"?', 'Its saved login will be erased from this server. Backups already uploaded stay in your storage.', 'Delete', 'danger', function () {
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
        confirmBox('Run "' + j.label + '" now?', 'You can start up to ' + S.limits.manual_runs_per_day + ' backups by hand per day.', 'Run now', 'primary', function () {
            return api('job_run', { id: j.id }).then(function (r) { toast(r.message); load(); });
        });
    }

    function deleteJob(j) {
        confirmBox('Delete the job "' + j.label + '"?', 'Backups already uploaded stay in your storage.', 'Delete', 'danger', function () {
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

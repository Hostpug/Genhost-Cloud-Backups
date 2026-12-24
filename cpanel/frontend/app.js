/* GenHost Cloud Backups: cPanel page script.
 * Security notes:
 *  - All text from the server is inserted with textContent (never innerHTML): no XSS.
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

    var TYPE_NAMES = { gdrive: 'Google Drive', onedrive: 'OneDrive', s3: 'Amazon S3 / S3-compatible', ftp: 'FTP / SFTP' };
    var PROTO_NAMES = { ftps: 'FTPS (explicit TLS, port 21)', ftps_implicit: 'FTPS (implicit TLS, port 990)', sftp: 'SFTP (SSH, port 22)', ftp: 'FTP (not encrypted)' };
    var PROTO_PORTS = { ftps: 21, ftps_implicit: 990, sftp: 22, ftp: 21 };
    var DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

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

    function api(action, payload) {
        var body = new URLSearchParams();
        body.set('action', action);
        body.set('payload', JSON.stringify(payload || {}));
        return fetch(BASE + '/execute/GenHostCloudBackup/request', {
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
        var first = box.querySelector('input,select,button.gcb-btn');
        if (first) { first.focus(); }
        return { close: close, box: box };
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

    function formValues(form) {
        var out = {};
        Array.prototype.forEach.call(form.elements, function (e) {
            if (!e.name) { return; }
            out[e.name] = e.type === 'checkbox' ? e.checked : e.value;
        });
        return out;
    }

    function busy(btn, on, text) {
        if (on) { btn.dataset.text = btn.textContent; btn.textContent = text || 'Please wait\u2026'; btn.disabled = true; }
        else { btn.textContent = btn.dataset.text || btn.textContent; btn.disabled = false; }
    }

    function errorBox(form) {
        var b = form.querySelector('.gcb-form-error');
        if (!b) { b = el('div', { class: 'gcb-form-error', role: 'alert' }); form.insertBefore(b, form.firstChild); }
        return b;
    }

    function submitForm(form, btn, waitText, fn) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var eb = errorBox(form);
            eb.textContent = '';
            eb.style.display = 'none';
            busy(btn, true, waitText);
            fn(formValues(form)).catch(function (err) {
                eb.textContent = err.message;
                eb.style.display = 'block';
            }).then(function () { busy(btn, false); });
        });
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
        var active = S && S.jobs.some(function (j) { return j.state === 'running' || j.state === 'queued'; });
        if (active) { refreshTimer = setTimeout(load, 15000); }
    }

    function statusPill(status, text) {
        var map = { success: 'ok', ok: 'ok', warning: 'warn', failed: 'bad', error: 'bad', reconnect: 'bad', running: 'run', queued: 'run' };
        return el('span', { class: 'gcb-pill gcb-pill-' + (map[status] || 'idle'), text: text });
    }

    function render() {
        root.textContent = '';
        root.appendChild(el('div', { class: 'gcb-intro' },
            el('p', { text: 'Send automatic backups of your hosting account to your own Google Drive, OneDrive, Amazon S3 or FTP/SFTP server. Your logins are stored encrypted and are never shown again after you save them.' }),
            el('p', { class: 'gcb-muted', text: 'Times are server time (' + S.timezone + '). Server time now: ' + S.server_time + '.' })));
        root.appendChild(renderJobs());
        root.appendChild(renderDestinations());
        root.appendChild(renderHistory());
        scheduleRefresh();
    }

    function card(title, action, body) {
        return el('section', { class: 'gcb-card' }, el('div', { class: 'gcb-card-head' }, el('h2', { text: title }), action), body);
    }

    function renderJobs() {
        var add = el('button', { type: 'button', class: 'gcb-btn gcb-btn-primary', text: '+ New backup job', onclick: function () { jobForm(null); } });
        if (!S.destinations.length) { add.disabled = true; add.title = 'Add a storage destination first'; }
        if (S.jobs.length >= S.limits.max_jobs) { add.disabled = true; add.title = 'You have reached the limit of ' + S.limits.max_jobs + ' jobs'; }
        var body;
        if (!S.jobs.length) {
            body = el('p', { class: 'gcb-empty', text: S.destinations.length ? 'No backup jobs yet. Create one to start automatic backups.' : 'Start by adding a storage destination below, then create a backup job.' });
        } else {
            body = el('div', { class: 'gcb-list' }, S.jobs.map(function (j) {
                var state = j.state === 'running' ? statusPill('running', 'Running now') : j.state === 'queued' ? statusPill('queued', 'Starting\u2026') :
                    j.last_status ? statusPill(j.last_status, j.last_status === 'success' ? 'Last run OK' : j.last_status === 'warning' ? 'Warning' : 'Last run failed') : statusPill('idle', 'Not run yet');
                return el('div', { class: 'gcb-row' },
                    el('div', { class: 'gcb-row-main' },
                        el('div', { class: 'gcb-row-title' }, el('strong', { text: j.label }), ' ', state, j.enabled ? null : statusPill('idle', 'Paused')),
                        el('div', { class: 'gcb-row-meta', text: j.backup_type_text + ' \u2192 ' + j.destination_label + ' \u00b7 ' + j.schedule_text + ' \u00b7 keeps ' + j.retention }),
                        el('div', { class: 'gcb-row-meta' },
                            j.last_run_text ? 'Last run: ' + j.last_run_text : '',
                            j.next_run_text ? (j.last_run_text ? ' \u00b7 ' : '') + 'Next run: ' + j.next_run_text : ''),
                        j.last_message && j.last_status !== 'success' ? el('div', { class: 'gcb-row-msg', text: j.last_message }) : null),
                    el('div', { class: 'gcb-row-actions' },
                        el('button', { type: 'button', class: 'gcb-btn', text: 'Run now', disabled: !!j.state, onclick: function (e) { runJob(j, e.target); } }),
                        el('button', { type: 'button', class: 'gcb-btn', text: 'Edit', onclick: function () { jobForm(j); } }),
                        el('button', { type: 'button', class: 'gcb-btn gcb-btn-danger', text: 'Delete', disabled: j.state === 'running', onclick: function () { deleteJob(j); } })));
            }));
        }
        return card('Backup jobs', add, body);
    }

    function destDetails(d) {
        var s = d.settings || {};
        if (d.type === 's3') { return (s.endpoint || 'Amazon S3 (' + s.region + ')') + ' \u00b7 bucket ' + s.bucket + (s.prefix ? '/' + s.prefix : '') + ' \u00b7 key ' + (d.access_key_hint || ''); }
        if (d.type === 'ftp') { return (PROTO_NAMES[s.protocol] || s.protocol).split(' (')[0] + ' \u00b7 ' + s.username + '@' + s.host + ':' + s.port + (s.dir ? (s.dir.charAt(0) === '/' ? '' : '/~/') + s.dir : ''); }
        return (d.account ? d.account + ' \u00b7 ' : '') + 'folder "' + (s.folder || '') + '"';
    }

    function renderDestinations() {
        var add = el('button', { type: 'button', class: 'gcb-btn gcb-btn-primary', text: '+ Add destination', onclick: chooseType });
        if (S.destinations.length >= S.limits.max_destinations) { add.disabled = true; add.title = 'You have reached the limit of ' + S.limits.max_destinations + ' destinations'; }
        var body = !S.destinations.length ? el('p', { class: 'gcb-empty', text: 'No storage destinations yet.' }) :
            el('div', { class: 'gcb-list' }, S.destinations.map(function (d) {
                var pill = d.status === 'reconnect' ? statusPill('reconnect', 'Needs reconnect') : d.status === 'error' ? statusPill('error', 'Problem') : statusPill('ok', 'Connected');
                var oauth = d.type === 'gdrive' || d.type === 'onedrive';
                return el('div', { class: 'gcb-row' },
                    el('div', { class: 'gcb-row-main' },
                        el('div', { class: 'gcb-row-title' }, el('span', { class: 'gcb-type gcb-type-' + d.type, text: TYPE_NAMES[d.type] }), ' ', el('strong', { text: d.label }), ' ', pill),
                        el('div', { class: 'gcb-row-meta', text: destDetails(d) }),
                        d.fingerprints && d.fingerprints.length ? el('div', { class: 'gcb-row-meta gcb-mono', text: 'Server key: ' + d.fingerprints[0] }) : null),
                    el('div', { class: 'gcb-row-actions' },
                        el('button', { type: 'button', class: 'gcb-btn', text: 'Test', onclick: function (e) { testDest(d, e.target); } }),
                        oauth ? el('button', { type: 'button', class: 'gcb-btn', text: 'Reconnect', onclick: function () { oauthForm(d.type, d); } })
                            : el('button', { type: 'button', class: 'gcb-btn', text: 'Edit', onclick: function () { (d.type === 's3' ? s3Form : ftpForm)(d); } }),
                        el('button', { type: 'button', class: 'gcb-btn gcb-btn-danger', text: 'Delete', onclick: function () { deleteDest(d); } })));
            }));
        return card('Storage destinations', add, body);
    }

    function renderHistory() {
        var body = !S.history.length ? el('p', { class: 'gcb-empty', text: 'Nothing has run yet.' }) :
            el('table', { class: 'gcb-table' },
                el('thead', {}, el('tr', {}, el('th', { text: 'Started' }), el('th', { text: 'Job' }), el('th', { text: 'Result' }), el('th', { text: 'Details' }))),
                el('tbody', {}, S.history.map(function (h) {
                    return el('tr', {},
                        el('td', { text: h.started_text + (h.manual ? ' (manual)' : '') }),
                        el('td', { text: h.label }),
                        el('td', {}, statusPill(h.status, h.status === 'success' ? 'OK' : h.status === 'warning' ? 'Warning' : 'Failed')),
                        el('td', { class: 'gcb-small', text: h.message }));
                })));
        return card('Recent activity', null, body);
    }

    // ------------------------------------------------------------ destinations

    function chooseType() {
        var c = S.capabilities;
        function opt(type, desc, enabled, onPick) {
            return el('button', { type: 'button', class: 'gcb-choice', disabled: !enabled, onclick: function () { dlg.close(); onPick(); } },
                el('strong', { text: TYPE_NAMES[type] }),
                el('span', { text: enabled ? desc : 'Not available on this server yet.' }));
        }
        var dlg = modal('Add a storage destination', el('div', { class: 'gcb-choices' },
            opt('gdrive', 'Sign in with your Google account. No setup needed.', c.gdrive, function () { oauthForm('gdrive', null); }),
            opt('onedrive', 'Sign in with your Microsoft account. No setup needed.', c.onedrive, function () { oauthForm('onedrive', null); }),
            opt('s3', 'Amazon S3, Wasabi, Backblaze B2, Cloudflare R2 or any S3-compatible storage.', true, function () { s3Form(null); }),
            opt('ftp', 'Your own server over FTPS or SFTP.', c.ftp_protocols.length > 0, function () { ftpForm(null); })));
    }

    function oauthForm(type, existing) {
        var name = TYPE_NAMES[type];
        var btn = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary', text: existing ? 'Reconnect ' + name : 'Connect ' + name });
        var form = el('form', { class: 'gcb-form', novalidate: true },
            existing ? el('p', { text: 'Sign in again to renew access for "' + existing.label + '".' }) : [
                field('Name', input('label', name, { maxlength: 60, required: true }), 'Shown in your list of destinations.'),
                field('Folder name', input('folder', 'GenHost Backups', { maxlength: 80 }), type === 'gdrive' ? 'Created in your Google Drive.' : 'Created in OneDrive under Apps.')
            ],
            el('p', { class: 'gcb-muted', text: 'A new tab will open on ' + (type === 'gdrive' ? 'Google' : 'Microsoft') + '\u2019s own sign-in page. We never see your password. ' + (type === 'gdrive' ? 'This app can only see the backup files it creates, not the rest of your Drive.' : 'This app can only see its own folder, not the rest of your OneDrive.') }),
            el('div', { class: 'gcb-form-actions' }, btn));
        var stop = false;
        var dlg = modal(existing ? 'Reconnect ' + name : 'Connect ' + name, form, function () { stop = true; });
        submitForm(form, btn, 'Waiting for sign-in\u2026', function (v) {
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
                                dlg.close();
                                toast(p.message || (name + ' connected.'));
                                load();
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
        var btn = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary', text: d ? 'Test and save' : 'Test and add' });
        var classes = S.capabilities.storage_classes.map(function (c) { return [c, c === '' ? 'Default (Standard)' : c]; });
        var form = el('form', { class: 'gcb-form', novalidate: true },
            field('Name', input('label', d ? d.label : 'Amazon S3', { maxlength: 60 })),
            el('div', { class: 'gcb-grid' },
                field('Bucket', input('bucket', s.bucket, { maxlength: 63 })),
                field('Region', input('region', s.region || 'us-east-1', { maxlength: 40 }), 'e.g. us-east-1, ap-south-1. Cloudflare R2: auto')),
            field('Endpoint (leave empty for Amazon S3)', input('endpoint', s.endpoint, { maxlength: 255, placeholder: 's3.wasabisys.com' }),
                'Wasabi: s3.<region>.wasabisys.com \u00b7 Backblaze B2: s3.<region>.backblazeb2.com \u00b7 R2: <account-id>.r2.cloudflarestorage.com'),
            field('Folder inside the bucket (optional)', input('prefix', s.prefix, { maxlength: 255, placeholder: 'backups/mysite' })),
            el('div', { class: 'gcb-grid' },
                field('Access Key ID', input('access_key', '', { maxlength: 128, placeholder: d ? 'Saved (' + (d.access_key_hint || '') + '); leave empty to keep' : '' })),
                field('Secret Access Key', input('secret_key', '', { type: 'password', maxlength: 256, autocomplete: 'new-password', placeholder: d ? 'Saved; leave empty to keep' : '' }))),
            el('div', { class: 'gcb-grid' },
                field('Storage class', select('storage_class', classes, s.storage_class || '')),
                el('div', { class: 'gcb-field' }, checkbox('path_style', 'Use path-style addressing (some S3-compatible services need this)', !!s.path_style))),
            el('p', { class: 'gcb-muted', text: 'Tip: create a key that can only access this one bucket (it needs to upload, list and delete files).' }),
            el('div', { class: 'gcb-form-actions' }, btn));
        var dlg = modal(d ? 'Edit S3 destination' : 'Add Amazon S3 / S3-compatible storage', form);
        submitForm(form, btn, 'Testing the connection\u2026', function (v) {
            return api('dest_save', {
                id: d ? d.id : '', type: 's3', label: v.label,
                settings: { bucket: v.bucket, region: v.region, endpoint: v.endpoint, prefix: v.prefix, storage_class: v.storage_class, path_style: v.path_style },
                secrets: { access_key: v.access_key, secret_key: v.secret_key }
            }).then(function (r) { dlg.close(); toast(r.message); load(); });
        });
    }

    function ftpForm(d) {
        var s = d ? d.settings : {};
        var protos = S.capabilities.ftp_protocols;
        var proto = s.protocol && protos.indexOf(s.protocol) >= 0 ? s.protocol : protos[0];
        var btn = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary', text: d ? 'Test and save' : 'Test and add' });
        var portInput = input('port', s.port || PROTO_PORTS[proto], { type: 'number', min: 1, max: 65535 });
        var protoSel = select('protocol', protos.map(function (p) { return [p, PROTO_NAMES[p] || p]; }), proto);
        var plainWarn = el('div', { class: 'gcb-alert gcb-alert-warn', text: 'Plain FTP sends your password and files unencrypted. Use FTPS or SFTP if your server supports it.' });
        var tlsRow = el('div', { class: 'gcb-field' }, checkbox('verify_tls', 'Verify the server\u2019s TLS certificate (recommended)', d ? !!s.verify_tls : true));
        var rescan = d && s.protocol === 'sftp' ? el('div', { class: 'gcb-field' }, checkbox('rescan_key', 'The server key has changed: read it again', false)) : null;
        function sync() {
            var p = protoSel.value;
            plainWarn.style.display = p === 'ftp' ? 'block' : 'none';
            tlsRow.style.display = (p === 'ftps' || p === 'ftps_implicit') ? 'block' : 'none';
            if (rescan) { rescan.style.display = p === 'sftp' ? 'block' : 'none'; }
        }
        protoSel.addEventListener('change', function () { portInput.value = PROTO_PORTS[protoSel.value]; sync(); });
        var form = el('form', { class: 'gcb-form', novalidate: true },
            field('Name', input('label', d ? d.label : 'My backup server', { maxlength: 60 })),
            field('Connection type', protoSel),
            plainWarn,
            el('div', { class: 'gcb-grid gcb-grid-hostport' },
                field('Server', input('host', s.host, { maxlength: 253, placeholder: 'backup.example.com' })),
                field('Port', portInput)),
            el('div', { class: 'gcb-grid' },
                field('User name', input('username', s.username, { maxlength: 128 })),
                field('Password', input('password', '', { type: 'password', maxlength: 256, autocomplete: 'new-password', placeholder: d ? 'Saved; leave empty to keep' : '' }))),
            field('Folder (optional)', input('dir', s.dir, { maxlength: 255, placeholder: 'backups' }), 'Start with / for a full path (e.g. /home/backups). Without /, it is inside the folder you land in after logging in. Created if missing.'),
            tlsRow, rescan,
            el('p', { class: 'gcb-muted', text: 'For SFTP, the server\u2019s key is recorded when you save, and later connections must show the same key.' }),
            el('div', { class: 'gcb-form-actions' }, btn));
        sync();
        var dlg = modal(d ? 'Edit FTP / SFTP destination' : 'Add FTP / SFTP server', form);
        submitForm(form, btn, 'Testing the connection\u2026', function (v) {
            return api('dest_save', {
                id: d ? d.id : '', type: 'ftp', label: v.label,
                settings: { protocol: v.protocol, host: v.host, port: v.port, dir: v.dir, verify_tls: v.verify_tls, rescan_key: !!v.rescan_key },
                secrets: { username: v.username, password: v.password }
            }).then(function (r) { dlg.close(); toast(r.message); load(); });
        });
    }

    function testDest(d, btn) {
        busy(btn, true, 'Testing\u2026');
        api('dest_test', { id: d.id }).then(function (r) {
            toast(r.message, r.ok ? 'ok' : 'error');
            load();
        }).catch(function (err) { toast(err.message, 'error'); }).then(function () { busy(btn, false); });
    }

    function deleteDest(d) {
        confirmBox('Delete "' + d.label + '"?', 'Its saved login will be erased from this server. Backups already uploaded stay in your storage.', 'Delete', function () {
            return api('dest_delete', { id: d.id }).then(function (r) { toast(r.message); load(); });
        });
    }

    // ------------------------------------------------------------ jobs

    function jobForm(j) {
        var btn = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary', text: j ? 'Save job' : 'Create job' });
        var types = Object.keys(S.capabilities.backup_types).map(function (k) { return [k, S.capabilities.backup_types[k]]; });
        var hours = []; for (var h = 0; h < 24; h++) { hours.push([h, (h < 10 ? '0' : '') + h + ':00 \u2013 ' + (h < 10 ? '0' : '') + h + ':59']); }
        var mdays = []; for (var md = 1; md <= 28; md++) { mdays.push([md, String(md)]); }
        var freqSel = select('frequency', [['daily', 'Every day'], ['weekly', 'Every week'], ['monthly', 'Every month']], j ? j.frequency : 'daily');
        var wdField = field('Day of the week', select('weekday', DAYS.map(function (n, i) { return [i, n]; }), j ? j.weekday : 0));
        var mdField = field('Day of the month', select('monthday', mdays, j ? j.monthday : 1));
        function sync() { wdField.style.display = freqSel.value === 'weekly' ? '' : 'none'; mdField.style.display = freqSel.value === 'monthly' ? '' : 'none'; }
        freqSel.addEventListener('change', sync);
        var form = el('form', { class: 'gcb-form', novalidate: true },
            field('Job name', input('label', j ? j.label : 'Daily backup', { maxlength: 60 })),
            el('div', { class: 'gcb-grid' },
                field('What to back up', select('backup_type', types, j ? j.backup_type : 'full'),
                    'Full account includes files, databases, e-mail and settings (restored by our support team).'),
                field('Where to send it', select('destination_id', S.destinations.map(function (d) { return [d.id, d.label + ' (' + TYPE_NAMES[d.type] + ')']; }), j ? j.destination_id : ''))),
            el('div', { class: 'gcb-grid' },
                field('How often', freqSel),
                field('Start time (server time)', select('hour', hours, j ? j.hour : 2), 'The exact minute is picked for you to spread the load.')),
            el('div', { class: 'gcb-grid' }, wdField, mdField),
            el('div', { class: 'gcb-grid' },
                field('Backups to keep', input('retention', j ? j.retention : 7, { type: 'number', min: 1, max: S.limits.max_retention }), 'Older backups made by this job are deleted from your storage. Max ' + S.limits.max_retention + '.'),
                field('E-mail me', select('notify', [['failure', 'Only when a backup fails'], ['always', 'After every backup'], ['never', 'Never']], j ? j.notify : 'failure'))),
            el('div', { class: 'gcb-field' }, checkbox('enabled', 'Job is active (runs on schedule)', j ? j.enabled : true)),
            el('div', { class: 'gcb-form-actions' }, btn));
        sync();
        var dlg = modal(j ? 'Edit backup job' : 'New backup job', form);
        submitForm(form, btn, 'Saving\u2026', function (v) {
            v.id = j ? j.id : '';
            return api('job_save', v).then(function (r) { dlg.close(); toast(r.message); load(); });
        });
    }

    function runJob(j, btn) {
        confirmBox('Run "' + j.label + '" now?', 'You can start up to ' + S.limits.manual_runs_per_day + ' backups by hand per day.', 'Run now', function () {
            return api('job_run', { id: j.id }).then(function (r) { toast(r.message); load(); });
        });
    }

    function deleteJob(j) {
        confirmBox('Delete the job "' + j.label + '"?', 'Backups already uploaded stay in your storage.', 'Delete', function () {
            return api('job_delete', { id: j.id }).then(function (r) { toast(r.message); load(); });
        });
    }

    function confirmBox(title, text, okText, action) {
        var ok = el('button', { type: 'submit', class: 'gcb-btn gcb-btn-primary', text: okText });
        var form = el('form', { class: 'gcb-form' }, el('p', { text: text }),
            el('div', { class: 'gcb-form-actions' }, el('button', { type: 'button', class: 'gcb-btn', text: 'Cancel', onclick: function () { dlg.close(); } }), ok));
        var dlg = modal(title, form);
        submitForm(form, ok, 'Please wait\u2026', function () { return action().then(function () { dlg.close(); }); });
    }

    load();
})();

# GenHost Cloud Backups (cPanel plugin)

Lets each cPanel user send automatic, scheduled backups of their account to **their own**
Google Drive, OneDrive, Amazon S3 (or any S3-compatible storage) or FTPS/SFTP server, from
cPanel, without root access and without any developer setup on their side.

- Backup types: **Full account** (cPanel `pkgacct`, restorable in WHM), **Home folder**, **MySQL databases**.
- Schedules: daily, weekly or monthly at a chosen hour (a random minute per job spreads the load), plus "Run now" (limited per day).
- Retention: keep the last N backups per job; only files created by that job are ever deleted.
- History, status, and e-mail notices (on failure / always / never) to the account's contact address.

## How it fits together

```
cPanel page (index.live.php + app.js, runs as the user)
   │  UAPI  execute/GenHostCloudBackup/request        (cPanel session + cpsess token)
   ▼
Cpanel::API::GenHostCloudBackup  (Perl, user)  ── needs_feature genhost_cloudbackup
   │  Cpanel::AdminBin::Call  (cPanel tells root WHO is calling)
   ▼
bin/admin/GenHost/CloudBackup    (Perl, root)  ── clean env, JSON on stdin
   ▼
/usr/local/genhost-cloudbackup/bin/engine.php  (PHP, root)
   ├─ settings  /var/cpanel/genhost-cloudbackup/users/<user>.json   (0600, secrets encrypted)
   ├─ key       /etc/genhost-cloudbackup/master.key                  (0600, kept apart)
   └─ cron      /etc/cron.d/genhost-cloudbackup  → up to max_parallel workers
```

Google/Microsoft sign-in goes through a tiny **relay** (two PHP files on one https site, e.g.
`https://genhost.in/cloudbackup-oauth/`), because the providers need one fixed return address
while every cPanel server has its own hostname.

## Security model

| Concern | What the code does |
|---|---|
| Saved passwords, keys, tokens | AES-256-GCM, random nonce per value, key derived (HKDF) from a root-only master key stored in `/etc`, apart from the data. Each value is bound to account + destination + field, so a copied ciphertext does not decrypt anywhere else. |
| Customers reading secrets | Settings live in a root-only folder, not the home directory. A hacked website running as the user cannot read them. The API never returns a secret (write-only fields; S3 shows `****ABCD`). |
| One customer reaching another's data | The account name comes from cPanel's AdminBin layer (`get_caller_username`), never from the request. |
| Google/Microsoft passwords | Never seen. OAuth 2.0 code flow with **PKCE** on the provider's own page. The relay only holds the one-time code (15 min max, single use, HMAC-checked state); the code is useless without the verifier and client secret, which stay on the server. |
| Google Drive access | `drive.file` scope: the app sees only the files and folder it created. OneDrive: `Files.ReadWrite.AppFolder` (its own app folder only). |
| SSRF via customer-typed hosts | S3 endpoints and FTP hosts are resolved and refused if any address is private, loopback, link-local, reserved, CGNAT, IPv4-mapped/NAT64 to those, or one of this server's own IPs. The checked IP is pinned (`CURLOPT_RESOLVE`), so DNS rebinding cannot switch it. FTP PASV addresses are ignored. HTTPS only; redirects never followed. |
| TLS | Always verified for S3, Google and Microsoft. FTPS requires TLS for login and data; only the customer can switch off certificate checks (for a self-signed server). |
| SFTP man-in-the-middle | Host key recorded on save (trust on first use, fingerprint shown); every later connection must present the same key. |
| Plain FTP | Off unless the admin sets `allow_plain_ftp`. |
| Root reading user files | Full backups use cPanel's own `pkgacct`. Home-folder backups run `tar` **as the user** (`runuser`), so symlink/hardlink tricks cannot read root's files. Archives are built in a root-only staging folder outside the home (no quota use, no tampering). |
| Shell injection | No shell anywhere: every command runs from an argv array with a clean environment. All input is whitelisted (`$` anchored with `/D`, so trailing newlines cannot slip through). |
| XSS / CSRF | The page inserts all text with `textContent`. Requests go through cPanel's UAPI under the session's `cpsess` token. |
| Logs | Every decrypted secret is registered and scrubbed from the log; bearer tokens and `password=` style values are redacted too. |
| Load | `nice`/`ionice`, one job per account at a time, `max_parallel` backups per server, free-space check before each run. |

Root can always decrypt (it has to, to upload on schedule); that is true of every server-side backup tool.

## Install (per cPanel server)

```bash
# upload this folder to the server, then as root:
bash install.sh
```

The installer checks the server, picks a PHP 8 with curl + openssl (cPanel's own PHP first),
installs the engine, AdminBin, UAPI module, cPanel page, feature, cron and log rotation, and creates
the master key and `config.json`. Re-running it upgrades and keeps all data.

**Back up `/etc/genhost-cloudbackup/master.key` somewhere off the server.** Without it, saved logins
cannot be read and customers must enter them again.

S3 and FTPS/SFTP work straight away. To sell it as an extra, switch the feature
**GenHost Cloud Backups** off in WHM → Feature Manager for plans that should not have it.

Uninstall: `bash uninstall.sh` (keeps data) or `bash uninstall.sh --purge` (erases logins and key).

## Switching on Google Drive and OneDrive (once, for all servers)

### 1. Relay
1. Make a folder on an https site you control, e.g. `genhost.in/cloudbackup-oauth/`, and upload
   `relay/callback.php`, `relay/claim.php`, `relay/common.php`, `relay/.htaccess`.
2. Copy `relay/config.sample.php` to `config.php` there (chmod 600). Set `secret` to the output of
   `openssl rand -hex 32` and `storage` to a private folder **outside** the web root.
3. The redirect URI for both providers is then `https://genhost.in/cloudbackup-oauth/callback.php`.

### 2. Google
1. Google Cloud Console → new project "GenHost Cloud Backups" → enable **Google Drive API**.
2. OAuth consent screen: External; app name, logo, support e-mail, privacy policy and terms URLs on
   genhost.in; authorised domain `genhost.in`; scopes `openid`, `email`, `.../auth/drive.file`.
3. Credentials → OAuth client ID → **Web application** → authorised redirect URI = the relay callback URL.
4. **Publish** the app (In production). While in "Testing", refresh tokens expire after 7 days and only test users can sign in.
   Submit it for verification (brand + domain checks; `drive.file` is not a restricted scope, so no paid security assessment is needed).

### 3. Microsoft
1. Entra admin centre → App registrations → New: "GenHost Cloud Backups", supported accounts
   **"Any organizational directory and personal Microsoft accounts"**, redirect URI (Web) = the relay callback URL.
2. Certificates & secrets → new client secret. **It expires (max 24 months): put a reminder in the calendar.**
3. API permissions (Microsoft Graph, delegated): `Files.ReadWrite.AppFolder`, `offline_access`, `openid`, `email`.
4. Branding → complete **publisher verification** (Microsoft Partner ID), otherwise many company tenants block consent.

### 4. Every cPanel server
Edit `/etc/genhost-cloudbackup/config.json`:

```json
{
  "relay_url": "https://genhost.in/cloudbackup-oauth",
  "relay_secret": "<same value as the relay's config.php>",
  "google_client_id": "....apps.googleusercontent.com",
  "google_client_secret": "...",
  "microsoft_client_id": "...",
  "microsoft_client_secret": "..."
}
```

Other settings (defaults in `src/Config.php`): `brand`, `allow_plain_ftp` (false), `max_destinations` (5),
`max_jobs` (5), `max_retention` (30), `max_parallel` (1), `manual_runs_per_day` (3),
`staging_dir` (`/home/.genhost-cloudbackup`), `min_free_bytes` (2 GB), `notify_from`.

## Restoring
Uploaded file names:
- Full account: `backup-M.D.YYYY_HH-MM-SS_USER.tar.gz` (the same name cPanel's own backups use)
- Home folder: `homedir-USER-YYYY-MM-DD_HH-MM-SS.tar.gz`
- Databases: `mysql-USER-YYYY-MM-DD_HH-MM-SS.tar.gz`

Retention deletes only the files this job uploaded (they are recorded per job), so backups the customer put in the same folder by hand are never deleted.

- **Full account** (made by `pkgacct`): copy the file to the server (e.g. `/home`) and run
  `/scripts/restorepkg /home/backup-12.25.2026_00-09-01_USER.tar.gz`,
  or use WHM → Transfers → Restore a Full Backup/cpmove File.
- **Home folder**: extract the archive into the home directory (or let the customer upload and extract it in File Manager).
- **Databases**: the archive holds one `.sql` file per database; import with phpMyAdmin or `mysql`.

## Tests

```bash
php tests/run.php
```

123 checks: encryption and tamper detection, validation, the SSRF guard, AWS SigV4 against Amazon's
published test vectors, schedules, log redaction, and end-to-end runs against a local fake S3 (signature
checked, multipart), Google Drive (resumable, with a simulated mid-upload failure), OneDrive (upload
session, no token on upload URL) and the real relay (forged state, double callback, single-use claim).

FTP/FTPS/SFTP have no automated test yet: check them by hand on the first server.

## To check on the first server (cannot be tested off cPanel)
- `install_plugin` accepts `install.json` and the SVG icon; the icon appears under Files.
- The AdminBin `allowed_parents=/usr/local/cpanel/cpanel` line lets cPanel's page call it (if calls fail
  with "not available", remove that line and report it).
- `whmapi1 verify_user_has_feature` answers as expected; Feature Manager shows "GenHost Cloud Backups".
- A full backup, a home-folder backup and a database backup each upload and restore.
- An SFTP and an FTPS destination save and upload.

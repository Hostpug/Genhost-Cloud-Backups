# Gryphon Backup (cPanel plugin)

Lets each cPanel user send automatic, scheduled backups of their account to **their own**
Google Drive, OneDrive, Amazon S3 (or any S3-compatible storage), Bunny Storage or FTPS/SFTP server, from
cPanel, without root access and without any developer setup on their side.

- Backup types: **Full account** (cPanel `pkgacct`, restorable in WHM), **Home folder**, **MySQL databases**.
- Schedules: daily, weekly or monthly at a chosen hour (a random minute per job spreads the load), plus "Run now" (limited per day).
- Retention: keep the last N backups per job; only files created by that job are ever deleted.
- Exclusions: caches, logs, Softaculous/WordPress-plugin backups and big archive files are left out;
  mailboxes over `mail_skip_bytes` are left out (accounts, folders and filters stay). See "What backups leave out".
- History, status, and e-mail notices (on failure / always / never) to the account's contact address.

## How it fits together

```
cPanel page (index.live.php + app.js, runs as the user)
   │  UAPI  execute/GryphonBackup/request        (cPanel session + cpsess token)
   ▼
Cpanel::API::GryphonBackup  (Perl, user)  ── needs_feature gryphon_backup
   │  Cpanel::AdminBin::Call  (cPanel tells root WHO is calling)
   ▼
bin/admin/Gryphon/Backup    (Perl, root)  ── clean env, JSON on stdin
   ▼
/usr/local/gryphon-backup/bin/engine.php  (PHP, root)
   ├─ settings  /var/cpanel/gryphon-backup/users/<user>.json   (0600, secrets encrypted)
   ├─ key       /etc/gryphon-backup/master.key                  (0600, kept apart)
   ├─ queue     /var/cpanel/gryphon-backup/queue.json           (backups, restores, copies)
   └─ cron      /etc/cron.d/gryphon-backup  → up to max_parallel workers take tasks from the queue
```

One small **license and sign-in service** (a few PHP files on one https site,
`https://auth.gryphonbackup.com/`) serves every server:

- **License.** Each server activates a license key once (the installer asks for it). The service checks
  the key with the WHMCS Licensing Addon for the server's IP and gives the server its own id and secret
  (`/etc/gryphon-backup/license.json`, root, 0600). Servers ask the service every minute (a light cron line); the service
  hears about suspensions, terminations and reissues from a WHMCS hook at once, and asks WHMCS itself every
  hour. While the license is not Active (Suspended, Expired/Cancelled/Terminated, Invalid), **everything
  stops**: no backups, restores, downloads or storage changes (also checked during a running backup before
  upload and around every restore download), Google Drive / OneDrive tokens are refused by the service
  itself, and cPanel users see a neutral "Backups are paused... contact your hosting provider". If the
  service cannot be reached, the last Active answer counts for 7 days.
- **Sign-in.** Google and Microsoft need one fixed return address while every server has its own hostname.
  Only the service holds the Google/Microsoft **client secrets**: it swaps sign-in codes and refresh
  tokens for access tokens for licensed servers, and never stores a token.

## Security model

| Concern | What the code does |
|---|---|
| Saved passwords, keys, tokens | AES-256-GCM, random nonce per value, key derived (HKDF) from a root-only master key stored in `/etc`, apart from the data. Each value is bound to account + destination + field, so a copied ciphertext does not decrypt anywhere else. |
| Customers reading secrets | Settings live in a root-only folder, not the home directory. A hacked website running as the user cannot read them. The API never returns a secret (write-only fields; S3 shows `****ABCD`). |
| One customer reaching another's data | The account name comes from cPanel's AdminBin layer (`get_caller_username`), never from the request. Saved settings are tied to the account's cPanel creation time (`STARTDATE`): a new account that re-uses a terminated account's username starts empty and never sees the old storages. |
| Restored files and symlinks | Restores write only inside folders checked from inside a shell running as the customer (`cd -P`, then `pwd -P` must equal the real path), so a customer cannot redirect a restore folder to another place with a symlink. Copies use `dd conv=excl oflag=nofollow`. |
| CloudLinux CageFS | For accounts in CageFS (`cagefsctl --user-status` = Enabled), everything that writes restored data (tar extraction, folders, copies) runs **inside the account's cage** with `cagefs_enter_user USER cmd args...`, which passes arguments as they are (no shell). Other accounts' folders do not exist in there, so a planted symlink leads nowhere. Backups read the home folder outside the cage (tar never follows links when reading) because the change lists sit in a root-owned folder the cage hides. Config `cagefs`: `auto` (default) or `off`. |
| Untrusted SQL dumps | Never fed to the `mysql` client (it would run `\!`/`system`, `source` and `tee` written in the file). The dump is split into statements by the engine and each is sent as plain SQL over a connection with `LOAD DATA LOCAL` switched off, as a temporary MySQL user limited to the account's databases. |
| A storage that sends endless data | Restore downloads stop at the listed size (+2%, at least 16 MB) and never go into the `min_free_bytes` reserve, so a customer's own server cannot fill the disk. |
| Google/Microsoft passwords | Never seen. OAuth 2.0 code flow with **PKCE** on the provider's own page. The service only parks the one-time code (15 min max, single use, state signed by the server that started the sign-in); only that server can collect it (signed request), and the code is useless without that server's PKCE verifier. |
| License and sign-in service | Every request is signed with the server's own secret (HMAC-SHA256 over id, time and body; at most 5 minutes old) and must come from the IP the license was activated from, so a copied secret is useless elsewhere. Activating a license again retires the server that used it before. Client secrets never leave the service; tokens pass through it and are never stored. WHMCS answers count only when signed with the licensing secret (`md5hash`). Activation is limited to 10 tries an hour per IP. |
| Google Drive access | `drive.file` scope: the app sees only the files and folder it created. OneDrive: `Files.ReadWrite.AppFolder` (its own app folder only). |
| SSRF via customer-typed hosts | S3 endpoints and FTP hosts are resolved and refused if any address is private, loopback, link-local, reserved, CGNAT, IPv4-mapped/NAT64 to those, or one of this server's own IPs. The checked IP is pinned (`CURLOPT_RESOLVE`), so DNS rebinding cannot switch it. FTP PASV addresses are ignored. HTTPS only; redirects never followed. |
| TLS | Always verified for S3, Google and Microsoft. FTPS requires TLS for login and data; only the customer can switch off certificate checks (for a self-signed server). |
| SFTP man-in-the-middle | Host key recorded on save (trust on first use, fingerprint shown); every later connection must present the same key. |
| SFTP key login | Customer picks password, a key made for them (ed25519, or RSA 4096 PEM where libssh2 is older than 1.9; set `sftp_key_type` to force one), or their own key + passphrase. Made keys: only the public key is ever sent to the browser; the private key waits encrypted for at most a day until the storage is saved. Keys and passphrases are encrypted like passwords, written to a root-only file only for one connection and removed straight after; key login never falls back to a password. Passphrases never go on a command line. |
| Plain FTP | Off unless the admin sets `allow_plain_ftp`. |
| Root reading user files | Full backups use cPanel's own `pkgacct`. Home-folder backups run `tar` **as the user** (`runuser`), so symlink/hardlink tricks cannot read root's files. Archives are built in a root-only staging folder outside the home (no quota use, no tampering). |
| Shell injection | No shell anywhere: every command runs from an argv array with a clean environment. All input is whitelisted (`$` anchored with `/D`, so trailing newlines cannot slip through). |
| XSS / CSRF | The page inserts all text with `textContent`. Requests go through cPanel's UAPI under the session's `cpsess` token. |
| Logs | Every decrypted secret is registered and scrubbed from the log; bearer tokens and `password=` style values are redacted too. |
| Load | One server-wide queue for backups, restores and copies: at most `max_parallel` (3) run at once, never two of the same account. Restores/copies start first, then backups started by hand, then scheduled ones. Waiting tasks are entries in a file, not sleeping processes. Everything runs under `nice -n 19` and `ionice -c 2 -n 7`; free-space check before each run. |

Root can always decrypt (it has to, to upload on schedule); that is true of every server-side backup tool.

## Install (per cPanel server)

```bash
# upload this folder to the server, then as root:
bash install.sh
```

The installer asks for the **license key** (or reads `GRYPHON_LICENSE_KEY=... bash install.sh`) and
installs nothing unless the key is active for this server's IP. Then it checks the server, picks a PHP 8
with curl + openssl (cPanel's own PHP first), installs the engine, AdminBin, UAPI module, cPanel page,
feature, cron and log rotation, and creates the master key and `config.json`. Re-running it upgrades and
keeps all data (and the license).

License commands (root):

```bash
PHP=/usr/local/cpanel/3rdparty/bin/php
$PHP /usr/local/gryphon-backup/bin/engine.php license-status   # ask the service now
$PHP /usr/local/gryphon-backup/bin/engine.php license          # activate again (asks for the key)
```

Moving a license to another server: click **Reissue** on the license in WHMCS, then activate it on the
new server. With the hook, the old server is retired at once and stops within a minute. (Without the hook,
reissue right before activating: the hourly check would otherwise lock the license to the old IP again.)

**Back up `/etc/gryphon-backup/master.key` somewhere off the server.** Without it, saved logins
cannot be read and customers must enter them again.

Google Drive, OneDrive, S3, Bunny Storage and FTPS/SFTP work straight away. To sell it as an extra, switch the feature
**Gryphon Backup** off in WHM → Feature Manager for plans that should not have it.

Uninstall: `bash uninstall.sh` (keeps data) or `bash uninstall.sh --purge` (erases logins and key).

## The license and sign-in service (once, for all servers)

### 1. WHMCS (Licensing Addon)
1. WHMCS → Products/Services → a product for the plugin, module **Licensing**.
2. Module settings: set a **Licensing Secret Key** (a long random value). Allow domain conflicts and
   directory conflicts (servers send their hostname and `/usr/local/gryphon-backup`), but leave the
   **IP** check on: the license is locked to the server's IP.
3. Each order gets a license key.
4. Copy `whmcs/gryphon_license_hook.php` to `<whmcs>/includes/hooks/` and set `GRYPHON_NOTIFY_SECRET` in it to
   the Licensing Secret Key (optionally `GRYPHON_PRODUCT_IDS` to the product id). Then suspending,
   unsuspending, terminating or reissuing a license counts on the server within a minute (Google
   Drive / OneDrive at once). Without the hook it takes up to an hour. Changes made only on the Licensing
   Addon's own license page do not fire the hook; the hourly check catches those.

### 2. The service
White-label: customers see the service's domain in the address bar and your app name, logo, support
e-mail and policy links on Google's and Microsoft's consent screens. Use a neutral domain you own for
all of them (service, homepage, privacy policy, terms, support e-mail), never your hosting brand.

1. Make a folder on an https site you control, e.g. `https://auth.gryphonbackup.com/`, and upload
   `relay/api.php`, `relay/register.php`, `relay/notify.php`, `relay/callback.php`, `relay/claim.php`, `relay/common.php`,
   `relay/.htaccess`. Keep the site **DNS only** (not behind a proxy such as Cloudflare): licenses are
   locked to the IP the service sees.
2. Copy `relay/config.sample.php` to `config.php` there (chmod 600) and fill it in **on that server only**:
   `storage` (a private folder **outside** the web root), `whmcs_verify_url`, `whmcs_secret` (the Licensing
   Secret Key), and the Google and Microsoft client ids and secrets (below).
3. The redirect URI for both providers is `https://auth.gryphonbackup.com/callback.php`.

Upgrading from 1.7 (shared `relay_secret`): fill in the new `config.php` values first and keep `secret`, then
upload the new files, then upgrade the servers one by one (each one asks for its license key once, and the
installer removes the old client secrets from its `config.json`). When every server runs 1.8, remove
`secret` from `config.php`. Saved Google Drive / OneDrive connections keep working (same client ids).

### 2. Google
1. Google Cloud Console → new project with a neutral name (e.g. "Gryphon Backup") → enable **Google Drive API**.
2. OAuth consent screen: External; app name, logo, support e-mail, privacy policy and terms URLs on
   the neutral domain; authorised domain = that domain; scopes `openid`, `email`, `.../auth/drive.file`.
3. Credentials → OAuth client ID → **Web application** → authorised redirect URI = the relay callback URL.
4. **Publish** the app (In production). While in "Testing", refresh tokens expire after 7 days and only test users can sign in.
   Submit it for verification (brand + domain checks; `drive.file` is not a restricted scope, so no paid security assessment is needed).

### 3. Microsoft
1. Entra admin centre → App registrations → New: a neutral name (e.g. "Gryphon Backup"), supported accounts
   **"Any organizational directory and personal Microsoft accounts"**, redirect URI (Web) = the relay callback URL.
2. Certificates & secrets → new client secret. **It expires (max 24 months): put a reminder in the calendar.**
3. API permissions (Microsoft Graph, delegated): `Files.ReadWrite.AppFolder`, `offline_access`, `openid`, `email`.
4. Branding → complete **publisher verification** (Microsoft Partner ID), otherwise many company tenants block consent.

### 4. Other server settings
`/etc/gryphon-backup/config.json` needs nothing for Google Drive and OneDrive any more (`relay_url` defaults
to `https://auth.gryphonbackup.com`).

Other settings (defaults in `src/Config.php`): `allow_plain_ftp` (false), `max_destinations` (5),
`max_jobs` (5), `max_retention` (30), `max_parallel` (3: backups + restores + copies running at once on the server), `manual_runs_per_day` (3), `restores_per_day` (5),
`staging_dir` (`/home/.gryphon-backup`), `min_free_bytes` (2 GB), `notify_from`, `sftp_key_type` (`auto`, `ed25519` or `rsa`),
`mail_skip_bytes` (5 GB), `archive_skip_bytes` (100 MB), `exclude` (the standard list), `exclude_add` ([]), `speedtest_bytes`
(8 MB, 1–64 MB: the size of the speed test file).

## Incremental backups (full and home-folder jobs)
- Tick **Incremental** on a job: the first run is a normal full backup, then each run uploads only new
  and changed home-folder files (GNU tar `--listed-incremental`). Databases and account settings are
  saved in full every time. A new full backup starts every `full_every` days (3/7/14/30 in the form,
  2-60 allowed), after 99 parts, or as soon as anything in the chain is missing.
- Names tell the chain apart from the storage alone (also after re-adding the storage elsewhere):
  `incr-full|homedir-USER-<full backup time>-<part 001..099>-<time>.tar.gz`. They never match
  cPanel's `backup-*.tar.gz`, so a part is not mistaken for a complete account backup.
- The change list lives in a root-owned folder next to the staging folder (`<staging_dir>-snaps`,
  mode 0711, default `/home/.gryphon-backup-snaps`). Each file is owned by its customer because `tar`
  runs as the customer and rewrites it, but the customer cannot list, add, rename or replace anything
  there, so it can never be pointed at another file. Each run works on a copy; the job only moves on to
  it after the upload worked. A missing list just makes the next run a full backup. (The folder must
  stay reachable for customers: keep `staging_dir` under a path like `/home`.)
- Restore of a part: the full backup, then every part up to the chosen one, one file at a time (staging
  space = the largest part). Into a new folder the result is exactly that day's state (files deleted
  before it are removed again); into the original place files are only written, never deleted.
  Databases come from the chosen part. "Copy to home folder" copies every file of the chain.
- Retention keeps whole chains: newest first until at least "Backups to keep" restore points are kept,
  so a few more may stay until the next chain is complete. A lock on any part keeps its chain.

## What backups leave out (full and home-folder backups)
- **Standard list** (`exclude` in config.json, defaults in `src/Exclude.php`): `~/.trash`, `~/tmp/*`, caches
  (`.cache`, `.npm`, `.composer/cache`, `lscache`, `wp-content/cache`...), `error_log` files, cPanel and
  Softaculous backups in the home folder (`/backup-*.tar.gz`, `/softaculous_backups`), WordPress backup
  plugin folders (UpdraftPlus, All-in-One WP Migration, Duplicator, BackWPup, BackupBuddy, WPvivid,
  BackupGuard, ManageWP...) and Akeeba Backup for Joomla, framework and CMS log files (Laravel
  `storage/logs/*.log`, CakePHP `logs/*.log` and `tmp/logs/*.log`, Symfony/Magento `var/log/*.log`,
  CodeIgniter, Yii, Joomla, OpenCart, PrestaShop; the folders stay), and video and music files (`*.mp4`,
  `*.mkv`, `*.mov`, `*.mp3`, `*.wav`, `*.flac`... in any letter case). To add rules and keep the standard list, use
  `"exclude_add": ["/some/path", "*.iso"]`; to replace the list, set `"exclude"`.
- **Archive files** (.zip .rar .7z .tar .gz .tgz .bz2 .xz .zst .wpress .jpa .daf .sql) larger than
  `archive_skip_bytes`, anywhere in the home folder (smaller ones are often real site files and are kept).
- **Mailbox contents** when `~/mail` is larger than `mail_skip_bytes` (0 = never skip). E-mail accounts,
  folders, forwarders and filters are still backed up; the run ends as a warning that says why.
- **Customers** can add up to 50 rules of their own (Backup jobs tab → Manage exclusions); they cannot
  remove the host's rules. Databases are never affected.

Rules: `/path` starts at the home folder; without `/` a rule matches at any depth (`error_log`,
`wp-content/updraft`); `*` and `?` are wildcards. They are passed to GNU tar as arguments (no shell), and
tar runs as the customer, so a rule can only make that customer's own backup smaller.

How a full backup is built: `pkgacct --skiphomedir` (account settings, DNS, SSL, databases, e-mail
accounts), then the home folder is archived as the customer with the exclusions and appended as a second
gzip member under `cpmove-USER/homedir/`. The result is one normal cPanel archive for `restorepkg`.

## Bunny Storage
Customers use their own bunny.net account: create a Storage Zone (Standard tier is cheapest), open
**FTP & API Access**, and enter the zone name, zone password and region in the Bunny Storage tile. The
plugin only ever connects to `storage.bunnycdn.com` and its regional hosts (`xx.storage.bunnycdn.com`),
sends the password only in the `AccessKey` header over verified HTTPS, and sends a SHA-256 checksum with
every upload. Bunny takes a file in one request (no resume): a broken upload starts again (3 tries).

## Restoring
Uploaded file names:
- Full account: `backup-M.D.YYYY_HH-MM-SS_USER.tar.gz` (the same name cPanel's own backups use)
- Home folder: `homedir-USER-YYYY-MM-DD_HH-MM-SS.tar.gz`
- Databases: `mysql-USER-YYYY-MM-DD_HH-MM-SS.tar.gz`

Retention deletes only the files this job uploaded (they are recorded per job), so backups the customer put in the same folder by hand are never deleted.

### Notification e-mails
Sent to the account's contact e-mail through the local sendmail, from "Backup Notifications"
<`notify_from`, or cpanel@ the server's hostname>. They carry no brand or product name, so they suit any
host or reseller: subject "Backup completed: Nightly" (or "Restore failed: …", "Copy to home folder
completed: …"), then the account, time and details.

### The cPanel page
Tabs in the style of cPanel's own pages, with six sections: **Overview** (health, last and next backup, recent activity), **Backup
jobs**, **Storage**, **Restore**, **Activity log** and **Exclusions**. The Activity log shows the last 30
days (older entries are dropped automatically), can be filtered (backups, restores, problems) and
cleared; clearing it never touches backups. A finished restore shows a notice on the Restore tab until
the customer dismisses it, for 24 hours at most; the Activity log keeps the entry. A "Good to know" legend
under the restore list explains the Incremental badge, the lock and each button.

The Storage tab shows each storage's **disk usage** the way hosting panels do: "5.00 GB / 15.00 GB"
with a bar and the free space, for Google Drive and OneDrive (their APIs report the account's space;
refreshed on Test and after each backup). S3, Bunny and FTP have no fixed limit, so they show the space
used by backups and the file count. **Speed test** uploads a random test file (`speedtest_bytes`) to the
storage, downloads it back, checks the size and deletes it, then shows download and upload Mbps. It runs
as the customer's own storage login, at most once every 10 minutes per storage, one test at a time per account.

### Restore tab (customers, from cPanel)
The Restore tab lists the account's backups found in each storage **right now** (read live from the
storage; only files named like this account's backups). A backup deleted in the storage disappears from
the list and stops counting towards a job's retention. Adding the same storage again (e.g. after a
disaster) indexes the backups already in it; the save message says how many were found.

For each backup the customer can:
- **Restore**: full account → website files/e-mail (home folder) and/or MySQL databases; home-folder
  backup → files; database backup → databases. Files go into a new folder
  (`~/gryphon-backup-restores/restore-YYYYMMDD-HHMMSS`, default) or back to their original place.
- **Copy to home folder**: puts the archive in `~/gryphon-backup-restores/` (counts against their quota).
- **Lock / Unlock**: a locked backup is never deleted by a job's retention and does not count towards
  "keep the last N". All backups start unlocked; only the customer locks them.
- **Note**: one line of plain text (300 characters) shown under the backup.

Locks and notes are kept in the account's settings on this server (not in the storage). Deleting the
storage from the plugin, or deleting the file in the storage itself, removes them.

Restores, copies and backups started by hand wait in the server queue when `max_parallel` tasks are
already running; the page shows how many are ahead and offers **Cancel** until the task starts. A
cancelled restore does not count towards `restores_per_day`.

How it stays safe (the archive is untrusted: the customer controls the storage):
- Root only downloads into the root-only staging folder, lists the archive (`tar -t`) and copies single
  members out (`tar -O`). Root never extracts it onto the disk.
- Files are extracted by `tar` running **as the customer** (`runuser`), so only where the account may write.
- Databases: only names cPanel lists for the account (a missing one is re-created through UAPI
  `Mysql::create_database`, which enforces the prefix). Root creates a temporary MySQL user over stdin
  (no password in the process list) with rights on exactly those databases (`_`/`%` escaped). The
  engine splits the dump into statements (quotes, comments and `DELIMITER` respected) and sends each as
  plain SQL through PHP's mysqli with `LOAD DATA LOCAL` off: never the `mysql` client, whose own
  commands (`\!`, `system`, `source`, `tee`) could otherwise be hidden in a dump. The user is dropped
  afterwards. `DEFINER=` clauses are removed so triggers/views import without SUPER. Known limitation:
  those objects are then owned by the temporary user, which is removed, so triggers, views and stored
  routines from a restored dump must be re-created (the same happens with cPanel's phpMyAdmin import).
  Tables and data are not affected. Needs a PHP with mysqli; the installer
  picks one and `engine.php check` says "Database restore: yes".
- E-mail accounts, DNS zones and cPanel settings are not restored here: use `restorepkg` (below).

### Restoring by hand (admins)
- **Full account** (made by `pkgacct`): copy the file to the server (e.g. `/home`) and run
  `/scripts/restorepkg /home/backup-12.25.2026_00-09-01_USER.tar.gz`,
  or use WHM → Transfers → Restore a Full Backup/cpmove File.
- **Home folder**: extract the archive into the home directory (or let the customer upload and extract it in File Manager).
- **Databases**: the archive holds one `.sql` file per database; import with phpMyAdmin or `mysql`.

## Release build (one file to encode)
The code stays split in `src/` for editing and testing. For a release, every engine class is joined
into **one file**, so only that file needs ionCube encoding:

1. `php tools/build-release.php` → `dist/gryphon-backup-VERSION/` with `bin/engine.php` (the whole
   engine, 36 files in one) plus the installer and cPanel files. The build stops if anything in the
   sources is not what it expects, then loads the result to check every class is there.
2. Run the tests on the built file: `GCB_TEST_ENGINE=dist/gryphon-backup-VERSION/bin/engine.php php tests/run.php`
3. Encode `dist/gryphon-backup-VERSION/bin/engine.php` with the ionCube Encoder (PHP 8.1–8.3 target),
   replacing it in place. Run step 2 again on the encoded file where the ionCube Loader is installed.
4. Ship the `dist/gryphon-backup-VERSION/` folder; `bash install.sh` in it works as before.

Nothing else needs encoding: `index.live.php` is a 17-line loader run by cPanel's own PHP, `app.js`,
the AdminBin and the UAPI module hold no license logic, and `relay/` and `whmcs/` never leave your own servers.

`install.sh` notices the layout: with no `src/` folder it installs only `bin/engine.php` and removes
any `src/` left by an earlier install. When the engine is encoded it picks an ea-php 8.1–8.3 that has
the ionCube Loader (cPanel's own PHP normally has none) and stops with a clear message if there is none.
That PHP is also the one written into the AdminBin and the cron lines.

## Tests

```bash
php tests/run.php
```

335 checks: encryption and tamper detection, validation, the SSRF guard, AWS SigV4 against Amazon's
published test vectors, schedules, log redaction, and end-to-end runs against a local fake S3 (signature
checked, multipart), Google Drive (resumable, with a simulated mid-upload failure), OneDrive (upload
session, no token on upload URL) and the real license and sign-in service against a fake WHMCS (activation, unsigned WHMCS answers,
suspension stopping everything, the 7-day grace, signatures, replay, the IP lock, one server unable to
collect another's sign-in, forged state, double callback, single-use claim),
plus the Restore tab: live index, deleted files dropping off, re-index on re-add, and restores from a real
pkgacct-style archive (files as the customer, temporary MySQL user, DEFINER removal, downloads from S3,
Google Drive and OneDrive's pre-authorised URL).

Incremental backups are covered in the main suite (chains, exact-state and merge restores, missing
parts, lost change lists, chain retention, full-account parts with databases).

SFTP key login: `php tests/sftp_key.php` (43 checks against a local SFTP server, needs Python with
`paramiko`): made ed25519 and RSA keys, own OpenSSH and PEM keys with passphrases, switching login
method, no key files or secrets left behind. Plain FTP/FTPS have no automated test yet.

## To check on the first server (cannot be tested off cPanel)
- `install_plugin` accepts `install.json` and the SVG icon; the icon appears under Files.
- The AdminBin `allowed_parents=/usr/local/cpanel/cpanel` line lets cPanel's page call it (if calls fail
  with "not available", remove that line and report it).
- `whmapi1 verify_user_has_feature` answers as expected; Feature Manager shows "Gryphon Backup".
- A full backup, a home-folder backup and a database backup each upload and restore from the Restore tab
  (check the inner layout of a real pkgacct archive: `cpmove-USER/homedir/` or `homedir.tar`, and
  `cpmove-USER/mysql/DB.sql`), and root's `mysql` client works from the engine (uses `/root/.my.cnf`).
- An SFTP and an FTPS destination save and upload. SFTP with "SSH key (we create it for you)" connects
  after adding the shown public key to the server (if it fails, try `"sftp_key_type": "rsa"`).
- `pkgacct --skiphomedir USER DIR` works and the combined full backup restores with `/scripts/restorepkg`.
- A Bunny Storage zone connects (check the regional hostnames in `Bunny::REGIONS`).

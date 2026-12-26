<?php
declare(strict_types=1);

namespace Gryphon\Backup;

use Gryphon\Backup\Dest\Bunny;
use Gryphon\Backup\Dest\Ftp;
use Gryphon\Backup\Dest\S3;

/**
 * Requests from the cPanel page. The account name comes from cPanel's AdminBin layer (the
 * logged-in user), never from the request, so one customer can never reach another's data.
 * Secrets are write-only: no action ever returns a password, key or token.
 */
final class Api
{
    /** Activity log entries older than this are not shown (and are dropped as new ones come in). */
    private const HISTORY_DAYS = 30;

    public const ACTIONS = ['status', 'dest_save', 'dest_test', 'dest_delete', 'oauth_start', 'oauth_poll', 'job_save', 'job_delete', 'job_run', 'backups_list', 'restore_start', 'backup_mark', 'queue_cancel', 'excludes_save', 'sftp_keygen', 'history_clear', 'restore_dismiss', 'dest_speedtest'];

    public static function handle(string $user, string $action, array $p): array
    {
        Validate::username($user);
        if (!Sys::userExists($user)) {
            throw new UserError('Unknown account.');
        }
        if (!Sys::hasFeature($user)) {
            throw new UserError('Gryphon Backup is not included in your hosting plan.');
        }
        // Without an active license everything stops. The page still loads (to show why), and a
        // waiting task can still be cancelled.
        if ($action !== 'status' && $action !== 'queue_cancel') {
            License::ensure();
        }
        switch ($action) {
            case 'status':
                return self::status($user);
            case 'dest_save':
                return self::destSave($user, $p);
            case 'dest_test':
                return self::destTest($user, $p);
            case 'dest_delete':
                return self::destDelete($user, $p);
            case 'oauth_start':
                return self::oauthStart($user, $p);
            case 'oauth_poll':
                return self::oauthPoll($user, $p);
            case 'job_save':
                return self::jobSave($user, $p);
            case 'job_delete':
                return self::jobDelete($user, $p);
            case 'job_run':
                return self::jobRun($user, $p);
            case 'backups_list':
                return self::backupsList($user, $p);
            case 'restore_start':
                return self::restoreStart($user, $p);
            case 'backup_mark':
                return self::backupMark($user, $p);
            case 'queue_cancel':
                return self::queueCancel($user, $p);
            case 'excludes_save':
                return self::excludesSave($user, $p);
            case 'sftp_keygen':
                return self::sftpKeygen($user);
            case 'history_clear':
                return self::historyClear($user);
            case 'restore_dismiss':
                return self::restoreDismiss($user);
            case 'dest_speedtest':
                return self::destSpeedTest($user, $p);
        }
        throw new UserError('Unknown action.');
    }

    // ---------------------------------------------------------------- status

    private static function status(string $user): array
    {
        $doc = Store::read($user);
        $dests = [];
        foreach ($doc['destinations'] as $d) {
            $dests[] = self::destView($user, $d, $doc);
        }
        $jobs = [];
        foreach ($doc['jobs'] as $j) {
            $jobs[] = self::jobView($user, $j, $doc);
        }
        $history = [];
        $since = time() - self::HISTORY_DAYS * 86400;
        foreach ($doc['history'] as $h) {
            if ((int) ($h['started'] ?? 0) < $since || count($history) >= 50) {
                continue;
            }
            $destId = (string) ($h['dest_id'] ?? ($doc['jobs'][$h['job_id'] ?? '']['destination_id'] ?? ''));
            $jobDest = (string) ($doc['destinations'][$destId]['label'] ?? '');
            $history[] = $h + [
                'kind' => !empty($h['restore']) ? 'restore' : 'backup',
                'dest_label' => $jobDest,
                'started_text' => self::when((int) ($h['started'] ?? 0)),
                'size_text' => !empty($h['size']) ? Runner::human((int) $h['size']) : '',
            ];
        }
        $lic = License::status();
        return [
            'license' => ['active' => $lic['active'], 'message' => $lic['message']],
            'capabilities' => [
                'gdrive' => OAuth::ready('gdrive'),
                'onedrive' => OAuth::ready('onedrive'),
                'ftp_protocols' => Ftp::protocols(),
                'storage_classes' => S3::STORAGE_CLASSES,
                'bunny_regions' => Bunny::REGIONS,
                'backup_types' => Backup::LABELS,
            ],
            'limits' => [
                'max_destinations' => Config::int('max_destinations'),
                'max_jobs' => Config::int('max_jobs'),
                'max_retention' => Config::int('max_retention'),
                'manual_runs_per_day' => Config::int('manual_runs_per_day'),
                'restores_per_day' => Config::int('restores_per_day'),
                'max_parallel' => max(1, Config::int('max_parallel')),
                'note_length' => self::NOTE_MAX,
            ],
            'brand' => Config::str('brand'),
            'timezone' => date_default_timezone_get(),
            'server_time' => date('d M Y, H:i'),
            'destinations' => $dests,
            'jobs' => $jobs,
            'history' => $history,
            'restore' => self::restoreView($user, $doc),
            'exclusions' => self::exclusionsView($doc),
        ];
    }

    private static function restoreView(string $user, array $doc): ?array
    {
        $r = $doc['restore'];
        if (!is_array($r)) {
            return null;
        }
        $running = Restore::isRunning($user);
        $pos = $running ? null : Queue::position($user, 'restore', (string) ($r['id'] ?? ''));
        $state = $running || ($pos['running'] ?? false) ? 'running' : ($pos !== null ? 'queued' : '');
        // A finished restore is shown until it is dismissed, for 24 hours at most (the Activity log keeps it).
        if ($state === '' && (!empty($r['dismissed']) || (int) ($r['finished'] ?? 0) < time() - 86400) && ($r['state'] ?? '') === '') {
            return null;
        }
        $status = (string) ($r['status'] ?? '');
        $message = (string) ($r['message'] ?? '');
        if ($state === '' && ($r['state'] ?? '') !== '') {
            // Neither running nor waiting, but never finished: the server restarted during it.
            $status = 'failed';
            $message = 'The restore was interrupted (the server restarted or the task was stopped). Nothing may have been restored: please start it again.';
        }
        return [
            'id' => (string) ($r['id'] ?? ''),
            'name' => (string) ($r['name'] ?? ''),
            'mode' => (string) ($r['mode'] ?? ''),
            'dest_label' => $doc['destinations'][$r['dest_id'] ?? '']['label'] ?? '',
            'state' => $state,
            'ahead' => $state === 'queued' ? (int) $pos['ahead'] : 0,
            'status' => $status,
            'message' => $message,
            'finished_text' => self::when((int) ($r['finished'] ?? 0)),
        ];
    }

    private static function historyClear(string $user): array
    {
        Store::update($user, static function (array &$doc): void {
            $doc['history'] = [];
        });
        return ['message' => 'The activity log was cleared. Your backups were not changed.'];
    }

    private static function restoreDismiss(string $user): array
    {
        Store::update($user, static function (array &$doc): void {
            if (is_array($doc['restore']) && ($doc['restore']['state'] ?? '') === '') {
                $doc['restore']['dismissed'] = true;
            }
        });
        return ['message' => ''];
    }

    private static function when(int $ts): string
    {
        return $ts > 0 ? date('d M Y, H:i', $ts) : '';
    }

    private static function destView(string $user, array $d, ?array $doc = null): array
    {
        $s = is_array($d['settings'] ?? null) ? $d['settings'] : [];
        $v = [
            'id' => $d['id'],
            'type' => $d['type'],
            'label' => $d['label'],
            'status' => $d['status'] ?? 'ok',
            'created_text' => self::when((int) ($d['created'] ?? 0)),
        ];
        // Space: this account's backups in the storage (from the Restore list) and, for Google Drive and
        // OneDrive, the whole account's used / total space as the service last reported it.
        $doc ??= Store::read($user);
        $files = $doc['catalog'][$d['id']]['files'] ?? null;
        if (is_array($files)) {
            $bytes = 0;
            foreach ($files as $f) {
                $bytes += is_int($f['size'] ?? null) ? $f['size'] : 0;
            }
            $v['backups_count'] = count($files);
            $v['backups_size_text'] = self::size2($bytes);
            $v['backups_checked_text'] = self::when((int) ($doc['catalog'][$d['id']]['scanned'] ?? 0));
        }
        $q = $s['quota'] ?? null;
        if (is_array($q) && is_int($q['used'] ?? null)) {
            $total = (int) ($q['total'] ?? 0);
            $v['quota'] = [
                'used_text' => self::size2((int) $q['used']),
                'total_text' => $total > 0 ? self::size2($total) : '',
                'free_text' => $total > 0 ? self::size2(max(0, $total - (int) $q['used'])) : '',
                'percent' => $total > 0 ? min(100, (int) round($q['used'] * 100 / $total)) : null,
                'checked_text' => self::when((int) ($q['checked'] ?? 0)),
            ];
        }
        $sp = $d['speed'] ?? null;
        if (is_array($sp) && isset($sp['up'], $sp['down'])) {
            $v['speed'] = [
                'down_text' => self::mbpsText((float) $sp['down']),
                'up_text' => self::mbpsText((float) $sp['up']),
                'tested_text' => self::when((int) ($sp['tested'] ?? 0)),
                'next_in' => max(0, (int) ($sp['tested'] ?? 0) + SpeedTest::INTERVAL - time()),
            ];
        }
        try {
            switch ($d['type']) {
                case 's3':
                    $ak = Factory::secret($user, $d, 'access_key');
                    $v['settings'] = [
                        'endpoint' => $s['endpoint'] ?? '', 'region' => $s['region'] ?? '', 'bucket' => $s['bucket'] ?? '',
                        'prefix' => $s['prefix'] ?? '', 'path_style' => !empty($s['path_style']), 'storage_class' => $s['storage_class'] ?? '',
                    ];
                    $v['access_key_hint'] = '****' . substr($ak, -4);
                    break;
                case 'bunny':
                    $v['settings'] = ['host' => $s['host'] ?? '', 'zone' => $s['zone'] ?? '', 'folder' => $s['folder'] ?? ''];
                    $v['region_text'] = Bunny::REGIONS[$s['host'] ?? ''] ?? (string) ($s['host'] ?? '');
                    break;
                case 'ftp':
                    $v['settings'] = [
                        'protocol' => $s['protocol'] ?? '', 'host' => $s['host'] ?? '', 'port' => $s['port'] ?? 21,
                        'dir' => (!empty($s['dir_abs']) && ($s['dir'] ?? '') !== '' ? '/' : '') . ($s['dir'] ?? ''), 'verify_tls' => !empty($s['verify_tls']),
                        'username' => Factory::secret($user, $d, 'username'),
                        'auth' => self::ftpAuth($s),
                    ];
                    $v['fingerprints'] = $s['fingerprints'] ?? [];
                    if (($s['public_key'] ?? '') !== '') {
                        $v['public_key'] = $s['public_key'];
                        $v['key_fingerprint'] = $s['key_fingerprint'] ?? '';
                    }
                    break;
                default:
                    $v['settings'] = ['folder' => $s['folder'] ?? ''];
                    $v['account'] = $d['account'] ?? '';
            }
        } catch (UserError $e) {
            $v['status'] = 'error';
        } catch (\RuntimeException $e) {
            Log::internal($e, "destView $user");
            $v['status'] = 'error';
        }
        return $v;
    }

    private static function jobView(string $user, array $j, array $doc): array
    {
        $running = Runner::isRunning($user, (string) $j['id']);
        $pos = $running ? null : Queue::position($user, 'backup', (string) $j['id']);
        $running = $running || ($pos['running'] ?? false);
        $due = !empty($j['enabled']) && (int) ($j['next_run'] ?? 0) > 0 && (int) $j['next_run'] <= time();
        $queued = !$running && ($pos !== null || $due);
        return [
            'id' => $j['id'],
            'label' => $j['label'],
            'destination_id' => $j['destination_id'],
            'destination_label' => $doc['destinations'][$j['destination_id']]['label'] ?? '(deleted)',
            'backup_type' => $j['backup_type'],
            'backup_type_text' => Backup::LABELS[$j['backup_type']] ?? $j['backup_type'],
            'frequency' => $j['schedule']['frequency'],
            'hour' => $j['schedule']['hour'],
            'weekday' => $j['schedule']['weekday'],
            'monthday' => $j['schedule']['monthday'],
            'schedule_text' => Schedule::describe($j['schedule']),
            'retention' => $j['retention'],
            'incremental' => !empty($j['incremental']),
            'full_every' => (int) ($j['full_every'] ?? 7),
            'enabled' => !empty($j['enabled']),
            'notify' => $j['notify'] ?? 'failure',
            'state' => $running ? 'running' : ($queued ? 'queued' : ''),
            'ahead' => $queued && $pos !== null ? (int) $pos['ahead'] : 0,
            'next_run' => !empty($j['enabled']) ? (int) ($j['next_run'] ?? 0) : 0,
            'next_run_text' => !empty($j['enabled']) ? self::when((int) ($j['next_run'] ?? 0)) : '',
            'last_run_text' => self::when((int) ($j['last_run'] ?? 0)),
            'last_status' => $j['last_status'] ?? '',
            'last_message' => $j['last_message'] ?? '',
        ];
    }

    // ---------------------------------------------------------------- destinations

    private static function destSave(string $user, array $p): array
    {
        $type = Validate::enum($p['type'] ?? null, ['s3', 'ftp', 'bunny'], 'destination type');
        $id = Validate::optionalId($p['id'] ?? null, 'destination');
        $doc = Store::read($user);
        $existing = null;
        if ($id !== null) {
            $existing = $doc['destinations'][$id] ?? null;
            if (!is_array($existing) || $existing['type'] !== $type) {
                throw new UserError('Destination not found.');
            }
        } else {
            self::checkDestLimit($doc);
            $id = Crypto::randomId();
        }
        $label = Validate::label($p['label'] ?? null);
        $in = is_array($p['settings'] ?? null) ? $p['settings'] : [];
        $sec = is_array($p['secrets'] ?? null) ? $p['secrets'] : [];

        if ($type === 's3') {
            [$host, $port] = Validate::endpoint($in['endpoint'] ?? '');
            $settings = [
                'endpoint' => $host === '' ? '' : (strpos($host, ':') !== false ? "[$host]" : $host) . ($port === 443 ? '' : ":$port"),
                'region' => Validate::region($in['region'] ?? ''),
                'bucket' => Validate::bucket($in['bucket'] ?? ''),
                'prefix' => Validate::remotePath($in['prefix'] ?? ''),
                'path_style' => Validate::bool($in['path_style'] ?? false),
                'storage_class' => Validate::enum($in['storage_class'] ?? '', S3::STORAGE_CLASSES, 'storage class'),
            ];
            $plain = [
                'access_key' => self::secretInput($sec, 'access_key', 'Access Key ID', $existing, $user, 128),
                'secret_key' => self::secretInput($sec, 'secret_key', 'Secret Access Key', $existing, $user, 256),
            ];
            $conn = new S3($settings, $plain['access_key'], $plain['secret_key']);
        } elseif ($type === 'bunny') {
            $host = is_string($in['host'] ?? null) ? strtolower(trim($in['host'])) : '';
            if (!preg_match(Bunny::HOST_RE, $host)) {
                throw new UserError('Please choose the region of your storage zone (the Hostname on its FTP & API Access page).');
            }
            $zone = is_string($in['zone'] ?? null) ? trim($in['zone']) : '';
            if (!preg_match(Bunny::ZONE_RE, $zone)) {
                throw new UserError('Please enter the storage zone name exactly as shown in Bunny (letters, numbers and dashes).');
            }
            $settings = ['host' => $host, 'zone' => $zone, 'folder' => Validate::remotePath($in['folder'] ?? '')];
            $plain = ['password' => self::secretInput($sec, 'password', 'storage zone password', $existing, $user, 128)];
            $conn = new Bunny($settings, $plain['password']);
        } else {
            $protocol = Validate::enum($in['protocol'] ?? null, Ftp::protocols(), 'connection type');
            $settings = [
                'protocol' => $protocol,
                'host' => Validate::host($in['host'] ?? ''),
                'port' => Validate::port($in['port'] ?? null, Ftp::DEFAULT_PORTS[$protocol]),
                'dir' => Validate::remotePath($in['dir'] ?? ''),
                'dir_abs' => is_string($in['dir'] ?? null) && strncmp(trim($in['dir']), '/', 1) === 0,
                'verify_tls' => Validate::bool($in['verify_tls'] ?? true),
            ];
            if ($protocol === 'sftp') {
                $old = $existing['settings'] ?? [];
                if ($existing !== null && ($old['protocol'] ?? '') === 'sftp' && ($old['host'] ?? '') === $settings['host'] && (int) ($old['port'] ?? 0) === $settings['port'] && !empty($old['known_hosts']) && !Validate::bool($in['rescan_key'] ?? false)) {
                    $settings['known_hosts'] = $old['known_hosts'];
                    $settings['fingerprints'] = $old['fingerprints'] ?? [];
                } else {
                    $keys = Ftp::scanHostKeys($settings['host'], $settings['port']);
                    $settings['known_hosts'] = $keys['known_hosts'];
                    $settings['fingerprints'] = $keys['fingerprints'];
                }
            }
            $plain = ['username' => Validate::secret($sec['username'] ?? null, 'user name', 128)];
            $auth = $protocol === 'sftp' ? Validate::enum($in['auth'] ?? 'password', ['password', 'key', 'own_key'], 'login method') : 'password';
            // A saved secret is only reused when the login method stays the same.
            $same = $existing !== null && self::ftpAuth($existing['settings'] ?? []) === $auth;
            $keep = $same ? $existing : null;
            $settings['auth'] = $auth;
            if ($auth === 'password') {
                $plain['password'] = self::secretInput($sec, 'password', 'password', $keep, $user, 256);
                $conn = new Ftp($settings, $plain['username'], $plain['password']);
            } elseif ($auth === 'key') {
                $keyId = is_string($in['key_id'] ?? null) ? $in['key_id'] : '';
                if ($keyId !== '') {
                    $new = self::pendingKey($user, $keyId);
                    $plain['private_key'] = $new['private'];
                    $settings['public_key'] = $new['public'];
                    $settings['key_fingerprint'] = $new['fingerprint'];
                } elseif ($keep !== null && isset($keep['secrets']['private_key'])) {
                    $plain['private_key'] = Factory::secret($user, $keep, 'private_key');
                    $settings['public_key'] = (string) ($keep['settings']['public_key'] ?? '');
                    $settings['key_fingerprint'] = (string) ($keep['settings']['key_fingerprint'] ?? '');
                } else {
                    throw new UserError('Please create the SSH key first.');
                }
                $conn = new Ftp($settings, $plain['username'], '', $plain['private_key']);
            } else {
                $pasted = $sec['private_key'] ?? '';
                if (is_string($pasted) && trim($pasted) !== '') {
                    $plain['private_key'] = SshKey::normalise($pasted)['private'];
                    $pass = $sec['passphrase'] ?? '';
                    if (is_string($pass) && $pass !== '') {
                        $plain['passphrase'] = Validate::secret($pass, 'passphrase', 256);
                    }
                } elseif ($keep !== null && isset($keep['secrets']['private_key'])) {
                    $plain['private_key'] = Factory::secret($user, $keep, 'private_key');
                    $pass = $sec['passphrase'] ?? '';
                    if (is_string($pass) && $pass !== '') {
                        $plain['passphrase'] = Validate::secret($pass, 'passphrase', 256);
                    } elseif (isset($keep['secrets']['passphrase'])) {
                        $plain['passphrase'] = Factory::secret($user, $keep, 'passphrase');
                    }
                } else {
                    throw new UserError('Please paste your private key.');
                }
                if (!isset($plain['passphrase']) && SshKey::isEncrypted($plain['private_key'])) {
                    throw new UserError('This key is protected by a passphrase. Please enter it.');
                }
                $conn = new Ftp($settings, $plain['username'], $plain['passphrase'] ?? '', $plain['private_key']);
            }
        }

        // Nothing is saved unless the connection really works.
        $message = $conn->test();
        unset($conn);

        $secrets = [];
        foreach ($plain as $field => $value) {
            $secrets[$field] = Factory::encrypt($user, $id, $field, $value);
        }
        $isUpdate = $existing !== null;
        $record = Store::update($user, static function (array &$doc) use ($id, $type, $label, $settings, $secrets, $isUpdate): array {
            if ($isUpdate && !isset($doc['destinations'][$id])) {
                throw new UserError('Destination not found.');
            }
            if (!$isUpdate) {
                self::checkDestLimit($doc);
            }
            $doc['destinations'][$id] = [
                'id' => $id, 'type' => $type, 'label' => $label, 'settings' => $settings, 'secrets' => $secrets,
                'created' => $doc['destinations'][$id]['created'] ?? time(), 'updated' => time(), 'status' => 'ok',
            ];
            if (($settings['auth'] ?? '') === 'key') {
                // The new key is in use now: drop it from the waiting area.
                unset($doc['pending_key']);
            }
            return $doc['destinations'][$id];
        });
        return ['destination' => self::destView($user, $record), 'message' => $message . self::scanNote($user, $id)];
    }

    /** Login method of an FTP/SFTP destination (records from before key login are password). */
    public static function ftpAuth(array $settings): string
    {
        $a = (string) ($settings['auth'] ?? 'password');
        return in_array($a, ['password', 'key', 'own_key'], true) ? $a : 'password';
    }

    /**
     * Make a new SSH key pair for SFTP key login. The private key waits (encrypted) in the
     * account's settings until the destination is saved with it, for at most a day; only the
     * public key is returned. One waiting key per account: a new one replaces the old.
     */
    private static function sftpKeygen(string $user): array
    {
        if (!in_array('sftp', Ftp::protocols(), true)) {
            throw new UserError('SFTP is not available on this server.');
        }
        $key = SshKey::generate('backup-' . $user . '-' . gmdate('Ymd'));
        $keyId = Crypto::randomId();
        Store::update($user, static function (array &$doc) use ($user, $keyId, $key): void {
            $doc['pending_key'] = [
                'id' => $keyId,
                'blob' => Crypto::encrypt($key['private'], 'gcb-pending-key|' . $user . '|' . $keyId),
                'public' => $key['public'],
                'fingerprint' => $key['fingerprint'],
                't' => time(),
            ];
        });
        return ['key_id' => $keyId, 'public_key' => $key['public'], 'fingerprint' => $key['fingerprint']];
    }

    /** @return array{private:string,public:string,fingerprint:string} */
    private static function pendingKey(string $user, string $keyId): array
    {
        $doc = Store::read($user);
        $p = $doc['pending_key'] ?? null;
        if (!is_array($p) || !is_string($p['id'] ?? null) || !hash_equals($p['id'], $keyId) || (int) ($p['t'] ?? 0) < time() - 86400) {
            throw new UserError('This SSH key has expired or was replaced. Please create a new key and add it to the server again.');
        }
        return [
            'private' => Crypto::decrypt((string) $p['blob'], 'gcb-pending-key|' . $user . '|' . $keyId),
            'public' => (string) $p['public'],
            'fingerprint' => (string) $p['fingerprint'],
        ];
    }

    /** Index the backups already in a storage that was just added (e.g. the same one again after a disaster). */
    private static function scanNote(string $user, string $destId): string
    {
        try {
            $n = count(Catalog::scan($user, $destId));
        } catch (\Throwable $e) {
            Log::warn("catalog after save $user/$destId: " . $e->getMessage());
            return '';
        }
        return $n > 0 ? " Found $n existing backup" . ($n === 1 ? '' : 's') . ' of this account here: see the Restore tab.' : '';
    }

    private static function secretInput(array $sec, string $field, string $label, ?array $existing, string $user, int $max): string
    {
        $v = $sec[$field] ?? null;
        if (is_string($v) && $v !== '') {
            return Validate::secret($v, $label, $max);
        }
        if ($existing !== null && isset($existing['secrets'][$field])) {
            return Factory::secret($user, $existing, $field);
        }
        throw new UserError("Please enter the $label.");
    }

    private static function checkDestLimit(array $doc): void
    {
        $max = Config::int('max_destinations');
        if (count($doc['destinations']) >= $max) {
            throw new UserError("You can save up to $max storage destinations.");
        }
    }

    private static function destSpeedTest(string $user, array $p): array
    {
        $id = Validate::id($p['id'] ?? null, 'destination');
        $d = Store::read($user)['destinations'][$id] ?? null;
        if (!is_array($d)) {
            throw new UserError('Destination not found.');
        }
        $wait = (int) ($d['speed']['tested'] ?? 0) + SpeedTest::INTERVAL - time();
        if ($wait > 0) {
            throw new UserError('The speed test for this storage can run again in ' . (int) ceil($wait / 60) . ' minute' . ($wait > 60 ? 's' : '') . '.');
        }
        // One test at a time per account (each one uploads and downloads a file).
        $lock = Fs::lockHandle('speedtest-' . $user);
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new UserError('A speed test is already running. Please wait for it to finish.');
        }
        try {
            $r = SpeedTest::run($user, Factory::build($user, $d));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        Store::update($user, static function (array &$doc) use ($id, $r): void {
            if (isset($doc['destinations'][$id])) {
                $doc['destinations'][$id]['speed'] = ['up' => $r['up'], 'down' => $r['down'], 'tested' => time()];
            }
        });
        return ['message' => 'Speed test finished: download ' . self::mbpsText($r['down']) . ', upload ' . self::mbpsText($r['up']) . '.'];
    }

    private static function mbpsText(float $v): string
    {
        return number_format($v, 2) . ' Mbps';
    }

    /** Sizes with two decimals, as hosting panels show disk space (183.41 GB). */
    private static function size2(int $bytes): string
    {
        $u = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $v = (float) max(0, $bytes);
        $i = 0;
        while ($v >= 1024 && $i < 5) {
            $v /= 1024;
            $i++;
        }
        return ($i === 0 ? (string) (int) $v : number_format($v, 2)) . ' ' . $u[$i];
    }

    private static function destTest(string $user, array $p): array
    {
        $id = Validate::id($p['id'] ?? null, 'destination');
        $d = Store::read($user)['destinations'][$id] ?? null;
        if (!is_array($d)) {
            throw new UserError('Destination not found.');
        }
        try {
            $message = Factory::build($user, $d)->test();
            $status = 'ok';
        } catch (ReauthRequired $e) {
            $status = 'reconnect';
            $message = $e->getMessage();
        } catch (UserError $e) {
            $status = 'error';
            $message = $e->getMessage();
        }
        Store::update($user, static function (array &$doc) use ($id, $status): void {
            if (isset($doc['destinations'][$id])) {
                $doc['destinations'][$id]['status'] = $status;
            }
        });
        return ['ok' => $status === 'ok', 'message' => $message];
    }

    private static function destDelete(string $user, array $p): array
    {
        $id = Validate::id($p['id'] ?? null, 'destination');
        Store::update($user, static function (array &$doc) use ($id): void {
            if (!isset($doc['destinations'][$id])) {
                throw new UserError('Destination not found.');
            }
            foreach ($doc['jobs'] as $j) {
                if ($j['destination_id'] === $id) {
                    throw new UserError('This destination is used by the backup job "' . $j['label'] . '". Delete or change that job first.');
                }
            }
            unset($doc['destinations'][$id], $doc['catalog'][$id], $doc['marks'][$id]);
        });
        return ['message' => 'Destination deleted. Its saved login has been erased from this server. Backups already uploaded stay in your storage.'];
    }

    // ---------------------------------------------------------------- Google / Microsoft sign-in

    private static function oauthStart(string $user, array $p): array
    {
        $provider = Validate::enum($p['provider'] ?? null, ['gdrive', 'onedrive'], 'storage provider');
        $reconnect = Validate::optionalId($p['reconnect'] ?? null, 'destination');
        $doc = Store::read($user);
        if ($reconnect !== null) {
            $d = $doc['destinations'][$reconnect] ?? null;
            if (!is_array($d) || $d['type'] !== $provider) {
                throw new UserError('Destination not found.');
            }
            $meta = ['label' => $d['label'], 'folder' => $d['settings']['folder'] ?? 'Gryphon Backup', 'reconnect' => $reconnect];
        } else {
            self::checkDestLimit($doc);
            $meta = ['label' => Validate::label($p['label'] ?? null), 'folder' => Validate::folderName($p['folder'] ?? ''), 'reconnect' => null];
        }
        return OAuth::start($user, $provider, $meta);
    }

    private static function oauthPoll(string $user, array $p): array
    {
        $r = OAuth::poll($user, $p['state'] ?? null);
        if ($r['status'] !== 'done') {
            return ['status' => 'pending'];
        }
        $meta = $r['meta'];
        $provider = $r['provider'];
        $refresh = $r['refresh_token'];
        $account = $r['account'];
        $record = Store::update($user, static function (array &$doc) use ($meta, $provider, $refresh, $account, $user): array {
            $id = $meta['reconnect'] ?? null;
            if (is_string($id) && $id !== '') {
                if (!isset($doc['destinations'][$id]) || $doc['destinations'][$id]['type'] !== $provider) {
                    throw new UserError('The destination to reconnect was deleted.');
                }
            } else {
                self::checkDestLimit($doc);
                $id = Crypto::randomId();
                $doc['destinations'][$id] = [
                    'id' => $id, 'type' => $provider, 'label' => (string) $meta['label'],
                    'settings' => ['folder' => (string) $meta['folder'], 'folder_id' => ''],
                    'created' => time(),
                ];
            }
            $doc['destinations'][$id]['secrets'] = ['refresh_token' => Factory::encrypt($user, $id, 'refresh_token', $refresh)];
            $doc['destinations'][$id]['account'] = $account;
            $doc['destinations'][$id]['status'] = 'ok';
            $doc['destinations'][$id]['updated'] = time();
            return $doc['destinations'][$id];
        });
        $ok = true;
        try {
            $message = Factory::build($user, $record)->test();
        } catch (UserError $e) {
            $ok = false;
            $message = 'Connected, but the first check failed: ' . $e->getMessage();
        }
        $record = Store::read($user)['destinations'][$record['id']] ?? $record;
        return ['status' => 'done', 'ok' => $ok, 'destination' => self::destView($user, $record), 'message' => $message . self::scanNote($user, (string) $record['id'])];
    }

    // ---------------------------------------------------------------- jobs

    private static function jobSave(string $user, array $p): array
    {
        $id = Validate::optionalId($p['id'] ?? null, 'job');
        $label = Validate::label($p['label'] ?? null);
        $destId = Validate::id($p['destination_id'] ?? null, 'destination');
        $type = Validate::enum($p['backup_type'] ?? null, Backup::TYPES, 'backup type');
        $freq = Validate::enum($p['frequency'] ?? null, Schedule::FREQUENCIES, 'frequency');
        $hour = Validate::int($p['hour'] ?? null, 0, 23, 'hour');
        $weekday = $freq === 'weekly' ? Validate::int($p['weekday'] ?? null, 0, 6, 'weekday') : 0;
        $monthday = $freq === 'monthly' ? Validate::int($p['monthday'] ?? null, 1, 28, 'day of the month') : 1;
        $retention = Validate::int($p['retention'] ?? null, 1, max(1, Config::int('max_retention')), 'number of backups to keep');
        $enabled = Validate::bool($p['enabled'] ?? true);
        $notify = Validate::enum($p['notify'] ?? 'failure', ['failure', 'always', 'never'], 'e-mail setting');
        $incremental = in_array($type, Backup::INCREMENTAL_TYPES, true) && Validate::bool($p['incremental'] ?? false);
        $fullEvery = $incremental ? Validate::int($p['full_every'] ?? 7, 2, 60, 'days between full backups') : 7;

        $job = Store::update($user, static function (array &$doc) use ($id, $label, $destId, $type, $freq, $hour, $weekday, $monthday, $retention, $enabled, $notify, $incremental, $fullEvery): array {
            if (!isset($doc['destinations'][$destId])) {
                throw new UserError('Please choose a saved storage destination.');
            }
            if ($id !== null && !isset($doc['jobs'][$id])) {
                throw new UserError('Backup job not found.');
            }
            if ($id === null) {
                $max = Config::int('max_jobs');
                if (count($doc['jobs']) >= $max) {
                    throw new UserError("You can have up to $max backup jobs.");
                }
                $id = Crypto::randomId();
            }
            $old = $doc['jobs'][$id] ?? [];
            // A random minute per job spreads the load; it stays the same when the job is edited.
            $minute = (int) ($old['schedule']['minute'] ?? random_int(0, 59));
            $schedule = ['frequency' => $freq, 'hour' => $hour, 'minute' => $minute, 'weekday' => $weekday, 'monthday' => $monthday];
            $doc['jobs'][$id] = [
                'id' => $id, 'label' => $label, 'destination_id' => $destId, 'backup_type' => $type,
                'schedule' => $schedule, 'retention' => $retention, 'enabled' => $enabled, 'notify' => $notify,
                'incremental' => $incremental, 'full_every' => $fullEvery,
                // The runner checks on every run whether this chain still fits the job.
                'chain' => is_array($old['chain'] ?? null) ? $old['chain'] : null,
                'next_run' => $enabled ? Schedule::next($schedule, time()) : null,
                'created' => $old['created'] ?? time(), 'updated' => time(),
                'state' => $old['state'] ?? null, 'queued_at' => $old['queued_at'] ?? null,
                'uploads' => is_array($old['uploads'] ?? null) ? $old['uploads'] : [],
                'last_run' => $old['last_run'] ?? null, 'last_status' => $old['last_status'] ?? null, 'last_message' => $old['last_message'] ?? null,
            ];
            return $doc['jobs'][$id];
        });
        $doc = Store::read($user);
        return ['job' => self::jobView($user, $job, $doc), 'message' => 'Backup job saved.'];
    }

    private static function jobDelete(string $user, array $p): array
    {
        $id = Validate::id($p['id'] ?? null, 'job');
        if (Runner::isRunning($user, $id)) {
            throw new UserError('This job is running now. Please wait until it finishes.');
        }
        $snap = Store::update($user, static function (array &$doc) use ($id): string {
            if (!isset($doc['jobs'][$id])) {
                throw new UserError('Backup job not found.');
            }
            $snap = (string) ($doc['jobs'][$id]['chain']['snap'] ?? '');
            unset($doc['jobs'][$id]);
            return $snap;
        });
        Queue::cancel($user, 'backup', $id);
        if ($snap !== '') {
            Backup::dropSnapshot($user, $snap);
        }
        return ['message' => 'Backup job deleted. Backups already uploaded stay in your storage.'];
    }

    private static function jobRun(string $user, array $p): array
    {
        $id = Validate::id($p['id'] ?? null, 'job');
        if (Runner::isRunning($user, $id)) {
            throw new UserError('This job is already running.');
        }
        if (Queue::has($user, 'backup', $id)) {
            throw new UserError('This job is already waiting to start.');
        }
        $limit = Config::int('manual_runs_per_day');
        Store::update($user, static function (array &$doc) use ($id, $limit, $user): void {
            if (!isset($doc['jobs'][$id])) {
                throw new UserError('Backup job not found.');
            }
            $recent = array_values(array_filter($doc['manual_runs'], static fn ($t) => is_int($t) && $t > time() - 86400));
            if (count($recent) >= $limit) {
                throw new UserError("You can start up to $limit backups by hand per day. Scheduled backups still run as normal.");
            }
            // Added while the account's settings are locked, so two clicks cannot both count.
            if (!Queue::add($user, 'backup', $id, true)) {
                throw new UserError('This job is already waiting to start.');
            }
            $recent[] = time();
            $doc['manual_runs'] = $recent;
        });
        Queue::kick();
        return ['message' => self::queuedText($user, 'backup', $id, 'Backup')];
    }

    // ---------------------------------------------------------------- restore

    private static function backupsList(string $user, array $p): array
    {
        $id = Validate::id($p['dest_id'] ?? null, 'destination');
        $doc = Store::read($user);
        if (!isset($doc['destinations'][$id])) {
            throw new UserError('Destination not found.');
        }
        $error = '';
        $cached = $doc['catalog'][$id] ?? null;
        if (Validate::bool($p['refresh'] ?? true) || !is_array($cached)) {
            try {
                Catalog::scan($user, $id);
            } catch (ReauthRequired $e) {
                $error = $e->getMessage();
            } catch (UserError $e) {
                $error = $e->getMessage();
            }
        }
        $doc = Store::read($user);
        $cat = $doc['catalog'][$id] ?? ['files' => [], 'scanned' => 0, 'error' => ''];
        $marks = is_array($doc['marks'][$id] ?? null) ? $doc['marks'][$id] : [];
        $files = [];
        foreach ((array) ($cat['files'] ?? []) as $f) {
            $m = $marks[$f['name']] ?? [];
            $files[] = [
                'note' => (string) ($m['note'] ?? ''),
                'locked' => !empty($m['locked']),
                'id' => $f['id'], 'name' => $f['name'], 'type' => $f['type'],
                'type_text' => (Backup::LABELS[$f['type']] ?? $f['type']) . (($f['seq'] ?? 0) > 0 ? ' (changes #' . $f['seq'] . ')' : ''),
                'incremental' => ($f['seq'] ?? 0) > 0,
                'parts' => ($f['seq'] ?? 0) + 1,
                'base_text' => ($f['base'] ?? null) !== null ? self::when((int) $f['base']) : '',
                'time_text' => self::when((int) $f['t']),
                'size_text' => is_int($f['size'] ?? null) ? Runner::human($f['size']) : '',
            ];
        }
        return [
            'files' => $files,
            'scanned_text' => self::when((int) ($cat['scanned'] ?? 0)),
            'error' => $error !== '' ? $error : (string) ($cat['error'] ?? ''),
        ];
    }

    private static function restoreStart(string $user, array $p): array
    {
        $destId = Validate::id($p['dest_id'] ?? null, 'destination');
        $fileId = $p['file_id'] ?? null;
        if (!is_string($fileId) || $fileId === '' || strlen($fileId) > 1024) {
            throw new UserError('Please choose a backup.');
        }
        $mode = Validate::enum($p['mode'] ?? null, ['restore', 'download'], 'restore type');
        $target = Validate::enum($p['target'] ?? 'new', Restore::TARGETS, 'restore location');
        $files = Validate::bool($p['files'] ?? false);
        $databases = Validate::bool($p['databases'] ?? false);
        if (!isset(Store::read($user)['destinations'][$destId])) {
            throw new UserError('Destination not found.');
        }
        if (Restore::isRunning($user)) {
            throw new UserError('A restore is already running. Please wait until it finishes.');
        }
        foreach (Store::read($user)['jobs'] as $j) {
            if (Runner::isRunning($user, (string) $j['id'])) {
                throw new UserError('A backup is running now. Please start the restore when it has finished.');
            }
        }
        // Only a file that is really in the storage now, and named like this account's backup.
        $file = Catalog::find($user, $destId, $fileId);
        if ($file === null) {
            throw new UserError('This backup is no longer in the storage. The list has been refreshed.');
        }
        if ($mode === 'restore') {
            if ($file['type'] === 'homedir') {
                $databases = false;
                $files = true;
            } elseif ($file['type'] === 'databases') {
                $files = false;
                $databases = true;
            }
            if (!$files && !$databases) {
                throw new UserError('Please choose what to restore.');
            }
            if (($databases || $target === 'original') && !Validate::bool($p['confirm'] ?? false)) {
                throw new UserError('Please confirm that existing files or databases may be replaced.');
            }
        }
        $id = Crypto::randomId();
        $limit = Config::int('restores_per_day');
        Store::update($user, static function (array &$doc) use ($id, $destId, $file, $mode, $target, $files, $databases, $limit, $user): void {
            if (Queue::has($user, 'restore')) {
                throw new UserError('A restore is already waiting to start.');
            }
            $recent = array_values(array_filter($doc['restore_runs'], static fn ($t) => is_int($t) && $t > time() - 86400));
            if (count($recent) >= $limit) {
                throw new UserError("You can start up to $limit restores per day.");
            }
            $recent[] = time();
            $doc['restore_runs'] = $recent;
            $doc['restore'] = [
                'id' => $id, 'dest_id' => $destId, 'file_id' => $file['id'], 'name' => $file['name'], 'type' => $file['type'],
                'mode' => $mode, 'target' => $target, 'files' => $files, 'databases' => $databases,
                'state' => 'queued', 'queued_at' => time(),
            ];
            Queue::add($user, 'restore', $id, true);
        });
        Queue::kick();
        return [
            'id' => $id,
            'message' => self::queuedText($user, 'restore', $id, $mode === 'download' ? 'Copy to your home folder' : 'Restore'),
        ];
    }

    /** "Backup started" or "Backup is waiting in line: N tasks ahead". */
    private static function queuedText(string $user, string $kind, string $ref, string $what): string
    {
        $pos = Queue::position($user, $kind, $ref);
        $long = ' It can take from a few minutes to a few hours, depending on the size.';
        if ($pos === null || $pos['running'] || $pos['ahead'] === 0) {
            return "$what started." . $long;
        }
        $n = $pos['ahead'];
        return "$what is waiting in line: the server runs a few backups and restores at a time to stay fast for every website, and $n " . ($n === 1 ? 'task is' : 'tasks are') . ' ahead of yours. It starts by itself.';
    }

    // ---------------------------------------------------------------- queue

    private static function queueCancel(string $user, array $p): array
    {
        $kind = Validate::enum($p['kind'] ?? null, Queue::KINDS, 'task');
        if ($kind === 'backup') {
            $ref = Validate::id($p['id'] ?? null, 'job');
        } else {
            $ref = Validate::id($p['id'] ?? null, 'restore');
            $cur = Store::read($user)['restore'];
            if (!is_array($cur) || ($cur['id'] ?? '') !== $ref) {
                throw new UserError('This restore is not waiting any more.');
            }
        }
        if (!Queue::cancel($user, $kind, $ref)) {
            throw new UserError($kind === 'backup' ? 'This backup has already started (or finished), so it can no longer be cancelled.' : 'This restore has already started (or finished), so it can no longer be cancelled.');
        }
        if ($kind === 'restore') {
            Store::update($user, static function (array &$doc) use ($ref): void {
                if (is_array($doc['restore']) && ($doc['restore']['id'] ?? '') === $ref) {
                    $doc['restore']['state'] = '';
                    $doc['restore']['status'] = 'cancelled';
                    $doc['restore']['message'] = 'Cancelled before it started. Nothing was changed.';
                    $doc['restore']['finished'] = time();
                    // A cancelled restore does not count towards the daily limit.
                    array_pop($doc['restore_runs']);
                }
            });
            return ['message' => 'Restore cancelled. Nothing was changed.'];
        }
        return ['message' => 'Backup cancelled. It will run again at its next scheduled time.'];
    }

    // ---------------------------------------------------------------- notes and locks

    public const NOTE_MAX = 300;

    /**
     * Note and lock of one backup in the Restore tab. A locked backup is never deleted by a job's
     * retention (and does not count towards "keep the last N"). Only the customer sets these.
     */
    private static function backupMark(string $user, array $p): array
    {
        $destId = Validate::id($p['dest_id'] ?? null, 'destination');
        $fileId = $p['file_id'] ?? null;
        if (!is_string($fileId) || $fileId === '' || strlen($fileId) > 1024) {
            throw new UserError('Please choose a backup.');
        }
        $note = null;
        if (array_key_exists('note', $p)) {
            $note = $p['note'];
            if (!is_string($note) || !preg_match('//u', $note)) {
                throw new UserError('The note contains characters that cannot be saved.');
            }
            // One line of plain text: control characters (and newlines) become spaces.
            $note = trim((string) preg_replace('/[\x00-\x1F\x7F\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $note));
            if (preg_match_all('/./su', $note) > self::NOTE_MAX) {
                throw new UserError('Please keep the note under ' . self::NOTE_MAX . ' characters.');
            }
        }
        $locked = array_key_exists('locked', $p) ? Validate::bool($p['locked']) : null;
        if ($note === null && $locked === null) {
            throw new UserError('Nothing to change.');
        }
        $mark = Store::update($user, static function (array &$doc) use ($destId, $fileId, $note, $locked): array {
            if (!isset($doc['destinations'][$destId])) {
                throw new UserError('Destination not found.');
            }
            // Only a backup on the (last read) list of this storage.
            $name = null;
            foreach ((array) ($doc['catalog'][$destId]['files'] ?? []) as $f) {
                if (($f['id'] ?? null) === $fileId) {
                    $name = (string) $f['name'];
                }
            }
            if ($name === null) {
                throw new UserError('This backup is no longer in the storage. Please refresh the list.');
            }
            $m = is_array($doc['marks'][$destId][$name] ?? null) ? $doc['marks'][$destId][$name] : ['note' => '', 'locked' => false];
            if ($note !== null) {
                $m['note'] = $note;
            }
            if ($locked !== null) {
                $m['locked'] = $locked;
            }
            if ($m['note'] === '' && !$m['locked']) {
                unset($doc['marks'][$destId][$name]);
            } else {
                $m['t'] = time();
                $doc['marks'][$destId][$name] = $m;
            }
            return $m;
        });
        if ($locked === true) {
            $msg = 'Backup locked. It will not be deleted when old backups are cleaned up.';
        } elseif ($locked === false) {
            $msg = 'Backup unlocked. It can be removed again when old backups are cleaned up.';
        } else {
            $msg = $mark['note'] === '' ? 'Note removed.' : 'Note saved.';
        }
        return ['message' => $msg, 'note' => (string) $mark['note'], 'locked' => (bool) $mark['locked']];
    }

    // ---------------------------------------------------------------- exclusions

    private static function exclusionsView(array $doc): array
    {
        $limit = Config::int('mail_skip_bytes');
        $usage = is_array($doc['mail_usage'] ?? null) ? $doc['mail_usage'] : null;
        $bytes = $usage !== null ? (int) ($usage['bytes'] ?? 0) : null;
        return [
            'admin' => Exclude::adminPatterns(),
            'mine' => Exclude::customerPatterns($doc),
            'max' => Exclude::CUSTOMER_MAX,
            'mail_limit_text' => $limit > 0 ? Runner::human($limit) : '',
            'archive_limit_text' => Config::int('archive_skip_bytes') > 0 ? Runner::human(Config::int('archive_skip_bytes')) : '',
            'mail_usage_text' => $bytes !== null ? Runner::human($bytes) : '',
            'mail_checked_text' => $usage !== null ? self::when((int) ($usage['t'] ?? 0)) : '',
            'mail_over' => $bytes !== null && $limit > 0 && $bytes > $limit,
        ];
    }

    /** The customer's own exclusions (added to the admin's list, never replacing it). */
    private static function excludesSave(string $user, array $p): array
    {
        $in = $p['patterns'] ?? [];
        if (is_string($in)) {
            $in = preg_split('/\r\n|\r|\n/', $in) ?: [];
        }
        if (!is_array($in)) {
            throw new UserError('Invalid list of exclusions.');
        }
        $list = [];
        foreach ($in as $line) {
            if (is_string($line) && trim($line) === '') {
                continue;
            }
            $list[] = Exclude::validate($line);
        }
        $list = array_values(array_unique($list));
        if (count($list) > Exclude::CUSTOMER_MAX) {
            throw new UserError('You can add up to ' . Exclude::CUSTOMER_MAX . ' exclusions.');
        }
        Store::update($user, static function (array &$doc) use ($list): void {
            $doc['excludes'] = $list;
        });
        $n = count($list);
        return ['message' => $n ? "Saved. $n exclusion" . ($n === 1 ? '' : 's') . ' of your own will be left out of the next backups.' : 'Saved. Only the standard exclusions apply.', 'mine' => $list];
    }
}

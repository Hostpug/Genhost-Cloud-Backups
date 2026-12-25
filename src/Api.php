<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

use GenHost\CloudBackup\Dest\Ftp;
use GenHost\CloudBackup\Dest\S3;

/**
 * Requests from the cPanel page. The account name comes from cPanel's AdminBin layer (the
 * logged-in user), never from the request, so one customer can never reach another's data.
 * Secrets are write-only: no action ever returns a password, key or token.
 */
final class Api
{
    public const ACTIONS = ['status', 'dest_save', 'dest_test', 'dest_delete', 'oauth_start', 'oauth_poll', 'job_save', 'job_delete', 'job_run'];

    public static function handle(string $user, string $action, array $p): array
    {
        Validate::username($user);
        if (!Sys::userExists($user)) {
            throw new UserError('Unknown account.');
        }
        if (!Sys::hasFeature($user)) {
            throw new UserError('Cloud Backups is not included in your hosting plan.');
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
        }
        throw new UserError('Unknown action.');
    }

    // ---------------------------------------------------------------- status

    private static function status(string $user): array
    {
        $doc = Store::read($user);
        $dests = [];
        foreach ($doc['destinations'] as $d) {
            $dests[] = self::destView($user, $d);
        }
        $jobs = [];
        foreach ($doc['jobs'] as $j) {
            $jobs[] = self::jobView($user, $j, $doc);
        }
        $history = [];
        foreach (array_slice($doc['history'], 0, 30) as $h) {
            $history[] = $h + ['started_text' => self::when((int) ($h['started'] ?? 0)), 'size_text' => !empty($h['size']) ? Runner::human((int) $h['size']) : ''];
        }
        return [
            'capabilities' => [
                'gdrive' => OAuth::ready('gdrive'),
                'onedrive' => OAuth::ready('onedrive'),
                'ftp_protocols' => Ftp::protocols(),
                'storage_classes' => S3::STORAGE_CLASSES,
                'backup_types' => Backup::LABELS,
            ],
            'limits' => [
                'max_destinations' => Config::int('max_destinations'),
                'max_jobs' => Config::int('max_jobs'),
                'max_retention' => Config::int('max_retention'),
                'manual_runs_per_day' => Config::int('manual_runs_per_day'),
            ],
            'brand' => Config::str('brand'),
            'timezone' => date_default_timezone_get(),
            'server_time' => date('d M Y, H:i'),
            'destinations' => $dests,
            'jobs' => $jobs,
            'history' => $history,
        ];
    }

    private static function when(int $ts): string
    {
        return $ts > 0 ? date('d M Y, H:i', $ts) : '';
    }

    private static function destView(string $user, array $d): array
    {
        $s = is_array($d['settings'] ?? null) ? $d['settings'] : [];
        $v = [
            'id' => $d['id'],
            'type' => $d['type'],
            'label' => $d['label'],
            'status' => $d['status'] ?? 'ok',
            'created_text' => self::when((int) ($d['created'] ?? 0)),
        ];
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
                case 'ftp':
                    $v['settings'] = [
                        'protocol' => $s['protocol'] ?? '', 'host' => $s['host'] ?? '', 'port' => $s['port'] ?? 21,
                        'dir' => (!empty($s['dir_abs']) && ($s['dir'] ?? '') !== '' ? '/' : '') . ($s['dir'] ?? ''), 'verify_tls' => !empty($s['verify_tls']),
                        'username' => Factory::secret($user, $d, 'username'),
                    ];
                    $v['fingerprints'] = $s['fingerprints'] ?? [];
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
        $due = !empty($j['enabled']) && (int) ($j['next_run'] ?? 0) > 0 && (int) $j['next_run'] <= time();
        $queued = !$running && ($due || (($j['state'] ?? null) === 'queued' && (int) ($j['queued_at'] ?? 0) > time() - 900));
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
            'enabled' => !empty($j['enabled']),
            'notify' => $j['notify'] ?? 'failure',
            'state' => $running ? 'running' : ($queued ? 'queued' : ''),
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
        $type = Validate::enum($p['type'] ?? null, ['s3', 'ftp'], 'destination type');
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
            $plain = [
                'username' => Validate::secret($sec['username'] ?? null, 'user name', 128),
                'password' => self::secretInput($sec, 'password', 'password', $existing, $user, 256),
            ];
            $conn = new Ftp($settings, $plain['username'], $plain['password']);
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
            return $doc['destinations'][$id];
        });
        return ['destination' => self::destView($user, $record), 'message' => $message];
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
            unset($doc['destinations'][$id]);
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
            $meta = ['label' => $d['label'], 'folder' => $d['settings']['folder'] ?? 'GenHost Backups', 'reconnect' => $reconnect];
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
        try {
            $message = Factory::build($user, $record)->test();
        } catch (UserError $e) {
            $message = 'Connected, but the first check failed: ' . $e->getMessage();
        }
        $record = Store::read($user)['destinations'][$record['id']] ?? $record;
        return ['status' => 'done', 'destination' => self::destView($user, $record), 'message' => $message];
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

        $job = Store::update($user, static function (array &$doc) use ($id, $label, $destId, $type, $freq, $hour, $weekday, $monthday, $retention, $enabled, $notify): array {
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
        Store::update($user, static function (array &$doc) use ($id): void {
            if (!isset($doc['jobs'][$id])) {
                throw new UserError('Backup job not found.');
            }
            unset($doc['jobs'][$id]);
        });
        return ['message' => 'Backup job deleted. Backups already uploaded stay in your storage.'];
    }

    private static function jobRun(string $user, array $p): array
    {
        $id = Validate::id($p['id'] ?? null, 'job');
        if (Runner::isRunning($user, $id)) {
            throw new UserError('This job is already running.');
        }
        $limit = Config::int('manual_runs_per_day');
        Store::update($user, static function (array &$doc) use ($id, $limit): void {
            if (!isset($doc['jobs'][$id])) {
                throw new UserError('Backup job not found.');
            }
            $job = $doc['jobs'][$id];
            if (($job['state'] ?? null) === 'queued' && (int) ($job['queued_at'] ?? 0) > time() - 900) {
                throw new UserError('This job is already waiting to start.');
            }
            $recent = array_values(array_filter($doc['manual_runs'], static fn ($t) => is_int($t) && $t > time() - 86400));
            if (count($recent) >= $limit) {
                throw new UserError("You can start up to $limit backups by hand per day. Scheduled backups still run as normal.");
            }
            $recent[] = time();
            $doc['manual_runs'] = $recent;
            $doc['jobs'][$id]['state'] = 'queued';
            $doc['jobs'][$id]['queued_at'] = time();
        });
        Sys::spawn([PHP_BINARY, Engine::path(), 'run', $user, $id, 'manual']);
        return ['message' => 'Backup started. It can take from a few minutes to a few hours, depending on the size of your account.'];
    }
}

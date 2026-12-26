<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/**
 * The server's license. It is activated once (engine.php license, from the installer): the license
 * service checks the key with WHMCS for this server's IP and gives the server its own id and secret,
 * kept in /etc/gryphon-backup/license.json (root, 0600). Every later request to the service is signed
 * with that secret.
 *
 * The status is asked again every minute (a light cron line does it, so the cPanel page rarely waits). The
 * service answers from its own record, which WHMCS updates at once through a hook (suspend, unsuspend,
 * terminate, reissue) and which it re-checks with WHMCS every hour.
 * While it is not Active, everything stops: no backups, restores or storage changes. If the service
 * cannot be reached, the last Active answer counts for 7 days.
 *
 * The Google and Microsoft client secrets live only on the license service: it turns sign-in codes and
 * refresh tokens into access tokens, and refuses to while the license is not active.
 */
final class License
{
    private const RECHECK = 60;      // a light cron line asks every minute (engine.php license-tick)
    private const RETRY = 60;
    private const GRACE = 7 * 86400;
    private const STATUSES = ['Active', 'Suspended', 'Expired', 'Invalid', 'Missing', 'Unverified'];

    /** The last status, reused for a minute (workers run for hours, so never longer). */
    private static ?array $memo = null;
    private static int $memoAt = 0;

    public static function file(): string
    {
        return Paths::etc() . '/license.json';
    }

    private static function cacheFile(): string
    {
        return Paths::data() . '/license-status.json';
    }

    public static function relayUrl(): string
    {
        $url = rtrim(Config::str('relay_url'), '/');
        $ok = strncmp($url, 'https://', 8) === 0 || (Net::testMode() && strncmp($url, 'http://', 7) === 0);
        if (!$ok || !preg_match('#^https?://[A-Za-z0-9.:\[\]-]+(/[A-Za-z0-9._~/-]*)?$#D', $url)) {
            throw new \RuntimeException('relay_url in config.json must be an https:// address.');
        }
        return $url;
    }

    /** @return array{key:string,server_id:string,server_secret:string}|null */
    public static function credentials(): ?array
    {
        $file = self::file();
        $raw = Fs::read($file);
        if ($raw === null) {
            return null;
        }
        if (Sys::isRoot()) {
            $st = stat($file);
            if ($st['uid'] !== 0 || ($st['mode'] & 0077) !== 0) {
                throw new \RuntimeException("$file must be owned by root with mode 0600.");
            }
        }
        $j = json_decode($raw, true);
        if (!is_array($j) || !preg_match('/^[a-f0-9]{32}$/D', (string) ($j['server_id'] ?? '')) || !preg_match('/^[a-f0-9]{64}$/D', (string) ($j['server_secret'] ?? ''))) {
            return null;
        }
        Log::addSecret($j['server_secret']);
        return ['key' => (string) ($j['key'] ?? ''), 'server_id' => $j['server_id'], 'server_secret' => $j['server_secret']];
    }

    /** Activate (or move) the license on this server. Returns the new status, or throws with the reason. */
    public static function activate(string $key): array
    {
        $key = trim($key);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{5,63}$/D', $key)) {
            throw new UserError('That does not look like a license key.');
        }
        $r = Net::http('POST', self::relayUrl() . '/register.php', [
            'Content-Type: application/json',
            'Accept: application/json',
        ], json_encode(['license_key' => $key, 'hostname' => (string) gethostname(), 'version' => VERSION]), ['timeout' => 45, 'max_body' => 65536, 'ipv4' => true]);
        $j = json_decode($r['body'], true);
        if ($r['status'] !== 200 || !is_array($j) || empty($j['ok'])) {
            $status = is_array($j) ? self::cleanStatus((string) ($j['status'] ?? '')) : '';
            $msg = is_array($j) ? self::cleanText((string) ($j['message'] ?? '')) : '';
            $what = match ($status) {
                'Suspended' => 'The license is suspended.',
                'Expired' => 'The license has expired or was cancelled.',
                'Invalid' => 'The license key is not valid for this server.',
                default => $r['status'] === 429 ? 'Too many attempts.' : 'The license could not be activated (HTTP ' . $r['status'] . ').',
            };
            throw new UserError(trim($what . ($msg !== '' ? " ($msg)" : '')));
        }
        if (!preg_match('/^[a-f0-9]{32}$/D', (string) ($j['server_id'] ?? '')) || !preg_match('/^[a-f0-9]{64}$/D', (string) ($j['server_secret'] ?? ''))) {
            throw new UserError('The license service gave an unexpected answer.');
        }
        Log::addSecret($j['server_secret']);
        Fs::ensureDir(Paths::etc());
        Fs::writeAtomic(self::file(), json_encode([
            'key' => $key,
            'server_id' => $j['server_id'],
            'server_secret' => $j['server_secret'],
            'activated' => time(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", 0600);
        @unlink(self::cacheFile());
        self::$memo = null;
        Log::info('License activated on this server.');
        return self::status(true);
    }

    /**
     * A signed request to the license service. Returns [HTTP status, JSON answer].
     * Throws NetError / RetryableError when the service cannot be reached or is busy.
     */
    public static function call(string $action, array $data = []): array
    {
        $c = self::credentials();
        if ($c === null) {
            throw new LicenseError(self::customerMessage('Missing'));
        }
        $body = (string) json_encode(['action' => $action] + $data, JSON_UNESCAPED_SLASHES);
        $ts = (string) time();
        $sig = hash_hmac('sha256', "gcb-api|{$c['server_id']}|$ts|" . $body, $c['server_secret']);
        $r = Net::http('POST', self::relayUrl() . '/api.php', [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-GCB-Server: ' . $c['server_id'],
            'X-GCB-Time: ' . $ts,
            'X-GCB-Signature: ' . $sig,
        ], $body, ['timeout' => $action === 'status' ? 10 : 30, 'max_body' => 262144, 'ipv4' => true]);
        $j = json_decode($r['body'], true);
        if (!is_array($j)) {
            if ($r['status'] >= 500 || $r['status'] === 429 || $r['status'] === 0) {
                throw new RetryableError('The sign-in service is busy.');
            }
            throw new NetError('The sign-in service gave an unexpected answer (HTTP ' . $r['status'] . ').');
        }
        return [$r['status'], $j];
    }

    /** The sign-in state for a new Google / Microsoft sign-in: <server id>.<nonce>.<signature>. */
    public static function newState(): string
    {
        $c = self::credentials();
        if ($c === null) {
            throw new LicenseError(self::customerMessage('Missing'));
        }
        $nonce = Crypto::b64u(random_bytes(32));
        return $c['server_id'] . '.' . $nonce . '.' . Crypto::b64u(substr(hash_hmac('sha256', 'gcb-state|' . $c['server_id'] . '|' . $nonce, $c['server_secret'], true), 0, 16));
    }

    /**
     * The current status: ['active' => bool, 'status' => Active|Suspended|Expired|Invalid|Missing|Unverified,
     * 'message' => text for cPanel users, 'detail' => text for the admin, 'verified' => time, ...].
     */
    public static function status(bool $force = false): array
    {
        if (!$force && self::$memo !== null && time() - self::$memoAt < 60) {
            return self::$memo;
        }
        self::$memoAt = time();
        $c = self::credentials();
        if ($c === null) {
            return self::$memo = self::view(['status' => 'Missing']);
        }
        $now = time();
        $cache = self::readCache();
        $stale = static fn (array $x): bool => ($x['sid'] ?? '') !== $c['server_id'] || $now - (int) ($x['checked'] ?? 0) >= self::RECHECK;
        if ($force || $stale($cache)) {
            $lock = Fs::lockHandle('license');
            // A page load does not wait while cron (or another page) is already asking.
            if (flock($lock, $force ? LOCK_EX : LOCK_EX | LOCK_NB)) {
                try {
                    $cache = self::readCache();
                    if ($force || $stale($cache)) {
                        $cache = self::refresh($c['server_id'], $cache, $force);
                    }
                } finally {
                    flock($lock, LOCK_UN);
                }
            }
            fclose($lock);
        }
        return self::$memo = self::view($cache);
    }

    private static function refresh(string $sid, array $cache, bool $force): array
    {
        $now = time();
        $before = (string) ($cache['status'] ?? '');
        if (($cache['sid'] ?? '') !== $sid) {
            $cache = [];
        }
        try {
            [$code, $j] = self::call('status', $force ? ['force' => true] : []);
            if ($code === 200 && is_string($j['status'] ?? null)) {
                $cache = [
                    'sid' => $sid,
                    'status' => self::cleanStatus($j['status']),
                    'detail' => self::cleanText((string) ($j['message'] ?? '')),
                    'checked' => $now,
                    'verified' => $now,
                    'google_client_id' => self::cleanId((string) ($j['google_client_id'] ?? '')),
                    'microsoft_client_id' => self::cleanId((string) ($j['microsoft_client_id'] ?? '')),
                    'redirect_uri' => self::cleanUrl((string) ($j['redirect_uri'] ?? '')),
                ];
            } elseif ($code === 403) {
                // Not registered any more (activated on another server, reissued) or another IP.
                $cache = ['sid' => $sid, 'status' => 'Invalid', 'detail' => self::cleanText((string) ($j['message'] ?? '')), 'checked' => $now, 'verified' => $now];
            } else {
                throw new NetError(self::cleanText((string) ($j['message'] ?? '')) ?: 'The license service answered HTTP ' . $code . '.');
            }
        } catch (NetError | RetryableError $e) {
            // Keep the last answer and try again in 15 minutes.
            $cache['sid'] = $sid;
            $cache['checked'] = $now - self::RECHECK + self::RETRY;
            $cache['error'] = $e->getMessage();
        }
        if (($cache['status'] ?? '') !== $before) {
            Log::info('License status: ' . ($cache['status'] ?? 'unknown') . (($cache['detail'] ?? '') !== '' ? ' (' . $cache['detail'] . ')' : ''));
        }
        Fs::writeAtomic(self::cacheFile(), (string) json_encode($cache, JSON_UNESCAPED_SLASHES));
        return $cache;
    }

    /** The next status() asks the service again (after a refused token request). */
    public static function markStale(): void
    {
        $cache = self::readCache();
        if ($cache !== []) {
            $cache['checked'] = 0;
            Fs::writeAtomic(self::cacheFile(), (string) json_encode($cache, JSON_UNESCAPED_SLASHES));
        }
        self::$memo = null;
    }

    public static function reset(): void
    {
        self::$memo = null;
    }

    /** Stop here when the license is not active. */
    public static function ensure(): void
    {
        $s = self::status();
        if (!$s['active']) {
            throw new LicenseError($s['message']);
        }
    }

    public static function active(): bool
    {
        return self::status()['active'];
    }

    public static function clientId(string $provider): string
    {
        $s = self::status();
        return (string) ($provider === 'gdrive' ? $s['google_client_id'] : $s['microsoft_client_id']);
    }

    public static function redirectUri(): string
    {
        $u = (string) self::status()['redirect_uri'];
        return $u !== '' ? $u : self::relayUrl() . '/callback.php';
    }

    /** What cPanel users see. Neutral: no product or company names (white-label). */
    public static function customerMessage(string $status): string
    {
        $why = match ($status) {
            'Missing' => 'Backups are not activated on this server yet.',
            'Suspended' => 'Backups are paused because the backup license of this server is suspended.',
            'Expired' => 'Backups are paused because the backup license of this server has expired or was cancelled.',
            'Unverified' => 'Backups are paused because the backup license of this server could not be verified.',
            default => 'Backups are paused because the backup license of this server is not valid.',
        };
        return $why . ' Please contact your hosting provider.';
    }

    private static function view(array $cache): array
    {
        $status = (string) ($cache['status'] ?? 'Unverified');
        if ($status === 'Active' && time() - (int) ($cache['verified'] ?? 0) > self::GRACE) {
            $status = 'Unverified';
        }
        $active = $status === 'Active';
        return [
            'active' => $active,
            'status' => $status,
            'message' => $active ? '' : self::customerMessage($status),
            'detail' => (string) ($cache['detail'] ?? ''),
            'error' => (string) ($cache['error'] ?? ''),
            'verified' => (int) ($cache['verified'] ?? 0),
            'google_client_id' => (string) ($cache['google_client_id'] ?? ''),
            'microsoft_client_id' => (string) ($cache['microsoft_client_id'] ?? ''),
            'redirect_uri' => (string) ($cache['redirect_uri'] ?? ''),
        ];
    }

    private static function readCache(): array
    {
        $raw = Fs::read(self::cacheFile());
        $j = $raw === null ? null : json_decode($raw, true);
        return is_array($j) ? $j : [];
    }

    private static function cleanStatus(string $s): string
    {
        return in_array($s, self::STATUSES, true) ? $s : 'Invalid';
    }

    private static function cleanText(string $s): string
    {
        return substr((string) preg_replace('/[^\w .,:()\/\'-]/u', '', $s), 0, 200);
    }

    private static function cleanId(string $s): string
    {
        return preg_match('/^[A-Za-z0-9._-]{1,200}$/D', $s) ? $s : '';
    }

    private static function cleanUrl(string $s): string
    {
        $ok = strncmp($s, 'https://', 8) === 0 || (Net::testMode() && strncmp($s, 'http://', 7) === 0);
        return $ok && preg_match('#^https?://[A-Za-z0-9.:\[\]-]+/[A-Za-z0-9._~/-]*callback\.php$#D', $s) ? $s : '';
    }
}

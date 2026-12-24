<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/**
 * "Connect Google Drive / OneDrive" sign-in (OAuth 2.0 authorization code + PKCE).
 *
 * 1. start(): we create a random state and PKCE verifier (kept here, encrypted) and return the
 *    provider's sign-in URL. The customer signs in on Google's or Microsoft's own page.
 * 2. The provider sends the browser to the relay (one fixed https URL for all servers). The relay
 *    only checks that the state was signed by us and parks the one-time code for up to 15 minutes.
 * 3. poll(): this server claims the code from the relay and exchanges it directly with the provider.
 *    The code is useless without the PKCE verifier and client secret, which never leave this server,
 *    so the relay never sees a token. The refresh token is stored encrypted; access tokens live in memory only.
 */
final class OAuth
{
    private const STATE_RE = '/^[A-Za-z0-9_-]{43}\.[A-Za-z0-9_-]{22}$/D';
    private const PENDING_TTL = 900;

    public static function ready(string $provider): bool
    {
        if (!Config::relayReady()) {
            return false;
        }
        $p = $provider === 'gdrive' ? 'google' : 'microsoft';
        return Config::str($p . '_client_id') !== '' && Config::str($p . '_client_secret') !== '';
    }

    private static function conf(string $provider): array
    {
        if ($provider === 'gdrive') {
            return [
                'auth' => Endpoints::url('google_auth'),
                'token' => Endpoints::url('google_token'),
                'id' => Config::str('google_client_id'),
                'secret' => Config::str('google_client_secret'),
                'scope' => 'openid email https://www.googleapis.com/auth/drive.file',
                'extra' => ['access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'false'],
            ];
        }
        if ($provider === 'onedrive') {
            return [
                'auth' => Endpoints::url('ms_auth'),
                'token' => Endpoints::url('ms_token'),
                'id' => Config::str('microsoft_client_id'),
                'secret' => Config::str('microsoft_client_secret'),
                'scope' => 'openid email offline_access Files.ReadWrite.AppFolder',
                'extra' => ['prompt' => 'select_account', 'response_mode' => 'query'],
            ];
        }
        throw new UserError('Unknown storage provider.');
    }

    public static function redirectUri(): string
    {
        return rtrim(Config::str('relay_url'), '/') . '/callback.php';
    }

    public static function signNonce(string $nonce, string $secret): string
    {
        return Crypto::b64u(substr(hash_hmac('sha256', 'gcb-state|' . $nonce, $secret, true), 0, 16));
    }

    private static function pendingFile(string $state): string
    {
        return Paths::oauth() . '/' . hash('sha256', $state) . '.json';
    }

    /** @param array{label:string,folder:string,reconnect:?string} $meta */
    public static function start(string $user, string $provider, array $meta): array
    {
        if (!self::ready($provider)) {
            throw new UserError('This storage provider is not set up on this server yet. Please contact support.');
        }
        Fs::ensureDir(Paths::oauth());
        self::cleanup();
        $mine = 0;
        foreach (glob(Paths::oauth() . '/*.json') ?: [] as $f) {
            $d = json_decode((string) @file_get_contents($f), true);
            if (is_array($d) && ($d['user'] ?? '') === $user) {
                $mine++;
            }
        }
        if ($mine >= 5) {
            throw new UserError('Too many sign-ins are in progress. Please wait 15 minutes and try again.');
        }
        $c = self::conf($provider);
        $verifier = Crypto::b64u(random_bytes(48));
        $nonce = Crypto::b64u(random_bytes(32));
        $state = $nonce . '.' . self::signNonce($nonce, Config::str('relay_secret'));
        Fs::writeAtomic(self::pendingFile($state), json_encode([
            'user' => $user,
            'provider' => $provider,
            'created' => time(),
            'verifier' => Crypto::encrypt($verifier, 'gcb-oauth|' . $user),
            'meta' => $meta,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $q = [
            'client_id' => $c['id'],
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => $c['scope'],
            'state' => $state,
            'code_challenge' => Crypto::b64u(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ] + $c['extra'];
        return ['state' => $state, 'url' => $c['auth'] . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986)];
    }

    /** @return array{status:string,provider?:string,meta?:array,refresh_token?:string,account?:string} */
    public static function poll(string $user, mixed $state): array
    {
        if (!is_string($state) || !preg_match(self::STATE_RE, $state)) {
            throw new UserError('Invalid sign-in request.');
        }
        $lock = Fs::lockHandle('oauth-' . $user);
        flock($lock, LOCK_EX);
        try {
            $file = self::pendingFile($state);
            $raw = Fs::read($file);
            $p = $raw === null ? null : json_decode($raw, true);
            if (!is_array($p) || ($p['user'] ?? null) !== $user) {
                throw new UserError('This sign-in was not found or has expired. Please start again.');
            }
            if (time() - (int) $p['created'] > self::PENDING_TTL) {
                @unlink($file);
                throw new UserError('The sign-in took too long and expired. Please start again.');
            }
            $r = Net::http('POST', rtrim(Config::str('relay_url'), '/') . '/claim.php', [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ], http_build_query(['state' => $state]), ['timeout' => 20, 'max_body' => 65536]);
            $j = json_decode($r['body'], true);
            if ($r['status'] !== 200 || !is_array($j)) {
                throw new UserError('Could not reach the sign-in service. Please try again in a moment.');
            }
            if (($j['status'] ?? '') === 'pending') {
                return ['status' => 'pending'];
            }
            @unlink($file);
            if (($j['status'] ?? '') !== 'ok' || !is_string($j['code'] ?? null) || $j['code'] === '') {
                $err = (string) preg_replace('/[^a-z_]/', '', (string) ($j['error'] ?? ''));
                throw new UserError($err === 'access_denied'
                    ? 'Access was not allowed. Please try again and click Allow.'
                    : 'Sign-in did not complete' . ($err !== '' ? " ($err)" : '') . '. Please try again.');
            }
            $c = self::conf((string) $p['provider']);
            $verifier = Crypto::decrypt((string) $p['verifier'], 'gcb-oauth|' . $user);
            $t = self::token($c, [
                'grant_type' => 'authorization_code',
                'code' => $j['code'],
                'redirect_uri' => self::redirectUri(),
                'code_verifier' => $verifier,
            ]);
            if (!is_string($t['refresh_token'] ?? null) || $t['refresh_token'] === '') {
                throw new UserError('The provider did not give long-term access. Remove this app from your account permissions, then connect again.');
            }
            return [
                'status' => 'done',
                'provider' => (string) $p['provider'],
                'meta' => is_array($p['meta'] ?? null) ? $p['meta'] : [],
                'refresh_token' => $t['refresh_token'],
                'account' => self::accountFromIdToken($t['id_token'] ?? null),
            ];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{access_token:string,expires_in:int,refresh_token:?string} */
    public static function refresh(string $provider, string $refreshToken): array
    {
        $c = self::conf($provider);
        if ($c['id'] === '' || $c['secret'] === '') {
            throw new UserError('This storage provider is no longer set up on this server. Please contact support.');
        }
        $params = ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken];
        if ($provider === 'onedrive') {
            $params['scope'] = $c['scope'];
        }
        $t = self::token($c, $params);
        return [
            'access_token' => (string) $t['access_token'],
            'expires_in' => max(60, (int) ($t['expires_in'] ?? 3600)),
            'refresh_token' => (is_string($t['refresh_token'] ?? null) && $t['refresh_token'] !== '') ? $t['refresh_token'] : null,
        ];
    }

    private static function token(array $c, array $params): array
    {
        $params += ['client_id' => $c['id'], 'client_secret' => $c['secret']];
        Log::addSecret($c['secret']);
        return Net::retry(static function () use ($c, $params): array {
            $r = Net::http('POST', $c['token'], [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ], http_build_query($params, '', '&'), ['timeout' => 30, 'max_body' => 262144]);
            $j = json_decode($r['body'], true);
            if ($r['status'] >= 500 || $r['status'] === 429) {
                throw new RetryableError('The sign-in provider is busy.');
            }
            if ($r['status'] !== 200 || !is_array($j) || !is_string($j['access_token'] ?? null)) {
                $e = is_array($j) ? (string) preg_replace('/[^a-z_]/', '', (string) ($j['error'] ?? '')) : '';
                if ($e === 'invalid_grant') {
                    throw new ReauthRequired('Access to this storage was revoked or has expired. Please click Reconnect.');
                }
                throw new UserError('The provider refused the request' . ($e !== '' ? " ($e)" : '') . '.');
            }
            Log::addSecret($j['access_token']);
            Log::addSecret(is_string($j['refresh_token'] ?? null) ? $j['refresh_token'] : null);
            return $j;
        });
    }

    /** The account e-mail, for display only (the token came straight from the provider over TLS). */
    public static function accountFromIdToken(mixed $idToken): string
    {
        if (!is_string($idToken) || substr_count($idToken, '.') !== 2) {
            return '';
        }
        $payload = json_decode((string) base64_decode(strtr(explode('.', $idToken)[1], '-_', '+/'), false), true);
        $email = is_array($payload) ? ($payload['email'] ?? $payload['preferred_username'] ?? '') : '';
        return (is_string($email) && preg_match('/^[^\s<>"\'&]{3,200}$/D', $email)) ? $email : '';
    }

    public static function cleanup(): void
    {
        foreach (glob(Paths::oauth() . '/*.json') ?: [] as $f) {
            if (@filemtime($f) < time() - 3600) {
                @unlink($f);
            }
        }
    }
}

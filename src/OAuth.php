<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/**
 * "Connect Google Drive / OneDrive" sign-in (OAuth 2.0 authorization code + PKCE).
 *
 * 1. start(): we create a random state (signed with this server's license secret) and a PKCE verifier
 *    (kept here, encrypted) and return the provider's sign-in URL. The customer signs in on Google's or
 *    Microsoft's own page.
 * 2. The provider sends the browser to the license service (one fixed https URL for all servers). It checks
 *    that the state was signed by a registered server and parks the one-time code for up to 15 minutes.
 * 3. poll(): this server asks the service (signed request) to swap the code for tokens. The service adds
 *    the client secret, which only it holds, and does so only while the license is active. The code is
 *    useless without this server's PKCE verifier. The refresh token is stored here, encrypted; access
 *    tokens live in memory only. The service never stores a token.
 */
final class OAuth
{
    private const STATE_RE = '/^[a-f0-9]{32}\.[A-Za-z0-9_-]{43}\.[A-Za-z0-9_-]{22}$/D';
    private const PENDING_TTL = 900;

    public static function ready(string $provider): bool
    {
        try {
            return License::active() && License::clientId($provider) !== '';
        } catch (\RuntimeException $e) {
            return false;
        }
    }

    private static function conf(string $provider): array
    {
        if ($provider === 'gdrive') {
            return [
                'auth' => Endpoints::url('google_auth'),
                'id' => License::clientId('gdrive'),
                'scope' => 'openid email https://www.googleapis.com/auth/drive.file',
                'extra' => ['access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'false'],
            ];
        }
        if ($provider === 'onedrive') {
            return [
                'auth' => Endpoints::url('ms_auth'),
                'id' => License::clientId('onedrive'),
                'scope' => 'openid email offline_access Files.ReadWrite.AppFolder',
                'extra' => ['prompt' => 'select_account', 'response_mode' => 'query'],
            ];
        }
        throw new UserError('Unknown storage provider.');
    }

    private static function pendingFile(string $state): string
    {
        return Paths::oauth() . '/' . hash('sha256', $state) . '.json';
    }

    /** @param array{label:string,folder:string,reconnect:?string} $meta */
    public static function start(string $user, string $provider, array $meta): array
    {
        License::ensure();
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
        $state = License::newState();
        Fs::writeAtomic(self::pendingFile($state), json_encode([
            'user' => $user,
            'provider' => $provider,
            'created' => time(),
            'verifier' => Crypto::encrypt($verifier, 'gcb-oauth|' . $user),
            'meta' => $meta,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $q = [
            'client_id' => $c['id'],
            'redirect_uri' => License::redirectUri(),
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
            $verifier = Crypto::decrypt((string) $p['verifier'], 'gcb-oauth|' . $user);
            [$code, $j] = License::call('exchange', ['state' => $state, 'verifier' => $verifier, 'provider' => (string) $p['provider']]);
            if ($code === 200 && ($j['status'] ?? '') === 'pending') {
                return ['status' => 'pending'];
            }
            @unlink($file);
            if ($code === 200 && ($j['status'] ?? '') === 'error') {
                $err = (string) preg_replace('/[^a-z_]/', '', (string) ($j['error'] ?? ''));
                throw new UserError($err === 'access_denied'
                    ? 'Access was not allowed. Please try again and click Allow.'
                    : 'Sign-in did not complete' . ($err !== '' ? " ($err)" : '') . '. Please try again.');
            }
            $t = self::tokenFrom($code, $j);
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
        if ($provider !== 'gdrive' && $provider !== 'onedrive') {
            throw new UserError('Unknown storage provider.');
        }
        Log::addSecret($refreshToken);
        $t = Net::retry(static function () use ($provider, $refreshToken): array {
            [$code, $j] = License::call('refresh', ['provider' => $provider, 'refresh_token' => $refreshToken]);
            return self::tokenFrom($code, $j);
        });
        return [
            'access_token' => (string) $t['access_token'],
            'expires_in' => max(60, (int) ($t['expires_in'] ?? 3600)),
            'refresh_token' => (is_string($t['refresh_token'] ?? null) && $t['refresh_token'] !== '') ? $t['refresh_token'] : null,
        ];
    }

    /** Turn the license service's answer to exchange / refresh into tokens, or the right error. */
    private static function tokenFrom(int $code, array $j): array
    {
        $t = $j['token'] ?? null;
        if ($code === 200 && ($j['status'] ?? '') === 'ok' && is_array($t) && is_string($t['access_token'] ?? null) && $t['access_token'] !== '') {
            Log::addSecret($t['access_token']);
            Log::addSecret(is_string($t['refresh_token'] ?? null) ? $t['refresh_token'] : null);
            return $t;
        }
        $err = (string) preg_replace('/[^a-z_]/', '', (string) ($j['error'] ?? ''));
        if ($code === 403) {
            // The license is no longer active (or this server is no longer registered).
            License::markStale();
            $status = $err === 'license' ? (string) ($j['status'] ?? '') : 'Invalid';
            throw new LicenseError(License::customerMessage($status));
        }
        if ($code === 502 || $code === 429 || $code >= 500 && $err !== 'not_configured') {
            throw new RetryableError('The sign-in provider is busy.');
        }
        if ($err === 'not_configured') {
            throw new UserError('This storage provider is not set up on this server yet. Please contact support.');
        }
        if ($err === 'invalid_grant') {
            throw new ReauthRequired('Access to this storage was revoked or has expired. Please click Reconnect.');
        }
        if ($err === 'invalid_state') {
            throw new UserError('This sign-in was not found or has expired. Please start again.');
        }
        throw new UserError('The provider refused the request' . ($err !== '' ? " ($err)" : '') . '.');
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

<?php
declare(strict_types=1);

namespace Gryphon\Backup\Dest;

use Gryphon\Backup\Log;
use Gryphon\Backup\Net;
use Gryphon\Backup\OAuth;
use Gryphon\Backup\RetryableError;
use Gryphon\Backup\UserError;

/** Shared token handling for Google Drive and OneDrive. */
abstract class OAuthDrive implements Destination
{
    private ?string $access = null;
    private int $expires = 0;

    /**
     * @param \Closure(array $settings, ?string $newRefreshToken): void $persist saves a changed
     *        folder id or a rotated refresh token back to the encrypted store
     */
    public function __construct(protected array $settings, private string $refresh, private \Closure $persist)
    {
        Log::addSecret($refresh);
    }

    abstract protected function provider(): string;

    /** @return array{used:int,total:int}|null the account's storage space (total 0 = no fixed limit) */
    abstract protected function fetchUsage(): ?array;

    /** Remember the account's used / total space for the Storage tab. Best effort: never fails a backup or a test. */
    public function refreshUsage(): void
    {
        try {
            $q = $this->fetchUsage();
        } catch (\Throwable $e) {
            return;
        }
        if ($q !== null && $q['used'] >= 0 && $q['total'] >= 0) {
            $this->persist(['quota' => ['used' => $q['used'], 'total' => $q['total'], 'checked' => time()]]);
        }
    }

    protected function persist(array $settings, ?string $refresh = null): void
    {
        $this->settings = array_merge($this->settings, $settings);
        ($this->persist)($settings, $refresh);
    }

    protected function token(bool $force = false): string
    {
        if (!$force && $this->access !== null && time() < $this->expires - 120) {
            return $this->access;
        }
        $t = OAuth::refresh($this->provider(), $this->refresh);
        $this->access = $t['access_token'];
        $this->expires = time() + $t['expires_in'];
        if ($t['refresh_token'] !== null && $t['refresh_token'] !== $this->refresh) {
            // Microsoft (and sometimes Google) rotates refresh tokens: the new one must be saved.
            $this->refresh = $t['refresh_token'];
            $this->persist([], $this->refresh);
        }
        return $this->access;
    }

    /**
     * Authorised API call with retries: 401 refreshes the token once, 429/5xx back off.
     * @return array{status:int,headers:array<string,string>,body:string,json:?array}
     */
    protected function api(string $method, string $url, ?array $json = null, array $headers = [], int $timeout = 120): array
    {
        $refreshed = false;
        return Net::retry(function () use ($method, $url, $json, $headers, $timeout, &$refreshed): array {
            $h = array_merge(['Authorization: Bearer ' . $this->token(), 'Accept: application/json'], $headers);
            if ($json !== null) {
                $h[] = 'Content-Type: application/json; charset=UTF-8';
            }
            $r = Net::http($method, $url, $h, $json !== null ? json_encode($json, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null, ['timeout' => $timeout]);
            if ($r['status'] === 401 && !$refreshed) {
                $refreshed = true;
                $this->token(true);
                throw new RetryableError('Access token expired.');
            }
            if ($r['status'] === 429 || $r['status'] >= 500 || ($r['status'] === 403 && preg_match('/rateLimitExceeded|userRateLimitExceeded/', $r['body']))) {
                throw new RetryableError($this->errorText($r, 'The storage service is busy'));
            }
            $r['json'] = json_decode($r['body'], true);
            if (!is_array($r['json'])) {
                $r['json'] = null;
            }
            return $r;
        }, 5);
    }

    /**
     * Authorised download into a file, with retries and one token refresh.
     * Returns the response (headers) so a caller can follow a redirect itself.
     */
    protected function fetchTo(string $url, string $localPath, string $what, bool $auth = true, array $resolve = []): array
    {
        $refreshed = false;
        return Net::retry(function () use ($url, $localPath, $what, $auth, $resolve, &$refreshed): array {
            $fh = fopen($localPath, 'wb');
            try {
                $opt = ['timeout' => 0, 'sink' => $fh];
                if ($resolve) {
                    $opt['resolve'] = $resolve;
                }
                $r = Net::http('GET', $url, $auth ? ['Authorization: Bearer ' . $this->token()] : [], null, $opt);
            } finally {
                fclose($fh);
            }
            if ($auth && $r['status'] === 401 && !$refreshed) {
                $refreshed = true;
                $this->token(true);
                throw new RetryableError('Access token expired.');
            }
            if ($r['status'] === 429 || $r['status'] >= 500) {
                throw new RetryableError($this->errorText($r, 'The storage service is busy'));
            }
            if (in_array($r['status'], [301, 302, 303, 307, 308], true)) {
                return $r;
            }
            if ($r['status'] !== 200) {
                $this->fail($r, $what);
            }
            return $r;
        }, 4);
    }

    protected function errorText(array $r, string $what): string
    {
        $j = json_decode($r['body'], true);
        $msg = '';
        if (is_array($j)) {
            $msg = (string) ($j['error']['message'] ?? $j['error_description'] ?? (is_string($j['error'] ?? null) ? $j['error'] : ''));
        }
        $msg = substr((string) preg_replace('/[^\x20-\x7e]/', '', $msg), 0, 200);
        return "$what (HTTP {$r['status']}" . ($msg !== '' ? ": $msg" : '') . ').';
    }

    /** @return void always throws */
    protected function fail(array $r, string $what): void
    {
        throw new UserError($this->errorText($r, $what . ' failed'));
    }

    /** Read $len bytes at $offset. */
    protected static function readAt($fh, int $offset, int $len): string
    {
        fseek($fh, $offset);
        $buf = '';
        while (strlen($buf) < $len && !feof($fh)) {
            $buf .= (string) fread($fh, $len - strlen($buf));
        }
        return $buf;
    }
}

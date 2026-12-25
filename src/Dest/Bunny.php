<?php
declare(strict_types=1);

namespace GenHost\CloudBackup\Dest;

use GenHost\CloudBackup\Log;
use GenHost\CloudBackup\Net;
use GenHost\CloudBackup\RetryableError;
use GenHost\CloudBackup\UserError;

/**
 * Bunny Storage (bunny.net), the customer's own storage zone, through its HTTP API.
 *
 * - Only Bunny's own storage hosts (storage.bunnycdn.com and its regional names) can be used,
 *   so this connector cannot be pointed at any other server.
 * - The zone password is sent only in the AccessKey header over verified HTTPS.
 * - Every upload carries the SHA-256 of the file: Bunny refuses a file that arrived damaged.
 * - Bunny takes each file in one request (no resumable upload): a broken upload is retried
 *   from the start, a few times.
 */
final class Bunny implements Destination
{
    /** Hostnames shown on a zone's "FTP & API Access" page. Any *.storage.bunnycdn.com is accepted. */
    public const REGIONS = [
        'storage.bunnycdn.com' => 'Falkenstein, Germany (main)',
        'uk.storage.bunnycdn.com' => 'London, United Kingdom',
        'se.storage.bunnycdn.com' => 'Stockholm, Sweden',
        'ny.storage.bunnycdn.com' => 'New York, United States',
        'la.storage.bunnycdn.com' => 'Los Angeles, United States',
        'sg.storage.bunnycdn.com' => 'Singapore',
        'syd.storage.bunnycdn.com' => 'Sydney, Australia',
        'br.storage.bunnycdn.com' => 'Sao Paulo, Brazil',
        'jh.storage.bunnycdn.com' => 'Johannesburg, South Africa',
    ];
    public const HOST_RE = '/^(?:[a-z]{2,4}\.)?storage\.bunnycdn\.com$/D';
    public const ZONE_RE = '/^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/D';

    private string $host;
    private string $zone;
    private string $folder;
    private string $base;
    private ?string $ip;

    public function __construct(array $s, private string $password)
    {
        Log::addSecret($password);
        $this->host = (string) ($s['host'] ?? '');
        $this->zone = (string) ($s['zone'] ?? '');
        $this->folder = (string) ($s['folder'] ?? '');
        if (!preg_match(self::HOST_RE, $this->host) || !preg_match(self::ZONE_RE, $this->zone)) {
            throw new UserError('Invalid Bunny Storage settings. Please edit this storage.');
        }
        $test = Net::testMode() ? getenv('GCB_BUNNY_URL') : false;
        if (is_string($test) && $test !== '') {
            $this->base = rtrim($test, '/');
            $this->ip = null;
        } else {
            $this->base = 'https://' . $this->host;
            $this->ip = Net::resolvePublic($this->host);
        }
    }

    private function url(string $name): string
    {
        $parts = array_merge([$this->zone], $this->folder !== '' ? explode('/', $this->folder) : [], $name !== '' ? [$name] : []);
        return $this->base . '/' . implode('/', array_map('rawurlencode', $parts)) . ($name === '' ? '/' : '');
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private function req(string $method, string $name, ?string $body = null, array $opt = [], array $extra = []): array
    {
        $opt += ['timeout' => 120];
        $opt['resolve'] = Net::pin($this->host, 443, $this->ip);
        $r = Net::http($method, $this->url($name), array_merge(['AccessKey: ' . $this->password, 'Accept: application/json'], $extra), $body, $opt);
        if ($r['status'] >= 500 || $r['status'] === 429) {
            throw new RetryableError('Bunny Storage is busy (HTTP ' . $r['status'] . '). Retrying.');
        }
        return $r;
    }

    private function fail(array $r, string $what): void
    {
        if ($r['status'] === 401 || $r['status'] === 403) {
            throw new UserError("$what failed: Bunny Storage refused the login. Check the storage zone name and its password (FTP & API Access page; use the zone password, not your account API key).");
        }
        $msg = '';
        $j = json_decode($r['body'], true);
        if (is_array($j) && is_string($j['Message'] ?? null)) {
            $msg = ': ' . substr((string) preg_replace('/[^\x20-\x7e]/', '', $j['Message']), 0, 200);
        }
        throw new UserError("$what failed (Bunny Storage HTTP {$r['status']}$msg).");
    }

    public function test(): string
    {
        $name = '.genhost-cloudbackup-test-' . bin2hex(random_bytes(4));
        $r = Net::retry(fn () => $this->req('PUT', $name, 'ok', ['timeout' => 60], ['Checksum: ' . strtoupper(hash('sha256', 'ok'))]));
        if (!in_array($r['status'], [200, 201], true)) {
            $this->fail($r, 'Test upload');
        }
        $this->listFiles();
        $this->delete($name);
        return "Connected to Bunny storage zone {$this->zone}. Upload, list and delete all work.";
    }

    public function upload(string $localPath, string $remoteName): void
    {
        $size = filesize($localPath);
        if ($size === false || $size <= 0) {
            throw new UserError('The backup file is empty.');
        }
        $sum = strtoupper((string) hash_file('sha256', $localPath));
        Net::retry(function () use ($localPath, $remoteName, $size, $sum): void {
            $fh = fopen($localPath, 'rb');
            try {
                // No overall time limit for big files; a stalled transfer is still cut off (low-speed limit).
                $r = $this->req('PUT', $remoteName, null, ['timeout' => 0, 'infile' => $fh, 'infile_size' => $size], ['Checksum: ' . $sum]);
            } finally {
                fclose($fh);
            }
            if (!in_array($r['status'], [200, 201], true)) {
                $this->fail($r, 'Upload');
            }
        }, 3);
    }

    public function listFiles(): array
    {
        $r = Net::retry(fn () => $this->req('GET', ''));
        if ($r['status'] === 404) {
            return []; // the folder does not exist yet: it is created by the first upload
        }
        if ($r['status'] !== 200) {
            $this->fail($r, 'Listing the backups');
        }
        $items = json_decode($r['body'], true);
        if (!is_array($items)) {
            throw new UserError('Bunny Storage sent an unreadable file list.');
        }
        $out = [];
        foreach ($items as $it) {
            if (!is_array($it) || !empty($it['IsDirectory']) || !is_string($it['ObjectName'] ?? null)) {
                continue;
            }
            $name = $it['ObjectName'];
            if ($name === '' || strpbrk($name, "/\\\0") !== false) {
                continue;
            }
            $out[] = ['id' => $name, 'name' => $name, 'size' => is_int($it['Length'] ?? null) ? $it['Length'] : null];
        }
        return $out;
    }

    public function download(string $id, string $localPath): void
    {
        if ($id === '' || strpbrk($id, "/\\\0") !== false) {
            throw new UserError('Invalid backup name.');
        }
        Net::retry(function () use ($id, $localPath): void {
            $fh = fopen($localPath, 'wb');
            try {
                $r = $this->req('GET', $id, null, ['timeout' => 0, 'sink' => $fh]);
            } finally {
                fclose($fh);
            }
            if ($r['status'] !== 200) {
                $this->fail($r, 'Download');
            }
        }, 3);
    }

    public function delete(string $id): void
    {
        if ($id === '' || strpbrk($id, "/\\\0") !== false) {
            throw new UserError('Invalid backup name.');
        }
        $r = Net::retry(fn () => $this->req('DELETE', $id, null, ['timeout' => 60]));
        if (!in_array($r['status'], [200, 204, 404], true)) {
            $this->fail($r, 'Deleting an old backup');
        }
    }
}

<?php
declare(strict_types=1);

namespace Gryphon\Backup\Dest;

use Gryphon\Backup\Endpoints;
use Gryphon\Backup\Log;
use Gryphon\Backup\Net;
use Gryphon\Backup\NetError;
use Gryphon\Backup\RetryableError;
use Gryphon\Backup\UserError;

/**
 * OneDrive (personal and work/school) with the Files.ReadWrite.AppFolder scope: the app only
 * sees its own "Apps/<app name>" folder. Upload sessions in 10 MiB chunks.
 */
final class OneDrive extends OAuthDrive
{
    private const CHUNK = 32 * 327680; // 10 MiB, a multiple of 320 KiB as Microsoft requires

    protected function provider(): string
    {
        return 'onedrive';
    }

    private function folderPath(string $file = ''): string
    {
        $folder = rawurlencode((string) ($this->settings['folder'] ?? 'Gryphon Backup'));
        return Endpoints::url('ms_graph') . '/me/drive/special/approot:/' . $folder . ($file !== '' ? '/' . rawurlencode($file) : '') . ':';
    }

    protected function fetchUsage(): ?array
    {
        $r = $this->api('GET', Endpoints::url('ms_graph') . '/me/drive?$select=quota', null, [], 20);
        $q = $r['json']['quota'] ?? null;
        if ($r['status'] !== 200 || !is_array($q) || !is_numeric($q['used'] ?? null)) {
            return null;
        }
        return ['used' => (int) $q['used'], 'total' => is_numeric($q['total'] ?? null) ? (int) $q['total'] : 0];
    }

    public function test(): string
    {
        $r = $this->api('GET', Endpoints::url('ms_graph') . '/me/drive/special/approot?$select=id');
        $root = (string) ($r['json']['id'] ?? '');
        if ($r['status'] !== 200 || !preg_match('/^[A-Za-z0-9!._-]{1,200}$/D', $root)) {
            $this->fail($r, 'Opening the app folder');
        }
        $name = (string) ($this->settings['folder'] ?? 'Gryphon Backup');
        // Look for the folder first; create it only when it is missing. Folders are created under the app
        // folder's own id: some OneDrive accounts refuse to create them through the special/approot path.
        $r = $this->api('GET', $this->folderPath() . '?$select=id,folder');
        if ($r['status'] === 200) {
            if (!isset($r['json']['folder'])) {
                throw new UserError('"' . $name . '" in the OneDrive app folder is a file, not a folder. Rename or remove it, or choose another folder name.');
            }
        } elseif ($r['status'] === 404) {
            $r = $this->api('POST', Endpoints::url('ms_graph') . '/me/drive/items/' . rawurlencode($root) . '/children', [
                'name' => $name,
                'folder' => new \stdClass(),
                '@microsoft.graph.conflictBehavior' => 'fail',
            ]);
            if (!in_array($r['status'], [200, 201, 409], true)) {
                $this->fail($r, 'Creating the backup folder');
            }
        } else {
            $this->fail($r, 'Checking the backup folder');
        }
        $this->refreshUsage();
        return 'Connected to OneDrive. Backups go to Apps > (this app) > "' . $name . '".';
    }

    public function upload(string $localPath, string $remoteName): void
    {
        $size = filesize($localPath);
        if ($size === false || $size <= 0) {
            throw new UserError('The backup file is empty.');
        }
        $r = $this->api('POST', $this->folderPath($remoteName) . '/createUploadSession', ['item' => ['@microsoft.graph.conflictBehavior' => 'replace']]);
        $url = (string) ($r['json']['uploadUrl'] ?? '');
        if ($r['status'] !== 200 || $url === '') {
            $this->fail($r, 'Starting the upload');
        }
        $fh = fopen($localPath, 'rb');
        $done = false;
        try {
            $offset = 0;
            $errors = 0;
            while (true) {
                $len = min(Net::chunkSize(self::CHUNK, 327680), $size - $offset);
                try {
                    // The upload URL is pre-authorised: it must NOT carry the Bearer token.
                    $res = Net::http('PUT', $url, [
                        'Content-Range: bytes ' . $offset . '-' . ($offset + $len - 1) . '/' . $size,
                    ], self::readAt($fh, $offset, $len), ['timeout' => 900]);
                    if ($res['status'] >= 500 || $res['status'] === 429) {
                        throw new RetryableError($this->errorText($res, 'OneDrive is busy'));
                    }
                } catch (NetError | RetryableError $e) {
                    if (++$errors > 8) {
                        throw $e;
                    }
                    Log::warn('OneDrive chunk failed, asking for the upload status: ' . $e->getMessage());
                    Net::pause(min(60, 3 * $errors));
                    $st = Net::retry(static function () use ($url): array {
                        $s = Net::http('GET', $url, [], null, ['timeout' => 60]);
                        if ($s['status'] >= 500 || $s['status'] === 429) {
                            throw new RetryableError('OneDrive is busy.');
                        }
                        return $s;
                    });
                    if ($st['status'] === 404) {
                        throw new UserError('OneDrive cancelled the upload session. The next run will try again.');
                    }
                    $next = json_decode($st['body'], true)['nextExpectedRanges'][0] ?? null;
                    if (is_string($next) && preg_match('/^(\d+)-/', $next, $m)) {
                        $offset = (int) $m[1];
                    }
                    continue;
                }
                if (in_array($res['status'], [200, 201], true)) {
                    $j = json_decode($res['body'], true);
                    if (!is_array($j) || (int) ($j['size'] ?? -1) !== $size) {
                        throw new UserError('OneDrive reported a different file size after the upload.');
                    }
                    $done = true;
                    return;
                }
                if ($res['status'] === 202) {
                    $next = json_decode($res['body'], true)['nextExpectedRanges'][0] ?? null;
                    $offset = (is_string($next) && preg_match('/^(\d+)-/', $next, $m)) ? (int) $m[1] : $offset + $len;
                    if ($offset >= $size) {
                        throw new UserError('OneDrive did not confirm the end of the upload.');
                    }
                    continue;
                }
                if ($res['status'] === 404) {
                    throw new UserError('OneDrive cancelled the upload session. The next run will try again.');
                }
                $this->fail($res, 'Uploading');
            }
        } finally {
            fclose($fh);
            if (!$done) {
                try {
                    Net::http('DELETE', $url, [], null, ['timeout' => 30]);
                } catch (\Throwable $ignored) {
                }
            }
        }
    }

    public function listFiles(): array
    {
        $url = $this->folderPath() . '/children?$select=id,name,size&$top=200';
        $out = [];
        for ($page = 0; $page < 100 && $url !== ''; $page++) {
            $r = $this->api('GET', $url);
            if ($r['status'] === 404) {
                return $out;
            }
            if ($r['status'] !== 200) {
                $this->fail($r, 'Listing files');
            }
            foreach ((array) ($r['json']['value'] ?? []) as $f) {
                if (is_string($f['id'] ?? null) && is_string($f['name'] ?? null)) {
                    $out[] = ['id' => $f['id'], 'name' => $f['name'], 'size' => is_int($f['size'] ?? null) ? $f['size'] : null];
                }
            }
            $next = (string) ($r['json']['@odata.nextLink'] ?? '');
            // Follow paging links only back to Microsoft Graph itself.
            $url = strncmp($next, Endpoints::url('ms_graph') . '/', strlen(Endpoints::url('ms_graph')) + 1) === 0 ? $next : '';
        }
        return $out;
    }

    public function download(string $id, string $localPath): void
    {
        if (!preg_match('/^[A-Za-z0-9!._-]{1,200}$/D', $id)) {
            throw new UserError('Invalid file id.');
        }
        // Graph answers with a redirect to a short-lived, pre-authorised download URL.
        $r = $this->fetchTo(Endpoints::url('ms_graph') . '/me/drive/items/' . rawurlencode($id) . '/content', $localPath, 'Downloading');
        if ($r['status'] === 200) {
            return;
        }
        $loc = (string) ($r['headers']['location'] ?? '');
        $https = strncmp($loc, 'https://', 8) === 0;
        if (!$https && !(Net::testMode() && strncmp($loc, 'http://', 7) === 0)) {
            throw new UserError('OneDrive returned an unexpected download address.');
        }
        $host = (string) parse_url($loc, PHP_URL_HOST);
        $port = (int) (parse_url($loc, PHP_URL_PORT) ?: ($https ? 443 : 80));
        $ip = Net::resolvePublic($host);
        // The download URL carries its own authorisation: no Bearer token is sent to it.
        $r = $this->fetchTo($loc, $localPath, 'Downloading', false, Net::pin($host, $port, $ip));
        if ($r['status'] !== 200) {
            throw new UserError('OneDrive did not send the file.');
        }
    }

    public function delete(string $id): void
    {
        if (!preg_match('/^[A-Za-z0-9!._-]{1,200}$/D', $id)) {
            throw new UserError('Invalid file id.');
        }
        $r = $this->api('DELETE', Endpoints::url('ms_graph') . '/me/drive/items/' . rawurlencode($id));
        if (!in_array($r['status'], [200, 204, 404], true)) {
            $this->fail($r, 'Deleting an old backup');
        }
    }
}

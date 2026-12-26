<?php
declare(strict_types=1);

namespace Gryphon\Backup\Dest;

use Gryphon\Backup\Endpoints;
use Gryphon\Backup\Log;
use Gryphon\Backup\NetError;
use Gryphon\Backup\RetryableError;
use Gryphon\Backup\UserError;

/**
 * Google Drive with the drive.file scope: the app can only see the files and folder it created,
 * never the rest of the customer's Drive. Resumable upload in 16 MiB chunks.
 */
final class GoogleDrive extends OAuthDrive
{
    private const CHUNK = 16 * 1048576; // must be a multiple of 256 KiB

    protected function provider(): string
    {
        return 'gdrive';
    }

    private function base(): string
    {
        return Endpoints::url('google_api');
    }

    private function folderId(): string
    {
        $id = (string) ($this->settings['folder_id'] ?? '');
        if ($id !== '' && preg_match('/^[A-Za-z0-9_-]{10,200}$/D', $id)) {
            $r = $this->api('GET', $this->base() . '/drive/v3/files/' . $id . '?fields=id,trashed');
            if ($r['status'] === 200 && empty($r['json']['trashed'])) {
                return $id;
            }
        }
        $name = (string) ($this->settings['folder'] ?? 'Gryphon Backup');
        $q = "name = '" . str_replace(['\\', "'"], ['\\\\', "\\'"], $name) . "' and mimeType = 'application/vnd.google-apps.folder' and trashed = false";
        $r = $this->api('GET', $this->base() . '/drive/v3/files?' . http_build_query(['q' => $q, 'fields' => 'files(id)', 'spaces' => 'drive', 'pageSize' => '10'], '', '&', PHP_QUERY_RFC3986));
        if ($r['status'] !== 200) {
            $this->fail($r, 'Finding the backup folder');
        }
        $id = (string) ($r['json']['files'][0]['id'] ?? '');
        if ($id === '') {
            $r = $this->api('POST', $this->base() . '/drive/v3/files?fields=id', ['name' => $name, 'mimeType' => 'application/vnd.google-apps.folder']);
            $id = (string) ($r['json']['id'] ?? '');
            if (!in_array($r['status'], [200, 201], true) || $id === '') {
                $this->fail($r, 'Creating the backup folder');
            }
        }
        if (!preg_match('/^[A-Za-z0-9_-]{10,200}$/D', $id)) {
            throw new UserError('Google Drive returned an unexpected folder id.');
        }
        $this->persist(['folder_id' => $id]);
        return $id;
    }

    protected function fetchUsage(): ?array
    {
        $r = $this->api('GET', $this->base() . '/drive/v3/about?fields=storageQuota', null, [], 20);
        $q = $r['json']['storageQuota'] ?? null;
        if ($r['status'] !== 200 || !is_array($q) || !is_numeric($q['usage'] ?? null)) {
            return null;
        }
        // No "limit" means an account without a fixed limit.
        return ['used' => (int) $q['usage'], 'total' => is_numeric($q['limit'] ?? null) ? (int) $q['limit'] : 0];
    }

    public function test(): string
    {
        $this->folderId();
        $this->refreshUsage();
        return 'Connected to Google Drive. Backups go to the folder "' . ($this->settings['folder'] ?? 'Gryphon Backup') . '".';
    }

    public function upload(string $localPath, string $remoteName): void
    {
        $size = filesize($localPath);
        if ($size === false || $size <= 0) {
            throw new UserError('The backup file is empty.');
        }
        $folder = $this->folderId();
        $r = $this->api('POST', $this->base() . '/upload/drive/v3/files?uploadType=resumable&fields=id,size', ['name' => $remoteName, 'parents' => [$folder]], [
            'X-Upload-Content-Type: application/gzip',
            'X-Upload-Content-Length: ' . $size,
        ]);
        $session = $r['headers']['location'] ?? '';
        if ($r['status'] !== 200 || $session === '') {
            $this->fail($r, 'Starting the upload');
        }
        $fh = fopen($localPath, 'rb');
        try {
            $offset = 0;
            $errors = 0;
            while (true) {
                try {
                    if ($offset >= $size) {
                        // Every byte is sent but the final answer was lost: ask Google where we stand.
                        $res = $this->chunk($session, '', "bytes */$size");
                    } else {
                        $len = min(\Gryphon\Backup\Net::chunkSize(self::CHUNK, 262144), $size - $offset);
                        $res = $this->chunk($session, self::readAt($fh, $offset, $len), 'bytes ' . $offset . '-' . ($offset + $len - 1) . "/$size");
                    }
                } catch (NetError | RetryableError $e) {
                    if (++$errors > 8) {
                        throw $e;
                    }
                    Log::warn('Google Drive chunk failed, asking for the upload status: ' . $e->getMessage());
                    \Gryphon\Backup\Net::pause(min(60, 3 * $errors));
                    $res = \Gryphon\Backup\Net::retry(fn () => $this->chunk($session, '', "bytes */$size"));
                }
                if (in_array($res['status'], [200, 201], true)) {
                    $j = json_decode($res['body'], true);
                    if (!is_array($j) || (int) ($j['size'] ?? -1) !== $size) {
                        throw new UserError('Google Drive reported a different file size after the upload.');
                    }
                    return;
                }
                if ($res['status'] === 308) {
                    $offset = preg_match('/bytes=0-(\d+)/', $res['headers']['range'] ?? '', $m) ? (int) $m[1] + 1 : 0;
                    continue;
                }
                if ($res['status'] === 404 || $res['status'] === 410) {
                    throw new UserError('Google Drive cancelled the upload session. The next run will try again.');
                }
                $this->fail($res, 'Uploading');
            }
        } finally {
            fclose($fh);
        }
    }

    private function chunk(string $session, string $data, string $range): array
    {
        $r = \Gryphon\Backup\Net::http('PUT', $session, [
            'Authorization: Bearer ' . $this->token(),
            'Content-Range: ' . $range,
            'Content-Type: application/gzip',
        ], $data, ['timeout' => 900]);
        if ($r['status'] >= 500 || $r['status'] === 429) {
            throw new RetryableError($this->errorText($r, 'Google Drive is busy'));
        }
        return $r;
    }

    public function listFiles(): array
    {
        $folder = $this->folderId();
        $out = [];
        $pageToken = '';
        for ($page = 0; $page < 50; $page++) {
            $q = ['q' => "'$folder' in parents and trashed = false", 'fields' => 'nextPageToken,files(id,name,size)', 'pageSize' => '1000', 'spaces' => 'drive'];
            if ($pageToken !== '') {
                $q['pageToken'] = $pageToken;
            }
            $r = $this->api('GET', $this->base() . '/drive/v3/files?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986));
            if ($r['status'] !== 200) {
                $this->fail($r, 'Listing files');
            }
            foreach ((array) ($r['json']['files'] ?? []) as $f) {
                if (is_string($f['id'] ?? null) && is_string($f['name'] ?? null)) {
                    $size = $f['size'] ?? null;
                    $out[] = ['id' => $f['id'], 'name' => $f['name'], 'size' => (is_string($size) && ctype_digit($size)) || is_int($size) ? (int) $size : null];
                }
            }
            $pageToken = (string) ($r['json']['nextPageToken'] ?? '');
            if ($pageToken === '') {
                break;
            }
        }
        return $out;
    }

    public function download(string $id, string $localPath): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]{10,200}$/D', $id)) {
            throw new UserError('Invalid file id.');
        }
        $this->fetchTo($this->base() . '/drive/v3/files/' . $id . '?alt=media', $localPath, 'Downloading');
    }

    public function delete(string $id): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]{10,200}$/D', $id)) {
            throw new UserError('Invalid file id.');
        }
        $r = $this->api('DELETE', $this->base() . '/drive/v3/files/' . $id);
        if (!in_array($r['status'], [200, 204, 404], true)) {
            $this->fail($r, 'Deleting an old backup');
        }
    }
}

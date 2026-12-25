<?php
declare(strict_types=1);

namespace GenHost\CloudBackup\Dest;

use GenHost\CloudBackup\Log;
use GenHost\CloudBackup\Net;
use GenHost\CloudBackup\RetryableError;
use GenHost\CloudBackup\UserError;

/**
 * Amazon S3 and S3-compatible storage (Wasabi, Backblaze B2, Cloudflare R2, MinIO...).
 * AWS Signature V4 written out by hand (no SDK), multipart upload for large files,
 * every request signed including the SHA-256 of its body.
 */
final class S3 implements Destination
{
    public const STORAGE_CLASSES = ['', 'STANDARD', 'STANDARD_IA', 'ONEZONE_IA', 'INTELLIGENT_TIERING', 'GLACIER_IR'];
    private const SINGLE_MAX = 32 * 1048576;

    private string $scheme;
    private string $host;
    private int $port;
    private bool $pathStyle;
    private string $bucket;
    private string $region;
    private string $prefix;
    private string $storageClass;
    private ?string $ip;

    public function __construct(array $s, private string $accessKey, private string $secretKey)
    {
        Log::addSecret($secretKey);
        $this->bucket = (string) $s['bucket'];
        $this->region = (string) $s['region'];
        $this->prefix = (string) ($s['prefix'] ?? '');
        $this->storageClass = (string) ($s['storage_class'] ?? '');
        $endpoint = (string) ($s['endpoint'] ?? '');
        if ($endpoint === '') {
            $base = 's3.' . $this->region . '.amazonaws.com';
            $this->port = 443;
        } else {
            [$base, $this->port] = \GenHost\CloudBackup\Validate::endpoint($endpoint);
        }
        // A bucket name with dots cannot be a TLS-valid subdomain, so it always uses path-style.
        $this->pathStyle = !empty($s['path_style']) || strpos($this->bucket, '.') !== false || filter_var($base, FILTER_VALIDATE_IP) !== false;
        $this->host = $this->pathStyle ? $base : $this->bucket . '.' . $base;
        $this->scheme = (Net::testMode() && getenv('GCB_S3_HTTP') === '1') ? 'http' : 'https';
        $this->ip = Net::resolvePublic($this->host);
    }

    private function objectKey(string $name): string
    {
        return ($this->prefix !== '' ? $this->prefix . '/' : '') . $name;
    }

    public static function canonicalQuery(array $q): string
    {
        $pairs = [];
        foreach ($q as $k => $v) {
            $pairs[rawurlencode((string) $k)] = rawurlencode((string) $v);
        }
        ksort($pairs, SORT_STRING);
        $out = [];
        foreach ($pairs as $k => $v) {
            $out[] = $k . '=' . $v;
        }
        return implode('&', $out);
    }

    public static function canonicalUri(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** AWS Signature Version 4. $headers: lower-case name => value, must include host, x-amz-date, x-amz-content-sha256. */
    public static function sign(string $method, string $canonUri, string $canonQuery, array $headers, string $payloadHash, string $ak, string $sk, string $region, string $amzDate): string
    {
        ksort($headers, SORT_STRING);
        $canonHeaders = '';
        foreach ($headers as $k => $v) {
            $canonHeaders .= $k . ':' . trim((string) preg_replace('/\s+/', ' ', (string) $v)) . "\n";
        }
        $signed = implode(';', array_keys($headers));
        $creq = implode("\n", [$method, $canonUri, $canonQuery, $canonHeaders, $signed, $payloadHash]);
        $date = substr($amzDate, 0, 8);
        $scope = "$date/$region/s3/aws4_request";
        $sts = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $creq);
        $k = hash_hmac('sha256', $date, 'AWS4' . $sk, true);
        $k = hash_hmac('sha256', $region, $k, true);
        $k = hash_hmac('sha256', 's3', $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        return "AWS4-HMAC-SHA256 Credential=$ak/$scope,SignedHeaders=$signed,Signature=" . hash_hmac('sha256', $sts, $k);
    }

    /**
     * One signed request. Throws RetryableError on 5xx/429 so Net::retry can repeat it.
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function req(string $method, string $key, array $query = [], ?string $body = null, array $extra = [], int $timeout = 900, $sink = null): array
    {
        $path = $this->pathStyle ? '/' . $this->bucket . ($key !== '' ? '/' . $key : '') : '/' . $key;
        $canonUri = self::canonicalUri($path);
        $canonQuery = self::canonicalQuery($query);
        $hash = hash('sha256', $body ?? '');
        $amzDate = gmdate('Ymd\THis\Z');
        $hostHeader = $this->host . (($this->scheme === 'https' && $this->port === 443) ? '' : ':' . $this->port);
        $headers = ['host' => $hostHeader, 'x-amz-content-sha256' => $hash, 'x-amz-date' => $amzDate];
        foreach ($extra as $k => $v) {
            $headers[strtolower($k)] = $v;
        }
        $auth = self::sign($method, $canonUri, $canonQuery, $headers, $hash, $this->accessKey, $this->secretKey, $this->region, $amzDate);
        $lines = ['Authorization: ' . $auth];
        foreach ($headers as $k => $v) {
            if ($k !== 'host') {
                $lines[] = $k . ': ' . $v;
            }
        }
        if ($body !== null) {
            $lines[] = 'Content-Type: application/octet-stream';
        }
        $url = $this->scheme . '://' . $hostHeader . $canonUri . ($canonQuery !== '' ? '?' . $canonQuery : '');
        $opt = ['timeout' => $timeout, 'resolve' => Net::pin($this->host, $this->port, $this->ip)];
        if ($sink !== null) {
            $opt['sink'] = $sink;
        }
        $r = Net::http($method, $url, $lines, $body, $opt);
        if ($r['status'] >= 500 || $r['status'] === 429) {
            $this->fail($r, 'S3 request');
        }
        return $r;
    }

    private static function tag(string $xml, string $tag): ?string
    {
        return preg_match('#<' . $tag . '>(.*?)</' . $tag . '>#s', $xml, $m) ? html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : null;
    }

    private static function clean(string $s): string
    {
        return substr((string) preg_replace('/[^\x20-\x7e]/', '', $s), 0, 200);
    }

    /** @return void always throws */
    private function fail(array $r, string $what): void
    {
        $code = self::tag($r['body'], 'Code') ?? ('HTTP ' . $r['status']);
        $msg = self::tag($r['body'], 'Message') ?? '';
        $hints = [
            'InvalidAccessKeyId' => 'the Access Key ID is wrong',
            'SignatureDoesNotMatch' => 'the Secret Access Key is wrong',
            'AccessDenied' => 'this key is not allowed to do that on the bucket',
            'NoSuchBucket' => 'the bucket does not exist',
            'AuthorizationHeaderMalformed' => 'the region is wrong',
            'PermanentRedirect' => 'the region or endpoint is wrong for this bucket',
        ];
        $text = "$what failed: " . self::clean($code) . ($msg !== '' ? ' (' . self::clean($msg) . ')' : '') . (isset($hints[$code]) ? ' - ' . $hints[$code] . '.' : '');
        if ($r['status'] >= 500 || $r['status'] === 429 || in_array($code, ['SlowDown', 'RequestTimeout', 'InternalError'], true)) {
            throw new RetryableError($text);
        }
        throw new UserError($text);
    }

    public function test(): string
    {
        $name = '.genhost-cloudbackup-test-' . bin2hex(random_bytes(4));
        $r = Net::retry(fn () => $this->req('PUT', $this->objectKey($name), [], 'ok', [], 60));
        if ($r['status'] !== 200) {
            $this->fail($r, 'Test upload');
        }
        $this->listFiles();
        $this->delete($this->objectKey($name));
        return "Connected to bucket {$this->bucket}. Upload, list and delete all work.";
    }

    public function upload(string $localPath, string $remoteName): void
    {
        $size = filesize($localPath);
        if ($size === false || $size <= 0) {
            throw new UserError('The backup file is empty.');
        }
        $key = $this->objectKey($remoteName);
        $extra = $this->storageClass !== '' ? ['x-amz-storage-class' => $this->storageClass] : [];
        $single = Net::chunkSize(self::SINGLE_MAX, 1048576);
        if ($size <= $single) {
            $body = file_get_contents($localPath);
            $r = Net::retry(fn () => $this->req('PUT', $key, [], $body, $extra));
            if ($r['status'] !== 200) {
                $this->fail($r, 'Upload');
            }
            return;
        }
        // Multipart: parts of at least 32 MiB, sized so the file fits in 9,000 parts (S3 allows 10,000).
        $partSize = max($single, (int) ceil($size / 9000 / 1048576) * 1048576);
        $r = Net::retry(fn () => $this->req('POST', $key, ['uploads' => ''], '', $extra));
        $uploadId = $r['status'] === 200 ? self::tag($r['body'], 'UploadId') : null;
        if ($uploadId === null || $uploadId === '') {
            $this->fail($r, 'Starting the upload');
        }
        $fh = fopen($localPath, 'rb');
        try {
            $parts = [];
            for ($n = 1; !feof($fh); $n++) {
                $chunk = '';
                while (strlen($chunk) < $partSize && !feof($fh)) {
                    $chunk .= (string) fread($fh, $partSize - strlen($chunk));
                }
                if ($chunk === '') {
                    break;
                }
                $r = Net::retry(fn () => $this->req('PUT', $key, ['partNumber' => (string) $n, 'uploadId' => $uploadId], $chunk));
                $etag = $r['headers']['etag'] ?? '';
                if ($r['status'] !== 200 || $etag === '') {
                    $this->fail($r, "Uploading part $n");
                }
                $parts[$n] = $etag;
                unset($chunk);
            }
            $xml = '<CompleteMultipartUpload>';
            foreach ($parts as $n => $etag) {
                $xml .= '<Part><PartNumber>' . $n . '</PartNumber><ETag>' . htmlspecialchars($etag, ENT_XML1) . '</ETag></Part>';
            }
            $xml .= '</CompleteMultipartUpload>';
            $r = Net::retry(fn () => $this->req('POST', $key, ['uploadId' => $uploadId], $xml));
            // S3 can answer 200 and still report an error in the body.
            if ($r['status'] !== 200 || strpos($r['body'], '<Error>') !== false) {
                $this->fail($r, 'Finishing the upload');
            }
        } catch (\Throwable $e) {
            try {
                $this->req('DELETE', $key, ['uploadId' => $uploadId], null, [], 60);
            } catch (\Throwable $ignored) {
                Log::warn('Could not abort S3 multipart upload: ' . $ignored->getMessage());
            }
            throw $e;
        } finally {
            fclose($fh);
        }
    }

    public function listFiles(): array
    {
        $prefix = $this->prefix !== '' ? $this->prefix . '/' : '';
        $out = [];
        $token = null;
        $pages = 0;
        do {
            $q = ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => '1000'];
            if ($token !== null) {
                $q['continuation-token'] = $token;
            }
            $r = Net::retry(fn () => $this->req('GET', '', $q, null, [], 120));
            if ($r['status'] !== 200) {
                $this->fail($r, 'Listing files');
            }
            preg_match_all('#<Contents>(.*?)</Contents>#s', $r['body'], $m);
            foreach ($m[1] as $c) {
                $k = self::tag($c, 'Key');
                if ($k === null) {
                    continue;
                }
                $name = substr($k, strlen($prefix));
                $size = self::tag($c, 'Size');
                if ($name !== '' && strpos($name, '/') === false) {
                    $out[] = ['id' => $k, 'name' => $name, 'size' => ($size !== null && ctype_digit($size)) ? (int) $size : null];
                }
            }
            $token = self::tag($r['body'], 'IsTruncated') === 'true' ? self::tag($r['body'], 'NextContinuationToken') : null;
        } while ($token !== null && $token !== '' && ++$pages < 100);
        return $out;
    }

    public function download(string $id, string $localPath): void
    {
        Net::retry(function () use ($id, $localPath): void {
            $fh = fopen($localPath, 'wb');
            try {
                $r = $this->req('GET', $id, [], null, [], 0, $fh);
            } finally {
                fclose($fh);
            }
            if ($r['status'] !== 200) {
                $this->fail($r, 'Downloading');
            }
        }, 3);
    }

    public function delete(string $id): void
    {
        $r = Net::retry(fn () => $this->req('DELETE', $id, [], null, [], 60));
        if (!in_array($r['status'], [200, 204, 404], true)) {
            $this->fail($r, 'Deleting a file');
        }
    }
}

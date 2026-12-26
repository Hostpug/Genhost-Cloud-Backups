<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/**
 * HTTPS client and SSRF guard.
 *
 * Customers type in server names (S3 endpoints, FTP hosts) that this root process connects to,
 * so every such name is resolved first, refused if any address is private, loopback, link-local,
 * reserved or one of this server's own IPs, and then pinned (CURLOPT_RESOLVE) so DNS cannot
 * change between the check and the connection. TLS is always verified; redirects are never followed.
 */
final class Net
{
    private static ?array $localIps = null;
    private static int $downloadLimit = 0;
    private static bool $limitHit = false;

    /**
     * Stop any download larger than $bytes (0 = no limit). A storage the customer runs could
     * otherwise send endless data and fill the server's disk.
     */
    public static function limitDownloads(int $bytes): void
    {
        self::$downloadLimit = max(0, $bytes);
        self::$limitHit = false;
    }

    /** Throws when the last transfer was stopped by limitDownloads(). */
    public static function checkLimit(): void
    {
        if (self::$limitHit) {
            self::$limitHit = false;
            throw new UserError('The storage sent more data than the size of the backup it listed, so the download was stopped to protect the server.');
        }
    }

    /** Test mode is only honoured when not running as root, so it can never weaken a live server. */
    public static function testMode(): bool
    {
        return getenv('GCB_TEST') === '1' && !Sys::isRoot();
    }

    public static function caBundle(): ?string
    {
        $env = getenv('GCB_CA_BUNDLE');
        $candidates = array_filter([is_string($env) ? $env : '', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/certs/ca-certificates.crt', '/etc/ssl/cert.pem']);
        foreach ($candidates as $c) {
            if (@is_file($c)) {
                return $c;
            }
        }
        return null;
    }

    public static function baseOptions(): array
    {
        $o = [
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_LOW_SPEED_LIMIT => 512,
            CURLOPT_LOW_SPEED_TIME => 180,
            CURLOPT_USERAGENT => 'GryphonBackup/' . VERSION,
            CURLOPT_TCP_KEEPALIVE => 1,
        ];
        $tt = (int) getenv('GCB_TEST_TIMEOUT');
        if (self::testMode() && $tt > 0) {
            // test suite only: fail fast when the local test server stalls, so retries kick in
            $o = [CURLOPT_TIMEOUT => $tt, CURLOPT_LOW_SPEED_TIME => $tt] + $o;
        }
        $ca = self::caBundle();
        if ($ca !== null) {
            $o[CURLOPT_CAINFO] = $ca;
        }
        if (self::$downloadLimit > 0) {
            $o[CURLOPT_NOPROGRESS] = false;
            $o[CURLOPT_XFERINFOFUNCTION] = static function ($ch, $dlTotal, $dlNow): int {
                if ($dlNow > self::$downloadLimit) {
                    self::$limitHit = true;
                    return 1;
                }
                return 0;
            };
        }
        return $o;
    }

    /**
     * @param list<string> $headers "Name: value" lines
     * @param array{timeout?:int,resolve?:list<string>,max_body?:int,sink?:resource,infile?:resource,infile_size?:int} $opt
     *        sink: write a successful (2xx) body to this file handle instead of returning it
     *        infile: stream the request body from this file handle (PUT), infile_size bytes
     *        timeout: seconds for the whole request; 0 = none (the low-speed limit still applies)
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function http(string $method, string $url, array $headers = [], ?string $body = null, array $opt = []): array
    {
        $https = strncmp($url, 'https://', 8) === 0;
        if (!$https && !(self::testMode() && strncmp($url, 'http://', 7) === 0)) {
            throw new UserError('Only https:// connections are allowed.');
        }
        if ($body !== null && !preg_grep('/^content-type:/i', $headers)) {
            // Without this curl would label binary data as a web form.
            $headers[] = 'Content-Type: application/octet-stream';
        }
        if (self::testMode()) {
            // Test suite on Windows only: child processes inherit open sockets there, and the
            // single-threaded php -S server then waits on a kept-alive connection forever.
            $headers[] = 'Connection: close';
        }
        $respHeaders = [];
        $buf = '';
        $max = $opt['max_body'] ?? 16 * 1048576;
        $sink = $opt['sink'] ?? null;
        $sunk = 0;
        $ch = curl_init($url);
        curl_setopt_array($ch, self::baseOptions() + [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array_merge($headers, ['Expect:']),
            CURLOPT_PROTOCOLS => self::testMode() ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => $opt['timeout'] ?? 120,
            CURLOPT_FORBID_REUSE => self::testMode(),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                } elseif (strncmp($line, 'HTTP/', 5) === 0) {
                    $respHeaders = [];
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$buf, $max, $sink, &$sunk): int {
                if ($sink !== null) {
                    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    if ($code >= 200 && $code < 300) {
                        $sunk += strlen($data);
                        if (self::$downloadLimit > 0 && $sunk > self::$downloadLimit) {
                            self::$limitHit = true;
                            return 0;
                        }
                        $n = fwrite($sink, $data);
                        return $n === false ? 0 : $n;
                    }
                }
                if (strlen($buf) + strlen($data) > $max) {
                    return 0;
                }
                $buf .= $data;
                return strlen($data);
            },
        ]);
        if ($method === 'HEAD') {
            curl_setopt($ch, CURLOPT_NOBODY, true);
        } elseif (isset($opt['infile'])) {
            if ($method !== 'PUT' || $body !== null) {
                throw new \InvalidArgumentException('infile is for PUT requests without a body string.');
            }
            curl_setopt_array($ch, [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $opt['infile'], CURLOPT_INFILESIZE => (int) ($opt['infile_size'] ?? 0)]);
            if (!preg_grep('/^content-type:/i', $headers)) {
                curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge($headers, ['Content-Type: application/octet-stream', 'Expect:']));
            }
        } elseif ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        } elseif (in_array($method, ['POST', 'PUT'], true)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        }
        if (!empty($opt['resolve'])) {
            curl_setopt($ch, CURLOPT_RESOLVE, $opt['resolve']);
        }
        if (!empty($opt['ipv4'])) {
            // The license is locked to one IP: always reach the license service over IPv4.
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        }
        $ok = curl_exec($ch);
        if ($ok === false) {
            $err = curl_error($ch);
            curl_close($ch);
            self::checkLimit();
            $host = (string) parse_url($url, PHP_URL_HOST);
            throw new NetError("Could not connect to $host: " . Log::redact($err));
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => $buf];
    }

    /** Run $fn, retrying network errors and "busy" answers with growing pauses. */
    public static function retry(callable $fn, int $attempts = 4)
    {
        $delay = 3;
        for ($i = 1; ; $i++) {
            try {
                return $fn();
            } catch (NetError | RetryableError $e) {
                if ($i >= $attempts) {
                    throw $e;
                }
                Log::warn('Retrying after: ' . $e->getMessage());
                self::pause($delay);
                $delay = min($delay * 3, 60);
            }
        }
    }

    /** Upload chunk size. The test suite may make it smaller (test mode only, never as root). */
    public static function chunkSize(int $default, int $multiple): int
    {
        $t = (int) getenv('GCB_TEST_CHUNK');
        if (self::testMode() && $t > 0) {
            return max($multiple, intdiv($t, $multiple) * $multiple);
        }
        return $default;
    }

    public static function pause(int $seconds): void
    {
        if (!self::testMode()) {
            sleep($seconds);
        }
    }

    /**
     * Resolve a customer-supplied host and refuse anything that is not a public address.
     * Returns the IP to pin, or null when no pinning is needed (IP literal, or test mode).
     */
    public static function resolvePublic(string $host): ?string
    {
        if (self::testMode()) {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!self::isPublicIp($host)) {
                throw new UserError("$host is a private, local or reserved address. Backups can only go to public servers.");
            }
            return null;
        }
        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = $v4;
        }
        try {
            $v6 = @dns_get_record($host, DNS_AAAA);
        } catch (\Throwable $e) {
            $v6 = false;
        }
        if (is_array($v6)) {
            foreach ($v6 as $r) {
                if (!empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        if (!$ips) {
            throw new UserError("Could not find the address of $host. Please check the server name.");
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new UserError("$host points to a private, local or reserved address. Backups can only go to public servers.");
            }
        }
        return $ips[0];
    }

    /** @return list<string> a CURLOPT_RESOLVE entry pinning host:port to the checked IP */
    public static function pin(string $host, int $port, ?string $ip): array
    {
        if ($ip === null) {
            return [];
        }
        return [$host . ':' . $port . ':' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip)];
    }

    public static function isPublicIp(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        if (strlen($bin) === 16) {
            $first12 = substr($bin, 0, 12);
            // IPv4-mapped (::ffff:a.b.c.d) and NAT64 (64:ff9b::a.b.c.d): judge the embedded IPv4 address.
            if ($first12 === str_repeat("\0", 10) . "\xff\xff" || $first12 === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
                return self::isPublicIp((string) inet_ntop(substr($bin, 12)));
            }
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $blocked = [
            '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
            '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
            '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
            '::/128', '::1/128', '::/96', '100::/64', '2001::/32', '2001:db8::/32', '2002::/16',
            'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
        ];
        foreach ($blocked as $cidr) {
            if (self::inCidr($bin, $cidr)) {
                return false;
            }
        }
        foreach (self::localIps() as $local) {
            if (@inet_pton($local) === $bin) {
                return false;
            }
        }
        return true;
    }

    public static function inCidr(string $bin, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $nb = inet_pton($net);
        if ($nb === false || strlen($nb) !== strlen($bin)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if ($bytes > 0 && strncmp($bin, $nb, $bytes) !== 0) {
            return false;
        }
        if ($rem === 0) {
            return true;
        }
        $mask = (0xff << (8 - $rem)) & 0xff;
        return (ord($bin[$bytes]) & $mask) === (ord($nb[$bytes]) & $mask);
    }

    /** This server's own addresses: a customer must not be able to point a backup at the server itself. */
    public static function localIps(): array
    {
        if (self::$localIps !== null) {
            return self::$localIps;
        }
        $ips = [];
        $root = Paths::sysroot();
        foreach (['/etc/ips', '/etc/ipaddrpool', '/var/cpanel/mainip', '/etc/reservedips'] as $f) {
            $raw = @is_file($root . $f) ? (string) @file_get_contents($root . $f) : '';
            foreach (preg_split('/\s+/', $raw) ?: [] as $tok) {
                $ip = filter_var($tok, FILTER_VALIDATE_IP) !== false ? $tok : explode(':', $tok)[0];
                if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    $ips[] = $ip;
                }
            }
        }
        if (!self::testMode()) {
            $own = @gethostbynamel((string) gethostname());
            if (is_array($own)) {
                $ips = array_merge($ips, $own);
            }
        }
        return self::$localIps = array_values(array_unique($ips));
    }

    public static function resetCache(): void
    {
        self::$localIps = null;
    }
}

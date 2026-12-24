<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/** Fixed provider URLs. The test suite may swap them for a local fake, but only in test mode. */
final class Endpoints
{
    private const DEFAULTS = [
        'google_auth' => 'https://accounts.google.com/o/oauth2/v2/auth',
        'google_token' => 'https://oauth2.googleapis.com/token',
        'google_api' => 'https://www.googleapis.com',
        'ms_auth' => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
        'ms_token' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
        'ms_graph' => 'https://graph.microsoft.com/v1.0',
    ];

    public static function url(string $name): string
    {
        if (Net::testMode()) {
            $v = getenv('GCB_EP_' . strtoupper($name));
            if (is_string($v) && $v !== '') {
                return $v;
            }
        }
        return self::DEFAULTS[$name];
    }
}

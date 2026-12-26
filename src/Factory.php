<?php
declare(strict_types=1);

namespace Gryphon\Backup;

use Gryphon\Backup\Dest\Bunny;
use Gryphon\Backup\Dest\Destination;
use Gryphon\Backup\Dest\Ftp;
use Gryphon\Backup\Dest\GoogleDrive;
use Gryphon\Backup\Dest\OneDrive;
use Gryphon\Backup\Dest\S3;

/** Turns a stored destination (secrets encrypted) into a working connector. */
final class Factory
{
    public const TYPES = ['s3', 'ftp', 'gdrive', 'onedrive', 'bunny'];

    /** The encryption context: owner + destination + field. A ciphertext moved anywhere else will not decrypt. */
    public static function aad(string $user, string $destId, string $field): string
    {
        return "gcb|$user|$destId|$field";
    }

    public static function encrypt(string $user, string $destId, string $field, string $value): string
    {
        return Crypto::encrypt($value, self::aad($user, $destId, $field));
    }

    public static function secret(string $user, array $dest, string $field): string
    {
        $blob = $dest['secrets'][$field] ?? null;
        if (!is_string($blob)) {
            throw new UserError('This destination is missing its saved login. Please edit it and enter the login again.');
        }
        $v = Crypto::decrypt($blob, self::aad($user, (string) $dest['id'], $field));
        Log::addSecret($v);
        return $v;
    }

    public static function build(string $user, array $dest): Destination
    {
        $s = is_array($dest['settings'] ?? null) ? $dest['settings'] : [];
        switch ($dest['type'] ?? '') {
            case 's3':
                return new S3($s, self::secret($user, $dest, 'access_key'), self::secret($user, $dest, 'secret_key'));
            case 'ftp':
                if (in_array($s['auth'] ?? 'password', ['key', 'own_key'], true)) {
                    $pass = isset($dest['secrets']['passphrase']) ? self::secret($user, $dest, 'passphrase') : '';
                    return new Ftp($s, self::secret($user, $dest, 'username'), $pass, self::secret($user, $dest, 'private_key'));
                }
                return new Ftp($s, self::secret($user, $dest, 'username'), self::secret($user, $dest, 'password'));
            case 'bunny':
                return new Bunny($s, self::secret($user, $dest, 'password'));
            case 'gdrive':
                return new GoogleDrive($s, self::secret($user, $dest, 'refresh_token'), self::persister($user, (string) $dest['id']));
            case 'onedrive':
                return new OneDrive($s, self::secret($user, $dest, 'refresh_token'), self::persister($user, (string) $dest['id']));
        }
        throw new UserError('Unknown destination type.');
    }

    /** Saves a changed folder id or rotated refresh token back into the store. */
    public static function persister(string $user, string $destId): \Closure
    {
        return static function (array $settings, ?string $newRefresh) use ($user, $destId): void {
            Store::update($user, static function (array &$doc) use ($settings, $newRefresh, $user, $destId): void {
                if (!isset($doc['destinations'][$destId])) {
                    return;
                }
                foreach ($settings as $k => $v) {
                    if ($k === 'folder_id') {
                        $doc['destinations'][$destId]['settings'][$k] = $v;
                    } elseif ($k === 'quota' && is_array($v)) {
                        // Only numbers are kept (used / total space as the service reported it).
                        $doc['destinations'][$destId]['settings']['quota'] = [
                            'used' => max(0, (int) ($v['used'] ?? 0)), 'total' => max(0, (int) ($v['total'] ?? 0)), 'checked' => (int) ($v['checked'] ?? time()),
                        ];
                    }
                }
                if ($newRefresh !== null) {
                    $doc['destinations'][$destId]['secrets']['refresh_token'] = Factory::encrypt($user, $destId, 'refresh_token', $newRefresh);
                }
            });
        };
    }
}

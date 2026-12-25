<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/** Plain-text notice to the account's contact address, through the local sendmail. */
final class Mailer
{
    public static function notify(string $user, string $label, string $status, string $message): void
    {
        try {
            $to = Sys::contactEmail($user);
            if ($to === null) {
                return;
            }
            $brand = self::clean(Config::str('brand')) ?: 'Cloud Backups';
            $from = Config::str('notify_from');
            if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
                $from = 'cpanel@' . Sys::serverHostname();
            }
            $word = $status === 'success' ? 'completed' : ($status === 'warning' ? 'completed with a warning' : 'FAILED');
            $subject = self::clean("[$brand] Cloud backup $word: $label");
            $body = "Hello,\n\nYour cloud backup \"" . self::clean($label) . "\" for the cPanel account $user $word.\n\n"
                . self::clean($message) . "\n\nTime: " . date('d M Y, H:i T') . "\n\n"
                . "You can change these e-mails in cPanel > Cloud Backups.\n\n-- \n$brand\n";
            $mail = "To: $to\nFrom: $brand <$from>\nSubject: $subject\nMIME-Version: 1.0\n"
                . "Content-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\nAuto-Submitted: auto-generated\n\n" . $body;
            Sys::run(Sys::cmd('sendmail'), $mail, null, 60);
        } catch (\Throwable $e) {
            Log::internal($e, "notify $user");
        }
    }

    /** No line breaks or control characters: header injection is impossible. */
    private static function clean(string $s): string
    {
        return trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $s));
    }
}

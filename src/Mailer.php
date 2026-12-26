<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/** Plain-text notice to the account's contact address, through the local sendmail. */
final class Mailer
{
    /** Sender name of every notice: neutral, so it fits any host (no brand or product name). */
    public const FROM_NAME = 'Backup Notifications';

    public static function notify(string $user, string $label, string $status, string $message): void
    {
        try {
            $to = Sys::contactEmail($user);
            if ($to === null) {
                return;
            }
            $from = Config::str('notify_from');
            if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
                $from = 'cpanel@' . Sys::serverHostname();
            }
            [$subject, $body] = self::compose($user, $label, $status, $message);
            $mail = "To: $to\nFrom: " . self::FROM_NAME . " <$from>\nSubject: $subject\nMIME-Version: 1.0\n"
                . "Content-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\nAuto-Submitted: auto-generated\n\n" . $body;
            Sys::run(Sys::cmd('sendmail'), $mail, null, 60);
        } catch (\Throwable $e) {
            Log::internal($e, "notify $user");
        }
    }

    /** @return array{0: string, 1: string} subject and plain-text body */
    public static function compose(string $user, string $label, string $status, string $message): array
    {
        $label = self::clean($label);
        $word = $status === 'success' ? 'completed' : ($status === 'warning' ? 'completed with warnings' : 'failed');
        if (strpos($label, 'Copy to home folder: ') === 0) {
            $file = substr($label, 21);
            $subject = "Copy to home folder $word: $file";
            $lead = "Copying the backup $file to your home folder $word.";
            $foot = '';
        } elseif (strpos($label, 'Restore: ') === 0) {
            $file = substr($label, 9);
            $subject = "Restore $word: $file";
            $lead = "The restore from the backup $file $word.";
            $foot = '';
        } else {
            $subject = "Backup $word: $label";
            $lead = "The backup job \"$label\" $word.";
            $foot = "You can choose when these e-mails are sent in the backup job's settings in cPanel.\n";
        }
        $body = "Hello,\n\n$lead\n\n"
            . "Account: $user\n"
            . 'Time: ' . date('d M Y, H:i T') . "\n"
            . 'Details: ' . self::clean($message) . "\n\n"
            . "This is an automatic message about your hosting account.\n" . $foot;
        return [self::clean($subject), $body];
    }

    /** No line breaks or control characters: header injection is impossible. */
    private static function clean(string $s): string
    {
        return trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $s));
    }
}

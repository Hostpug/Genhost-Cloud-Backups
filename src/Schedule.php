<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/** Next-run times in the server's time zone. Each job gets a random minute so runs spread out. */
final class Schedule
{
    public const FREQUENCIES = ['daily', 'weekly', 'monthly'];
    public const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /** @param array{frequency:string,hour:int,minute:int,weekday:int,monthday:int} $s */
    public static function next(array $s, int $after): int
    {
        $tz = new \DateTimeZone(date_default_timezone_get());
        $now = (new \DateTimeImmutable('@' . $after))->setTimezone($tz);
        $c = $now->setTime((int) $s['hour'], (int) $s['minute'], 0);
        switch ($s['frequency']) {
            case 'daily':
                if ($c->getTimestamp() <= $after) {
                    $c = $c->modify('+1 day')->setTime((int) $s['hour'], (int) $s['minute'], 0);
                }
                break;
            case 'weekly':
                for ($i = 0; $i < 8 && ((int) $c->format('w') !== (int) $s['weekday'] || $c->getTimestamp() <= $after); $i++) {
                    $c = $c->modify('+1 day')->setTime((int) $s['hour'], (int) $s['minute'], 0);
                }
                break;
            case 'monthly':
                $c = $c->setDate((int) $c->format('Y'), (int) $c->format('n'), (int) $s['monthday'])->setTime((int) $s['hour'], (int) $s['minute'], 0);
                if ($c->getTimestamp() <= $after) {
                    $c = $c->modify('first day of next month');
                    $c = $c->setDate((int) $c->format('Y'), (int) $c->format('n'), (int) $s['monthday'])->setTime((int) $s['hour'], (int) $s['minute'], 0);
                }
                break;
            default:
                throw new \InvalidArgumentException('Unknown frequency');
        }
        return $c->getTimestamp();
    }

    public static function describe(array $s): string
    {
        $time = sprintf('%02d:%02d', $s['hour'], $s['minute']);
        switch ($s['frequency']) {
            case 'daily':
                return "Every day at $time";
            case 'weekly':
                return 'Every ' . self::DAYS[(int) $s['weekday']] . " at $time";
            default:
                $d = (int) $s['monthday'];
                $suffix = ($d % 10 === 1 && $d !== 11) ? 'st' : (($d % 10 === 2 && $d !== 12) ? 'nd' : (($d % 10 === 3 && $d !== 13) ? 'rd' : 'th'));
                return "Monthly on the $d$suffix at $time";
        }
    }
}

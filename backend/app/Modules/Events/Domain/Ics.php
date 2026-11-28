<?php

namespace App\Modules\Events\Domain;

use Carbon\CarbonImmutable;

/**
 * An iCalendar (RFC 5545) file for phone and desktop calendars. All-day
 * items use DATE values (the end is the day after); timed ones are
 * written in UTC from India time. Lines end in CRLF and are folded at 75
 * octets.
 */
class Ics
{
    /**
     * @param  list<array<string, mixed>>  $items  SchoolCalendar items
     */
    public static function build(string $tenantId, string $calendarName, array $items): string
    {
        $now = CarbonImmutable::now('UTC')->format('Ymd\THis\Z');
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Campus TAB//School calendar//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'X-WR-CALNAME:'.self::text($calendarName)];

        foreach ($items as $item) {
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:'.preg_replace('/[^A-Za-z0-9:._-]/', '', (string) $item['id']).'@'.strtolower($tenantId).'.campustab';
            $lines[] = 'DTSTAMP:'.$now;
            if (is_string($item['starts'] ?? null) && is_string($item['ends'] ?? null) && $item['date'] === $item['end_date']) {
                $lines[] = 'DTSTART:'.self::utc((string) $item['date'], (string) $item['starts']);
                $lines[] = 'DTEND:'.self::utc((string) $item['date'], (string) $item['ends']);
            } else {
                $lines[] = 'DTSTART;VALUE=DATE:'.str_replace('-', '', (string) $item['date']);
                $lines[] = 'DTEND;VALUE=DATE:'.CarbonImmutable::parse((string) $item['end_date'])->addDay()->format('Ymd');
            }
            $lines[] = 'SUMMARY:'.self::text((string) $item['title']);
            if (is_string($item['place'] ?? null)) {
                $lines[] = 'LOCATION:'.self::text($item['place']);
            }
            if (is_string($item['description'] ?? null)) {
                $lines[] = 'DESCRIPTION:'.self::text($item['description']);
            }
            $lines[] = 'TRANSP:'.(($item['kind'] ?? 'event') === 'holiday' ? 'TRANSPARENT' : 'OPAQUE');
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lines))."\r\n";
    }

    private static function utc(string $date, string $time): string
    {
        return CarbonImmutable::parse($date.' '.$time, 'Asia/Kolkata')->utc()->format('Ymd\THis\Z');
    }

    private static function text(string $value): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n"], ['\\\\', '\;', '\,', '\n', '\n'], $value);
    }

    /** Fold at 75 octets without splitting a UTF-8 character. */
    private static function fold(string $line): string
    {
        $out = '';
        $current = '';
        foreach (mb_str_split($line) as $char) {
            if (strlen($current) + strlen($char) > ($out === '' ? 75 : 74)) {
                $out .= ($out === '' ? '' : "\r\n ").$current;
                $current = '';
            }
            $current .= $char;
        }

        return $out === '' ? $current : $out."\r\n ".$current;
    }
}

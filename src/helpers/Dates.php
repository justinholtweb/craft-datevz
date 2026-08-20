<?php

namespace justinholtweb\datevz\helpers;

use craft\helpers\DateTimeHelper;
use DateTime;
use DateTimeInterface;

/**
 * Reading a date a human typed.
 *
 * The subtlety worth the file: `DateTimeHelper::toDateTime()` assumes UTC unless told otherwise,
 * so a merchant in Berlin asking for "1 August" gets 31 July back — and a monthly batch then
 * carries the last day of the previous month and misses the last day of its own. Dates typed into
 * an export screen are wall-clock dates in the site's own time zone, and they are parsed as such.
 */
abstract class Dates
{
    /**
     * @param bool $endOfDay Whether an end date should cover the whole of that day.
     */
    public static function parse(mixed $value, bool $endOfDay = false): ?DateTime
    {
        if ($value === null || $value === '' || (is_array($value) && ($value['date'] ?? '') === '')) {
            return null;
        }

        $date = DateTimeHelper::toDateTime($value, true, true);

        if ($date === false) {
            return null;
        }

        $date = $date instanceof DateTime ? $date : DateTime::createFromInterface($date);

        if ($endOfDay) {
            $date->setTime(23, 59, 59);
        }

        return $date;
    }

    /**
     * The DATEV `TTMM` form.
     */
    public static function documentDate(DateTimeInterface $date): string
    {
        return $date->format('dm');
    }
}

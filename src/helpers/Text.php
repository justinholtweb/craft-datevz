<?php

namespace justinholtweb\datevz\helpers;

/**
 * DATEV is strict about what may appear in a text column, and silently truncating in the wrong
 * place is how an import ends up with unrecognisable postings. Every string that reaches the file
 * goes through here.
 */
abstract class Text
{
    /**
     * `Belegfeld 1` — the invoice number. DATEV allows 36 characters from a restricted set;
     * anything else (spaces included) is dropped rather than replaced, because a substitution
     * character would change the document number the accountant matches on.
     */
    public const BELEGFELD_MAX = 36;

    /**
     * `Buchungstext`.
     */
    public const BUCHUNGSTEXT_MAX = 60;

    /**
     * Characters DATEV accepts in Belegfeld 1 and 2 alongside letters and digits.
     */
    private const BELEGFELD_EXTRA = '$%&*+-/';

    public static function belegfeld(?string $value): string
    {
        $value = self::transliterate((string)$value);
        $pattern = '/[^A-Za-z0-9' . preg_quote(self::BELEGFELD_EXTRA, '/') . ']/';

        return self::truncate((string)preg_replace($pattern, '', $value), self::BELEGFELD_MAX);
    }

    /**
     * `Buchungstext`: 60 characters, no semicolons or quotes to confuse the CSV, no control
     * characters, whitespace collapsed.
     */
    public static function buchungstext(?string $value): string
    {
        return self::truncate(self::clean($value), self::BUCHUNGSTEXT_MAX);
    }

    /**
     * A free-text column of arbitrary width.
     */
    public static function clean(?string $value): string
    {
        $value = (string)$value;
        $value = str_replace(['"', ';', "\r", "\n", "\t"], ['', ',', ' ', ' ', ' '], $value);
        $value = (string)preg_replace('/[[:cntrl:]]/u', '', $value);
        $value = (string)preg_replace('/\s+/u', ' ', $value);

        return trim($value);
    }

    /**
     * Multibyte-safe truncation. `substr()` on a UTF-8 umlaut produces a half character that
     * `iconv()` then refuses, which is a very confusing way for an export to fail.
     */
    public static function truncate(string $value, int $length): string
    {
        if ($length <= 0) {
            return '';
        }

        return mb_substr($value, 0, $length);
    }

    /**
     * Fold accented and non-Latin characters down to ASCII, keeping the German ones readable
     * (ä → ae, ß → ss) rather than letting iconv turn them into `?`.
     */
    public static function transliterate(string $value): string
    {
        $map = [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue',
            'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue',
            'ß' => 'ss', '€' => 'EUR',
        ];

        $value = strtr($value, $map);
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT', $value);

        if ($converted === false) {
            return $value;
        }

        // iconv's TRANSLIT emits things like `"a` on some libc builds.
        return (string)preg_replace('/[`"\'^~]/', '', $converted);
    }

    /**
     * An account number as DATEV wants it: digits only, no leading zeros stripped, empty stays
     * empty so a missing mapping surfaces as a validation problem instead of account `0`.
     */
    public static function account(?string $value): string
    {
        $value = (string)preg_replace('/\D/', '', (string)$value);

        return $value === '' ? '' : ltrim($value, ' ');
    }
}

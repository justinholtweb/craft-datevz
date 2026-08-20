<?php

namespace justinholtweb\datevz\format;

use DateTime;
use DateTimeInterface;
use DateTimeZone;
use justinholtweb\datevz\helpers\Text;
use justinholtweb\datevz\models\Settings;

/**
 * The first line of every DATEV file — 31 fields that tell the import which practice, which
 * client, which fiscal year and which format it is about to read.
 *
 * Get this line wrong and nothing else matters: DATEV refuses the file before it looks at a
 * single posting.
 */
abstract class Header
{
    /** `EXTF` marks a file produced outside DATEV. `DTVF` is reserved for DATEV's own exports. */
    public const MARKER = 'EXTF';

    /** DATEV-Format version of the header line itself. */
    public const HEADER_VERSION = 700;

    public const CATEGORY_BOOKINGS = 21;
    public const CATEGORY_DEBTORS = 16;

    public const NAME_BOOKINGS = 'Buchungsstapel';
    public const NAME_DEBTORS = 'Debitoren/Kreditoren';

    /** Finanzbuchführung, as opposed to 2 = Jahresabschluss. */
    public const BOOKING_TYPE_FIBU = 1;

    /**
     * @return array<int, array{value: string, quote: bool}>
     */
    public static function forBookings(
        Settings $settings,
        DateTimeInterface $from,
        DateTimeInterface $to,
        string $description,
        ?string $exportedBy = null,
        ?DateTimeInterface $now = null,
    ): array {
        return self::build(
            settings: $settings,
            category: self::CATEGORY_BOOKINGS,
            formatName: self::NAME_BOOKINGS,
            formatVersion: $settings->formatVersion,
            fiscalYearStart: self::fiscalYearStart($settings, $from),
            from: $from,
            to: $to,
            description: $description,
            exportedBy: $exportedBy,
            now: $now,
        );
    }

    /**
     * Master data carries no fiscal year and no date range: the records are not period-bound.
     *
     * @return array<int, array{value: string, quote: bool}>
     */
    public static function forDebtors(
        Settings $settings,
        string $description,
        ?string $exportedBy = null,
        ?DateTimeInterface $now = null,
    ): array {
        return self::build(
            settings: $settings,
            category: self::CATEGORY_DEBTORS,
            formatName: self::NAME_DEBTORS,
            formatVersion: Fields::DEBTOR_VERSION,
            fiscalYearStart: null,
            from: null,
            to: null,
            description: $description,
            exportedBy: $exportedBy,
            now: $now,
        );
    }

    /**
     * The start of the fiscal year the given date falls in.
     *
     * A Buchungsstapel is read against its fiscal year, and the Belegdatum column carries only a
     * day and a month — so the year the postings land in is the one decided here, not one written
     * on each row.
     */
    public static function fiscalYearStart(Settings $settings, DateTimeInterface $date): DateTime
    {
        $month = min(max($settings->fiscalYearStartMonth, 1), 12);
        $day = min(max($settings->fiscalYearStartDay, 1), 31);
        $year = (int)$date->format('Y');

        $start = self::makeDate($year, $month, $day);

        if ($start > $date) {
            $start = self::makeDate($year - 1, $month, $day);
        }

        return $start;
    }

    /**
     * A calendar date that cannot roll over. `31 February` becomes the last day of February
     * rather than the third of March, which is what `DateTime::createFromFormat()` would do.
     */
    private static function makeDate(int $year, int $month, int $day): DateTime
    {
        $daysInMonth = (int)(new DateTime(sprintf('%04d-%02d-01', $year, $month), new DateTimeZone('UTC')))
            ->format('t');

        $date = new DateTime(
            sprintf('%04d-%02d-%02d 00:00:00', $year, $month, min($day, $daysInMonth)),
            new DateTimeZone('UTC'),
        );

        return $date;
    }

    /**
     * @return array<int, array{value: string, quote: bool}>
     */
    private static function build(
        Settings $settings,
        int $category,
        string $formatName,
        int $formatVersion,
        ?DateTimeInterface $fiscalYearStart,
        ?DateTimeInterface $from,
        ?DateTimeInterface $to,
        string $description,
        ?string $exportedBy,
        ?DateTimeInterface $now,
    ): array {
        $now ??= new DateTime('now', new DateTimeZone('UTC'));

        $text = static fn(?string $value): array => ['value' => Text::clean($value), 'quote' => true];
        $number = static fn(int|string|null $value): array => ['value' => (string)($value ?? ''), 'quote' => false];
        $empty = ['value' => '', 'quote' => false];

        return [
            $text(self::MARKER),                                        //  1 Kennzeichen
            $number(self::HEADER_VERSION),                              //  2 Versionsnummer
            $number($category),                                         //  3 Format-Kategorie
            $text($formatName),                                         //  4 Formatname
            $number($formatVersion),                                    //  5 Formatversion
            $number($now->format('YmdHis') . '000'),                    //  6 Erzeugt am
            $empty,                                                     //  7 Importiert
            $text(Text::truncate(Text::transliterate($settings->origin), 2)), // 8 Herkunft
            $text(Text::truncate((string)$exportedBy, 25)),             //  9 Exportiert von
            $empty,                                                     // 10 Importiert von
            $number($settings->getParsedConsultantNumber()),            // 11 Berater
            $number($settings->getParsedClientNumber()),                // 12 Mandant
            $number($fiscalYearStart?->format('Ymd')),                  // 13 WJ-Beginn
            $number($settings->accountLength),                          // 14 Sachkontenlänge
            $number($from?->format('Ymd')),                             // 15 Datum von
            $number($to?->format('Ymd')),                               // 16 Datum bis
            $text(Text::truncate($description, 30)),                    // 17 Bezeichnung
            $text(Text::truncate($settings->initials, 2)),              // 18 Diktatkürzel
            $number($category === self::CATEGORY_BOOKINGS ? self::BOOKING_TYPE_FIBU : null), // 19 Buchungstyp
            $empty,                                                     // 20 Rechnungslegungszweck
            $number($category === self::CATEGORY_BOOKINGS ? ($settings->lockEntries ? 1 : 0) : null), // 21 Festschreibung
            $text($settings->currency),                                 // 22 WKZ
            $empty,                                                     // 23 reserviert
            $empty,                                                     // 24 Derivatskennzeichen
            $empty,                                                     // 25 reserviert
            $empty,                                                     // 26 reserviert
            $settings->skr !== '' ? $text($settings->skr) : $empty,     // 27 SKR
            $empty,                                                     // 28 Branchenlösung-Id
            $empty,                                                     // 29 reserviert
            $empty,                                                     // 30 reserviert
            $text('Datevz'),                                            // 31 Anwendungsinformation
        ];
    }
}

<?php

namespace justinholtweb\datevz\format;

/**
 * The column layout of the DATEV formats Datevz writes.
 *
 * Everything about a DATEV file is positional: the import maps column 7 to `Konto` because it is
 * column 7, and the heading row exists for humans. So the layout lives here, once, as data — a
 * posting is built as a keyed array and only ever turned into a row by walking this list.
 *
 * Columns Datevz does not populate are still emitted (empty), because the field *count* has to
 * match the format version declared in the header line or DATEV rejects the file. Those carry a
 * null key and cannot be written to by accident.
 *
 * Reference: DATEV-Format, "Buchungsstapel" (Format-Kategorie 21) and "Debitoren/Kreditoren"
 * (Format-Kategorie 16). If a DATEV release moves a column, this array is the only thing to fix.
 */
abstract class Fields
{
    public const TYPE_TEXT = 'text';
    public const TYPE_NUMBER = 'number';
    public const TYPE_DATE = 'date';

    /**
     * Format versions of `Buchungsstapel` this understands, and how many columns each has.
     */
    public const BUCHUNGSSTAPEL_VERSIONS = [
        12 => 121,
        13 => 125,
    ];

    /**
     * Format version of `Debitoren/Kreditoren`, and its column count.
     */
    public const DEBTOR_VERSION = 5;
    public const DEBTOR_FIELD_COUNT = 243;

    /**
     * @return array<int, array{key: string|null, label: string, type: string}>
     */
    public static function buchungsstapel(int $formatVersion = 13): array
    {
        $f = static fn(?string $key, string $label, string $type = self::TYPE_TEXT): array => [
            'key' => $key,
            'label' => $label,
            'type' => $type,
        ];

        $fields = [
            $f('umsatz', 'Umsatz (ohne Soll/Haben-Kz)', self::TYPE_NUMBER),
            $f('sollHaben', 'Soll/Haben-Kennzeichen'),
            $f('currency', 'WKZ Umsatz'),
            $f('rate', 'Kurs', self::TYPE_NUMBER),
            $f('baseAmount', 'Basis-Umsatz', self::TYPE_NUMBER),
            $f('baseCurrency', 'WKZ Basis-Umsatz'),
            $f('account', 'Konto', self::TYPE_NUMBER),
            $f('contraAccount', 'Gegenkonto (ohne BU-Schlüssel)', self::TYPE_NUMBER),
            $f('taxKey', 'BU-Schlüssel'),
            $f('documentDate', 'Belegdatum', self::TYPE_DATE),
            $f('documentField1', 'Belegfeld 1'),
            $f('documentField2', 'Belegfeld 2'),
            $f('discount', 'Skonto', self::TYPE_NUMBER),
            $f('text', 'Buchungstext'),
            $f(null, 'Postensperre', self::TYPE_NUMBER),
            $f(null, 'Diverse Adressnummer'),
            $f(null, 'Geschäftspartnerbank', self::TYPE_NUMBER),
            $f(null, 'Sachverhalt', self::TYPE_NUMBER),
            $f(null, 'Zinssperre', self::TYPE_NUMBER),
            $f('documentLink', 'Beleglink'),
        ];

        for ($i = 1; $i <= 8; $i++) {
            $fields[] = $f('infoType' . $i, 'Beleginfo - Art ' . $i);
            $fields[] = $f('infoContent' . $i, 'Beleginfo - Inhalt ' . $i);
        }

        $fields = array_merge($fields, [
            $f('costCentre1', 'KOST1 - Kostenstelle'),
            $f('costCentre2', 'KOST2 - Kostenstelle'),
            $f(null, 'KOST-Menge', self::TYPE_NUMBER),
            $f('euVatId', 'EU-Mitgliedstaat u. UStID (Bestimmung)'),
            $f('euTaxRate', 'EU-Steuersatz (Bestimmung)', self::TYPE_NUMBER),
            $f(null, 'Abw. Versteuerungsart'),
            $f(null, 'Sachverhalt L+L', self::TYPE_NUMBER),
            $f(null, 'Funktionsergänzung L+L', self::TYPE_NUMBER),
            $f(null, 'BU 49 Hauptfunktionstyp', self::TYPE_NUMBER),
            $f(null, 'BU 49 Funktionsergänzung', self::TYPE_NUMBER),
        ]);

        for ($i = 1; $i <= 20; $i++) {
            $fields[] = $f('extraType' . $i, 'Zusatzinformation - Art ' . $i);
            $fields[] = $f('extraContent' . $i, 'Zusatzinformation - Inhalt ' . $i);
        }

        $fields = array_merge($fields, [
            $f(null, 'Stück', self::TYPE_NUMBER),
            $f(null, 'Gewicht', self::TYPE_NUMBER),
            $f(null, 'Zahlweise', self::TYPE_NUMBER),
            $f(null, 'Forderungsart'),
            $f(null, 'Veranlagungsjahr', self::TYPE_NUMBER),
            $f(null, 'Zugeordnete Fälligkeit', self::TYPE_DATE),
            $f(null, 'Skontotyp', self::TYPE_NUMBER),
            $f('orderNumber', 'Auftragsnummer'),
            $f(null, 'Buchungstyp'),
            $f(null, 'USt-Schlüssel (Anzahlungen)', self::TYPE_NUMBER),
            $f(null, 'EU-Mitgliedstaat (Anzahlungen)'),
            $f(null, 'Sachverhalt L+L (Anzahlungen)', self::TYPE_NUMBER),
            $f(null, 'EU-Steuersatz (Anzahlungen)', self::TYPE_NUMBER),
            $f(null, 'Erlöskonto (Anzahlungen)', self::TYPE_NUMBER),
            $f(null, 'Herkunft-Kz'),
            $f('guid', 'Buchungs GUID'),
            $f(null, 'KOST-Datum', self::TYPE_DATE),
            $f(null, 'SEPA-Mandatsreferenz'),
            $f(null, 'Skontosperre', self::TYPE_NUMBER),
            $f(null, 'Gesellschaftername'),
            $f(null, 'Beteiligtennummer', self::TYPE_NUMBER),
            $f(null, 'Identifikationsnummer'),
            $f(null, 'Zeichnernummer'),
            $f(null, 'Postensperre bis', self::TYPE_DATE),
            $f(null, 'Bezeichnung SoBil-Sachverhalt'),
            $f(null, 'Kennzeichen SoBil-Buchung', self::TYPE_NUMBER),
            $f('locked', 'Festschreibung', self::TYPE_NUMBER),
            $f('serviceDate', 'Leistungsdatum', self::TYPE_DATE),
            $f(null, 'Datum Zuord. Steuerperiode', self::TYPE_DATE),
            $f('dueDate', 'Fälligkeit', self::TYPE_DATE),
            $f('reversal', 'Generalumkehr (GU)'),
            $f('taxRate', 'Steuersatz', self::TYPE_NUMBER),
            $f('country', 'Land'),
            $f('settlementReference', 'Abrechnungsreferenz'),
            $f(null, 'BVV-Position', self::TYPE_NUMBER),
        ]);

        if ($formatVersion >= 13) {
            $fields = array_merge($fields, [
                $f('originVatId', 'EU-Mitgliedstaat u. UStID (Ursprung)'),
                $f('originTaxRate', 'EU-Steuersatz (Ursprung)', self::TYPE_NUMBER),
                $f(null, 'Abw. Skontokonto', self::TYPE_NUMBER),
                $f(null, 'Reserviert'),
            ]);
        }

        return $fields;
    }

    /**
     * `Debitoren/Kreditoren` master data.
     *
     * Only the leading columns carry information a shop can supply; the rest of the 243 are
     * accounting-side settings (dunning, direct debit, tax office data) that belong to the
     * practice, not the store, and are emitted empty.
     *
     * @return array<int, array{key: string|null, label: string, type: string}>
     */
    public static function debtors(int $fieldCount = self::DEBTOR_FIELD_COUNT): array
    {
        $f = static fn(?string $key, string $label, string $type = self::TYPE_TEXT): array => [
            'key' => $key,
            'label' => $label,
            'type' => $type,
        ];

        $fields = [
            $f('account', 'Konto', self::TYPE_NUMBER),
            $f('companyName', 'Name (Adressattyp Unternehmen)'),
            $f(null, 'Unternehmensgegenstand'),
            $f('lastName', 'Name (Adressattyp natürl. Person)'),
            $f('firstName', 'Vorname (Adressattyp natürl. Person)'),
            $f(null, 'Name (Adressattyp keine Angabe)'),
            $f('addresseeType', 'Adressattyp'),
            $f('shortName', 'Kurzbezeichnung'),
            $f('euCountry', 'EU-Land'),
            $f('euVatId', 'EU-UStID'),
            $f(null, 'Anrede'),
            $f(null, 'Titel/Akad. Grad'),
            $f(null, 'Adelstitel'),
            $f(null, 'Namensvorsatz'),
            $f(null, 'Adressart'),
            $f('street', 'Straße'),
            $f(null, 'Postfach'),
            $f('postalCode', 'Postleitzahl'),
            $f('city', 'Ort'),
            $f('country', 'Land'),
            $f(null, 'Versandzusatz'),
            $f('addressExtra', 'Adresszusatz'),
            $f(null, 'Abweichende Anrede'),
            $f(null, 'Abw. Zustellbezeichnung 1'),
            $f(null, 'Abw. Zustellbezeichnung 2'),
            $f(null, 'Kennz. Korrespondenzadresse'),
            $f(null, 'Adresse gültig von', self::TYPE_DATE),
            $f(null, 'Adresse gültig bis', self::TYPE_DATE),
            $f('phone', 'Telefon'),
            $f(null, 'Bemerkung (Telefon)'),
            $f(null, 'Telefon GL'),
            $f(null, 'Bemerkung (Telefon GL)'),
            $f('email', 'E-Mail'),
        ];

        $count = count($fields);

        for ($i = $count + 1; $i <= $fieldCount; $i++) {
            $fields[] = $f(null, 'Feld ' . $i);
        }

        return array_slice($fields, 0, $fieldCount);
    }

    /**
     * The keys a caller may set, for the version given. Anything else is a typo.
     *
     * @return string[]
     */
    public static function writableKeys(array $fields): array
    {
        $keys = [];

        foreach ($fields as $field) {
            if ($field['key'] !== null) {
                $keys[] = $field['key'];
            }
        }

        return $keys;
    }
}

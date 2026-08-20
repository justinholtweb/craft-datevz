<?php

namespace justinholtweb\datevz\helpers;

/**
 * Which countries are in the EU VAT area, and what a VAT identification number from each of them
 * looks like.
 *
 * The format check is deliberately syntactic only. Datevz never calls VIES: a checkout must not
 * depend on a foreign service being up, and by the time an order is being booked the validity of
 * the number at the time of sale is a matter for the invoice, not the export.
 */
abstract class Eu
{
    /**
     * ISO country code => VAT-ID prefix. Greece is the one place they differ: ISO `GR`, VAT `EL`.
     *
     * @var array<string, string>
     */
    public const MEMBER_STATES = [
        'AT' => 'AT', 'BE' => 'BE', 'BG' => 'BG', 'CY' => 'CY', 'CZ' => 'CZ',
        'DE' => 'DE', 'DK' => 'DK', 'EE' => 'EE', 'ES' => 'ES', 'FI' => 'FI',
        'FR' => 'FR', 'GR' => 'EL', 'HR' => 'HR', 'HU' => 'HU', 'IE' => 'IE',
        'IT' => 'IT', 'LT' => 'LT', 'LU' => 'LU', 'LV' => 'LV', 'MT' => 'MT',
        'NL' => 'NL', 'PL' => 'PL', 'PT' => 'PT', 'RO' => 'RO', 'SE' => 'SE',
        'SI' => 'SI', 'SK' => 'SK',
    ];

    /**
     * VAT-ID prefix => body pattern.
     *
     * @var array<string, string>
     */
    private const PATTERNS = [
        'AT' => 'U[0-9]{8}',
        'BE' => '[01][0-9]{9}',
        'BG' => '[0-9]{9,10}',
        'CY' => '[0-9]{8}[A-Z]',
        'CZ' => '[0-9]{8,10}',
        'DE' => '[0-9]{9}',
        'DK' => '[0-9]{8}',
        'EE' => '[0-9]{9}',
        'EL' => '[0-9]{9}',
        'ES' => '[A-Z0-9][0-9]{7}[A-Z0-9]',
        'FI' => '[0-9]{8}',
        'FR' => '[A-Z0-9]{2}[0-9]{9}',
        'HR' => '[0-9]{11}',
        'HU' => '[0-9]{8}',
        'IE' => '([0-9]{7}[A-W][A-I]?|[0-9][A-Z*+][0-9]{5}[A-W])',
        'IT' => '[0-9]{11}',
        'LT' => '([0-9]{9}|[0-9]{12})',
        'LU' => '[0-9]{8}',
        'LV' => '[0-9]{11}',
        'MT' => '[0-9]{8}',
        'NL' => '[0-9]{9}B[0-9]{2}',
        'PL' => '[0-9]{10}',
        'PT' => '[0-9]{9}',
        'RO' => '[0-9]{2,10}',
        'SE' => '[0-9]{12}',
        'SI' => '[0-9]{8}',
        'SK' => '[0-9]{10}',
    ];

    public static function isMemberState(?string $countryCode): bool
    {
        return isset(self::MEMBER_STATES[strtoupper((string)$countryCode)]);
    }

    /**
     * The VAT-ID prefix a country's numbers carry, or null if it is not in the VAT area.
     */
    public static function vatPrefix(?string $countryCode): ?string
    {
        return self::MEMBER_STATES[strtoupper((string)$countryCode)] ?? null;
    }

    /**
     * Strip spaces, dots and dashes and upper-case. Merchants paste VAT IDs in every shape there
     * is; `DE 123 456 789` and `de123456789` are the same number.
     */
    public static function normalizeVatId(?string $vatId): string
    {
        return strtoupper((string)preg_replace('/[^A-Za-z0-9*+]/', '', (string)$vatId));
    }

    /**
     * Whether a VAT ID is syntactically a valid number for some member state.
     */
    public static function isValidVatId(?string $vatId): bool
    {
        $vatId = self::normalizeVatId($vatId);
        $prefix = substr($vatId, 0, 2);
        $pattern = self::PATTERNS[$prefix] ?? null;

        if ($pattern === null) {
            return false;
        }

        return (bool)preg_match('/^' . $pattern . '$/', substr($vatId, 2));
    }

    /**
     * Whether a VAT ID belongs to the given country. A German customer pasting their supplier's
     * Austrian number is not a reverse-charge case, and this is what catches it.
     */
    public static function vatIdMatchesCountry(?string $vatId, ?string $countryCode): bool
    {
        $prefix = self::vatPrefix($countryCode);

        return $prefix !== null
            && str_starts_with(self::normalizeVatId($vatId), $prefix)
            && self::isValidVatId($vatId);
    }
}

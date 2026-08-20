<?php

namespace justinholtweb\datevz\base;

use Craft;

/**
 * How a sale is treated for German VAT. The treatment, together with the tax rate Commerce
 * actually charged, is what decides the revenue account and the BU-Schlüssel.
 */
abstract class Treatment
{
    /** Taxable at home: the store's own country. */
    public const DOMESTIC = 'domestic';

    /** Distance sale to a private customer in another member state, taxed there (One Stop Shop). */
    public const OSS = 'oss';

    /** Business customer in another member state with a valid VAT ID: tax-free supply, reverse charge. */
    public const REVERSE_CHARGE = 'reverse';

    /** Outside the EU: tax-free export. */
    public const EXPORT = 'export';

    /** Tax-free for any other reason — small business under §19 UStG, exempt goods. */
    public const TAX_FREE = 'taxfree';

    /**
     * @return string[]
     */
    public static function all(): array
    {
        return [self::DOMESTIC, self::OSS, self::REVERSE_CHARGE, self::EXPORT, self::TAX_FREE];
    }

    public static function label(string $treatment): string
    {
        return match ($treatment) {
            self::DOMESTIC => Craft::t('datevz', 'Domestic'),
            self::OSS => Craft::t('datevz', 'EU distance sale (OSS)'),
            self::REVERSE_CHARGE => Craft::t('datevz', 'EU business, reverse charge'),
            self::EXPORT => Craft::t('datevz', 'Export (non-EU)'),
            self::TAX_FREE => Craft::t('datevz', 'Tax free'),
            default => $treatment,
        };
    }

    /**
     * Whether the treatment expects German VAT to have been charged. Used by the validator: an
     * order booked as an export that carries 19% tax is one of the two mistakes worth catching,
     * and a domestic order with no tax at all is the other.
     */
    public static function expectsTax(string $treatment): bool
    {
        return $treatment === self::DOMESTIC || $treatment === self::OSS;
    }
}

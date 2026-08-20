<?php

namespace justinholtweb\datevz\models;

use craft\base\Model;
use DateTime;
use DateTimeInterface;
use justinholtweb\datevz\base\Treatment;
use justinholtweb\datevz\helpers\Money;
use justinholtweb\datevz\helpers\Text;

/**
 * One line of a Buchungsstapel: a single booking.
 *
 * Two rules hold for every instance, and the rest of the plugin depends on them:
 *
 * 1. `$amount` is **gross and unsigned**. Direction lives in `$debitCredit`, because that is how
 *    double-entry bookkeeping records it and how DATEV reads it. A negative Umsatz in the file is
 *    not "a refund", it is a rejected import.
 * 2. On an invoice posting, `$account` is always the **debtor**. That makes `signedAmount()` the
 *    customer's receivable movement, so a batch balances against the order total by addition.
 */
class Posting extends Model
{
    public const SOLL = 'S';
    public const HABEN = 'H';

    public const KIND_REVENUE = 'revenue';
    public const KIND_DISCOUNT = 'discount';
    public const KIND_ROUNDING = 'rounding';
    public const KIND_PAYMENT = 'payment';
    public const KIND_FEE = 'fee';
    public const KIND_REFUND = 'refund';

    /** Gross amount, always positive. */
    public float $amount = 0.0;

    /** `S` or `H`, relative to `$account`. */
    public string $debitCredit = self::SOLL;

    public string $account = '';

    public string $contraAccount = '';

    public string $taxKey = '';

    public ?DateTimeInterface $documentDate = null;

    public ?DateTimeInterface $serviceDate = null;

    public string $documentField1 = '';

    public string $documentField2 = '';

    public string $text = '';

    public string $currency = 'EUR';

    public string $costCentre1 = '';

    public string $costCentre2 = '';

    public bool $locked = false;

    /** What produced this line. Never reaches the file; drives the CP preview and the checks. */
    public string $kind = self::KIND_REVENUE;

    public string $treatment = Treatment::DOMESTIC;

    /** The rate Commerce actually charged on this bucket, as a percentage. */
    public float $taxRate = 0.0;

    /** Net and tax behind the gross, kept for the preview and the reconciliation check. */
    public float $netAmount = 0.0;
    public float $taxAmount = 0.0;

    /** Customer VAT ID, for the EU columns. */
    public string $euVatId = '';

    /** Destination country, for OSS and export lines. */
    public string $countryCode = '';

    public ?int $orderId = null;

    public string $orderNumber = '';

    /** Free label shown in the CP preview, e.g. the product or gateway the line came from. */
    public string $source = '';

    /**
     * The receivable movement this posting represents: positive when the customer owes more.
     */
    public function signedAmount(): float
    {
        return $this->debitCredit === self::SOLL ? $this->amount : -$this->amount;
    }

    /**
     * Flip the direction. Used to turn an invoice posting into its reversal.
     */
    public function reversed(): self
    {
        $clone = clone $this;
        $clone->debitCredit = $this->debitCredit === self::SOLL ? self::HABEN : self::SOLL;

        return $clone;
    }

    public function isCredit(): bool
    {
        return $this->debitCredit === self::HABEN;
    }

    /**
     * The posting as a DATEV row, keyed by the field keys in `format\Fields`.
     *
     * @return array<string, string>
     */
    public function toRow(): array
    {
        $row = [
            'umsatz' => Money::formatAbs($this->amount),
            'sollHaben' => $this->debitCredit,
            'currency' => $this->currency,
            'account' => Text::account($this->account),
            'contraAccount' => Text::account($this->contraAccount),
            'taxKey' => $this->taxKey,
            // Belegdatum is day and month only — the year comes from the fiscal year in the
            // header, which is why a batch may not straddle one.
            'documentDate' => $this->documentDate?->format('dm') ?? '',
            'documentField1' => Text::belegfeld($this->documentField1),
            'documentField2' => Text::belegfeld($this->documentField2),
            'text' => Text::buchungstext($this->text),
            'locked' => $this->locked ? '1' : '0',
            'orderNumber' => Text::clean($this->orderNumber),
            'costCentre1' => Text::clean($this->costCentre1),
            'costCentre2' => Text::clean($this->costCentre2),
        ];

        if ($this->serviceDate !== null) {
            $row['serviceDate'] = $this->serviceDate->format('dmY');
        }

        // The EU columns only mean anything on a cross-border supply. Filling them in on a
        // domestic sale is how a batch acquires phantom intra-community turnover.
        if ($this->treatment === Treatment::OSS || $this->treatment === Treatment::REVERSE_CHARGE) {
            if ($this->euVatId !== '') {
                $row['euVatId'] = $this->euVatId;
            }

            if ($this->taxRate > 0) {
                $row['euTaxRate'] = Money::formatRate($this->taxRate);
            }
        }

        if ($this->countryCode !== '' && $this->treatment !== Treatment::DOMESTIC) {
            $row['country'] = strtoupper($this->countryCode);
        }

        return $row;
    }

    /**
     * A short human description, for the CP preview and the log.
     */
    public function describe(): string
    {
        return sprintf(
            '%s %s %s → %s %s',
            $this->debitCredit,
            Money::format($this->amount),
            $this->account !== '' ? $this->account : '?',
            $this->contraAccount !== '' ? $this->contraAccount : '?',
            $this->taxKey !== '' ? '(BU ' . $this->taxKey . ')' : '',
        );
    }

    /**
     * @inheritdoc
     */
    public function rules(): array
    {
        return [
            [['account', 'contraAccount'], 'required'],
            [['account', 'contraAccount'], 'match', 'pattern' => '/^\d+$/'],
            [['debitCredit'], 'in', 'range' => [self::SOLL, self::HABEN]],
            [['amount'], 'number', 'min' => 0],
            [['documentDate'], 'required'],
        ];
    }

    /**
     * @inheritdoc
     */
    public function datetimeAttributes(): array
    {
        return ['documentDate', 'serviceDate'];
    }

    /**
     * Convenience for building fixtures and previews.
     */
    public static function make(array $config): self
    {
        $posting = new self();

        foreach ($config as $key => $value) {
            if ($key === 'documentDate' && is_string($value)) {
                $value = new DateTime($value);
            }

            $posting->$key = $value;
        }

        return $posting;
    }
}

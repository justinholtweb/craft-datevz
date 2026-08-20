<?php

namespace justinholtweb\datevz\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;
use justinholtweb\datevz\base\Treatment;
use justinholtweb\datevz\format\Csv;
use justinholtweb\datevz\format\Fields;
use justinholtweb\datevz\Plugin;

/**
 * Datevz settings.
 *
 * Nothing here is marked `required`. Craft validates plugin settings wholesale, so a required
 * field makes a fresh install unable to save the screen it is supposed to fill in — and the
 * consultant and client numbers arrive from the tax practice days after the plugin does.
 *
 * The accounts are presets, not gospel. Every number can be edited, because the chart of accounts
 * belongs to the practice: two shops on SKR03 can legitimately book revenue to different
 * accounts, and only their Steuerberater knows which.
 */
class Settings extends Model
{
    public const SKR03 = '03';
    public const SKR04 = '04';
    public const SKR_CUSTOM = '';

    public const DEBTOR_COLLECTIVE = 'collective';
    public const DEBTOR_PER_CUSTOMER = 'perCustomer';

    public const DISCOUNT_NET = 'net';
    public const DISCOUNT_SEPARATE = 'separate';

    // Practice and header
    // -------------------------------------------------------------------------

    /** Beraternummer. Env-parseable. */
    public string $consultantNumber = '';

    /** Mandantennummer. Env-parseable. */
    public string $clientNumber = '';

    /** Month the fiscal year starts in, 1–12. A calendar year for almost everyone. */
    public int $fiscalYearStartMonth = 1;

    /** Day of that month the fiscal year starts on. */
    public int $fiscalYearStartDay = 1;

    /** Sachkontenlänge, 4–8. Debtor accounts are always one digit longer. */
    public int $accountLength = 4;

    /** `03`, `04`, or empty for a chart of accounts that is neither. */
    public string $skr = self::SKR03;

    /** Buchungsstapel format version. See Fields::BUCHUNGSSTAPEL_VERSIONS. */
    public int $formatVersion = 13;

    /** `cp1252` or `utf8-bom`. */
    public string $encoding = Csv::ENCODING_CP1252;

    public string $currency = 'EUR';

    /** Festschreibung: mark the postings as final so DATEV will not let them be edited. */
    public bool $lockEntries = false;

    /** Diktatkürzel — the practice's shorthand for whoever prepared the batch. */
    public string $initials = '';

    /** Herkunftskennzeichen, two characters. `RE` is the conventional value for an external system. */
    public string $origin = 'RE';

    /** Name written into the header's "exported by" field. Blank uses the signed-in user. */
    public string $exportedBy = '';

    // Scope
    // -------------------------------------------------------------------------

    /**
     * Order status handles to export. Empty exports every completed order in the range.
     *
     * @var string[]
     */
    public array $orderStatusHandles = [];

    /**
     * The country the shop supplies from. Blank derives it from the Commerce store's location
     * address, which is where a correctly configured shop already states it.
     */
    public string $homeCountry = '';

    /** Treat an EU B2B order with a valid VAT ID as a tax-free intra-community supply. */
    public bool $reverseChargeEnabled = true;

    /** Book EU distance sales to their destination country's OSS account (Pro). */
    public bool $ossEnabled = false;

    /** `dateOrdered` or `datePaid` — which date the Belegdatum and the range filter use. */
    public string $documentDateSource = 'dateOrdered';

    /** Which order identifier goes into Belegfeld 1. */
    public string $documentNumberSource = 'reference';

    /** Object template rendered against the order for the Buchungstext (60 characters). */
    public string $bookingTextTemplate = 'Shop {{ object.reference }}';

    /** Object templates for the two cost centre columns (Pro). */
    public string $costCentre1Template = '';
    public string $costCentre2Template = '';

    /** Post the payments as well as the invoices (Pro). */
    public bool $postPayments = false;

    /** Post refunds as reversing entries (Pro). */
    public bool $postRefunds = false;

    /** A refund also reverses the revenue, as a credit note does. Off leaves only the money movement (Pro). */
    public bool $refundPostsCreditNote = true;

    /** Post gateway fees to their own account when the transaction records one (Pro). */
    public bool $postGatewayFees = false;

    /** `net` folds a discount into the revenue line; `separate` books it to its own account. */
    public string $discountHandling = self::DISCOUNT_NET;

    /** Give shipping its own revenue account instead of the goods account for the same rate. */
    public bool $separateShippingRevenue = false;

    // Debtors
    // -------------------------------------------------------------------------

    /** `collective` books everything to one account; `perCustomer` allocates a number each. */
    public string $debtorMode = self::DEBTOR_COLLECTIVE;

    public string $collectiveDebtorAccount = '';

    /** Allocation range for per-customer debtor numbers (Pro). */
    public int $debtorRangeStart = 10000;
    public int $debtorRangeEnd = 69999;

    // Accounts
    // -------------------------------------------------------------------------

    /** Revenue accounts by treatment. Rate-dependent ones are keyed `standard` / `reduced` / `zero`. */
    public string $accountRevenueStandard = '';
    public string $accountRevenueReduced = '';
    public string $accountRevenueZero = '';
    public string $accountRevenueEu = '';
    public string $accountRevenueExport = '';
    public string $accountRevenueTaxFree = '';

    /** Optional shipping revenue accounts, used when `separateShippingRevenue` is on. */
    public string $accountShippingStandard = '';
    public string $accountShippingReduced = '';

    public string $accountDiscount = '';
    public string $accountRounding = '';
    public string $accountFees = '';

    /** BU-Schlüssel per treatment. Empty means the account is an Automatikkonto and carries its own. */
    public string $taxKeyStandard = '';
    public string $taxKeyReduced = '';
    public string $taxKeyZero = '';
    public string $taxKeyEu = '';
    public string $taxKeyExport = '';
    public string $taxKeyTaxFree = '';

    /**
     * One Stop Shop: destination country code => `['account' => …, 'taxKey' => …]` (Pro).
     *
     * @var array<string, array{account?: string, taxKey?: string}>
     */
    public array $ossAccounts = [];

    /**
     * Gateway id or handle => money account for payments (Pro).
     *
     * @var array<string, string>
     */
    public array $paymentAccounts = [];

    /** Money account used when a gateway has no mapping of its own. */
    public string $accountPaymentDefault = '';

    /**
     * Per-product account rules, first match wins (Pro). Each row is
     * `['match' => productType|sku|category|shippingMethod, 'value' => …, 'account' => …, 'taxKey' => …]`.
     *
     * @var array<int, array<string, string>>
     */
    private array $_accountRules = [];

    // Behaviour
    // -------------------------------------------------------------------------

    /** Refuse to export an order that has already been exported unless it is forced. */
    public bool $preventReExport = true;

    /** Cents of difference between the postings and the order total that may be booked to the rounding account. */
    public float $roundingTolerance = 0.02;

    public bool $loggingEnabled = true;

    /** Days of log history to keep. 0 keeps everything. */
    public int $logRetentionDays = 90;

    /**
     * @inheritdoc
     */
    public function rules(): array
    {
        return [
            [['accountLength'], 'integer', 'min' => 4, 'max' => 8],
            [['fiscalYearStartMonth'], 'integer', 'min' => 1, 'max' => 12],
            [['fiscalYearStartDay'], 'integer', 'min' => 1, 'max' => 31],
            [['debtorRangeStart', 'debtorRangeEnd'], 'integer', 'min' => 1],
            [['logRetentionDays'], 'integer', 'min' => 0],
            [['roundingTolerance'], 'number', 'min' => 0],
            [['formatVersion'], 'in', 'range' => array_keys(Fields::BUCHUNGSSTAPEL_VERSIONS)],
            [['encoding'], 'in', 'range' => Csv::encodings()],
            [['skr'], 'in', 'range' => [self::SKR03, self::SKR04, self::SKR_CUSTOM]],
            [['debtorMode'], 'in', 'range' => [self::DEBTOR_COLLECTIVE, self::DEBTOR_PER_CUSTOMER]],
            [['discountHandling'], 'in', 'range' => [self::DISCOUNT_NET, self::DISCOUNT_SEPARATE]],
            [['documentDateSource'], 'in', 'range' => ['dateOrdered', 'datePaid']],
            [['documentNumberSource'], 'in', 'range' => ['reference', 'number', 'shortNumber', 'id']],
            [['origin'], 'string', 'max' => 2],
            [['currency'], 'string', 'max' => 3],
            [['debtorRangeEnd'], 'compare', 'compareAttribute' => 'debtorRangeStart', 'operator' => '>='],
            [
                [
                    'orderStatusHandles', 'ossAccounts', 'paymentAccounts', 'accountRules', 'homeCountry',
                    'consultantNumber', 'clientNumber', 'exportedBy', 'initials',
                    'bookingTextTemplate', 'costCentre1Template', 'costCentre2Template',
                ],
                'safe',
            ],
        ];
    }

    /**
     * @inheritdoc
     *
     * `accountRules` is backed by a private property so the editable table's row format can be
     * normalised on the way in. Craft persists settings by walking `attributes()`, so a property
     * Yii cannot see is a setting that silently never saves.
     */
    public function attributes(): array
    {
        return array_merge(parent::attributes(), ['accountRules']);
    }

    /**
     * @param mixed $value
     */
    public function setAccountRules(mixed $value): void
    {
        if (!is_array($value)) {
            $this->_accountRules = [];
            return;
        }

        $rules = [];

        foreach ($value as $row) {
            if (!is_array($row)) {
                continue;
            }

            $match = trim((string)($row['match'] ?? ''));
            $matchValue = trim((string)($row['value'] ?? ''));
            $account = trim((string)($row['account'] ?? ''));

            // A rule with no target account is not a rule, it is a half-filled table row.
            if ($match === '' || $matchValue === '' || $account === '') {
                continue;
            }

            $rules[] = [
                'match' => $match,
                'value' => $matchValue,
                'account' => $account,
                'taxKey' => trim((string)($row['taxKey'] ?? '')),
            ];
        }

        $this->_accountRules = $rules;
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function getAccountRules(): array
    {
        return $this->_accountRules;
    }

    public function getParsedConsultantNumber(): string
    {
        return trim((string)App::parseEnv($this->consultantNumber));
    }

    public function getParsedClientNumber(): string
    {
        return trim((string)App::parseEnv($this->clientNumber));
    }

    /**
     * Debtor and creditor accounts are one digit longer than the Sachkonten. Getting this wrong
     * is the single most common reason a DATEV import rejects an otherwise fine batch.
     */
    public function getDebtorAccountLength(): int
    {
        return $this->accountLength + 1;
    }

    /**
     * Whether the practice details needed for a valid header line are present.
     */
    public function hasPracticeDetails(): bool
    {
        return $this->getParsedConsultantNumber() !== '' && $this->getParsedClientNumber() !== '';
    }

    /**
     * The money account a gateway's payments land on.
     */
    public function getPaymentAccount(?string $gatewayHandle, ?int $gatewayId = null): string
    {
        foreach ([$gatewayHandle, $gatewayId !== null ? (string)$gatewayId : null] as $key) {
            if ($key !== null && !empty($this->paymentAccounts[$key])) {
                return (string)$this->paymentAccounts[$key];
            }
        }

        return $this->accountPaymentDefault;
    }

    /**
     * The OSS account configured for a destination country, if any.
     *
     * @return array{account: string, taxKey: string}
     */
    public function getOssMapping(?string $countryCode): array
    {
        $row = $this->ossAccounts[strtoupper((string)$countryCode)] ?? [];

        return [
            'account' => (string)($row['account'] ?? ''),
            'taxKey' => (string)($row['taxKey'] ?? ''),
        ];
    }

    /**
     * Effective log retention. Lite has no log screen, so it keeps a short tail rather than
     * letting the table grow forever somewhere nobody can see it.
     */
    public function getEffectiveLogRetentionDays(): int
    {
        $plugin = Plugin::getInstance();

        if ($plugin !== null && !$plugin->isPro()) {
            return 14;
        }

        return $this->logRetentionDays;
    }

    /**
     * @inheritdoc
     */
    public function attributeLabels(): array
    {
        return [
            'consultantNumber' => Craft::t('datevz', 'Consultant number (Berater)'),
            'clientNumber' => Craft::t('datevz', 'Client number (Mandant)'),
            'accountLength' => Craft::t('datevz', 'Account length (Sachkontenlänge)'),
            'skr' => Craft::t('datevz', 'Chart of accounts'),
            'lockEntries' => Craft::t('datevz', 'Lock entries (Festschreibung)'),
            'collectiveDebtorAccount' => Craft::t('datevz', 'Collective debtor account'),
            'accountRevenueStandard' => Craft::t('datevz', 'Revenue, standard rate'),
            'accountRevenueReduced' => Craft::t('datevz', 'Revenue, reduced rate'),
        ];
    }

    /**
     * Treatments in the order the settings screen lists them.
     *
     * @return string[]
     */
    public function treatments(): array
    {
        return Treatment::all();
    }
}

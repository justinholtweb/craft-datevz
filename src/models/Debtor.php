<?php

namespace justinholtweb\datevz\models;

use craft\base\Model;
use DateTimeInterface;
use justinholtweb\datevz\helpers\Eu;
use justinholtweb\datevz\helpers\Text;
use justinholtweb\datevz\Plugin;

/**
 * A customer as the bookkeeping sees them: an account number and the master data behind it.
 */
class Debtor extends Model
{
    /** DATEV's Adressattyp: 1 = a person, 2 = a company. */
    public const ADDRESSEE_PERSON = '1';
    public const ADDRESSEE_COMPANY = '2';

    public ?int $id = null;
    public string $account = '';
    public ?int $customerId = null;
    public ?string $email = null;
    public ?string $name = null;
    public ?string $companyName = null;
    public ?string $firstName = null;
    public ?string $lastName = null;
    public ?string $street = null;
    public ?string $postalCode = null;
    public ?string $city = null;
    public ?string $countryCode = null;
    public ?string $vatId = null;
    public ?string $phone = null;
    public DateTimeInterface|string|null $dateExported = null;
    public DateTimeInterface|string|null $dateCreated = null;
    public DateTimeInterface|string|null $dateUpdated = null;

    public function rules(): array
    {
        return [
            [['account'], 'required'],
            [['account'], 'match', 'pattern' => '/^\d+$/'],
            [['email'], 'email', 'skipOnEmpty' => true],
            [['countryCode'], 'string', 'max' => 2],
            [
                ['account'],
                'string',
                'length' => Plugin::getInstance()?->getSettings()->getDebtorAccountLength() ?? 5,
                'when' => static fn(): bool => Plugin::getInstance()?->getSettings()->debtorMode === Settings::DEBTOR_PER_CUSTOMER,
                'message' => 'Debtor accounts must be one digit longer than the Sachkonten.',
            ],
        ];
    }

    public function isCompany(): bool
    {
        return trim((string)$this->companyName) !== '';
    }

    public function displayName(): string
    {
        foreach ([$this->companyName, $this->name, trim($this->firstName . ' ' . $this->lastName), $this->email] as $candidate) {
            if (trim((string)$candidate) !== '') {
                return (string)$candidate;
            }
        }

        return $this->account;
    }

    /**
     * The master-data row, keyed by the field keys in `format\Fields::debtors()`.
     *
     * DATEV splits a VAT ID in two here — the country prefix in its own column, the number in
     * another — unlike the booking format, which wants the whole thing in one.
     *
     * @return array<string, string>
     */
    public function toDatevRow(): array
    {
        $vatId = Eu::normalizeVatId($this->vatId);
        $prefix = substr($vatId, 0, 2);
        $isKnownPrefix = in_array($prefix, Eu::MEMBER_STATES, true);

        return array_filter([
            'account' => Text::account($this->account),
            'companyName' => $this->isCompany() ? Text::truncate(Text::clean($this->companyName), 50) : '',
            'lastName' => !$this->isCompany() ? Text::truncate(Text::clean($this->lastName ?: $this->name), 30) : '',
            'firstName' => !$this->isCompany() ? Text::truncate(Text::clean($this->firstName), 30) : '',
            'addresseeType' => $this->isCompany() ? self::ADDRESSEE_COMPANY : self::ADDRESSEE_PERSON,
            'shortName' => Text::truncate(Text::clean($this->displayName()), 15),
            'euCountry' => $isKnownPrefix ? $prefix : '',
            'euVatId' => $isKnownPrefix ? substr($vatId, 2) : '',
            'street' => Text::truncate(Text::clean($this->street), 36),
            'postalCode' => Text::truncate(Text::clean($this->postalCode), 10),
            'city' => Text::truncate(Text::clean($this->city), 30),
            'country' => strtoupper((string)$this->countryCode),
            'email' => Text::truncate(Text::clean($this->email), 60),
            'phone' => Text::truncate(Text::clean($this->phone), 60),
        ], static fn(string $value): bool => $value !== '');
    }
}

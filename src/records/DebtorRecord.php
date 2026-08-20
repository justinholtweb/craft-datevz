<?php

namespace justinholtweb\datevz\records;

use craft\db\ActiveRecord;
use justinholtweb\datevz\db\Table;

/**
 * A customer's debtor account.
 *
 * The number is allocated once and never reused, even if the customer is deleted: a personal
 * account number that comes back under a different name turns a year of bookkeeping into a
 * puzzle.
 *
 * @property int $id
 * @property string $account
 * @property int|null $customerId
 * @property string|null $email
 * @property string|null $name
 * @property string|null $companyName
 * @property string|null $firstName
 * @property string|null $lastName
 * @property string|null $street
 * @property string|null $postalCode
 * @property string|null $city
 * @property string|null $countryCode
 * @property string|null $vatId
 * @property string|null $phone
 * @property string|null $dateExported
 */
class DebtorRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Table::DEBTORS;
    }
}

<?php

namespace justinholtweb\datevz\records;

use craft\db\ActiveRecord;
use justinholtweb\datevz\db\Table;

/**
 * What Datevz knows about an order's bookkeeping: when it was last exported, in which batch, and
 * what the postings came to at the time.
 *
 * @property int $orderId
 * @property int|null $batchId
 * @property string|null $dateExported
 * @property int $exportCount
 * @property string|null $postedTotal
 * @property string|null $debtorAccount
 * @property string|null $treatment
 */
class OrderStateRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Table::ORDERSTATE;
    }

    public static function primaryKey(): array
    {
        return ['orderId'];
    }
}

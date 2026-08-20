<?php

namespace justinholtweb\datevz\records;

use craft\db\ActiveRecord;
use justinholtweb\datevz\db\Table;

/**
 * Which orders went into which batch. The unique index on `(batchId, orderId)` is what stops the
 * same order being written into one batch twice; the index on `orderId` is what makes "has this
 * been exported?" a lookup rather than a scan of stored file contents.
 *
 * @property int $id
 * @property int $batchId
 * @property int $orderId
 * @property string $amount
 */
class BatchOrderRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Table::BATCHORDERS;
    }
}

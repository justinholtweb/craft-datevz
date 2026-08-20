<?php

namespace justinholtweb\datevz\records;

use craft\db\ActiveRecord;
use justinholtweb\datevz\db\Table;

/**
 * @property int $id
 * @property string $action
 * @property string $level
 * @property string|null $summary
 * @property string|null $message
 * @property string|null $context
 * @property int|null $batchId
 * @property int|null $userId
 */
class LogRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Table::LOG;
    }
}

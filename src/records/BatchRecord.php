<?php

namespace justinholtweb\datevz\records;

use craft\db\ActiveRecord;
use justinholtweb\datevz\db\Table;

/**
 * An exported file, kept whole.
 *
 * The content is stored rather than regenerated on demand, and that is deliberate: once a batch
 * has gone to the tax practice, what it contained is a matter of record. Regenerating it later
 * against changed settings, changed prices or a changed chart of accounts would quietly produce a
 * different file under the same name.
 *
 * @property int $id
 * @property string $type
 * @property string $name
 * @property string $fileName
 * @property string $encoding
 * @property int $formatVersion
 * @property string|null $dateFrom
 * @property string|null $dateTo
 * @property int $orderCount
 * @property int $lineCount
 * @property string $totalAmount
 * @property string $checksum
 * @property string $content
 * @property string|null $problems
 * @property string|null $settingsSnapshot
 * @property int|null $createdBy
 */
class BatchRecord extends ActiveRecord
{
    public const TYPE_BOOKINGS = 'bookings';
    public const TYPE_DEBTORS = 'debtors';

    public static function tableName(): string
    {
        return Table::BATCHES;
    }
}

<?php

namespace justinholtweb\datevz\db;

/**
 * Datevz's database tables.
 */
abstract class Table
{
    public const BATCHES = '{{%datevz_batches}}';
    public const BATCHORDERS = '{{%datevz_batchorders}}';
    public const ORDERSTATE = '{{%datevz_orderstate}}';
    public const DEBTORS = '{{%datevz_debtors}}';
    public const LOG = '{{%datevz_log}}';
}

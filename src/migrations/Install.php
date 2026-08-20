<?php

namespace justinholtweb\datevz\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use justinholtweb\datevz\db\Table;

/**
 * Datevz install migration.
 */
class Install extends Migration
{
    public function safeUp(): bool
    {
        $this->createTables();
        $this->createIndexes();
        $this->addForeignKeys();

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::LOG);
        $this->dropTableIfExists(Table::ORDERSTATE);
        $this->dropTableIfExists(Table::BATCHORDERS);
        $this->dropTableIfExists(Table::DEBTORS);
        $this->dropTableIfExists(Table::BATCHES);

        return true;
    }

    private function createTables(): void
    {
        $this->createTable(Table::BATCHES, [
            'id' => $this->primaryKey(),
            'type' => $this->string(16)->notNull()->defaultValue('bookings'),
            'name' => $this->string(255)->notNull(),
            'fileName' => $this->string(255)->notNull(),
            'encoding' => $this->string(16)->notNull()->defaultValue('cp1252'),
            'formatVersion' => $this->integer()->notNull()->defaultValue(13),
            'dateFrom' => $this->dateTime(),
            'dateTo' => $this->dateTime(),
            'orderCount' => $this->integer()->notNull()->defaultValue(0),
            'lineCount' => $this->integer()->notNull()->defaultValue(0),
            // Money is stored as a decimal, never a float: a batch total that drifts is a batch
            // total nobody can reconcile against the file.
            'totalAmount' => $this->decimal(16, 2)->notNull()->defaultValue(0),
            // sha256 of the file exactly as it was downloaded, so a merchant can prove the copy
            // the practice holds is the copy Datevz produced.
            'checksum' => $this->char(64)->notNull(),
            'content' => $this->mediumText(),
            'problems' => $this->text(),
            'settingsSnapshot' => $this->text(),
            'createdBy' => $this->integer(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::BATCHORDERS, [
            'id' => $this->primaryKey(),
            'batchId' => $this->integer()->notNull(),
            'orderId' => $this->integer()->notNull(),
            'amount' => $this->decimal(14, 2)->notNull()->defaultValue(0),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::ORDERSTATE, [
            'orderId' => $this->integer()->notNull(),
            'batchId' => $this->integer(),
            'dateExported' => $this->dateTime(),
            'exportCount' => $this->integer()->notNull()->defaultValue(0),
            'postedTotal' => $this->decimal(14, 2),
            'debtorAccount' => $this->string(16),
            'treatment' => $this->string(16),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
            'PRIMARY KEY([[orderId]])',
        ]);

        $this->createTable(Table::DEBTORS, [
            'id' => $this->primaryKey(),
            'account' => $this->string(16)->notNull(),
            'customerId' => $this->integer(),
            'email' => $this->string(255),
            'name' => $this->string(255),
            'companyName' => $this->string(255),
            'firstName' => $this->string(255),
            'lastName' => $this->string(255),
            'street' => $this->string(255),
            'postalCode' => $this->string(32),
            'city' => $this->string(255),
            'countryCode' => $this->string(2),
            'vatId' => $this->string(32),
            'phone' => $this->string(64),
            'dateExported' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::LOG, [
            'id' => $this->primaryKey(),
            'action' => $this->string(32)->notNull(),
            'level' => $this->string(16)->notNull()->defaultValue('info'),
            'summary' => $this->string(255),
            'message' => $this->text(),
            'context' => $this->mediumText(),
            'batchId' => $this->integer(),
            'userId' => $this->integer(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    private function createIndexes(): void
    {
        $this->createIndex(null, Table::BATCHES, ['type'], false);
        $this->createIndex(null, Table::BATCHES, ['dateCreated'], false);

        // An order may appear in a batch once. This index is that guarantee, not a convention.
        $this->createIndex(null, Table::BATCHORDERS, ['batchId', 'orderId'], true);
        $this->createIndex(null, Table::BATCHORDERS, ['orderId'], false);

        // Debtor numbers are personal accounts: two customers sharing one is unrecoverable.
        $this->createIndex(null, Table::DEBTORS, ['account'], true);
        $this->createIndex(null, Table::DEBTORS, ['customerId'], false);
        $this->createIndex(null, Table::DEBTORS, ['email'], false);

        $this->createIndex(null, Table::LOG, ['action'], false);
        $this->createIndex(null, Table::LOG, ['level'], false);
        $this->createIndex(null, Table::LOG, ['dateCreated'], false);
    }

    private function addForeignKeys(): void
    {
        $this->addForeignKey(null, Table::BATCHORDERS, ['batchId'], Table::BATCHES, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, Table::BATCHORDERS, ['orderId'], CraftTable::ELEMENTS, ['id'], 'CASCADE', null);
        $this->addForeignKey(null, Table::ORDERSTATE, ['orderId'], CraftTable::ELEMENTS, ['id'], 'CASCADE', null);
        // A batch may be deleted while its orders live on; the state row keeps its history and
        // simply loses the link.
        $this->addForeignKey(null, Table::ORDERSTATE, ['batchId'], Table::BATCHES, ['id'], 'SET NULL', null);
        // Customers are users, and a deleted user must not take their debtor number with them —
        // the number stays allocated so it can never be handed to somebody else.
        $this->addForeignKey(null, Table::DEBTORS, ['customerId'], CraftTable::USERS, ['id'], 'SET NULL', null);
        $this->addForeignKey(null, Table::LOG, ['batchId'], Table::BATCHES, ['id'], 'SET NULL', null);
    }
}

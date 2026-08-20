<?php

namespace justinholtweb\datevz\services;

use Craft;
use craft\base\Component;
use craft\commerce\elements\Order;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use DateTime;
use DateTimeInterface;
use justinholtweb\datevz\db\Table;
use justinholtweb\datevz\format\Csv;
use justinholtweb\datevz\format\Fields;
use justinholtweb\datevz\format\Header;
use justinholtweb\datevz\format\Writer;
use justinholtweb\datevz\helpers\Money;
use justinholtweb\datevz\models\Batch;
use justinholtweb\datevz\models\Debtor;
use justinholtweb\datevz\models\PostingSet;
use justinholtweb\datevz\models\Settings;
use justinholtweb\datevz\Plugin;
use justinholtweb\datevz\records\BatchRecord;
use Throwable;

/**
 * Selecting orders, previewing what they would post, and turning that into a stored file.
 *
 * A preview and an export take the same path — `preview()` is `create()` without the writing —
 * so the merchant cannot be shown one thing and send another.
 */
class Batches extends Component
{
    /**
     * Orders in scope.
     *
     * @param array<string, mixed> $criteria
     * @return Order[]
     */
    public function findOrders(array $criteria = []): array
    {
        $settings = Plugin::getInstance()->getSettings();

        $query = Order::find()
            ->isCompleted(true)
            ->limit($criteria['limit'] ?? null)
            ->orderBy(['commerce_orders.dateOrdered' => SORT_ASC, 'elements.id' => SORT_ASC]);

        if (!empty($criteria['orderIds'])) {
            $query->id($criteria['orderIds']);
        }

        if (!empty($criteria['storeId'])) {
            $query->storeId((int)$criteria['storeId']);
        }

        $statuses = $criteria['statuses'] ?? $settings->orderStatusHandles;

        if (!empty($statuses)) {
            $query->orderStatus($statuses);
        }

        $from = $criteria['from'] ?? null;
        $to = $criteria['to'] ?? null;

        if ($from instanceof DateTimeInterface || $to instanceof DateTimeInterface) {
            $conditions = [];

            if ($from instanceof DateTimeInterface) {
                $conditions[] = '>= ' . Db::prepareDateForDb($from);
            }

            if ($to instanceof DateTimeInterface) {
                $conditions[] = '<= ' . Db::prepareDateForDb($to);
            }

            // The date the postings are dated on is the date the range has to filter on, or a
            // batch labelled "March" quietly contains a February order paid in March.
            if ($settings->documentDateSource === 'datePaid') {
                $query->datePaid(['and', ...$conditions]);
            } else {
                $query->dateOrdered(['and', ...$conditions]);
            }
        }

        $orders = $query->all();

        if (empty($criteria['includeExported'])) {
            $exported = $this->exportedOrderIds(array_map(static fn(Order $order): int => (int)$order->id, $orders));

            $orders = array_values(array_filter(
                $orders,
                static fn(Order $order): bool => !isset($exported[(int)$order->id]),
            ));
        }

        return $orders;
    }

    /**
     * What an export would contain, without writing anything.
     *
     * @param array<string, mixed> $criteria
     * @return array{orders: Order[], sets: PostingSet[], problems: array<int, array<string, mixed>>, totals: array<string, float|int>}
     */
    public function preview(array $criteria = []): array
    {
        $plugin = Plugin::getInstance();
        $orders = $this->findOrders($criteria);
        $sets = [];

        foreach ($orders as $order) {
            $sets[] = $plugin->getPostings()->buildForOrder($order);
        }

        $problems = array_merge(
            $plugin->getValidation()->settingsProblems(),
            $plugin->getValidation()->batchProblems($sets),
        );

        return [
            'orders' => $orders,
            'sets' => $sets,
            'problems' => $problems,
            'totals' => $this->totals($sets),
        ];
    }

    /**
     * @param PostingSet[] $sets
     * @return array<string, float|int>
     */
    public function totals(array $sets): array
    {
        $grossCents = 0;
        $taxCents = 0;
        $lines = 0;

        foreach ($sets as $set) {
            $grossCents += Money::cents($set->invoiceTotal());
            $taxCents += Money::cents($set->taxTotal());
            $lines += $set->count();
        }

        return [
            'orders' => count($sets),
            'lines' => $lines,
            'gross' => Money::fromCents($grossCents),
            'tax' => Money::fromCents($taxCents),
        ];
    }

    /**
     * Build and store a Buchungsstapel.
     *
     * Refuses outright when anything in the batch is an error: a DATEV import is not a place to
     * find out that six orders have no account mapped. `$options['force']` overrides that for a
     * merchant who has decided otherwise, and the decision is recorded in the log.
     *
     * @param array<string, mixed> $criteria
     * @param array<string, mixed> $options
     * @return array{batch: Batch|null, preview: array<string, mixed>}
     */
    public function create(array $criteria = [], array $options = []): array
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $preview = $this->preview($criteria);

        /** @var PostingSet[] $sets */
        $sets = $preview['sets'];
        $errors = array_values(array_filter(
            $preview['problems'],
            static fn(array $problem): bool => ($problem['level'] ?? '') === PostingSet::ERROR,
        ));

        if ($errors !== [] && empty($options['force'])) {
            $plugin->getLog()->error('export', Craft::t('datevz', 'Export refused: {count} problems.', [
                'count' => count($errors),
            ]), null, ['problems' => $errors]);

            return ['batch' => null, 'preview' => $preview];
        }

        $rows = [];

        foreach ($sets as $set) {
            foreach ($set->toRows() as $row) {
                $rows[] = $row;
            }
        }

        $fields = Fields::buchungsstapel($settings->formatVersion);
        $rowProblems = $plugin->getValidation()->rowProblems($rows, $fields);

        if ($rowProblems !== []) {
            $preview['problems'] = array_merge($preview['problems'], $rowProblems);

            if (empty($options['force'])) {
                $plugin->getLog()->error('export', Craft::t('datevz', 'Export refused: the rows would not import.'), null, [
                    'problems' => $rowProblems,
                ]);

                return ['batch' => null, 'preview' => $preview];
            }
        }

        [$from, $to] = $this->range($sets, $criteria);
        $name = (string)($options['name'] ?? Craft::t('datevz', 'Bookings {from} - {to}', [
            'from' => $from->format('d.m.Y'),
            'to' => $to->format('d.m.Y'),
        ]));

        $content = Writer::build(
            Header::forBookings(
                $settings,
                $from,
                $to,
                $name,
                $options['exportedBy'] ?? $this->exportedBy($settings),
            ),
            $fields,
            $rows,
        );

        $batch = new Batch();
        $batch->type = BatchRecord::TYPE_BOOKINGS;
        $batch->name = $name;
        $batch->fileName = $this->fileName('EXTF_Buchungsstapel', $from, $to);
        $batch->encoding = $settings->encoding;
        $batch->formatVersion = $settings->formatVersion;
        $batch->dateFrom = $from;
        $batch->dateTo = $to;
        $batch->orderCount = count($sets);
        $batch->lineCount = count($rows);
        $batch->totalAmount = (float)$preview['totals']['gross'];
        $batch->content = $content;
        $batch->checksum = hash('sha256', $batch->encodedContent());
        $batch->problems = $preview['problems'];
        $batch->settingsSnapshot = $this->snapshot($settings);

        if (!$this->save($batch, $sets)) {
            return ['batch' => null, 'preview' => $preview];
        }

        $plugin->getLog()->info('export', Craft::t('datevz', '{orders} orders, {lines} lines, {total}', [
            'orders' => $batch->orderCount,
            'lines' => $batch->lineCount,
            'total' => Money::format($batch->totalAmount),
        ]), null, ['forced' => !empty($options['force'])], $batch->id);

        return ['batch' => $batch, 'preview' => $preview];
    }

    /**
     * Build and store a Debitoren/Kreditoren master-data file.
     *
     * @param Debtor[] $debtors
     */
    public function createDebtorBatch(array $debtors, ?string $name = null): ?Batch
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();

        if ($debtors === []) {
            return null;
        }

        $fields = Fields::debtors();
        $rows = array_map(static fn(Debtor $debtor): array => $debtor->toDatevRow(), $debtors);
        $name ??= Craft::t('datevz', 'Debtors {count}', ['count' => count($debtors)]);

        $content = Writer::build(
            Header::forDebtors($settings, $name, $this->exportedBy($settings)),
            $fields,
            $rows,
        );

        $batch = new Batch();
        $batch->type = BatchRecord::TYPE_DEBTORS;
        $batch->name = $name;
        $batch->fileName = $this->fileName('EXTF_Debitoren', new DateTime(), new DateTime());
        $batch->encoding = $settings->encoding;
        $batch->formatVersion = Fields::DEBTOR_VERSION;
        $batch->orderCount = 0;
        $batch->lineCount = count($rows);
        $batch->content = $content;
        $batch->checksum = hash('sha256', $batch->encodedContent());
        $batch->settingsSnapshot = $this->snapshot($settings);

        if (!$this->save($batch, [])) {
            return null;
        }

        $plugin->getDebtors()->markExported(array_values(array_filter(
            array_map(static fn(Debtor $debtor): ?int => $debtor->id, $debtors),
        )));

        $plugin->getLog()->info('debtors', Craft::t('datevz', '{count} debtors exported', [
            'count' => count($rows),
        ]), null, [], $batch->id);

        return $batch;
    }

    /**
     * @param PostingSet[] $sets
     */
    public function save(Batch $batch, array $sets): bool
    {
        $db = Craft::$app->getDb();
        $now = Db::prepareDateForDb(new DateTime());
        $transaction = $db->beginTransaction();

        try {
            $db->createCommand()->insert(Table::BATCHES, [
                'type' => $batch->type,
                'name' => $batch->name,
                'fileName' => $batch->fileName,
                'encoding' => $batch->encoding,
                'formatVersion' => $batch->formatVersion,
                'dateFrom' => $batch->dateFrom instanceof DateTimeInterface ? Db::prepareDateForDb($batch->dateFrom) : null,
                'dateTo' => $batch->dateTo instanceof DateTimeInterface ? Db::prepareDateForDb($batch->dateTo) : null,
                'orderCount' => $batch->orderCount,
                'lineCount' => $batch->lineCount,
                'totalAmount' => Money::round($batch->totalAmount),
                'checksum' => $batch->checksum,
                'content' => $batch->content,
                'problems' => Json::encode($batch->problems),
                'settingsSnapshot' => Json::encode($batch->settingsSnapshot),
                'createdBy' => Craft::$app->getUser()->getIdentity()?->id,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ])->execute();

            $batch->id = (int)$db->getLastInsertID($db->getSchema()->getRawTableName(Table::BATCHES));

            foreach ($sets as $set) {
                if ($set->orderId === null) {
                    continue;
                }

                $db->createCommand()->insert(Table::BATCHORDERS, [
                    'batchId' => $batch->id,
                    'orderId' => $set->orderId,
                    'amount' => Money::round($set->invoiceTotal()),
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => StringHelper::UUID(),
                ])->execute();

                $this->recordOrderState($set, $batch->id, $now);
            }

            $transaction->commit();

            return true;
        } catch (Throwable $e) {
            $transaction->rollBack();
            Plugin::getInstance()->getLog()->error('export', Craft::t('datevz', 'The batch could not be saved.'), $e->getMessage());
            Craft::error("Datevz could not save a batch: {$e->getMessage()}", 'datevz');

            return false;
        }
    }

    /**
     * The per-order record of what was exported. Upserted, because an order that is deliberately
     * re-exported has a history, not a second row.
     */
    private function recordOrderState(PostingSet $set, int $batchId, string $now): void
    {
        $db = Craft::$app->getDb();
        $exists = (new Query())->from([Table::ORDERSTATE])->where(['orderId' => $set->orderId])->exists();

        $values = [
            'batchId' => $batchId,
            'dateExported' => $now,
            'postedTotal' => Money::round($set->invoiceTotal()),
            'debtorAccount' => $set->debtorAccount,
            'treatment' => $set->treatment,
            'dateUpdated' => $now,
        ];

        if ($exists) {
            $db->createCommand()->update(Table::ORDERSTATE, $values, ['orderId' => $set->orderId])->execute();
            $db->createCommand("UPDATE {$db->getSchema()->getRawTableName(Table::ORDERSTATE)} SET [[exportCount]] = [[exportCount]] + 1 WHERE [[orderId]] = :orderId", [
                ':orderId' => $set->orderId,
            ])->execute();

            return;
        }

        $db->createCommand()->insert(Table::ORDERSTATE, $values + [
            'orderId' => $set->orderId,
            'exportCount' => 1,
            'dateCreated' => $now,
            'uid' => StringHelper::UUID(),
        ])->execute();
    }

    /**
     * @param int[] $orderIds
     * @return array<int, true>
     */
    public function exportedOrderIds(array $orderIds = []): array
    {
        if (!Plugin::getInstance()->getSettings()->preventReExport) {
            return [];
        }

        $query = (new Query())->select(['orderId'])->from([Table::BATCHORDERS]);

        if ($orderIds !== []) {
            $query->where(['orderId' => $orderIds]);
        }

        return array_fill_keys($query->column(), true);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getOrderState(int $orderId): ?array
    {
        return (new Query())->from([Table::ORDERSTATE])->where(['orderId' => $orderId])->one() ?: null;
    }

    /**
     * @return Batch[]
     */
    public function getBatches(?string $type = null, int $limit = 100): array
    {
        $query = (new Query())
            ->select([
                'id', 'type', 'name', 'fileName', 'encoding', 'formatVersion', 'dateFrom', 'dateTo',
                'orderCount', 'lineCount', 'totalAmount', 'checksum', 'problems', 'settingsSnapshot',
                'createdBy', 'dateCreated', 'dateUpdated',
            ])
            ->from([Table::BATCHES])
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit);

        if ($type !== null) {
            $query->where(['type' => $type]);
        }

        return array_map(static fn(array $row): Batch => Batch::fromRecord($row), $query->all());
    }

    public function getBatchById(int $id, bool $withContent = false): ?Batch
    {
        $row = (new Query())->from([Table::BATCHES])->where(['id' => $id])->one();

        return $row ? Batch::fromRecord($row, $withContent) : null;
    }

    /**
     * The orders that went into a batch.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getBatchOrders(int $batchId): array
    {
        return (new Query())
            ->from([Table::BATCHORDERS])
            ->where(['batchId' => $batchId])
            ->orderBy(['id' => SORT_ASC])
            ->all();
    }

    /**
     * Deleting a batch releases its orders for export again — that is the point of it, and the
     * cascade on `batchorders` is what makes it true rather than aspirational.
     */
    public function deleteBatch(int $id): bool
    {
        $deleted = (bool)Craft::$app->getDb()->createCommand()->delete(Table::BATCHES, ['id' => $id])->execute();

        if ($deleted) {
            Plugin::getInstance()->getLog()->warning('export', Craft::t('datevz', 'Batch {id} was deleted.', ['id' => $id]));
        }

        return $deleted;
    }

    // Plumbing
    // -------------------------------------------------------------------------

    /**
     * @param PostingSet[] $sets
     * @param array<string, mixed> $criteria
     * @return array{0: DateTimeInterface, 1: DateTimeInterface}
     */
    private function range(array $sets, array $criteria): array
    {
        $from = $criteria['from'] ?? null;
        $to = $criteria['to'] ?? null;

        if ($from instanceof DateTimeInterface && $to instanceof DateTimeInterface) {
            return [$from, $to];
        }

        $dates = [];

        foreach ($sets as $set) {
            if ($set->documentDate instanceof DateTimeInterface) {
                $dates[] = $set->documentDate;
            }
        }

        if ($dates === []) {
            $now = new DateTime();

            return [$from ?? $now, $to ?? $now];
        }

        usort($dates, static fn(DateTimeInterface $a, DateTimeInterface $b): int => $a <=> $b);

        return [$from ?? reset($dates), $to ?? end($dates)];
    }

    private function fileName(string $prefix, DateTimeInterface $from, DateTimeInterface $to): string
    {
        return sprintf('%s_%s_%s.csv', $prefix, $from->format('Ymd'), $to->format('Ymd'));
    }

    private function exportedBy(Settings $settings): string
    {
        if ($settings->exportedBy !== '') {
            return $settings->exportedBy;
        }

        $user = Craft::$app->getUser()->getIdentity();

        return $user?->friendlyName ?? 'Craft Commerce';
    }

    /**
     * The settings a batch was produced under, so a file can still be explained after the chart
     * of accounts has moved on.
     *
     * @return array<string, mixed>
     */
    private function snapshot(Settings $settings): array
    {
        $snapshot = $settings->toArray();

        // The practice numbers can be env vars; the resolved values are what the file carries.
        $snapshot['consultantNumber'] = $settings->getParsedConsultantNumber();
        $snapshot['clientNumber'] = $settings->getParsedClientNumber();

        return $snapshot;
    }
}

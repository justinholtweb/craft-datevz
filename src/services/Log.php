<?php

namespace justinholtweb\datevz\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use DateTime;
use justinholtweb\datevz\db\Table;
use justinholtweb\datevz\Plugin;
use Throwable;

/**
 * What happened, and when. An export the tax practice queries three months later is only
 * answerable if the shop kept a record of who ran it and what it said at the time.
 */
class Log extends Component
{
    public const LEVEL_INFO = 'info';
    public const LEVEL_WARNING = 'warning';
    public const LEVEL_ERROR = 'error';

    /**
     * @param array<string, mixed> $context
     */
    public function write(
        string $action,
        string $level,
        string $summary,
        ?string $message = null,
        array $context = [],
        ?int $batchId = null,
    ): void {
        if (!Plugin::getInstance()->getSettings()->loggingEnabled) {
            return;
        }

        try {
            $now = Db::prepareDateForDb(new DateTime());

            Craft::$app->getDb()->createCommand()->insert(Table::LOG, [
                'action' => $action,
                'level' => $level,
                'summary' => mb_substr($summary, 0, 255),
                'message' => $message,
                'context' => $context === [] ? null : Json::encode($context),
                'batchId' => $batchId,
                'userId' => Craft::$app->getUser()->getIdentity()?->id,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => \craft\helpers\StringHelper::UUID(),
            ])->execute();
        } catch (Throwable $e) {
            // Logging must never be the thing that breaks an export.
            Craft::warning("Could not write the Datevz log: {$e->getMessage()}", 'datevz');
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $action, string $summary, ?string $message = null, array $context = [], ?int $batchId = null): void
    {
        $this->write($action, self::LEVEL_INFO, $summary, $message, $context, $batchId);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $action, string $summary, ?string $message = null, array $context = [], ?int $batchId = null): void
    {
        $this->write($action, self::LEVEL_WARNING, $summary, $message, $context, $batchId);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $action, string $summary, ?string $message = null, array $context = [], ?int $batchId = null): void
    {
        $this->write($action, self::LEVEL_ERROR, $summary, $message, $context, $batchId);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getEntries(int $limit = 100, ?string $level = null): array
    {
        $query = (new Query())
            ->from([Table::LOG])
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit);

        if ($level !== null) {
            $query->where(['level' => $level]);
        }

        return $query->all();
    }

    public function getEntry(int $id): ?array
    {
        return (new Query())->from([Table::LOG])->where(['id' => $id])->one() ?: null;
    }

    /**
     * Drop entries older than the retention window. Returns the number removed.
     */
    public function prune(): int
    {
        $days = Plugin::getInstance()->getSettings()->getEffectiveLogRetentionDays();

        if ($days <= 0) {
            return 0;
        }

        $cutoff = (new DateTime())->modify("-$days days");

        return (int)Craft::$app->getDb()->createCommand()->delete(Table::LOG, [
            '<', 'dateCreated', Db::prepareDateForDb($cutoff),
        ])->execute();
    }
}

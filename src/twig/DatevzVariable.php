<?php

namespace justinholtweb\datevz\twig;

use craft\commerce\elements\Order;
use justinholtweb\datevz\base\Treatment;
use justinholtweb\datevz\models\Batch;
use justinholtweb\datevz\models\PostingSet;
use justinholtweb\datevz\Plugin;

/**
 * `craft.datevz` — read-only, for order screens and admin dashboards.
 *
 * Nothing here writes: a template render is not a place to allocate a debtor number or mark an
 * order exported.
 */
class DatevzVariable
{
    /**
     * What this order would book as.
     */
    public function postings(Order $order): PostingSet
    {
        return Plugin::getInstance()->getPostings()->buildForOrder($order);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function orderState(Order|int $order): ?array
    {
        $orderId = $order instanceof Order ? (int)$order->id : $order;

        return Plugin::getInstance()->getBatches()->getOrderState($orderId);
    }

    public function isExported(Order|int $order): bool
    {
        return $this->orderState($order) !== null;
    }

    public function treatment(Order $order): string
    {
        return Plugin::getInstance()->getAccounts()->treatmentForOrder($order);
    }

    public function treatmentLabel(string $treatment): string
    {
        return Treatment::label($treatment);
    }

    /**
     * @return Batch[]
     */
    public function batches(?string $type = null, int $limit = 20): array
    {
        return Plugin::getInstance()->getBatches()->getBatches($type, $limit);
    }

    public function isPro(): bool
    {
        return Plugin::getInstance()->isPro();
    }

    /**
     * @return array<int, array{level: string, message: string}>
     */
    public function settingsProblems(): array
    {
        return Plugin::getInstance()->getValidation()->settingsProblems();
    }
}

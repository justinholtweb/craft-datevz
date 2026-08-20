<?php

namespace justinholtweb\datevz\services;

use Craft;
use craft\base\Component;
use craft\commerce\elements\Order;
use craft\db\Query;
use craft\elements\Address;
use craft\helpers\Db;
use justinholtweb\datevz\db\Table;
use justinholtweb\datevz\helpers\Eu;
use justinholtweb\datevz\models\Debtor;
use justinholtweb\datevz\models\Settings;
use justinholtweb\datevz\Plugin;
use yii\base\Exception;

/**
 * Debtor accounts: which personal account an order's receivable belongs on.
 *
 * Two modes, and the difference matters to the practice rather than to the shop. A **collective**
 * account books every customer to one number — simplest, and what a shop with thousands of
 * one-off buyers wants. **Per customer** allocates a personal account each, which is what a
 * practice needs to chase individual receivables, and is only worth it when the same people come
 * back.
 */
class Debtors extends Component
{
    /**
     * The debtor account an order books against, allocating one if the shop is in per-customer
     * mode and this customer has not been seen before.
     */
    public function accountForOrder(Order $order): string
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();

        if ($settings->debtorMode !== Settings::DEBTOR_PER_CUSTOMER || !$plugin->isPro()) {
            return $settings->collectiveDebtorAccount;
        }

        $debtor = $this->findForOrder($order) ?? $this->allocateForOrder($order);

        return $debtor?->account ?? '';
    }

    /**
     * An existing debtor for the order's customer: by user first, then by email, because a
     * customer who ordered as a guest and later registered is the same person and the same
     * receivable.
     */
    public function findForOrder(Order $order): ?Debtor
    {
        $customerId = $order->getCustomerId();
        $email = strtolower(trim((string)$order->getEmail()));

        if ($customerId !== null) {
            $row = $this->createQuery()->where(['customerId' => $customerId])->one();

            if ($row) {
                return new Debtor($row);
            }
        }

        if ($email !== '') {
            $row = $this->createQuery()->where(['email' => $email])->one();

            if ($row) {
                return new Debtor($row);
            }
        }

        return null;
    }

    /**
     * Allocate the next free account number and record what is known about the customer.
     *
     * @throws Exception if the configured range is exhausted
     */
    public function allocateForOrder(Order $order): ?Debtor
    {
        $settings = Plugin::getInstance()->getSettings();
        $account = $this->nextAccount();

        if ($account === null) {
            Plugin::getInstance()->getLog()->error('debtor', Craft::t('datevz', 'The debtor number range {from}–{to} is exhausted.', [
                'from' => $settings->debtorRangeStart,
                'to' => $settings->debtorRangeEnd,
            ]));

            return null;
        }

        $debtor = new Debtor([
            'account' => $account,
            'customerId' => $order->getCustomerId(),
            'email' => strtolower(trim((string)$order->getEmail())),
        ]);

        $this->fillFromOrder($debtor, $order);

        return $this->save($debtor) ? $debtor : null;
    }

    /**
     * The lowest unused number in the configured range.
     *
     * Taken from the highest allocated number rather than the count, so a deleted row never
     * causes a number to be handed out twice.
     */
    public function nextAccount(): ?string
    {
        $settings = Plugin::getInstance()->getSettings();
        $start = $settings->debtorRangeStart;
        $end = $settings->debtorRangeEnd;

        $highest = (new Query())
            ->from([Table::DEBTORS])
            ->where(['>=', 'CAST([[account]] AS UNSIGNED)', $start])
            ->andWhere(['<=', 'CAST([[account]] AS UNSIGNED)', $end])
            ->max('CAST([[account]] AS UNSIGNED)');

        $next = $highest === null ? $start : ((int)$highest + 1);

        return $next > $end ? null : (string)$next;
    }

    /**
     * Copy the customer's details off the order onto the debtor, so the master-data export has
     * something to say. Never blanks a field that the order does not carry.
     */
    public function fillFromOrder(Debtor $debtor, Order $order): void
    {
        $address = $order->getBillingAddress() ?? $order->getShippingAddress();

        $debtor->email = $debtor->email ?: strtolower(trim((string)$order->getEmail()));
        $debtor->customerId ??= $order->getCustomerId();

        if (!$address instanceof Address) {
            return;
        }

        $debtor->name = $address->fullName ?: $debtor->name;
        $debtor->companyName = $address->organization ?: $debtor->companyName;
        $debtor->firstName = $address->firstName ?: $debtor->firstName;
        $debtor->lastName = $address->lastName ?: $debtor->lastName;
        $debtor->street = trim($address->addressLine1 . ' ' . (string)$address->addressLine2) ?: $debtor->street;
        $debtor->postalCode = $address->postalCode ?: $debtor->postalCode;
        $debtor->city = $address->locality ?: $debtor->city;
        $debtor->countryCode = $address->countryCode ?: $debtor->countryCode;

        $vatId = Eu::normalizeVatId($address->organizationTaxId);

        if ($vatId !== '') {
            $debtor->vatId = $vatId;
        }
    }

    /**
     * Refresh a debtor from an order without changing its number.
     */
    public function syncFromOrder(Order $order): ?Debtor
    {
        $debtor = $this->findForOrder($order);

        if ($debtor === null) {
            return null;
        }

        $this->fillFromOrder($debtor, $order);
        $this->save($debtor);

        return $debtor;
    }

    public function save(Debtor $debtor): bool
    {
        if (!$debtor->validate()) {
            return false;
        }

        $db = Craft::$app->getDb();
        $now = Db::prepareDateForDb(new \DateTime());

        $values = [
            'account' => $debtor->account,
            'customerId' => $debtor->customerId,
            'email' => $debtor->email,
            'name' => $debtor->name,
            'companyName' => $debtor->companyName,
            'firstName' => $debtor->firstName,
            'lastName' => $debtor->lastName,
            'street' => $debtor->street,
            'postalCode' => $debtor->postalCode,
            'city' => $debtor->city,
            'countryCode' => $debtor->countryCode,
            'vatId' => $debtor->vatId,
            'phone' => $debtor->phone,
            'dateUpdated' => $now,
        ];

        if ($debtor->id !== null) {
            $db->createCommand()->update(Table::DEBTORS, $values, ['id' => $debtor->id])->execute();

            return true;
        }

        $db->createCommand()->insert(Table::DEBTORS, $values + [
            'dateCreated' => $now,
            'uid' => \craft\helpers\StringHelper::UUID(),
        ])->execute();

        $debtor->id = (int)$db->getLastInsertID(Craft::$app->getDb()->getSchema()->getRawTableName(Table::DEBTORS));

        return true;
    }

    /**
     * @return Debtor[]
     */
    public function getAll(?string $search = null, int $limit = 500): array
    {
        $query = $this->createQuery()->orderBy(['account' => SORT_ASC])->limit($limit);

        if ($search !== null && trim($search) !== '') {
            $term = '%' . trim($search) . '%';
            $query->andWhere([
                'or',
                ['like', 'account', $term, false],
                ['like', 'email', $term, false],
                ['like', 'name', $term, false],
                ['like', 'companyName', $term, false],
            ]);
        }

        return array_map(static fn(array $row): Debtor => new Debtor($row), $query->all());
    }

    public function getById(int $id): ?Debtor
    {
        $row = $this->createQuery()->where(['id' => $id])->one();

        return $row ? new Debtor($row) : null;
    }

    public function count(): int
    {
        return (int)$this->createQuery()->count();
    }

    /**
     * Mark debtors as exported so the next master-data run can send only what changed.
     *
     * @param int[] $ids
     */
    public function markExported(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        Craft::$app->getDb()->createCommand()->update(
            Table::DEBTORS,
            ['dateExported' => Db::prepareDateForDb(new \DateTime())],
            ['id' => $ids],
        )->execute();
    }

    private function createQuery(): Query
    {
        return (new Query())
            ->select([
                'id', 'account', 'customerId', 'email', 'name', 'companyName', 'firstName',
                'lastName', 'street', 'postalCode', 'city', 'countryCode', 'vatId', 'phone',
                'dateExported', 'dateCreated', 'dateUpdated',
            ])
            ->from([Table::DEBTORS]);
    }
}

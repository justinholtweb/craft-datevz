<?php

namespace justinholtweb\datevz\services;

use Craft;
use craft\base\Component;
use craft\commerce\adjusters\Discount as DiscountAdjuster;
use craft\commerce\adjusters\Shipping as ShippingAdjuster;
use craft\commerce\adjusters\Tax as TaxAdjuster;
use craft\commerce\elements\Order;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\records\TaxRate as TaxRateRecord;
use craft\commerce\records\Transaction as TransactionRecord;
use DateTimeInterface;
use justinholtweb\datevz\base\Treatment;
use justinholtweb\datevz\helpers\Money;
use justinholtweb\datevz\helpers\Text;
use justinholtweb\datevz\models\Posting;
use justinholtweb\datevz\models\PostingSet;
use justinholtweb\datevz\models\Settings;
use justinholtweb\datevz\Plugin;
use Throwable;

/**
 * An order in, a set of bookings out.
 *
 * **This is the only place an order becomes postings.** The CP preview, the batch builder, the
 * console command and the Twig variable all come through here, so what a merchant previews is
 * what the file contains — there is no second implementation to drift from the first.
 *
 * Everything is done in integer cents. Floats are for display; a cent of drift between a preview
 * and an export is a batch the tax practice sends back.
 */
class Postings extends Component
{
    /**
     * @param array<string, mixed> $options
     */
    public function buildForOrder(Order $order, array $options = []): PostingSet
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $accounts = $plugin->getAccounts();

        $set = new PostingSet();
        $set->orderId = $order->id;
        $set->orderReference = (string)$order->reference;
        $set->orderTotal = (float)$order->getTotalPrice();
        $set->treatment = $accounts->treatmentForOrder($order);
        $set->documentDate = $this->documentDate($order, $settings);

        $country = $accounts->destinationCountry($order);
        $vatId = $accounts->customerVatId($order);
        $debtor = $plugin->getDebtors()->accountForOrder($order);
        $set->debtorAccount = $debtor;

        if ($debtor === '') {
            $set->addProblem(
                PostingSet::ERROR,
                Craft::t('datevz', 'No debtor account: set a collective account, or switch to per-customer accounts.'),
            );
        }

        if (!$order->isCompleted) {
            $set->addProblem(PostingSet::ERROR, Craft::t('datevz', 'The order is not completed.'));
        }

        if ($set->documentDate === null) {
            $set->addProblem(PostingSet::ERROR, Craft::t('datevz', 'The order has no date to book it on.'));

            return $set;
        }

        $orderCurrency = strtoupper((string)($order->currency ?: $settings->currency));

        // A Buchungsstapel declares one currency in its header. An order in another one cannot be
        // booked into it without a Basis-Umsatz and an exchange rate, which are the shop's to
        // supply and not Datevz's to invent.
        if ($orderCurrency !== strtoupper($settings->currency)) {
            $set->addProblem(PostingSet::ERROR, Craft::t('datevz', 'The order is in {orderCurrency}, but the batch is in {batchCurrency}.', [
                'orderCurrency' => $orderCurrency,
                'batchCurrency' => strtoupper($settings->currency),
            ]));
        }

        $buckets = $this->buckets($order, $set, $country);
        $shared = [
            'documentDate' => $set->documentDate,
            'documentField1' => $this->documentNumber($order, $settings),
            'documentField2' => Text::belegfeld((string)$order->id),
            'text' => $this->bookingText($order, $settings),
            'currency' => strtoupper((string)($order->currency ?: $settings->currency)),
            'locked' => $settings->lockEntries,
            'orderId' => $order->id,
            'orderNumber' => (string)$order->reference,
            'euVatId' => $vatId,
            'countryCode' => $country,
            'treatment' => $set->treatment,
            'costCentre1' => $this->renderTemplate($settings->costCentre1Template, $order),
            'costCentre2' => $this->renderTemplate($settings->costCentre2Template, $order),
        ];

        foreach ($buckets as $bucket) {
            $posting = $this->postingFromBucket($bucket, $debtor, $shared);

            if ($posting === null) {
                continue;
            }

            if ($posting->contraAccount === '') {
                $set->addProblem(PostingSet::ERROR, Craft::t('datevz', 'No account is mapped for {label} at {rate}%.', [
                    'label' => $bucket['label'],
                    'rate' => Money::formatRate($bucket['rate']),
                ]));
            }

            $set->postings[] = $posting;
        }

        $this->reconcile($order, $set, $debtor, $shared, $settings);

        if ($plugin->isPro()) {
            $this->addPaymentPostings($order, $set, $debtor, $shared, $settings);
            $this->addRefundPostings($order, $set, $debtor, $shared, $settings);
        }

        $this->checkTreatment($order, $set);

        return $set;
    }

    /**
     * @param Order[] $orders
     * @return PostingSet[]
     */
    public function buildForOrders(array $orders): array
    {
        return array_map(fn(Order $order): PostingSet => $this->buildForOrder($order), $orders);
    }

    // Buckets
    // -------------------------------------------------------------------------

    /**
     * Group the order into revenue buckets: one per account, tax rate and BU-Schlüssel.
     *
     * @return array<string, array<string, mixed>>
     */
    private function buckets(Order $order, PostingSet $set, string $country): array
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $accounts = $plugin->getAccounts();
        $treatment = $set->treatment;

        /** @var array<string, array<string, mixed>> $buckets */
        $buckets = [];

        // Shipping is accumulated rather than added as it is found: its net and its tax arrive as
        // two separate adjustments, and bucketing each on the rate it happens to carry would put
        // the cost on a 0% line and its tax on a 19% one.
        $shipping = ['netCents' => 0, 'taxCents' => 0, 'rate' => null];

        $add = function(array $bucket) use (&$buckets): void {
            $key = $bucket['key'];

            if (!isset($buckets[$key])) {
                $buckets[$key] = $bucket + ['netCents' => 0, 'taxCents' => 0, 'discountCents' => 0];
                return;
            }

            $buckets[$key]['netCents'] += $bucket['netCents'] ?? 0;
            $buckets[$key]['taxCents'] += $bucket['taxCents'] ?? 0;
            $buckets[$key]['discountCents'] += $bucket['discountCents'] ?? 0;
        };

        // Line items.
        foreach ($order->getLineItems() as $lineItem) {
            $netCents = Money::cents($lineItem->getSubtotal());
            $taxCents = 0;
            $discountCents = 0;
            $shippingCents = 0;
            $rate = null;

            foreach ($lineItem->getAdjustments() as $adjustment) {
                switch ($adjustment->type) {
                    case TaxAdjuster::ADJUSTMENT_TYPE:
                        // Tax charged on the line's shipping cost belongs with the shipping, not
                        // with the goods.
                        if (($adjustment->getSourceSnapshot()['taxable'] ?? '') === TaxRateRecord::TAXABLE_SHIPPING) {
                            $shipping['taxCents'] += Money::cents($adjustment->amount);
                            $shipping['rate'] ??= $this->snapshotRate($adjustment);
                            break;
                        }

                        $taxCents += Money::cents($adjustment->amount);
                        $rate ??= $this->snapshotRate($adjustment);

                        // Included tax is already inside the sale price, so the net has to have
                        // it taken back out; excluded tax is added on top of the net instead.
                        if ($adjustment->included) {
                            $netCents -= Money::cents($adjustment->amount);
                        }
                        break;

                    case DiscountAdjuster::ADJUSTMENT_TYPE:
                        $discountCents += Money::cents($adjustment->amount);
                        break;

                    case ShippingAdjuster::ADJUSTMENT_TYPE:
                        $shippingCents += Money::cents($adjustment->amount);
                        break;

                    default:
                        // A custom adjuster changed the price. It is revenue on this line as far
                        // as the customer is concerned, so it is booked with the line.
                        $netCents += Money::cents($adjustment->amount);
                        break;
                }
            }

            $rate ??= Money::rateFor(Money::fromCents($taxCents), Money::fromCents($netCents + $discountCents));
            $context = $accounts->contextForLineItem($lineItem, $country);
            $mapping = $accounts->revenueAccountFor($treatment, $rate, $context);

            $add([
                'key' => $this->bucketKey($mapping, $rate, false),
                'account' => $mapping['account'],
                'taxKey' => $mapping['taxKey'],
                'rate' => $rate,
                'isShipping' => false,
                'label' => $lineItem->getDescription() ?: $lineItem->getSku(),
                'netCents' => $netCents,
                'taxCents' => $taxCents,
                'discountCents' => $discountCents,
            ]);

            $shipping['netCents'] += $shippingCents;
        }

        // Order-level adjustments.
        $orderDiscountCents = 0;
        $unattributedTax = [];

        foreach ($this->orderLevelAdjustments($order) as $adjustment) {
            $cents = Money::cents($adjustment->amount);

            switch ($adjustment->type) {
                case ShippingAdjuster::ADJUSTMENT_TYPE:
                    $shipping['netCents'] += $cents;
                    break;

                case DiscountAdjuster::ADJUSTMENT_TYPE:
                    $orderDiscountCents += $cents;
                    break;

                case TaxAdjuster::ADJUSTMENT_TYPE:
                    $taxable = (string)($adjustment->getSourceSnapshot()['taxable'] ?? '');

                    if (in_array($taxable, [
                        TaxRateRecord::TAXABLE_SHIPPING,
                        TaxRateRecord::TAXABLE_ORDER_TOTAL_SHIPPING,
                    ], true)) {
                        $shipping['taxCents'] += $cents;
                        $shipping['rate'] ??= $this->snapshotRate($adjustment);
                        break;
                    }

                    $unattributedTax[] = $adjustment;
                    break;

                default:
                    $rate = 0.0;
                    $mapping = $accounts->revenueAccountFor($treatment, $rate, [
                        'countryCode' => $country,
                        'isShipping' => false,
                    ]);

                    $add([
                        'key' => $this->bucketKey($mapping, $rate, false) . '|' . $adjustment->type,
                        'account' => $mapping['account'],
                        'taxKey' => $mapping['taxKey'],
                        'rate' => $rate,
                        'isShipping' => false,
                        'label' => $adjustment->name ?: $adjustment->type,
                        'netCents' => $cents,
                        'taxCents' => 0,
                        'discountCents' => 0,
                    ]);

                    $set->addProblem(PostingSet::WARNING, Craft::t('datevz', 'The “{name}” adjustment was booked at 0% — map it to an account of its own if that is wrong.', [
                        'name' => $adjustment->name ?: $adjustment->type,
                    ]));
                    break;
            }
        }

        if ($shipping['netCents'] !== 0 || $shipping['taxCents'] !== 0) {
            $add($this->shippingBucket(
                $order,
                $treatment,
                $country,
                $shipping['netCents'],
                $shipping['taxCents'],
                $shipping['rate'],
            ));
        }

        if ($buckets === []) {
            return [];
        }

        $this->applyOrderTax($buckets, $unattributedTax, $set);
        $this->applyOrderDiscount($buckets, $orderDiscountCents, $settings);
        $this->splitDiscounts($buckets, $settings, $treatment, $country, $set);

        return $buckets;
    }

    /**
     * @return array<string, mixed>
     */
    private function shippingBucket(
        Order $order,
        string $treatment,
        string $country,
        int $netCents,
        int $taxCents,
        ?float $rate,
    ): array {
        $accounts = Plugin::getInstance()->getAccounts();
        $rate ??= Money::rateFor(Money::fromCents($taxCents), Money::fromCents($netCents));

        $mapping = $accounts->revenueAccountFor($treatment, $rate, [
            'isShipping' => true,
            'countryCode' => $country,
            'shippingMethod' => (string)$order->shippingMethodHandle,
        ]);

        return [
            'key' => $this->bucketKey($mapping, $rate, true),
            'account' => $mapping['account'],
            'taxKey' => $mapping['taxKey'],
            'rate' => $rate,
            'isShipping' => true,
            'label' => Craft::t('datevz', 'Shipping'),
            'netCents' => $netCents,
            'taxCents' => $taxCents,
            'discountCents' => 0,
        ];
    }

    /**
     * Order-level tax that could not be tied to shipping is spread across the revenue buckets by
     * net, and said out loud — a tax rate applied to the order total is not wrong, but which
     * revenue account carries it is then Datevz's guess rather than the shop's statement.
     *
     * @param array<string, array<string, mixed>> $buckets
     * @param OrderAdjustment[] $adjustments
     */
    private function applyOrderTax(array &$buckets, array $adjustments, PostingSet $set): void
    {
        foreach ($adjustments as $adjustment) {
            $cents = Money::cents($adjustment->amount);

            if ($cents === 0) {
                continue;
            }

            $weights = [];

            foreach ($buckets as $key => $bucket) {
                $weights[$key] = (float)$bucket['netCents'];
            }

            foreach (Money::distribute($cents, $weights) as $key => $share) {
                $buckets[$key]['taxCents'] += $share;

                // Tax applied to the order total can be *included* in the prices just as a line
                // rate can. Adding it without taking it back out of the net inflates every gross
                // in the batch by the VAT — and the order total is the one thing that then
                // refuses to reconcile.
                if ($adjustment->included) {
                    $buckets[$key]['netCents'] -= $share;
                }

                if ($buckets[$key]['rate'] <= 0) {
                    $buckets[$key]['rate'] = Money::rateFor(
                        Money::fromCents($buckets[$key]['taxCents']),
                        Money::fromCents($buckets[$key]['netCents']),
                    );
                }
            }

            $set->addProblem(PostingSet::INFO, Craft::t('datevz', 'Order-level tax “{name}” was spread across the revenue lines by net value.', [
                'name' => $adjustment->name ?: $adjustment->type,
            ]));
        }
    }

    /**
     * @param array<string, array<string, mixed>> $buckets
     */
    private function applyOrderDiscount(array &$buckets, int $discountCents, Settings $settings): void
    {
        if ($discountCents === 0) {
            return;
        }

        $weights = [];

        foreach ($buckets as $key => $bucket) {
            $weights[$key] = (float)($bucket['netCents'] + $bucket['discountCents']);
        }

        foreach (Money::distribute($discountCents, $weights) as $key => $share) {
            $buckets[$key]['discountCents'] += $share;
        }
    }

    /**
     * Fold the discounts into the revenue buckets, or lift them into their own postings.
     *
     * In `separate` mode the tax already recorded against the bucket is split between the two
     * parts by net, so the VAT on a discounted sale stays exactly what Commerce charged rather
     * than being recomputed from a rate and re-rounded.
     *
     * @param array<string, array<string, mixed>> $buckets
     */
    private function splitDiscounts(
        array &$buckets,
        Settings $settings,
        string $treatment,
        string $country,
        PostingSet $set,
    ): void {
        if ($settings->discountHandling === Settings::DISCOUNT_NET) {
            foreach ($buckets as $key => $bucket) {
                $buckets[$key]['netCents'] += $bucket['discountCents'];
                $buckets[$key]['discountCents'] = 0;
            }

            return;
        }

        $discountAccount = $settings->accountDiscount;
        $extra = [];

        foreach ($buckets as $key => $bucket) {
            $discountCents = (int)$bucket['discountCents'];
            $buckets[$key]['discountCents'] = 0;

            if ($discountCents === 0) {
                continue;
            }

            if ($discountAccount === '') {
                // No account to move it to: netting it is still correct bookkeeping, and the
                // merchant gets told why the setting did not take effect.
                $buckets[$key]['netCents'] += $discountCents;
                $set->addProblem(PostingSet::WARNING, Craft::t('datevz', 'Discounts were netted off revenue because no discount account is configured.'));
                continue;
            }

            $taxCents = (int)$bucket['taxCents'];
            $netCents = (int)$bucket['netCents'];
            $netAfterDiscount = $netCents + $discountCents;

            if ($netAfterDiscount === 0) {
                // Everything was discounted away. There is no proportion to split by, so the
                // netted form is the only one that can be right.
                $buckets[$key]['netCents'] += $discountCents;
                continue;
            }

            // The tax Commerce recorded is the tax on the *discounted* base. Splitting it in
            // proportion would leave the two postings summing to less than the order — the
            // revenue line carries the tax on the full price and the discount line takes its
            // share back off, so the two have to be extrapolated, not partitioned.
            $revenueTaxCents = (int)round($taxCents * $netCents / $netAfterDiscount);
            $discountTaxCents = $taxCents - $revenueTaxCents;

            $buckets[$key]['taxCents'] = $revenueTaxCents;

            $extra[$key . '|discount'] = [
                'key' => $key . '|discount',
                'account' => $discountAccount,
                'taxKey' => $bucket['taxKey'],
                'rate' => $bucket['rate'],
                'isShipping' => false,
                'label' => Craft::t('datevz', 'Discount'),
                'netCents' => $discountCents,
                'taxCents' => $discountTaxCents,
                'discountCents' => 0,
            ];
        }

        foreach ($extra as $key => $bucket) {
            $buckets[$key] = $bucket;
        }
    }

    /**
     * @param array<string, mixed> $bucket
     * @param array<string, mixed> $shared
     */
    private function postingFromBucket(array $bucket, string $debtor, array $shared): ?Posting
    {
        $grossCents = (int)$bucket['netCents'] + (int)$bucket['taxCents'];

        if ($grossCents === 0) {
            return null;
        }

        $posting = new Posting();
        $posting->amount = Money::fromCents(abs($grossCents));
        $posting->debitCredit = $grossCents > 0 ? Posting::SOLL : Posting::HABEN;
        $posting->account = $debtor;
        $posting->contraAccount = (string)$bucket['account'];
        $posting->taxKey = (string)$bucket['taxKey'];
        $posting->taxRate = (float)$bucket['rate'];
        $posting->netAmount = Money::fromCents((int)$bucket['netCents']);
        $posting->taxAmount = Money::fromCents((int)$bucket['taxCents']);
        $posting->kind = str_ends_with((string)$bucket['key'], '|discount')
            ? Posting::KIND_DISCOUNT
            : Posting::KIND_REVENUE;
        $posting->source = (string)$bucket['label'];

        return $this->applyShared($posting, $shared);
    }

    // Reconciliation, payments and refunds
    // -------------------------------------------------------------------------

    /**
     * The postings must add back up to the order total. If they are a cent or two out — which
     * inclusive tax on several lines can genuinely produce — the difference goes to the rounding
     * account. Anything larger is a problem the merchant has to see, not something to bury.
     *
     * @param array<string, mixed> $shared
     */
    private function reconcile(Order $order, PostingSet $set, string $debtor, array $shared, Settings $settings): void
    {
        if ($set->postings === []) {
            return;
        }

        $expected = Money::cents((float)$order->getTotalPrice());
        $actual = Money::cents($set->invoiceTotal());
        $difference = $expected - $actual;

        if ($difference === 0) {
            return;
        }

        $tolerance = Money::cents($settings->roundingTolerance);

        if (abs($difference) > $tolerance || $settings->accountRounding === '') {
            $set->addProblem(PostingSet::ERROR, Craft::t('datevz', 'The postings come to {actual} but the order total is {expected}.', [
                'actual' => Money::format(Money::fromCents($actual)),
                'expected' => Money::format(Money::fromCents($expected)),
            ]));

            return;
        }

        $posting = new Posting();
        $posting->amount = Money::fromCents(abs($difference));
        $posting->debitCredit = $difference > 0 ? Posting::SOLL : Posting::HABEN;
        $posting->account = $debtor;
        $posting->contraAccount = $settings->accountRounding;
        $posting->kind = Posting::KIND_ROUNDING;
        $posting->netAmount = Money::fromCents($difference);
        $posting->source = Craft::t('datevz', 'Rounding');

        $set->postings[] = $this->applyShared($posting, $shared);
    }

    /**
     * @param array<string, mixed> $shared
     */
    private function addPaymentPostings(Order $order, PostingSet $set, string $debtor, array $shared, Settings $settings): void
    {
        if (!$settings->postPayments) {
            return;
        }

        foreach ($order->getTransactions() as $transaction) {
            if ($transaction->status !== TransactionRecord::STATUS_SUCCESS) {
                continue;
            }

            if (!in_array($transaction->type, [
                TransactionRecord::TYPE_PURCHASE,
                TransactionRecord::TYPE_CAPTURE,
            ], true)) {
                continue;
            }

            $gateway = null;

            try {
                $gateway = $transaction->getGateway();
            } catch (Throwable $e) {
                Craft::debug("Gateway {$transaction->gatewayId} is gone: {$e->getMessage()}", 'datevz');
            }

            $account = $settings->getPaymentAccount($gateway?->handle, $transaction->gatewayId);

            $posting = new Posting();
            $posting->amount = abs((float)$transaction->amount);
            $posting->debitCredit = Posting::SOLL;
            $posting->account = $account;
            $posting->contraAccount = $debtor;
            $posting->kind = Posting::KIND_PAYMENT;
            $posting->source = $gateway?->name ?? Craft::t('datevz', 'Payment');
            $posting->netAmount = abs((float)$transaction->amount);

            $posting = $this->applyShared($posting, $shared);
            $posting->documentDate = $transaction->dateCreated ?? $shared['documentDate'];
            $posting->text = Text::buchungstext(sprintf(
                '%s %s',
                $posting->source,
                (string)$transaction->reference,
            ));

            if ($account === '') {
                $set->addProblem(PostingSet::ERROR, Craft::t('datevz', 'No money account is mapped for the “{gateway}” gateway.', [
                    'gateway' => $posting->source,
                ]));
            }

            $set->postings[] = $posting;

            $this->addFeePosting($transaction, $set, $account, $shared, $settings);
        }
    }

    /**
     * Gateways do not have to record what they charged, and Commerce has no field for it. When a
     * fee is in the transaction response it gets booked; when it is not, nothing is invented.
     *
     * @param array<string, mixed> $shared
     */
    private function addFeePosting(
        \craft\commerce\models\Transaction $transaction,
        PostingSet $set,
        string $paymentAccount,
        array $shared,
        Settings $settings,
    ): void {
        if (!$settings->postGatewayFees || $settings->accountFees === '' || $paymentAccount === '') {
            return;
        }

        $fee = $this->feeFromResponse($transaction->response);

        if ($fee === null || Money::cents($fee) === 0) {
            return;
        }

        $posting = new Posting();
        $posting->amount = abs($fee);
        $posting->debitCredit = Posting::SOLL;
        $posting->account = $settings->accountFees;
        $posting->contraAccount = $paymentAccount;
        $posting->kind = Posting::KIND_FEE;
        $posting->source = Craft::t('datevz', 'Gateway fee');

        $posting = $this->applyShared($posting, $shared);
        $posting->documentDate = $transaction->dateCreated ?? $shared['documentDate'];
        $posting->text = Text::buchungstext(Craft::t('datevz', 'Fee {reference}', [
            'reference' => (string)$transaction->reference,
        ]));

        $set->postings[] = $posting;
    }

    /**
     * Stripe-shaped responses carry the fee in minor units on the balance transaction; others put
     * a `fee` at the top level. Anything else is left alone.
     */
    public function feeFromResponse(mixed $response): ?float
    {
        if (is_string($response)) {
            $response = json_decode($response, true);
        }

        if (!is_array($response)) {
            return null;
        }

        $balanceTransaction = $response['balance_transaction'] ?? null;

        if (is_array($balanceTransaction) && isset($balanceTransaction['fee']) && is_numeric($balanceTransaction['fee'])) {
            return Money::fromCents((int)$balanceTransaction['fee']);
        }

        if (isset($response['fee']) && is_numeric($response['fee'])) {
            return (float)$response['fee'];
        }

        return null;
    }

    /**
     * A refund is two things, and posting only one of them leaves the debtor account permanently
     * out of balance: the money goes back (bank credited, debtor debited), and — unless the
     * merchant says otherwise — the revenue is reversed the way a credit note reverses it.
     *
     * @param array<string, mixed> $shared
     */
    private function addRefundPostings(Order $order, PostingSet $set, string $debtor, array $shared, Settings $settings): void
    {
        if (!$settings->postRefunds) {
            return;
        }

        $refundedCents = 0;

        foreach ($order->getTransactions() as $transaction) {
            if (
                $transaction->type !== TransactionRecord::TYPE_REFUND
                || $transaction->status !== TransactionRecord::STATUS_SUCCESS
            ) {
                continue;
            }

            $refundedCents += Money::cents(abs((float)$transaction->amount));

            $gateway = null;

            try {
                $gateway = $transaction->getGateway();
            } catch (Throwable $e) {
                Craft::debug("Gateway {$transaction->gatewayId} is gone: {$e->getMessage()}", 'datevz');
            }

            $account = $settings->getPaymentAccount($gateway?->handle, $transaction->gatewayId);

            $posting = new Posting();
            $posting->amount = abs((float)$transaction->amount);
            $posting->debitCredit = Posting::HABEN;
            $posting->account = $account;
            $posting->contraAccount = $debtor;
            $posting->kind = Posting::KIND_PAYMENT;
            $posting->source = Craft::t('datevz', 'Refund');

            $posting = $this->applyShared($posting, $shared);
            $posting->documentDate = $transaction->dateCreated ?? $shared['documentDate'];
            $posting->text = Text::buchungstext(Craft::t('datevz', 'Refund {reference}', [
                'reference' => (string)$transaction->reference,
            ]));

            $set->postings[] = $posting;
        }

        if ($refundedCents === 0 || !$settings->refundPostsCreditNote) {
            return;
        }

        $this->addCreditNote($set, $refundedCents, $shared);
    }

    /**
     * Reverse the revenue in the same proportions it was booked, so the VAT comes back off the
     * same accounts it went on to.
     *
     * @param array<string, mixed> $shared
     */
    private function addCreditNote(PostingSet $set, int $refundedCents, array $shared): void
    {
        $revenue = array_values(array_filter(
            $set->postings,
            static fn(Posting $posting): bool => in_array(
                $posting->kind,
                [Posting::KIND_REVENUE, Posting::KIND_DISCOUNT, Posting::KIND_ROUNDING],
                true,
            ),
        ));

        if ($revenue === []) {
            return;
        }

        $weights = [];

        foreach ($revenue as $index => $posting) {
            $weights[$index] = $posting->signedAmount();
        }

        $shares = Money::distribute($refundedCents, $weights);
        $credits = [];

        foreach ($revenue as $index => $posting) {
            $share = $shares[$index] ?? 0;

            if ($share === 0) {
                continue;
            }

            $credit = $posting->reversed();
            $credit->amount = Money::fromCents(abs($share));
            $credit->kind = Posting::KIND_REFUND;
            $credit->source = Craft::t('datevz', 'Credit note');
            $credit->text = Text::buchungstext(Craft::t('datevz', 'Credit {reference}', [
                'reference' => $set->orderReference,
            ]));

            // The tax follows the money: the same proportion of the line's tax comes back off.
            $ratio = $posting->amount > 0 ? abs($share) / Money::cents($posting->amount) : 0;
            $credit->taxAmount = -1 * Money::round($posting->taxAmount * $ratio);
            $credit->netAmount = -1 * Money::round($posting->netAmount * $ratio);

            $credits[] = $credit;
        }

        array_push($set->postings, ...$credits);
    }

    // Plumbing
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $shared
     */
    private function applyShared(Posting $posting, array $shared): Posting
    {
        $posting->documentDate ??= $shared['documentDate'];
        $posting->serviceDate ??= $shared['documentDate'];
        $posting->documentField1 = $posting->documentField1 ?: $shared['documentField1'];
        $posting->documentField2 = $posting->documentField2 ?: $shared['documentField2'];
        $posting->text = $posting->text ?: $shared['text'];
        $posting->currency = $shared['currency'];
        $posting->locked = $shared['locked'];
        $posting->orderId = $shared['orderId'];
        $posting->orderNumber = $shared['orderNumber'];
        $posting->costCentre1 = $shared['costCentre1'];
        $posting->costCentre2 = $shared['costCentre2'];
        $posting->treatment = $posting->treatment ?: $shared['treatment'];

        if ($posting->kind === Posting::KIND_REVENUE || $posting->kind === Posting::KIND_DISCOUNT || $posting->kind === Posting::KIND_REFUND) {
            $posting->euVatId = $shared['euVatId'];
            $posting->countryCode = $shared['countryCode'];
            $posting->treatment = $shared['treatment'];
        }

        return $posting;
    }

    /**
     * @param array{account: string, taxKey: string, rule: array<string, string>|null} $mapping
     */
    private function bucketKey(array $mapping, float $rate, bool $isShipping): string
    {
        return implode('|', [
            $mapping['account'],
            $mapping['taxKey'],
            Money::formatRate($rate),
            $isShipping ? 'shipping' : 'goods',
        ]);
    }

    /**
     * @return OrderAdjustment[]
     */
    private function orderLevelAdjustments(Order $order): array
    {
        return array_values(array_filter(
            $order->getAdjustments() ?? [],
            static fn(OrderAdjustment $adjustment): bool => $adjustment->lineItemId === null,
        ));
    }

    /**
     * The rate Commerce recorded on the adjustment, as a percentage.
     *
     * The snapshot is the tax rate as it stood when the order was placed, which is the rate that
     * has to be booked — not whatever the shop charges today.
     */
    public function snapshotRate(OrderAdjustment $adjustment): ?float
    {
        $snapshot = $adjustment->getSourceSnapshot();
        $rate = $snapshot['rate'] ?? null;

        if (!is_numeric($rate)) {
            return null;
        }

        return round((float)$rate * 100, 2);
    }

    public function documentDate(Order $order, Settings $settings): ?DateTimeInterface
    {
        if ($settings->documentDateSource === 'datePaid') {
            return $order->datePaid ?? $order->dateOrdered ?? $order->dateCreated;
        }

        return $order->dateOrdered ?? $order->dateCreated;
    }

    public function documentNumber(Order $order, Settings $settings): string
    {
        $value = match ($settings->documentNumberSource) {
            'number' => (string)$order->number,
            'shortNumber' => (string)$order->getShortNumber(),
            'id' => (string)$order->id,
            default => (string)($order->reference ?: $order->getShortNumber()),
        };

        return Text::belegfeld($value);
    }

    private function bookingText(Order $order, Settings $settings): string
    {
        $text = $this->renderTemplate($settings->bookingTextTemplate, $order);

        if ($text === '') {
            $text = (string)($order->reference ?: $order->getShortNumber());
        }

        return Text::buchungstext($text);
    }

    /**
     * Object templates are merchant-authored, so a broken one must not take the export down with
     * it: the line loses its text, the batch still builds, and the log says what happened.
     */
    private function renderTemplate(string $template, Order $order): string
    {
        if (trim($template) === '') {
            return '';
        }

        try {
            return Text::clean((string)Craft::$app->getView()->renderObjectTemplate($template, $order));
        } catch (Throwable $e) {
            Craft::warning("Could not render “{$template}”: {$e->getMessage()}", 'datevz');

            return '';
        }
    }

    /**
     * Say so when the treatment and the tax charged disagree. Neither of these is Datevz's to
     * fix — they are shop configuration — but exporting them silently is how a shop finds out
     * about it from the tax office.
     */
    private function checkTreatment(Order $order, PostingSet $set): void
    {
        $taxCents = Money::cents((float)$order->getTotalTax() + (float)$order->getTotalTaxIncluded());

        if (!Treatment::expectsTax($set->treatment) && $taxCents > 0) {
            $set->addProblem(PostingSet::WARNING, Craft::t('datevz', 'Booked as {treatment}, but the order carries {tax} of tax.', [
                'treatment' => Treatment::label($set->treatment),
                'tax' => Money::format(Money::fromCents($taxCents)),
            ]));
        }

        if ($set->treatment === Treatment::DOMESTIC && $taxCents === 0 && Money::cents((float)$order->getTotalPrice()) > 0) {
            $set->addProblem(PostingSet::WARNING, Craft::t('datevz', 'Booked as a domestic sale, but no tax was charged.'));
        }
    }

    /**
     * Whether an order is within scope of the export at all.
     */
    public function isExportable(Order $order, Settings $settings): bool
    {
        if (!$order->isCompleted) {
            return false;
        }

        if ($settings->orderStatusHandles === []) {
            return true;
        }

        $status = $order->getOrderStatus();

        return $status !== null && in_array($status->handle, $settings->orderStatusHandles, true);
    }
}

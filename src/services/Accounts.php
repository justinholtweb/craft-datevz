<?php

namespace justinholtweb\datevz\services;

use Craft;
use craft\base\Component;
use craft\commerce\elements\Order;
use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use craft\elements\Address;
use justinholtweb\datevz\base\Treatment;
use justinholtweb\datevz\helpers\Eu;
use justinholtweb\datevz\models\Settings;
use justinholtweb\datevz\Plugin;

/**
 * Which account a line of revenue belongs on, and which VAT treatment the order falls under.
 *
 * The presets are exactly that. A chart of accounts belongs to the tax practice, and two shops on
 * the same SKR can legitimately book to different accounts, so every number here is editable and
 * none of it is asserted as correct for a given client.
 */
class Accounts extends Component
{
    /** Rate bands. Anything at or above this counts as the standard rate. */
    public const STANDARD_RATE_FLOOR = 12.0;

    public const BAND_STANDARD = 'standard';
    public const BAND_REDUCED = 'reduced';
    public const BAND_ZERO = 'zero';

    /**
     * Starting points for the two standard German charts of accounts.
     *
     * The revenue accounts chosen are DATEV *Automatikkonten*: they carry their own tax rate, so
     * the BU-Schlüssel columns stay empty. Passing a BU key alongside an Automatikkonto is a
     * conflict, not a belt-and-braces measure.
     *
     * @return array<string, string>
     */
    public function preset(string $skr): array
    {
        if ($skr === Settings::SKR04) {
            return [
                'accountRevenueStandard' => '4400',
                'accountRevenueReduced' => '4300',
                'accountRevenueZero' => '4200',
                'accountRevenueEu' => '4125',
                'accountRevenueExport' => '4120',
                'accountRevenueTaxFree' => '4200',
                'accountShippingStandard' => '4400',
                'accountShippingReduced' => '4300',
                'accountDiscount' => '4700',
                'accountFees' => '6855',
                'accountPaymentDefault' => '1460',
                'collectiveDebtorAccount' => '1200',
            ];
        }

        return [
            'accountRevenueStandard' => '8400',
            'accountRevenueReduced' => '8300',
            'accountRevenueZero' => '8200',
            'accountRevenueEu' => '8125',
            'accountRevenueExport' => '8120',
            'accountRevenueTaxFree' => '8200',
            'accountShippingStandard' => '8400',
            'accountShippingReduced' => '8300',
            'accountDiscount' => '8700',
            'accountFees' => '4970',
            'accountPaymentDefault' => '1360',
            'collectiveDebtorAccount' => '1400',
        ];
    }

    /**
     * The country the shop supplies from.
     */
    public function homeCountry(?Order $order = null): string
    {
        $settings = Plugin::getInstance()->getSettings();

        if ($settings->homeCountry !== '') {
            return strtoupper($settings->homeCountry);
        }

        $storeAddress = $this->storeAddress($order);

        return strtoupper($storeAddress?->countryCode ?? 'DE');
    }

    private function storeAddress(?Order $order = null): ?Address
    {
        if (!Plugin::commerceIsReady()) {
            return null;
        }

        $stores = Commerce::getInstance()->getStores();
        $store = null;

        if ($order?->storeId !== null) {
            $store = $stores->getStoreById($order->storeId);
        }

        $store ??= $stores->getPrimaryStore();

        return $store?->getSettings()->getLocationAddress();
    }

    /**
     * The country the goods go to. Shipping wins over billing: VAT follows the supply, and a
     * digital-only shop that has no shipping address falls back to where the customer is billed.
     */
    public function destinationCountry(Order $order): string
    {
        $shipping = $order->getShippingAddress();
        $billing = $order->getBillingAddress();

        $country = $shipping?->countryCode ?: $billing?->countryCode;

        return strtoupper((string)$country);
    }

    /**
     * The customer's VAT ID, normalised. Craft 5 keeps it on the address as `organizationTaxId`.
     */
    public function customerVatId(Order $order): string
    {
        foreach ([$order->getBillingAddress(), $order->getShippingAddress()] as $address) {
            $vatId = Eu::normalizeVatId($address?->organizationTaxId);

            if ($vatId !== '') {
                return $vatId;
            }
        }

        return '';
    }

    /**
     * How the order is treated for VAT.
     *
     * Note what this deliberately does *not* do: it never overrides the treatment on the basis of
     * how much tax Commerce charged. If the two disagree — an export carrying 19%, a domestic
     * order carrying none — that is a real problem in the shop's tax configuration, and the
     * validator says so instead of the export quietly papering over it.
     */
    public function treatmentForOrder(Order $order): string
    {
        $settings = Plugin::getInstance()->getSettings();
        $home = $this->homeCountry($order);
        $destination = $this->destinationCountry($order);

        if ($destination === '' || $destination === $home) {
            return Treatment::DOMESTIC;
        }

        if (!Eu::isMemberState($destination)) {
            return Treatment::EXPORT;
        }

        // An EU business that gave a VAT ID of its own country takes the supply tax-free and
        // accounts for it itself.
        if (
            $settings->reverseChargeEnabled
            && Eu::vatIdMatchesCountry($this->customerVatId($order), $destination)
        ) {
            return Treatment::REVERSE_CHARGE;
        }

        // Distance selling: taxed in the destination state, declared through the One Stop Shop.
        // Until the shop registers for OSS it keeps charging home VAT, so this stays opt-in.
        if ($settings->ossEnabled && Plugin::getInstance()->isPro()) {
            return Treatment::OSS;
        }

        return Treatment::DOMESTIC;
    }

    /**
     * Which rate band a percentage falls into.
     */
    public function rateBand(float $rate): string
    {
        if ($rate <= 0) {
            return self::BAND_ZERO;
        }

        return $rate >= self::STANDARD_RATE_FLOOR ? self::BAND_STANDARD : self::BAND_REDUCED;
    }

    /**
     * The revenue account and BU-Schlüssel for one bucket of an order.
     *
     * Resolution order: an explicit mapping rule, then shipping's own accounts, then the account
     * for the treatment and rate band.
     *
     * @param array<string, mixed> $context
     * @return array{account: string, taxKey: string, rule: array<string, string>|null}
     */
    public function revenueAccountFor(string $treatment, float $rate, array $context = []): array
    {
        $settings = Plugin::getInstance()->getSettings();

        if (Plugin::getInstance()->isPro()) {
            $rule = $this->matchRule($context);

            if ($rule !== null) {
                return [
                    'account' => $rule['account'],
                    'taxKey' => $rule['taxKey'] ?? '',
                    'rule' => $rule,
                ];
            }
        }

        $band = $this->rateBand($rate);
        $isShipping = (bool)($context['isShipping'] ?? false);

        $account = match ($treatment) {
            Treatment::REVERSE_CHARGE => $settings->accountRevenueEu,
            Treatment::EXPORT => $settings->accountRevenueExport,
            Treatment::TAX_FREE => $settings->accountRevenueTaxFree,
            Treatment::OSS => $settings->getOssMapping($context['countryCode'] ?? '')['account'],
            default => $this->domesticAccount($settings, $band, $isShipping),
        };

        $taxKey = match ($treatment) {
            Treatment::REVERSE_CHARGE => $settings->taxKeyEu,
            Treatment::EXPORT => $settings->taxKeyExport,
            Treatment::TAX_FREE => $settings->taxKeyTaxFree,
            Treatment::OSS => $settings->getOssMapping($context['countryCode'] ?? '')['taxKey'],
            default => match ($band) {
                self::BAND_STANDARD => $settings->taxKeyStandard,
                self::BAND_REDUCED => $settings->taxKeyReduced,
                default => $settings->taxKeyZero,
            },
        };

        return ['account' => $account, 'taxKey' => $taxKey, 'rule' => null];
    }

    private function domesticAccount(Settings $settings, string $band, bool $isShipping): string
    {
        if ($isShipping && $settings->separateShippingRevenue) {
            $account = $band === self::BAND_REDUCED
                ? $settings->accountShippingReduced
                : $settings->accountShippingStandard;

            if ($account !== '') {
                return $account;
            }
        }

        return match ($band) {
            self::BAND_STANDARD => $settings->accountRevenueStandard,
            self::BAND_REDUCED => $settings->accountRevenueReduced,
            default => $settings->accountRevenueZero,
        };
    }

    /**
     * First matching mapping rule, or null.
     *
     * @param array<string, mixed> $context
     * @return array<string, string>|null
     */
    public function matchRule(array $context): ?array
    {
        foreach (Plugin::getInstance()->getSettings()->getAccountRules() as $rule) {
            $subject = match ($rule['match']) {
                'sku' => (string)($context['sku'] ?? ''),
                'productType' => (string)($context['productType'] ?? ''),
                'shippingMethod' => (string)($context['shippingMethod'] ?? ''),
                'category' => $context['categories'] ?? [],
                default => null,
            };

            if ($subject === null) {
                continue;
            }

            if (is_array($subject)) {
                foreach ($subject as $candidate) {
                    if ($this->valueMatches((string)$candidate, $rule['value'])) {
                        return $rule;
                    }
                }

                continue;
            }

            if ($subject !== '' && $this->valueMatches($subject, $rule['value'])) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Case-insensitive, with `*` as a wildcard so a rule can cover a whole SKU prefix.
     */
    private function valueMatches(string $subject, string $pattern): bool
    {
        if (!str_contains($pattern, '*')) {
            return strcasecmp($subject, $pattern) === 0;
        }

        $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/i';

        return (bool)preg_match($regex, $subject);
    }

    /**
     * The mapping context for a line item: everything a rule can match on.
     *
     * @return array<string, mixed>
     */
    public function contextForLineItem(\craft\commerce\models\LineItem $lineItem, string $countryCode): array
    {
        $purchasable = $lineItem->getPurchasable();
        $productType = null;
        $categories = [];

        if ($purchasable instanceof Variant) {
            $productType = $purchasable->getProductTypeHandle();
            $product = $purchasable->getProduct();

            if ($product !== null) {
                // Categories are a content decision, so they are read through the element's own
                // eager-loaded relations rather than assuming a field handle.
                foreach ($product->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                    if (!$field instanceof \craft\fields\Categories) {
                        continue;
                    }

                    try {
                        foreach ($product->getFieldValue($field->handle)->all() as $category) {
                            $categories[] = $category->slug;
                            $categories[] = (string)$category->id;
                        }
                    } catch (\Throwable $e) {
                        Craft::debug("Could not read categories from {$field->handle}: {$e->getMessage()}", 'datevz');
                    }
                }
            }
        }

        return [
            'sku' => $lineItem->getSku(),
            'productType' => $productType,
            'categories' => $categories,
            'countryCode' => $countryCode,
            'isShipping' => false,
        ];
    }
}

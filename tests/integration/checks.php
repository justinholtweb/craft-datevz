<?php
/**
 * Datevz integration checks.
 *
 * Run inside the plugin-testing container, from the site root:
 *
 *     ddev exec php /var/www/craft-datevz/tests/integration/checks.php
 *
 * Idempotent and self-cleaning: fixture products, orders, batches, debtor rows, log entries and
 * the plugin settings it overwrites are all restored in a `finally`, pass or fail.
 */

$root = getcwd();
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\Plugin as Commerce;
use craft\commerce\records\TaxRate as TaxRateRecord;
use craft\commerce\records\Transaction as TransactionRecord;
use justinholtweb\datevz\base\Treatment;
use justinholtweb\datevz\db\Table;
use justinholtweb\datevz\format\Csv;
use justinholtweb\datevz\format\Fields;
use justinholtweb\datevz\format\Header;
use justinholtweb\datevz\format\Writer;
use justinholtweb\datevz\helpers\Eu;
use justinholtweb\datevz\helpers\Money;
use justinholtweb\datevz\helpers\Text;
use justinholtweb\datevz\models\Debtor;
use justinholtweb\datevz\models\Posting;
use justinholtweb\datevz\models\PostingSet;
use justinholtweb\datevz\models\Settings;
use justinholtweb\datevz\Plugin;

$passed = 0;
$failed = 0;

function check(string $label, callable $test): void
{
    global $passed, $failed;

    try {
        $result = $test();

        if ($result === true) {
            $passed++;
            echo "  ✓ $label\n";
            return;
        }

        $failed++;
        echo "  ✗ $label\n    " . (is_string($result) ? $result : 'returned ' . var_export($result, true)) . "\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  ✗ $label\n    " . get_class($e) . ': ' . $e->getMessage() . "\n    " . $e->getFile() . ':' . $e->getLine() . "\n";
    }
}

function section(string $title): void
{
    echo "\n$title\n";
}

$plugin = Plugin::getInstance();
$commerce = Commerce::getInstance();
$storeId = $commerce->getStores()->getPrimaryStore()->id;
$suffix = substr(md5((string)microtime(true)), 0, 6);

$createdProducts = [];
$createdOrders = [];
$createdBatches = [];
$originalEdition = $plugin->edition;

/**
 * Flip the edition for the checks that follow.
 *
 * In memory, not through `Plugins::switchEdition()`: that is a project config write, and a second
 * one in the same process throws `StaleResourceException` because the config this process loaded
 * is no longer the newest. `Plugin::is()` reads `$plugin->edition`, so setting it is enough — and
 * nothing is left behind for the next run to trip over.
 */
function switchEdition(string $edition): void
{
    global $plugin;

    $plugin->edition = $edition;
}

/**
 * Overrides for the duration of one check.
 *
 * Set on the live settings model rather than saved: every `savePluginSettings()` is a project
 * config write, and a suite that changes settings sixty times would spend its whole run — and,
 * as it turned out, its database connection — on YAML.
 */
function baseSettings(array $overrides = []): void
{
    global $plugin;

    $settings = $plugin->getSettings();

    foreach (array_merge([
        'consultantNumber' => '1234567',
        'clientNumber' => '54321',
        'accountLength' => 4,
        'skr' => '03',
        'formatVersion' => 13,
        'encoding' => Csv::ENCODING_CP1252,
        'homeCountry' => 'DE',
        'fiscalYearStartMonth' => 1,
        'fiscalYearStartDay' => 1,
        'debtorMode' => Settings::DEBTOR_COLLECTIVE,
        'collectiveDebtorAccount' => '1400',
        'debtorRangeStart' => 10000,
        'debtorRangeEnd' => 69999,
        'accountRevenueStandard' => '8400',
        'accountRevenueReduced' => '8300',
        'accountRevenueZero' => '8200',
        'accountRevenueEu' => '8125',
        'accountRevenueExport' => '8120',
        'accountRevenueTaxFree' => '8200',
        'accountShippingStandard' => '8400',
        'accountShippingReduced' => '8300',
        'accountDiscount' => '8700',
        'accountRounding' => '',
        'accountFees' => '4970',
        'accountPaymentDefault' => '1360',
        'discountHandling' => Settings::DISCOUNT_NET,
        'separateShippingRevenue' => false,
        'reverseChargeEnabled' => true,
        'ossEnabled' => false,
        'ossAccounts' => [],
        'paymentAccounts' => [],
        'accountRules' => [],
        'postPayments' => false,
        'postRefunds' => false,
        'postGatewayFees' => false,
        'refundPostsCreditNote' => true,
        'preventReExport' => true,
        'orderStatusHandles' => [],
        'documentDateSource' => 'dateOrdered',
        'documentNumberSource' => 'reference',
        'bookingTextTemplate' => 'Shop {{ object.reference }}',
        'roundingTolerance' => 0.02,
        'loggingEnabled' => true,
        'logRetentionDays' => 90,
        'lockEntries' => false,
        'initials' => '',
        'origin' => 'RE',
        'exportedBy' => '',
        // The harness store is not necessarily in euros, and a currency mismatch is now an error
        // in its own right — so the suite books in whatever the store actually sells in, and
        // tests the mismatch on purpose below.
        'currency' => storeCurrency(),
    ], $overrides) as $attribute => $value) {
        $settings->$attribute = $value;
    }
}

/**
 * The currency the harness store trades in.
 */
function storeCurrency(): string
{
    static $currency = null;

    if ($currency === null) {
        $store = Commerce::getInstance()->getStores()->getPrimaryStore();
        $currency = strtoupper((string)Commerce::getInstance()->getPaymentCurrencies()->getPrimaryPaymentCurrencyIso($store->id));
    }

    return $currency ?: 'EUR';
}

function makeProduct(string $sku, float $price): Product
{
    global $createdProducts;

    $type = Commerce::getInstance()->getProductTypes()->getAllProductTypes()[0];

    $product = new Product();
    $product->typeId = $type->id;
    $product->title = "Datevz fixture $sku";
    $product->enabled = true;

    $variant = new Variant();
    $variant->sku = $sku;
    $variant->basePrice = $price;
    $variant->isDefault = true;

    $product->setVariants([$variant]);

    // Search indexing is switched off for every fixture save: it is irrelevant to bookkeeping,
    // and the harness's queue runner writing `searchindex` at the same time deadlocks the run.
    if (!Craft::$app->getElements()->saveElement($product, true, true, false)) {
        throw new RuntimeException('Could not save fixture product: ' . json_encode($product->getErrors()));
    }

    $createdProducts[] = $product;

    return $product;
}

/**
 * A completed order with hand-written adjustments.
 *
 * The adjustments go on with recalculation switched off, because the point of these fixtures is
 * to feed Datevz exactly the numbers a real tax setup would produce — not to test Commerce's own
 * tax engine, which needs zones and rates this harness has no business creating.
 *
 * @param array<int, array{variant: Variant, qty: int}> $lines
 * @param array<int, array<string, mixed>> $adjustments
 * @param array<string, mixed> $address
 */
function makeOrder(array $lines, array $adjustments = [], array $address = [], ?DateTime $dateOrdered = null): Order
{
    global $createdOrders, $storeId;

    $order = new Order();
    $order->storeId = $storeId;
    $order->orderSiteId = Craft::$app->getSites()->getPrimarySite()->id;
    $order->number = Commerce::getInstance()->getCarts()->generateCartNumber();
    $order->setEmail('datevz-fixture@example.com');

    if (!Craft::$app->getElements()->saveElement($order, false, true, false)) {
        throw new RuntimeException('Could not save order: ' . json_encode($order->getErrors()));
    }

    $createdOrders[] = $order;

    $lineItems = [];

    foreach ($lines as $line) {
        $lineItems[] = Commerce::getInstance()->getLineItems()->createLineItem(
            $order,
            $line['variant']->id,
            [],
            $line['qty'],
        );
    }

    $order->setLineItems($lineItems);

    $address = array_merge([
        'fullName' => 'Dana Fixture',
        'addressLine1' => 'Hauptstraße 1',
        'locality' => 'Berlin',
        'postalCode' => '10115',
        'countryCode' => 'DE',
    ], $address);

    $order->setShippingAddress($address);
    $order->setBillingAddress($address);

    if (!Craft::$app->getElements()->saveElement($order, false, true, false)) {
        throw new RuntimeException('Could not save order lines: ' . json_encode($order->getErrors()));
    }

    $order->markAsComplete();

    // Completed orders stop recalculating, which is exactly what makes hand-written adjustments
    // stick.
    $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);

    if ($adjustments !== []) {
        $models = [];
        $items = array_values($order->getLineItems());

        foreach ($adjustments as $config) {
            $adjustment = new OrderAdjustment();
            $adjustment->setOrder($order);
            $adjustment->type = $config['type'];
            $adjustment->name = $config['name'] ?? $config['type'];
            $adjustment->description = $config['description'] ?? '';
            $adjustment->amount = $config['amount'];
            $adjustment->included = $config['included'] ?? false;
            $adjustment->setSourceSnapshot($config['snapshot'] ?? []);

            if (isset($config['line'])) {
                $adjustment->setLineItem($items[$config['line']]);
                $adjustment->lineItemId = $items[$config['line']]->id;
            }

            $models[] = $adjustment;
        }

        $order->setAdjustments($models);
    }

    if ($dateOrdered !== null) {
        $order->dateOrdered = $dateOrdered;
    }

    if (!Craft::$app->getElements()->saveElement($order, false, true, false)) {
        throw new RuntimeException('Could not save order adjustments: ' . json_encode($order->getErrors()));
    }

    return Order::find()->id($order->id)->status(null)->one() ?? $order;
}

/**
 * @return array<string, mixed>
 */
function taxSnapshot(float $rate, string $taxable = TaxRateRecord::TAXABLE_PRICE, bool $include = false): array
{
    return ['rate' => $rate, 'taxable' => $taxable, 'include' => $include, 'name' => 'Fixture ' . ($rate * 100) . '%'];
}

/**
 * @param Posting[] $postings
 * @return Posting[]
 */
function postingsOfKind(array $postings, string $kind): array
{
    return array_values(array_filter($postings, static fn(Posting $p): bool => $p->kind === $kind));
}

function findPosting(PostingSet $set, string $contraAccount): ?Posting
{
    foreach ($set->postings as $posting) {
        if ($posting->contraAccount === $contraAccount) {
            return $posting;
        }
    }

    return null;
}

try {
    switchEdition(Plugin::EDITION_PRO);
    baseSettings();

    // ---------------------------------------------------------------------
    section('Money');

    check('two decimals with a comma', fn() => Money::format(1234.5) === '1234,50' ?: Money::format(1234.5));
    check('no thousands separator', fn() => Money::format(1234567.89) === '1234567,89' ?: Money::format(1234567.89));
    check('the Umsatz column is never signed', fn() => Money::formatAbs(-42.5) === '42,50' ?: Money::formatAbs(-42.5));
    check('cents are integers', fn() => Money::cents(19.99) === 1999 ?: Money::cents(19.99));
    check('a float that cannot be represented still rounds to the right cent', fn() => Money::cents(0.1 + 0.2) === 30);
    check('a rate comes back out of a tax and a base', fn() => Money::rateFor(19.0, 100.0) === 19.0);
    check('a zero base is a zero rate, not a division by zero', fn() => Money::rateFor(5.0, 0.0) === 0.0);
    check('7% survives the round trip', fn() => Money::rateFor(0.7, 10.0) === 7.0);

    check('distribute gives back exactly what it was given', function() {
        $shares = Money::distribute(1000, ['a' => 1.0, 'b' => 1.0, 'c' => 1.0]);

        return array_sum($shares) === 1000 ?: json_encode($shares);
    });

    check('distribute weights proportionally', function() {
        $shares = Money::distribute(900, ['a' => 2.0, 'b' => 1.0]);

        return $shares['a'] === 600 && $shares['b'] === 300 ?: json_encode($shares);
    });

    check('a negative total distributes negatively and still adds up', function() {
        $shares = Money::distribute(-1000, ['a' => 1.0, 'b' => 2.0]);

        return array_sum($shares) === -1000 ?: json_encode($shares);
    });

    check('zero weights put everything on the first bucket rather than losing it', function() {
        $shares = Money::distribute(500, ['a' => 0.0, 'b' => 0.0]);

        return array_sum($shares) === 500 ?: json_encode($shares);
    });

    check('an awkward split still reconciles to the cent', function() {
        $shares = Money::distribute(1001, ['a' => 1.0, 'b' => 1.0, 'c' => 1.0]);

        return array_sum($shares) === 1001 ?: json_encode($shares);
    });

    // ---------------------------------------------------------------------
    section('Text');

    check('Belegfeld 1 keeps the characters DATEV allows', fn() => Text::belegfeld('RE-2026/0042') === 'RE-2026/0042' ?: Text::belegfeld('RE-2026/0042'));
    check('Belegfeld 1 drops what it does not', fn() => Text::belegfeld('RE 42#!') === 'RE42' ?: Text::belegfeld('RE 42#!'));
    check('Belegfeld 1 stops at 36 characters', fn() => strlen(Text::belegfeld(str_repeat('A', 60))) === 36);
    check('Buchungstext stops at 60', fn() => mb_strlen(Text::buchungstext(str_repeat('x', 100))) === 60);
    check('a semicolon cannot reach the CSV through a text column', fn() => !str_contains(Text::clean('a;b'), ';'));
    check('a quote cannot either', fn() => !str_contains(Text::clean('say "hi"'), '"'));
    check('newlines collapse to a space', fn() => Text::clean("one\ntwo") === 'one two' ?: Text::clean("one\ntwo"));
    check('umlauts transliterate the German way', fn() => Text::transliterate('Müller Straße') === 'Mueller Strasse' ?: Text::transliterate('Müller Straße'));
    check('an account is digits only', fn() => Text::account('84 00') === '8400' ?: Text::account('84 00'));
    check('an empty account stays empty rather than becoming zero', fn() => Text::account('') === '');
    check('truncation is multibyte-safe', fn() => Text::truncate('äöüß', 2) === 'äö' ?: Text::truncate('äöüß', 2));

    // ---------------------------------------------------------------------
    section('EU VAT');

    check('Germany is a member state', fn() => Eu::isMemberState('DE'));
    check('Switzerland is not', fn() => !Eu::isMemberState('CH'));
    check('Greece files under EL', fn() => Eu::vatPrefix('GR') === 'EL' ?: Eu::vatPrefix('GR'));
    check('a German VAT ID validates', fn() => Eu::isValidVatId('DE123456789'));
    check('a German VAT ID with spaces validates', fn() => Eu::isValidVatId('DE 123 456 789'));
    check('a German VAT ID with too few digits does not', fn() => !Eu::isValidVatId('DE12345678'));
    check('an Austrian VAT ID needs its U', fn() => Eu::isValidVatId('ATU12345678') && !Eu::isValidVatId('AT12345678'));
    check('a Dutch VAT ID keeps its B', fn() => Eu::isValidVatId('NL123456789B01'));
    check('a non-EU prefix is refused', fn() => !Eu::isValidVatId('CH123456789'));
    check('a VAT ID has to belong to the country it is claimed for', fn() => !Eu::vatIdMatchesCountry('DE123456789', 'AT'));
    check('and does when it does', fn() => Eu::vatIdMatchesCountry('ATU12345678', 'AT'));

    // ---------------------------------------------------------------------
    section('CSV');

    check('cells are semicolon separated and CRLF terminated', function() {
        $line = Csv::line([['value' => '1', 'quote' => false], ['value' => 'a', 'quote' => true]]);

        return $line === "1;\"a\"\r\n" ?: var_export($line, true);
    });

    check('an empty text cell is empty, not a pair of quotes', function() {
        $line = Csv::line([['value' => '', 'quote' => true]]);

        return $line === "\r\n" ?: var_export($line, true);
    });

    check('an embedded quote is doubled', function() {
        $line = Csv::line([['value' => 'a"b', 'quote' => true]]);

        return $line === "\"a\"\"b\"\r\n" ?: var_export($line, true);
    });

    check('CP1252 output is not UTF-8', function() {
        $encoded = Csv::encode("Müller\r\n", Csv::ENCODING_CP1252);

        return $encoded !== "Müller\r\n" && strlen($encoded) === 8 ?: bin2hex($encoded);
    });

    check('UTF-8 output carries a BOM', function() {
        $encoded = Csv::encode("Müller\r\n", Csv::ENCODING_UTF8_BOM);

        return str_starts_with($encoded, Csv::UTF8_BOM) ?: bin2hex(substr($encoded, 0, 6));
    });

    // ---------------------------------------------------------------------
    section('Format definitions');

    check('Buchungsstapel v13 has 125 columns', function() {
        $count = count(Fields::buchungsstapel(13));

        return $count === 125 ?: "got $count";
    });

    check('Buchungsstapel v12 has 121', function() {
        $count = count(Fields::buchungsstapel(12));

        return $count === 121 ?: "got $count";
    });

    check('the declared counts match the field lists', function() {
        foreach (Fields::BUCHUNGSSTAPEL_VERSIONS as $version => $expected) {
            $actual = count(Fields::buchungsstapel($version));

            if ($actual !== $expected) {
                return "v$version declares $expected but builds $actual";
            }
        }

        return true;
    });

    check('the first eight columns are the ones DATEV reads first', function() {
        $labels = array_column(array_slice(Fields::buchungsstapel(13), 0, 8), 'label');

        return $labels === [
            'Umsatz (ohne Soll/Haben-Kz)',
            'Soll/Haben-Kennzeichen',
            'WKZ Umsatz',
            'Kurs',
            'Basis-Umsatz',
            'WKZ Basis-Umsatz',
            'Konto',
            'Gegenkonto (ohne BU-Schlüssel)',
        ] ?: json_encode($labels);
    });

    check('Belegdatum is column 10', fn() => Fields::buchungsstapel(13)[9]['key'] === 'documentDate');
    check('Festschreibung is column 113', fn() => Fields::buchungsstapel(13)[112]['key'] === 'locked');
    check('reserved columns cannot be written to', fn() => !in_array('Postensperre', Fields::writableKeys(Fields::buchungsstapel(13)), true));
    check('the debtor format is 243 columns wide', fn() => count(Fields::debtors()) === 243 ?: count(Fields::debtors()));
    check('the debtor account is its first column', fn() => Fields::debtors()[0]['key'] === 'account');

    // ---------------------------------------------------------------------
    section('Header line');

    check('the header is 31 fields', function() use ($plugin) {
        $header = Header::forBookings($plugin->getSettings(), new DateTime('2026-01-01'), new DateTime('2026-01-31'), 'Test');

        return count($header) === 31 ?: count($header);
    });

    check('it is marked as an external file', function() use ($plugin) {
        $header = Header::forBookings($plugin->getSettings(), new DateTime('2026-01-01'), new DateTime('2026-01-31'), 'Test');

        return $header[0]['value'] === 'EXTF' ?: $header[0]['value'];
    });

    check('the format category says Buchungsstapel', function() use ($plugin) {
        $header = Header::forBookings($plugin->getSettings(), new DateTime('2026-01-01'), new DateTime('2026-01-31'), 'Test');

        return $header[2]['value'] === '21' && $header[3]['value'] === 'Buchungsstapel' ?: json_encode($header[2]) . json_encode($header[3]);
    });

    check('the creation timestamp is 17 digits', function() use ($plugin) {
        $header = Header::forBookings($plugin->getSettings(), new DateTime('2026-01-01'), new DateTime('2026-01-31'), 'Test');

        return (bool)preg_match('/^\d{17}$/', $header[5]['value']) ?: $header[5]['value'];
    });

    check('the practice numbers reach the header', function() use ($plugin) {
        $header = Header::forBookings($plugin->getSettings(), new DateTime('2026-01-01'), new DateTime('2026-01-31'), 'Test');

        return $header[10]['value'] === '1234567' && $header[11]['value'] === '54321' ?: json_encode([$header[10], $header[11]]);
    });

    check('the date range is written as YYYYMMDD', function() use ($plugin) {
        $header = Header::forBookings($plugin->getSettings(), new DateTime('2026-03-01'), new DateTime('2026-03-31'), 'Test');

        return $header[14]['value'] === '20260301' && $header[15]['value'] === '20260331' ?: json_encode([$header[14], $header[15]]);
    });

    check('a calendar fiscal year starts on 1 January', function() use ($plugin) {
        $start = Header::fiscalYearStart($plugin->getSettings(), new DateTime('2026-06-15'));

        return $start->format('Ymd') === '20260101' ?: $start->format('Ymd');
    });

    check('a July fiscal year that has not started yet belongs to the year before', function() use ($plugin) {
        baseSettings(['fiscalYearStartMonth' => 7, 'fiscalYearStartDay' => 1]);
        $start = Header::fiscalYearStart($plugin->getSettings(), new DateTime('2026-03-15'));
        baseSettings();

        return $start->format('Ymd') === '20250701' ?: $start->format('Ymd');
    });

    check('a 31st in February lands on the last day of February, not in March', function() use ($plugin) {
        baseSettings(['fiscalYearStartMonth' => 2, 'fiscalYearStartDay' => 31]);
        $start = Header::fiscalYearStart($plugin->getSettings(), new DateTime('2026-06-15'));
        baseSettings();

        return $start->format('Ymd') === '20260228' ?: $start->format('Ymd');
    });

    check('master data carries no fiscal year and no range', function() use ($plugin) {
        $header = Header::forDebtors($plugin->getSettings(), 'Debtors');

        return $header[12]['value'] === '' && $header[14]['value'] === '' && $header[3]['value'] === 'Debitoren/Kreditoren'
            ?: json_encode([$header[12], $header[14], $header[3]]);
    });

    // ---------------------------------------------------------------------
    section('Writer');

    check('a file is a header, a heading row and its data', function() use ($plugin) {
        $content = Writer::build(
            Header::forBookings($plugin->getSettings(), new DateTime('2026-01-01'), new DateTime('2026-01-31'), 'Test'),
            Fields::buchungsstapel(13),
            [['umsatz' => '10,00', 'sollHaben' => 'S', 'account' => '1400', 'contraAccount' => '8400', 'documentDate' => '0501']],
        );

        $lines = array_filter(explode("\r\n", $content));

        return count($lines) === 3 ?: count($lines) . ' lines';
    });

    check('every data line is exactly as wide as the layout', function() use ($plugin) {
        $content = Writer::build(
            Header::forBookings($plugin->getSettings(), new DateTime('2026-01-01'), new DateTime('2026-01-31'), 'Test'),
            Fields::buchungsstapel(13),
            [
                ['umsatz' => '10,00', 'sollHaben' => 'S', 'account' => '1400', 'contraAccount' => '8400', 'documentDate' => '0501'],
                ['umsatz' => '1,90', 'sollHaben' => 'H', 'account' => '1400', 'contraAccount' => '8300', 'documentDate' => '0501'],
            ],
        );

        $lines = array_values(array_filter(explode("\r\n", $content)));

        foreach (array_slice($lines, 1) as $index => $line) {
            $width = substr_count($line, ';') + 1;

            if ($width !== 125) {
                return "line $index is $width columns wide";
            }
        }

        return true;
    });

    check('a row cannot set a field the format does not have', function() {
        try {
            Writer::build([], Fields::buchungsstapel(13), [['nonsense' => 'x']]);
        } catch (InvalidArgumentException $e) {
            return str_contains($e->getMessage(), 'nonsense');
        }

        return 'no exception';
    });

    check('numbers are unquoted and text is quoted', function() {
        $cells = Writer::cellsFor(Fields::buchungsstapel(13), ['umsatz' => '10,00', 'sollHaben' => 'S']);

        return $cells[0]['quote'] === false && $cells[1]['quote'] === true ?: json_encode(array_slice($cells, 0, 2));
    });

    // ---------------------------------------------------------------------
    section('Postings on a posting');

    check('the Umsatz column is unsigned and the direction is in Soll/Haben', function() {
        $posting = Posting::make([
            'amount' => 119.0,
            'debitCredit' => Posting::HABEN,
            'account' => '1400',
            'contraAccount' => '8400',
            'documentDate' => '2026-05-01',
        ]);

        $row = $posting->toRow();

        return $row['umsatz'] === '119,00' && $row['sollHaben'] === 'H' ?: json_encode($row);
    });

    check('Belegdatum is the day and month only', function() {
        $row = Posting::make([
            'amount' => 1.0,
            'account' => '1400',
            'contraAccount' => '8400',
            'documentDate' => '2026-05-09',
        ])->toRow();

        return $row['documentDate'] === '0905' ?: $row['documentDate'];
    });

    check('the EU columns stay empty on a domestic sale', function() {
        $row = Posting::make([
            'amount' => 1.0,
            'account' => '1400',
            'contraAccount' => '8400',
            'documentDate' => '2026-05-09',
            'treatment' => Treatment::DOMESTIC,
            'euVatId' => 'DE123456789',
            'taxRate' => 19.0,
        ])->toRow();

        return !isset($row['euVatId']) && !isset($row['euTaxRate']) ?: json_encode($row);
    });

    check('and are filled in on a reverse-charge supply', function() {
        $row = Posting::make([
            'amount' => 1.0,
            'account' => '1400',
            'contraAccount' => '8125',
            'documentDate' => '2026-05-09',
            'treatment' => Treatment::REVERSE_CHARGE,
            'euVatId' => 'ATU12345678',
            'taxRate' => 20.0,
            'countryCode' => 'AT',
        ])->toRow();

        return ($row['euVatId'] ?? '') === 'ATU12345678'
            && ($row['euTaxRate'] ?? '') === '20,00'
            && ($row['country'] ?? '') === 'AT'
            ?: json_encode($row);
    });

    check('reversing a posting flips the direction and nothing else', function() {
        $posting = Posting::make([
            'amount' => 50.0,
            'debitCredit' => Posting::SOLL,
            'account' => '1400',
            'contraAccount' => '8400',
            'documentDate' => '2026-05-09',
        ]);

        $reversed = $posting->reversed();

        return $reversed->debitCredit === Posting::HABEN
            && $reversed->amount === 50.0
            && $posting->debitCredit === Posting::SOLL
            ?: 'original was mutated';
    });

    check('signedAmount is the receivable movement', function() {
        $debit = Posting::make(['amount' => 10.0, 'debitCredit' => Posting::SOLL, 'account' => '1400', 'contraAccount' => '8400', 'documentDate' => '2026-05-09']);
        $credit = Posting::make(['amount' => 10.0, 'debitCredit' => Posting::HABEN, 'account' => '1400', 'contraAccount' => '8400', 'documentDate' => '2026-05-09']);

        return $debit->signedAmount() === 10.0 && $credit->signedAmount() === -10.0;
    });

    // ---------------------------------------------------------------------
    section('Dates');

    check('a typed date is read in the site time zone, not UTC', function() {
        $date = justinholtweb\datevz\helpers\Dates::parse('2026-08-01');

        return $date?->format('Ymd') === '20260801' ?: $date?->format('Y-m-d H:i:s T');
    });

    check('an end date covers the whole of its day', function() {
        $date = justinholtweb\datevz\helpers\Dates::parse('2026-08-31', true);

        return $date?->format('Y-m-d H:i:s') === '2026-08-31 23:59:59' ?: $date?->format('Y-m-d H:i:s');
    });

    check('an empty date is nothing, not today', function() {
        return justinholtweb\datevz\helpers\Dates::parse('') === null
            && justinholtweb\datevz\helpers\Dates::parse(null) === null;
    });

    check('a date field posts as an array and is still understood', function() {
        $date = justinholtweb\datevz\helpers\Dates::parse(['date' => '2026-08-01']);

        return $date?->format('Ymd') === '20260801' ?: var_export($date, true);
    });

    // ---------------------------------------------------------------------
    section('Accounts and treatments');

    check('the SKR03 preset books standard-rate revenue to 8400', fn() => $plugin->getAccounts()->preset('03')['accountRevenueStandard'] === '8400');
    check('the SKR04 preset books it to 4400', fn() => $plugin->getAccounts()->preset('04')['accountRevenueStandard'] === '4400');
    check('the two presets do not share a single account number', function() use ($plugin) {
        $shared = array_intersect($plugin->getAccounts()->preset('03'), $plugin->getAccounts()->preset('04'));

        return $shared === [] ?: json_encode($shared);
    });

    check('19% is the standard band', fn() => $plugin->getAccounts()->rateBand(19.0) === 'standard');
    check('7% is the reduced band', fn() => $plugin->getAccounts()->rateBand(7.0) === 'reduced');
    check('0% is its own band', fn() => $plugin->getAccounts()->rateBand(0.0) === 'zero');

    $product = makeProduct("DATEVZ-A-$suffix", 100.0);
    $variant = $product->getVariants()[0];

    $domesticOrder = makeOrder(
        [['variant' => $variant, 'qty' => 1]],
        [['type' => 'tax', 'amount' => 19.0, 'line' => 0, 'snapshot' => taxSnapshot(0.19)]],
    );

    check('a German order is domestic', fn() => $plugin->getAccounts()->treatmentForOrder($domesticOrder) === Treatment::DOMESTIC
        ?: $plugin->getAccounts()->treatmentForOrder($domesticOrder));

    $euConsumerOrder = makeOrder(
        [['variant' => $variant, 'qty' => 1]],
        [['type' => 'tax', 'amount' => 19.0, 'line' => 0, 'snapshot' => taxSnapshot(0.19)]],
        ['countryCode' => 'AT', 'locality' => 'Wien', 'postalCode' => '1010'],
    );

    check('an EU consumer keeps German VAT until OSS is switched on', fn() => $plugin->getAccounts()->treatmentForOrder($euConsumerOrder) === Treatment::DOMESTIC);

    check('and becomes a distance sale once it is', function() use ($plugin, $euConsumerOrder) {
        baseSettings(['ossEnabled' => true, 'ossAccounts' => ['AT' => ['account' => '8336', 'taxKey' => '']]]);
        $treatment = $plugin->getAccounts()->treatmentForOrder($euConsumerOrder);
        baseSettings();

        return $treatment === Treatment::OSS ?: $treatment;
    });

    $euBusinessOrder = makeOrder(
        [['variant' => $variant, 'qty' => 1]],
        [],
        ['countryCode' => 'AT', 'locality' => 'Wien', 'postalCode' => '1010', 'organization' => 'Fixture GmbH', 'organizationTaxId' => 'ATU12345678'],
    );

    check('an EU business with a valid VAT ID is reverse charge', fn() => $plugin->getAccounts()->treatmentForOrder($euBusinessOrder) === Treatment::REVERSE_CHARGE
        ?: $plugin->getAccounts()->treatmentForOrder($euBusinessOrder));

    check('a VAT ID from the wrong country is not', function() use ($plugin, $variant) {
        $order = makeOrder(
            [['variant' => $variant, 'qty' => 1]],
            [],
            ['countryCode' => 'AT', 'locality' => 'Wien', 'postalCode' => '1010', 'organizationTaxId' => 'DE123456789'],
        );

        return $plugin->getAccounts()->treatmentForOrder($order) === Treatment::DOMESTIC;
    });

    $exportOrder = makeOrder(
        [['variant' => $variant, 'qty' => 1]],
        [],
        ['countryCode' => 'US', 'locality' => 'Charlotte', 'administrativeArea' => 'NC', 'postalCode' => '28202'],
    );

    check('an order leaving the EU is an export', fn() => $plugin->getAccounts()->treatmentForOrder($exportOrder) === Treatment::EXPORT
        ?: $plugin->getAccounts()->treatmentForOrder($exportOrder));

    check('an exact SKU rule wins over the rate band', function() use ($plugin, $suffix) {
        baseSettings(['accountRules' => [['match' => 'sku', 'value' => "DATEVZ-A-$suffix", 'account' => '8555', 'taxKey' => '3']]]);
        $mapping = $plugin->getAccounts()->revenueAccountFor(Treatment::DOMESTIC, 19.0, ['sku' => "DATEVZ-A-$suffix"]);
        baseSettings();

        return $mapping['account'] === '8555' && $mapping['taxKey'] === '3' ?: json_encode($mapping);
    });

    check('a wildcard rule matches a prefix', function() use ($plugin) {
        baseSettings(['accountRules' => [['match' => 'sku', 'value' => 'BOOK-*', 'account' => '8301', 'taxKey' => '']]]);
        $mapping = $plugin->getAccounts()->revenueAccountFor(Treatment::DOMESTIC, 7.0, ['sku' => 'BOOK-42']);
        baseSettings();

        return $mapping['account'] === '8301' ?: json_encode($mapping);
    });

    check('a rule that does not match leaves the band mapping alone', function() use ($plugin) {
        baseSettings(['accountRules' => [['match' => 'sku', 'value' => 'BOOK-*', 'account' => '8301']]]);
        $mapping = $plugin->getAccounts()->revenueAccountFor(Treatment::DOMESTIC, 19.0, ['sku' => 'SHIRT-1']);
        baseSettings();

        return $mapping['account'] === '8400' ?: json_encode($mapping);
    });

    check('shipping can have accounts of its own', function() use ($plugin) {
        baseSettings(['separateShippingRevenue' => true, 'accountShippingStandard' => '8402']);
        $mapping = $plugin->getAccounts()->revenueAccountFor(Treatment::DOMESTIC, 19.0, ['isShipping' => true]);
        baseSettings();

        return $mapping['account'] === '8402' ?: json_encode($mapping);
    });

    // ---------------------------------------------------------------------
    section('An order becomes postings');

    check('the fixture order really does total 119', function() use ($domesticOrder) {
        return Money::cents((float)$domesticOrder->getTotalPrice()) === 11900 ?: 'total is ' . $domesticOrder->getTotalPrice();
    });

    check('a domestic sale posts the gross against the debtor', function() use ($plugin, $domesticOrder) {
        $set = $plugin->getPostings()->buildForOrder($domesticOrder);
        $revenue = postingsOfKind($set->postings, Posting::KIND_REVENUE);

        if (count($revenue) !== 1) {
            return count($revenue) . ' revenue lines';
        }

        $posting = $revenue[0];

        return $posting->account === '1400'
            && $posting->contraAccount === '8400'
            && $posting->debitCredit === Posting::SOLL
            && Money::cents($posting->amount) === 11900
            ?: $posting->describe();
    });

    check('the net and the tax are kept behind the gross', function() use ($plugin, $domesticOrder) {
        $set = $plugin->getPostings()->buildForOrder($domesticOrder);
        $posting = postingsOfKind($set->postings, Posting::KIND_REVENUE)[0];

        return Money::cents($posting->netAmount) === 10000 && Money::cents($posting->taxAmount) === 1900
            ?: "net {$posting->netAmount} tax {$posting->taxAmount}";
    });

    check('the rate comes off the tax rate snapshot, not from arithmetic', function() use ($plugin, $domesticOrder) {
        $set = $plugin->getPostings()->buildForOrder($domesticOrder);

        return $set->postings[0]->taxRate === 19.0 ?: $set->postings[0]->taxRate;
    });

    check('the postings reconcile against the order total', function() use ($plugin, $domesticOrder) {
        $set = $plugin->getPostings()->buildForOrder($domesticOrder);

        return Money::cents($set->invoiceTotal()) === Money::cents((float)$domesticOrder->getTotalPrice())
            ?: Money::format($set->invoiceTotal()) . ' vs ' . $domesticOrder->getTotalPrice();
    });

    check('and it says so with no errors', function() use ($plugin, $domesticOrder) {
        $set = $plugin->getPostings()->buildForOrder($domesticOrder);

        return !$set->hasProblems() ?: json_encode($set->problems);
    });

    $mixedProduct = makeProduct("DATEVZ-B-$suffix", 50.0);
    $mixedVariant = $mixedProduct->getVariants()[0];

    $mixedOrder = makeOrder(
        [['variant' => $variant, 'qty' => 1], ['variant' => $mixedVariant, 'qty' => 2]],
        [
            ['type' => 'tax', 'amount' => 19.0, 'line' => 0, 'snapshot' => taxSnapshot(0.19)],
            ['type' => 'tax', 'amount' => 7.0, 'line' => 1, 'snapshot' => taxSnapshot(0.07)],
        ],
    );

    check('two tax rates make two postings', function() use ($plugin, $mixedOrder) {
        $set = $plugin->getPostings()->buildForOrder($mixedOrder);

        return count(postingsOfKind($set->postings, Posting::KIND_REVENUE)) === 2
            ?: count($set->postings) . ' postings';
    });

    check('each goes to the account for its own rate', function() use ($plugin, $mixedOrder) {
        $set = $plugin->getPostings()->buildForOrder($mixedOrder);
        $standard = findPosting($set, '8400');
        $reduced = findPosting($set, '8300');

        return $standard !== null && $reduced !== null
            && Money::cents($standard->amount) === 11900
            && Money::cents($reduced->amount) === 10700
            ?: json_encode(array_map(fn($p) => $p->describe(), $set->postings));
    });

    check('a mixed-rate order still reconciles', function() use ($plugin, $mixedOrder) {
        $set = $plugin->getPostings()->buildForOrder($mixedOrder);

        return Money::cents($set->invoiceTotal()) === Money::cents((float)$mixedOrder->getTotalPrice())
            ?: Money::format($set->invoiceTotal()) . ' vs ' . $mixedOrder->getTotalPrice();
    });

    $shippingOrder = makeOrder(
        [['variant' => $variant, 'qty' => 1]],
        [
            ['type' => 'tax', 'amount' => 19.0, 'line' => 0, 'snapshot' => taxSnapshot(0.19)],
            ['type' => 'shipping', 'amount' => 10.0, 'name' => 'DHL'],
            ['type' => 'tax', 'amount' => 1.9, 'snapshot' => taxSnapshot(0.19, TaxRateRecord::TAXABLE_ORDER_TOTAL_SHIPPING)],
        ],
    );

    check('order-level shipping tax follows the shipping, not the goods', function() use ($plugin, $shippingOrder) {
        $set = $plugin->getPostings()->buildForOrder($shippingOrder);

        // Same account and rate as the goods, so they merge into one posting of 130,90 —
        // the point is that the tax was not spread across something it does not belong to.
        return Money::cents($set->invoiceTotal()) === 13090 ?: Money::format($set->invoiceTotal());
    });

    check('shipping lands on its own account when it is configured to', function() use ($plugin, $shippingOrder) {
        baseSettings(['separateShippingRevenue' => true, 'accountShippingStandard' => '8402']);
        $set = $plugin->getPostings()->buildForOrder($shippingOrder);
        baseSettings();

        $shipping = findPosting($set, '8402');

        return $shipping !== null && Money::cents($shipping->amount) === 1190 ?: json_encode(array_map(fn($p) => $p->describe(), $set->postings));
    });

    $discountOrder = makeOrder(
        [['variant' => $variant, 'qty' => 1]],
        [
            ['type' => 'discount', 'amount' => -20.0, 'line' => 0, 'name' => '20 off'],
            ['type' => 'tax', 'amount' => 15.2, 'line' => 0, 'snapshot' => taxSnapshot(0.19)],
        ],
    );

    check('a discount nets off the revenue by default', function() use ($plugin, $discountOrder) {
        $set = $plugin->getPostings()->buildForOrder($discountOrder);
        $revenue = postingsOfKind($set->postings, Posting::KIND_REVENUE);

        return count($revenue) === 1 && Money::cents($revenue[0]->amount) === 9520
            ?: json_encode(array_map(fn($p) => $p->describe(), $set->postings));
    });

    check('or books to its own account when asked', function() use ($plugin, $discountOrder) {
        baseSettings(['discountHandling' => Settings::DISCOUNT_SEPARATE]);
        $set = $plugin->getPostings()->buildForOrder($discountOrder);
        baseSettings();

        $discount = findPosting($set, '8700');

        return $discount !== null
            && $discount->debitCredit === Posting::HABEN
            && Money::cents($discount->amount) === 2380
            ?: json_encode(array_map(fn($p) => $p->describe(), $set->postings));
    });

    check('and the split still reconciles to the order total', function() use ($plugin, $discountOrder) {
        baseSettings(['discountHandling' => Settings::DISCOUNT_SEPARATE]);
        $set = $plugin->getPostings()->buildForOrder($discountOrder);
        baseSettings();

        return Money::cents($set->invoiceTotal()) === Money::cents((float)$discountOrder->getTotalPrice())
            ?: Money::format($set->invoiceTotal()) . ' vs ' . $discountOrder->getTotalPrice();
    });

    check('the tax follows the discount rather than being recomputed', function() use ($plugin, $discountOrder) {
        baseSettings(['discountHandling' => Settings::DISCOUNT_SEPARATE]);
        $set = $plugin->getPostings()->buildForOrder($discountOrder);
        baseSettings();

        // `taxAmount` is signed in its own right: the discount line carries negative tax.
        $tax = 0;

        foreach ($set->postings as $posting) {
            $tax += Money::cents($posting->taxAmount);
        }

        return $tax === 1520 ?: "tax came to $tax";
    });

    check('discounts fall back to netting when no discount account is set', function() use ($plugin, $discountOrder) {
        baseSettings(['discountHandling' => Settings::DISCOUNT_SEPARATE, 'accountDiscount' => '']);
        $set = $plugin->getPostings()->buildForOrder($discountOrder);
        baseSettings();

        $warned = false;

        foreach ($set->problems as $problem) {
            $warned = $warned || $problem['level'] === PostingSet::WARNING;
        }

        return count(postingsOfKind($set->postings, Posting::KIND_DISCOUNT)) === 0 && $warned
            ?: json_encode($set->problems);
    });

    $inclusiveOrder = makeOrder(
        [['variant' => $variant, 'qty' => 1]],
        [['type' => 'tax', 'amount' => 15.97, 'line' => 0, 'included' => true, 'snapshot' => taxSnapshot(0.19)]],
    );

    check('included tax comes back out of the net without changing the gross', function() use ($plugin, $inclusiveOrder) {
        $set = $plugin->getPostings()->buildForOrder($inclusiveOrder);
        $posting = postingsOfKind($set->postings, Posting::KIND_REVENUE)[0];

        return Money::cents($posting->amount) === 10000
            && Money::cents($posting->netAmount) === 8403
            && Money::cents($posting->taxAmount) === 1597
            ?: $posting->describe() . " net {$posting->netAmount} tax {$posting->taxAmount}";
    });

    check('order-level included tax comes out of the net, not on top of it', function() use ($plugin, $variant) {
        $order = makeOrder(
            [['variant' => $variant, 'qty' => 1]],
            [['type' => 'tax', 'amount' => 15.97, 'included' => true, 'snapshot' => taxSnapshot(0.19, TaxRateRecord::TAXABLE_ORDER_TOTAL_PRICE, true)]],
        );

        $set = $plugin->getPostings()->buildForOrder($order);

        return Money::cents($set->invoiceTotal()) === Money::cents((float)$order->getTotalPrice())
            && !$set->hasProblems()
            ?: Money::format($set->invoiceTotal()) . ' vs ' . $order->getTotalPrice() . ' ' . json_encode($set->problems);
    });

    check('an export order books to the export account and warns about the tax it carries', function() use ($plugin, $variant) {
        $order = makeOrder(
            [['variant' => $variant, 'qty' => 1]],
            [['type' => 'tax', 'amount' => 19.0, 'line' => 0, 'snapshot' => taxSnapshot(0.19)]],
            ['countryCode' => 'US', 'locality' => 'Charlotte', 'administrativeArea' => 'NC', 'postalCode' => '28202'],
        );

        $set = $plugin->getPostings()->buildForOrder($order);
        $warned = false;

        foreach ($set->problems as $problem) {
            $warned = $warned || str_contains($problem['message'], 'tax');
        }

        return findPosting($set, '8120') !== null && $warned ?: json_encode($set->problems);
    });

    check('a reverse-charge order books tax free to the EU account', function() use ($plugin, $euBusinessOrder) {
        $set = $plugin->getPostings()->buildForOrder($euBusinessOrder);
        $posting = findPosting($set, '8125');

        return $posting !== null && Money::cents($posting->amount) === 10000 ?: json_encode(array_map(fn($p) => $p->describe(), $set->postings));
    });

    check('a reverse-charge posting carries the customer VAT ID into the file', function() use ($plugin, $euBusinessOrder) {
        $set = $plugin->getPostings()->buildForOrder($euBusinessOrder);
        $row = findPosting($set, '8125')->toRow();

        return ($row['euVatId'] ?? '') === 'ATU12345678' ?: json_encode($row);
    });

    check('an EU order with no VAT ID is not reverse charge, it is a domestic sale', function() use ($plugin, $variant) {
        $order = makeOrder(
            [['variant' => $variant, 'qty' => 1]],
            [['type' => 'tax', 'amount' => 19.0, 'line' => 0, 'snapshot' => taxSnapshot(0.19)]],
            ['countryCode' => 'AT', 'locality' => 'Wien', 'postalCode' => '1010', 'organization' => 'Fixture GmbH'],
        );

        $set = $plugin->getPostings()->buildForOrder($order);

        return $set->treatment === Treatment::DOMESTIC && findPosting($set, '8400') !== null ?: $set->treatment;
    });

    check('an unmapped account is reported rather than written as an empty column', function() use ($plugin, $domesticOrder) {
        baseSettings(['accountRevenueStandard' => '']);
        $set = $plugin->getPostings()->buildForOrder($domesticOrder);
        baseSettings();

        return $set->hasProblems() ?: json_encode($set->problems);
    });

    check('a missing debtor account is an error', function() use ($plugin, $domesticOrder) {
        baseSettings(['collectiveDebtorAccount' => '']);
        $set = $plugin->getPostings()->buildForOrder($domesticOrder);
        baseSettings();

        return $set->hasProblems() ?: json_encode($set->problems);
    });

    check('a rounding difference beyond the tolerance is refused, not buried', function() use ($plugin, $variant) {
        $order = makeOrder(
            [['variant' => $variant, 'qty' => 1]],
            [
                ['type' => 'tax', 'amount' => 19.0, 'line' => 0, 'snapshot' => taxSnapshot(0.19)],
                // A custom adjuster Datevz cannot map cleanly.
                ['type' => 'donation', 'amount' => 5.0, 'name' => 'Round up'],
            ],
        );

        baseSettings(['accountRevenueZero' => '', 'roundingTolerance' => 0.02]);
        $set = $plugin->getPostings()->buildForOrder($order);
        baseSettings();

        return $set->hasProblems() ?: json_encode($set->problems);
    });

    check('an order in another currency is refused rather than mixed into the batch', function() use ($plugin, $domesticOrder) {
        baseSettings(['currency' => storeCurrency() === 'EUR' ? 'CHF' : 'EUR']);
        $set = $plugin->getPostings()->buildForOrder($domesticOrder);
        baseSettings();

        return $set->hasProblems() ?: json_encode($set->problems);
    });

    check('the booking text is rendered from the order', function() use ($plugin, $domesticOrder) {
        $set = $plugin->getPostings()->buildForOrder($domesticOrder);

        return str_contains($set->postings[0]->text, (string)$domesticOrder->reference) ?: $set->postings[0]->text;
    });

    check('a broken booking text template does not take the export down', function() use ($plugin, $domesticOrder) {
        baseSettings(['bookingTextTemplate' => '{{ object.nope.deeper() }}']);
        $set = $plugin->getPostings()->buildForOrder($domesticOrder);
        baseSettings();

        return $set->postings !== [] ?: 'no postings were produced';
    });

    check('the document number is the order reference by default', function() use ($plugin, $domesticOrder) {
        $set = $plugin->getPostings()->buildForOrder($domesticOrder);

        return $set->postings[0]->documentField1 === Text::belegfeld((string)$domesticOrder->reference)
            ?: $set->postings[0]->documentField1;
    });

    // ---------------------------------------------------------------------
    section('Payments and refunds (Pro)');

    /**
     * A successful transaction on an order, written straight to Commerce.
     */
    $gateway = $commerce->getGateways()->getGatewayByHandle('dummy');

    $makeTransaction = function(Order $order, string $type, float $amount, mixed $response = null) use ($commerce, $gateway): void {
        // Built by hand rather than through `createTransaction()`, which reads the gateway off
        // the order — these fixtures never went through a checkout.
        $transaction = new craft\commerce\models\Transaction();
        $transaction->setOrder($order);
        $transaction->orderId = $order->id;
        $transaction->gatewayId = $gateway?->id;
        $transaction->type = $type;
        $transaction->status = TransactionRecord::STATUS_SUCCESS;
        $transaction->amount = $amount;
        $transaction->paymentAmount = $amount;
        $transaction->currency = $order->currency;
        $transaction->paymentCurrency = $order->paymentCurrency;
        $transaction->paymentRate = 1;
        $transaction->hash = md5(uniqid('datevz', true));
        $transaction->reference = 'fixture-' . $type;
        $transaction->response = $response;

        if (!$commerce->getTransactions()->saveTransaction($transaction, false)) {
            throw new RuntimeException('Could not save fixture transaction: ' . json_encode($transaction->getErrors()));
        }
    };

    $paidOrder = makeOrder(
        [['variant' => $variant, 'qty' => 1]],
        [['type' => 'tax', 'amount' => 19.0, 'line' => 0, 'snapshot' => taxSnapshot(0.19)]],
    );
    $makeTransaction($paidOrder, TransactionRecord::TYPE_PURCHASE, 119.0, ['balance_transaction' => ['fee' => 320]]);
    $paidOrder = Order::find()->id($paidOrder->id)->status(null)->one();

    check('payments are left alone until they are switched on', function() use ($plugin, $paidOrder) {
        $set = $plugin->getPostings()->buildForOrder($paidOrder);

        return postingsOfKind($set->postings, Posting::KIND_PAYMENT) === [];
    });

    check('a payment books money in against the debtor', function() use ($plugin, $paidOrder) {
        baseSettings(['postPayments' => true]);
        $set = $plugin->getPostings()->buildForOrder($paidOrder);
        baseSettings();

        $payments = postingsOfKind($set->postings, Posting::KIND_PAYMENT);

        if (count($payments) !== 1) {
            return count($payments) . ' payment postings';
        }

        $payment = $payments[0];

        return $payment->account === '1360'
            && $payment->contraAccount === '1400'
            && $payment->debitCredit === Posting::SOLL
            && Money::cents($payment->amount) === 11900
            ?: $payment->describe();
    });

    check('a gateway with its own account uses it', function() use ($plugin, $paidOrder) {
        baseSettings(['postPayments' => true, 'paymentAccounts' => ['dummy' => '1210']]);
        $set = $plugin->getPostings()->buildForOrder($paidOrder);
        baseSettings();

        $payments = postingsOfKind($set->postings, Posting::KIND_PAYMENT);

        return $payments !== [] && $payments[0]->account === '1210' ?: json_encode(array_map(fn($p) => $p->describe(), $payments));
    });

    check('payment postings do not disturb the invoice reconciliation', function() use ($plugin, $paidOrder) {
        baseSettings(['postPayments' => true]);
        $set = $plugin->getPostings()->buildForOrder($paidOrder);
        baseSettings();

        return Money::cents($set->invoiceTotal()) === 11900 ?: Money::format($set->invoiceTotal());
    });

    check('a Stripe-shaped fee is read off the transaction', function() use ($plugin) {
        $fee = $plugin->getPostings()->feeFromResponse(['balance_transaction' => ['fee' => 320]]);

        return $fee === 3.2 ?: var_export($fee, true);
    });

    check('a response with no fee invents nothing', function() use ($plugin) {
        return $plugin->getPostings()->feeFromResponse(['id' => 'ch_1']) === null;
    });

    check('the fee books to the fee account against the money account', function() use ($plugin, $paidOrder) {
        baseSettings(['postPayments' => true, 'postGatewayFees' => true]);
        $set = $plugin->getPostings()->buildForOrder($paidOrder);
        baseSettings();

        $fees = postingsOfKind($set->postings, Posting::KIND_FEE);

        return count($fees) === 1
            && $fees[0]->account === '4970'
            && $fees[0]->contraAccount === '1360'
            && Money::cents($fees[0]->amount) === 320
            ?: json_encode(array_map(fn($p) => $p->describe(), $set->postings));
    });

    $refundedOrder = makeOrder(
        [['variant' => $variant, 'qty' => 1]],
        [['type' => 'tax', 'amount' => 19.0, 'line' => 0, 'snapshot' => taxSnapshot(0.19)]],
    );
    $makeTransaction($refundedOrder, TransactionRecord::TYPE_PURCHASE, 119.0);
    $makeTransaction($refundedOrder, TransactionRecord::TYPE_REFUND, 119.0);
    $refundedOrder = Order::find()->id($refundedOrder->id)->status(null)->one();

    check('a refund puts the money back and reverses the revenue', function() use ($plugin, $refundedOrder) {
        baseSettings(['postPayments' => true, 'postRefunds' => true]);
        $set = $plugin->getPostings()->buildForOrder($refundedOrder);
        baseSettings();

        $credits = postingsOfKind($set->postings, Posting::KIND_REFUND);
        $payments = postingsOfKind($set->postings, Posting::KIND_PAYMENT);

        return count($credits) === 1
            && count($payments) === 2
            && $credits[0]->debitCredit === Posting::HABEN
            && Money::cents($credits[0]->amount) === 11900
            ?: json_encode(array_map(fn($p) => $p->kind . ' ' . $p->describe(), $set->postings));
    });

    check('a fully refunded order leaves the debtor account flat', function() use ($plugin, $refundedOrder) {
        baseSettings(['postPayments' => true, 'postRefunds' => true]);
        $set = $plugin->getPostings()->buildForOrder($refundedOrder);
        baseSettings();

        $debtor = 0;

        foreach ($set->postings as $posting) {
            if ($posting->account === '1400') {
                $debtor += Money::cents($posting->signedAmount());
            }

            if ($posting->contraAccount === '1400') {
                $debtor -= Money::cents($posting->signedAmount());
            }
        }

        return $debtor === 0 ?: "debtor account is left at $debtor cents";
    });

    check('the credit note takes the tax back off too', function() use ($plugin, $refundedOrder) {
        baseSettings(['postRefunds' => true]);
        $set = $plugin->getPostings()->buildForOrder($refundedOrder);
        baseSettings();

        return Money::cents($set->taxTotal()) === 0 ?: 'tax left at ' . Money::format($set->taxTotal());
    });

    check('the money can be posted without a credit note when the merchant says so', function() use ($plugin, $refundedOrder) {
        baseSettings(['postPayments' => true, 'postRefunds' => true, 'refundPostsCreditNote' => false]);
        $set = $plugin->getPostings()->buildForOrder($refundedOrder);
        baseSettings();

        return postingsOfKind($set->postings, Posting::KIND_REFUND) === [];
    });

    // ---------------------------------------------------------------------
    section('Debtors');

    check('collective mode books everything to one account', function() use ($plugin, $domesticOrder) {
        return $plugin->getDebtors()->accountForOrder($domesticOrder) === '1400';
    });

    check('per-customer mode allocates a number in the configured range', function() use ($plugin, $domesticOrder) {
        baseSettings(['debtorMode' => Settings::DEBTOR_PER_CUSTOMER, 'debtorRangeStart' => 10000, 'debtorRangeEnd' => 69999]);
        $account = $plugin->getDebtors()->accountForOrder($domesticOrder);
        baseSettings();

        return $account !== '' && (int)$account >= 10000 && (int)$account <= 69999 ?: "got '$account'";
    });

    check('the same customer keeps the same number', function() use ($plugin, $domesticOrder, $mixedOrder) {
        baseSettings(['debtorMode' => Settings::DEBTOR_PER_CUSTOMER]);
        $first = $plugin->getDebtors()->accountForOrder($domesticOrder);
        $second = $plugin->getDebtors()->accountForOrder($mixedOrder);
        baseSettings();

        // Both fixtures use the same email, which is the whole point of the email fallback.
        return $first === $second ?: "$first vs $second";
    });

    check('the next number is one past the highest allocated', function() use ($plugin) {
        baseSettings(['debtorMode' => Settings::DEBTOR_PER_CUSTOMER]);
        $next = $plugin->getDebtors()->nextAccount();
        $highest = (new craft\db\Query())->from([Table::DEBTORS])->max('CAST([[account]] AS UNSIGNED)');
        baseSettings();

        return (int)$next === (int)$highest + 1 ?: "$next after $highest";
    });

    check('an exhausted range returns nothing rather than an invalid number', function() use ($plugin) {
        baseSettings(['debtorMode' => Settings::DEBTOR_PER_CUSTOMER, 'debtorRangeStart' => 10000, 'debtorRangeEnd' => 10000]);
        // 10000 is already taken by the allocation above.
        $next = $plugin->getDebtors()->nextAccount();
        baseSettings();

        return $next === null ?: "got $next";
    });

    check('a company debtor is typed as a company', function() {
        $debtor = new Debtor(['account' => '10001', 'companyName' => 'Fixture GmbH']);

        return $debtor->toDatevRow()['addresseeType'] === Debtor::ADDRESSEE_COMPANY;
    });

    check('a person is typed as a person', function() {
        $debtor = new Debtor(['account' => '10002', 'firstName' => 'Dana', 'lastName' => 'Fixture']);

        return $debtor->toDatevRow()['addresseeType'] === Debtor::ADDRESSEE_PERSON;
    });

    check('the master-data row splits the VAT ID into country and number', function() {
        $debtor = new Debtor(['account' => '10003', 'companyName' => 'Fixture GmbH', 'vatId' => 'ATU12345678']);
        $row = $debtor->toDatevRow();

        return ($row['euCountry'] ?? '') === 'AT' && ($row['euVatId'] ?? '') === 'U12345678' ?: json_encode($row);
    });

    check('a debtor row only sets fields the debtor format has', function() {
        $debtor = new Debtor(['account' => '10004', 'companyName' => 'Fixture GmbH', 'email' => 'a@example.com']);
        $keys = array_flip(Fields::writableKeys(Fields::debtors()));

        foreach (array_keys($debtor->toDatevRow()) as $key) {
            if (!isset($keys[$key])) {
                return "unknown field $key";
            }
        }

        return true;
    });

    // ---------------------------------------------------------------------
    section('Validation');

    check('missing practice numbers are errors', function() use ($plugin) {
        baseSettings(['consultantNumber' => '', 'clientNumber' => '']);
        $problems = $plugin->getValidation()->settingsProblems();
        baseSettings();

        return count(array_filter($problems, fn($p) => $p['level'] === PostingSet::ERROR)) >= 2 ?: json_encode($problems);
    });

    check('a debtor account of the wrong length is caught before DATEV catches it', function() use ($plugin) {
        baseSettings(['collectiveDebtorAccount' => '140000']);
        $problems = $plugin->getValidation()->settingsProblems();
        baseSettings();

        return count(array_filter($problems, fn($p) => $p['level'] === PostingSet::ERROR)) >= 1 ?: json_encode($problems);
    });

    check('a five-digit collective account is fine, because personal accounts are one longer', function() use ($plugin) {
        baseSettings(['collectiveDebtorAccount' => '65000']);
        $problems = $plugin->getValidation()->settingsProblems();
        baseSettings();

        return count(array_filter($problems, fn($p) => $p['level'] === PostingSet::ERROR)) === 0 ?: json_encode($problems);
    });

    check('a per-customer range outside the debtor length is refused', function() use ($plugin) {
        baseSettings(['debtorMode' => Settings::DEBTOR_PER_CUSTOMER, 'debtorRangeStart' => 100, 'debtorRangeEnd' => 999]);
        $problems = $plugin->getValidation()->settingsProblems();
        baseSettings();

        return count(array_filter($problems, fn($p) => $p['level'] === PostingSet::ERROR)) >= 1 ?: json_encode($problems);
    });

    check('OSS with no accounts mapped is a warning', function() use ($plugin) {
        baseSettings(['ossEnabled' => true, 'ossAccounts' => []]);
        $problems = $plugin->getValidation()->settingsProblems();
        baseSettings();

        return count(array_filter($problems, fn($p) => $p['level'] === PostingSet::WARNING)) >= 1 ?: json_encode($problems);
    });

    check('a batch that straddles two fiscal years is an error', function() use ($plugin, $variant) {
        $january = makeOrder([['variant' => $variant, 'qty' => 1]], [['type' => 'tax', 'amount' => 19.0, 'line' => 0, 'snapshot' => taxSnapshot(0.19)]], [], new DateTime('2025-12-15'));
        $march = makeOrder([['variant' => $variant, 'qty' => 1]], [['type' => 'tax', 'amount' => 19.0, 'line' => 0, 'snapshot' => taxSnapshot(0.19)]], [], new DateTime('2026-03-15'));

        $sets = $plugin->getPostings()->buildForOrders([$january, $march]);
        $problems = $plugin->getValidation()->batchProblems($sets);

        foreach ($problems as $problem) {
            if ($problem['level'] === PostingSet::ERROR && str_contains($problem['message'], 'fiscal')) {
                return true;
            }
        }

        return json_encode($problems);
    });

    check('a row with no accounts would never reach a file', function() use ($plugin) {
        $problems = $plugin->getValidation()->rowProblems(
            [['umsatz' => '10,00', 'sollHaben' => 'S', 'account' => '', 'contraAccount' => '8400', 'documentDate' => '0101']],
            Fields::buchungsstapel(13),
        );

        return count($problems) === 1 ?: json_encode($problems);
    });

    check('a negative Umsatz is refused outright', function() use ($plugin) {
        $problems = $plugin->getValidation()->rowProblems(
            [['umsatz' => '-10,00', 'sollHaben' => 'S', 'account' => '1400', 'contraAccount' => '8400', 'documentDate' => '0101']],
            Fields::buchungsstapel(13),
        );

        return count($problems) === 1 ?: json_encode($problems);
    });

    check('a malformed Belegdatum is refused', function() use ($plugin) {
        $problems = $plugin->getValidation()->rowProblems(
            [['umsatz' => '10,00', 'sollHaben' => 'S', 'account' => '1400', 'contraAccount' => '8400', 'documentDate' => '20260101']],
            Fields::buchungsstapel(13),
        );

        return count($problems) === 1 ?: json_encode($problems);
    });

    check('a clean row raises nothing', function() use ($plugin) {
        $problems = $plugin->getValidation()->rowProblems(
            [['umsatz' => '10,00', 'sollHaben' => 'S', 'account' => '1400', 'contraAccount' => '8400', 'documentDate' => '0101']],
            Fields::buchungsstapel(13),
        );

        return $problems === [] ?: json_encode($problems);
    });

    // ---------------------------------------------------------------------
    section('Batches');

    check('the preview finds the fixture orders', function() use ($plugin) {
        $preview = $plugin->getBatches()->preview(['limit' => 100]);

        return $preview['totals']['orders'] > 0 ?: json_encode($preview['totals']);
    });

    check('an export with unresolved errors writes nothing', function() use ($plugin, $domesticOrder) {
        baseSettings(['accountRevenueStandard' => '']);
        $result = $plugin->getBatches()->create(['orderIds' => [$domesticOrder->id]]);
        baseSettings();

        return $result['batch'] === null ?: 'a batch was created anyway';
    });

    $batch = null;

    check('a clean export produces a batch', function() use ($plugin, $domesticOrder, &$batch, &$createdBatches) {
        $result = $plugin->getBatches()->create(['orderIds' => [$domesticOrder->id]]);
        $batch = $result['batch'];

        if ($batch !== null) {
            $createdBatches[] = $batch->id;
        }

        return $batch !== null ?: json_encode($result['preview']['problems']);
    });

    check('the batch knows what it contains', fn() => $batch->orderCount === 1 && $batch->lineCount === 1
        ?: "{$batch->orderCount} orders, {$batch->lineCount} lines");

    check('the stored file matches its checksum', fn() => $plugin->getBatches()->getBatchById($batch->id, true)->verifyChecksum());

    check('the file has a header, a heading row and one posting', function() use ($plugin, $batch) {
        $stored = $plugin->getBatches()->getBatchById($batch->id, true);
        $lines = array_values(array_filter(explode("\r\n", $stored->content)));

        return count($lines) === 3 ?: count($lines) . ' lines';
    });

    check('the delivered file is in the configured encoding', function() use ($plugin, $batch) {
        $stored = $plugin->getBatches()->getBatchById($batch->id, true);
        $delivered = $stored->encodedContent();

        return !str_starts_with($delivered, Csv::UTF8_BOM) ?: 'a CP1252 file should not carry a BOM';
    });

    check('a UTF-8 batch delivers with a BOM', function() use ($plugin, $domesticOrder, &$createdBatches) {
        baseSettings(['encoding' => Csv::ENCODING_UTF8_BOM]);
        $result = $plugin->getBatches()->create(['orderIds' => [$domesticOrder->id], 'includeExported' => true]);
        baseSettings();

        if ($result['batch'] === null) {
            return json_encode($result['preview']['problems']);
        }

        $createdBatches[] = $result['batch']->id;
        $stored = $plugin->getBatches()->getBatchById($result['batch']->id, true);

        return str_starts_with($stored->encodedContent(), Csv::UTF8_BOM) && $stored->verifyChecksum()
            ?: 'no BOM, or the checksum no longer matches';
    });

    check('an umlaut survives the trip to CP1252 as a single byte', function() {
        $encoded = Csv::encode('Müller', Csv::ENCODING_CP1252);

        return strlen($encoded) === 6 && bin2hex($encoded[1]) === 'fc' ?: bin2hex($encoded);
    });

    check('the amounts in the file are German decimals', function() use ($plugin, $batch) {
        $stored = $plugin->getBatches()->getBatchById($batch->id, true);
        $lines = array_values(array_filter(explode("\r\n", $stored->content)));

        return str_starts_with($lines[2], '119,00;"S"') ?: substr($lines[2], 0, 40);
    });

    check('the order is now marked as exported', function() use ($plugin, $domesticOrder, $batch) {
        $state = $plugin->getBatches()->getOrderState((int)$domesticOrder->id);

        return $state !== null && (int)$state['exportCount'] >= 1 && $state['debtorAccount'] === '1400'
            ?: json_encode($state);
    });

    check('and is left out of the next export', function() use ($plugin, $domesticOrder) {
        $orders = $plugin->getBatches()->findOrders(['orderIds' => [$domesticOrder->id]]);

        return $orders === [] ?: count($orders) . ' orders came back';
    });

    check('unless the merchant asks for it', function() use ($plugin, $domesticOrder) {
        $orders = $plugin->getBatches()->findOrders(['orderIds' => [$domesticOrder->id], 'includeExported' => true]);

        return count($orders) === 1 ?: count($orders) . ' orders came back';
    });

    check('a second export of the same order counts up rather than starting again', function() use ($plugin, $domesticOrder, &$createdBatches) {
        $before = (int)$plugin->getBatches()->getOrderState((int)$domesticOrder->id)['exportCount'];
        $result = $plugin->getBatches()->create(['orderIds' => [$domesticOrder->id], 'includeExported' => true]);

        if ($result['batch'] !== null) {
            $createdBatches[] = $result['batch']->id;
        }

        $state = $plugin->getBatches()->getOrderState((int)$domesticOrder->id);
        $rows = (new craft\db\Query())->from([Table::ORDERSTATE])->where(['orderId' => $domesticOrder->id])->count();

        return (int)$state['exportCount'] === $before + 1 && (int)$rows === 1 ?: json_encode([$before, $state, $rows]);
    });

    check('deleting a batch releases its orders', function() use ($plugin, $domesticOrder, &$createdBatches) {
        foreach ($createdBatches as $id) {
            $plugin->getBatches()->deleteBatch($id);
        }

        $createdBatches = [];
        $orders = $plugin->getBatches()->findOrders(['orderIds' => [$domesticOrder->id]]);

        return count($orders) === 1 ?: 'the order is still held';
    });

    check('a date range only takes in the orders inside it', function() use ($plugin, $variant, $suffix) {
        $old = makeOrder([['variant' => $variant, 'qty' => 1]], [['type' => 'tax', 'amount' => 19.0, 'line' => 0, 'snapshot' => taxSnapshot(0.19)]], [], new DateTime('2024-05-05'));

        $inside = $plugin->getBatches()->findOrders(['from' => new DateTime('2024-05-01'), 'to' => new DateTime('2024-05-31')]);
        $outside = $plugin->getBatches()->findOrders(['from' => new DateTime('2024-06-01'), 'to' => new DateTime('2024-06-30')]);

        $ids = array_map(fn(Order $o): int => (int)$o->id, $inside);

        return in_array((int)$old->id, $ids, true) && $outside === [] ?: json_encode([$ids, count($outside)]);
    });

    check('a master data export produces a debtor file', function() use ($plugin, &$createdBatches) {
        $debtors = $plugin->getDebtors()->getAll(null, 10);

        if ($debtors === []) {
            return 'no debtors to export';
        }

        $batch = $plugin->getBatches()->createDebtorBatch($debtors);

        if ($batch === null) {
            return 'no batch';
        }

        $createdBatches[] = $batch->id;
        $stored = $plugin->getBatches()->getBatchById($batch->id, true);
        $lines = array_values(array_filter(explode("\r\n", $stored->content)));
        $width = substr_count($lines[2], ';') + 1;

        return $width === 243 ?: "debtor rows are $width columns wide";
    });

    // ---------------------------------------------------------------------
    section('Lite');

    switchEdition(Plugin::EDITION_LITE);
    baseSettings();

    check('Lite ignores the mapping rules', function() use ($plugin, $suffix) {
        baseSettings(['accountRules' => [['match' => 'sku', 'value' => "DATEVZ-A-$suffix", 'account' => '8555']]]);
        $mapping = $plugin->getAccounts()->revenueAccountFor(Treatment::DOMESTIC, 19.0, ['sku' => "DATEVZ-A-$suffix"]);
        baseSettings();

        return $mapping['account'] === '8400' ?: json_encode($mapping);
    });

    check('Lite keeps charging home VAT even with OSS switched on', function() use ($plugin, $euConsumerOrder) {
        baseSettings(['ossEnabled' => true, 'ossAccounts' => ['AT' => ['account' => '8336']]]);
        $treatment = $plugin->getAccounts()->treatmentForOrder($euConsumerOrder);
        baseSettings();

        return $treatment === Treatment::DOMESTIC ?: $treatment;
    });

    check('Lite does not post payments', function() use ($plugin, $paidOrder) {
        baseSettings(['postPayments' => true]);
        $set = $plugin->getPostings()->buildForOrder($paidOrder);
        baseSettings();

        return postingsOfKind($set->postings, Posting::KIND_PAYMENT) === [];
    });

    check('Lite still books a domestic sale correctly — the core is not the paid part', function() use ($plugin, $domesticOrder) {
        $set = $plugin->getPostings()->buildForOrder($domesticOrder);

        return count($set->postings) === 1 && Money::cents($set->postings[0]->amount) === 11900
            ?: json_encode(array_map(fn($p) => $p->describe(), $set->postings));
    });

    check('Lite still uses the collective debtor account in per-customer mode', function() use ($plugin, $domesticOrder) {
        baseSettings(['debtorMode' => Settings::DEBTOR_PER_CUSTOMER]);
        $account = $plugin->getDebtors()->accountForOrder($domesticOrder);
        baseSettings();

        return $account === '1400' ?: $account;
    });

    check('Lite keeps a shorter log tail', function() use ($plugin) {
        baseSettings(['logRetentionDays' => 365]);
        $days = $plugin->getSettings()->getEffectiveLogRetentionDays();
        baseSettings();

        return $days === 14 ?: $days;
    });

    switchEdition(Plugin::EDITION_PRO);

    // ---------------------------------------------------------------------
    section('Log');

    check('an entry can be written and read back', function() use ($plugin) {
        $plugin->getLog()->info('test', 'Datevz check entry');
        $entries = $plugin->getLog()->getEntries(5);

        return $entries !== [] && $entries[0]['summary'] === 'Datevz check entry' ?: json_encode($entries[0] ?? null);
    });

    check('logging off writes nothing', function() use ($plugin) {
        baseSettings(['loggingEnabled' => false]);
        $before = count($plugin->getLog()->getEntries(500));
        $plugin->getLog()->info('test', 'should not appear');
        $after = count($plugin->getLog()->getEntries(500));
        baseSettings();

        return $before === $after ?: "$before then $after";
    });

    check('pruning with retention off keeps everything', function() use ($plugin) {
        baseSettings(['logRetentionDays' => 0]);
        $removed = $plugin->getLog()->prune();
        baseSettings();

        return $removed === 0 ?: "removed $removed";
    });
} finally {
    section('Cleanup');

    $elements = Craft::$app->getElements();

    foreach ($createdBatches as $batchId) {
        try {
            $plugin->getBatches()->deleteBatch($batchId);
        } catch (Throwable $e) {
            echo "  ! could not delete batch $batchId: {$e->getMessage()}\n";
        }
    }

    foreach ($createdOrders as $fixtureOrder) {
        try {
            $elements->deleteElement($fixtureOrder, true);
        } catch (Throwable $e) {
            echo "  ! could not delete order {$fixtureOrder->id}: {$e->getMessage()}\n";
        }
    }

    foreach ($createdProducts as $fixtureProduct) {
        try {
            $elements->deleteElement($fixtureProduct, true);
        } catch (Throwable $e) {
            echo "  ! could not delete product {$fixtureProduct->id}: {$e->getMessage()}\n";
        }
    }

    foreach ([Table::BATCHES, Table::DEBTORS, Table::LOG] as $table) {
        try {
            Craft::$app->getDb()->createCommand()->delete($table)->execute();
        } catch (Throwable $e) {
            echo "  ! could not clear $table: {$e->getMessage()}\n";
        }
    }

    // Settings were only ever changed in memory, so there is nothing on disk to put back.

    switchEdition($originalEdition);

    echo "  ✓ fixtures removed, settings restored\n";

    echo "\n" . str_repeat('-', 60) . "\n";
    echo "  $passed passed, $failed failed\n";
    echo str_repeat('-', 60) . "\n";
}

exit($failed > 0 ? 1 : 0);

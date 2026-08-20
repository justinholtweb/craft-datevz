<?php

namespace justinholtweb\datevz\services;

use Craft;
use craft\base\Component;
use DateTimeInterface;
use justinholtweb\datevz\base\Treatment;
use justinholtweb\datevz\format\Header;
use justinholtweb\datevz\helpers\Text;
use justinholtweb\datevz\models\PostingSet;
use justinholtweb\datevz\models\Settings;
use justinholtweb\datevz\Plugin;

/**
 * Everything that can be checked before a file leaves the building.
 *
 * DATEV's own import is unhelpful when it refuses a batch: it names the file, not the line, and
 * certainly not the setting behind it. Each check here exists because getting it wrong produces
 * an import error whose message points nowhere near the cause.
 */
class Validation extends Component
{
    /**
     * Settings that would make any export invalid.
     *
     * @return array<int, array{level: string, message: string}>
     */
    public function settingsProblems(?Settings $settings = null): array
    {
        $settings ??= Plugin::getInstance()->getSettings();
        $problems = [];

        if ($settings->getParsedConsultantNumber() === '') {
            $problems[] = $this->problem(PostingSet::ERROR, Craft::t('datevz', 'The consultant number (Berater) is missing.'));
        }

        if ($settings->getParsedClientNumber() === '') {
            $problems[] = $this->problem(PostingSet::ERROR, Craft::t('datevz', 'The client number (Mandant) is missing.'));
        }

        if ($settings->debtorMode === Settings::DEBTOR_COLLECTIVE) {
            $account = Text::account($settings->collectiveDebtorAccount);

            if ($account === '') {
                $problems[] = $this->problem(PostingSet::ERROR, Craft::t('datevz', 'No collective debtor account is set.'));
            } elseif (!in_array(strlen($account), [$settings->accountLength, $settings->getDebtorAccountLength()], true)) {
                // Sachkonten are as long as the header says; personal accounts are one longer.
                // Anything else is refused by the import with a message about the account master.
                $problems[] = $this->problem(PostingSet::ERROR, Craft::t('datevz', 'The collective debtor account must be {sachkonto} or {debtor} digits long.', [
                    'sachkonto' => $settings->accountLength,
                    'debtor' => $settings->getDebtorAccountLength(),
                ]));
            }
        }

        if ($settings->debtorMode === Settings::DEBTOR_PER_CUSTOMER) {
            $length = $settings->getDebtorAccountLength();

            foreach (['debtorRangeStart', 'debtorRangeEnd'] as $attribute) {
                if (strlen((string)$settings->$attribute) !== $length) {
                    $problems[] = $this->problem(PostingSet::ERROR, Craft::t('datevz', 'Debtor numbers must be {length} digits long, so the range cannot include {value}.', [
                        'length' => $length,
                        'value' => $settings->$attribute,
                    ]));
                }
            }
        }

        if (Text::account($settings->accountRevenueStandard) === '') {
            $problems[] = $this->problem(PostingSet::ERROR, Craft::t('datevz', 'No revenue account is set for the standard rate.'));
        }

        foreach ([
            'accountRevenueStandard', 'accountRevenueReduced', 'accountRevenueZero',
            'accountRevenueEu', 'accountRevenueExport', 'accountRevenueTaxFree',
            'accountDiscount', 'accountRounding', 'accountFees', 'accountPaymentDefault',
        ] as $attribute) {
            $value = (string)$settings->$attribute;

            if ($value === '') {
                continue;
            }

            if (Text::account($value) !== $value || strlen($value) !== $settings->accountLength) {
                $problems[] = $this->problem(PostingSet::WARNING, Craft::t('datevz', '“{value}” does not look like a {length}-digit Sachkonto ({attribute}).', [
                    'value' => $value,
                    'length' => $settings->accountLength,
                    'attribute' => $attribute,
                ]));
            }
        }

        if ($settings->ossEnabled && $settings->ossAccounts === []) {
            $problems[] = $this->problem(PostingSet::WARNING, Craft::t('datevz', 'One Stop Shop is on, but no destination accounts are mapped.'));
        }

        if ($settings->postPayments && $settings->accountPaymentDefault === '' && $settings->paymentAccounts === []) {
            $problems[] = $this->problem(PostingSet::WARNING, Craft::t('datevz', 'Payments are being posted, but no money account is mapped.'));
        }

        return $problems;
    }

    /**
     * Checks that only make sense across a whole batch.
     *
     * @param PostingSet[] $sets
     * @return array<int, array{level: string, message: string, orderId?: int|null, reference?: string}>
     */
    public function batchProblems(array $sets, ?Settings $settings = null): array
    {
        $settings ??= Plugin::getInstance()->getSettings();
        $problems = [];

        if ($sets === []) {
            return [$this->problem(PostingSet::ERROR, Craft::t('datevz', 'No orders match the export.'))];
        }

        $fiscalYears = [];
        $documentNumbers = [];

        foreach ($sets as $set) {
            foreach ($set->problems as $problem) {
                $problems[] = $problem + ['orderId' => $set->orderId, 'reference' => $set->orderReference];
            }

            if ($set->documentDate instanceof DateTimeInterface) {
                $fiscalYears[Header::fiscalYearStart($settings, $set->documentDate)->format('Y-m-d')] = true;
            }

            foreach ($set->postings as $posting) {
                $number = $posting->documentField1;

                if ($number === '') {
                    continue;
                }

                $documentNumbers[$number][$set->orderId] = true;
            }
        }

        // Belegdatum carries a day and a month, and the year comes from the fiscal year in the
        // header line. A batch that straddles two of them books half its postings into the wrong
        // year — silently, because every row is individually valid.
        if (count($fiscalYears) > 1) {
            $problems[] = $this->problem(PostingSet::ERROR, Craft::t('datevz', 'The orders fall in {count} different fiscal years. Export one year at a time.', [
                'count' => count($fiscalYears),
            ]));
        }

        foreach ($documentNumbers as $number => $orderIds) {
            if (count($orderIds) > 1) {
                $problems[] = $this->problem(PostingSet::WARNING, Craft::t('datevz', 'Document number “{number}” is used by {count} different orders.', [
                    'number' => $number,
                    'count' => count($orderIds),
                ]));
            }
        }

        return $problems;
    }

    /**
     * Rows that would be refused by the import, checked against the layout they will be written
     * into. This is the last line of defence, and it runs on every batch.
     *
     * @param array<int, array<string, string>> $rows
     * @param array<int, array{key: string|null, label: string, type: string}> $fields
     * @return array<int, array{level: string, message: string}>
     */
    public function rowProblems(array $rows, array $fields): array
    {
        $problems = [];
        $keys = array_flip(\justinholtweb\datevz\format\Fields::writableKeys($fields));

        foreach ($rows as $index => $row) {
            $line = $index + 3; // the header line and the column headings come first

            foreach (array_keys($row) as $key) {
                if (!isset($keys[$key])) {
                    $problems[] = $this->problem(PostingSet::ERROR, Craft::t('datevz', 'Line {line} sets a field this format does not have ({field}).', [
                        'line' => $line,
                        'field' => $key,
                    ]));
                }
            }

            if (($row['account'] ?? '') === '' || ($row['contraAccount'] ?? '') === '') {
                $problems[] = $this->problem(PostingSet::ERROR, Craft::t('datevz', 'Line {line} has no account or no contra account.', [
                    'line' => $line,
                ]));
            }

            if (str_starts_with((string)($row['umsatz'] ?? ''), '-')) {
                $problems[] = $this->problem(PostingSet::ERROR, Craft::t('datevz', 'Line {line} has a negative Umsatz — the direction belongs in the Soll/Haben column.', [
                    'line' => $line,
                ]));
            }

            if (!in_array($row['sollHaben'] ?? '', ['S', 'H'], true)) {
                $problems[] = $this->problem(PostingSet::ERROR, Craft::t('datevz', 'Line {line} has no Soll/Haben marker.', ['line' => $line]));
            }

            if (!preg_match('/^\d{4}$/', (string)($row['documentDate'] ?? ''))) {
                $problems[] = $this->problem(PostingSet::ERROR, Craft::t('datevz', 'Line {line} has no valid Belegdatum.', ['line' => $line]));
            }
        }

        return $problems;
    }

    /**
     * A short summary line for the CP: "3 errors, 2 warnings".
     *
     * @param array<int, array{level: string, message: string}> $problems
     */
    public function summarize(array $problems): string
    {
        $counts = [PostingSet::ERROR => 0, PostingSet::WARNING => 0, PostingSet::INFO => 0];

        foreach ($problems as $problem) {
            $level = $problem['level'] ?? PostingSet::INFO;
            $counts[$level] = ($counts[$level] ?? 0) + 1;
        }

        if ($counts[PostingSet::ERROR] === 0 && $counts[PostingSet::WARNING] === 0) {
            return Craft::t('datevz', 'No problems found.');
        }

        return Craft::t('datevz', '{errors} errors, {warnings} warnings', [
            'errors' => $counts[PostingSet::ERROR],
            'warnings' => $counts[PostingSet::WARNING],
        ]);
    }

    /**
     * @return array{level: string, message: string}
     */
    private function problem(string $level, string $message): array
    {
        return ['level' => $level, 'message' => $message];
    }

    /**
     * Treatments seen in a set of postings, for the CP summary.
     *
     * @param PostingSet[] $sets
     * @return array<string, int>
     */
    public function treatmentBreakdown(array $sets): array
    {
        $counts = array_fill_keys(Treatment::all(), 0);

        foreach ($sets as $set) {
            if (!isset($counts[$set->treatment])) {
                $counts[$set->treatment] = 0;
            }

            $counts[$set->treatment]++;
        }

        return array_filter($counts);
    }
}

<?php

namespace justinholtweb\datevz\models;

use craft\base\Model;
use DateTimeInterface;
use justinholtweb\datevz\helpers\Money;

/**
 * Everything Datevz worked out about one order: the postings it produced, and everything it found
 * wrong on the way.
 *
 * Problems travel with the postings rather than being thrown, because a batch of 400 orders with
 * one unmapped product should still show the merchant the other 399 and exactly which order to
 * fix — not stop at the first exception.
 */
class PostingSet extends Model
{
    public const ERROR = 'error';
    public const WARNING = 'warning';
    public const INFO = 'info';

    public ?int $orderId = null;

    public string $orderReference = '';

    public string $treatment = '';

    public string $debtorAccount = '';

    public ?DateTimeInterface $documentDate = null;

    /** @var Posting[] */
    public array $postings = [];

    /** @var array<int, array{level: string, message: string}> */
    public array $problems = [];

    /** The order total the postings are reconciled against. */
    public float $orderTotal = 0.0;

    public function addProblem(string $level, string $message): void
    {
        $this->problems[] = ['level' => $level, 'message' => $message];
    }

    /**
     * Whether anything at this level was found.
     *
     * Deliberately not `hasErrors()`: Yii's Model already has one, with a different signature and
     * a different meaning (attribute validation), and overriding it is a fatal error at load time
     * rather than a bug you find later.
     */
    public function hasProblems(string $level = self::ERROR): bool
    {
        foreach ($this->problems as $problem) {
            if ($problem['level'] === $level) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, array{level: string, message: string}>
     */
    public function problemsOfLevel(string $level): array
    {
        return array_values(array_filter(
            $this->problems,
            static fn(array $problem): bool => $problem['level'] === $level,
        ));
    }

    /**
     * The invoice side only: what the customer was billed, by the receivable movement.
     */
    public function invoiceTotal(): float
    {
        $cents = 0;

        foreach ($this->postings as $posting) {
            if (in_array($posting->kind, [Posting::KIND_PAYMENT, Posting::KIND_FEE], true)) {
                continue;
            }

            $cents += Money::cents($posting->signedAmount());
        }

        return Money::fromCents($cents);
    }

    public function paymentTotal(): float
    {
        $cents = 0;

        foreach ($this->postings as $posting) {
            if ($posting->kind !== Posting::KIND_PAYMENT) {
                continue;
            }

            $cents += Money::cents($posting->amount) * ($posting->isCredit() ? -1 : 1);
        }

        return Money::fromCents($cents);
    }

    /**
     * The VAT in the invoice postings.
     *
     * `taxAmount` is signed in its own right — a discount line carries negative tax — so this
     * adds them up as they are. Flipping the sign for credit postings as well would count a
     * reversal twice in the wrong direction.
     */
    public function taxTotal(): float
    {
        $cents = 0;

        foreach ($this->postings as $posting) {
            if ($posting->kind === Posting::KIND_PAYMENT || $posting->kind === Posting::KIND_FEE) {
                continue;
            }

            $cents += Money::cents($posting->taxAmount);
        }

        return Money::fromCents($cents);
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function toRows(): array
    {
        return array_map(static fn(Posting $posting): array => $posting->toRow(), $this->postings);
    }

    public function count(): int
    {
        return count($this->postings);
    }
}

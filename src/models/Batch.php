<?php

namespace justinholtweb\datevz\models;

use craft\base\Model;
use craft\helpers\Json;
use DateTimeInterface;
use justinholtweb\datevz\format\Csv;
use justinholtweb\datevz\records\BatchRecord;

/**
 * A file that was produced, with everything needed to say what it contained and prove it has not
 * been altered since.
 */
class Batch extends Model
{
    public ?int $id = null;
    public string $type = BatchRecord::TYPE_BOOKINGS;
    public string $name = '';
    public string $fileName = '';
    public string $encoding = Csv::ENCODING_CP1252;
    public int $formatVersion = 13;
    public DateTimeInterface|string|null $dateFrom = null;
    public DateTimeInterface|string|null $dateTo = null;
    public int $orderCount = 0;
    public int $lineCount = 0;
    public float $totalAmount = 0.0;
    public string $checksum = '';
    public ?string $content = null;
    public ?int $createdBy = null;
    public DateTimeInterface|string|null $dateCreated = null;
    public DateTimeInterface|string|null $dateUpdated = null;

    /** @var array<int, array{level: string, message: string, orderId?: int|null, reference?: string}> */
    public array $problems = [];

    /** @var array<string, mixed> */
    public array $settingsSnapshot = [];

    public function isBookings(): bool
    {
        return $this->type === BatchRecord::TYPE_BOOKINGS;
    }

    /**
     * The file as it is delivered: the stored UTF-8 document, converted to the encoding the batch
     * was produced under.
     *
     * The content is kept as UTF-8 rather than as CP1252 bytes because a CP1252 byte sequence is
     * not valid UTF-8, and a utf8mb4 column rejects it outright — the conversion belongs at the
     * point of delivery, not in the database.
     */
    public function encodedContent(): string
    {
        return Csv::encode((string)$this->content, $this->encoding);
    }

    /**
     * Whether the file still hashes to what was recorded when it was written. The checksum is
     * over the delivered bytes, because that is the copy the tax practice holds.
     */
    public function verifyChecksum(): bool
    {
        return $this->content !== null && hash('sha256', $this->encodedContent()) === $this->checksum;
    }

    public function sizeInBytes(): int
    {
        return $this->content === null ? 0 : strlen($this->encodedContent());
    }

    /**
     * @return array<int, array{level: string, message: string, orderId?: int|null, reference?: string}>
     */
    public function problemsOfLevel(string $level): array
    {
        return array_values(array_filter(
            $this->problems,
            static fn(array $problem): bool => ($problem['level'] ?? '') === $level,
        ));
    }

    public function contentType(): string
    {
        return Csv::contentType($this->encoding);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRecord(array $row, bool $withContent = false): self
    {
        $batch = new self();
        $batch->id = (int)$row['id'];
        $batch->type = (string)$row['type'];
        $batch->name = (string)$row['name'];
        $batch->fileName = (string)$row['fileName'];
        $batch->encoding = (string)$row['encoding'];
        $batch->formatVersion = (int)$row['formatVersion'];
        $batch->dateFrom = $row['dateFrom'] ?? null;
        $batch->dateTo = $row['dateTo'] ?? null;
        $batch->orderCount = (int)$row['orderCount'];
        $batch->lineCount = (int)$row['lineCount'];
        $batch->totalAmount = (float)$row['totalAmount'];
        $batch->checksum = (string)$row['checksum'];
        $batch->createdBy = isset($row['createdBy']) ? (int)$row['createdBy'] : null;
        $batch->dateCreated = $row['dateCreated'] ?? null;
        $batch->dateUpdated = $row['dateUpdated'] ?? null;
        $batch->problems = Json::decodeIfJson($row['problems'] ?? '[]') ?: [];
        $batch->settingsSnapshot = Json::decodeIfJson($row['settingsSnapshot'] ?? '[]') ?: [];

        if ($withContent) {
            $batch->content = $row['content'] ?? null;
        }

        return $batch;
    }
}

<?php

namespace justinholtweb\datevz\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use justinholtweb\datevz\helpers\Dates;
use justinholtweb\datevz\helpers\Money;
use justinholtweb\datevz\models\PostingSet;
use justinholtweb\datevz\Plugin;
use yii\console\ExitCode;

/**
 * Exporting from the command line, so a monthly batch can be a cron job.
 *
 *     php craft datevz/export/run --from=2026-01-01 --to=2026-01-31
 */
class ExportController extends Controller
{
    /** Start of the period, in any format Craft understands. */
    public ?string $from = null;

    /** End of the period. Inclusive: the whole of that day. */
    public ?string $to = null;

    /** Comma-separated order status handles. Defaults to whatever the settings say. */
    public ?string $statuses = null;

    /** Show what would be exported, write nothing. */
    public bool $dryRun = false;

    /** Export even when there are problems. Recorded in the log. */
    public bool $force = false;

    /** Also include orders that have been exported before. */
    public bool $includeExported = false;

    /** Write the file here as well as storing it. */
    public ?string $path = null;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), match ($actionID) {
            'run' => ['from', 'to', 'statuses', 'dryRun', 'force', 'includeExported', 'path'],
            default => [],
        });
    }

    /**
     * Build a Buchungsstapel for a period.
     */
    public function actionRun(): int
    {
        $plugin = Plugin::getInstance();

        if (!Plugin::commerceIsReady()) {
            $this->stderr("Commerce is not installed or not enabled.\n", Console::FG_RED);

            return ExitCode::UNAVAILABLE;
        }

        $criteria = [
            'from' => Dates::parse($this->from),
            'to' => Dates::parse($this->to, true),
            'statuses' => $this->statuses === null
                ? []
                : array_values(array_filter(array_map('trim', explode(',', $this->statuses)))),
            'includeExported' => $this->includeExported,
        ];

        if ($this->dryRun) {
            $preview = $plugin->getBatches()->preview($criteria);
            $this->report($preview['totals'], $preview['problems']);

            return $this->hasBlockingProblems($preview['problems']) ? ExitCode::DATAERR : ExitCode::OK;
        }

        $result = $plugin->getBatches()->create($criteria, ['force' => $this->force]);
        $this->report($result['preview']['totals'], $result['preview']['problems']);

        if ($result['batch'] === null) {
            $this->stderr("Nothing was exported.\n", Console::FG_RED);

            return ExitCode::DATAERR;
        }

        $batch = $result['batch'];
        $this->stdout("Batch {$batch->id}: {$batch->fileName}\n", Console::FG_GREEN);

        if ($this->path !== null && $batch->content !== null) {
            if (@file_put_contents($this->path, $batch->encodedContent()) === false) {
                $this->stderr("Could not write to {$this->path}.\n", Console::FG_RED);

                return ExitCode::IOERR;
            }

            $this->stdout("Written to {$this->path}\n");
        }

        return ExitCode::OK;
    }

    /**
     * List the batches that have been created.
     */
    public function actionList(): int
    {
        foreach (Plugin::getInstance()->getBatches()->getBatches(null, 50) as $batch) {
            $this->stdout(sprintf(
                "%-5s %-34s %5d orders %6d lines %12s  %s\n",
                $batch->id,
                mb_substr($batch->name, 0, 34),
                $batch->orderCount,
                $batch->lineCount,
                Money::format($batch->totalAmount),
                $batch->fileName,
            ));
        }

        return ExitCode::OK;
    }

    /**
     * @param array<string, float|int> $totals
     * @param array<int, array<string, mixed>> $problems
     */
    private function report(array $totals, array $problems): void
    {
        $this->stdout(sprintf(
            "%d orders, %d lines, %s gross, %s tax\n",
            $totals['orders'],
            $totals['lines'],
            Money::format((float)$totals['gross']),
            Money::format((float)$totals['tax']),
        ));

        foreach ($problems as $problem) {
            $level = $problem['level'] ?? PostingSet::INFO;
            $colour = match ($level) {
                PostingSet::ERROR => Console::FG_RED,
                PostingSet::WARNING => Console::FG_YELLOW,
                default => Console::FG_GREY,
            };

            $reference = isset($problem['reference']) && $problem['reference'] !== ''
                ? " [{$problem['reference']}]"
                : '';

            $this->stdout('  ' . strtoupper($level) . $reference . ': ' . ($problem['message'] ?? '') . "\n", $colour);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $problems
     */
    private function hasBlockingProblems(array $problems): bool
    {
        foreach ($problems as $problem) {
            if (($problem['level'] ?? '') === PostingSet::ERROR) {
                return true;
            }
        }

        return false;
    }
}

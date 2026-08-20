<?php

namespace justinholtweb\datevz\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use justinholtweb\datevz\Plugin;
use yii\console\ExitCode;

/**
 * Debtor master data from the command line (Pro).
 */
class DebtorsController extends Controller
{
    /** Write the file here as well as storing it. */
    public ?string $path = null;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), match ($actionID) {
            'export' => ['path'],
            default => [],
        });
    }

    /**
     * Export every known debtor as a Debitoren/Kreditoren file.
     */
    public function actionExport(): int
    {
        $plugin = Plugin::getInstance();

        if (!$plugin->isPro()) {
            $this->stderr("Debtor master data is a Pro feature.\n", Console::FG_RED);

            return ExitCode::UNAVAILABLE;
        }

        $debtors = $plugin->getDebtors()->getAll(null, 5000);
        $batch = $plugin->getBatches()->createDebtorBatch($debtors);

        if ($batch === null) {
            $this->stderr("There are no debtors to export.\n", Console::FG_YELLOW);

            return ExitCode::DATAERR;
        }

        $this->stdout("Batch {$batch->id}: {$batch->lineCount} debtors\n", Console::FG_GREEN);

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
     * List allocated debtor numbers.
     */
    public function actionList(): int
    {
        foreach (Plugin::getInstance()->getDebtors()->getAll(null, 200) as $debtor) {
            $this->stdout(sprintf("%-10s %-40s %s\n", $debtor->account, $debtor->displayName(), (string)$debtor->email));
        }

        return ExitCode::OK;
    }
}

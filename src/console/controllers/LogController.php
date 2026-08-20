<?php

namespace justinholtweb\datevz\console\controllers;

use craft\console\Controller;
use justinholtweb\datevz\Plugin;
use yii\console\ExitCode;

/**
 * Log housekeeping.
 */
class LogController extends Controller
{
    /**
     * Delete log entries older than the retention window.
     */
    public function actionPrune(): int
    {
        $removed = Plugin::getInstance()->getLog()->prune();
        $this->stdout("$removed entries removed\n");

        return ExitCode::OK;
    }
}

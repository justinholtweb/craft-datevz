<?php

namespace justinholtweb\datevz\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\datevz\Plugin;
use yii\web\Response;

/**
 * Small helpers for the settings screen. The settings themselves are saved by Craft.
 */
class SettingsController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        // Every screen here is a control panel screen. Without this, an action posted to the
        // site URL renders a CP template in site mode and 500s on a template it cannot find.
        $this->requireCpRequest();

        $this->requireAdmin();

        return true;
    }

    /**
     * The account numbers a chart of accounts starts from, so the merchant can fill the form in
     * one click and then change whatever their practice does differently.
     */
    public function actionPreset(): Response
    {
        $this->requireAcceptsJson();

        $skr = (string)$this->request->getRequiredParam('skr');

        return $this->asJson([
            'accounts' => Plugin::getInstance()->getAccounts()->preset($skr),
        ]);
    }

    /**
     * Re-run the settings checks without saving, for the "Check settings" button.
     */
    public function actionCheck(): Response
    {
        $this->requireAcceptsJson();

        $problems = Plugin::getInstance()->getValidation()->settingsProblems();

        return $this->asJson([
            'problems' => $problems,
            'summary' => Plugin::getInstance()->getValidation()->summarize($problems),
        ]);
    }
}

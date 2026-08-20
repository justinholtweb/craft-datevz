<?php

namespace justinholtweb\datevz\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\datevz\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Debtor accounts and their master-data export (Pro).
 */
class DebtorsController extends Controller
{
    /**
     * @throws ForbiddenHttpException
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        // Every screen here is a control panel screen. Without this, an action posted to the
        // site URL renders a CP template in site mode and 500s on a template it cannot find.
        $this->requireCpRequest();

        $this->requirePermission('datevz-manageDebtors');

        if (!Plugin::getInstance()->isPro()) {
            throw new ForbiddenHttpException(Craft::t('datevz', 'Debtor accounts are a Pro feature.'));
        }

        return true;
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $search = (string)$this->request->getParam('search', '');

        return $this->renderTemplate('datevz/debtors/_index', [
            'debtors' => $plugin->getDebtors()->getAll($search !== '' ? $search : null),
            'search' => $search,
            'settings' => $plugin->getSettings(),
            'nextAccount' => $plugin->getDebtors()->nextAccount(),
        ]);
    }

    public function actionExport(): ?Response
    {
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $debtors = $plugin->getDebtors()->getAll(null, 5000);
        $batch = $plugin->getBatches()->createDebtorBatch($debtors);

        if ($batch === null) {
            $this->setFailFlash(Craft::t('datevz', 'There are no debtors to export.'));

            return $this->redirectToPostedUrl();
        }

        $this->setSuccessFlash(Craft::t('datevz', 'Master data exported.'));

        return $this->redirect('datevz/batches/' . $batch->id);
    }
}

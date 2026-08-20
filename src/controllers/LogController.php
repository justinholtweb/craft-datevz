<?php

namespace justinholtweb\datevz\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\datevz\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The log (Pro).
 */
class LogController extends Controller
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

        $this->requirePermission('datevz-viewLog');

        if (!Plugin::getInstance()->isPro()) {
            throw new ForbiddenHttpException(Craft::t('datevz', 'The log is a Pro feature.'));
        }

        return true;
    }

    public function actionIndex(): Response
    {
        $level = $this->request->getParam('level');

        return $this->renderTemplate('datevz/log/_index', [
            'entries' => Plugin::getInstance()->getLog()->getEntries(200, $level ?: null),
            'level' => $level,
        ]);
    }

    /**
     * @throws NotFoundHttpException
     */
    public function actionDetail(int $entryId): Response
    {
        $entry = Plugin::getInstance()->getLog()->getEntry($entryId);

        if ($entry === null) {
            throw new NotFoundHttpException('Log entry not found');
        }

        return $this->renderTemplate('datevz/log/_detail', ['entry' => $entry]);
    }

    public function actionPrune(): ?Response
    {
        $this->requirePostRequest();

        $removed = Plugin::getInstance()->getLog()->prune();

        $this->setSuccessFlash(Craft::t('datevz', '{count} entries removed.', ['count' => $removed]));

        return $this->redirectToPostedUrl();
    }
}

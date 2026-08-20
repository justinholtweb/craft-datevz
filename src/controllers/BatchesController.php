<?php

namespace justinholtweb\datevz\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\datevz\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Batches: what has been exported, and the files themselves.
 */
class BatchesController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        // Every screen here is a control panel screen. Without this, an action posted to the
        // site URL renders a CP template in site mode and 500s on a template it cannot find.
        $this->requireCpRequest();

        $this->requirePermission('datevz-viewBatches');

        return true;
    }

    public function actionIndex(): Response
    {
        return $this->renderTemplate('datevz/batches/_index', [
            'batches' => Plugin::getInstance()->getBatches()->getBatches(),
            'canManage' => Craft::$app->getUser()->checkPermission('datevz-createBatches'),
        ]);
    }

    /**
     * @throws NotFoundHttpException
     */
    public function actionDetail(int $batchId): Response
    {
        $plugin = Plugin::getInstance();
        $batch = $plugin->getBatches()->getBatchById($batchId, true);

        if ($batch === null) {
            throw new NotFoundHttpException('Batch not found');
        }

        // The stored document is UTF-8, so it can be shown as it is. What the practice receives
        // is the same document in the batch's own encoding — see `Batch::encodedContent()`.
        $preview = (string)$batch->content;

        return $this->renderTemplate('datevz/batches/_detail', [
            'batch' => $batch,
            'orders' => $plugin->getBatches()->getBatchOrders($batchId),
            'lines' => array_slice(preg_split('/\r\n|\n/', $preview) ?: [], 0, 200),
            'truncated' => $batch->lineCount > 198,
            'canManage' => Craft::$app->getUser()->checkPermission('datevz-createBatches'),
        ]);
    }

    /**
     * @throws NotFoundHttpException
     */
    public function actionDownload(): Response
    {
        $batchId = (int)$this->request->getRequiredParam('batchId');
        $batch = Plugin::getInstance()->getBatches()->getBatchById($batchId, true);

        if ($batch === null || $batch->content === null) {
            throw new NotFoundHttpException('Batch not found');
        }

        Plugin::getInstance()->getLog()->info('download', Craft::t('datevz', '{name} downloaded', [
            'name' => $batch->fileName,
        ]), null, [], $batch->id);

        return $this->response->sendContentAsFile(
            $batch->encodedContent(),
            $batch->fileName,
            ['mimeType' => $batch->contentType()],
        );
    }

    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('datevz-createBatches');

        $batchId = (int)$this->request->getRequiredBodyParam('batchId');

        if (!Plugin::getInstance()->getBatches()->deleteBatch($batchId)) {
            $this->setFailFlash(Craft::t('datevz', 'The batch could not be deleted.'));

            return $this->redirectToPostedUrl();
        }

        $this->setSuccessFlash(Craft::t('datevz', 'Batch deleted. Its orders can be exported again.'));

        return $this->redirect('datevz/batches');
    }
}

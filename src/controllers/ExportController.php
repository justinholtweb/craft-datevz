<?php

namespace justinholtweb\datevz\controllers;

use Craft;
use craft\commerce\Plugin as Commerce;
use justinholtweb\datevz\helpers\Dates;
use craft\web\Controller;
use justinholtweb\datevz\models\PostingSet;
use justinholtweb\datevz\Plugin;
use yii\web\Response;

/**
 * The export screen: choose a period, see exactly what it would post, then write the file.
 */
class ExportController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        // Every screen here is a control panel screen. Without this, an action posted to the
        // site URL renders a CP template in site mode and 500s on a template it cannot find.
        $this->requireCpRequest();

        $this->requirePermission('datevz-createBatches');

        return true;
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $criteria = $this->criteriaFromRequest();

        return $this->renderTemplate('datevz/export/_index', [
            'plugin' => $plugin,
            'settings' => $plugin->getSettings(),
            'criteria' => $criteria,
            'statuses' => $this->orderStatuses(),
            'preview' => null,
            'problems' => $plugin->getValidation()->settingsProblems(),
        ]);
    }

    /**
     * Dry run. Same code path as the export, minus the writing.
     */
    public function actionPreview(): Response
    {
        $plugin = Plugin::getInstance();
        $criteria = $this->criteriaFromRequest();
        $preview = $plugin->getBatches()->preview($criteria);

        return $this->renderTemplate('datevz/export/_index', [
            'plugin' => $plugin,
            'settings' => $plugin->getSettings(),
            'criteria' => $criteria,
            'statuses' => $this->orderStatuses(),
            'preview' => $preview,
            'problems' => $preview['problems'],
        ]);
    }

    public function actionCreate(): ?Response
    {
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $criteria = $this->criteriaFromRequest();
        $force = (bool)$this->request->getBodyParam('force');

        $result = $plugin->getBatches()->create($criteria, ['force' => $force]);

        if ($result['batch'] === null) {
            $errors = array_filter(
                $result['preview']['problems'],
                static fn(array $problem): bool => ($problem['level'] ?? '') === PostingSet::ERROR,
            );

            $this->setFailFlash(Craft::t('datevz', 'Nothing was exported: {count} problems need fixing first.', [
                'count' => count($errors),
            ]));

            return $this->renderTemplate('datevz/export/_index', [
                'plugin' => $plugin,
                'settings' => $plugin->getSettings(),
                'criteria' => $criteria,
                'statuses' => $this->orderStatuses(),
                'preview' => $result['preview'],
                'problems' => $result['preview']['problems'],
            ]);
        }

        $this->setSuccessFlash(Craft::t('datevz', 'Batch created.'));

        return $this->redirect('datevz/batches/' . $result['batch']->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function criteriaFromRequest(): array
    {
        return [
            'from' => Dates::parse($this->request->getParam('from')),
            'to' => Dates::parse($this->request->getParam('to'), true),
            'statuses' => array_values(array_filter((array)$this->request->getParam('statuses', []))),
            'includeExported' => (bool)$this->request->getParam('includeExported'),
            'limit' => (int)$this->request->getParam('limit') ?: null,
        ];
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function orderStatuses(): array
    {
        if (!Plugin::commerceIsReady()) {
            return [];
        }

        $statuses = [];

        foreach (Commerce::getInstance()->getOrderStatuses()->getAllOrderStatuses() as $status) {
            $statuses[] = ['label' => $status->name, 'value' => $status->handle];
        }

        return $statuses;
    }
}

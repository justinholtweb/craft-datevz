<?php

namespace justinholtweb\datevz;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\commerce\elements\Order;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use justinholtweb\datevz\models\Settings;
use justinholtweb\datevz\services\Accounts;
use justinholtweb\datevz\services\Batches;
use justinholtweb\datevz\services\Debtors;
use justinholtweb\datevz\services\Log;
use justinholtweb\datevz\services\Postings;
use justinholtweb\datevz\services\Validation;
use justinholtweb\datevz\twig\DatevzVariable;
use yii\base\Event;

/**
 * Datevz — DATEV bookkeeping export for Craft Commerce.
 *
 * @property-read Accounts $accounts
 * @property-read Postings $postings
 * @property-read Batches $batches
 * @property-read Debtors $debtors
 * @property-read Validation $validation
 * @property-read Log $log
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const HANDLE = 'datevz';

    public const EDITION_LITE = 'lite';
    public const EDITION_PRO = 'pro';

    public string $schemaVersion = '5.0.0';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    /**
     * @inheritdoc
     */
    public static function editions(): array
    {
        return [
            self::EDITION_LITE,
            self::EDITION_PRO,
        ];
    }

    /**
     * @inheritdoc
     */
    public static function config(): array
    {
        return [
            'components' => [
                'accounts' => ['class' => Accounts::class],
                'postings' => ['class' => Postings::class],
                'batches' => ['class' => Batches::class],
                'debtors' => ['class' => Debtors::class],
                'validation' => ['class' => Validation::class],
                'log' => ['class' => Log::class],
            ],
        ];
    }

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();

        $this->_registerTwigVariable();
        $this->_registerPermissions();
        $this->_registerCpRoutes();

        // Everything below reads an order. The plugin can perfectly well be installed while
        // Commerce is disabled or part-way through an upgrade, and it has to survive that.
        if (!self::commerceIsReady()) {
            return;
        }

        $this->_registerOrderEditPanel();
    }

    public static function commerceIsReady(): bool
    {
        return class_exists(\craft\commerce\Plugin::class)
            && Craft::$app->getPlugins()->isPluginEnabled('commerce');
    }

    public function isPro(): bool
    {
        return $this->is(self::EDITION_PRO, '>=');
    }

    public function getAccounts(): Accounts
    {
        return $this->get('accounts');
    }

    public function getPostings(): Postings
    {
        return $this->get('postings');
    }

    public function getBatches(): Batches
    {
        return $this->get('batches');
    }

    public function getDebtors(): Debtors
    {
        return $this->get('debtors');
    }

    public function getValidation(): Validation
    {
        return $this->get('validation');
    }

    public function getLog(): Log
    {
        return $this->get('log');
    }

    /**
     * @inheritdoc
     */
    protected function createSettingsModel(): ?Model
    {
        return Craft::createObject(Settings::class);
    }

    /**
     * @inheritdoc
     */
    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('datevz/settings', [
            'plugin' => $this,
            'settings' => $this->getSettings(),
            'problems' => $this->getValidation()->settingsProblems(),
            'orderStatusOptions' => $this->_orderStatusOptions(),
            'gateways' => $this->_gateways(),
            'euCountries' => \justinholtweb\datevz\helpers\Eu::MEMBER_STATES,
            'presets' => [
                '03' => $this->getAccounts()->preset(Settings::SKR03),
                '04' => $this->getAccounts()->preset(Settings::SKR04),
            ],
        ]);
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function _orderStatusOptions(): array
    {
        if (!self::commerceIsReady()) {
            return [];
        }

        $options = [];

        foreach (\craft\commerce\Plugin::getInstance()->getOrderStatuses()->getAllOrderStatuses() as $status) {
            $options[] = ['label' => $status->name, 'value' => $status->handle];
        }

        return $options;
    }

    /**
     * @return \craft\commerce\base\GatewayInterface[]
     */
    private function _gateways(): array
    {
        if (!self::commerceIsReady()) {
            return [];
        }

        return \craft\commerce\Plugin::getInstance()->getGateways()->getAllGateways()->all();
    }

    /**
     * @inheritdoc
     */
    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        $item['label'] = Craft::t('datevz', 'Datevz');

        $user = Craft::$app->getUser();
        $subNav = [];

        if ($user->checkPermission('datevz-createBatches')) {
            $subNav['export'] = [
                'label' => Craft::t('datevz', 'Export'),
                'url' => 'datevz/export',
            ];
        }

        if ($user->checkPermission('datevz-viewBatches')) {
            $subNav['batches'] = [
                'label' => Craft::t('datevz', 'Batches'),
                'url' => 'datevz/batches',
            ];
        }

        if ($this->isPro() && $user->checkPermission('datevz-manageDebtors')) {
            $subNav['debtors'] = [
                'label' => Craft::t('datevz', 'Debtors'),
                'url' => 'datevz/debtors',
            ];
        }

        if ($this->isPro() && $user->checkPermission('datevz-viewLog')) {
            $subNav['log'] = [
                'label' => Craft::t('datevz', 'Log'),
                'url' => 'datevz/log',
            ];
        }

        if ($user->getIsAdmin() && Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $subNav['settings'] = [
                'label' => Craft::t('datevz', 'Settings'),
                'url' => 'settings/plugins/datevz',
            ];
        }

        if (!$subNav) {
            return null;
        }

        $item['subnav'] = $subNav;

        return $item;
    }

    private function _registerTwigVariable(): void
    {
        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            static function(Event $event) {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('datevz', DatevzVariable::class);
            }
        );
    }

    private function _registerPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            static function(RegisterUserPermissionsEvent $event) {
                $event->permissions[] = [
                    'heading' => Craft::t('datevz', 'Datevz'),
                    'permissions' => [
                        'datevz-viewBatches' => [
                            'label' => Craft::t('datevz', 'View and download batches'),
                            'nested' => [
                                'datevz-createBatches' => [
                                    'label' => Craft::t('datevz', 'Create and delete batches'),
                                ],
                            ],
                        ],
                        'datevz-manageDebtors' => [
                            'label' => Craft::t('datevz', 'Manage debtor accounts'),
                        ],
                        'datevz-viewLog' => [
                            'label' => Craft::t('datevz', 'View the log'),
                        ],
                    ],
                ];
            }
        );
    }

    private function _registerCpRoutes(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            static function(RegisterUrlRulesEvent $event) {
                $event->rules['datevz'] = 'datevz/export/index';
                $event->rules['datevz/export'] = 'datevz/export/index';
                $event->rules['datevz/batches'] = 'datevz/batches/index';
                $event->rules['datevz/batches/<batchId:\d+>'] = 'datevz/batches/detail';
                $event->rules['datevz/debtors'] = 'datevz/debtors/index';
                $event->rules['datevz/log'] = 'datevz/log/index';
                $event->rules['datevz/log/<entryId:\d+>'] = 'datevz/log/detail';
            }
        );
    }

    /**
     * The bookkeeping status of an order, on Commerce's own order screen — where somebody
     * wondering whether an order has been booked is already looking.
     */
    private function _registerOrderEditPanel(): void
    {
        Craft::$app->getView()->hook('cp.commerce.order.edit.details', function(array &$context) {
            $order = $context['order'] ?? null;

            if (!$order instanceof Order || !$order->id) {
                return null;
            }

            if (!Craft::$app->getUser()->checkPermission('datevz-viewBatches')) {
                return null;
            }

            $set = $this->getPostings()->buildForOrder($order);

            return Craft::$app->getView()->renderTemplate('datevz/_order-panel', [
                'order' => $order,
                'set' => $set,
                'state' => $this->getBatches()->getOrderState((int)$order->id),
                'isPro' => $this->isPro(),
            ], View::TEMPLATE_MODE_CP);
        });
    }
}

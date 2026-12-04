<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 28.08.2015
 */

namespace skeeks\cms\shop\controllers;

use kartik\datecontrol\DateControl;
use skeeks\cms\backend\actions\BackendModelAction;
use skeeks\cms\backend\actions\BackendModelLogAction;
use skeeks\cms\backend\controllers\BackendModelStandartController;
use skeeks\cms\backend\widgets\BackendEntityMedia;
use skeeks\cms\backend\widgets\BackendEntityLink;
use skeeks\cms\grid\DateTimeColumnData;
use skeeks\cms\grid\UserColumnData;
use skeeks\cms\models\CmsAgent;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\CmsContractorBank;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsUser;
use skeeks\cms\money\Money;
use skeeks\cms\queryfilters\QueryFiltersEvent;
use skeeks\cms\rbac\CmsManager;
use skeeks\cms\shop\models\queries\ShopPaymentQuery;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopCashebox;
use skeeks\cms\shop\models\ShopCheck;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\models\ShopOrderChange;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\models\ShopPaySystem;
use skeeks\cms\shop\models\ShopStore;
use skeeks\cms\shop\payment\PaymentAllocator;
use skeeks\cms\shop\payment\PaymentBillSuggestion;
use skeeks\cms\shop\payment\PayerCheck;
use skeeks\cms\shop\widgets\PaymentFiltersWidget;
use skeeks\cms\widgets\AjaxSelectModel;
use skeeks\cms\widgets\formInputs\daterange\DaterangeInputWidget;
use skeeks\cms\widgets\GridView;
use skeeks\yii2\form\fields\FieldSet;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\NumberField;
use skeeks\yii2\form\fields\SelectField;
use skeeks\yii2\form\fields\TextareaField;
use skeeks\yii2\form\fields\TextField;
use skeeks\yii2\form\fields\WidgetField;
use yii\base\Event;
use yii\base\WidgetEvent;
use yii\bootstrap\Alert;
use yii\db\ActiveQuery;
use yii\db\Expression;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;
use yii\web\BadRequestHttpException;

/**
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class AdminPaymentController extends BackendModelStandartController
{
    // A card opens only a record the employee sees (forManager()), otherwise 404.
    use \skeeks\cms\controllers\traits\ManagerScopedModel;

    public function init()
    {
        $this->name = \Yii::t('skeeks/shop/app', 'Платежи по заказам');
        $this->modelShowAttribute = "asText";
        $this->modelClassName = ShopPayment::class;

        $this->permissionName = "shop/admin-order";

        $this->generateAccessActions = false;

        parent::init();
    }

    /**
     * @inheritdoc
     */
    public function actions()
    {
        $result = ArrayHelper::merge(parent::actions(), [

            "view" => [
                'class'    => BackendModelAction::class,
                'priority' => 80,
                'name'     => 'Просмотр',
                'icon'     => 'fas fa-info-circle',
            ],

            // "Привязать" from the suggestion in the payment card (POST only).
            "link-suggestion" => [
                'class'          => BackendModelAction::class,
                'name'           => 'Привязать по подсказке',
                'isVisible'      => false,
                'callback'       => [$this, 'linkSuggestion'],
                'accessCallback' => function () {
                    $updateAction = $this->createAction('update');

                    return $updateAction && $updateAction->isAllow;
                },
            ],

            // «Разнести» в карточке платежа: суммы по счетам (POST only).
            "allocate" => [
                'class'          => BackendModelAction::class,
                'name'           => 'Разнести платёж',
                'isVisible'      => false,
                'callback'       => [$this, 'allocate'],
                'accessCallback' => function () {
                    $updateAction = $this->createAction('update');

                    return $updateAction && $updateAction->isAllow;
                },
            ],

            // «Сделать плательщиком счёта» плательщика этого платежа (POST only).
            "bill-payer" => [
                'class'          => BackendModelAction::class,
                'name'           => 'Плательщик счёта',
                'isVisible'      => false,
                'callback'       => [$this, 'billPayer'],
                'accessCallback' => function () {
                    $updateAction = $this->createAction('update');

                    return $updateAction && $updateAction->isAllow;
                },
            ],

            "index" => [
                "filters" => [
                    'class' => PaymentFiltersWidget::class,
                    "visibleFilters" => [
                        //'id',
                        'q',
                        'shop_order_id',
                        'shop_pay_system_id',
                        'additional',
                        'is_debit',
                        'date',
                    ],
                    'filtersModel' => [

                        'rules'            => [
                            ['q', 'safe'],
                            ['additional', 'safe'],
                            ['is_debit', 'safe'],
                            ['date', 'safe'],
                        ],
                        'attributeDefines' => [
                            'q',
                            'additional',
                            'is_debit',
                            'date',
                        ],

                        'fields' => [
                            'q' => [
                                'label'          => 'Поиск',
                                'elementOptions' => [
                                    'placeholder' => 'Поиск',
                                ],
                                'on apply'       => function (QueryFiltersEvent $e) {
                                    /**
                                     * @var $query ShopPaymentQuery
                                     */
                                    $query = $e->dataProvider->query;

                                    if ($e->field->value) {
                                        $query->joinWith('company as company');
                                        $query->joinWith('senderContractor as senderContractor');
                                        $query->andWhere([
                                            'or',
                                            ShopPayment::find()->search($e->field->value)->where,
                                            ['LIKE', 'company.name', $e->field->value],
                                            ['LIKE', 'senderContractor.name', $e->field->value],
                                        ]);
                                    }
                                },
                            ],
                            'date' => [
                                'class' => WidgetField::class,
                                'widgetClass'  => DaterangeInputWidget::class,
                                'widgetConfig' => [
                                    'options' => [
                                        'placeholder' => 'Диапазон дат'
                                    ],
                                ],
                                'label'          => 'Дата',
                                /*'elementOptions' => [
                                    'placeholder' => 'Поиск',
                                ],*/
                                'on apply'       => function (QueryFiltersEvent $e) {
                                    /**
                                     * @var $query ShopPaymentQuery
                                     */
                                    $query = $e->dataProvider->query;

                                    if ($e->field->value) {
                                        if ($range = DaterangeInputWidget::parseRange($e->field->value)) {
                                            list($start, $end) = $range;

                                            $query->andWhere(['>=', "created_at", $start]);
                                            $query->andWhere(['<=', "created_at", $end]);
                                        }
                                    }
                                },
                            ],
                            'additional' => [
                                'label'    => 'Дополнительно',
                                'class'    => SelectField::class,
                                'items'    => [
                                    'need_to_bill' => 'Необходимо разобрать'
                                ],
                                'on apply' => function (QueryFiltersEvent $e) {
                                    /**
                                     * @var $query ActiveQuery
                                     */
                                    $query = $e->dataProvider->query;

                                    if ($e->field->value) {
                                        if ($e->field->value == 'need_to_bill') {
                                            
                                            $query->joinWith("bills as bills");
                                            $query->joinWith("deals as deals");
                                            /*$query->joinWith("senderContractor as senderContractor");
                                            $query->joinWith("senderContractor.senderBills as senderBills");*/

                                            //В платеже ничего не указано
                                            $query->andWhere([
                                                "bills.id" => null,
                                            ]);
                                            $query->andWhere([
                                                "deals.id" => null,
                                            ]);
                                            /*$query->andWhere([
                                                "senderBills.paid_at" => null,
                                            ]);*/

                                            $ourContractors = CmsContractor::find()->our()->select(["id"]);

                                            //Получатель - наш контрагент
                                            $query->andWhere([
                                                ShopPayment::tableName().".receiver_contractor_id" => $ourContractors,
                                            ]);

                                            /*$query->andWhere([
                                                "not in",
                                                ShopPayment::tableName().".sender_contractor_id",
                                                $ourContractors,
                                            ]);*/
                                        }



                                        $query->groupBy(ShopPayment::tableName().".id");

                                    }
                                },
                            ],
                            'is_debit' => [
                                'label'    => 'Тип платежа',
                                'class'    => SelectField::class,
                                'items'    => [
                                    'yes' => 'Приход',
                                    'no' => 'Расход'
                                ],
                                'on apply' => function (QueryFiltersEvent $e) {
                                    /**
                                     * @var $query ActiveQuery
                                     */
                                    $query = $e->dataProvider->query;

                                    if ($e->field->value == 'yes') {
                                        $query->andWhere([
                                            "is_debit" => 1,
                                        ]);
                                    } elseif ($e->field->value == 'no') {
                                        $query->andWhere([
                                            "is_debit" => 0,
                                        ]);
                                    }
                                },
                            ]
                        ]
                    ]
                ],

                'grid' => [
                    'defaultOrder' => [
                        'created_at' => SORT_DESC,
                    ],

                    'on init' => function (Event $e) {
                        /**
                         * @var $dataProvider ActiveDataProvider
                         * @var $query ShopPaymentQuery
                         */
                        $query = $e->sender->dataProvider->query;

                        $query->forManager()->cmsSite();
                        // The cells below read these relations for every row: load them per page, not per row.
                        $query->with(['company.cmsImage', 'cmsUser', 'shopPaySystem', 'senderContractor', 'receiverContractor', 'deals', 'bills']);
                    },

                    'visibleColumns' => [
                        //'checkbox',
                        'actions',

                        /*'created_at',*/

                        'custom',

                        'amount',
                        
                        
                        'info',
                        
                        /*'shop_pay_system_id',*/

                        /*'shop_order_id',*/

                        /*'cms_company_id',
                        'cms_user_id',*/
                        'client',

                        /*'shop_check_id',*/

                        /*'comment',*/

                    ],
                    'columns'        => [

                        'custom'             => [
                            'attribute' => 'created_at',
                            'format' => 'raw',
                            'label' => 'Платеж',
                            'headerOptions'  => [
                                'style' => 'min-width: 200px;',
                            ],
                            'contentOptions' => [
                                'style' => 'min-width: 200px;',
                            ],
                            'value' => function(ShopPayment $model) {
                                $title = BackendEntityLink::widget([
                                    'controllerId' => '/shop/admin-payment',
                                    'modelId'      => $model->id,
                                    'content'      => ($model->is_debit ? "Поступление" : "Оплата")."&nbsp;№{$model->id}",
                                    'options'      => [
                                        'class' => 'sx-collection-cell__primary',
                                    ],
                                ]);
                                $date = Html::tag(
                                    'div',
                                    \Yii::$app->formatter->asDate($model->created_at),
                                    [
                                        'class' => 'sx-collection-cell__secondary',
                                        'title' => \Yii::$app->formatter->asDatetime($model->created_at),
                                    ]
                                );

                                $media = BackendEntityLink::widget([
                                    'controllerId' => '/shop/admin-payment',
                                    'modelId'      => $model->id,
                                    'content'      => BackendEntityMedia::widget([
                                        'image' => $model->company ? $model->company->cmsImage : null,
                                        'icon'  => 'credit-card',
                                    ]),
                                    'options'      => [
                                        'class'      => 'sx-preview-card__media-link',
                                        'aria-label' => (string)$model->asText,
                                    ],
                                ]);

                                return Html::tag('div',
                                    Html::tag('div', $media, ['class' => 'sx-preview-card__media']).
                                    Html::tag('div', $title.$date, [
                                        'class' => 'sx-preview-card__content sx-collection-cell sx-collection-cell--stack',
                                    ]),
                                    ['class' => 'sx-preview-card']
                                );
                            }
                        ],

                        'created_at' => [
                            'class' => DateTimeColumnData::class,
                            'view_type' => DateTimeColumnData::VIEW_DATE,
                        ],
                        'cms_user_id' => [
                            'class' => UserColumnData::class,
                        ],
                        'client' => [
                            'format' => 'raw',
                            'label' => 'Клиент',
                            'headerOptions' => [
                                'style' => 'width: 180px;',
                            ],
                            'contentOptions' => [
                                'style' => 'width: 180px;',
                            ],
                            
                            'value' => function (ShopPayment $crmDeal) {

                                $result = [];
                                if ($crmDeal->cms_company_id) {
                                    $result[] = BackendEntityLink::widget([
                                        'controllerId' => '/cms/admin-cms-company',
                                        'modelId'      => $crmDeal->company->id,
                                        'content'      => '<i class="fas fa-users"></i> '.Html::encode($crmDeal->company->asText),
                                        'options'      => [
                                            'class' => 'sx-preview-card__related sx-collection-cell--inline',
                                            'style' => 'white-space: nowrap;',
                                        ],
                                    ]);
                                }
                                
                                if ($crmDeal->cms_user_id) {
                                    $result[] = BackendEntityLink::widget([
                                        'controllerId' => '/cms/admin-user',
                                        'modelId'      => $crmDeal->cmsUser->id,
                                        'content'      => '<i class="fas fa-users"></i> '.Html::encode($crmDeal->cmsUser->asText),
                                        'options'      => [
                                            'class' => 'sx-preview-card__related sx-collection-cell--inline',
                                            'style' => 'white-space: nowrap;',
                                        ],
                                    ]);
                                }
                                return implode(", ", $result);


                            },
                        ],
                        'cms_company_id' => [
                            'format' => 'raw',
                            'value' => function (ShopPayment $crmDeal) {

                                if ($crmDeal->cms_company_id) {
                                    return BackendEntityLink::widget([
                                        'controllerId' => '/cms/admin-cms-company',
                                        'modelId'      => $crmDeal->company->id,
                                        'content'      => '<i class="fas fa-users"></i> '.Html::encode($crmDeal->company->asText),
                                        'options'      => [
                                            'class' => 'sx-collection-cell__primary',
                                        ],
                                    ]);
                                }
                                return '';


                            },
                        ],
                        'amount' => [
                            'format' => 'raw',
                            'headerOptions'  => [
                                'style' => 'width: 140px;',
                            ],
                            'contentOptions' => [
                                'style' => 'width: 140px;',
                            ],
                            'value' => function(ShopPayment $shopPayment) {
                                if ($shopPayment->is_debit) {
                                    return Html::tag(
                                        'span',
                                        '+'.Html::encode((string)$shopPayment->money),
                                        ['class' => 'sx-collection-cell__amount sx-text--success']
                                    );
                                } else {
                                    return Html::tag(
                                        'span',
                                        '-'.Html::encode((string)$shopPayment->money),
                                        ['class' => 'sx-collection-cell__amount sx-text--danger']
                                    );
                                }
                            }
                        ],
                        'comment' => [
                            'format' => 'raw',
                            'value' => function(ShopPayment $shopPayment) {
                                return Html::tag(
                                    'span',
                                    Html::encode($shopPayment->comment),
                                    ['class' => 'sx-collection-cell__secondary']
                                );
                            }
                        ],

                        'shop_order_id' => [
                            'format'        => 'raw',
                            'value'         => function(ShopPayment $shopPayment) {
                                if ($shopPayment->shopOrder) {
                                    return BackendEntityLink::widget([
                                        'controllerId' => '/shop/admin-order',
                                        'modelId'      => $shopPayment->shopOrder->id,
                                        'label'        => $shopPayment->shopOrder->asText,
                                        'options'      => [
                                            'class' => 'sx-collection-cell__primary',
                                        ],
                                    ]);
                                } else {
                                    return '';
                                }
                            },
                        ],

                        'shop_check_id' => [
                            'format'        => 'raw',
                            'value'         => function(ShopPayment $shopPayment) {
                                if ($shopPayment->shopCheck) {
                                    return BackendEntityLink::widget([
                                        'controllerId' => '/shop/admin-shop-check',
                                        'modelId'      => $shopPayment->shopCheck->id,
                                        'label'        => $shopPayment->shopCheck->asText,
                                        'options'      => [
                                            'class' => 'sx-collection-cell__primary',
                                        ],
                                    ]);
                                } else {
                                    return '';
                                }
                            },
                        ],

                        'info' => [
                            'format' => 'raw',
                            'label' => 'Информация',
                            
                            'value' => function(ShopPayment $shopPayment) {
                                $data = [];
                                if ($shopPayment->shop_store_id) {
                                    $data[] = Html::tag(
                                        'div',
                                        Html::encode('Оплата в магазине ('.$shopPayment->shopStore->name.')'),
                                        ['class' => 'sx-collection-cell__primary']
                                    );
                                    $data[] = Html::tag(
                                        'div',
                                        Html::encode($shopPayment->shopStorePaymentTypeAsText),
                                        ['class' => 'sx-collection-cell__secondary']
                                    );
                                    if ($shopPayment->shopCashebox) {
                                        $data[] = Html::tag(
                                            'div',
                                            Html::encode('Касса: '.$shopPayment->shopCashebox->name),
                                            ['class' => 'sx-collection-cell__secondary']
                                        );
                                    }
                                    if ($shopPayment->shopCasheboxShift) {
                                        $data[] = Html::tag(
                                            'div',
                                            Html::encode($shopPayment->shopCasheboxShift->asText),
                                            ['class' => 'sx-collection-cell__secondary']
                                        );
                                    }


                                } else {
                                    if ($shopPayment->shopPaySystem) {
                                        $data[] = Html::tag(
                                            'div',
                                            Html::encode($shopPayment->shopPaySystem->name),
                                            ['class' => 'sx-collection-cell__secondary']
                                        );
                                    }
                                    if ($shopPayment->senderContractor && $shopPayment->receiverContractor) {
                                        $data[] = Html::tag(
                                            'div',
                                            Html::encode($shopPayment->senderContractor->asText.' → '.$shopPayment->receiverContractor->asText),
                                            ['class' => 'sx-collection-cell__primary']
                                        );
                                    }
                                }
                                if($shopPayment->comment) {
                                    $data[] = Html::tag(
                                        'div',
                                        Html::encode($shopPayment->comment),
                                        ['class' => 'sx-collection-cell__secondary']
                                    );
                                }

                                if ($shopPayment->deals) {
                                    foreach ($shopPayment->deals as $crmDeal) {
                                        $data[] = BackendEntityLink::widget([
                                                 'controllerId' => '/cms/admin-cms-deal',
                                                 'modelId'      => $crmDeal->id,
                                                 'content'      => '<i class="far fa-file"></i> '.Html::encode($crmDeal->asText),
                                                 'options'      => [
                                                     'class' => 'sx-preview-card__related',
                                                 ],
                                             ]);
                                    }
                                }

                                if ($shopPayment->bills) {
                                    foreach ($shopPayment->bills as $crmBill) {
                                        $data[] = BackendEntityLink::widget([
                                                 'controllerId' => '/cms/admin-cms-bill',
                                                 'modelId'      => $crmBill->id,
                                                 'content'      => '<i class="far fa-file"></i> '.Html::encode($crmBill->asText),
                                                 'options'      => [
                                                     'class' => 'sx-preview-card__related',
                                                 ],
                                             ]);
                                    }
                                }

                                if ($shopPayment->shop_order_id) {
                                        $data[] = BackendEntityLink::widget([
                                                 'controllerId' => '/shop/admin-order',
                                                 'modelId'      => $shopPayment->shop_order_id,
                                                 'content'      => '<i class="far fa-file"></i> '.Html::encode($shopPayment->shopOrder->asText),
                                                 'options'      => [
                                                     'class' => 'sx-preview-card__related',
                                                 ],
                                             ]);
                                }
                                
                                if ($shopPayment->shop_check_id) {
                                        $data[] = BackendEntityLink::widget([
                                                 'controllerId' => '/shop/admin-shop-check',
                                                 'modelId'      => $shopPayment->shop_check_id,
                                                 'content'      => '<i class="far fa-file"></i> '.Html::encode($shopPayment->shopCheck->asText),
                                                 'options'      => [
                                                     'class' => 'sx-preview-card__related',
                                                 ],
                                             ]);
                                }

                                return Html::tag(
                                    'div',
                                    implode("", $data),
                                    ['class' => 'sx-collection-cell sx-collection-cell--stack']
                                );
                            }
                        ],
                    ],


                    'on afterRun' => function (WidgetEvent $event) {

                        /**
                         * @var $grid GridView
                         * @var $query ActiveQuery
                         */
                        $grid = $event->sender;
                        $query = clone $grid->dataProvider->query;
                        $queryCreadit = clone $grid->dataProvider->query;

                        $tableName = ShopPayment::tableName();
                        $result = $query
                            ->select([$tableName.".id", 'sum' => new Expression("SUM({$tableName}.amount)")])
                            ->andWhere(['is_debit' => 1])
                            ->asArray()->one();
                        $sumAmount = ArrayHelper::getValue($result, 'sum');
                        $money = new Money($sumAmount, 'RUB');

                        /**
                         * @var ShopPaySystem $shopPaySystem
                         */
                        $paysystemMoney = '';
                        if ($paysestems = ShopPaySystem::find()->sort()->all()) {
                            foreach ($paysestems as $shopPaySystem)
                            {
                                $queryTmp = clone $grid->dataProvider->query;

                                $tableName = ShopPayment::tableName();
                                $result = $queryTmp
                                    ->select([$tableName.".id", 'sum' => new Expression("SUM({$tableName}.amount)")])
                                    ->andWhere([$tableName.'.is_debit' => 1])
                                    ->andWhere([$tableName.'.shop_pay_system_id' => $shopPaySystem->id])
                                    ->asArray()->one();
                                $sumAmountTmp = ArrayHelper::getValue($result, 'sum');
                                $moneyTmp = new Money($sumAmountTmp, 'RUB');

                                $paysystemMoney .= "<li>{$shopPaySystem->name}: {$moneyTmp}</li>";
                            }
                        }


                        $resultCreadit = $queryCreadit
                            ->select([$tableName.".id", 'sum' => new Expression("SUM({$tableName}.amount)")])
                            ->andWhere(['is_debit' => 0])
                            ->asArray()
                            ->one();

                        $sumAmountCredit = ArrayHelper::getValue($resultCreadit, 'sum');
                        $moneyCreadit = new Money($sumAmountCredit, 'RUB');

                        $event->result = Alert::widget([
                            'options'     => [
                                'class' => 'alert alert-default',
                            ],
                            'closeButton' => false,
                            'body'        => <<<HTML
<div class="g-font-weight-300">
<span class="g-font-size-40">Приход: <span title="" style="">{$money}</span></span><br>
<ul>{$paysystemMoney}</ul>
<span class="g-font-size-40">Расход: <span title="" style="">{$moneyCreadit}</span></span>
</div>
HTML
                            ,
                        ]);
                    },
                ],
            ],

            'create' => [
                'fields'        => [$this, 'updateFields'],
                'buttons'         => ["save"],
            ],
            'update' => [
                'fields'        => [$this, 'updateFields'],
                'buttons'         => ["save"],
            ],
            'delete' => [
                'accessCallback' => function (BackendModelAction $action) {

                    /**
                     * @var $model ShopPayment
                     */
                    $model = $action->model;

                    if (!$model) {
                        return false;
                    }

                    if ($model->bills || $model->deals || $model->external_id) {
                        return false;
                    }

                    return true;
                },
            ],
            "log" => [
                'class'    => BackendModelLogAction::class,
            ],
        ]);

       /// ArrayHelper::remove($result, "create");
        /*ArrayHelper::remove($result, "delete");*/
        ArrayHelper::remove($result, "delete-multi");

        // «Доступны сотруднику»: the payments the chosen employee sees (skeeks/cms WorkerVisibilityFilter, administrator only).
        $result['index'] = \skeeks\cms\crm\WorkerVisibilityFilter::apply($result['index']);

        return $result;
    }

    /**
     * Links the payment to the bills (and their services) suggested in its card.
     * Only bills the suggestion offers at this moment are accepted.
     */
    public function linkSuggestion(BackendModelAction $action)
    {
        if (!\Yii::$app->request->isPost) {
            throw new BadRequestHttpException('Нужен POST-запрос');
        }

        $suggestion = new PaymentBillSuggestion(['payment' => $action->model]);
        try {
            $bills = $suggestion->apply((array)\Yii::$app->request->post('bill_ids', []));
            $texts = [];
            foreach ($bills as $bill) {
                $texts[] = '№'.$bill->id;
            }
            \Yii::$app->session->setFlash(PaymentBillSuggestion::FLASH, ['success', 'Платёж привязан к '.(count($bills) > 1 ? 'счетам ' : 'счёту ').implode(', ', $texts).'.']);
        } catch (\yii\base\Exception $e) {
            \Yii::$app->session->setFlash(PaymentBillSuggestion::FLASH, ['danger', $e->getMessage()]);
        }

        $request = \Yii::$app->request;
        $referrer = (string)$request->referrer;
        if ($referrer && strpos($referrer, $request->hostInfo.'/') === 0) {
            return $this->redirect($referrer);
        }

        return $this->redirect(['view', $this->requestPkParamName => $action->model->id]);
    }

    /**
     * «Разнести» в карточке платежа: суммы бухгалтера (amounts[shop_bill_id]) или
     * автоматическая разноска (mode=auto). Ключ формы защищает от повторной отправки.
     *
     * @param BackendModelAction $action
     * @return \yii\web\Response
     */
    public function allocate(BackendModelAction $action)
    {
        $request = \Yii::$app->request;
        if (!$request->isPost) {
            throw new BadRequestHttpException('Нужен POST-запрос');
        }

        /** @var ShopPayment $payment */
        $payment = $action->model;
        $key = preg_replace('/[^a-zA-Z0-9_.-]/', '', (string)$request->post('op_key'));
        $allocator = new PaymentAllocator();
        try {
            if ($request->post('mode') === 'auto') {
                $result = $allocator->auto($payment, 'payment-auto:'.$payment->id.':'.$key);
            } else {
                $result = $allocator->manual($payment, (array)$request->post('amounts', []), 'payment-manual:'.$payment->id.':'.$key);
            }
            $payment->refresh();
            $message = 'Платёж разнесён.';
            if (!empty($result['repeated'])) {
                $message = 'Эта разноска уже сохранена.';
            } elseif ($payment->is_debit && $payment->freeAmount > 0) {
                $message .= ' Не разнесено (аванс клиента): '.\Yii::$app->formatter->asDecimal($payment->freeAmount, 2).' '.$payment->currency_code.'.';
            }
            \Yii::$app->session->setFlash(PaymentBillSuggestion::FLASH, ['success', $message]);
        } catch (\yii\base\Exception $e) {
            \Yii::$app->session->setFlash(PaymentBillSuggestion::FLASH, ['danger', $e->getMessage()]);
        }

        return $this->redirect(['view', $this->requestPkParamName => $payment->id]);
    }

    /**
     * «Сделать плательщиком счёта»: плательщик платежа становится плательщиком
     * привязанного счёта (только без документов, PayerCheck).
     *
     * @param BackendModelAction $action
     * @return \yii\web\Response
     */
    public function billPayer(BackendModelAction $action)
    {
        $request = \Yii::$app->request;
        if (!$request->isPost) {
            throw new BadRequestHttpException('Нужен POST-запрос');
        }

        /** @var ShopPayment $payment */
        $payment = $action->model;
        $billId = (int)$request->post('payer_bill_id');
        $bill = ShopBill::find()->forManager()->andWhere([ShopBill::tableName().'.id' => $billId])->one();
        $key = preg_replace('/[^a-zA-Z0-9_.-]/', '', (string)$request->post('op_key'));
        try {
            if (!$bill) {
                throw new \yii\base\Exception('Счёт не найден или недоступен.');
            }
            $result = PayerCheck::applyPaymentPayer($bill, $payment, 'bill-payer:'.$billId.':'.$payment->id.':'.$key);
            \Yii::$app->session->setFlash(PaymentBillSuggestion::FLASH, ['success', !empty($result['repeated'])
                ? 'Плательщик счёта уже изменён.'
                : 'Плательщик счёта №'.$billId.' изменён на '.PayerCheck::contractorName(PayerCheck::paymentPayer($payment)).'.']);
        } catch (\yii\base\Exception $e) {
            \Yii::$app->session->setFlash(PaymentBillSuggestion::FLASH, ['danger', $e->getMessage()]);
        }

        return $this->redirect(['view', $this->requestPkParamName => $payment->id]);
    }

    /**
     * Items of the "Услуги" select: active services first, inactive ones in a separate
     * group below (a payment may pay for a service that is not active yet or anymore).
     *
     * @param CmsDeal[] $deals
     * @return array
     */
    public static function dealSelectItems(array $deals)
    {
        $active = [];
        $inactive = [];
        foreach ($deals as $deal) {
            if (isset($active[$deal->id]) || isset($inactive[$deal->id])) {
                continue;
            }
            $label = (string)$deal->asText;
            if ($deal->is_active) {
                if ($deal->end_at && $deal->getIsEnded()) {
                    $label .= ' — срок истёк '.\Yii::$app->formatter->asDate($deal->end_at);
                }
                $active[$deal->id] = $label;
            } else {
                $inactive[$deal->id] = $label.' — не активна';
            }
        }

        krsort($active);
        krsort($inactive);

        if (!$inactive) {
            return $active;
        }
        if (!$active) {
            return ['Неактивные услуги' => $inactive];
        }

        return [
            'Активные услуги'   => $active,
            'Неактивные услуги' => $inactive,
        ];
    }

    public function updateFields($action)
    {
        /**
         * @var $model ShopPayment
         */
        $model = $action->model;
        $model->load(\Yii::$app->request->get());

        $this->view->registerCSS(<<<CSS
.field-shoppayment-cms_company_id {
    display: none;
}
.field-shoppayment-cms_user_id {
    display: none;
}
.btn.sx-active {
    background: #6c757d !important;
    color: white;
}
CSS
        );

        $cms_company_id = (int) $model->cms_company_id;
        $cms_user_id = (int) $model->cms_user_id;

        $this->view->registerJs(<<<JS
var cms_company_id = {$cms_company_id};
var cms_user_id = {$cms_user_id};

$("body").on("click", ".sx-choose-paymenter .btn", function(e, data) {
    $(".field-shoppayment-cms_company_id").slideUp();
    $(".field-shoppayment-cms_user_id").slideUp();

    var is_first = false;

    if (data) {
        if (data.is_first) {
            is_first = true;
        }
    }

    if (is_first === false) {
        $("#shoppayment-cms_company_id").val("");
        $("#shoppayment-cms_user_id").val("");
    }

    $(".sx-choose-paymenter .btn").removeClass("sx-active");
    $(this).addClass("sx-active");
    $($(this).data("view")).slideDown();
    return false;
});

function reloadView() {
    var cms_company_id = $("#shoppayment-cms_company_id").val();
    var cms_user_id = $("#shoppayment-cms_user_id").val();

    if (cms_company_id) {
        $(".cms_company_id-btn").trigger("click", {
            'is_first' : true
        });
    } else if(cms_user_id) {
        $(".cms_user_id-btn").trigger("click", {
            'is_first' : true
        });
    }

    return false;
}

reloadView();

$(document).on('pjax:complete', function (e) {
    setTimeout(function() {
        reloadView();
    }, 200);
});
JS
        );

        $result = [];

        $result['main'] = [
            'class'  => FieldSet::class,
            'name'   => \Yii::t('skeeks/shop/app', 'Main'),
            'fields' => [

                'is_debit' => [
                    'class'       => SelectField::class,
                    'label' => 'Тип операции',
                    'items' => [
                        '1' => 'Нам поступили деньги/Внесли деньги в кассу',
                        '0' => 'Мы заплатили/выплатили/выдали из кассы',
                    ],
                    'elementOptions'       => [
                        'data' => [
                            'form-reload' => 'true',
                        ],
                    ],
                ],

                'shop_pay_system_id' => [
                    'class'        => WidgetField::class,
                    /*'label' => 'Способ оплаты',*/
                    'widgetClass'  => AjaxSelectModel::class,
                    'widgetConfig' => [
                        'modelClass' => ShopPaySystem::class,
                        'searchQuery' => function($word = '') {
                            $query = ShopPaySystem::find()->cmsSite();
                            if ($word) {
                                $query->search($word);
                            }
                            return $query;
                        },
                    ],
                ],

                'amount' => [
                    'class'        => NumberField::class,
                    'step'         => 0.01,
                ],

                'comment' => [
                    'class'        => TextareaField::class,
                ],
            ],
        ];

        // Keep the form available during a rolling deployment when the code may
        // be uploaded before the migration is applied.
        if ($model->hasAttribute('document_number')) {
            $result['payment_document'] = [
                'class'  => FieldSet::class,
                'name'   => 'Платежный документ',
                'fields' => [
                    'document_number' => [
                        'class' => TextField::class,
                    ],
                    'document_date' => [
                        'class'        => WidgetField::class,
                        'widgetClass'  => DateControl::class,
                        'widgetConfig' => [
                            'type'       => DateControl::FORMAT_DATE,
                            'saveFormat' => 'php:Y-m-d',
                        ],
                    ],
                    'operation_at' => [
                        'class'        => WidgetField::class,
                        'widgetClass'  => DateControl::class,
                        'widgetConfig' => [
                            'type'       => DateControl::FORMAT_DATETIME,
                            'saveFormat' => 'php:U',
                        ],
                    ],
                    'external_status' => [
                        'class' => TextField::class,
                    ],
                ],
            ];
        }

        $result['client'] = [
            'class'  => FieldSet::class,
            'name'   => 'Клиент',
            'fields' => [
                'div' => [
                    'class' => HtmlBlock::class,
                    'content' => '<div class="col-12 sx-choose-paymenter form-group"><div class="btn-group btn-block" role="group" aria-label="Basic example">
                          <button type="button" class="btn btn-default cms_company_id-btn" data-view=".field-shoppayment-cms_company_id">&#1050;&#1086;&#1084;&#1087;&#1072;&#1085;&#1080;&#1103;</button>
                          <button type="button" class="btn btn-default cms_user_id-btn" data-view=".field-shoppayment-cms_user_id">&#1050;&#1083;&#1080;&#1077;&#1085;&#1090;</button>
                        </div></div>'
                ],

                'cms_company_id' => [
                    'class'        => WidgetField::class,
                    'widgetClass'  => AjaxSelectModel::class,
                    'widgetConfig' => [
                        'options'       => [
                            'data' => [
                                'form-reload' => 'true',
                            ],
                        ],
                        'modelClass' => CmsCompany::class,
                        'searchQuery' => function($word = '') {
                            $query = CmsCompany::find()->forManager();
                            if ($word) {
                                $query->search($word);
                            }
                            return $query;
                        },
                    ],
                ],

                'cms_user_id' => [
                    'class'        => WidgetField::class,
                    'widgetClass'  => AjaxSelectModel::class,

                    'widgetConfig' => [
                        'options'       => [
                            'data' => [
                                'form-reload' => 'true',
                            ],
                        ],
                        'modelClass' => CmsUser::class,
                        'searchQuery' => function($word = '') {
                            $query = CmsUser::find()->forManager();
                            if ($word) {
                                $query->search($word);
                            }
                            return $query;
                        },
                    ],
                ],
            ],
        ];


        // Options: records of the payment's payer (the same rule the model validates new
        // links with) visible to the employee, plus whatever is already linked — even
        // without a payer, so saving the form never drops existing links.
        $dealData = [];
        $billData = [];

        $dealTable = CmsDeal::tableName();
        $billTable = ShopBill::tableName();
        $dealPayer = PaymentBillSuggestion::payerCondition($model, $dealTable);
        $billPayer = PaymentBillSuggestion::payerCondition($model, $billTable);

        $deals = $dealPayer ? CmsDeal::find()->forManager()->andWhere($dealPayer)->all() : [];
        if (!$model->isNewRecord && $model->deals) {
            $deals = array_merge($model->deals, $deals);
        }
        $dealData = static::dealSelectItems($deals);

        if ($billPayer) {
            // Only bills that still wait for money.
            $billData = ArrayHelper::map(
                ShopBill::find()->forManager()->andWhere($billPayer)
                    ->andWhere([$billTable.'.paid_at' => null, $billTable.'.closed_at' => null])
                    ->orderBy([$billTable.'.id' => SORT_DESC])
                    ->all(),
                'id', 'asFullText'
            );
        }
        if (!$model->isNewRecord && $model->bills) {
            // "+" keeps the bill ids as option values (ArrayHelper::merge renumbers integer keys).
            $billData = ArrayHelper::map($model->bills, "id", "asFullText") + (array) $billData;
        }

        $result['relations'] = [
            'class'  => FieldSet::class,
            'name'   => "Дополнительны связи",
            'fields' => [

                'deals' => [
                    'class'        => SelectField::class,
                    'multiple' => true,
                    'items'  => $dealData,
                ],
                'bills' => [
                    'class'        => SelectField::class,
                    'multiple' => true,
                    'items'  => $billData,
                ],

                'shop_order_id' => [
                    'class'        => WidgetField::class,
                    'label' => 'Заказ/Продажа/Возврат',
                    'widgetClass'  => AjaxSelectModel::class,
                    'widgetConfig' => [
                        'modelClass' => ShopOrder::class,
                        'searchQuery' => function($word = '') {
                            $query = ShopOrder::find()->cmsSite();
                            if ($word) {
                                $query->search($word);
                            }
                            return $query;
                        },
                    ],
                ],

                'shop_check_id' => [
                    'class'        => WidgetField::class,
                    'label' => 'Чек',
                    'widgetClass'  => AjaxSelectModel::class,
                    'widgetConfig' => [
                        'modelClass' => ShopCheck::class,
                        'searchQuery' => function($word = '') {
                            $query = ShopCheck::find()->cmsSite();
                            if ($word) {
                                $query->search($word);
                            }
                            return $query;
                        },
                    ],
                ],


            ],
        ];


        $senderData = [];

        if ($model->cms_company_id || $model->cms_user_id) {

            $query = CmsContractor::find()
                ->forManager()
            ;

            if ($model->cms_company_id) {
                $query->joinWith('companies as companies');
                $query->andWhere(['companies.id' => $model->cms_company_id]);
            }

            if ($model->cms_user_id) {
                $query->joinWith('users as users');
                $query->andWhere(['users.id' => $model->cms_user_id]);
            }

            $senderData = ArrayHelper::map($query->all(), 'id', 'asText');
        }

        $receiverData = ArrayHelper::map(CmsContractor::find()->our()->all(), 'id', 'asText');
        
        

        if ($model->is_debit == 0) {
            $receiverDataTmp = $receiverData;

            $receiverData = $senderData;
            $senderData = $receiverDataTmp;
        }

        $senderBankData = [];

        if ($model->sender_contractor_id) {
            $senderBankData = CmsContractorBank::find()->andWhere(['cms_contractor_id' => $model->sender_contractor_id])->all();
            $senderBankData = ArrayHelper::map($senderBankData, "id", "asText");
        }

        $receiverBankData = [];
        if ($model->receiver_contractor_id) {
            $receiverBankData = CmsContractorBank::find()->andWhere(['cms_contractor_id' => $model->receiver_contractor_id])->all();
            $receiverBankData = ArrayHelper::map($receiverBankData, "id", "asText");
        }
        


        if ($model->receiver_contractor_id && !$model->isNewRecord) {
        $receiverData = ArrayHelper::merge((array) $receiverData, [
            $model->receiverContractor->id => $model->receiverContractor->asText
        ]);
    }
    


        $result['legal'] = [
            'class'  => FieldSet::class,
            'name'   => 'Реквизиты',
            'fields' => [

                'sender_contractor_id' => [
                    'class'        => SelectField::class,
                    'items'  => $senderData,
                    'elementOptions'       => [
                        'data' => [
                            'form-reload' => 'true',
                        ],
                    ],
                ],

                'sender_contractor_bank_id' => [
                    'class'        => SelectField::class,
                    'items'  => $senderBankData,
                ],

                'receiver_contractor_id' => [
                    'class'        => SelectField::class,
                    'items'  => $receiverData,
                    'elementOptions'       => [
                        'data' => [
                            'form-reload' => 'true',
                        ],
                    ],
                ],

                'receiver_contractor_bank_id' => [
                    'class'        => SelectField::class,
                    'items'  => $receiverBankData,
                ],

            ],
        ];

        // A payment loaded from an external system (a bank statement, a gateway):
        // the data that came from there is shown read-only; the model refuses to
        // load these attributes too (ShopPayment::externalLockedAttributes()).
        if ($locked = $model->externalLockedAttributes()) {
            $readonlyDisplay = static function ($label, $value) {
                return '<div class="form-group">'
                    .Html::tag('label', Html::encode($label), ['class' => 'control-label'])
                    .Html::textInput(null, (string)$value, ['class' => 'form-control', 'disabled' => true])
                    .'</div>';
            };

            foreach ([
                'legal'            => ['sender_contractor_id', 'sender_contractor_bank_id', 'receiver_contractor_id', 'receiver_contractor_bank_id'],
                'main'             => ['amount', 'comment', 'is_debit'],
                'payment_document' => ['document_number', 'external_status'],
            ] as $fieldSet => $attributes) {
                foreach ($attributes as $attribute) {
                    if (in_array($attribute, $locked, true) && isset($result[$fieldSet]['fields'][$attribute])) {
                        $result[$fieldSet]['fields'][$attribute]['elementOptions']['disabled'] = 'disabled';
                    }
                }
            }

            if (in_array('shop_pay_system_id', $locked, true)) {
                $result['main']['fields']['shop_pay_system_id']['widgetConfig']['options']['disabled'] = 'disabled';
            }

            // DateControl keeps its visible input editable even when disabled: show the value as text.
            if (isset($result['payment_document']['fields']['document_date']) && in_array('document_date', $locked, true)) {
                $result['payment_document']['fields']['document_date'] = [
                    'class'   => HtmlBlock::class,
                    'content' => $readonlyDisplay($model->getAttributeLabel('document_date'), \Yii::$app->formatter->asDate($model->document_date)),
                ];
            }
            if (isset($result['payment_document']['fields']['operation_at']) && in_array('operation_at', $locked, true)) {
                $result['payment_document']['fields']['operation_at'] = [
                    'class'   => HtmlBlock::class,
                    'content' => $readonlyDisplay($model->getAttributeLabel('operation_at'), \Yii::$app->formatter->asDatetime($model->operation_at)),
                ];
            }
        }

        $result['shop'] = [
            'class'  => FieldSet::class,
            'name'   => "Связь с магазном",
            'fields' => [


                'shop_store_id' => [
                    'class'        => WidgetField::class,
                    'widgetClass'  => AjaxSelectModel::class,
                    'widgetConfig' => [
                        'modelClass' => ShopStore::class,
                        'searchQuery' => function($word = '') {
                            $query = ShopStore::find()->isSupplier(false)->cmsSite();
                            if ($word) {
                                $query->search($word);
                            }
                            return $query;
                        },
                    ],
                ],

                'shop_cashebox_id' => [
                    'class'        => WidgetField::class,
                    'widgetClass'  => AjaxSelectModel::class,
                    'widgetConfig' => [
                        'modelClass' => ShopCashebox::class,
                        'searchQuery' => function($word = '') {
                            $query = ShopCashebox::find()->cmsSite();
                            if ($word) {
                                $query->search($word);
                            }
                            return $query;
                        },
                    ],
                ],

                'shop_store_payment_type' => [
                    'class'       => SelectField::class,
                    'label' => 'Тип оплаты в магазине',
                    'items' => ShopPayment::getShopStorePaymentTypes(),
                ],

            ],
        ];
        
        //Если платеж поступил из внешней системы
        if (!$model->isNewRecord && !$model->external_id) {

            $result['additional'] = [
            'class'  => FieldSet::class,
            'name'   => "Дополнительно",
            'fields' => [


                'created_at' => [
                    'class'        => WidgetField::class,
                    'widgetClass'  => DateControl::class,
                    /*'widgetConfig' => [
                        'modelClass' => ShopStore::class,
                        'searchQuery' => function($word = '') {
                            $query = ShopStore::find()->isSupplier(false)->cmsSite();
                            if ($word) {
                                $query->search($word);
                            }
                            return $query;
                        },
                    ],*/
                ],


            ],
        ];
        }
        

        return $result;
    }

}

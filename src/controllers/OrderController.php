<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 21.09.2015
 */

namespace skeeks\cms\shop\controllers;

use skeeks\cms\base\Controller;
use skeeks\cms\filters\CmsAccessControl;
use skeeks\cms\helpers\RequestResponse;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\models\ShopPayment;
use yii\base\UserException;
use yii\helpers\ArrayHelper;
use yii\web\NotFoundHttpException;

/**
 * Class CartController
 * @package skeeks\cms\shop\controllers
 */
class OrderController extends Controller
{
    public $defaultAction = 'view';

    /**
     * @return array
     */
    public function behaviors()
    {
        return ArrayHelper::merge(parent::behaviors(), [

            'accessToView' => [
                'class' => CmsAccessControl::class,
                'only'  => ['view'],
                'rules' => [
                    // deny all POST request
                    //
                    [
                        'allow'         => true,
                        'matchCallback' => function ($rule, $action) {
                            $id = \Yii::$app->request->get('id');
                            $shopOrder = ShopOrder::findOne($id);

                            if (\Yii::$app->user->isGuest) {
                                return false;
                            }

                            if ($shopOrder->user_id == \Yii::$app->user->identity->id) {
                                return true;
                            }

                            return false;
                        },
                    ],
                ],
            ],

            'accessToList' => [
                'class' => CmsAccessControl::class,
                'only'  => ['list'],
                'rules' => [
                    [
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                ],
            ],
        ]);
    }

    public function beforeAction($action)
    {
        if ($action->id == 'view') {
            $this->enableCsrfValidation = false;
        }

        return parent::beforeAction($action);
    }

    /**
     * @return string
     */
    public function actionList()
    {
        $this->view->title = \Yii::t('skeeks/shop/app', 'My orders').' | '.\Yii::t('skeeks/shop/app', 'Shop');

        return $this->render($this->action->id);
    }

    /**
     * @return string
     */
    public function actionView()
    {
        $this->view->title = \Yii::t('skeeks/shop/app', 'Order').' | '.\Yii::t('skeeks/shop/app', 'Shop');

        return $this->render($this->action->id, [
            'model' => ShopOrder::findOne(\Yii::$app->request->get('id')),
        ]);
    }

    /**
     * @return string
     */
    public function actionFinish()
    {
        $this->view->title = \Yii::t('skeeks/shop/app', 'Order').' | '.\Yii::t('skeeks/shop/app', 'Shop');

        /**
         * @var $model ShopOrder
         */
        $model = ShopOrder::find()->andWhere(['code' => \Yii::$app->request->get('code')])->one();
        if (\Yii::$app->request->isAjax && \Yii::$app->request->post()) {
            $rr = new RequestResponse();

            if (\Yii::$app->request->post('act') == 'change') {
                $model->shop_order_status_id = (int) \Yii::$app->request->post('status_id');
                if (!$model->save()) {
                    $rr->message = "Ошибка: " . print_r($model->errors, true);
                    $rr->success = false;
                } else {
                    $rr->success = true;
                    $rr->message = "Статус заказа обновлен";
                }
            }

            return $rr;
        }

        return $this->render($this->action->id, [
            'model' => $model
        ]);
    }


    /**
     * Оплатить
     *
     * @return mixed
     * @throws NotFoundHttpException
     */
    /**
     * Почему заказ нельзя отправить на онлайн-оплату (null — можно).
     *
     * @param ShopOrder $shopOrder
     * @return array|null ['model' => ShopBill|null, 'title' =>, 'text' =>]
     */
    protected function payBlockedMessage(ShopOrder $shopOrder)
    {
        if ($shopOrder->paid_at) {
            return ['model' => null, 'title' => 'Заказ оплачен', 'text' => 'Заказ №'.$shopOrder->id.' уже оплачен. Спасибо!'];
        }
        $bills = \skeeks\cms\shop\models\ShopBill::find()
            ->andWhere(['shop_order_id' => $shopOrder->id, 'closed_at' => null])
            ->orderBy(['id' => SORT_DESC])
            ->all();
        foreach ($bills as $bill) {
            if ($bill->paid_at) {
                return ['model' => $bill, 'title' => 'Заказ оплачен', 'text' => 'Счёт по заказу №'.$shopOrder->id.' уже оплачен. Спасибо!'];
            }
            if ($bill->isPartiallyPaid) {
                $formatter = \Yii::$app->formatter;
                return ['model' => $bill, 'title' => 'Заказ оплачен частично',
                    'text' => 'По заказу оплачено '.$formatter->asDecimal($bill->paidTotal, 2).' '.$bill->currency_code
                        .', осталось оплатить '.$formatter->asDecimal($bill->remainingAmount, 2).' '.$bill->currency_code
                        .'. Онлайн-оплата остатка недоступна — свяжитесь с менеджером, он подскажет, как оплатить.'];
            }
        }

        return null;
    }

    public function actionPay()
    {
        /**
         * @var $shopOrder ShopOrder
         */
        if (\Yii::$app->request->get('code')) {
            $shopOrder = ShopOrder::find()->where(['code' => \Yii::$app->request->get('code')])->one();
        } else {
            $shopOrder = ShopOrder::findOne(\Yii::$app->request->get('id'));
        }

        if (!$shopOrder) {
            throw new NotFoundHttpException;
        }

        /*$shopPayment = new ShopPayment();

        $shopPayment->shop_order_id = $shopOrder->id;
        $shopPayment->shop_buyer_id = $shopOrder->shop_buyer_id;
        $shopPayment->shop_pay_system_id = $shopOrder->shop_pay_system_id;

        $shopPayment->amount = $shopOrder->amount;
        $shopPayment->currency_code = $shopOrder->currency_code;

        $shopPayment->comment = "Оплата по заказу №".$shopOrder->id;

        if (!$shopPayment->save()) {
            throw new UserException('Не создался платеж: '.print_r($shopPayment->errors, true));
        }*/

        //Без способа оплаты (пустой заказ, способ удалён или его модуль не подключён) — 404, а не 500
        if (!$shopOrder->shopPaySystem || !$shopOrder->shopPaySystem->handler) {
            throw new NotFoundHttpException('Для этого заказа не выбран способ оплаты.');
        }

        // Оплаченный заказ и заказ с частично оплаченным счётом в платёжную систему не
        // ведём: обработчик выставил бы полную сумму ещё раз (П4б). Проверка — до
        // обработчика, способы оплаты вне сайта (Яндекс) ей не мешают.
        if ($message = $this->payBlockedMessage($shopOrder)) {
            $this->view->title = $message['title'];
            return $this->render('@skeeks/cms/shop/views/shop-bill/go-message', $message);
        }

        return $shopOrder->shopPaySystem->handler->actionPayOrder($shopOrder);

    }
}
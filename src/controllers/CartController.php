<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 21.09.2015
 */

namespace skeeks\cms\shop\controllers;

use skeeks\cms\base\Controller;
use skeeks\cms\helpers\RequestResponse;
use skeeks\cms\models\CmsUser;
use skeeks\cms\money\Money;
use skeeks\cms\shop\components\ShopComponent;
use skeeks\cms\shop\helpers\ProductPurchase;
use skeeks\cms\shop\models\ShopBasket;
use skeeks\cms\shop\models\ShopDelivery;
use skeeks\cms\shop\models\ShopDiscountCoupon;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\models\ShopOrder2discountCoupon;
use skeeks\cms\shop\models\ShopOrderItem;
use skeeks\cms\shop\models\ShopPaySystem;
use skeeks\cms\shop\models\ShopProduct;
use skeeks\cms\shop\models\ShopStore;
use yii\base\Exception;
use yii\base\UserException;
use yii\filters\VerbFilter;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\mutex\MysqlMutex;

/**
 * Class CartController
 * @package skeeks\cms\shop\controllers
 */
class CartController extends Controller
{
    public $enableCsrfValidation = false;
    
    public $defaultAction = 'cart';

    /**
     * Поля заказа, которые покупатель может менять из корзины (order-update).
     * Суммы, оплата, статус, владелец и служебные поля сюда не входят.
     * Проект может расширить список через настройку контроллера.
     *
     * @var string[]
     */
    public $orderUpdateAttributes = [
        'shop_person_type_id',
        'shop_pay_system_id',
        'shop_delivery_id',
        'shop_store_id',
        'contact_first_name',
        'contact_last_name',
        'contact_phone',
        'contact_email',
        'receiver_first_name',
        'receiver_last_name',
        'receiver_phone',
        'receiver_email',
        'comment',
        'delivery_address',
        'delivery_latitude',
        'delivery_longitude',
        'delivery_entrance',
        'delivery_floor',
        'delivery_apartment_number',
        'delivery_comment',
    ];

    /**
     * @return array
     */
    public function behaviors()
    {
        return ArrayHelper::merge(parent::behaviors(), [

            'verbs' => [
                'class'   => VerbFilter::class,
                'actions' => [
                    'add-product'               => ['post'],
                    'add-products'               => ['post'],
                    'buy-one-click'              => ['post'],
                    'remove-basket'             => ['post'],
                    'clear'                     => ['post'],
                    'update-basket'             => ['post'],
                    'shop-person-type-validate' => ['post'],
                    'shop-person-type-submit'   => ['post'],
                    'remove-discount-coupon'    => ['post'],
                    'add-discount-coupon'       => ['post'],
                ],
            ],
        ]);
    }


    /**
     * @return string
     */
    public function actionCart()
    {
        if (\Yii::$app->shop->shopUser->isNewRecord) {
            \Yii::$app->shop->shopUser->save();
            \Yii::$app->getSession()->set(\Yii::$app->shop->sessionFuserName, \Yii::$app->shop->shopUser->id);
        }


        $order = \Yii::$app->shop->shopUser->shopOrder;
        if ($order && !$order->is_created && $order->deliveryHandlerCheckoutModel
            && $order->deliveryHandlerCheckoutModel->supportsAutomaticCalculation()) {
            $order->recalculate();
            if ($order->getDirtyAttributes()) {
                $order->save(false);
            }
        }
        $this->view->title = \Yii::t('skeeks/shop/app', 'Basket').' | '.\Yii::t('skeeks/shop/app', 'Shop');
        return $this->render($this->action->id);
    }

    /**
     * @return string
     */
    public function actionCheckout()
    {
        $this->view->title = \Yii::t('skeeks/shop/app', 'Checkout').' | '.\Yii::t('skeeks/shop/app', 'Shop');
        return $this->render($this->action->id);
    }


    public function actionOrderCheckout()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            $contacts = (array)\Yii::$app->request->post('contacts', []);
            $cart = \Yii::$app->shop->shopUser->shopOrder;
            $this->lockBuyer(array_key_exists('contact_phone', $contacts) ? $contacts['contact_phone'] : ($cart ? $cart->contact_phone : null));
            $t = \Yii::$app->db->beginTransaction();

            try {
                $order = \Yii::$app->shop->shopUser->shopOrder;
                if (!$order) {
                    throw new Exception("Обновите страницу заказ уже не найден");
                }
                $rr->success = true;
                $contacts = \Yii::$app->request->post('contacts', []);
                if (!is_array($contacts)) {
                    throw new UserException('Некорректные данные покупателя.');
                }
                $this->attachBuyer($order);
                $order->scenario = ShopOrder::SCENARIO_CHECKOUT;
                $order->applyCheckoutContacts($contacts);

                $this->assertAvailable($order->shop_delivery_id, $order->shop_pay_system_id);
                $priceMessage = $order->refreshCheckoutItems();
                $previousDeliveryAmount = (float)$order->delivery_amount;
                if (!$order->refreshDeliveryCalculation(true)) {
                    throw new Exception($order->deliveryHandlerCheckoutModel->deliveryCalculationError
                        ?: 'Не удалось обновить стоимость доставки. Повторите попытку.');
                }
                $order->recalculate();
                if ($priceMessage || abs($previousDeliveryAmount - (float)$order->delivery_amount) > 0.001) {
                    if (!$order->save(false)) {
                        throw new Exception('Не удалось сохранить обновлённую стоимость доставки.');
                    }
                    $t->commit();
                    $rr->success = false;
                    $rr->message = $priceMessage ? $priceMessage.' Итого: '.\yii\helpers\Html::encode((string)$order->money).'. Проверьте сумму и повторите оформление.' : 'Стоимость доставки обновилась. Проверьте итоговую сумму и повторите оформление заказа.';
                    $rr->data = $order->jsonSerialize();
                    return $rr;
                }



                //Сначала проверка корректности данных по заказу
                if (!$order->validate()) {
                    $errors = $order->getFirstErrors();
                    if ($errors) {
                        $codes = array_keys($errors);
                        $error = array_shift($errors);
                        $error_code = array_shift($codes);
                        
                        $rr->data = [
                            'error_code' => $error_code,
                        ];
                        $rr->message = $error;
                        $rr->success = false;
                        return $rr;
                    }
                }

                if (\Yii::$app->skeeks->site->shopSite->order_min_price) {
                    if ($order->moneyItems->amount < \Yii::$app->skeeks->site->shopSite->order_min_price) {
                        $m = new Money((string) \Yii::$app->skeeks->site->shopSite->order_min_price, $order->moneyItems->currency);
                        $rr->message = "Минимальна сумма заказа {$m} Добавьте еще товары в корзину.";
                        $rr->success = false;
                        return $rr;
                    }
                }

                $deliveryHandlerCheckoutModel = null;
                if ($order->deliveryHandlerCheckoutModel) {
                    $deliveryHandlerCheckoutModel = $order->deliveryHandlerCheckoutModel;
                    if (!$deliveryHandlerCheckoutModel->validate()) {
                        $errors = $deliveryHandlerCheckoutModel->getFirstErrors();
                        if ($errors) {
                            
                            $codes = array_keys($errors);
                            $error = array_shift($errors);
                            $error_code = array_shift($codes);
                            
                            $errorElementId = Html::getInputId($deliveryHandlerCheckoutModel, $error_code);
                            
                            $rr->data = [
                                'error_code' => $error_code,
                                'error_element_id' => $errorElementId,
                            ];
                            $rr->message = $error;
                            $rr->success = false;
                            return $rr;
                        }
                    }
                }




                if (!$order->cms_user_id) {
                    $cmsUser = $this->findOrCreateCmsUserByOrder($order);
                    $order->cms_user_id = $cmsUser->id;
                }
                
                
                //Если указаны данные получателя, то нужно создать поьлзователя
                if ($order->hasReceiver) {
                    if (!$order->receiver_cms_user_id) {
                        $receiverCmsUser = $this->findCustomer($order->receiver_phone, $order->receiver_email);
                        if (!$receiverCmsUser) {
                            $receiverCmsUser = $this->createCustomer($order->receiver_phone, $order->receiver_email, $order->receiver_first_name, $order->receiver_last_name);
                        }

                        $order->receiver_cms_user_id = $receiverCmsUser->id;
                        
                    }
                }

                if ($deliveryHandlerCheckoutModel) {
                    $deliveryHandlerCheckoutModel->modifyOrder($order);
                }


                $order->is_created = 1;
                $order->setChannelIfSupported(ShopOrder::CHANNEL_SITE);
                if (!$order->save()) {
                    throw new UserException(print_r($order->errors, true));
                }
                
                
                $orderUrl = $order->getUrl(['is_created' => 'true']);
                $rr->success = true;
                $rr->redirect = $orderUrl;
                
                \Yii::$app->shop->shopUser->shop_order_id = null;
                \Yii::$app->shop->shopUser->save();
                
                \Yii::$app->session->setFlash("order", $order->id);
                
                $t->commit();
                
                $this->loginCreatedBuyer($order);
                
                /*$order->shopCart->shop_order_id = null;
                $order->shopCart->save();*/

            } catch (\Exception $exception) {
                $t->rollBack();

                /*throw $exception;*/

                $rr->message = $exception->getMessage();
                $rr->success = false;
            }
        }
        return $rr;
    }

    public function actionBuyOneClick()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            $this->lockBuyer(\Yii::$app->request->post('phone'));
            $t = \Yii::$app->db->beginTransaction();

            try {
                $product_id = (int)\Yii::$app->request->post('product_id');
                $quantity = \Yii::$app->request->post('quantity');
                $phone = trim((string)\Yii::$app->request->post('phone'));

                if (!$phone) {
                    throw new UserException('Укажите телефон');
                }

                $element = ProductPurchase::findElements([$product_id])[$product_id] ?? null;
                if ($refusal = ProductPurchase::refusal($element, true)) {
                    throw new UserException($refusal);
                }
                $product = $element->shopProduct;

                $quantity = $this->normalizeProductQuantity($product, $quantity);

                $order = new ShopOrder([
                    'scenario'      => ShopOrder::SCENARIO_BUY_ONE_CLICK,
                    'contact_phone' => $phone,
                    'comment'       => 'Купить в 1 клик',
                ]);

                if (!$order->save()) {
                    throw new UserException($this->getModelErrorMessage($order));
                }

                $orderItem = new ShopOrderItem([
                    'shop_order_id'   => $order->id,
                    'shop_product_id' => $product->id,
                    'quantity'        => $quantity,
                ]);

                if (!$orderItem->recalculate()->save()) {
                    throw new UserException($this->getModelErrorMessage($orderItem));
                }

                $order->recalculate();
                $order->link('cmsSite', \Yii::$app->skeeks->site);
                $order->refresh();

                $cmsUser = $this->findOrCreateCmsUserByOrder($order);
                $order->cms_user_id = $cmsUser->id;
                $this->applyDefaultDeliveryAndPaySystem($order);
                $order->is_created = 1;
                $order->setChannelIfSupported(ShopOrder::CHANNEL_ONE_CLICK);

                if (!$order->save()) {
                    throw new UserException($this->getModelErrorMessage($order));
                }

                $orderUrl = $order->getUrl(['is_created' => 'true']);

                $rr->success = true;
                $rr->message = 'Заказ создан';
                $rr->redirect = $orderUrl;
                $productData = ShopComponent::productDataForJsEvent($product->cmsContentElement);
                $productData['quantity'] = (float)$quantity;

                $rr->data = [
                    'order'   => $order->jsonSerialize(),
                    'product' => $productData,
                ];

                \Yii::$app->session->setFlash("order", $order->id);

                $t->commit();

                $this->loginCreatedBuyer($order);
            } catch (\Exception $exception) {
                $t->rollBack();

                $rr->message = $exception->getMessage();
                $rr->success = false;
            }
        }

        return $rr;
    }

    public function actionOrderUpdate()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {

            $order = $this->findOrderForUpdate(\Yii::$app->request->post("shop_order_id"));
            if (!$order) {
                $rr->success = false;
                $rr->message = "Заказ не найден";
                return $rr;
            }

            $data = \Yii::$app->request->post("data");
            $data = is_array($data) ? $data : [];

            try {

                $attributeForUpdate = [];

                //Изменения по доставке обрабатываются особенно
                $deliveryString = (string)ArrayHelper::getValue($data, 'delivery_nandler');
                $deliveryData = [];

                if ($deliveryString) {
                    parse_str($deliveryString, $deliveryData);
                }

                $deliveryId = (int)ArrayHelper::getValue($data, 'shop_delivery_id');
                $this->attachBuyer($order);
                if ($deliveryId) {
                    $this->assertAvailable($deliveryId);
                    $order->shop_delivery_id = $deliveryId;
                    $order->delivery_handler_data_jsoned = null;

                    $attributeForUpdate = [
                        'shop_delivery_id',
                        'delivery_handler_data_jsoned',
                        'delivery_amount',
                    ];
                    //Если у этого способа есть своя доставка
                    if ($order->shopDelivery->handler) {
                        if ($deliveryData) {
                            $checkoutModel = $order->deliveryHandlerCheckoutModel;
                            $checkoutModel->load($deliveryData);
                            if (!$checkoutModel->prepareBuyerData()) {
                                $errors = $checkoutModel->getFirstErrors();
                                throw new UserException((string)reset($errors));
                            }
                            $order->delivery_handler_data_jsoned = Json::encode($checkoutModel->getStoredDeliveryData());
                        }
                    }
                } else {
                    $data = array_intersect_key($data, array_flip($this->orderUpdateAttributes));
                    if (!$data) {
                        throw new Exception("Это поле заказа нельзя изменить");
                    }
                    $this->assertAvailable(null, ArrayHelper::getValue($data, 'shop_pay_system_id'), ArrayHelper::getValue($data, 'shop_store_id'));
                    $order->setAttributes($data, false);
                    $attributeForUpdate = array_keys($data);
                }

                $attributeForUpdate = ArrayHelper::merge($attributeForUpdate, ['amount', 'cms_user_id']);

                if (!$order->save(true, $attributeForUpdate)) {
                    $errors = $order->getFirstErrors();
                    if ($errors) {
                        $error = array_shift($errors);
                        $message = $error;
                        throw new Exception($message);
                    }
                    throw new Exception(print_r($order->errors, true));
                }

                //$order->recalculate();
                //$order->refresh();

                $order->recalculate();
                $order->link('cmsSite', \Yii::$app->skeeks->site);
                $order->refresh();

                //print_r($order->toArray());

                $rr->data = ArrayHelper::merge($order->jsonSerialize(), []);
                $rr->success = true;
            } catch (\Exception $exception) {
                $rr->message = $exception->getMessage();
                $rr->success = false;
            }

        }

        return $rr;
    }

    /**
     * Adding a product to the cart.
     *
     * @return array|\yii\web\Response
     */
    public function actionAddProduct()
    {
        $rr = new RequestResponse();

        //print_r(\Yii::$app->shop->shopUser->shopOrder->toArray());

        if ($rr->isRequestAjaxPost()) {

            $product_id = (int)\Yii::$app->request->post('product_id');
            $quantity = \Yii::$app->request->post('quantity');

            $element = ProductPurchase::findElements([$product_id])[$product_id] ?? null;
            if ($refusal = ProductPurchase::refusal($element)) {
                $rr->message = $refusal;
                return (array)$rr;
            }
            $product = $element->shopProduct;

            if ($product->measure_ratio > 1) {

                $quantity = (float) $quantity;
                $product->measure_ratio = $product->measure_ratio;
                $va = ($quantity * 1000) % ($product->measure_ratio * 1000);
                if ($va != 0) {
                    $quantity = $product->measure_ratio;
                }
            }

            if (\Yii::$app->shop->shopUser->isNewRecord) {
                \Yii::$app->shop->shopUser->save();
                \Yii::$app->getSession()->set(\Yii::$app->shop->sessionFuserName, \Yii::$app->shop->shopUser->id);
            }

            $shopBasket = ShopOrderItem::find()->where([
                'shop_order_id'   => \Yii::$app->shop->shopUser->shopOrder->id,
                'shop_product_id' => $product_id,
            ])->one();

            if (!$shopBasket) {
                $shopBasket = new ShopOrderItem([
                    'shop_order_id'   => \Yii::$app->shop->shopUser->shopOrder->id,
                    'shop_product_id' => $product->id,
                    'quantity'        => 0,
                ]);
            }

            //Количество до изменения: событие add передаёт фактическую разницу после округлений
            $oldQuantity = (float)$shopBasket->quantity;

            $shopBasket->quantity = $shopBasket->quantity + $quantity;
            if ($product->measure_ratio_min > $shopBasket->quantity) {
                $shopBasket->quantity = $product->measure_ratio_min;
            }

            $int = round($shopBasket->quantity / $product->measure_ratio);
            $shopBasket->quantity = $int * $product->measure_ratio;

            if ($product->measure_ratio_min > $shopBasket->quantity) {
                $shopBasket->quantity = $product->measure_ratio_min;
            }

            $shopBasket->recalculate();

            if (!$shopBasket->save()) {
                $rr->success = false;
                $rr->message = \Yii::t('skeeks/shop/app', 'Failed to add item to cart');
            } else {
                //$shopBasket->recalculate()->save();

                $rr->success = true;
                $rr->message = \Yii::t('skeeks/shop/app', 'Item added to cart');
            }

            \Yii::$app->shop->shopUser->shopOrder->recalculate();
            \Yii::$app->shop->shopUser->shopOrder->link('cmsSite', \Yii::$app->skeeks->site);
            \Yii::$app->shop->shopUser->shopOrder->refresh();

            //Событие add (аналитика) — только если позиция сохранена и количество выросло
            $eventResponse = [];
            $delta = (float)$shopBasket->quantity - $oldQuantity;
            if ($rr->success && $delta > 0 && ($productData = ShopComponent::cartEventProductData($shopBasket, $delta))) {
                $eventResponse['product'] = $productData;
            }
            $rr->data = ArrayHelper::merge(\Yii::$app->shop->shopUser->shopOrder->jsonSerialize(), $eventResponse);

            return (array)$rr;
        } else {
            return $this->goBack();
        }
    }

    /**
     * Adding a product to the cart.
     *
     * @return array|\yii\web\Response
     */
    public function actionAddProducts()
    {
        $rr = new RequestResponse();


        if ($rr->isRequestAjaxPost()) {

            $products = (array)\Yii::$app->request->post('products');

            // Набор ложится целиком или не ложится вовсе: сначала проверяются все товары.
            $ids = array_map(static function ($data) {
                return (int)ArrayHelper::getValue($data, "product_id");
            }, $products);
            $elements = $ids ? ProductPurchase::findElements($ids) : [];
            foreach (array_unique($ids) as $id) {
                if ($refusal = ProductPurchase::refusal($elements[$id] ?? null)) {
                    $rr->message = (isset($elements[$id]) ? 'Товар «'.Html::encode($elements[$id]->productName).'»: ' : '').$refusal.' Набор не добавлен в корзину.';
                    return (array)$rr;
                }
            }

            $productsData = [];
            foreach ($products as $data) {
                $product_id = (int)ArrayHelper::getValue($data, "product_id");
                $quantity = (float)ArrayHelper::getValue($data, "quantity");

                $product = $elements[$product_id]->shopProduct;

                if ($product->measure_ratio > 1) {
                    if ($quantity % $product->measure_ratio != 0) {
                        $quantity = $product->measure_ratio;
                    }
                }

                if (\Yii::$app->shop->shopUser->isNewRecord) {
                    \Yii::$app->shop->shopUser->save();
                    \Yii::$app->getSession()->set(\Yii::$app->shop->sessionFuserName, \Yii::$app->shop->shopUser->id);
                }

                $shopBasket = ShopOrderItem::find()->where([
                    'shop_order_id'   => \Yii::$app->shop->shopUser->shopOrder->id,
                    'shop_product_id' => $product_id,
                ])->one();

                if (!$shopBasket) {
                    $shopBasket = new ShopOrderItem([
                        'shop_order_id'   => \Yii::$app->shop->shopUser->shopOrder->id,
                        'shop_product_id' => $product->id,
                        'quantity'        => 0,
                    ]);
                }

                //Количество до изменения: событие add передаёт фактическую разницу после округлений
                $oldQuantity = (float)$shopBasket->quantity;

                $shopBasket->quantity = $shopBasket->quantity + $quantity;
                if ($product->measure_ratio_min > $shopBasket->quantity) {
                    $shopBasket->quantity = $product->measure_ratio_min;
                }

                $int = round($shopBasket->quantity / $product->measure_ratio);
                $shopBasket->quantity = $int * $product->measure_ratio;

                if ($product->measure_ratio_min > $shopBasket->quantity) {
                    $shopBasket->quantity = $product->measure_ratio_min;
                }


                $isSaved = $shopBasket->recalculate()->save();
                if (!$isSaved) {
                    $rr->success = false;
                    $rr->message = \Yii::t('skeeks/shop/app', 'Failed to add item to cart');
                } else {
                    $shopBasket->recalculate()->save();

                    $rr->success = true;
                    $rr->message = \Yii::t('skeeks/shop/app', 'Item added to cart');
                }

                $delta = (float)$shopBasket->quantity - $oldQuantity;
                if ($isSaved && $delta > 0 && ($productData = ShopComponent::cartEventProductData($shopBasket, $delta))) {
                    $productsData[] = $productData;
                }
            }

            \Yii::$app->shop->shopUser->shopOrder->recalculate();
            \Yii::$app->shop->shopUser->shopOrder->link('cmsSite', \Yii::$app->skeeks->site);
            \Yii::$app->shop->shopUser->shopOrder->refresh();

            //Событие add (аналитика) — только по позициям, где количество выросло
            $eventResponse = [];
            if ($productsData) {
                $eventResponse['products'] = $productsData;
            }
            $rr->data = ArrayHelper::merge(\Yii::$app->shop->shopUser->shopOrder->jsonSerialize(), $eventResponse);


            return (array)$rr;
        } else {
            return $this->goBack();
        }
    }


    /**
     * Removing the basket position
     *
     * @return array|\yii\web\Response
     * @throws \Exception
     */
    /**
     * Позиция корзины текущего покупателя.
     * Позиции чужих корзин и заказов по id не находятся.
     *
     * @param mixed $basket_id
     * @return ShopOrderItem|null
     */
    protected function findCartItem($basket_id)
    {
        $basket_id = (int)$basket_id;
        $order = \Yii::$app->shop->shopUser->shopOrder;
        if ($basket_id <= 0 || !$order || !$order->id) {
            return null;
        }

        return ShopOrderItem::find()->where([
            'id'            => $basket_id,
            'shop_order_id' => $order->id,
        ])->one();
    }

    /**
     * Заказ, который покупатель меняет из корзины: текущая корзина или,
     * если передан shop_order_id, только свой заказ вошедшего покупателя на этом сайте.
     *
     * @param mixed $shopOrderId
     * @return ShopOrder|null
     */
    protected function findOrderForUpdate($shopOrderId)
    {
        $current = \Yii::$app->shop->shopUser->shopOrder;
        $shopOrderId = (int)$shopOrderId;

        if ($shopOrderId <= 0 || ($current && (int)$current->id === $shopOrderId)) {
            return $current;
        }

        if (\Yii::$app->user->isGuest) {
            return null;
        }

        return ShopOrder::find()->cmsSite()->andWhere([
            'id'          => $shopOrderId,
            'cms_user_id' => \Yii::$app->user->id,
        ])->one();
    }

    /**
     * Корзина вошедшего покупателя принадлежит ему, даже если страница корзины ещё не успела это записать.
     */
    protected function attachBuyer(ShopOrder $order)
    {
        if (!$order->cms_user_id && !$order->is_created && !\Yii::$app->user->isGuest) {
            $order->cms_user_id = \Yii::$app->user->id;
        }
    }

    /**
     * Способ доставки, способ оплаты и пункт выдачи включены и принадлежат этому сайту. Пустые значения не проверяются.
     *
     * @throws UserException
     */
    protected function assertAvailable($deliveryId, $paySystemId = null, $storeId = null)
    {
        $checks = [
            [$deliveryId, ShopDelivery::class, 'Этот способ доставки сейчас недоступен. Выберите другой.'],
            [$paySystemId, ShopPaySystem::class, 'Этот способ оплаты сейчас недоступен. Выберите другой.'],
            [$storeId, ShopStore::class, 'Этот пункт выдачи сейчас недоступен. Выберите другой.'],
        ];
        foreach ($checks as list($id, $class, $message)) {
            if ($id && (!is_scalar($id) || !$class::find()->cmsSite()->active()->andWhere([$class::tableName().'.id' => (int)$id])->exists())) {
                throw new UserException($message);
            }
        }
    }

    public function actionRemoveBasket()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            $basket_id = \Yii::$app->request->post('basket_id');

            $eventData = [];

            $shopBasket = $this->findCartItem($basket_id);
            if ($shopBasket) {


                if ($shopBasket->delete()) {
                    $rr->success = true;
                    $rr->message = \Yii::t('skeeks/shop/app', 'Position successfully removed');

                    if ($productData = ShopComponent::cartEventProductData($shopBasket, (float)$shopBasket->quantity)) {
                        $eventData['event'] = 'remove';
                        $eventData['product'] = $productData;
                    }
                }

            }

            \Yii::$app->shop->shopUser->shopOrder->recalculate();
            \Yii::$app->shop->shopUser->shopOrder->link('cmsSite', \Yii::$app->skeeks->site);
            \Yii::$app->shop->shopUser->shopOrder->refresh();

            $rr->data = ArrayHelper::merge(\Yii::$app->shop->shopUser->shopOrder->jsonSerialize(), [
                'eventData' => $eventData,
            ]);

            return (array)$rr;
        } else {
            return $this->goBack();
        }
    }

    /**
     * Cleaning the entire basket
     *
     * @return array|\yii\web\Response
     * @throws \Exception
     */
    public function actionClear()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            foreach (\Yii::$app->shop->shopUser->shopOrder->shopOrderItems as $basket) {
                $basket->delete();
            }

            $rr->data = $this->recalculatedOrder()->jsonSerialize();
            $rr->success = true;
            $rr->message = "";

            return (array)$rr;
        } else {
            return $this->goBack();
        }
    }

    /**
     * Updating the positions of the basket, such as changing the number of
     *
     * @return array|\yii\web\Response
     * @throws \Exception
     */
    public function actionUpdateBasket()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            $basket_id = (int)\Yii::$app->request->post('basket_id');
            $quantity = (float)\Yii::$app->request->post('quantity');

            $eventData = [];
            /**
             * @var $shopBasket ShopBasket
             */
            $shopBasket = $this->findCartItem($basket_id);
            if ($shopBasket) {
                if ($quantity > 0) {
                    //Обновление корзины, это может быть как добавление позиции так и удаление
                    $product = $shopBasket->product;

                    if ($product->measure_ratio > 1) {

                        if ($va = ($quantity * 1000) % ($product->measure_ratio * 1000) != 0) {
                            $quantity = $product->measure_ratio * round(($quantity * 1000) / ($product->measure_ratio * 1000));

                        }
                    }

                    //Количество до изменения: тип и количество события — по фактической разнице после сохранения
                    $oldQuantity = (float)$shopBasket->quantity;

                    $shopBasket->quantity = $quantity;
                    if ($product->measure_ratio_min > $shopBasket->quantity) {
                        $shopBasket->quantity = $product->measure_ratio_min;
                    }

                    if ($shopBasket->recalculate()->save()) {
                        $rr->success = true;
                        $rr->message = \Yii::t('skeeks/shop/app', 'Postion successfully updated');

                        //Стало больше — add, меньше — remove; количество не изменилось — события нет
                        $delta = (float)$shopBasket->quantity - $oldQuantity;
                        if ($productData = ShopComponent::cartEventProductData($shopBasket, $delta)) {
                            $eventData['event'] = $delta > 0 ? 'add' : 'remove';
                            $eventData['product'] = $productData;
                        }
                    }

                } else {
                    //Удаление товаров из корзины
                    if ($shopBasket->delete()) {
                        $rr->success = true;
                        $rr->message = \Yii::t('skeeks/shop/app', 'Position successfully removed');

                        if ($productData = ShopComponent::cartEventProductData($shopBasket, (float)$shopBasket->quantity)) {
                            $eventData['event'] = 'remove';
                            $eventData['product'] = $productData;
                        }
                    }
                }
            }

            $rr->data = ArrayHelper::merge($this->recalculatedOrder()->jsonSerialize(), [
                'eventData' => $eventData,
            ]);
            return (array)$rr;
        } else {
            return $this->goBack();
        }
    }

    /**
     * @return array|\yii\web\Response
     */
    public function actionRemoveDiscountCoupon()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            $couponId = \Yii::$app->request->post('coupon_id');

            try {
                if (!$couponId) {
                    throw new Exception(\Yii::t('skeeks/shop/app', 'Not set coupon code'));
                }


                ShopOrder2discountCoupon::deleteAll(['discount_coupon_id' => $couponId, 'order_id' => \Yii::$app->shop->shopUser->shopOrder->id]);

                foreach (\Yii::$app->shop->shopUser->shopOrder->shopOrderItems as $orderItem) {
                    $orderItem->recalculate()->save();
                };

                $rr->data = $this->recalculatedOrder()->jsonSerialize();
                $rr->success = true;
                $rr->message = \Yii::t('skeeks/shop/app', 'Your coupon was successfully deleted');

            } catch (\Exception $e) {
                $rr->message = $e->getMessage();
                return (array)$rr;
            }

            return (array)$rr;
        } else {
            return $this->goBack();
        }
    }

    /**
     * Adding a product to the cart.
     *
     * @return array|\yii\web\Response
     */
    public function actionAddDiscountCoupon()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            $couponCode = \Yii::$app->request->post('coupon_code');

            try {
                if (!$couponCode) {
                    throw new Exception(\Yii::t('skeeks/shop/app', 'Not set coupon code'));
                }

                /**
                 * @var $applyShopDiscountCoupon ShopDiscountCoupon
                 */
                $applyShopDiscountCoupon = ShopDiscountCoupon::find()
                    ->where(['coupon' => $couponCode])
                    ->andWhere(['is_active' => 1])
                    ->andWhere([
                        'or',
                        ['>', 'active_to', time()],
                        ['active_to' => null],
                    ])
                    ->one();


                $discountSiteId = $applyShopDiscountCoupon && $applyShopDiscountCoupon->shopDiscount ? $applyShopDiscountCoupon->shopDiscount->cms_site_id : null;
                if (!$applyShopDiscountCoupon || ($discountSiteId && $discountSiteId != \Yii::$app->skeeks->site->id)) {
                    throw new Exception(\Yii::t('skeeks/shop/app', 'Coupon does not exist or is not active'));
                }

                //Проверить настройки купона
                if ($applyShopDiscountCoupon->max_use_per_user) {
                    //Если пользователь неавторизова
                    if (!\Yii::$app->shop->shopUser->cms_user_id) {
                        throw new Exception('Этот купон работает только для авторизованного пользователя. Пожалуйста, авторизуйтесь на сайте.');
                    }

                    $total = ShopOrder::find()->joinWith("shopDiscountCoupons as shopDiscountCoupons", true, "INNER JOIN")->andWhere([ShopOrder::tableName() . '.cms_user_id' => \Yii::$app->shop->shopUser->cms_user_id])->count();
                    if ($total >= $applyShopDiscountCoupon->max_use_per_user) {
                        throw new Exception('Этот купон использован ранее.');
                    }
                }



                $map = new ShopOrder2discountCoupon();
                $map->order_id = \Yii::$app->shop->shopUser->shopOrder->id;
                $map->discount_coupon_id = $applyShopDiscountCoupon->id;

                $map->save();
                //\Yii::$app->shop->shopUser->shopOrder->shopDiscountCoupons = $discount_coupons;
                //\Yii::$app->shop->shopUser->shopOrder->save();
                /*$order = \Yii::$app->shop->shopUser->shopOrder;
                $order->refresh();*/
                foreach (\Yii::$app->shop->shopUser->shopOrder->shopOrderItems as $orderItem) {
                    $orderItem->recalculate()->save();
                };
                //\Yii::$app->shop->shopUser->shopOrder->recalculate()->save();

                $rr->data = $this->recalculatedOrder()->jsonSerialize();
                $rr->success = true;
                $rr->message = \Yii::t('skeeks/shop/app', 'Coupon successfully installed');

            } catch (\Exception $e) {
                $rr->message = $e->getMessage();
                return (array)$rr;
            }

            return (array)$rr;
        } else {
            return $this->goBack();
        }
    }

    /**
     * Корзина после изменения: позиции и купоны прочитаны заново, итог посчитан и сохранён. Без этого ответ уносил сумму по прежним позициям, и «Итого»
     * с числом в шапке расходились с корзиной до обновления страницы.
     *
     * @return ShopOrder
     */
    protected function recalculatedOrder()
    {
        $order = \Yii::$app->shop->shopUser->shopOrder;
        $order->refresh();
        $order->recalculate();
        $order->link('cmsSite', \Yii::$app->skeeks->site);
        $order->refresh();

        return $order;
    }

    protected function normalizeProductQuantity(ShopProduct $product, $quantity)
    {
        $quantity = (float)$quantity;
        $measureRatio = $product->measure_ratio ? (float)$product->measure_ratio : 1;

        if ($quantity <= 0) {
            $quantity = $product->measure_ratio_min ? (float)$product->measure_ratio_min : 1;
        }

        if ($measureRatio > 1) {
            $va = ($quantity * 1000) % ($measureRatio * 1000);
            if ($va != 0) {
                $quantity = $measureRatio;
            }
        }

        if ($product->measure_ratio_min > $quantity) {
            $quantity = $product->measure_ratio_min;
        }

        $int = round($quantity / $measureRatio);
        $quantity = $int * $measureRatio;

        if ($product->measure_ratio_min > $quantity) {
            $quantity = $product->measure_ratio_min;
        }

        return $quantity;
    }

    /**
     * Покупатель, созданный этим запросом. Ставится только там, где он создан (findOrCreateCmsUserByOrder()).
     *
     * @var int|null
     */
    private $_createdBuyerId = null;

    /**
     * После заказа гость сразу входит в кабинет, только если покупатель создан этим же заказом.
     * Найденный покупатель входит обычным способом. Вызывать после сохранения транзакции.
     */
    protected function loginCreatedBuyer(ShopOrder $order)
    {
        if (\Yii::$app->user->isGuest && $this->_createdBuyerId && $this->_createdBuyerId === (int)$order->cms_user_id && $order->cmsUser) {
            \Yii::$app->user->login($order->cmsUser, 3600 * 24 * 365 * 5);
        }
    }

    /**
     * Два одновременных заказа с одним телефоном идут по очереди: второй увидит покупателя, которого создал первый.
     * Вызывать до начала транзакции, иначе второй заказ читает базу такой, какой она была до первого. Блокировка снимается в конце запроса.
     */
    protected function lockBuyer($phone)
    {
        $digits = is_scalar($phone) ? substr((string)preg_replace('/\D+/', '', (string)$phone), -10) : '';
        if ($digits === '' || !\Yii::$app->user->isGuest || \Yii::$app->db->driverName !== 'mysql') {
            return;
        }
        $mutex = new MysqlMutex(['db' => \Yii::$app->db]);
        $mutex->acquire('sx-shop-buyer-'.md5(\Yii::$app->skeeks->site->id.':'.$digits), 10);
    }

    /**
     * Покупатель этого сайта по телефону, затем по email. Его данные заказ не меняет.
     *
     * @return CmsUser|null
     */
    protected function findCustomer($phone, $email)
    {
        $cmsUser = $phone ? CmsUser::find()->cmsSite()->phone($phone)->one() : null;
        if (!$cmsUser && $email) {
            $cmsUser = CmsUser::find()->cmsSite()->email($email)->one();
        }

        return $cmsUser;
    }

    /**
     * @return CmsUser
     * @throws UserException
     */
    protected function createCustomer($phone, $email, $firstName, $lastName)
    {
        $cmsUser = new CmsUser();
        $cmsUser->phone = (string)$phone;
        $cmsUser->email = (string)$email;
        $cmsUser->first_name = $firstName;
        $cmsUser->last_name = $lastName;

        try {
            $isSaved = $cmsUser->save();
        } catch (\Exception $e) {
            \Yii::error('Покупатель не создан: '.$e->getMessage(), self::class);
            throw new UserException('Не удалось оформить заказ. Попробуйте ещё раз.');
        }
        if (!$isSaved) {
            throw new UserException($this->getModelErrorMessage($cmsUser));
        }

        return $cmsUser;
    }

    protected function findOrCreateCmsUserByOrder(ShopOrder $order)
    {
        if ($order->cms_user_id) {
            $cmsUser = $order->cmsUser;
            $order->contact_phone = $cmsUser->phone;
            $order->contact_email = $cmsUser->email;
            $order->contact_first_name = $cmsUser->first_name;
            $order->contact_last_name = $cmsUser->last_name;

            return $cmsUser;
        }

        $cmsUser = $this->findCustomer($order->contact_phone, $order->contact_email);
        if (!$cmsUser) {
            $cmsUser = $this->createCustomer($order->contact_phone, $order->contact_email, $order->contact_first_name, $order->contact_last_name);
            $this->_createdBuyerId = (int)$cmsUser->id;
        }

        return $cmsUser;
    }

    protected function applyDefaultDeliveryAndPaySystem(ShopOrder $order)
    {
        if (!$order->shop_delivery_id) {
            $shopDelivery = ShopDelivery::find()->orderBy(['priority' => SORT_ASC])->active()->cmsSite()->one();
            if ($shopDelivery) {
                $order->shop_delivery_id = $shopDelivery->id;
            }
        }

        if (!$order->shop_pay_system_id) {
            $shopPaySystem = ShopPaySystem::find()->orderBy(['priority' => SORT_ASC])->active()->cmsSite()->one();
            if ($shopPaySystem) {
                $order->shop_pay_system_id = $shopPaySystem->id;
            }
        }
    }

    protected function getModelErrorMessage($model)
    {
        $errors = $model->getFirstErrors();
        if ($errors) {
            return array_shift($errors);
        }

        return print_r($model->errors, true);
    }

}

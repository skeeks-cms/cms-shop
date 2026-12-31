<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */

namespace skeeks\cms\shop\delivery\simple;

use skeeks\cms\models\CmsUserAddress;
use skeeks\cms\money\Money;
use skeeks\cms\shop\delivery\DeliveryCheckoutModel;
use skeeks\cms\shop\models\ShopOrder;
use yii\base\Exception;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;

/**
 *
 * @property Money $money
 *
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class SimpleCheckoutModel extends DeliveryCheckoutModel
{
    /**
     * @var string
     */
    public $id;

    public $cms_user_address_id;

    public $address;
    public $latitude;
    public $longitude;
    public $entrance;
    public $floor;
    public $comment;
    public $apartment_number;

    public $price;


    public function rules()
    {
        return ArrayHelper::merge(parent::rules(), [
            [
                ['address'],
                'required',
                'message' => 'Заполните адрес доставки',
                'when'    => function () {
                    return !$this->cms_user_address_id;
                },
            ],

            [['cms_user_address_id'], 'integer'],
            [['cms_user_address_id'], 'validateUserAddress'],

            [['comment'], 'string'],
            [['address'], 'string'],
            [['latitude', 'longitude'], 'number'],
            [
                [
                    'floor',
                    'apartment_number',
                    'entrance',
                ],
                'string',
            ],
        ]);
    }

    public function attributeLabels()
    {
        return ArrayHelper::merge(parent::attributeLabels(), [
            'address'          => "Адрес",
            'latitude'         => "Широта",
            'longitude'        => "Долгота",
            'entrance'         => "Подъезд",
            'floor'            => "Этаж",
            'apartment_number' => "Номер квартиры",
            'comment'          => "Комментарий к адресу, например код домофона и прочие особенности",
        ]);
    }

    /**
     * Стоимость доставки считает магазин. Цена из данных доставки действует только у оформленного заказа: в корзине её не читают и не хранят.
     */
    public function loadStoredDeliveryData(array $data)
    {
        parent::loadStoredDeliveryData($data);
        $this->price = $this->isOrderPlaced() && isset($data['price']) ? $data['price'] : null;
    }

    public function getStoredDeliveryData()
    {
        $data = parent::getStoredDeliveryData();
        if (!$this->isOrderPlaced()) {
            unset($data['price']);
        }
        return $data;
    }

    /**
     * @return Money
     */
    public function getMoney()
    {
        if ((float)$this->price) {
            return new Money((string)$this->price, $this->shopOrder->currency_code);
        }
        return parent::getMoney();
    }


    /**
     * Известна ли точка на карте: адрес, введённый без карты, её не имеет, а в сохранённых адресах покупателя на её месте стоят нули.
     *
     * @return bool
     */
    public static function hasPoint($latitude, $longitude)
    {
        return is_numeric($latitude) && is_numeric($longitude) && ((float)$latitude || (float)$longitude);
    }

    /**
     * Адрес принадлежит покупателю этого заказа. Чужой, удалённый и несуществующий номер неразличимы.
     */
    public function validateUserAddress($attribute)
    {
        if ($this->$attribute && !$this->findUserAddress($this->shopOrder)) {
            $this->addError($attribute, 'Выбранный адрес недоступен. Выберите другой или введите адрес заново.');
        }
    }

    /**
     * @return CmsUserAddress|null
     */
    protected function findUserAddress(ShopOrder $order = null)
    {
        if (!$this->cms_user_address_id || !$order || !$order->cms_user_id) {
            return null;
        }
        return CmsUserAddress::find()->andWhere(['id' => (int)$this->cms_user_address_id, 'cms_user_id' => $order->cms_user_id])->one();
    }

    public function prepareBuyerData()
    {
        if (!$this->validate(['cms_user_address_id'])) {
            return false;
        }
        $this->applyUserAddress($this->shopOrder);
        return true;
    }

    /**
     * Свести номер сохранённого адреса с полями: пустой адрес берётся из сохранённого, а если покупатель ввёл другой, верен введённый и номер снимается
     * (так же поступает страница оформления).
     */
    protected function applyUserAddress(ShopOrder $order = null)
    {
        $saved = $this->findUserAddress($order);
        if ($saved && trim((string)$this->address) === '') {
            $this->address = $saved->value;
            foreach (['latitude', 'longitude', 'entrance', 'floor', 'apartment_number'] as $attribute) {
                $this->$attribute = $saved->$attribute;
            }
            if (trim((string)$this->comment) === '') {
                $this->comment = $saved->comment;
            }
        }
        if ($saved) {
            foreach (['address' => 'value', 'entrance' => 'entrance', 'floor' => 'floor', 'apartment_number' => 'apartment_number'] as $attribute => $savedAttribute) {
                if (trim((string)$this->$attribute) !== trim((string)$saved->$savedAttribute)) {
                    $saved = null;
                    break;
                }
            }
        }
        $this->cms_user_address_id = $saved ? $saved->id : null;
    }

    /**
     * Установить необходимые данные по заказу
     * Вызывается перед сохранением заказа
     *
     * @return $this
     */
    public function modifyOrder(ShopOrder $order)
    {
        //Чистка данных по пункту вывоза
        $order->shop_store_id = null;

        $this->applyUserAddress($order);
        $order->delivery_address = $this->address;
        $hasPoint = static::hasPoint($this->latitude, $this->longitude);
        $order->delivery_latitude = $hasPoint ? $this->latitude : null;
        $order->delivery_longitude = $hasPoint ? $this->longitude : null;
        $order->delivery_entrance = $this->entrance;
        $order->delivery_apartment_number = $this->apartment_number;
        $order->delivery_floor = $this->floor;
        $order->delivery_comment = $this->comment;

        if ($this->cms_user_address_id) {
            $order->cms_user_address_id = $this->cms_user_address_id;
        } else {
            $order->cms_user_address_id = null;
            if ($order->cmsUser) {
                if (!$order->cmsUser->getCmsUserAddresses()->andWhere(['value' => trim($this->address)])->exists()) {
                    $cmsUserAddress = new CmsUserAddress();
                    $cmsUserAddress->cms_user_id = $order->cms_user_id;
                    $cmsUserAddress->value = $this->address;
                    //В адресах покупателя пустых координат не бывает: 0 и 0 — «точки нет», так их читает и CmsUserAddress::getCoordinates()
                    $cmsUserAddress->latitude = $hasPoint ? $this->latitude : 0;
                    $cmsUserAddress->longitude = $hasPoint ? $this->longitude : 0;
                    $cmsUserAddress->entrance = $this->entrance;
                    $cmsUserAddress->floor = $this->floor;
                    $cmsUserAddress->comment = $this->comment;
                    $cmsUserAddress->apartment_number = $this->apartment_number;
                    if (!$cmsUserAddress->save()) {
                        throw new Exception(print_r($cmsUserAddress->errors, true));
                    }
                }
            }
            
        }

        return $this;
    }


    /**
     * @return array
     */
    public function getVisibleAttributes()
    {
        $result = [];

        if ($this->address) {
            $result['address'] = [
                'value' => Html::encode($this->address),
                'label' => 'Адрес',
            ];
        }
        if ($this->entrance) {
            $result['entrance'] = [
                'value' => Html::encode($this->entrance),
                'label' => 'Подъезд',
            ];
        }
        if ($this->floor) {
            $result['floor'] = [
                'value' => Html::encode($this->floor),
                'label' => 'Этаж',
            ];
        }
        if ($this->apartment_number) {
            $result['apartment_number'] = [
                'value' => Html::encode($this->apartment_number),
                'label' => 'Номер квартиры',
            ];
        }
        if ($this->comment) {
            $result['comment'] = [
                'value' => Html::encode($this->comment),
                'label' => 'Комментарий к адресу',
            ];
        }

        return $result;
    }


}
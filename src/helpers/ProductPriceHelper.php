<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */

namespace skeeks\cms\shop\helpers;

use skeeks\cms\components\Cms;
use skeeks\cms\money\Money;
use skeeks\cms\rbac\CmsManager;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopDiscount;
use skeeks\cms\shop\models\shopOrder;
use skeeks\cms\shop\models\ShopProductPrice;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\helpers\ArrayHelper;

/**
 * @author Semenov Alexander <semenov@skeeks.com>
 *
 * @property ShopOrder        $shopOrder;
 *
 * @property ShopProductPrice $basePrice; Базовая цена
 *
 * @property Money            $minMoney; Минимальный объект цены по которой можно купить товар
 * @property ShopProductPrice $minPrice; Минимальная цена по которой можно купить товар
 * @property ShopDiscount[]   $applyedDiscounts; Примененные скидки
 *
 * @property bool             $hasDiscount; Есть скидка?
 * @property float            $percent; Процент скидки
 * @property Money            $discountMoney; Скидка в виде денежного объекта
 */
class ProductPriceHelper extends Component
{
    /**
     * @var ShopDiscount[]
     */
    static protected $_shopDiscounts = false;
    /**
     * @var ShopCmsContentElement
     */
    public $shopCmsContentElement;
    /**
     * @var ShopProductPrice
     */
    public $price;
    /**
     * @var shopOrder
     */
    protected $_shopOrder;
    /**
     * @var ShopProductPrice
     */
    protected $_minPrice;
    /**
     * @var ShopProductPrice
     */
    protected $_basePrice;
    /**
     * @var Money
     */
    protected $_minMoney;
    /**
     * @var ShopDiscount[]
     */
    protected $_applyedDiscounts;
    /**
     *
     */
    public function init()
    {
        parent::init();

        if (!$this->shopCmsContentElement) {
            throw new InvalidConfigException("Не заполнены обязательные данные");
        }

        if (!$this->price) {
            throw new InvalidConfigException("Не заполнены обязательные данные");
        }

        $price = $this->price;
        $money = clone $price->money;

        $applyedShopDiscounts = [];

        $shopDiscounts = static::getUserShopDiscounts($this->shopOrder->cmsUser ? $this->shopOrder->cmsUser->id : null);

        if ($this->shopOrder->shopDiscountCoupons) {
            foreach ($this->shopOrder->shopDiscountCoupons as $discountCoupon) {
                $shopDiscounts[$discountCoupon->shopDiscount->id] = $discountCoupon->shopDiscount;
            }
        }

        //print_r($shopDiscounts);die;

        if ($shopDiscounts) {
            ArrayHelper::multisort($shopDiscounts, 'priority');
        }

        if ($shopDiscounts) {

            $discountPercent = 0;

            foreach ($shopDiscounts as $shopDiscount) {

                if ($shopDiscount->isTrue($this->shopCmsContentElement, $price)) {
                    //print_r($shopDiscount);die;
                    if ($shopDiscount->value_type == ShopDiscount::VALUE_TYPE_P) {

                        $percent = $shopDiscount->value / 100;
                        $discountPercent = $discountPercent + $percent;

                        $discountMoney = clone $money;
                        $discountMoney->multiply($percent);

                        if ($shopDiscount->max_discount > 0) {
                            if ($shopDiscount->max_discount < $discountMoney->amount) {
                                $discountMoney->amount = $shopDiscount->max_discount;
                            }
                        }
                        $money->sub($discountMoney);
                        $applyedShopDiscounts[] = $shopDiscount;

                        //Нужно остановится и не применять другие скидки
                        if ($shopDiscount->is_last) {
                            break;
                        }

                    } elseif ($shopDiscount->value_type == ShopDiscount::VALUE_TYPE_F) {
                        $discountMoney = new Money($shopDiscount->value, "RUB");
                        //print_r($money->amount);die;

                        $money->sub($discountMoney);
                        $applyedShopDiscounts[] = $shopDiscount;

                        //Нужно остановится и не применять другие скидки
                        if ($shopDiscount->is_last) {
                            break;
                        }
                    }
                }
            }
        }

        $money->amount = (float) $money->amount;
        //$money->amount = round((float) $money->amount);
        $this->_minMoney = $money;
        $this->_minPrice = $price;
        $this->_applyedDiscounts = $applyedShopDiscounts;
    }
    /**
     * Скидки на товары, доступные покупателю заказа по ролям; купоны заказа — отдельно.
     *
     * @param int|null $userId покупатель, null — гость
     * @return ShopDiscount[] номер скидки => скидка
     */
    static public function getUserShopDiscounts($userId = null)
    {
        $result = [];
        $auth = \Yii::$app->authManager;
        foreach (self::getShopDiscounts() as $shopDiscount) {
            // Если роли не выбраны, то скидка недоступна
            foreach ($shopDiscount->cmsUserRoles as $role) {
                // Роль по умолчанию без правила checkAccess() разрешает каждому, но читает для этого все таблицы прав.
                if (($role->rule_name === null && in_array($role->name, $auth->defaultRoles, true)) || $auth->checkAccess($userId, $role->name)) {
                    $result[$shopDiscount->id] = $shopDiscount;
                    break;
                }
            }
        }

        return $result;
    }

    static public function getShopDiscounts()
    {
        if (self::$_shopDiscounts === false) {

            if (\Yii::$app->user->isGuest) {
                $roleNames = [CmsManager::ROLE_GUEST];
            } else {

                $roleNames = array_keys((array) \Yii::$app->user->identity->getRoleNames());
            }

            self::$_shopDiscounts = ShopDiscount::find()
                ->joinWith('cmsAuthItems as cmsAuthItems')
                ->andWhere(['cmsAuthItems.name' => $roleNames])
                ->cmsSite()
                ->active()
                ->andWhere(['assignment_type' => ShopDiscount::ASSIGNMENT_TYPE_PRODUCT])
                ->all();
        }

        return self::$_shopDiscounts;
    }
    /**
     * @return ShopDiscount[]
     */
    public function getApplyedDiscounts()
    {
        return $this->_applyedDiscounts;
    }

    /**
     * @return ShopProductPrice
     */
    public function getMinPrice()
    {
        return $this->_minPrice;
    }

    /**
     * @return Money
     */
    public function getMinMoney()
    {
        return $this->_minMoney;
    }

    /**
     * @return ShopOrder
     */
    public function getshopOrder()
    {
        if (!$this->_shopOrder) {
            $this->_shopOrder = \Yii::$app->shop->shopUser->shopOrder;
        }

        return $this->_shopOrder;
    }

    /**
     * @param shopOrder $shopOrder
     * @return $this
     */
    public function setshopOrder(ShopOrder $shopOrder)
    {
        $this->_shopOrder = $shopOrder;
        return $this;
    }


    /**
     * @return ShopProductPrice
     */
    public function getBasePrice()
    {
        if (!$this->_basePrice) {
            $this->_basePrice = $this->shopCmsContentElement->shopProduct->baseProductPrice;
            if (!$this->_basePrice) {
                $this->_basePrice = new ShopProductPrice();
                $this->_basePrice->product_id = $this->shopCmsContentElement->id;
                $this->_basePrice->currency_code = "RUB";
            }
        }

        return $this->_basePrice;
    }

    /**
     * @param ShopProductPrice $shopProductPrice
     * @return $this
     */
    public function setBasePrice(ShopProductPrice $shopProductPrice)
    {
        $this->_basePrice = $shopProductPrice;
        return $this;
    }

    /**
     * @return bool
     */
    public function getHasDiscount()
    {
        if (!$this->basePrice || !$this->minMoney) {
            return false;
        }
        
        if ((float) $this->basePrice->money->amount == 0) {
            return false;
        }
        
        if ((float) $this->minMoney->amount == 0) {
            return false;
        }
        
        //return (bool) (round((float) $this->basePrice->money->amount) != round((float) $this->minMoney->amount));
        return (bool) ((float) $this->basePrice->money->amount != (float) $this->minMoney->amount);
    }

    /**
     * @return float|int
     */
    public function getPercent()
    {
        $val = 0;
            
        if ((float) $this->basePrice->money->amount > 0) {
            $val = ($this->basePrice->money->amount - $this->minMoney->amount) / (float) $this->basePrice->money->amount;
        }
        
        return $val;
    }

    /**
     * @return Money
     */
    public function getDiscountMoney()
    {
        $price = clone $this->basePrice->money;
        return $price->sub($this->minMoney);
    }
}
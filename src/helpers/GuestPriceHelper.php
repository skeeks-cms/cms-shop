<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */

namespace skeeks\cms\shop\helpers;

use skeeks\cms\models\CmsSite;
use skeeks\cms\money\Money;
use skeeks\cms\rbac\CmsManager;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopDiscount;
use skeeks\cms\shop\models\ShopProduct;
use skeeks\cms\shop\models\ShopProductPrice;
use yii\helpers\ArrayHelper;

/**
 * Цена товара для любого посетителя сайта (роль гостя) без веб-сессии и корзины.
 *
 * Один расчёт для внешних потребителей — товарного фида, API внешних чекаутов: цена
 * доступного гостю типа цены после товарных скидок с ролью гостя, в порядке и по правилам
 * ProductPriceHelper (priority, проценты от текущей суммы, фиксированные суммы, max_discount,
 * остановка на is_last). Купоны, скидки на корзину и личные скидки не входят. Витрина гостя
 * показывает то же значение через ProductPriceHelper.
 *
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class GuestPriceHelper
{
    /** @var ShopDiscount[][] товарные скидки гостя по id сайта */
    protected static $_discounts = [];

    /**
     * Сбросить кеш скидок (тесты, долгие процессы после правки скидок).
     */
    public static function reset()
    {
        static::$_discounts = [];
    }

    /**
     * Товарные скидки, доступные роли гостя на сайте, по priority.
     *
     * @param CmsSite|int|null $site текущий сайт, если не задан
     * @return ShopDiscount[]
     */
    public static function discounts($site = null)
    {
        $siteId = $site instanceof CmsSite ? $site->id : ($site ?: \Yii::$app->skeeks->site->id);
        if (!array_key_exists($siteId, static::$_discounts)) {
            $discounts = ShopDiscount::find()
                ->joinWith('cmsAuthItems as cmsAuthItems')
                ->andWhere(['cmsAuthItems.name' => CmsManager::ROLE_GUEST])
                ->andWhere([ShopDiscount::tableName().'.cms_site_id' => $siteId])
                ->active()
                ->andWhere(['assignment_type' => ShopDiscount::ASSIGNMENT_TYPE_PRODUCT])
                ->all();
            ArrayHelper::multisort($discounts, 'priority');
            static::$_discounts[$siteId] = $discounts;
        }
        return static::$_discounts[$siteId];
    }

    /**
     * Цена, от которой считается скидка: заданный тип цены, иначе самая низкая из типов,
     * доступных гостю для покупки (как ShopProduct::minProductPrice у гостя), без сессии.
     *
     * @param ShopProduct $product
     * @param int|null    $typePriceId
     * @return ShopProductPrice|null
     */
    public static function basePrice(ShopProduct $product, $typePriceId = null)
    {
        if ($typePriceId) {
            $price = $product->getPrice($typePriceId);
            return $price && (float)$price->price > 0 ? $price : null;
        }
        //false вместо ShopUser: не открывать корзину и сессию посетителя
        return $product->getMinProductPrice(false)->one();
    }

    /**
     * Цена за единицу после скидок гостя.
     *
     * @param ShopCmsContentElement $element
     * @param ShopProductPrice      $price
     * @param ShopDiscount[]|null   $discounts скидки гостя текущего сайта, если не заданы
     * @return Money|null null — ни одна скидка не применилась
     */
    public static function applyDiscounts(ShopCmsContentElement $element, ShopProductPrice $price, $discounts = null)
    {
        if (!$price->money) {
            return null;
        }
        $discounts = $discounts === null ? static::discounts() : $discounts;
        return static::applyDiscountList(clone $price->money, $discounts, function (ShopDiscount $discount) use ($element, $price) {
            return $discount->isTrue($element, $price);
        });
    }

    /**
     * Применить скидки к сумме (без базы: условия скидки проверяет $isTrue).
     *
     * @param Money          $money изменяется (любой объект с amount, multiply(), sub() и clone)
     * @param ShopDiscount[] $discounts по priority
     * @param callable       $isTrue function (ShopDiscount $discount): bool
     * @return Money|null null — ни одна скидка не применилась
     */
    public static function applyDiscountList($money, array $discounts, callable $isTrue)
    {
        $applied = false;
        foreach ($discounts as $discount) {
            if (!$isTrue($discount)) {
                continue;
            }
            if ($discount->value_type == ShopDiscount::VALUE_TYPE_P) {
                $discountMoney = clone $money;
                $discountMoney->multiply($discount->value / 100);
                if ($discount->max_discount > 0 && $discount->max_discount < $discountMoney->amount) {
                    $discountMoney->amount = $discount->max_discount;
                }
                $money->sub($discountMoney);
            } elseif ($discount->value_type == ShopDiscount::VALUE_TYPE_F) {
                $discountMoney = clone $money;
                $discountMoney->amount = $discount->value;
                $money->sub($discountMoney);
            } else {
                continue;
            }
            $applied = true;
            if ($discount->is_last) {
                break;
            }
        }
        if (!$applied) {
            return null;
        }
        $money->amount = (float)$money->amount;
        return $money;
    }

    /**
     * Сумма как её показывает витрина: 2 знака, банковское округление (6064.325 → 6064.32).
     *
     * @param float|string $amount
     * @return float
     */
    public static function roundShown($amount)
    {
        return round((float)$amount, 2, PHP_ROUND_HALF_EVEN);
    }

    /**
     * Цена гостя за единицу: базовая (до скидок) и итоговая (после скидок, округлена как на витрине).
     *
     * @param ShopCmsContentElement $element
     * @param int|null              $typePriceId
     * @return array|null ['price' => ShopProductPrice, 'regular' => Money, 'final' => Money]; null — цены нет
     */
    public static function quote(ShopCmsContentElement $element, $typePriceId = null)
    {
        if (!$element->shopProduct || !($price = static::basePrice($element->shopProduct, $typePriceId)) || !$price->money) {
            return null;
        }
        $regular = clone $price->money;
        $final = static::applyDiscounts($element, $price);
        if ($final) {
            $final->amount = static::roundShown($final->amount);
        } else {
            $final = clone $regular;
        }
        return ['price' => $price, 'regular' => $regular, 'final' => $final];
    }
}

<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\shop\components\ShopComponent;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopDiscount;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\models\ShopProduct;
use skeeks\cms\shop\models\ShopProductPrice;
use skeeks\cms\shop\models\ShopStore;
use skeeks\cms\shop\models\ShopStoreProduct;
use skeeks\cms\shop\models\ShopTypePrice;
use skeeks\cms\shop\models\ShopUser;
use yii\base\Event;
use yii\db\BaseActiveRecord;

/**
 * Штатный ли в проекте расчёт цены. Хранить посчитанное между посетителями можно только при штатном: от чего зависит чужой, отсюда не видно.
 * Класс подключается на каждой странице магазина, поэтому написан без новинок языка.
 */
class PriceCalculation
{
    const CLASSES = [
        ProductCard::class, ProductCardData::class, ProductCardRelations::class, ProductPriceHelper::class, CheapestOffers::class, DiscountConditionHelper::class,
        ShopOrder::class, ShopUser::class, ShopProduct::class, ShopCmsContentElement::class, ShopProductPrice::class, ShopTypePrice::class, ShopDiscount::class,
        ShopStore::class, ShopStoreProduct::class,
    ];

    /**
     * Нештатный: свой компонент магазина, замена класса через контейнер или карту классов, обработчик загрузки записей.
     *
     * @param ShopComponent $shop
     * @return bool
     */
    public static function isStandard($shop)
    {
        if (get_class($shop) !== ShopComponent::class) {
            return false;
        }
        $path = dirname(__DIR__).DIRECTORY_SEPARATOR;
        foreach (self::CLASSES as $class) {
            if (\Yii::$container->has($class) || strpos((new \ReflectionClass($class))->getFileName(), $path) !== 0) {
                return false;
            }
            if (is_subclass_of($class, BaseActiveRecord::class) && (Event::hasHandlers($class, BaseActiveRecord::EVENT_AFTER_FIND) || Event::hasHandlers($class, BaseActiveRecord::EVENT_INIT))) {
                return false;
            }
        }

        return true;
    }
}

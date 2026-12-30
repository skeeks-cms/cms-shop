<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\shop\components\ShopComponent;
use skeeks\cms\shop\helpers\PriceCalculation;
use skeeks\cms\shop\helpers\ProductPriceHelper;
use skeeks\cms\shop\models\ShopDiscount;

/**
 * Набор цен посетителя: чем его цены отличаются от чужих. Посетителям с одинаковым набором карточка показывает одно и то же.
 *
 * Своих правил здесь нет: типы цен и скидки отвечают те же методы, что и расчёт. Ответить точно нельзя — набора нет, и готовый блок не хранится.
 * В наборе номера, а не данные человека. Покупателя, корзину и заказ он не создаёт.
 */
final class PriceSet
{
    /** @param ShopDiscount[] $discounts скидки, доступные посетителю */
    private function __construct(public readonly string $key, public readonly array $discounts)
    {
    }

    /** @param string|null $why почему набора нет */
    public static function find(ShopComponent $shop, ?string &$why = null): ?self
    {
        if (!PriceCalculation::isStandard($shop)) {
            $why = 'расчёт цены в проекте свой';

            return null;
        }
        $user = null;
        $shopUser = $shop->findShopUser();
        if ($shopUser && $shopUser->shop_order_id) {
            if (!$order = $shopUser->shopOrder) {
                $why = 'корзина посетителя не найдена';

                return null;
            }
            // Связь пустой корзины не спрашивают: ни купонов, ни сотрудника у неё нет, а запросов ради этого было бы два.
            if (!$order->shopOrder2discountCoupons) {
                $order->populateRelation('shopDiscountCoupons', []);
            }
            if ($order->shopDiscountCoupons) {
                $why = 'у посетителя введён купон';

                return null;
            }
            $user = $order->cms_user_id ? $order->cmsUser : null;
        }
        $discounts = ProductPriceHelper::getUserShopDiscounts($user ? $user->id : null);
        $settings = \Yii::$app->skeeks->site->shopSite;
        $shop->allStores; // оба вида складов одним запросом

        return new self(json_encode([
            array_keys($shop->getCanBuyTypePrices($user)),
            array_keys($discounts),
            array_map(fn ($store) => (int)$store->id, array_values($shop->stores ?: [])),
            array_map(fn ($store) => (int)$store->id, array_values($shop->supplierStores ?: [])),
            // Какие товары магазин вообще показывает: сменилась настройка — сразу другой и список.
            (int)$settings->is_show_product_only_quantity, (int)$settings->is_show_product_no_price,
        ]), $discounts);
    }
}

<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\money\Money;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopDiscount;
use skeeks\cms\shop\models\ShopProduct;
use skeeks\cms\shop\queryFilter\PriceFiltersHandler;
use yii\db\ActiveQuery;
use yii\db\Expression;
use yii\db\Query;

/**
 * Сколько товаров в списке и какая у них наименьшая цена для этого покупателя: та же, что стоит в его карточках. Цены скрыты или их нет — null.
 *
 * Скидки считает ProductPriceHelper, базе они неизвестны. Поэтому товары идут от самого дешёвого по цене без скидок, и перебор кончается,
 * когда даже все скидки сразу не сделали бы следующий товар дешевле найденного.
 */
final class ListSummary
{
    /** Обычно хватает первого товара; дальше порции растут. */
    const FIRST = 1;
    const PORTION = 40;

    /** @var int */
    public $count;
    /** @var Money|null */
    public $lowestPrice;

    /**
     * @param ActiveQuery $products товары списка, псевдоним товара — shopProduct; не изменяется
     */
    public function __construct(ActiveQuery $products)
    {
        $order = \Yii::$app->shop->shopUser->shopOrder;
        $types = array_map('intval', array_values(\yii\helpers\ArrayHelper::map($order->buyTypePrices, 'id', 'id')));
        $table = ShopCmsContentElement::tableName();
        $query = clone $products;
        $query->with = [];
        $ids = $query->select(["$table.id"])->groupBy(["$table.id"])->orderBy([])->limit(null)->offset(null)->column();
        $this->count = count($ids);
        if (!$ids || !$types || !\Yii::$app->cms->cmsSite->shopSite->is_show_prices) {
            return;
        }
        // Отдельным запросом: соединения со складами размножают строки, и цену база считала бы на каждой.
        $rows = (new Query())->select(['shopProduct.id', 'lowest' => new Expression(PriceFiltersHandler::lowestPriceSql($types))])->from(['shopProduct' => ShopProduct::tableName()])
            ->where(['shopProduct.id' => $ids])->createCommand(ShopProduct::getDb())->queryAll(\PDO::FETCH_NUM);
        $rows = array_values(array_filter($rows, static function ($row) { return $row[1] > 0; }));
        usort($rows, static function ($a, $b) { return [$a[1], $a[0]] <=> [$b[1], $b[0]]; });
        $rows && $this->lowestPrice = self::lowest($rows, $order);
    }

    /** @param array $rows [номер товара, цена без скидок], от дешёвых */
    private static function lowest(array $rows, $order): ?Money
    {
        $shop = \Yii::$app->shop;
        $table = ShopCmsContentElement::tableName();
        [$share, $fixed] = self::discounts($order);
        $best = $bestAmount = null;
        for ($from = 0, $size = self::FIRST; $portion = array_slice($rows, $from, $size); $from += $size, $size = min($size * 4, self::PORTION)) {
            if ($bestAmount !== null && $portion[0][1] * $share - $fixed >= $bestAmount) {
                break;
            }
            $ids = array_column($portion, 0);
            $models = ShopCmsContentElement::find()->where(["$table.id" => $ids])->with(['shopProduct', 'shopProduct.baseProductPrice', 'shopProduct.shopProductPrices'])->indexBy('id')->all();
            $data = ProductCardData::load($models, $shop, [ProductCardData::PRICE]);
            foreach ($ids as $id) {
                if (!isset($models[$id]) || !$models[$id]->shopProduct) {
                    continue;
                }
                $card = new ProductCard($models[$id], $data);
                if (!$card->isPriceVisible() || !$card->hasPrice()) {
                    continue;
                }
                $money = clone $card->getPriceMoney();
                $amount = (float)(clone $money)->convertToCurrency(\Yii::$app->money->currencyCode)->amount;
                if ($bestAmount === null || $amount < $bestAmount) {
                    [$best, $bestAmount] = [$money, $amount];
                }
            }
        }

        return $best;
    }

    /**
     * Насколько цена может упасть, если к товару подойдут все скидки покупателя.
     *
     * @return array{float, float} [доля, которая останется; ещё минус рублей]
     */
    private static function discounts($order): array
    {
        $discounts = ProductPriceHelper::getUserShopDiscounts($order->cmsUser ? $order->cmsUser->id : null);
        foreach ($order->shopDiscountCoupons as $coupon) {
            $discounts[$coupon->shopDiscount->id] = $coupon->shopDiscount;
        }
        $share = 1.0;
        $fixed = 0.0;
        foreach ($discounts as $discount) {
            if ($discount->value_type == ShopDiscount::VALUE_TYPE_P) {
                $share *= max(0, 1 - $discount->value / 100);
            } else {
                $fixed += (float)$discount->value;
            }
        }

        return [$share, $fixed];
    }
}

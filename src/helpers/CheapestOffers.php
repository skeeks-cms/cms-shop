<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopProduct;
use yii\db\Expression;

/**
 * Самое дешёвое предложение товара. Условие одно — query(): и для одного товара, и для списка.
 * Готовый ответ хранит сама модель товара вместе с условиями, при которых он получен: другому покупателю,
 * сайту или складам он не подойдёт. Общего хранения нет.
 */
class CheapestOffers
{
    /**
     * @param int[] $typePriceIds типы цен, по которым покупатель может купить
     */
    public static function query(ShopProduct $product, array $typePriceIds)
    {
        $query = $product->getTradeOffers()->active();
        $query->leftJoin(['prices' => 'shop_product_price'], [
            'prices.product_id'    => new Expression('shopProduct.id'),
            'prices.type_price_id' => $typePriceIds,
        ]);

        \Yii::$app->shop->filterByQuantityQuery($query);

        // «Только в наличии» группирует строки по предложению: из нескольких типов цен берётся наименьшая, а не случайная.
        // При равных ценах — первое по номеру: иначе MySQL 8 для товара и для списка выбирает разные.
        $realPrice = '( currency.course * prices.price )';
        $order = ['realPrice' => SORT_ASC];
        if ($query->groupBy) {
            $realPrice = 'MIN'.$realPrice;
            $order[ShopCmsContentElement::tableName().'.id'] = SORT_ASC;
        }

        return $query->leftJoin(['currency' => 'money_currency'], ['currency.code' => new Expression('prices.currency_code')])
            ->select([
                'cms_content_element.*',
                'realPrice' => $realPrice,
            ])
            ->orderBy($order)
            ->andWhere(['>', 'prices.price', 0])
            ->limit(1);
    }

    /**
     * @return ShopCmsContentElement|null
     */
    public static function find(ShopProduct $product, array $typePriceIds)
    {
        $context = self::context($typePriceIds);

        return $product->hasCheapestOffer($context) ? $product->getCheapestOffer($context) : self::query($product, $typePriceIds)->one();
    }

    /**
     * Загружает предложения для товаров одного списка: выбор — теми же запросами, но одним обращением к базе.
     *
     * @param ShopProduct[] $products только товары с предложениями
     */
    public static function load(array $products, array $typePriceIds)
    {
        $byId = [];
        foreach ($products as $product) {
            $byId[$product->id][] = $product;
        }
        if (!$byId) {
            return;
        }
        $context = self::context($typePriceIds);
        foreach (array_chunk($byId, 50, true) as $part) {
            $db = ShopProduct::getDb();
            $union = [];
            foreach ($part as $id => $same) {
                // Вложенный запрос — буква в букву как для одного товара: при равных ценах выбор базы зависит даже от списка столбцов.
                $union[] = 'SELECT '.(int)$id.' AS product_id, offer.id AS offer_id FROM ('.self::query($same[0], $typePriceIds)->createCommand($db)->getRawSql().') offer';
            }
            $chosen = [];
            foreach ($db->createCommand(implode(' UNION ALL ', $union))->queryAll() as $row) {
                $chosen[$row['product_id']] = $row['offer_id'];
            }
            $offers = $chosen ? ShopCmsContentElement::find()
                ->where([ShopCmsContentElement::tableName().'.id' => array_values($chosen)])
                ->with(['shopProduct.baseProductPrice', 'shopProduct.shopProductPrices'])
                ->indexBy('id')
                ->all() : [];
            foreach ($part as $id => $same) {
                foreach ($same as $product) {
                    $product->setCheapestOffer($context, $offers[$chosen[$id] ?? 0] ?? null);
                }
            }
        }
    }

    /**
     * Всё, от чего зависит выбор: сайт, типы цен покупателя, показ только в наличии и склады.
     */
    private static function context(array $typePriceIds)
    {
        $shop = \Yii::$app->shop;
        $ids = array_map('intval', array_values($typePriceIds));
        sort($ids);
        $mode = (int)\Yii::$app->skeeks->site->shopSite->is_show_product_only_quantity;
        $stores = $suppliers = [];
        if ($mode === 1 || $mode === 2) {
            foreach ($shop->stores ?: [] as $store) {
                $stores[] = (int)$store->id;
            }
            if ($mode === 2) {
                $suppliers = array_map('intval', array_values($shop->getSupplierStoreIds()));
            }
        }

        return json_encode([(int)\Yii::$app->skeeks->site->id, $ids, $mode, $stores, $suppliers]);
    }
}

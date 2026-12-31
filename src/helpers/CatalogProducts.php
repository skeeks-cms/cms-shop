<?php

namespace skeeks\cms\shop\helpers;

use skeeks\cms\models\CmsContent;
use skeeks\cms\shop\blocks\ShownProducts;
use skeeks\cms\shop\components\ShopComponent;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\queryFilter\AvailabilityFiltersHandler;
use skeeks\siteblocks\BlockError;
use skeeks\siteblocks\cache\BlockCache;
use skeeks\siteblocks\source\SourceContext;
use yii\db\ActiveQuery;

/**
 * Какие товары магазин показывает на этом сайте и сколько их — для страниц темы: брендов, коллекций, чисел в заголовках.
 *
 * Своих условий здесь нет: варианты, цена и наличие — ShopComponent. Пакет «Блоки сайта» не обязателен. Если он стоит, числа берутся те же, что у блоков
 * (blocks\ShownProducts), из того же хранения: у штатной карточки бренда и у своей они обязаны совпасть.
 */
final class CatalogProducts
{
    /** Чем проект может ограничить выдачу по-своему. Тогда о зависимости от посетителя отсюда не узнать, и хранить числа нельзя. */
    private const RULES = ['filterBaseContentElementQuery', 'filterByQuantityQuery', 'filterByTypeContentElementQuery', 'filterByPriceContentElementQuery'];

    /** Одна строка на товар; сам товар — shopProduct. */
    public static function query(): ActiveQuery
    {
        $query = ShopCmsContentElement::find()->cmsSite()->active()->innerJoinWith('shopProduct as shopProduct', false);
        \Yii::$app->shop->filterBaseContentElementQuery($query)->filterByQuantityQuery($query);

        // Соединения со складами размножают строки.
        return $query->groupBy([ShopCmsContentElement::tableName().'.id']);
    }

    /**
     * Чьи товары показывает страница коллекции: этого сайта, а если у вида содержимого включено «Показывать элементы на всех сайтах?» — ещё и других сайтов,
     * но только этого вида. Карточку чужого товара сайт открывает по той же настройке: без неё ответ 404 (ContentElementController).
     * Раздел, бренд, поиск, блоки и числа counts() от настройки не зависят: там всегда товары одного сайта.
     */
    public static function ofCollection(ActiveQuery $query): ActiveQuery
    {
        $shared = CmsContent::find()->select(['id'])->andWhere(['is_show_on_all_sites' => 1])->column();
        if (!$shared) {
            return $query->cmsSite();
        }
        $table = ShopCmsContentElement::tableName();

        return $query->andWhere(['or', ["$table.cms_site_id" => \Yii::$app->skeeks->site->id], ["$table.content_id" => $shared]]);
    }

    /** Все включённые товары страницы коллекции: по ним она узнаёт раздел и характеристики. */
    public static function ofCollectionPage(int $collectionId): ActiveQuery
    {
        return self::ofCollection(ShopCmsContentElement::find()->active()->joinWith([
            'shopProduct' => static function ($q) {
                $q->alias('sp')->joinWith(['collections collections'], false);
            },
        ], false)->andWhere(['collections.id' => $collectionId]));
    }

    /** Что из них магазин показывает покупателю: те же отборы, что у списка на странице. Сам запрос не меняется. */
    public static function shownOfCollection(ActiveQuery $products): ActiveQuery
    {
        $query = clone $products;
        $query->joinWith('shopProduct as shopProduct', false);
        \Yii::$app->shop->filterBaseContentElementQuery($query);
        (new AvailabilityFiltersHandler())->applyToQuery($query);

        return $query->groupBy([ShopCmsContentElement::tableName().'.id']);
    }

    /** Сколько показано товаров у брендов, коллекций и разделов. Хранятся до десяти минут — ProductCounts. */
    public static function counts(): ProductCounts
    {
        $site = \Yii::$app->skeeks->site;
        $cache = \Yii::$app->get('cache', false);
        if ($cache && \Yii::$app->has('siteBlocks') && class_exists(SourceContext::class)) {
            try {
                return ShownProducts::counts(new SourceContext($site, new BlockCache($cache, 60), []));
            } catch (BlockError $e) {
                // Вида содержимого «Товары» нет: показывать нечего, но страница открывается.
            }
        }
        $key = self::isStandard() ? array_merge(['catalog', (int)$site->id], self::settings()) : null;

        return new ProductCounts(static function () { return self::query(); }, (int)$site->id, $key, $cache, \Yii::$app->db);
    }

    /** Какие товары показывать, решает сам пакет, а не проект. */
    private static function isStandard(): bool
    {
        foreach (self::RULES as $rule) {
            if ((new \ReflectionMethod(\Yii::$app->shop, $rule))->getDeclaringClass()->getName() !== ShopComponent::class) {
                return false;
            }
        }

        return !\Yii::$container->has(ShopCmsContentElement::class);
    }

    /** От каких настроек магазина зависит, какие товары показаны: то же, что в blocks\ShownProducts::key(), но без пакета блоков. */
    private static function settings(): array
    {
        $shop = \Yii::$app->shop;
        $settings = \Yii::$app->skeeks->site->shopSite;
        $onlyStock = (int)$settings->is_show_product_only_quantity;
        $stores = in_array($onlyStock, [1, 2], true) ? array_map(function ($store) { return (int)$store->id; }, array_values($shop->stores ?: [])) : [];
        $suppliers = $onlyStock === 2 ? array_map('intval', array_values($shop->getSupplierStoreIds())) : [];
        sort($stores);
        sort($suppliers);

        return [$onlyStock, (int)$settings->is_show_product_no_price, $stores, $suppliers];
    }
}

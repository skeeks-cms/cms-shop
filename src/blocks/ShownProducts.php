<?php

namespace skeeks\cms\shop\blocks;

use skeeks\cms\shop\components\ShopComponent;
use skeeks\cms\shop\helpers\OwnPages;
use skeeks\cms\shop\helpers\ProductCounts;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\siteblocks\BlockError;
use skeeks\siteblocks\cache\DataTags;
use skeeks\siteblocks\source\ContentRecords;
use skeeks\siteblocks\source\ContentTypes;
use skeeks\siteblocks\source\SourceContext;
use yii\db\ActiveQuery;
use yii\db\Query;

/**
 * Какие товары магазин сейчас показывает на этом сайте — одно место на все блоки магазина: списки товаров, числа у брендов, коллекций и разделов.
 * Своих условий здесь нет: сайт, публикация и доступ — ContentRecords, варианты, цена и наличие — ShopComponent.
 */
final class ShownProducts
{
    /** Чем проект может ограничить выдачу по-своему. Тогда о зависимости от посетителя отсюда не узнать. */
    private const RULES = ['filterBaseContentElementQuery', 'filterByQuantityQuery', 'filterByTypeContentElementQuery', 'filterByPriceContentElementQuery'];

    /** Вид содержимого, в котором лежат товары: он у магазина один. */
    public static function contentId(SourceContext $context): int
    {
        // У сайта, собранного без магазина (модель ядра, консоль), такого свойства нет вовсе.
        if (!isset(\Yii::$app->skeeks->site->shopSite)) {
            throw new BlockError('product.shop', 'На этом сайте нет магазина');
        }
        $id = $context->cache->remember(['shop-content'], [DataTags::schema()], fn () => (int)(\Yii::$app->shop->contentProducts->id ?? 0));

        return $id ?: throw new BlockError('product.shop', 'На этом сайте нет магазина');
    }

    /** Одна строка на товар; сам товар — shopProduct. */
    public static function query(SourceContext $context): ActiveQuery
    {
        $query = ContentRecords::visible(ShopCmsContentElement::find(), $context, self::contentId($context));
        // Что магазин вообще показывает: не варианты, с ценой, в наличии — по его настройкам и его же правилами.
        \Yii::$app->shop->filterBaseContentElementQuery($query)->filterByQuantityQuery($query);

        // Соединения с ценами и складами размножают строки.
        return $query->groupBy([ShopCmsContentElement::tableName().'.id']);
    }

    public static function counts(SourceContext $context): ProductCounts
    {
        // Свой контекст: сроки публикации товаров блоку брендов не нужны, числа и так обновляются.
        $inner = new SourceContext($context->site, $context->cache, [], $context->page);

        return new ProductCounts(fn () => self::query($inner), (int)$context->site->id, self::key($context), \Yii::$app->get('cache', false), \Yii::$app->db);
    }

    /** От чего, кроме самих товаров, зависит, какие из них показаны. null — у посетителей ответ бывает разным, хранить его нельзя. */
    public static function key(SourceContext $context): ?array
    {
        $contentId = self::contentId($context);
        $shop = \Yii::$app->shop;
        if (ContentTypes::byId($contentId, $context)['restricted'] ?? true) {
            return $context->live('доступ к товарам выдаётся отдельно');
        }
        foreach (self::RULES as $rule) {
            if ((new \ReflectionMethod($shop, $rule))->getDeclaringClass()->getName() !== ShopComponent::class) {
                return $context->live('какие товары показывать, проект решает сам');
            }
        }
        if (\Yii::$container->has(ShopCmsContentElement::class)) {
            return $context->live('какие товары показывать, проект решает сам');
        }
        $settings = \Yii::$app->skeeks->site->shopSite;
        $onlyStock = (int)$settings->is_show_product_only_quantity;
        $stores = in_array($onlyStock, [1, 2], true) ? array_map(fn ($store) => (int)$store->id, array_values($shop->stores ?: [])) : [];
        $suppliers = $onlyStock === 2 ? array_map('intval', array_values($shop->getSupplierStoreIds())) : [];
        sort($stores);
        sort($suppliers);

        return [(int)$context->site->id, $contentId, $onlyStock, (int)$settings->is_show_product_no_price, $stores, $suppliers];
    }

    /** Какой бренд или коллекцию на открытой странице значит current: 0 — связи нет, null — такой страницы не открыто. */
    public static function opened(string $source, SourceContext $context): ?int
    {
        if (method_exists($context->page, 'idOf')) {
            return $context->page->idOf($source);
        }
        // Пакет блоков до 1.8.0 этих страниц не различает.
        $model = OwnPages::opened($source);

        return $model ? (int)$model->id : null;
    }

    /**
     * Действующий бренд или коллекция по коду, а если такого кода нет — по номеру.
     *
     * @param string|int $ref число — номер, который назвал сам пакет блоков вместо current; 0 — записи нет, и список по ней пустой
     */
    public static function find(string $class, string|int $ref, string $whose, string $many, string $param): int
    {
        if (is_int($ref)) {
            return $ref;
        }
        $rows = (new Query)->select(['id', 'code'])->from($class::tableName())->andWhere(['is_active' => 1])
            ->andWhere(ctype_digit($ref) ? ['or', ['code' => $ref], ['id' => (int)$ref]] : ['code' => $ref])->orderBy(['id' => SORT_ASC])->limit(20)->all(\Yii::$app->db);
        $found = array_values(array_filter($rows, fn ($row) => mb_strtolower((string)$row['code']) === mb_strtolower($ref))) ?: $rows;
        if (count($found) > 1) {
            throw new BlockError("$param.ambiguous", "Действующих $many с кодом «{$ref}» несколько, укажите номер: ".implode(', ', array_column($found, 'id')));
        }

        return $found ? (int)$found[0]['id'] : throw new BlockError("$param.unknown", "$whose «{$ref}» в магазине нет, или она выключена. Нужен код или номер из справочника магазина");
    }
}
